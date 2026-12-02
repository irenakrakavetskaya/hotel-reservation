#!/usr/bin/env bash
set -euo pipefail
umask 077

fail() { echo "$*" >&2; exit 1; }

[[ $# == 3 ]] || fail "Usage: bash backup.sh STAGING_PROJECT ENV_FILE BACKUP_DIRECTORY"
project="$1"
env_file="$2"
backup_root="$3"
[[ "$project" =~ ^hotel-recovery-stage-[a-z0-9]+$ ]] || fail "Invalid isolated staging project."
[[ "$env_file" == /* && -f "$env_file" && "$backup_root" == /* && -d "$backup_root" ]] \
  || fail "Use absolute paths to an existing environment file and backup directory."
[[ "$(stat -c '%u:%a' "$backup_root")" == "$(id -u):700" ]] \
  || fail "Backup directory must be owned by the operator and have mode 700."

script_dir="$(cd "$(dirname "$0")" && pwd)"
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
  local service
  if (( disconnected )); then
    if ! docker inspect "$postgres_id" --format '{{json .NetworkSettings.Networks}}' | jq -e --arg net "$network" 'has($net)' > /dev/null; then
      docker network connect --alias postgres "$network" "$postgres_id" || return 1
    fi
    disconnected=0
  fi
  for service in redis centrifugo rabbitmq backend frontend scheduler reports-results report-worker proxy; do
    start_service "$service" || return 1
    if [[ "$service" == rabbitmq ]]; then
      docker exec "$("${compose[@]}" ps --quiet rabbitmq)" rabbitmqctl await_startup --timeout 120 > /dev/null || return 1
    fi
  done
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
pause_started="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
paused=1
"${compose[@]}" stop -t 45 proxy frontend backend scheduler reports-results report-worker
connections="$("${compose[@]}" exec -T rabbitmq rabbitmqctl list_connections --silent name)"
[[ -z "$connections" ]] || fail "RabbitMQ still has connected clients; snapshot aborted."
queues="$("${compose[@]}" exec -T rabbitmq rabbitmqctl list_queues --silent name messages_unacknowledged)"
awk 'NF != 2 || $2 != 0 { exit 1 }' <<< "$queues" || fail "RabbitMQ has unacknowledged deliveries."
sessions="$("${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; psql -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -At -v ON_ERROR_STOP=1 -c "SELECT count(*) FROM pg_stat_activity WHERE backend_type = '\''client backend'\'' AND pid <> pg_backend_pid()"')"
[[ "$sessions" == 0 ]] || fail "PostgreSQL still has connected clients; snapshot aborted."
"${compose[@]}" stop -t 45 rabbitmq redis centrifugo
[[ "$("${compose[@]}" ps --status running --services rabbitmq)" == "" ]] \
  || fail "RabbitMQ did not stop."
remaining="$("${compose[@]}" ps --services --status running)"
[[ "$remaining" == postgres ]] || fail "Unexpected staging services remain running."
remaining_ids="$(docker ps --quiet --no-trunc --filter "label=com.docker.compose.project=$project")"
[[ "$remaining_ids" == "$postgres_id" ]] || fail "An unexpected project container remains running."
for volume in reports_data rabbitmq_data; do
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

"${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; exec pg_dump -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" --no-password --format=custom' > "$partial/database.dump"
"${compose[@]}" exec -T postgres sh -ec \
  'export PGPASSWORD="$POSTGRES_PASSWORD"; exec pg_dumpall -h 127.0.0.1 -U "$POSTGRES_USER" --no-password --globals-only' > "$partial/globals.sql"
"${compose[@]}" exec -T postgres pg_restore --list < "$partial/database.dump" > /dev/null
for volume in reports_data rabbitmq_data; do
  docker run --rm --network none \
    --mount "type=volume,source=${project}_${volume},target=/source,readonly" \
    postgres:18-alpine tar -czf - -C /source . > "$partial/$volume.tar.gz"
  gzip -t "$partial/$volume.tar.gz"
done

resume
paused=0
resumed_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
printf 'format=1\nproject=%s\nrecovery_point=%s\npause_started=%s\nresumed_at=%s\nrabbit_node=rabbit@staging-rabbit\n' \
  "$project" "$recovery_point" "$pause_started" "$resumed_at" > "$partial/metadata"
(cd "$partial" && sha256sum database.dump globals.sql reports_data.tar.gz rabbitmq_data.tar.gz metadata > SHA256SUMS)
completed="$backup_root/${project}-$(date -u +%Y%m%dT%H%M%SZ)-${partial##*-}"
mv -- "$partial" "$completed"
partial="$completed"
printf 'complete\n' > "$completed/.COMPLETE.tmp"
mv -- "$completed/.COMPLETE.tmp" "$completed/COMPLETE"
printf 'Completed staging snapshot: %s\n' "$completed"
