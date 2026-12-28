---
applyTo: "backend/**"
---

# Backend — Symfony 8 / PHP 8.5+

Read the root `AGENTS.md` first. This file adds backend-specific guidance.

## Architecture and domain ownership

- Preserve the Symfony modular-monolith boundaries under `src/Domain/{Hotel,Reservation,Rate,Payment,User}`. Keep controllers, application/domain services, repositories, entities, and DTOs with their owning domain.
- Keep controllers thin: deserialize/validate, delegate to an application service, and create the response. Put orchestration and business rules in services; persistence-specific behavior belongs in repositories.
- Reservation and inventory writes remain in the same PostgreSQL database and transaction. Do not split this correctness path across services or databases.
- Follow existing dependency-injection and Symfony conventions. Do not add a package, bundle, or architectural abstraction without a concrete reason and user approval.

## Reservation and inventory

- `reservation.id` is a client-supplied UUID and the idempotency key. Never add Doctrine `GeneratedValue` or replace it with an auto-increment ID.
- Preserve the documented write order: insert with `ON CONFLICT (id) DO NOTHING`; on conflict, return the existing reservation only for the same owner and stay, without incrementing inventory; otherwise update every stay-night inventory row in the same transaction.
- The exact database rule is `CHECK (total_reserved * 10 <= total_inventory * 11)` under `check_room_count`. Do not use floating-point `1.1`, casts from floats, or an application-only pre-check as the concurrency guarantee.
- If a migration drops or replaces `check_room_count`, recreate the exact integer-safe constraint in that migration. An unrelated migration does not need to redefine it. Verify the resulting schema; grepping the migration source is insufficient.
- Stay dates are half-open: `[start_date, end_date)`. Require the inventory update to affect exactly the expected number of nights; otherwise roll back the entire transaction.
- Cancellation, payment rejection, and expiry release inventory exactly once, in the same transaction as the state transition.
- Translate actual DBAL/driver constraint exceptions into established domain exceptions and HTTP `409 Conflict`. Check installed Doctrine DBAL behavior rather than assuming a particular exception wrapper.
- Keep `RoomTypeInventory::overbookingCeiling()` consistent with SQL: `intdiv($inventory * 11, 10)`. Preserve fractional-ceiling tests.
- Do not replace the documented constraint-protected concurrency design with `SELECT ... FOR UPDATE` without an explicit architecture decision.

## Doctrine, schema, security, and API

- Keep entities/mappings consistent with the actual schema and `docs/IMPLEMENTATION_PLAN.md`. Update durable architecture/API decisions in docs; do not mechanically edit docs for implementation-only refactors.
- Shared/applied migrations are immutable. Add a new migration to correct a deployed/shared schema.
- Preserve `ON DELETE RESTRICT` for users, hotels, and room types referenced by reservations.
- Use integer minor units for money; do not persist or compare monetary values using PHP floats.
- Public `/v1` routes must be explicitly allow-listed with anchored `security.yaml` patterns. Everything else remains protected. Extend `RouteAuthorizationMatrixTest` when routes or authorization change.
- Use voters for subject-dependent permissions; role attributes are appropriate for simple staff-only gates. Keep authorization logic out of controller bodies.
- Preserve login throttling and registration rate limiting, including their cache pools and tests.
- Every new `/v1` operation needs OpenAPI attributes. Public operations explicitly declare `security: []` when a global bearer scheme is configured; protected operations document relevant 401/403 responses.
- After route, DTO, serializer, or OpenAPI changes: from `backend/`, run `composer openapi:dump` and `composer openapi:check`; then from `frontend/`, run `npm run gen:api` and `npm run check:api`. Review generated diffs; do not hand-edit `openapi.json` or `frontend/lib/openapi.d.ts`.
- Preserve the API docs UI's staff-only access and same-origin request restrictions. Do not expose credentials to browser code or persist Swagger authorization state.

## Verification

- Every new endpoint needs a functional `WebTestCase` for the real route, security, serialization, and response contract.
- Reservation write-path changes need idempotency, concurrency, partial-window rollback, and exactly-once release tests, including fractional 110% boundaries.
- Keep PHPStan clean at the configured level. Do not suppress errors without a specific code comment explaining why.
- Check installed vendor signatures before using framework constructor/named arguments.
- Run `composer lint` and `composer test` from `backend/` with PHP `^8.5`. If host PHP is incompatible, use the project's supported Docker environment; do not weaken Composer platform requirements.
- The host may lack `ext-amqp`; use the documented Composer platform workaround only for dependency-management commands that need it. Do not conceal runtime extension failures in the actual container.
