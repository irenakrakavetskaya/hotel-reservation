# Local staging recovery

This is a **local staging drill**, not a production runbook. Do not use it
against development, production, or an existing restore target. The operator
must have exclusive control of the staging project throughout backup and
restore: do not run other Docker, database or administrative commands against
it, attach containers to its network or volumes, or allow external writers.
The project lock coordinates only invocations of the backup script; it cannot
prevent a privileged operator from bypassing this boundary.

The staging Compose stack uses its own credentials, keys, networks and volumes.
Protect its environment file and backups: PostgreSQL globals contain role
password hashes, and the database and broker contain application data. Use a
private directory owned by the operator with mode `700`. Backups are retained
without automatic deletion; local copies are not off-host protection.

Format-2 snapshots include Redis and non-secret release/recovery identifiers,
but do **not** contain JWT keys, TLS certificates or the environment file.
Separately protect and retain
the exact JWT key pair and passphrase, TLS certificate and key, application,
database, report-reader, RabbitMQ/Erlang and Centrifugo secrets, and compatible
backend, frontend, worker and proxy image digests. Record their versions,
configuration and migration compatibility alongside each snapshot without
putting secret values into the snapshot metadata. Verify that the external
copies and matching images remain available before a drill. An external
secret store and off-host backups have not been established by this guide.

Redis contains application cache and the scheduler's stateful history. The
backup requires RDB persistence in `/data/dump.rdb` with AOF disabled; it
stops writers, runs and verifies a synchronous save, stops Redis and archives
the volume. Other persistence configurations are rejected. After restoration,
reconcile missed inventory, rate and outbox jobs and report work, plus stale
locks and replay risks, before starting consumers. A saved Redis volume is not
proof that all restored state is safe or that application recovery succeeds.

The staging database uses the PostgreSQL 18 image with its volume mounted at
`/var/lib/postgresql`. This backup is a logical dump, not a physical copy of
that volume. Any future physical-volume recovery must use the matching
PostgreSQL major version and its expected data-directory layout.

## Snapshot

Before running a backup, prepare an access-controlled **non-secret** recovery
record with the following exact JSON fields. Replace every placeholder:

```json
{
  "format": 2,
  "project": "hotel-recovery-stage-example",
  "recovery_set_id": "recovery-set-version",
  "secrets_bundle_version": "secrets-version",
  "configuration_version": "configuration-version",
  "compose_revision": "40-lowercase-hex-commit",
  "release_commit": "40-lowercase-hex-commit",
  "backend_image": "ghcr.io/irenakrakavetskaya/hotel-reservation/backend@sha256:64-lowercase-hex",
  "frontend_image": "ghcr.io/irenakrakavetskaya/hotel-reservation/frontend@sha256:64-lowercase-hex",
  "worker_image": "ghcr.io/irenakrakavetskaya/hotel-reservation/report-worker@sha256:64-lowercase-hex",
  "proxy_image": "ghcr.io/irenakrakavetskaya/hotel-reservation/staging-proxy@sha256:64-lowercase-hex",
  "schema_sha256": "64-lowercase-hex"
}
```

Identifiers use only letters, digits, `.`, `_` or `-` and are at most 128
characters. Record the current Compose Git commit, not a mutable branch name.
The schema digest is the SHA-256 of the sorted migration-version output
(`SELECT version FROM doctrine_migration_versions ORDER BY version`, one
version and newline per row), reviewed against the selected backend release.
Its presence alone does not prove schema compatibility: an operator must
review and approve that mapping. The snapshot records the observed migration
versions and verifies their digest against this reviewed value. No secret values or secret-store paths belong
in the record. Retain the matching CI-produced `staging-proxy.json` and
authenticate GitHub CLI and registry access so proxy provenance can be checked.
The selected images must already be running by digest. Running Compose
configuration hashes must match the selected environment; recreating a
service is necessary after changing its configuration. A missing or mismatched
record, image, attestation or migration state stops the backup.

From the repository root, replace the example paths and project name:

```sh
bash docker/staging/backup.sh hotel-recovery-stage-example \
  /absolute/path/staging.env /absolute/path/private-backup-directory \
  /absolute/path/recovery-record.json /absolute/path/staging-proxy.json
bash docker/staging/verify-backup.sh /absolute/path/private-backup-directory/COMPLETE-BACKUP
bash docker/staging/check-backup-age.sh hotel-recovery-stage-example \
  /absolute/path/private-backup-directory
```

Only a directory with a `COMPLETE` marker and valid checksums is a completed
backup. The script stops application services and the broker, checks for
unexpected containers, connections and volume users, and disconnects
PostgreSQL from the staging network while dumping it. It then snapshots the
stopped broker, report and Redis volumes, restores network connectivity and resumes
services. Failed output stays incomplete. If the script or host is killed,
the project may remain stopped, the database disconnected and the named
`<project>-backup-lock` container present. The operator must inspect and
recover the exact project, verify no backup is still running, and remove only
that stale lock container before retrying. Do not delete incomplete or complete
backups automatically.

Take a verified snapshot before any future staging deployment, and stop if it
fails or is stale. A checksum proves integrity, not restorability.
New snapshots also check gzip and tar readability and reject links, special
files and unsafe archive paths. These checks require Python 3, gzip and tar
on the operator's host. Format-2 verification checks the metadata, archive
structure and checksums; format-1 verification checks checksums only and warns
that Redis and recovery-set association are absent. A legacy restore requires
an explicit operator decision about those missing dependencies.
Archive checks and `pg_restore --list` do not prove that a restore will work,
or authenticate the backup.
Neither the format-2 restore procedure nor real CI proxy attestation
verification has yet been exercised. Verify both with a published release in
a fresh isolated project before relying on them for recovery. The encoded AMQP
credentials have been checked with both client parsers, but authentication
against a real broker still needs an isolated integration test.
The focused checks are `bash docker/staging/test-backup-age.sh` and
`bash docker/staging/test-backup-guards.sh PROJECT ENV_FILE BACKUP_DIRECTORY RECOVERY_RECORD PROXY_RECORD`.
The guard test deliberately interrupts the supplied isolated staging project
and leaves its injected failed backup incomplete; never run it on a live
environment.

## Schedule and local alerts

The following are **examples**, not installed services. Create four files in
`~/.config/systemd/user/`, replacing every `/absolute/path` and the project
name with the actual staging values. Paths in `ExecStart` must be absolute
and contain no spaces. The operator must have Docker access. Do not put
credentials in the unit files or journal.

`hotel-staging-backup.service`:

```ini
[Unit]
Description=Coordinated local staging backup

[Service]
Type=oneshot
ExecStart=/usr/bin/bash /absolute/path/hotel/docker/staging/backup.sh hotel-recovery-stage-example /absolute/path/staging.env /absolute/path/private-backup-directory /absolute/path/recovery-record.json /absolute/path/staging-proxy.json
```

`hotel-staging-backup.timer`:

```ini
[Unit]
Description=Local staging backup every 12 hours

[Timer]
OnCalendar=*-*-* 00,12:00:00 UTC
Persistent=true
Unit=hotel-staging-backup.service

[Install]
WantedBy=timers.target
```

`hotel-staging-age.service`:

```ini
[Unit]
Description=Check local staging backup age

[Service]
Type=oneshot
ExecStart=/usr/bin/bash /absolute/path/hotel/docker/staging/check-backup-age.sh hotel-recovery-stage-example /absolute/path/private-backup-directory
```

`hotel-staging-age.timer`:

```ini
[Unit]
Description=Check local staging backup age hourly

[Timer]
OnCalendar=hourly
Persistent=true
Unit=hotel-staging-age.service

[Install]
WantedBy=timers.target
```

After review, use `systemctl --user daemon-reload` and
`systemctl --user enable --now hotel-staging-backup.timer hotel-staging-age.timer`.
Check both service statuses and
`journalctl --user -u hotel-staging-backup.service -u hotel-staging-age.service`.
A failed backup or a missing, invalid, future-dated or at-least-18-hour-old
verified recovery point fails its service and writes an error to the journal.
This is **not email or push notification**: the operator must monitor it.
Timers require a running user manager; user lingering and host uptime must be
configured and verified separately. A stopped host or unread journal cannot
alert an operator, and a failed backup needs immediate intervention.

## Restore into a fresh isolated staging project

These are manual steps, not an automatic restore. Review the backup and
expected data loss first; actual data-loss recovery requires approval from an
authorized admin or staff member. Never reuse an existing project, database,
network or volume. Keep the source broker and its recovered clone on separate
networks, despite the identical RabbitMQ node name.

1. Select and verify a complete backup with `verify-backup.sh`. For format 2,
   verify the retained `proxy.json` against its recorded backend and proxy
   digests with `verify-proxy.sh`, and confirm matching secret/configuration
   versions and image availability. For format 1 explicitly review and
   authorize the missing association and Redis reconstruction. Create a new
   private runtime directory and two environment files for the new project:
   one normal staging file with compatible recovered database and broker
   credentials and isolated JWT/TLS files, and one bootstrap file identical
   except for a **new PostgreSQL superuser name absent from `globals.sql`**.
   Use a separate unused loopback HTTPS port. The bootstrap user avoids a
   collision when restoring the original roles. Do not print environment files
   or globals. For a synthetic clone, credentials may match the source only
   because the networks and data are isolated; do not reuse production keys.
2. Confirm there are no existing containers, networks or volumes for the
   selected new project, including volumes with matching names but no Compose
   labels. From the repository root, set the following variables to the
   **reviewed absolute paths and fresh project name**:

   ```sh
   project=hotel-recovery-stage-example
   runtime=/absolute/path/new-private-runtime
   backup=/absolute/path/private-backup-directory/COMPLETE-BACKUP
   boot=(docker compose --project-name "$project" --env-file "$runtime/bootstrap.env" -f docker/staging/compose.yml)
   app=(docker compose --project-name "$project" --env-file "$runtime/staging.env" -f docker/staging/compose.yml)
   ```

   Use a lower-case project suffix containing only letters and digits.
   Verify all four target volume names are absent before proceeding. If any
   resource already exists or any check is ambiguous, stop. Before starting
   Compose, create the four confirmed-absent volumes:

   ```sh
   for volume in postgres_data reports_data rabbitmq_data redis_data; do
     if docker volume inspect "${project}_${volume}" > /dev/null 2>&1; then
       echo "Target volume already exists: ${project}_${volume}" >&2
       exit 1
     fi
     docker volume create --label "com.docker.compose.project=$project" \
       --label "com.docker.compose.volume=$volume" "${project}_${volume}" || exit 1
   done
   ```
3. Start only fresh PostgreSQL with
   `"${boot[@]}" up -d --no-deps --wait postgres`. Restore the globals
   and custom-format dump, stopping on any error:

   ```sh
   "${boot[@]}" exec -T postgres sh -ec 'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -h 127.0.0.1 -U "$POSTGRES_USER" -d postgres -v ON_ERROR_STOP=1' < "$backup/globals.sql" || exit 1
   "${boot[@]}" exec -T postgres sh -ec 'export PGPASSWORD="$POSTGRES_PASSWORD"; exec pg_restore -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" --exit-on-error' < "$backup/database.dump" || exit 1
   ```

4. Restore the archives to the pre-created target volumes while no service
   uses them. First verify their origin and validate all archives; do not
   extract untrusted archives as root. Verify ownership and emptiness again
   immediately before extraction:

   ```sh
   volumes=(reports_data rabbitmq_data)
   if grep -qx 'format=2' "$backup/metadata"; then volumes+=(redis_data); fi
   for volume in "${volumes[@]}"; do
     python3 docker/staging/validate-archive.py "$backup/$volume.tar.gz" || exit 1
     [[ "$(docker volume inspect "${project}_${volume}" --format '{{index .Labels "com.docker.compose.project"}}')" == "$project" ]] || exit 1
     [[ "$(docker volume inspect "${project}_${volume}" --format '{{index .Labels "com.docker.compose.volume"}}')" == "$volume" ]] || exit 1
     [[ -z "$(docker ps -aq --filter "volume=${project}_${volume}")" ]] || exit 1
     docker run --rm --network none --mount "type=volume,source=${project}_${volume},target=/target,readonly" postgres:18-alpine sh -ec 'test -z "$(ls -A /target)"' || exit 1
     docker run --rm -i --network none --mount "type=volume,source=${project}_${volume},target=/target" postgres:18-alpine tar -xzf - --numeric-owner -C /target < "$backup/$volume.tar.gz" || exit 1
   done
   "${app[@]}" up -d --no-deps --wait redis
   "${app[@]}" up -d --no-deps rabbitmq
   "${app[@]}" exec -T rabbitmq rabbitmqctl await_startup --timeout 120
   "${app[@]}" exec -T rabbitmq rabbitmqctl list_queues name messages_ready messages_unacknowledged
   ```

   For a format-1 recovery, Redis is newly created and empty and scheduling
   must be reconstructed before resuming consumers. For format 2, inspect
   restored scheduler state and reconcile stale locks and replayed jobs.
   The bootstrap PostgreSQL user remains a
   superuser in this disposable target and is used by its container health
   check; keep its credentials private and remove the entire isolated target
   after the drill. Inspect migration state, inventory
   `check_room_count`, reservation data, original roles and read-only report
   reader grants; confirm the API user can read completed PDFs. Compare
   pending/processing reports and outbox rows with the restored queues.
   Ambiguous, missing or duplicate work needs explicit operator reconciliation;
   do not blindly republish or start consumers.
5. After reconciliation, start compatible application services without
   automatically running migrations:

   ```sh
   "${app[@]}" up -d --no-deps backend frontend scheduler reports-results report-worker centrifugo proxy
   ```

   Verify HTTPS using the local trusted certificate, private readiness, public
   denial of `/internal/health`, API/frontend, scheduler, broker, report
   generation/results/PDF access and WebSocket routing. Record recovery point,
   write downtime, restore duration, limitations and authorization. A database
   restore does not imply an application rollback is schema-compatible.

## Manual release records

Store one access-controlled local record per successful staging release in a
private operator-owned directory outside the repository. Record environment,
full commit, all four immutable image references, successful CI run and
attempt, compatible configuration version, applied migrations/schema state
and deployment time. Preserve the matching manifest beyond Actions artifact
expiry. Before a future manual deployment, compare against the current record,
verify all four images remain pullable, check schema/configuration
compatibility and take a fresh backup. An older release requires a recorded
reason and explicit authorization. This is a manual checklist, not enforced
stale-release protection or an immutable audit log. No production deployment
is enabled.

## Local drill evidence

The following drill predates format 2. It does not validate the current Redis
archive, proxy provenance checks, or revised restore procedure.

On 2026-12-02, a synthetic staging snapshot at 09:44:28 UTC paused writes
from 09:43:38 to 09:45:10 (92 seconds). A fresh isolated restore started at
09:45:25 and reached report completion at 09:47:14 (109 seconds); backup age
at completion was 166 seconds. PostgreSQL globals, 10 migrations, the
integer inventory constraint, read-only report-reader grants, a completed
PDF, a pending report and one persistent broker message were restored.
The synthetic message was replayed, including duplicate delivery, and the
report reached `done` with a readable PDF. HTTPS, public health denial,
private readiness, a WebSocket upgrade, and a later authenticated
registration/login/report/PDF flow passed. The queued fixture used a
separate durable test queue; this did not prove in-flight delivery recovery or
production-scale RPO/RTO. A forced dump failure also left an incomplete backup
and resumed the staging network and services.
