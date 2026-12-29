# Implementation Plan — Hotel Reservation System

## 0. Foundational decision: monolith-first

Symfony modular monolith with clear domain boundaries (`Hotel`, `Rate`, `Reservation`, `Payment`), not five microservices, for v1. Reasons:

- Reservation + Inventory must share a transaction/DB anyway (see Concurrency, below) — splitting them into separate services buys nothing and adds network hops to the hottest path.
- Hotel/Rate data is read-heavy and cacheable regardless of whether it's a separate deployable.
- You can extract a service later (e.g., Payment, once a real processor is integrated) once the domain boundary has proven stable.

Module boundaries are enforced by directory structure + Symfony service visibility, not network calls, until there's a concrete reason (independent scaling, independent deploy cadence, separate team ownership) to split one out.

## Current implementation status

This document records architecture and domain invariants. For the current
endpoint contract and examples, use [docs/api.md](api.md); the root
`openapi.json` is the generated API schema.

Implemented: the Symfony domain modules, customer registration and booking
flows, staff hotel/room/role management, reservation concurrency guarantees,
dynamic rates, Redis caching, asynchronous PDF reports, report status
notifications, and frontend customer/staff pages.

Not implemented or not enabled: real payment processing, assignment of a
physical room to a reservation, and automated staging/production deployment.
Local staging recovery instructions are not a production backup procedure.
Keep this status summary aligned with the implementation when these boundaries
change.

## 1. Data model

### `hotel`
`id, name, address, city, country, star_rating, description, amenities (jsonb), created_at, updated_at`

### `app_user`
`id, email, roles (jsonb), password` — identity store for API authentication.
`roles` always receives `ROLE_USER` at runtime. Public registration only ever
creates `ROLE_USER`; `ROLE_STAFF` / `ROLE_MANAGER` / `ROLE_ADMIN` are granted by an admin through
the user-management API (§2) or bootstrapped with
`php bin/console app:user:promote <email> --role=ROLE_ADMIN|ROLE_MANAGER|ROLE_STAFF`.
Assignable roles are limited to `ROLE_STAFF`, `ROLE_MANAGER` and `ROLE_ADMIN`
(`User::ASSIGNABLE_ROLES`). No migration was needed: `roles` was already jsonb.

### `room_type`
`id, hotel_id (FK), name, description, max_occupancy, base_price, amenities (jsonb)`

### `room`
`id, hotel_id (FK), room_type_id (FK), room_number, floor, status (active/maintenance/inactive)`
Individual physical rooms exist for admin/maintenance purposes; **reservations are against room *types*, not specific physical rooms**, per the API design (`roomTypeID`, `roomCount`). Physical-room assignment (if needed at check-in) is a separate, later concern.

### `room_type_rate`
`hotel_id, room_type_id, date, price` — composite PK `(hotel_id, room_type_id, date)`. Populated by room-type writes and the pricing job (§4).

### `room_type_inventory`
`hotel_id, room_type_id, date, total_inventory, total_reserved` — composite PK `(hotel_id, room_type_id, date)`.

```sql
CREATE TABLE room_type_inventory (
    hotel_id BIGINT NOT NULL,
    room_type_id BIGINT NOT NULL,
    date DATE NOT NULL,
    total_inventory INT NOT NULL,
    total_reserved INT NOT NULL DEFAULT 0,
    PRIMARY KEY (hotel_id, room_type_id, date),
    CONSTRAINT check_room_count CHECK (total_reserved * 10 <= total_inventory * 11)
);
```

Pre-populated 2 years out by a scheduled job (Symfony Messenger + cron, or a `symfony/scheduler` recurring message); extended daily as dates roll forward.

### `reservation`
`id (= client-supplied reservationID, UUID), user_id, hotel_id, room_type_id, start_date, end_date, room_count, status, total_price, created_at, updated_at, expires_at`
`id` is the **primary key and the idempotency key** — no separate idempotency table needed.

`user_id` references `app_user (id)` via `fk_reservation_user` with `ON DELETE RESTRICT`: users who hold reservations cannot be deleted, and direct writes cannot create orphaned reservations.

`status` enum: `pending, paid, refunded, canceled, rejected, expired`. Once
expiry is activated, every pending row has a deadline. Terminal and legacy
rows may have a null `expires_at`.

### `reservation_report`
`id (UUID), requested_by (FK app_user), period_from, period_to, status
(pending/processing/done/failed), artifact_key, error_message, created_at,
updated_at, started_at, finished_at`. Reports are filtered by reservation
`created_at` in UTC calendar days, with a maximum one-year range. The initial
report includes reservation counts by current status and the sum of
`total_price` for currently `paid` reservations only. `total_price` is in cents
and report amounts use the existing USD display convention. There is no
historical payment/status ledger or historical inventory snapshot, so this
report does not claim net revenue, past occupancy, no-show/check-out, booking
source, or guest metrics.

`report_outbox` stores the versioned JSON generation request in the same
transaction as its report row. A publisher forwards pending rows to RabbitMQ;
the Go worker publishes progress and terminal result messages for Symfony to
consume. Symfony remains the only writer of report state. Duplicate delivery
is expected and handled idempotently.

## 2. API surface

The current Symfony API is rooted at `/v1`. It covers authentication and
registration, hotel and room management, availability, reservations, mock
payments, the read-only hotel assistant, staff user management, and
asynchronous reports. The complete route list, request/response examples, and access rules are maintained in
[docs/api.md](api.md) and the generated root OpenAPI schema.

The main design constraints are:

- Public registration creates only `ROLE_USER`; staff/admin roles are assigned
  by an administrator or the trusted bootstrap command.
- Hotel/room writes require staff; user-role management and reports require
  admin and staff access respectively.
- Reservation creation uses the client-supplied reservation UUID as its
  idempotency key and primary key. Creation and cancellation update inventory
  transactionally.
- Payment is a mock state transition. A rejection releases held inventory
  exactly once.
- Reports are staff-facing asynchronous jobs. Their counts and paid totals
  reflect current reservation state, not historical revenue.
- The assistant is a `ROLE_USER` feature for hotel, room-type, availability,
  and price questions only. Symfony owns authentication, per-user limits, and
  user-scoped conversation history; the Go service cannot read or mutate
  reservations.

Symfony Security uses `ROLE_USER`, `ROLE_STAFF`, `ROLE_MANAGER`, and `ROLE_ADMIN`; admins inherit
manager access, and managers inherit staff access. JWT authentication uses LexikJWTAuthenticationBundle. The API
reloads current roles from the database for each request. Frontend role-based
navigation reflects JWT claims at the next login, and existing Centrifugo
connections remain valid until their short-lived token expires.

`security.yaml` defines `role_hierarchy: ROLE_ADMIN: ROLE_MANAGER` and `ROLE_MANAGER: ROLE_STAFF`, so admins and managers pass
every staff check. The JWT payload is `{iat, exp, roles, username}` with a 1h
TTL, and `User::getRoles()` returns the stored roles plus `ROLE_USER` (no
hierarchy expansion), so the frontend treats `ROLE_ADMIN` and `ROLE_MANAGER` as staff itself.
The frontend's JWT role display updates at the user's next login; the backend
re-loads current roles from the DB on each request. Existing Centrifugo
connections are not immediately revoked after logout or role changes: their
two-minute tokens expire, and refresh rechecks API authorization.

Domain exceptions are mapped to HTTP codes in `DomainExceptionListener`
(e.g. `UserNotFoundException` → 404, `RoleChangeNotAllowedException` → 409).

## 3. Concurrency & idempotency (the core of the system)

**Double-click / retry protection:** `reservation.id` is client-generated (UUID v4 or v7) and is the primary key. `POST /v1/reservations` does an `INSERT ... ON CONFLICT (id) DO NOTHING`; if no row was inserted, return the existing reservation only to its owner and only for the same hotel, room type, dates and room count. Different owners receive 403 before stay comparison; changed stays receive `reservation_id_reused` (409). No retry modifies inventory or the deadline.

**Concurrent booking protection (the last-room race):** Two layers, not one:

1. **Database CHECK constraint** (`check_room_count`, above) is the actual safety net — it is impossible to violate the 110% ceiling no matter what the application does or doesn't check first.
2. **Transaction pattern** for the write path:
   ```sql
   BEGIN;
   INSERT INTO reservation (...) VALUES (...)
   ON CONFLICT (id) DO NOTHING;
   -- If the insert affected no rows, check owner and stay before returning the existing row.
   -- Validate the start date and read the complete rate window for new rows.
   -- Set total_price to the calculated amount in integer cents.
   UPDATE room_type_inventory
   SET total_reserved = total_reserved + :roomCount
   WHERE hotel_id = :hotelId AND room_type_id = :roomTypeId
     AND date >= :startDate AND date < :endDate;
   -- if the CHECK constraint is violated on any row, Postgres raises and the whole
   -- transaction rolls back automatically
   COMMIT;
   ```
   The transaction-local insert uses a provisional zero total, which is
   replaced before commit. Date or rate failures roll back the insert.
   The insert precedes those checks and the inventory update so an
   idempotency conflict returns the existing result without double-counting.
   Catch the constraint-violation exception in the Symfony repository layer and translate it to a 409 Conflict ("not enough inventory") rather than a 500.
3. Do **not** rely on `SELECT ... FOR UPDATE` as the primary mechanism — it works but serializes all bookings for a given date range and is harder to reason about under Doctrine's unit-of-work. Use the constraint as the guarantee and treat any explicit locking as an optional throughput optimization if profiling shows contention.

All stay date ranges are half-open (`[start_date, end_date)`), so the checkout
date is not held or billed. The transaction must reject a partial inventory
window; an update affecting fewer rows than the number of stay nights rolls
back together with the reservation insert.

**Cancellation** decrements `total_reserved` in the same transactional pattern and sets `reservation.status = 'canceled'`.

**Expiry:** when explicitly activated, PostgreSQL assigns new pending holds a
configured deadline. Payment checks database wall-clock time after acquiring
the reservation lock. The expiry job locks an overdue pending row, changes it
to `expired`, releases every stay night, and records an availability-cache
invalidation in one transaction. Cancellation of an expired reservation is a
no-op. A separate retryable outbox dispatch bumps Redis after commit; outages
can temporarily leave stale reads until a retry or the cache TTL. See
[operations](operations.md) for staged activation and bounded job throughput.

## 4. Dynamic pricing

`PriceCalculator` derives date-specific rates from projected occupancy and the
room type's base price. Room-type creation and base-price changes synchronously
recompute rates for the rolling inventory window in the same transaction. The
daily job also recomputes rates; rates are not calculated live for each page
request. Rate writers serialize on the room-type row and read the current base
price after acquiring that lock; this does not replace the inventory CHECK.
If inventory days are missing during a base-price update, existing days are
repriced and stale rates for missing days are removed. The scheduled job skips
an incomplete window and logs a warning.
The room-type availability endpoint combines inventory with those precomputed
per-date rates and returns the booking price. Physical-room detail endpoints
return room data, not date-based prices. See [docs/api.md](api.md) for the
current endpoint contract.

## 5. Caching layer (Redis)

Redis is a read accelerator and supports rate limiting and scheduler state;
PostgreSQL remains the source of truth. Cache-aside reads cover hotel/room data,
availability, and rates. Writes invalidate affected cache
generations only after successful database commits. Rate and availability
entries use separate generations and refill lazily after invalidation. Cache
behavior and operational checks are
described in [docs/architecture.md](architecture.md) and
[docs/operations.md](operations.md).

## 6. Frontend (Next.js 16)

- Hotel and room-type browse/detail pages use Server Components and the shared
  API wrapper with Next.js caching where appropriate. Availability is
  rechecked without caching during booking.
- Booking uses a Client Component for stay dates, room count, availability, and
  reservation state. It submits a client-generated reservation UUID;
  `sessionStorage` persists the key per stay so network retries reuse it.
  Clear the key only after a definitive response. Payment is a mock
  approve/reject action, not a payment form or external processor.
- Admin panel (implemented): `/admin/...`, see §6.1.
- Data fetching uses Next.js fetch caching for suitable server reads and local
  component state for interactive forms. React Query and Redux are not
  currently used. Keep the booking action disabled while a request is in
  flight; this is a UX safeguard, while the idempotency key and database
  constraint provide correctness.
- Visual design, date/rate hierarchy and customer form validation follow
  [the design system](../design-system/hotel-reserve/MASTER.md).
- The optional hotel assistant is available at `/assistant` to signed-in
  users when `ASSISTANT_ENABLED=1`. Browser mutations use the same-origin
  customer API proxy; the Copilot token remains in the Go service.

### 6.1 Admin panel (implemented)

Routes under `frontend/app/admin/`:

| Route | Access | Purpose |
|---|---|---|
| `/admin` | staff, admin | dashboard / entry points |
| `/admin/hotels`, `/new`, `/[hotelId]/edit` | staff, admin | hotel CRUD |
| `/admin/hotels/[hotelId]/room-types` (+ `/new`, `/[id]/edit`) | staff, admin | room type CRUD |
| `/admin/hotels/[hotelId]/rooms` (+ `/new`, `/[id]/edit`) | staff, admin | physical room CRUD |
| `/admin/users` | admin only | list all accounts, search and filter by role, toggle `ROLE_STAFF` / `ROLE_MANAGER` / `ROLE_ADMIN` |
| `/admin/reports` | staff, admin | generate reports, monitor status, download completed PDFs |

Design decisions:

- **Server-side guard.** `app/admin/layout.tsx` decodes the `access_token`
  cookie (`lib/session.ts`: `decodeSession`, `isStaff`, `isAdmin`) and redirects
  anonymous visitors to `/login?next=/admin` (`lib/safe-redirect.ts` rejects
  open redirects) or returns 404 for signed-in users without the role. The
  decode does **not** verify the signature; it only gates UI. The backend
  voters/role checks are the real authorization.
- **Nav.** `components/AuthNav.tsx` (server component) shows an "Admin" link for
  staff and admins.
- **Reads** happen in server components via `lib/admin-data.ts` with
  `cache: 'no-store'`.
- **Writes** go from the browser (`lib/admin-client.ts`) to a same-origin proxy,
  `app/api/admin/[...path]/route.ts`. It whitelists paths by regex, allows only
  POST/PUT/DELETE, attaches the Bearer token from the HttpOnly cookie (the
  token is never exposed to client JS) and calls `revalidatePath('/hotels',
  'layout')` on success so the `revalidate: 60` public pages refresh.
- **Customer mutations** (`customerApi` in `lib/api.ts`: create/cancel reservation,
  payment) use the same pattern via `app/api/customer/[...path]/route.ts`, which
  allows only `POST reservations|payments` and `DELETE reservations/{uuid}`.
  Server pages pass client components `isSignedIn`, never the JWT; availability
  checks are public and sent without a token.
- **Forms.** `components/admin/AdminForm.tsx` is driven by a `resource` key
  (`hotel | roomType | room`) with field definitions and mappers in
  `lib/admin-forms.ts` (prices entered in dollars, sent as integer cents).
  Backend 422 `violations` are mapped to field errors; 401/403 get friendly
  messages. `DeleteButton` and `RoleToggles` cover delete and role changes.
- **Auth pages.** Login/register do a full navigation after success
  (`lib/navigation.ts` `hardNavigate`) so the server-rendered nav picks up the
  new cookie; the login page honours `?next=`.

Tests: `frontend/tests/` covers session decoding, safe redirect, form mappers,
the proxy route, the admin layout guard, `AuthNav`, and the admin components
(125 tests in total). Backend: `UserAdminControllerTest` (8 tests) covers
auth, voter, last-admin protection and validation.

## 7. Deployment

- `docker/Dockerfile.backend` — multi-stage: Composer dependencies → PHP-FPM runtime; Nginx is a separate reverse-proxy container in the local Compose stack.
- `docker/Dockerfile.frontend` — multi-stage: `npm ci && npm run build` → Next.js standalone runtime image. The Dockerfile defaults to Node 26, matching CI.
- `docker-compose.yml` — `backend`, `frontend`, `scheduler`, `postgres`, `redis`, `nginx` (reverse proxy on `:8090`), for local dev.
  - The `frontend` image is a build, not source-mounted: rebuild with
    `docker compose up -d --build frontend` after frontend changes. The backend
    mounts its source.
  - `docker/nginx/default.conf` routes `/v1/*` and `/_profiler|_wdt` to
    PHP-FPM and everything else to Next.js. It uses Docker's DNS resolver with
    upstreams held in variables, so recreating `backend`/`frontend` does not
    leave nginx pointing at a stale IP (previously a 502).
- Git hooks in `.githooks/`: `pre-commit` runs `composer lint` and frontend
  lint/typecheck; `pre-push` runs `composer test` and `npm test`. Both load nvm
  when `npm` is not on PATH (git GUIs skip the login shell). PHP files use LF
  endings (`.gitattributes`), which PER-CS requires.
- `.gitlab-ci.yml` stages: `lint → test → build → deploy`.
  - `lint`: php-cs-fixer + phpstan (backend), eslint + tsc (frontend).
  - `test`: PHPUnit against a PostgreSQL 18 service and the dedicated
    `hotel_reservations_test` database, plus frontend unit tests.
  - `build`: only on the default branch and tags; builds and pushes both images
    to the GitLab registry. Images use the Git tag on tag pipelines or the
    short commit SHA on default-branch pipelines; `latest` is updated only by
    default-branch builds.
  - Workflow rules keep merge-request pipelines and suppress duplicate branch
    pipelines only for pushes to branches with open merge requests. Backend
    and frontend lint/test jobs run for their changed areas on other branches
    and merge requests, and always on the default branch and tags.
  - `deploy`: staging and production are manual placeholders, not real
    deployments. Running either placeholder exits with an explicit
    "deployment is not configured" error; the optional jobs do not block
    pipeline success.
- Before enabling real deployment, choose and provision the target and
  deployment mechanism, set real environment URLs, and replace both placeholder
  scripts. Configure protected GitLab environment-scoped variables for
  deployment credentials and runtime settings; never put secrets in the
  repository or bake them into images. The target must pull the matching
  commit/tag images and provide backend `APP_ENV=prod`, `APP_SECRET`,
  `DATABASE_URL`, `REDIS_URL`, and `JWT_PASSPHRASE`, plus frontend
  `AUTH_COOKIE_SECURE`, `API_SERVER_URL`, and `NEXT_PUBLIC_API_URL`. Add an
  explicit migration, health-check, and rollback procedure before production
  deployment is enabled. Keep production manual-gated until rollback is agreed.

## 8. Build order (suggested milestones)

**Status:** the original milestones are implemented, including reservation
concurrency tests, hotel/room/room-type CRUD, rates, Redis caching, customer
booking, cancellation, mock payments, registration, role management, the admin
panel, local Docker, and Git hooks. Asynchronous reports and protected OpenAPI
documentation were added later. Remaining product/deployment boundaries are
listed in [Current implementation status](#current-implementation-status).

1. Symfony skeleton + Doctrine entities + migrations for all tables above (no business logic yet).
2. `room_type_inventory` pre-population job + the two-year rolling window job.
3. Reservation write path end-to-end (idempotent insert + constraint-protected inventory update) with tests specifically simulating the concurrent-last-room race (two parallel requests in a test).
4. Hotel/Room CRUD + staff auth.
5. Rate calculation job + `room_type_rate` read path.
6. Redis caching layer for inventory reads and hotel/room static data.
7. Next.js hotel/room/booking pages against the real API.
8. Admin panel.
9. Cancellation flow + inventory release.
10. Docker + CI pipeline (can be stood up in parallel with step 1, iterated throughout — don't leave it to the end).

## 9. Testing priorities

- **Concurrency test is the highest-value test in the whole system**: spin up N parallel `POST /v1/reservations` requests against a room type with `total_inventory=1` (or few) and assert exactly `total_inventory * 1.1` (rounded down) succeed, the rest get 409s, and the DB constraint is never violated even if the application logic has a bug.
- Idempotency test: same `reservationID` submitted twice (sequentially and concurrently) → exactly one reservation row, same response both times.
- Overbooking boundary test: exactly at 110% succeeds, one more fails.
- Fractional-ceiling boundaries: concurrency cases where `total_inventory * 1.1`
  is not an integer (5, 9, 11, 15, 19) must floor, plus multi-night all-or-nothing.
- Hotel/room CRUD (`HotelControllerTest`, `RoomControllerTest`): staff-only writes
  (401/403), validation (422), cross-hotel 404/422, duplicate room number 409, and
  409 when deleting a hotel or room type that still has reservations.
- Jobs (`InventoryPrepopulationJobTest`, `RateRecomputeJobTest`): backfill/daily
  extension idempotency, `total_reserved` untouched, occupancy-based pricing, and
  skipping incomplete inventory windows.
- Admin/role tests: only admins can list users and change roles, the last admin
  cannot be demoted, plain users get 403/404 on `/admin` and the proxy.

Run backend tests against the **test** database only (they truncate tables):
`APP_ENV=test` with `DATABASE_URL` pointing at `hotel_reservations_test`. Use
the Docker test command in `AGENTS.md` to restore host ownership of generated
files after container tests.

## Inventory sync on room changes

Room create/update/delete (including moving a room between room types or
changing its status) and room-type creation reconcile `room_type_inventory.total_inventory`
for the affected room type(s) over today → +730 days, in the same DB
transaction as the room change (`InventoryReconciler`). `total_reserved` and
past dates are never touched. If the new capacity would fall below what
future reservations already hold, the `check_room_count` constraint rejects
it and the API returns 409 with nothing changed.
