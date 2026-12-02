#!/usr/bin/env bash
set -euo pipefail

[[ $# == 1 && -d "$1" ]] || { echo "Usage: bash verify-backup.sh BACKUP_DIRECTORY" >&2; exit 1; }
cd "$1"
[[ -f COMPLETE && "$(cat COMPLETE)" == complete ]] || { echo "Backup is incomplete." >&2; exit 1; }
[[ -f SHA256SUMS ]] || { echo "Backup checksums are missing." >&2; exit 1; }
expected="$(printf '%s\n' database.dump globals.sql metadata rabbitmq_data.tar.gz reports_data.tar.gz)"
actual="$(awk 'NF == 2 && $1 ~ /^[a-f0-9]{64}$/ && $2 !~ /\// { print $2 }' SHA256SUMS | LC_ALL=C sort)"
[[ "$actual" == "$expected" && "$(wc -l < SHA256SUMS)" -eq 5 ]] \
  || { echo "Backup checksum manifest is invalid." >&2; exit 1; }
sha256sum --check --status SHA256SUMS || { echo "Backup checksum verification failed." >&2; exit 1; }
[[ "$(grep -c '^format=1$' metadata)" -eq 1 && "$(grep -c '^rabbit_node=rabbit@staging-rabbit$' metadata)" -eq 1 ]] \
  || { echo "Unsupported backup metadata." >&2; exit 1; }
echo "Backup files and checksums verified; restore testing is still required."
