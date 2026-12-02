# Hotel Reservation System

A modular hotel reservation platform for browsing hotels and rooms, checking availability, booking stays, processing mock payments, and managing inventory.

## Stack

- Backend: Symfony 8, PHP 8.5, Doctrine ORM
- Database: PostgreSQL 18
- Cache: Redis 7
- Frontend: Next.js 16, React 19, TypeScript
- Proxy: Nginx
- Reports: RabbitMQ and a Go PDF worker
- Report notifications: Centrifugo WebSockets
- Deployment: Docker Compose, GitLab CI and GitHub Actions

The backend is organized as a Symfony modular monolith. Domain code lives under
`backend/src/Domain/{Hotel,Reservation,Rate,Payment,User,Report}`.

## GitLab CI

The pipeline in [`.gitlab-ci.yml`](./.gitlab-ci.yml) runs `lint → test → build → deploy`.
Merge requests get their own pipelines; duplicate branch pipelines are
suppressed for pushes when an open merge request already exists. On other
branches and merge requests, backend and frontend lint/test jobs are selected
by changed paths; both areas are checked on the default branch and tags.

- Backend checks use PHP 8.5. PHPUnit runs against the PostgreSQL 18 service
  and the dedicated `hotel_reservations_test` database. A separate Redis service
  runs the atomic cache-version integration test.
- Frontend lint and tests use Node 22. The frontend Docker image also defaults
  to Node 22.
- Docker images are built and pushed only on the default branch and tags. They
  are tagged with the short commit SHA or Git tag; `latest` is updated only on
  default-branch builds.
- Staging and production deployment jobs are manual placeholders. They do not
  deploy to a server; if run, they fail with a clear not-configured message
  and do not block the rest of the pipeline.

Before real deployment is enabled, choose and provision a deployment target,
set its real environment URLs, and replace both placeholder scripts with the
target-specific deployment mechanism. Configure deployment credentials as
protected GitLab CI/CD variables (prefer environment-scoped variables and file
variables where appropriate), not in source or in the images. The deployment
must provide the runtime settings listed in `.gitlab-ci.yml`, pull the
commit/tag-specific images, and define database migration, health-check, and
rollback procedures. Keep production manual-gated until a rollback approach
has been agreed.

## GitHub Actions

The GitHub Actions CI workflow runs backend, frontend and Go worker checks on
pull requests, branch pushes and tags. On successful `master` and tag builds,
it publishes backend, frontend and report-worker images to GHCR. Default-branch
images have `commit-<full SHA>` tags; the current branch tip also receives
`latest`. Tag builds use
`release-<Git tag>` and do not update `latest`. Invalid or overlong Git tags
fail the build rather than being silently rewritten.
Publishing is serialized per ref without canceling an active build; GitHub
may replace an older pending build for that same ref.

Each successful build uploads a `release-images-<run ID>-<attempt>` artifact
containing the tested commit and immutable image digests. Configure the
repository's GitHub Actions and GHCR package permissions before publishing.
`NEXT_PUBLIC_API_URL` is an optional repository variable, defaulting to `/v1`;
the build sets `AUTH_COOKIE_SECURE=true`.

The reusable deployment workflow is not called by CI. Its separate `staging`
and `production` jobs deliberately fail without contacting a host. Their
shared concurrency group prevents simultaneous deployments; GitHub may replace
an older pending run.

To validate a release without deploying:

1. Make sure [the manual validation workflow](./.github/workflows/validate-release.yml)
   exists on the default branch. Find a completed successful **CI** push run
   for the release and download its `release-images-<run ID>-<attempt>` artifact.
2. In GitHub Actions, choose **Validate release** and **Run workflow**. For
   `release` mode, select a branch or tag resolving to the artifact's commit
   and containing the validation workflows and script. Enter the environment,
   CI run ID, commit, and the three image references from `release-images.json`.
   To validate an older release, select `master`, choose `rollback` and provide
   a single-line reason of 10–500 characters. The target must be an older
   ancestor of the current `master` tip and have its own successful CI push
   run and matching, unexpired artifact. Do not put secrets in the reason.
3. Check the validation result. It checks the selected ref, repository-specific
   image names and digests, the CI run and its current-attempt manifest.
   The manual caller always skips both deployment jobs and accesses no
   deployment secrets or host. Invalid or unavailable artifacts fail validation.
   Rollback attempts record the actor, reason, target and result in the run
   summary. This audit is subject to GitHub Actions retention.

This is not a deployment or cryptographic attestation. A successful CI run and
manifest do not establish that an arbitrary tag points to a trusted commit;
tag ancestry or equivalent protection is still required before deployment.
The workflow does not verify GitHub environment protections, verify image
pullability, prove that the target was previously deployed, or prevent stale
deployments. Rollback validation is not rollback approval or deployment.

Run the local validation checks with `bash .github/tests/validate-release.sh`
(requires Bash and `jq`).

For the isolated local staging backup and recovery drill, see
[staging-recovery.md](./docs/staging-recovery.md). It does not enable
production deployment or provide off-host backups.

### Setting up GitHub deployment

These are **future setup and implementation steps**, not commands that can be
run against the current placeholder. Do not remove its failing steps or connect
it to CI until the deployment procedure and safeguards have been reviewed.

1. **Prepare the targets.** Provision separate staging and production
   credentials, databases, volumes, networks, Compose project names and
   deployment paths, even if they share a VM. Install Docker Compose and set
   up a separately reviewed production configuration: TLS reverse proxy,
   backend, frontend, scheduler, report-results consumer, report worker,
   PostgreSQL, Redis, RabbitMQ and Centrifugo. Do not use the development
   `docker/docker-compose.yml` unchanged. Keep database, broker, Redis and
   Centrifugo API ports private; configure HTTPS, WebSocket routing and
   matching backend public assets. The worker currently disables PostgreSQL
   TLS, so use a trusted private network or first change and review its
   transport security.
2. **Provision runtime configuration and recovery.** Supply
   `APP_ENV=prod`, `APP_SECRET`, `DATABASE_URL`, `REDIS_URL`,
   `JWT_PASSPHRASE` and mounted JWT keys, `MESSENGER_REPORT_TRANSPORT_DSN`,
   `REPORTS_DIR`, `CENTRIFUGO_URL`, `CENTRIFUGO_API_KEY`,
   `CENTRIFUGO_TOKEN_SECRET` and `CENTRIFUGO_ALLOWED_ORIGINS`. Configure the
   worker's AMQP and database settings and the frontend's `API_SERVER_URL`,
   `NEXT_PUBLIC_API_URL` and `AUTH_COOKIE_SECURE=true`; keep the frontend
   runtime and build-time API URLs consistent. Use unique secrets, not
   development defaults. Provision a read-only report database role and
   persistent report storage readable by PHP-FPM, with the API mount
   read-only. Configure monitoring and health checks, test backups and
   restoration, and agree on a rollback and database recovery procedure.
   Verify that the VM can pull all three GHCR images using credentials valid
   for subsequent pulls; do not rely on a temporary workflow token.
3. **Configure GitHub environments.** In repository settings, create
   `staging` and `production` under **Environments**. For each, set deployment
   branch/tag restrictions and required reviewers where supported. Verify
   these protections are available for the repository's plan and visibility:
   a workflow environment reference alone does not configure protection.
   Production approval must be independent of staging; if reliable approval
   is unavailable, keep automated deployment disabled and use a separately
   authorized manual procedure.
4. **Configure SSH.** In each GitHub environment, add secrets `SSH_HOST`,
   `SSH_USER`, `SSH_PRIVATE_KEY` and `SSH_KNOWN_HOSTS`, and add variable
   `DEPLOY_PATH`. Install the corresponding public key on the target and verify
   the host-key fingerprint through an independent trusted channel before
   storing the known-hosts entry. Do not trust unverified `ssh-keyscan` output
   or put credentials in the repository, workflow arguments or logs.
5. **Implement and review
   [`.github/workflows/deploy.yml`](./.github/workflows/deploy.yml).**
   - Retain the environment allow-list and the environment attached to each
     deployment job. Read the environment-scoped secrets and variable from the
     job; they are not supplied automatically by the caller's environment.
   - Retain validation of the `commit`, `backend_image`, `frontend_image`,
     `worker_image` and CI run ID against the successful run's manifest.
     Add the remaining trusted-release and stale-release checks before
     deployment; do not deploy `latest` or interpolate untrusted inputs into
     shell commands.
   - Replace each failing placeholder with the reviewed deployment procedure:
     configure SSH with strict host-key checking and restricted key
     permissions, pull the exact digests, run the reviewed one-shot
     migration/provisioning step, then update the intended services. The
     scheduler and results consumer must use the backend digest. Migrations
     must remain compatible with the running version.
   - Check readiness and safe smoke tests for the API, frontend, scheduler,
     report generation/results and WebSocket routing. On failure, stop and
     follow the approved recovery procedure; preserve persistent data and do
     not automatically reverse migrations or restore a database.
   - Keep active deployments from being canceled and serialize all deployments
     sharing a target. The current shared group is conservative across both
     environments; GitHub can replace an older pending run. Decide whether
     that behavior is acceptable and prevent an older approved run from
     overwriting a newer release.
6. **Connect and verify.** Only after review, add an approved caller for the
   reusable workflow after the successful tests and image build in
   [`.github/workflows/ci.yml`](./.github/workflows/ci.yml). Pass the tested
   commit and the three digest references from the validated release artifact;
   preserve environment approval and do not allow caller concurrency to cancel
   a deployment. Test rejection of invalid inputs and deployment failures,
   then perform a controlled staging deployment including a rollback exercise.
   Production requires its own approval. Keep GitLab CI until GitHub checks and
   staging have been verified and a separate cutover is approved.


## Run With Docker

For the first run, build and start the services from the repository root:

```bash
docker compose -f docker/docker-compose.yml up -d --build
```

On subsequent runs, start the existing images with:

```bash
docker compose -f docker/docker-compose.yml up -d
```

After a deployment or changes to a Dockerfile or dependency manifest, rebuild:

```bash
docker compose -f docker/docker-compose.yml up -d --build
```

The one-shot `migrate` service waits for PostgreSQL, synchronizes Composer
dependencies into the persistent `backend_vendor` volume, clears Symfony's
cache, applies pending migrations and provisions the read-only report database
role before the app and workers start. This keeps existing vendor volumes in
sync after dependency changes without deleting database volumes. Each `up` runs
the service again; Doctrine applies only new migrations. An error stops
dependent services from starting. Existing running services are not stopped
while migrations run, so deployments must use migrations compatible with the
currently running application.

Local Compose explicitly uses `APP_ENV=dev` and `APP_DEBUG=1`; the backend
image defaults to production with debugging off. Local database and RabbitMQ
credentials are passed as raw components and encoded when connection URLs
are constructed. Rebuild the backend and report-worker images after updating
this configuration. Empty credentials are not supported. Direct image users
may continue to provide full URLs, but must not supply both a URL and its raw
components. `DATABASE_URL` must be a complete URL, not a string containing
Symfony `%parameter%` placeholders.

The application is available at:

- Frontend: http://localhost:8090/
- API: http://localhost:8090/v1/
- PostgreSQL: `localhost:5432`
- Redis: `localhost:6379`

The HTTP port can be changed without editing the Compose file:

```bash
HTTP_PORT=8091 docker compose -f docker/docker-compose.yml up
```

For local HTTP development, keep the auth cookie non-secure:

```bash
AUTH_COOKIE_SECURE=false docker compose -f docker/docker-compose.yml up
```

Set `AUTH_COOKIE_SECURE=true` when serving the frontend over HTTPS.

## Logs

Compose automatically copies service output to `logs/compose-<project>.log`
(`logs/compose-docker.log` by default). The file is Git-ignored and readable
by the owner of the `logs/` directory. It includes backend, frontend, report
worker, scheduler, broker, database, proxy and other Compose service output;
browser console messages and Docker daemon logs are not included.

Logs rotate at 10 MiB by default, keeping three numbered backups. Set
`LOG_MAX_BYTES` to a positive byte limit to change the rotation threshold.
A single oversized line can exceed the limit. On collector restart, Docker's
retained service logs are replayed, so some lines can appear more than once.
Logs may contain sensitive data; restrict access and do not commit or share them.

The collector mounts the Docker socket. This grants it broad control over Docker
and potentially the host, even though the socket mount is read-only. Use this
development setup only on a trusted host. Existing `docker compose logs` output
remains available; inspect collector failures with:

```bash
docker compose -f docker/docker-compose.yml logs log-collector
```

## Redis Monitoring

Run an on-demand health and metrics check:

```bash
docker compose -f docker/docker-compose.yml exec backend php bin/console app:redis:status
```

The command reports connection failures, used and maximum memory, and Redis
keyspace hits, misses and their cumulative hit rate. It exits unsuccessfully
when Redis cannot be reached and warns when configured `maxmemory` usage
reaches 85%. A `maxmemory` of zero means Redis has no configured limit. Redis
metrics cover the whole server, including scheduler and rate-limiter operations,
not just application cache requests. These checks are on demand; they do not
provide automatic alerts or historical graphs.

Cache generations are incremented atomically in Redis. Inventory invalidation
happens after committed changes, so rolled-back room changes do not publish
uncommitted inventory. Redis remains important for rate limiting and scheduler
state as well as caching.

## Database Setup

Compose applies migrations and runs the report-reader seed automatically.
The seed updates the role's password from `REPORT_DB_PASSWORD` and grants
`SELECT` on `public.reservation`. Set `REPORT_DB_USER` and
`REPORT_DB_PASSWORD` consistently for the migrate service and report worker;
rerun `docker compose up -d` after changing them. The database provisioning
account needs permission to create or alter the reader role and grant access.

Optional data jobs:

```bash
docker compose -f docker/docker-compose.yml exec backend \
  php bin/console app:inventory:prepopulate --backfill

docker compose -f docker/docker-compose.yml exec backend \
  php bin/console app:rates:recompute
```

Seed deterministic demo data (safe to run repeatedly):

```bash
docker compose -f docker/docker-compose.yml exec backend \
  php bin/console app:demo:seed
```

The seed adds demo users, hotels, rooms, inventory, rates, and four reservations
without deleting existing records. It requires the Redis extension; use the
container if the host PHP runtime does not have it.

Demo credentials:

- Customer: `demo@example.com` / `demo-password`
- Staff: `staff@example.com` / `staff-password`

Generate JWT keys before testing login:

```bash
docker compose -f docker/docker-compose.yml exec backend \
  php bin/console lexik:jwt:generate-keypair
```

Stop the stack with:

```bash
docker compose -f docker/docker-compose.yml down
```

## Backend Development

Symfony loads the tracked `backend/.env` defaults automatically. For local
overrides, copy [`backend/.env.example`](./backend/.env.example) to
`backend/.env.local` and replace the placeholder credentials and secrets.
Use matching credentials for PostgreSQL, RabbitMQ and Centrifugo, and keep
`.env.local` uncommitted.

From `backend/`:

```bash
composer install
composer lint
```

Generate JWT keys and run `php bin/console doctrine:migrations:migrate` when
setting up the backend outside Docker. Backend integration tests truncate
tables and must use a dedicated `*_test` database; run `composer test` only
with `DATABASE_URL` pointing to that database. The Docker test command is
documented in [AGENTS.md](AGENTS.md).

The Redis integration test additionally requires `TEST_REDIS_URL` pointing
to an isolated Redis instance; it is skipped when that variable is unset.
The test uses uniquely named keys and does not flush Redis.

Git hooks live in `.githooks/`. Enable them once per clone:

```bash
git config core.hooksPath .githooks
```

`pre-commit` runs `composer lint` when backend files are staged and
`npm run lint` + `npm run typecheck` when frontend files are staged; `pre-push` runs
`composer test` (needs the `hotel_reservations_test` database) and `npm test`.
Backend commands require PHP 8.5 or later (below PHP 9) and installed Composer
dependencies. If host PHP is incompatible, `pre-commit` runs backend lint in a
Composer Docker container; Docker must be running. Other backend commands,
including the `pre-push` tests, still require a compatible host PHP.
Bypass with `--no-verify` when necessary.

## API and Authentication

### OpenAPI documentation

Staff and administrators can open `/admin/api-doc` while signed in. Symfony
verifies the session token and the current staff role before returning the
documentation. The UI serves bundled assets and fetches its schema through an
authorized same-origin proxy; direct backend access to
`/v1/admin/api-doc/openapi.json` also requires a staff bearer token.
Documentation responses are not cached.

The Twig bundle is a runtime dependency, so the documentation UI is available
in production installs as well as development. Its bundled Swagger UI assets
are served in offline mode rather than loaded from a third-party CDN.

Swagger's **Authorize** button accepts a separately obtained API bearer token.
It does not use or expose the frontend's HttpOnly session cookie, and the token
is not persisted by the UI. Interactive requests can make real changes; use
test accounts and data when appropriate.

After changing API controllers or DTOs, regenerate and check the committed
specification and frontend types:

```bash
cd backend && composer openapi:dump && cd ../frontend && npm run gen:api
```

CI checks `composer openapi:check` and `npm run check:api`. The committed
`openapi.json` is generated from backend metadata, so frontend type generation
does not require a running backend. Route and contract tests supplement these
checks; generated-file comparisons alone cannot prove the documentation matches
runtime behavior.

Authentication uses `POST /v1/auth/login` with `email` and `password`.
Public registration is available through
`POST /v1/auth/register` with `email`, `password`, and
`passwordConfirmation`. Passwords must be 8–255 characters. Registration
always creates `ROLE_USER`; staff and admin roles are provisioned by trusted
administrators. Login is limited to five failed attempts per minute per
username and IP; registration is limited to ten requests per 15 minutes per client IP.
Registration returns 429 with `Retry-After` when limited. Both limiters use
the app cache (Redis).

`ROLE_ADMIN` inherits `ROLE_STAFF`. Admins can manage roles using
`GET /v1/admin/users?search&limit&offset` and
`PUT /v1/admin/users/{id}/roles` with `{"roles":["ROLE_STAFF"]}`. The last
admin cannot be demoted (409). Bootstrap the first admin with
`php bin/console app:user:promote <email> --role=ROLE_ADMIN`. The frontend
reflects role changes at the next login because its JWT contains roles; the
API reloads current roles from the database for each request.

Room types are available at `/v1/hotels/{hotelId}/room-types`: reads are
public, while writes require staff access. Public availability checks use
`GET /v1/hotels/{hotelId}/room-types/{roomTypeId}/availability` with
`startDate`, `endDate`, and optional `roomCount` (default `1`).

Reservation creation, history, payment and cancellation require authentication.
The client supplies `reservationID` when creating a reservation and reuses it
for retries. History is `GET /v1/reservations`, mock payment is
`POST /v1/payments` with `reservationID` and boolean `approved`, and
cancellation is `DELETE /v1/reservations/{id}`. Payment transitions pending
reservations to paid or rejected.

Redis provides cache-aside reads for hotels, room types, rooms, availability,
rates, and inventory. Writes invalidate or refresh affected cached data after
successful database writes.

## Reservation Reports

Staff and admins can generate PDF summaries at `/admin/reports`. Choose an
inclusive UTC date range of at most one year; the end date cannot be in the
future. The report filters by reservation creation date, counts current
reservation statuses, and totals the current `paid` reservations in USD. It
does not represent historical payment or revenue figures.

The staff-only API provides:

- `POST /v1/admin/reports` with `{"from":"YYYY-MM-DD","to":"YYYY-MM-DD"}`
  to request a report.
- `GET /v1/admin/reports` to list the latest 50 reports and
  `GET /v1/admin/reports/{id}` to fetch one report's status.
- `GET /v1/admin/reports/{id}/download` to download a completed PDF; an
  unfinished report returns 409.
- `GET /v1/admin/realtime/token` to obtain a short-lived connection token.

Report creation records an outbox entry with the job. The scheduler publishes
pending entries to RabbitMQ every 10 seconds, the Go worker generates the PDF,
and the Symfony results consumer updates the report status (`pending`,
`processing`, `done`, or `failed`). PDFs are stored in the shared
`reports_data` volume, mounted read-only by the API. The worker writes files
with group-read access for PHP-FPM's `www-data` group ID 82; other deployments
must grant the API equivalent access.

The Compose stack supplies development defaults for `RABBITMQ_USER`,
`RABBITMQ_PASSWORD`, `REPORT_DB_USER`, and `REPORT_DB_PASSWORD`; configure
them for deployment. RabbitMQ's AMQP port is bound to localhost by default.
See [Database Setup](#database-setup) for automatic report-reader provisioning.

After committed report changes, Symfony sends best-effort invalidations to
Centrifugo. Staff browsers receive them over WebSockets and fetch authoritative
report state over HTTP; the page also reconciles every 30 seconds and on
reconnection. The separate connection token expires after two minutes.
Existing WebSocket tokens remain usable until expiry after logout or a role
change; token refresh checks current API authorization. Immediate revocation
requires an additional disconnect/revocation mechanism.

The local Centrifugo allowed origin follows `HTTP_PORT`. If using another
hostname or HTTPS, set `CENTRIFUGO_ALLOWED_ORIGINS` to the exact public browser
origin. For deployment, configure distinct, strong `CENTRIFUGO_API_KEY` and
`CENTRIFUGO_TOKEN_SECRET` values; the defaults are for development only.
Centrifugo's HTTP API is private to the Compose network; Nginx exposes only
its WebSocket route.

Run the Go worker tests from `report-worker/` with `go test ./...`.

## Frontend Development

The frontend is a minimal Next.js application and can be run directly from `frontend/`:

```bash
npm install
npm run dev
```

Useful checks:

```bash
npm run lint
npm run typecheck
npm test        # Vitest + React Testing Library (jsdom)
npm run build
```

Tests live in `frontend/tests/`, mirroring the source tree (`*.test.ts(x)`); `npm run test:watch` re-runs them on change.

The frontend includes these user flows:

- `/hotels` and hotel/room-type detail pages
- `/hotels/{hotelId}/room-types/{roomTypeId}/availability` for public availability checks
- `/register` and `/login`
- `/reservations` for authenticated history, payment, and cancellation states
- `/admin` for staff management and `/admin/reports` for PDF reports

JWTs are never stored in browser local storage. Next.js route handlers keep the
JWT in an HttpOnly, SameSite=Lax cookie and redirect successful auth to
`/reservations`.

## Important Invariants

- `reservationID` is client-supplied, is the reservation primary key, and provides idempotency.
- Inventory and reservation writes share one database transaction.
- The database `check_room_count` constraint enforces the 10% overbooking ceiling.
- Stay dates use the half-open interval `[startDate, endDate)`.
- PostgreSQL is the source of truth; Redis is only a read accelerator.
- Cancellation rejects a partial inventory release and rolls back the transaction.

Read [docs/IMPLEMENTATION_PLAN.md](docs/IMPLEMENTATION_PLAN.md) for the data model, API contract, concurrency design, pricing, caching, and testing priorities.

Before changing backend or frontend code, read the relevant rules in `.claude/rules/`. For reservation changes, also read `.claude/skills/reservation-domain/SKILL.md`.
