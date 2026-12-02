#!/usr/bin/env bash
set -euo pipefail

[[ $# == 2 || $# == 3 ]] || { echo "Usage: bash check-backup-age.sh STAGING_PROJECT BACKUP_DIRECTORY [NOW_UTC]" >&2; exit 1; }
project="$1"
root="$2"
[[ "$project" =~ ^hotel-recovery-stage-[a-z0-9]+$ && "$root" == /* && -d "$root" ]] \
  || { echo "Invalid project or backup directory." >&2; exit 1; }
now="$(date -u -d "${3:-now}" +%s)" || { echo "Invalid current time." >&2; exit 1; }
script_dir="$(cd "$(dirname "$0")" && pwd)"
latest=0
shopt -s nullglob
for backup in "$root/$project"-*; do
  [[ -d "$backup" && -f "$backup/COMPLETE" ]] || continue
  if ! bash "$script_dir/verify-backup.sh" "$backup" > /dev/null; then
    echo "Completed backup failed verification: $backup" >&2
    exit 1
  fi
  [[ "$(grep -c "^project=$project$" "$backup/metadata")" == 1 ]] \
    || { echo "Backup project does not match: $backup" >&2; exit 1; }
  recovery_point="$(sed -n 's/^recovery_point=//p' "$backup/metadata")"
  [[ "$recovery_point" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] \
    || { echo "Invalid recovery point: $backup" >&2; exit 1; }
  timestamp="$(date -u -d "$recovery_point" +%s)" || exit 1
  (( timestamp <= now )) || { echo "Backup recovery point is in the future: $backup" >&2; exit 1; }
  (( timestamp > latest )) && latest="$timestamp"
done
(( latest > 0 )) || { echo "No verified complete backup exists for $project." >&2; exit 1; }
age=$((now - latest))
(( age < 18 * 3600 )) || { echo "Backup is stale: recovery point is $age seconds old." >&2; exit 1; }
echo "Latest verified backup recovery point is $age seconds old."
