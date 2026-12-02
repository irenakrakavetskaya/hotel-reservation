#!/usr/bin/env bash
set -euo pipefail

dir="$(cd "$(dirname "$0")" && pwd)"
root="$(mktemp -d)"
project=hotel-recovery-stage-test
backup="$root/$project-fixture"
mkdir "$backup"
cleanup() {
  rm -f -- "$backup/database.dump" "$backup/globals.sql" "$backup/reports_data.tar.gz" \
    "$backup/rabbitmq_data.tar.gz" "$backup/metadata" "$backup/SHA256SUMS" "$backup/COMPLETE"
  rmdir -- "$backup" "$root"
}
trap cleanup EXIT

for file in database.dump globals.sql reports_data.tar.gz rabbitmq_data.tar.gz; do
  printf 'fixture\n' > "$backup/$file"
done
write_metadata() {
  printf 'format=1\nproject=%s\nrecovery_point=%s\nrabbit_node=rabbit@staging-rabbit\n' \
    "$project" "$1" > "$backup/metadata"
  (cd "$backup" && sha256sum database.dump globals.sql reports_data.tar.gz rabbitmq_data.tar.gz metadata > SHA256SUMS)
}
expect_failure() {
  if "$@" > /dev/null 2>&1; then
    echo "Expected failure: $*" >&2
    exit 1
  fi
}

write_metadata 2026-01-01T00:00:00Z
expect_failure bash "$dir/check-backup-age.sh" "$project" "$root" 2026-01-01T01:00:00Z
printf 'complete\n' > "$backup/COMPLETE"
bash "$dir/check-backup-age.sh" "$project" "$root" 2026-01-01T17:59:59Z > /dev/null
expect_failure bash "$dir/check-backup-age.sh" "$project" "$root" 2026-01-01T18:00:00Z
expect_failure bash "$dir/check-backup-age.sh" "$project" "$root" 2025-12-31T23:59:59Z
printf 'corrupt\n' >> "$backup/database.dump"
expect_failure bash "$dir/check-backup-age.sh" "$project" "$root" 2026-01-01T01:00:00Z
echo "Backup age and integrity tests passed."
