#!/usr/bin/env bash
set -euo pipefail

[[ $# == 1 && -d "$1" ]] || { echo "Usage: bash verify-backup.sh BACKUP_DIRECTORY" >&2; exit 1; }
script_dir="$(cd "$(dirname "$0")" && pwd)"
cd "$1"
[[ -f COMPLETE && "$(cat COMPLETE)" == complete ]] || { echo "Backup is incomplete." >&2; exit 1; }
[[ -f SHA256SUMS ]] || { echo "Backup checksums are missing." >&2; exit 1; }
format="$(sed -n 's/^format=//p' metadata)"
case "$format" in
  1) expected="$(printf '%s\n' database.dump globals.sql metadata rabbitmq_data.tar.gz reports_data.tar.gz)"; count=5 ;;
  2) expected="$(printf '%s\n' database.dump globals.sql metadata proxy.json rabbitmq_data.tar.gz recovery.json redis_data.tar.gz reports_data.tar.gz)"; count=8 ;;
  *) echo "Unsupported backup metadata." >&2; exit 1 ;;
esac
actual="$(awk 'NF == 2 && $1 ~ /^[a-f0-9]{64}$/ && $2 !~ /\// { print $2 }' SHA256SUMS | LC_ALL=C sort)"
[[ "$actual" == "$expected" && "$(wc -l < SHA256SUMS)" -eq "$count" ]] \
  || { echo "Backup checksum manifest is invalid." >&2; exit 1; }
sha256sum --check --status SHA256SUMS || { echo "Backup checksum verification failed." >&2; exit 1; }
[[ "$(grep -c "^format=$format$" metadata)" -eq 1 && "$(grep -c '^rabbit_node=rabbit@staging-rabbit$' metadata)" -eq 1 ]] \
  || { echo "Unsupported backup metadata." >&2; exit 1; }
if [[ "$format" == 1 ]]; then
  echo "Legacy format-1 backup: Redis and recovery-set association are absent; operator review is required." >&2
else
  python3 "$script_dir/recovery-metadata.py" snapshot recovery.json
  [[ "$(jq -r '.project' recovery.json)" == "$(sed -n 's/^project=//p' metadata)" ]] \
    && [[ "$(jq -r '.recovery_point' recovery.json)" == "$(sed -n 's/^recovery_point=//p' metadata)" ]] \
    || { echo "Recovery metadata does not match the snapshot." >&2; exit 1; }
  jq -e --slurpfile recovery recovery.json \
    '.source_commit == $recovery[0].release_commit and .backend_image == $recovery[0].backend_image and .proxy_image == $recovery[0].proxy_image' \
    proxy.json > /dev/null || { echo "Proxy record does not match recovery metadata." >&2; exit 1; }
  for volume in reports_data rabbitmq_data; do
    python3 "$script_dir/validate-archive.py" "$volume.tar.gz"
  done
  python3 "$script_dir/validate-archive.py" redis_data.tar.gz dump.rdb
fi
echo "Backup files and checksums verified; restore testing is still required."
