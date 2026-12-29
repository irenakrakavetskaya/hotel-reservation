# Local Development

## Prerequisites

For local development, use Docker Compose.

Compose examples below assume the optional `dc` alias documented in the
[README](../README.md) and should be run from the repository root, even where
nearby host commands run from a service directory.

For commands executed directly on the host:

- PHP 8.5 or later, but below PHP 9
- Composer
- Node.js 26 LTS and npm
- Go for report-worker development

## Start the application

From the repository root, build and start the services:

```bash
dc up -d --build
```

On subsequent runs:

```bash
dc up -d
```

Rebuild after changing Dockerfiles or dependency manifests:

```bash
dc up -d --build
```

The one-shot `migrate` service:

- Waits for PostgreSQL.
- Synchronizes Composer dependencies into the persistent `backend_vendor` volume.
- Clears Symfony's cache.
- Applies pending Doctrine migrations.
- Provisions the read-only report database role.

Dependent application and worker services start only after successful completion.

Each `up` runs the migration service again; Doctrine applies only new migrations.

Existing running services are not stopped while migrations run. Migrations must therefore remain compatible with the currently running application.

## GitHub Codespaces

If containers time out connecting to each other (`migrate` exits 7, Redis "Operation timed out", nginx 504), a leftover `FORWARD DROP` policy in `iptables-legacy` is probably blocking Compose networks. Run `bash .devcontainer/start.sh`, which adds the missing accept rules. The rules do not survive a restart; the script reapplies them on each start.

[`.devcontainer/`](../.devcontainer/devcontainer.json) runs the Compose stack as a private development demo. It is not production hosting: it runs `APP_ENV=dev` with debugging enabled, so keep port 8090 **private**.

Add these under **Settings → Secrets and variables → Codespaces** before creating the codespace. Codespaces has secrets only, no variables. Generate random values with `openssl rand -hex 32`.

| Secret | Needed | Notes |
|---|---|---|
| `APP_SECRET` | required | Symfony secret |
| `JWT_PASSPHRASE` | required | protects the generated JWT key; if you change it, delete `backend/config/jwt/*.pem` |
| `POSTGRES_PASSWORD`, `RABBITMQ_PASSWORD` | recommended | set before the first start; existing volumes keep the old value |
| `REPORT_DB_PASSWORD` | recommended | read-only report role |
| `CENTRIFUGO_API_KEY`, `CENTRIFUGO_TOKEN_SECRET` | recommended | replace the public development defaults |
| `COPILOT_GITHUB_TOKEN`, `ASSISTANT_INTERNAL_SECRET` | optional | the assistant starts only when both are set; see [hotel assistant](hotel-assistant.md) |

The stack starts automatically. To start it again, or after changing a secret and restarting the codespace, run `bash .devcontainer/start.sh`; do not use a plain `docker compose up`, which skips the codespace settings. Load demo data with:

```bash
docker compose -f docker/docker-compose.yml exec backend compose-entrypoint php bin/console app:demo:seed
```

The demo passwords are public, which is another reason to keep the port private.

## Local URLs

| Service | Address |
|---|---|
| Frontend | http://localhost:8090/ |
| API | http://localhost:8090/v1/ |
| PostgreSQL | localhost:5432 |
| Redis | localhost:6379 |

## Environment configuration

Local Compose explicitly sets:

```dotenv
APP_ENV=dev
APP_DEBUG=1
```

The backend image defaults to production mode with debugging disabled.

Symfony loads defaults from `backend/.env`. For local overrides:

```bash
cp backend/.env.example backend/.env.local
```

Replace placeholder credentials and secrets. Keep `.env.local` uncommitted.

Compose settings are listed in [`docker/.env.example`](../docker/.env.example). If `docker/.env` does not exist yet, copy the example to it:

```bash
cp -n docker/.env.example docker/.env
```

For running a service on the host, see also the examples in [`frontend/`](../frontend/.env.example), [`assistant/`](../assistant/.env.example) and [`report-worker/`](../report-worker/.env.example).

Use matching credentials for PostgreSQL, RabbitMQ, and Centrifugo.

The local Compose configuration accepts database and RabbitMQ credentials as raw components and encodes them when constructing connection URLs.

Important:

- Empty credentials are unsupported.
- Rebuild backend and report-worker images after changing these settings.
- Direct image users can provide complete connection URLs instead.
- Do not provide both a complete URL and its raw components.
- `DATABASE_URL` must be a complete URL, not a string containing Symfony `%parameter%` placeholders.

### Authentication cookie security

The `AUTH_COOKIE_SECURE` environment variable controls whether the authentication cookie includes the `Secure` attribute.

For local development over plain HTTP:

```bash
AUTH_COOKIE_SECURE=false dc up
```

When serving the application over HTTPS (including staging and production), set:

```bash
AUTH_COOKIE_SECURE=true
```

The `Secure` attribute ensures that browsers send authentication cookies only over HTTPS. Do not disable it in production.

## Backend development

From `backend/`:

```bash
composer install
composer lint
```

On a host without the AMQP PHP extension, install dependencies with
`composer install --ignore-platform-req=ext-amqp`, as the backend image does.
The host-only override does not install or replace the extension in the
runtime; run the application in the configured Docker environment.

Generate JWT keys:

```bash
dc exec backend \
  php bin/console lexik:jwt:generate-keypair
```

When running the backend outside Docker, apply migrations:

```bash
php bin/console doctrine:migrations:migrate
```

### Backend tests

Backend integration tests truncate database tables.

Always use a dedicated `*_test` database. The Compose migration service
updates the development database, not the test database. Apply pending
migrations to the test database before running tests or the pre-push hook.
For the default local database configuration, from `backend/`:

```bash
(
  unset APP_DB_USER APP_DB_PASSWORD APP_DB_NAME
  export APP_ENV=test
  export DATABASE_URL='postgresql://hotel:hotel@127.0.0.1:5432/hotel_reservations_test?serverVersion=18&charset=utf8'
  php bin/console doctrine:migrations:migrate --no-interaction
)
```

Adjust the URL if your dedicated test database uses different connection
settings. Then run:

```bash
composer test
```

Make sure `DATABASE_URL` points to the test database before running tests.

The Docker test command is documented in `AGENTS.md`.

The Compose migration service repairs ownership of the development cache and
logs without changing the test cache. If an earlier container command left the
test cache owned by `www-data`, restore ownership from the repository root:

```bash
docker compose -f docker/docker-compose.yml exec -T -u root backend \
  chown -R "$(id -u):$(id -g)" /app/var/cache/test
```

The Redis integration test requires `TEST_REDIS_URL` pointing to an isolated Redis instance. It is skipped when the variable is unset. The test uses unique keys and does not flush Redis.

## Frontend development

From `frontend/`:

```bash
npm install
npm run dev
```

Useful commands:

```bash
npm run lint
npm run typecheck
npm test
npm run build
npm run test:watch
```

Tests use Vitest and React Testing Library with jsdom.

They are located in `frontend/tests/` and mirror the source tree (`*.test.ts(x)`).

### Main frontend routes

- `/hotels` — hotel browsing.
- Hotel and room-type detail pages.
- `/hotels/{hotelId}/room-types/{roomTypeId}/availability` — availability checks.
- `/register` — registration.
- `/login` — login.
- `/reservations` — reservation history and actions.
- `/assistant` — optional AI hotel assistant; visible to signed-in users when enabled.
- `/admin` — staff management.
- `/admin/reports` — PDF reports.

JWTs are never stored in browser local storage. Next.js route handlers keep JWTs in an HttpOnly, SameSite=Lax cookie and redirect successful authentication to `/reservations`.

## Optional hotel assistant

The assistant runs in a separate Go module and is disabled by default. Local
development uses Go 1.27.4 or later for `assistant/`:

```bash
(cd assistant/cmd/assistant && go tool bundler)
(cd assistant && go test ./... && go vet ./...)
```

To enable the Compose service, configure `ASSISTANT_ENABLED=1`,
`COPILOT_GITHUB_TOKEN`, and a strong `ASSISTANT_INTERNAL_SECRET` in an
uncommitted local Compose environment file. The same internal secret is passed
to Symfony and the assistant; the GitHub token is passed only to the Go
service. Do not put either secret in frontend variables, source, or logs.

Start the optional assistant profile from the repository root:

```bash
dc --profile assistant up -d --build assistant
```

The service has no published port. If the profile or Copilot token is
unavailable, assistant requests return `503`. Do not call the live model as
part of routine tests; the Go, Symfony, and frontend suites use stubs.

## Report worker

Run Go worker tests from `report-worker/`:

```bash
go test ./...
```

## Demo data

Compose automatically applies migrations and provisions the report-reader role.

The report-reader seed:

- Updates the role password from `REPORT_DB_PASSWORD`.
- Grants `SELECT` on `public.reservation`.

Set `REPORT_DB_USER` and `REPORT_DB_PASSWORD` consistently for the migrate service and report worker.

After changing these values, rerun:

```bash
dc up -d
```

The database provisioning account needs permission to create or alter the reader role and grant access.

### Optional data jobs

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

### Demo seed

```bash
dc exec backend \
  php bin/console app:demo:seed
```

The seed is safe to run repeatedly. It adds demo users, hotels, rooms, inventory, rates, and four reservations without deleting existing records.

It requires the Redis extension.

Demo credentials:

| Role | Email | Password |
|---|---|---|
| Customer | demo@example.com | demo-password |
| Staff | staff@example.com | staff-password |

These credentials are for local development only; replace or disable them before any deployment.

## Git hooks

Enable repository hooks once per clone:

```bash
git config core.hooksPath .githooks
```

The hooks perform the following checks:

| Hook | Checks |
|---|---|
| `pre-commit` | Backend `composer lint` when backend files are staged |
| `pre-commit` | Frontend `npm run lint` and `npm run typecheck` when frontend files are staged |
| `pre-push` | `composer test` and `npm test` |

Backend commands require PHP 8.5 or later and installed Composer dependencies.

If host PHP is incompatible, `pre-commit` runs backend lint in a Composer Docker container. Docker must be running.

Other backend commands, including `pre-push` tests, still require compatible host PHP.

Use `--no-verify` to bypass hooks when necessary.

## Stop the application

```bash
dc down
```

## Contributor guidance

Before changing backend or frontend code, read the relevant rules in `.claude/rules/`.

For reservation-related changes, also read:

`.claude/skills/reservation-domain/SKILL.md`