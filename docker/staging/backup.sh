#!/usr/bin/env bash
set -euo pipefail
umask 077

fail() { echo "$*" >&2; exit 1; }

[[ $# == 5 ]] || fail "Usage: bash backup.sh STAGING_PROJECT ENV_FILE BACKUP_DIRECTORY RECOVERY_RECORD PROXY_RECORD"
project="$1"
env_file="$2"
backup_root="$3"
recovery_record="$4"
proxy_record="$5"
[[ "$project" =~ ^hotel-recovery-stage-[a-z0-9]+$ ]] || fail "Invalid isolated staging project."
[[ "$env_file" == /* && -f "$env_file" && "$backup_root" == /* && -d "$backup_root" ]] \
  || fail "Use absolute paths to an existing environment file and backup directory."
[[ "$(stat -c '%u:%a' "$backup_root")" == "$(id -u):700" ]] \
  || fail "Backup directory must be owned by the operator and have mode 700."

script_dir="$(cd "$(dirname "$0")" && pwd)"
[[ "$recovery_record" == /* && -f "$recovery_record" && "$proxy_record" == /* && -f "$proxy_record" ]] \
  || fail "Use absolute paths to existing recovery and proxy records."
python3 "$script_dir/recovery-metadata.py" input "$recovery_record"
recovery_record_hash="$(sha256sum "$recovery_record" | cut -d' ' -f1)"
[[ "$(jq -r '.project' "$recovery_record")" == "$project" ]] || fail "Recovery record project mismatch."
backend_image="$(jq -r '.backend_image' "$recovery_record")"
frontend_image="$(jq -r '.frontend_image' "$recovery_record")"
worker_image="$(jq -r '.worker_image' "$recovery_record")"
proxy_image="$(jq -r '.proxy_image' "$recovery_record")"
release_commit="$(jq -r '.release_commit' "$recovery_record")"
compose_revision="$(jq -r '.compose_revision' "$recovery_record")"
[[ "$(jq -r '.source_commit' "$proxy_record")" == "$release_commit" ]] || fail "Proxy release commit mismatch."
bash "$script_dir/verify-proxy.sh" "$proxy_record" "$backend_image" "$proxy_image"
repo_root="$(git -C "$script_dir" rev-parse --show-toplevel)"
[[ "$(git -C "$repo_root" rev-parse HEAD)" == "$compose_revision" ]] || fail "Compose revision does not match the recovery record."
git -C "$repo_root" diff --quiet "$compose_revision" -- docker/staging/compose.yml \
  || fail "Staging Compose differs from the recorded revision."
compose=(docker compose --project-name "$project" --env-file "$env_file" -f "$script_dir/compose.yml")
lock_id="$(docker create --pull never --network none --name "${project}-backup-lock" postgres:18-alpine true)" \
  || fail "Cannot acquire project backup lock; another backup or stale lock may exist."
partial=""
paused=0
disconnected=0
network="${project}_internal"
postgres_id=""
start_service() {
  local service="$1" id state deadline
  id="$("${compose[@]}" ps --all --quiet "$service")"
  [[ "$id" =~ ^[a-f0-9]{64}$ ]] || { echo "Cannot identify staging service: $service" >&2; return 1; }
  docker start "$id" > /dev/null || return 1
  deadline=$((SECONDS + 120))
  while (( SECONDS < deadline )); do
    state="$(docker inspect "$id" --format '{{if .State.Health}}{{.State.Status}}:{{.State.Health.Status}}{{else}}{{.State.Status}}:none{{end}}')" || return 1
    case "$state" in
      running:healthy|running:none) return 0 ;;
      running:*) sleep 2 ;;
      *) echo "Staging service did not start: $service ($state)" >&2; return 1 ;;
    esac
  done
  echo "Timed out waiting for staging service: $service" >&2
  return 1
}
resume() {
  local service errors=0
  if (( disconnected )); then
    if ! docker inspect "$postgres_id" --format '{{json .NetworkSettings.Networks}}' | jq -e --arg net "$network" 'has($net)' > /dev/null; then
      docker network connect --alias postgres "$network" "$postgres_id" || errors=1
    fi
    (( errors )) || disconnected=0
  fi
  for service in redis centrifugo rabbitmq backend frontend scheduler reports-results report-worker proxy; do
    start_service "$service" || { errors=1; continue; }
    if [[ "$service" == rabbitmq ]]; then
      docker exec "$("${compose[@]}" ps --quiet rabbitmq)" rabbitmqctl await_startup --timeout 120 > /dev/null || errors=1
    fi
  done
  (( errors == 0 ))
}
finish() {
  result=$?
  trap - EXIT
  if (( paused )); then
    if ! resume; then
      echo "Failed to resume staging; operator intervention required." >&2
      result=1
    fi
  fi
  if ! docker rm "$lock_id" > /dev/null; then
    echo "Failed to remove project backup lock; operator intervention required." >&2
    result=1
  fi
  if (( result != 0 )) && [[ -n "$partial" ]]; then
    echo "Backup failed; incomplete files remain at $partial." >&2
  fi
  exit "$result"
}
trap finish EXIT
trap 'exit 1' HUP INT TERM

services=(proxy frontend backend scheduler reports-results report-worker rabbitmq postgres redis centrifugo)
running="$("${compose[@]}" ps --services --status running)"
allowed=()
for service in "${services[@]}"; do
  grep -Fxq "$service" <<< "$running" || fail "Required staging service is not running: $service"
  id="$("${compose[@]}" ps --quiet "$service")"
  [[ "$id" =~ ^[a-f0-9]{64}$ ]] || fail "Expected exactly one container for $service."
  allowed+=("$id")
done
postgres_id="$("${compose[@]}" ps --quiet postgres)"
observed='{}'
for service in backend frontend scheduler reports-results report-worker proxy postgres redis rabbitmq centrifugo; do
  id="$("${compose[@]}" ps --quiet "$service")"
  configured="$(docker inspect "$id" --format '{{.Config.Image}}')"
  image_id="$(docker inspect "$id" --format '{{.Image}}')"
  config_hash="$("${compose[@]}" config --hash "$service" | awk 'NF == 2 {print $2}')"
  running_hash="$(docker inspect "$id" --format '{{index .Config.Labels "com.docker.compose.config-hash"}}')"
  [[ "$config_hash" =~ ^[a-f0-9]{64}$ && "$running_hash" == "$config_hash" ]] \
    || fail "Running Compose configuration differs from the selected configuration: $service"
  case "$service" in
    backend|scheduler|reports-results) expected="$backend_image" ;;
    frontend) expected="$frontend_image" ;;
    report-worker) expected="$worker_image" ;;
    proxy) expected="$proxy_image" ;;
    *) expected="" ;;
  esac
  if [[ -n "$expected" ]]; then
    [[ "$configured" == "$expected" ]] || fail "Runtime image reference mismatch: $service"
    [[ "$(docker image inspect "$expected" --format '{{.Id}}')" == "$image_id" ]] \
      || fail "Running image does not match selected release: $service"
  fi
  registry_digest="$(docker image inspect "$image_id" --format '{{json .RepoDigests}}' | jq -c 'if length > 0 then .[0] else null end')"
  observed="$(jq -c --arg service "$service" --arg configured "$configured" --arg id "$image_id" \
    --arg config_hash "$config_hash" --argjson digest "$registry_digest" \
    '. + {($service):{configured_image:$configured,image_id:$id,registry_digest:$digest,config_hash:$config_hash}}' <<< "$observed")"
done
redis_id="$("${compose[@]}" ps --quiet redis)"
docker inspect "$redis_id" | jq -e --arg volume "${project}_redis_data" \
  '.[0].Mounts | any(.[]; .Type == "volume" and .Name == $volume and .Destination == "/data" and .RW)' > /dev/null \
  || fail "Redis persistence is not on the staging Redis volume."
redis_config() { "${compose[@]}" exec -T redis redis-cli --raw CONFIG GET "$1" | tail -n 1 | tr -d '\r'; }
[[ "$(redis_config dir)" == /data && "$(redis_config dbfilename)" == dump.rdb ]] \
  || fail "Redis must persist dump.rdb in /data."
[[ "$(redis_config appendonly)" == no && -n "$(redis_config save)" ]] \
  || fail "Redis must have RDB persistence enabled with AOF disabled."
redis_version="$("${compose[@]}" exec -T redis redis-cli --raw INFO server | sed -n 's/^redis_version:\([^[:space:]]*\).*/\1/p')"
[[ "$redis_version" =~ ^[0-9]+(\.[0-9]+){1,2}$ ]] || fail "Cannot identify Redis version."
schema_versions() {
  "${compose[@]}" exec -T postgres sh -ec \
    'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -At -v ON_ERROR_STOP=1 -c "SELECT version FROM doctrine_migration_versions ORDER BY version"' \
    | tr -d '\r'
}
[[ "$(schema_versions | sha256sum | cut -d' ' -f1)" == "$(jq -r '.schema_sha256' "$recovery_record")" ]] \
  || fail "Database migration state does not match the reviewed release record."
project_running="$(docker ps --quiet --no-trunc --filter "label=com.docker.compose.project=$project")"
while IFS= read -r container; do
  [[ -z "$container" ]] && continue
  printf '%s\n' "${allowed[@]}" | grep -Fxq "$container" \
    || fail "An unexpected project container is running."
done <<< "$project_running"
docker inspect "$postgres_id" | jq -e --arg net "$network" \
  '.[0] | (.NetworkSettings.Networks | keys == [$net]) and ((.HostConfig.PortBindings // {}) | length == 0)' > /dev/null \
  || fail "PostgreSQL must have only the staging internal network and no published ports."

for volume in reports_data rabbitmq_data postgres_data redis_data; do
  name="${project}_${volume}"
  [[ "$(docker volume inspect "$name" --format '{{ index .Labels "com.docker.compose.project" }}')" == "$project" ]] \
    || fail "Staging volume ownership mismatch: $name"
done

members="$(docker network inspect "$network" --format '{{range $id, $_ := .Containers}}{{$id}}{{"\n"}}{{end}}')"
while IFS= read -r container; do
  [[ -n "$container" ]] || continue
  printf '%s\n' "${allowed[@]}" | grep -Fxq "$container" \
    || fail "An unexpected container is attached to the staging network."
done <<< "$members"
for volume in reports_data rabbitmq_data postgres_data redis_data; do
  users="$(docker ps --quiet --filter "volume=${project}_${volume}" --no-trunc)"
  while IFS= read -r container; do
    [[ -z "$container" ]] && continue
    printf '%s\n' "${allowed[@]}" | grep -Fxq "$container" \
      || fail "An unexpected container is using a staging volume."
  done <<< "$users"
done

partial="$(mktemp -d "$backup_root/.partial-${project}-XXXXXXXX")"
cp -- "$recovery_record" "$partial/recovery-input.json"
[[ "$(sha256sum "$partial/recovery-input.json" | cut -d' ' -f1)" == "$recovery_record_hash" ]] \
  || fail "Recovery record changed during preflight."
recovery_record="$partial/recovery-input.json"
cp -- "$proxy_record" "$partial/proxy.json"
bash "$script_dir/verify-proxy.sh" "$partial/proxy.json" "$backend_image" "$proxy_image"
pause_started="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
paused=1
"${compose[@]}" stop -t 45 proxy frontend backend scheduler reports-results report-worker
connections="$("${compose[@]}" exec -T rabbitmq rabbitmqctl list_connections --silent name)"
[[ -z "$connections" ]] || fail "RabbitMQ still has connected clients; snapshot aborted."
queues="$("${compose[@]}" exec -T rabbitmq rabbitmqctl list_queues --silent name messages_unacknowledged)"
awk 'NF && (NF != 2 || $2 != 0) { exit 1 }' <<< "$queues" || fail "RabbitMQ has unacknowledged deliveries."
sessions="$("${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; psql -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -At -v ON_ERROR_STOP=1 -c "SELECT count(*) FROM pg_stat_activity WHERE backend_type = '\''client backend'\'' AND pid <> pg_backend_pid()"')"
[[ "$sessions" == 0 ]] || fail "PostgreSQL still has connected clients; snapshot aborted."
"${compose[@]}" stop -t 45 centrifugo
"${compose[@]}" exec -T redis redis-cli SAVE | grep -qx 'OK' || fail "Redis snapshot failed."
redis_persistence="$("${compose[@]}" exec -T redis redis-cli --raw INFO persistence | tr -d '\r')"
grep -qx 'rdb_last_bgsave_status:ok' <<< "$redis_persistence" \
  && grep -qx 'rdb_bgsave_in_progress:0' <<< "$redis_persistence" \
  && grep -qx 'rdb_changes_since_last_save:0' <<< "$redis_persistence" \
  || fail "Redis persistence status does not confirm a completed snapshot."
"${compose[@]}" stop -t 45 rabbitmq redis
[[ "$("${compose[@]}" ps --status running --services rabbitmq)" == "" ]] \
  || fail "RabbitMQ did not stop."
remaining="$("${compose[@]}" ps --services --status running)"
[[ "$remaining" == postgres ]] || fail "Unexpected staging services remain running."
remaining_ids="$(docker ps --quiet --no-trunc --filter "label=com.docker.compose.project=$project")"
[[ "$remaining_ids" == "$postgres_id" ]] || fail "An unexpected project container remains running."
for volume in reports_data rabbitmq_data redis_data; do
  [[ -z "$(docker ps --quiet --filter "volume=${project}_${volume}")" ]] \
    || fail "A staging snapshot volume is still in use."
done
members="$(docker network inspect "$network" --format '{{range $id, $_ := .Containers}}{{$id}}{{"\n"}}{{end}}')"
[[ "$members" == "$postgres_id" ]] || fail "Unexpected staging network members remain."
disconnected=1
docker network disconnect "$network" "$postgres_id"
sessions="$("${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; psql -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -At -v ON_ERROR_STOP=1 -c "SELECT count(*) FROM pg_stat_activity WHERE backend_type = '\''client backend'\'' AND pid <> pg_backend_pid()"')"
[[ "$sessions" == 0 ]] || fail "PostgreSQL still has connected clients after isolation."
recovery_point="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
schema_versions > "$partial/schema-versions"
schema_sha256="$(sha256sum "$partial/schema-versions" | cut -d' ' -f1)"
[[ "$schema_sha256" == "$(jq -r '.schema_sha256' "$recovery_record")" ]] \
  || fail "Database migration state does not match the reviewed release record."

"${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; exec pg_dump -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" --no-password --format=custom' > "$partial/database.dump"
"${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; exec pg_dumpall -h 127.0.0.1 -U "$POSTGRES_USER" --no-password --globals-only' > "$partial/globals.sql"
"${compose[@]}" exec -T postgres pg_restore --list < "$partial/database.dump" > /dev/null
for volume in reports_data rabbitmq_data redis_data; do
  docker run --rm --network none \
    --mount "type=volume,source=${project}_${volume},target=/source,readonly" \
    postgres:18-alpine tar -czf - -C /source . > "$partial/$volume.tar.gz"
  if [[ "$volume" == redis_data ]]; then
    python3 "$script_dir/validate-archive.py" "$partial/$volume.tar.gz" dump.rdb
  else
    python3 "$script_dir/validate-archive.py" "$partial/$volume.tar.gz"
  fi
done

resume
paused=0
resumed_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
printf 'format=2\nproject=%s\nrecovery_point=%s\npause_started=%s\nresumed_at=%s\nrabbit_node=rabbit@staging-rabbit\n' \
  "$project" "$recovery_point" "$pause_started" "$resumed_at" > "$partial/metadata"
jq -n --slurpfile input "$recovery_record" --argjson observed "$observed" \
  --argjson schema_versions "$(jq -Rn '[inputs]' < "$partial/schema-versions")" \
  --arg redis_version "$redis_version" --arg recovery_point "$recovery_point" \
  --arg script_hash "$(sha256sum "$script_dir/backup.sh" | cut -d' ' -f1)" \
  '$input[0] + {observed:$observed,schema_versions:$schema_versions,redis:{mode:"rdb",version:$redis_version,file:"dump.rdb"},
    rabbit_node:"rabbit@staging-rabbit",backup_script_sha256:$script_hash,recovery_point:$recovery_point}' > "$partial/recovery.json"
python3 "$script_dir/recovery-metadata.py" snapshot "$partial/recovery.json"
rm -- "$partial/recovery-input.json" "$partial/schema-versions"
(cd "$partial" && sha256sum database.dump globals.sql reports_data.tar.gz rabbitmq_data.tar.gz redis_data.tar.gz metadata recovery.json proxy.json > SHA256SUMS)
completed="$backup_root/${project}-$(date -u +%Y%m%dT%H%M%SZ)-${partial##*-}"
mv -- "$partial" "$completed"
partial="$completed"
printf 'complete\n' > "$completed/.COMPLETE.tmp"
mv -- "$completed/.COMPLETE.tmp" "$completed/COMPLETE"
printf 'Completed staging snapshot: %s\n' "$completed"
