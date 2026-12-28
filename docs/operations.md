# Operations

This document describes the operational behavior of the Docker Compose environment and application components.

The Compose commands below assume the optional `dc` alias documented in the
[README](../README.md) and a repository-root working directory.

## Docker Compose lifecycle

Start the stack:

```bash
dc up -d
```

Rebuild images when Dockerfiles, dependency manifests or baked configuration change:

```bash
dc up -d --build
```

Stop the stack:

```bash
dc down
```

### Migration service

The one-shot `migrate` service:

1. Waits for PostgreSQL.
2. Synchronizes Composer dependencies into the persistent `backend_vendor` volume.
3. Clears Symfony's cache.
4. Applies pending Doctrine migrations.
5. Provisions the read-only report database role.

Dependent services start only after successful completion.

Each `up` runs the migration service again; Doctrine applies only new migrations.

Existing running services are not stopped while migrations run. Migrations must remain compatible with the currently running application.

## Database provisioning

Compose automatically applies migrations and runs the report-reader seed.

The seed:

- Updates the reader role password from `REPORT_DB_PASSWORD`.
- Grants `SELECT` on `public.reservation`.

Set `REPORT_DB_USER` and `REPORT_DB_PASSWORD` consistently for the migrate service and report worker.

After changing them, rerun:

```bash
dc up -d
```

The database provisioning account needs permission to create or alter the reader role and grant access.

The report worker uses the read-only role.

## Redis monitoring

Run the on-demand health and metrics check:

```bash
dc exec backend \
  php bin/console app:redis:status
```

The command reports:

- Redis connection failures.
- Used and maximum memory.
- Keyspace hits and misses.
- Cumulative hit rate.

It exits unsuccessfully when Redis cannot be reached and warns when configured `maxmemory` usage reaches 85%.

A `maxmemory` value of zero means Redis has no configured limit.

Metrics cover the entire Redis server, including scheduler and rate-limiter operations, not just application cache requests.

The check is on-demand; it does not provide automatic alerts or historical graphs.

Redis also supports rate limiting and scheduler state. Cache generations are incremented atomically. Inventory invalidation happens after committed changes, so rolled-back room changes do not publish uncommitted inventory.

If the scheduler reports a checkpoint-save failure, inspect recent scheduler and Redis logs and check Redis connectivity and capacity before restarting the consumer. Do not flush Redis or delete the scheduler checkpoint to silence the error: the checkpoint controls catch-up of missed jobs.

## Logs

Compose copies service output to:

```text
logs/compose-<project>.log
```

The default file is:

```text
logs/compose-docker.log
```

The file is Git-ignored and readable by the owner of the `logs/` directory.

The collector includes backend, frontend, report worker, scheduler, broker, database, proxy and other Compose service output.

Browser console messages and Docker daemon logs are not included.

### Log rotation

Defaults:

- Maximum size: 10 MiB.
- Numbered backups: 3.

Set `LOG_MAX_BYTES` to a positive byte limit to change the rotation threshold.

A single oversized line can exceed the limit. The collector starts at the end of Docker's retained logs, so it does not replay old entries on restart. Messages produced while the collector is stopped are not copied to the file; they remain available through Docker while retained.

Logs may contain sensitive data. Restrict access and do not commit or share them.

### Docker socket access

The collector mounts the Docker socket. Even with a read-only socket mount, this grants broad control over Docker and potentially the host.

Use this development setup only on a trusted host.

Inspect collector failures:

```bash
dc logs log-collector
```

## Report processing

The report workflow uses:

- Symfony outbox.
- Scheduler.
- RabbitMQ.
- Go PDF worker.
- Symfony results consumer.
- Shared `reports_data` volume.

The scheduler publishes pending outbox entries every 10 seconds.

The worker generates PDF files, and the results consumer updates report status:

- `pending`
- `processing`
- `done`
- `failed`

The API mounts report storage read-only.

The local Compose stack supplies development defaults for:

- `RABBITMQ_USER`
- `RABBITMQ_PASSWORD`
- `REPORT_DB_USER`
- `REPORT_DB_PASSWORD`

Configure unique credentials for deployment.

RabbitMQ's AMQP port is bound to localhost by default.

## Centrifugo and WebSocket notifications

After committed report changes, Symfony sends best-effort invalidations to Centrifugo.

Browsers receive notifications over WebSockets and fetch authoritative report state over HTTP. The page also reconciles every 30 seconds and on reconnection.

The connection token expires after two minutes.

Existing WebSocket tokens remain usable until expiry after logout or a role change. Token refresh checks current API authorization. Immediate revocation requires an additional disconnect/revocation mechanism.

The local Centrifugo allowed origin follows `HTTP_PORT`.

If using another hostname or HTTPS, set `CENTRIFUGO_ALLOWED_ORIGINS` to the exact public browser origin.

For deployment:

- Use distinct strong `CENTRIFUGO_API_KEY` and `CENTRIFUGO_TOKEN_SECRET` values.
- Keep Centrifugo's HTTP API private to the Compose network.
- Expose only its WebSocket route through Nginx.

## Optional data maintenance

Backfill inventory:

```bash
dc exec backend \
  php bin/console app:inventory:prepopulate --backfill
```

Recompute rates:

```bash
dc exec backend \
  php bin/console app:rates:recompute
```

Room-type creation and base-price changes also compute rates synchronously.
An incomplete inventory window is logged: a base-price change reprices existing
inventory days and removes stale rates for missing days, while the scheduled
job skips that room type. Backfill inventory and rerun rate recomputation to
restore the missing dates.

Seed demo data:

```bash
dc exec backend \
  php bin/console app:demo:seed
```

The demo seed is repeatable and adds demo users, hotels, rooms, inventory, rates and four reservations without deleting existing records.

It requires the Redis extension.

## Recovery

The isolated local staging backup and recovery drill is documented in [staging-recovery.md](staging-recovery.md).

It does not enable production deployment or provide off-host backups.

Production still requires independently tested backups, restoration, monitoring, health checks and an approved rollback/database-recovery procedure.