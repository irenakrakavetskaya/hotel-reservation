# Backend rules — Symfony 8 / PHP 8.5+

Read this before changing files under `backend/`. These rules supplement the shared invariants in the root `AGENTS.md`.

## Architecture and ownership

- Keep the modular-monolith boundaries under `src/Domain/{Hotel,Reservation,Rate,Payment,User}`. Put controllers, application/domain services, repositories, entities, and DTOs with the owning domain; do not create a new flat controller/service layer at the root merely for convenience.
- Keep controllers thin: deserialize and validate the request, call an application/domain service, and return the response. Put orchestration and business rules in services; put persistence-specific behavior in repositories.
- Keep Reservation and Inventory in the same PostgreSQL database and transaction. Do not split their write path across services or databases.
- Use dependency injection/autowiring and existing Symfony conventions. Do not introduce a new abstraction, bundle, or package without a concrete need and user approval for dependencies.

## Reservation and inventory persistence

- `reservation.id` is the client-supplied UUID and primary key. Never add Doctrine `GeneratedValue` or an auto-increment sequence for it.
- Creation follows the documented idempotent order: insert reservation with `ON CONFLICT (id) DO NOTHING`; on conflict, return the existing reservation only for the same owner and stay without touching inventory. If inserted, increment inventory for every stay night in the same transaction.
- The `check_room_count` database constraint must remain exactly integer-safe: `CHECK (total_reserved * 10 <= total_inventory * 11)`. Do not replace it with floating-point arithmetic or rely on a pre-check as the concurrency guarantee.
- If a migration changes or drops the constraint, recreate the exact constraint in that migration. An unrelated migration that merely touches another column does not need to redefine it. Review the resulting schema, not just whether a string appears in the migration source.
- The inventory update must affect exactly the number of stay nights in the half-open interval `[start_date, end_date)`. If fewer rows are updated, fail and roll back the reservation write.
- Cancellation, payment rejection, and expiry release inventory exactly once in the same transaction as the status transition. Repeated state transitions must not double-decrement.
- Translate database constraint/unique violations at the repository or application boundary into domain exceptions and the established HTTP response (normally `409 Conflict`). Do not leak driver exceptions or SQL details to API clients. Check the installed Doctrine DBAL version and actual exception class before writing a catch clause; do not assume every DB driver/version surfaces the same wrapper.
- Keep `RoomTypeInventory::overbookingCeiling()` consistent with the SQL rule: `intdiv($inventory * 11, 10)`. Preserve fractional-ceiling test cases.
- Use row locking only if the documented design is intentionally changed and justified; the database CHECK plus transactional update is the current correctness mechanism.

## Doctrine, schema, and migrations

- Entities and mappings must match the actual schema and the data model in `docs/IMPLEMENTATION_PLAN.md`. Update the plan/API docs when a durable architectural or contract decision changes; do not mechanically edit docs for an implementation-only refactor.
- Migrations are append-only once shared/applied. Never edit an applied migration to fix forward; add a new migration.
- Preserve foreign-key behavior, especially `ON DELETE RESTRICT` for users/hotels/room types referenced by reservations.
- Room/room-type changes must use the existing inventory reconciliation workflow (`InventoryReconciler`) and its transaction semantics. Do not update physical room rows and inventory in separate commits.
- Use integer minor units for money. Avoid PHP floats for persisted prices, totals, and comparisons.

## Security and API contract

- Public `/v1` routes must be explicitly allow-listed in `security.yaml` with anchored patterns. All other API routes remain protected. Extend `RouteAuthorizationMatrixTest` when adding or changing protected routes.
- Use Symfony voters for subject-dependent permissions; plain role attributes are appropriate for simple staff-only CRUD gates. Keep authorization decisions out of controller bodies.
- Login throttling and registration rate limiting are part of the security contract. Preserve their configured cache pools and tests.
- Every new `/v1` operation needs OpenAPI attributes. Public routes must explicitly declare `security: []` when a global bearer scheme is configured; protected operations must document relevant 401/403 responses.
- After changing routes, DTOs, serializers, or OpenAPI attributes, run `composer openapi:dump`, `composer openapi:check`, then regenerate and check frontend API types (`npm run gen:api`, `npm run check:api` from `frontend/`). Review the generated diff; never hand-edit generated `openapi.json` or `frontend/lib/openapi.d.ts`.
- The API documentation UI is staff-protected. Preserve the same-origin request interceptor restrictions, omit credentials where the current implementation requires it, and do not persist Swagger authorization state.

## Quality and verification

- Every new endpoint needs a functional `WebTestCase` that exercises the real route, security, serialization, and response contract; add focused unit tests for domain logic as useful.
- Reservation write-path changes require concurrency/idempotency tests, including fractional 110% ceiling cases and retries. Test partial date-window behavior and exactly-once inventory release when affected.
- Keep PHPStan clean at the configured level. Do not suppress errors with `@phpstan-ignore` without a specific explanation in the code.
- Check installed vendor signatures before using framework constructor arguments or named arguments; Symfony major versions can change APIs.
- Run `composer lint` and `composer test` from `backend/` with PHP `^8.5`. If host PHP is incompatible, use the project's supported Docker test/lint environment rather than changing Composer platform requirements to make the host pass.
- The host may lack `ext-amqp`; use the project's documented Composer platform workaround only for dependency-management commands that need it. Do not hide runtime extension failures in the actual container.
