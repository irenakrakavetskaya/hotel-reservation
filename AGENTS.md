# Hotel Reservation System — Shared Agent Guide

This is the shared project guide for Claude Code, GitHub Copilot, and OpenAI Codex. Keep project facts and non-negotiable invariants here; keep tool-specific configuration in each tool's native directory.

## Project at a glance

A multi-hotel reservation platform. Customers browse hotels and room types, create and cancel reservations; staff manage hotels, rooms, inventory, users, and reports. The critical correctness requirements are concurrency-safe booking, a database-enforced 10% overbooking ceiling, date-based pricing, and idempotent reservation writes.

| Area | Technology |
|---|---|
| Backend | Symfony 8+, PHP `^8.5`, Doctrine ORM/DBAL |
| Database | PostgreSQL 18+ |
| Cache / fast path | Redis |
| Frontend | Next.js 16, React 19, TypeScript |
| Report worker | Go (module currently declares Go 1.25.0), RabbitMQ |
| Runtime / CI | Docker Compose, GitLab CI, GitHub Actions |

The backend is a Symfony modular monolith, not a set of independently deployed microservices. Reservation and inventory writes deliberately share one PostgreSQL database and transaction.

## Repository map

```text
backend/                 Symfony application
  src/Domain/{Hotel,Reservation,Rate,Payment,User}/
  migrations/
frontend/                Next.js App Router application
  app/api/admin/         Same-origin admin API proxy routes
  app/api/customer/      Same-origin customer API proxy routes
report-worker/           Go PDF/report worker
docker/                   Dockerfiles, Compose, proxy and database config
docs/                     Architecture, implementation, API and operations docs
.claude/rules/            Detailed Claude-compatible project rules
.claude/skills/           Claude Code skills
.github/instructions/     GitHub Copilot path-scoped instructions
.github/skills/           GitHub Copilot skills
.agents/skills/           Canonical repository skills for Codex
.githooks/                Optional local Git hooks
scripts/ai/               Shared local agent automation
```

## Non-negotiable domain invariants

1. **Reservation ID is the idempotency key and primary key.** `reservation.id` is a client-supplied UUID (`reservationID` at the API boundary), never an auto-generated database/Doctrine ID. A retry uses the same ID.
2. **The database enforces the overbooking ceiling.** The exact constraint is:

   ```sql
   CONSTRAINT check_room_count
   CHECK (total_reserved * 10 <= total_inventory * 11)
   ```

   This is integer arithmetic and represents a floor-rounded 110% ceiling. Do not replace it with floating-point `total_inventory * 1.1` or a cast of a floating-point result. The application mirrors it with `RoomTypeInventory::overbookingCeiling()` using `intdiv($inventory * 11, 10)`. PostgreSQL is the final guarantee; an application pre-check alone is not sufficient.
3. **Reservation creation is one transaction.** Insert the reservation with `ON CONFLICT (id) DO NOTHING` first. On conflict, return the existing reservation only for the same owner and stay; never increment inventory on a retry. Otherwise update every stay-night inventory row in the same transaction. Reject a partial date-window update; a constraint violation rolls the transaction back.
4. **Cancellation, rejection, and expiry release inventory exactly once.** Keep status transition and inventory decrement in the same transaction. A repeated cancellation or a transition from an already-released state must not decrement again. Expiry writes a durable cache-invalidation record in that transaction.
5. **Inventory writes are protected.** Never implement an unprotected read-then-write. Preserve the database constraint and the transaction pattern described in `docs/IMPLEMENTATION_PLAN.md` §3. Do not introduce `SELECT ... FOR UPDATE` as a replacement without checking the documented concurrency design and measuring the need.
6. **Redis is not the source of truth.** PostgreSQL is authoritative. Invalidate/update cache only after the database transaction commits successfully.
7. **Inventory represents physical room capacity by room type and date.** Creating, changing, deleting, or moving physical rooms reconciles the inventory horizon through `InventoryReconciler` in the same database transaction. Reject changes that would put held reservations above available capacity; do not partially apply them.
8. **Foreign keys protect reservation ownership.** A user, hotel, or room type referenced by reservations cannot be deleted in a way that leaves orphaned reservations. Preserve the documented `ON DELETE RESTRICT` behavior and map conflicts to the API's domain error response.
9. **Money is stored as integer minor units (cents).** Do not use floating-point arithmetic for persisted prices or totals.
10. **Report state is owned by Symfony.** The Go worker processes report jobs and communicates through RabbitMQ; it must not become an independent writer of Symfony report state.

## Frontend security and booking invariants

- The access token is stored in an **HttpOnly cookie**. Never pass the JWT to a Client Component, browser storage, logs, URLs, or client-visible props.
- Browser mutations go to same-origin Next.js route handlers: customer routes under `frontend/app/api/customer/` and admin routes under `frontend/app/api/admin/`. The server-side handler reads the HttpOnly cookie and attaches the Bearer token to the upstream API request. Preserve the existing allow-lists for paths and methods.
- Server-side page reads may use the server API wrapper. Do not create ad-hoc browser requests directly to the Symfony API that bypass the proxy/auth boundary.
- The booking idempotency key is persisted per stay in `sessionStorage` by `lib/reservation-key.ts`. Retries for the same stay reuse it; clear it only after a definitive response. Do not create a new key just because a request timed out or the network failed.
- The Rooms input is bounded by inventory. `maxOccupancy` is the maximum number of guests per room, not a cap on the number of rooms.
- Frontend role checks improve navigation and UX; Symfony authorization, voters, and access control remain the security boundary.

## Tool-specific guidance and skills

- **Backend Symfony changes:** read `.claude/rules/backend-symfony.md`.
- **Frontend changes:** read `.claude/rules/frontend-nextjs.md`.
- **Git, migrations, Docker, and CI changes:** read `.github/instructions/git-ci.instructions.md` and the relevant CI/deployment docs.
- **Reservation/inventory work:** read the `reservation-domain` skill before changing the write path. Codex discovers it from `.agents/skills/reservation-domain/SKILL.md`; Claude Code and Copilot copies are maintained under `.claude/skills/` and `.github/skills/`.
- **Reduced-principles workflow:** apply `ub-mode` only when requested or when the selected skill is relevant. Codex discovers `.agents/skills/ub-mode/SKILL.md`.
- **New `/v1` endpoint:** also read `.claude/skills/api-scaffold/SKILL.md` and the API/OpenAPI docs.
- **Report worker changes:** read `.claude/rules/report-worker-go.md` and the report-worker docs.

Do not assume that one assistant automatically reads another assistant's configuration directory. `AGENTS.md` is the shared baseline; each tool's native instruction and skill files provide discovery and specialization.

## Verified commands and environment requirements

Run commands from the indicated directory. Check the actual runtime version first; a host PHP older than 8.5 cannot run this project's Composer dependencies even if Docker uses PHP 8.5.

| Task | Command |
|---|---|
| Backend setup | From `backend/`: `composer install` |
| Backend lint + static analysis | From `backend/`: `composer lint` |
| Backend tests | From `backend/`: `composer test` |
| Backend OpenAPI snapshot | From `backend/`: `composer openapi:dump` then `composer openapi:check` |
| Frontend checks | From `frontend/`: `npm run lint`, `npm run typecheck`, `npm test` |
| Frontend API types | From `frontend/`: `npm run gen:api` then `npm run check:api` |
| Report worker tests | From `report-worker/`: `go test ./...` |
| Local stack | From `docker/`: `docker compose up` |

Backend initial setup: from `backend/`, run `composer install`, generate JWT keys with `php bin/console lexik:jwt:generate-keypair`, then apply migrations with `php bin/console doctrine:migrations:migrate`. Backend data jobs include `php bin/console app:inventory:prepopulate --backfill` and `php bin/console app:rates:recompute`.

Backend integration tests use the isolated `hotel_reservations_test` database and truncate tables. Never point them at the development or production database. In Docker, from `docker/`, run:

```sh
docker compose exec -T -u root \
  -e DATABASE_URL='postgresql://hotel:hotel@postgres:5432/hotel_reservations_test?serverVersion=18&charset=utf8' \
  -e APP_ENV=test backend sh -c 'unset APP_DB_USER APP_DB_PASSWORD APP_DB_NAME; cd /app && php bin/console doctrine:migrations:migrate -n && vendor/bin/phpunit; status=$?; chown -R $(stat -c %u:%g /app/src) /app/var || exit $?; exit "$status"'
```

This applies migrations to the test database before running PHPUnit and restores host ownership of the mounted `var/` directory. Tests requiring JWT signing need isolated test keys matching `JWT_PASSPHRASE`; do not overwrite local development keys. Use an isolated `TEST_REDIS_URL` when exercising Redis integration tests.

After changing a route, DTO, or OpenAPI attribute, regenerate the root `openapi.json`, run `composer openapi:check`, and regenerate/check frontend types. After changing a migration, test it against a disposable/test database; never use production data for migration experiments.

## Agent operating rules

- Inspect the existing implementation and tests before editing. Follow the established domain/module boundaries and naming conventions.
- Make the smallest coherent change. Prefer behavior-level tests and reproduce a bug before fixing it when practical.
- Run the narrowest relevant checks, then broaden the test scope when the change affects shared behavior. Report exactly what ran and what did not.
- Do not claim a check passed unless it actually ran and succeeded. Distinguish skipped checks from passing checks.
- Ask before adding or upgrading dependencies in Composer, npm, or Go module files.
- Do not expose secrets. Never read, print, copy, or commit real `.env` files, private keys, tokens, credentials, production dumps, or user data unless the user explicitly asks for a narrowly scoped operation that requires it. Use redacted examples.
- Do not edit an already-applied/shared migration; add a new migration. Do not rewrite generated files by hand.
- Do not commit, push, create tags/releases, deploy, or modify remote GitHub/GitLab state unless the user explicitly asks. A request to implement code is not implicit permission to publish it.
- Ask before destructive operations, broad cleanup, database resets, or commands that may discard user changes.
- Preserve unrelated working-tree changes. Never reset, stash, checkout, or clean user work without explicit approval.
