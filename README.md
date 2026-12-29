# Hotel Reservation System

A modular hotel reservation platform for browsing hotels, checking room
availability, managing reservations, processing mock payments, and generating
reservation reports.

## Features

### Customer
- Browse hotels and room types.
- Check room availability for selected dates.
- Register and authenticate.
- Create reservations with idempotent request handling.
- View reservation history.
- Process mock payments and cancel reservations.
- Optionally use a read-only AI assistant for hotel, availability, and price questions.

### Staff and Administration
- Manage hotels, physical rooms, room types, and inventory.
- Manage user roles and permissions.
- Generate PDF reservation reports.
- Receive best-effort report status updates, with automatic HTTP refresh as a fallback.

### Background Processing
- Asynchronous PDF report generation.
- RabbitMQ-based job processing.
- Go PDF worker.
- Best-effort report invalidations through Centrifugo WebSockets.

## Technology Stack

| Component | Technologies |
|---|---|
| Backend | PHP 8.5, Symfony 8, Doctrine ORM |
| Frontend | Next.js 16, React 19, TypeScript |
| Database | PostgreSQL 18 |
| Cache | Redis 7 |
| Message Broker | RabbitMQ |
| Background Worker | Go |
| Real-time Communication | Centrifugo, WebSockets |
| Web Server / Proxy | Nginx |
| Infrastructure | Docker Compose |
| CI/CD | GitLab CI, GitHub Actions |

## Architecture

The backend follows a **modular monolith** architecture. Business logic is organized into domain modules:

`Hotel`, `Reservation`, `Rate`, `Payment`, `User`, and `Report`.

PostgreSQL is the source of truth for application data. Redis provides
caching, rate limiting, and scheduler state.

Reservation and inventory updates use database transactions and concurrency controls to maintain consistency.

Report generation is handled asynchronously: Symfony publishes jobs to
RabbitMQ, a Go worker generates PDF files, and Symfony processes the results.
Centrifugo sends best-effort status invalidations; the staff UI fetches
authoritative report state over HTTP and reconciles periodically.

## Local Development

### Requirements

- Docker and Docker Compose
- Git

The Docker Compose configuration provides the application services and their development dependencies.

### Optional Docker Compose shortcut

To avoid repeating the Compose file path, add this alias to your Bash
configuration (`~/.bashrc`):

```bash
alias dc='docker compose -f docker/docker-compose.yml'
```

Reload the configuration in your current shell:

```bash
source ~/.bashrc
```

The optional `dc` alias is available only in shells where it has been
configured. Run it from the repository root.

Useful commands:

```bash
dc up -d
dc down
dc ps
dc logs -f
dc exec backend sh
```

### Start the application

Run from the repository root:

```bash
dc up -d --build
```

Each `dc up` runs a one-shot setup service that synchronizes
backend dependencies, applies pending database migrations, and provisions the
report-reader database role before dependent services start.

Without the alias, use the full command:

```bash
docker compose -f docker/docker-compose.yml up -d --build
```

### Application URLs

| Service | URL |
|---|---|
| Frontend | http://localhost:8090 |
| API | http://localhost:8090/v1/ |
| PostgreSQL | localhost:5432 |
| Redis | localhost:6379 |

### Initialize the application

Generate JWT keys:

```bash
dc exec backend \
  php bin/console lexik:jwt:generate-keypair
```

Populate deterministic demonstration data:

```bash
dc exec backend \
  php bin/console app:demo:seed
```

Local demonstration accounts:

| Role | Email | Password |
|---|---|---|
| Customer | demo@example.com | demo-password |
| Staff | staff@example.com | staff-password |

These credentials are for local development only; replace or disable them before any deployment.

### Stop the application

```bash
dc down
```

To stop the services without removing persistent volumes, do not add `-v`.

### Optional Hotel AI Assistant

Signed-in customers can use the optional, read-only assistant to explore
hotels, availability, and prices. It is disabled by default and uses GitHub
Copilot; it cannot make or manage reservations. See the
[Hotel AI Assistant guide](docs/hotel-assistant.md) for setup, usage, privacy,
and costs.

## Coding Agent

The local [Go coding agent](coding-agent/) uses the GitHub Copilot SDK to
inspect the repository, propose a plan, make approved edits, and run approved
checks. It requires Linux with `openat2`, Go 1.26+, Git, and Copilot access.

From the repository root, bundle the pinned runtime and start the agent:

```bash
cd coding-agent/cmd/agent
go tool bundler
go run . -root ../../..
```

See the [coding agent usage guide](docs/coding-agent-usage.md) for task
workflow, approvals, prerequisites, and safety limitations. The agent is
**not a sandbox**; prompts and source excerpts may be sent to Copilot.

## Testing and Code Quality

The commands below run on the host. See the [Development Guide](docs/development.md)
for toolchain versions, dependency setup, and isolated service requirements.

### Backend

From `backend/`:

These commands require PHP 8.5 or later (below PHP 9) and Composer. Backend
tests truncate tables: configure `DATABASE_URL` to use a dedicated `*_test`
database before running them. The [Development Guide](docs/development.md)
covers host prerequisites and the Docker test command.

```bash
composer install
composer lint
composer test
```

If host PHP does not provide `ext-amqp`, use the Composer install option
documented in the [Development Guide](docs/development.md).

Redis integration tests additionally require an isolated Redis instance configured through `TEST_REDIS_URL`.

### Frontend

From `frontend/`:

```bash
npm install
npm run lint
npm run typecheck
npm test
npm run build
```

### Go Report Worker

From `report-worker/`:

```bash
go test ./...
```

See the [Development Guide](docs/development.md) for environment configuration
and additional development commands.

## CI/CD and Deployment

The project uses GitLab CI and GitHub Actions.

- **GitLab CI:** Backend and frontend checks, Docker image builds, and deployment placeholders.
- **GitHub Actions:** Backend, frontend and Go worker checks, Docker image
  publishing to GitHub Container Registry (GHCR), and manual release validation.

GitHub Actions publishes versioned images using commit SHA or Git tag
references. Default-branch builds also update the `latest` tag.

**Deployment status:** Automated server deployment is not currently
configured. Staging and production deployment workflows contain explicit
placeholders and do not connect to deployment hosts.

See:
- [CI/CD Documentation](docs/ci-cd.md)
- [Deployment Guide](docs/deployment.md)

## Documentation

- **Current guides**
  - [Architecture](docs/architecture.md) — Domain boundaries, key flows, and consistency.
  - [Development](docs/development.md) — Local configuration, development, testing, and Git hooks.
  - [API](docs/api.md) — Current endpoints, authentication, and OpenAPI.
  - [Hotel AI Assistant](docs/hotel-assistant.md) — Optional assistant setup, usage, privacy, and operations.
  - [CI/CD](docs/ci-cd.md) — Current pipelines, image publishing, and release validation.
  - [Deployment](docs/deployment.md) — Deployment is not enabled; prerequisites and enablement status.
  - [Operations](docs/operations.md) — Local operations, monitoring, and report processing.
  - [Report status notifications](docs/websocket_plan.md) — Implemented
    WebSocket invalidations and HTTP reconciliation.
  - [Staging Recovery](docs/staging-recovery.md) — Isolated local recovery drill; not a production runbook.
  - [Rollback](docs/rollback.md) — Draft production recovery policy; not an executable runbook.

## Development Guidelines

The repository supports **Claude Code, GitHub Copilot, and OpenAI Codex** through a shared project guide and tool-specific instructions. All agents must follow the same architecture, security requirements, reservation/inventory invariants, and verification rules.

- **Shared guidance:** [`AGENTS.md`](AGENTS.md) is the common source of project context, invariants, commands, and agent safety rules.
- **Claude Code:** [`CLAUDE.md`](CLAUDE.md) is the entry point; `.claude/rules/` contains backend, frontend, Git/CI, and Go-worker rules; `.claude/skills/` contains specialized workflows.
- **GitHub Copilot:** [`.github/copilot-instructions.md`](.github/copilot-instructions.md) provides always-on guidance, while `.github/instructions/` provides path-specific rules and `.github/skills/` provides reusable skills.
- **OpenAI Codex:** `AGENTS.md`, `.agents/skills/`, and `.codex/config.toml` provide project instructions, skills, and local approval/sandbox defaults.
- **Shared automation:** `scripts/ai/format_and_check.py` formats edited PHP, JS/TS, and Go files when the relevant local tools are installed. Go formatting applies to every touched `.go` file in the repository, not only `report-worker/`.
- **Optional Git hooks:** `.githooks/` provides staged-file checks before commit and backend/frontend tests before push. Enable them for this clone with `git config core.hooksPath .githooks`.
- **Pre-commit review:** The shared `pre-commit-review` skill is maintained in `.agents/skills/pre-commit-review/` and synchronized to `.claude/skills/` and `.github/skills/` with `bash scripts/ai/sync_skills.sh`. Run `/pre-commit-review` in GitHub Copilot Chat or Claude Code to review staged, unstaged, and untracked changes. In Codex, ask it to use the `pre-commit-review` skill. The review is read-only and complements—not replaces—formatters, tests, Git hooks, and CI.

Read [AI-assisted development](docs/ai-coding.md) for the complete setup, instruction and skill layout, hook behavior, workflows, and safety requirements. Local hooks are convenience checks; GitLab CI and GitHub Actions remain authoritative.
