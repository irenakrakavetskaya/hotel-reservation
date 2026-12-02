# Hotel Reservation System — Project Guide

This file is the shared, always-on guide for coding agents in this repository. Keep it accurate; update it when architecture decisions or verified commands change.

## What this is

A multi-hotel chain reservation platform: customers browse hotels/rooms, book rooms, and cancel; staff manage hotel/room inventory. Core hard problems: **no double-booking under concurrency**, **10% overbooking allowance**, **date-based dynamic pricing**, **idempotent reservation writes**.

## Stack

| Layer | Tech |
|---|---|
| Backend API | Symfony 8+ (PHP `^8.5`) |
| Database | PostgreSQL 18+ |
| Cache / inventory fast-path | Redis |
| Frontend | Next.js 16 |
| Report worker | Go, RabbitMQ |
| Deployment | Docker + GitLab CI and GitHub Actions |

## Services (logical, may start as modules in one Symfony app — see `docs/IMPLEMENTATION_PLAN.md` Phase 0 for the monolith-first decision)

- **Hotel Service** — hotel/room CRUD, static-ish data, cacheable.
- **Rate Service** — per-room-type, per-date pricing based on projected occupancy.
- **Reservation Service** — reservation writes, inventory tracking, cancellations. Owns `room_type_inventory` and `reservation` tables in the same DB (hybrid approach — do not split these into separate databases without a strong reason; cross-DB transactions defeat the constraint-based concurrency guarantee).
- **Payment Service** — stub/mock for v1 unless a real processor is specified; must move reservation `status` between `pending → paid | rejected`.
- **Hotel Management Service** — staff-only endpoints layered over Hotel + Reservation services with role checks.
- **Report Worker** — reads reservation data with a read-only role, generates PDFs, and publishes results to Symfony via RabbitMQ.

## Non-negotiable invariants

1. **`reservationID` is the idempotency key and the reservation table's primary key.** Never generate it server-side from an auto-increment; it arrives from the client (or a prior "create draft reservation" call) so retries are safe.
2. **Overbooking ceiling is enforced in the database**, not just application code:
   `CHECK (total_reserved * 10 <= total_inventory * 11)` (`check_room_count`, exact integer math = floor of 110%; never use `::int` on `* 1.1`, Postgres rounds). The app mirrors it with `RoomTypeInventory::overbookingCeiling()` (`intdiv(inv*11, 10)`). Application-level checks are a fast-fail UX nicety; the constraint is the actual guarantee.
3. **Inventory writes are row-locked or constraint-protected, never read-then-write-without-protection.** Use `SELECT ... FOR UPDATE` on the date range or rely purely on the CHECK constraint + retry-on-violation. Pick one strategy per `docs/IMPLEMENTATION_PLAN.md` §Concurrency and don't mix both without reason.
4. **Redis inventory cache is a read accelerator, Postgres is the source of truth.** Cache invalidation/update happens after the DB commit succeeds, never before.
5. **Dynamic pricing is computed from the Rate Service, cached per (hotel, room type, date), and recomputed on a schedule** — not on every request.
6. **Reservation holds follow status.** A payment rejection (`pending → rejected`) and a cancellation release inventory exactly once (`ReservationRepository::releaseInventory`); cancelling an already-`rejected` reservation must not release twice.
7. **Inventory tracks physical rooms.** Room and room-type create/update/delete (including moving a room between types) reconcile today→+730 days of `room_type_inventory` in the same DB transaction via `InventoryReconciler`; a change that would drop capacity below held reservations is rejected with 409 and changes nothing.
8. **`reservation.user_id` has an FK to `app_user` (`ON DELETE RESTRICT`)**, as do `hotel_id`/`room_type_id`: hotels, room types and users with reservations cannot be deleted (API returns 409).

## Repo layout

```
/backend            Symfony app
  /src/Domain/{Hotel,Reservation,Rate,Payment,User}
  /src/Infrastructure
  /migrations
/frontend            Next.js 16 app (App Router): public browse/booking, login/register,
                     /reservations, /admin; same-origin proxies under app/api/{admin,customer}
/report-worker       Go worker for asynchronous reservation PDF reports
/docker              Compose and backend/frontend Dockerfiles
  docker-compose.yml
  Dockerfile.backend
  Dockerfile.frontend
/.gitlab-ci.yml
/docs
  IMPLEMENTATION_PLAN.md
```

## Verified commands

- Backend commands require PHP `^8.5` (8.5+ and below 9); check `php -v` in
  the actual execution environment before running Composer, hooks, or tests.
  An older host PHP cannot run the upgraded `vendor/` even if Docker uses 8.5.
- Backend setup: from `backend/`, run `composer install`, generate JWT keys with
  `php bin/console lexik:jwt:generate-keypair`, then run migrations with
  `php bin/console doctrine:migrations:migrate`.
- Backend data jobs: `php bin/console app:inventory:prepopulate --backfill` and
  `php bin/console app:rates:recompute`.
- Backend tests: from `backend/`, run `composer test` or `vendor/bin/phpunit`.
  Coverage: `composer test:coverage` (needs `pcov`, installed in `Dockerfile.backend`; run it in the
  container with the `*_test` DB command below). Frontend coverage: `npm run test:coverage`.
- Backend lint and static analysis: from `backend/`, run `composer lint` with
  compatible PHP. If PHPStan exhausts its default memory limit, run the CI
  equivalents: `vendor/bin/php-cs-fixer fix --dry-run --diff` and
  `vendor/bin/phpstan analyse --no-progress --memory-limit=1G`.
  The pre-commit hook uses a Composer Docker image for backend lint when host
  PHP is incompatible; pre-push still runs backend tests on the host.
- OpenAPI: from `backend/`, run `composer openapi:dump` to regenerate the root
  snapshot and `composer openapi:check` to verify it. From `frontend/`, run
  `npm run gen:api` and `npm run check:api` for generated TypeScript types.
  View the docs at `http://localhost:8090/admin/api-doc` (staff/admin login; Swagger **Authorize**
  needs a JWT from `POST /v1/auth/login`, pasted without the `Bearer ` prefix).
- Report worker tests: from `report-worker/`, run `go test ./...`.
- Full local stack: from `docker/`, run `docker compose up`.
- Frontend checks, from `frontend/`: `npm run lint`, `npm run typecheck`, and
  `npm test` (Vitest + React Testing Library, tests in `frontend/tests/`; `npm run test:watch` for watch
  mode). GitLab CI and GitHub Actions run `npm ci` and `npm test`.

## Local Test Environment

- Backend cache and logs live in `backend/var/`. Container commands may leave files owned by UID 82,
  preventing host-run tests from writing there.
- Backend integration tests use PostgreSQL `hotel_reservations_test`. Apply migrations to it
  independently; its migration history is separate from runtime app data.

Backend integration tests must run against a `*_test` database (they truncate tables).
In Docker, run from `docker/`: `docker compose exec -T -u root -e DATABASE_URL='postgresql://hotel:hotel@postgres:5432/hotel_reservations_test?serverVersion=18&charset=utf8' -e APP_ENV=test backend sh -c 'unset APP_DB_USER APP_DB_PASSWORD APP_DB_NAME; cd /app && php bin/console doctrine:migrations:migrate -n && vendor/bin/phpunit; status=$?; chown -R $(stat -c %u:%g /app/src) /app/var || exit $?; exit "$status"'`
(backend is mounted at `/app`; the `chown` keeps host-side `composer test`/lint working).
Tests requiring JWT signing need test keys matching `JWT_PASSPHRASE`; use
isolated test keys rather than replacing existing local keys. Set
`TEST_REDIS_URL` to an isolated Redis instance to exercise Redis integration.
The backend image excludes tests and the local `.env`, so standalone image tests
need the test sources, test environment variables, and test autoloading supplied.

For local backend prerequisites and API notes, read [README.md](README.md).
For the data model, API contract, concurrency design, and testing priorities, read
[docs/IMPLEMENTATION_PLAN.md](docs/IMPLEMENTATION_PLAN.md).

## Agent workflow

- Before backend changes, read `.claude/rules/backend-symfony.md`; before frontend
  changes, read `.claude/rules/frontend-nextjs.md`.
- Before report worker changes, read `.claude/rules/report-worker-go.md`.
- For reservation or inventory changes, also read `.claude/skills/reservation-domain/SKILL.md`.
- For a new `/v1` endpoint, read `.claude/skills/api-scaffold/SKILL.md`.
- Read `.claude/rules/git-and-ci.md` before changing migrations, reservation writes,
  or CI configuration.
- Keep controllers thin and preserve domain ownership under
  `backend/src/Domain/{Hotel,Reservation,Rate,Payment,User}`.
- Ask before adding a dependency to `backend/composer.json` or the future frontend
  `package.json`.
- For PHP upgrades, align Composer's requirement and lock metadata, Docker,
  CI, and docs; build the image and verify all required extensions and Composer
  platform requirements on the actual runtime. Check whether extensions are
  already built in before installing them: the PHP 8.5 FPM image supplies
  OPcache, and reinstalling it caused a build failure.

## When working in this repo, Claude should

- Never weaken the overbooking CHECK constraint or the reservation-ID-as-PK idempotency pattern to "make a test pass."
- Preserve one-way migration history for shared database constraints; add a new
  migration instead of editing an applied migration.
- Prefer constraint-protected writes: client-supplied reservation ID, DB `CHECK` for the ceiling, FKs with explicit delete behaviour. Map DB violations to domain exceptions → 409 in `DomainExceptionListener`.
- Frontend: the JWT lives in an HttpOnly cookie and must never reach client components. Customer mutations go through `frontend/app/api/customer/[...path]` (allow-listed paths/methods) and admin through `app/api/admin`; use `customerApi`/`hotelApi` in `lib/api.ts`, not ad hoc `fetch`.
- Frontend booking: the idempotency key is persisted per stay in `sessionStorage` (`lib/reservation-key.ts`) so a reload/retry reuses it; clear it only after a definitive response. The Rooms input is bounded by inventory only — `maxOccupancy` is guests per room, not a room cap.
- Backend changes that touch the reservation write path need the concurrency test (`ReservationConcurrencyTest`, including fractional-ceiling cases) updated; new endpoints need WebTestCase functional tests.
- Keep changes focused and validate with the narrowest relevant command before
  widening the test scope.
