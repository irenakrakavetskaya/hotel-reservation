#!/usr/bin/env bash
set -euo pipefail

[[ $# == 5 ]] || { echo "Usage: bash test-backup-guards.sh STAGING_PROJECT ENV_FILE BACKUP_DIRECTORY RECOVERY_RECORD PROXY_RECORD" >&2; exit 1; }
project="$1"
env_file="$2"
root="$3"
recovery_record="$4"
proxy_record="$5"
[[ "$project" =~ ^hotel-recovery-stage-[a-z0-9]+$ && "$env_file" == /* && "$root" == /* ]] \
  || { echo "Invalid isolated staging arguments." >&2; exit 1; }
dir="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"
lock=""
extra=""
cleanup() {
  if [[ -n "$extra" ]]; then docker stop -t 2 "$extra" > /dev/null; docker rm "$extra" > /dev/null; fi
  if [[ -n "$lock" ]]; then docker rm "$lock" > /dev/null; fi
  rm -f -- "$tmp/alternate.env" "$tmp/docker" "$tmp/output"
  rmdir -- "$tmp"
}
trap cleanup EXIT

cp "$env_file" "$tmp/alternate.env"
lock="$(docker create --pull never --network none --name "${project}-backup-lock" postgres:18-alpine true)"
if bash "$dir/backup.sh" "$project" "$tmp/alternate.env" "$root" "$recovery_record" "$proxy_record" > "$tmp/output" 2>&1; then
  echo "Backup accepted a held project lock." >&2; exit 1
fi
grep -q 'Cannot acquire project backup lock' "$tmp/output"
docker rm "$lock" > /dev/null
lock=""

extra="$(docker create --pull never --network none --mount "type=volume,source=${project}_reports_data,target=/source" postgres:18-alpine sleep 300)"
docker start "$extra" > /dev/null
if bash "$dir/backup.sh" "$project" "$env_file" "$root" "$recovery_record" "$proxy_record" > "$tmp/output" 2>&1; then
  echo "Backup accepted an unexpected report volume user." >&2; exit 1
fi
grep -q 'unexpected container is using a staging volume' "$tmp/output"
docker stop -t 2 "$extra" > /dev/null
docker rm "$extra" > /dev/null
extra=""

export REAL_DOCKER="$(command -v docker)"
cat > "$tmp/docker" <<'EOF'
#!/usr/bin/env bash
if [[ "$*" == *"exec -T postgres sh -ec"* && "$*" == *"exec pg_dump "* ]]; then
  echo "Injected dump failure." >&2
  exit 1
fi
exec "$REAL_DOCKER" "$@"
EOF
chmod 700 "$tmp/docker"
if PATH="$tmp:$PATH" bash "$dir/backup.sh" "$project" "$env_file" "$root" "$recovery_record" "$proxy_record" > "$tmp/output" 2>&1; then
  echo "Backup accepted a failed dump." >&2; exit 1
fi
grep -q 'Injected dump failure' "$tmp/output"
grep -q 'Backup failed; incomplete files remain at' "$tmp/output"
docker inspect "$project-postgres-1" --format '{{json .NetworkSettings.Networks}}' \
  | jq -e --arg net "${project}_internal" 'has($net)' > /dev/null
[[ "$(docker inspect "$project-proxy-1" --format '{{.State.Running}}')" == true ]]
if docker inspect "${project}-backup-lock" > /dev/null 2>&1; then
  echo "Backup lock remains after failure." >&2; exit 1
fi
echo "Backup lock, volume guard and dump failure tests passed."
