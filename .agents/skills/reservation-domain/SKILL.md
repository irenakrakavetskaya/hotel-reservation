---
name: reservation-domain
description: >
  Use whenever implementing, reviewing, or modifying Reservation or Inventory
  behavior: room_type_inventory, reservation writes, POST/DELETE
  /v1/reservations, cancellations, overbooking, concurrency, retries, or
  idempotency. Apply before even a small change to this critical path.
---

# Reservation Domain Skill

The system's booking guarantee depends on the idempotency key, a single transaction, and the PostgreSQL constraint working together. Read `AGENTS.md` and sections 1 and 3 of `docs/IMPLEMENTATION_PLAN.md` before changing this path.

## Required write pattern

### Create reservation

1. Validate the client-supplied `reservationID` as a UUID at the API boundary. It is the `reservation.id` primary key and idempotency key; never generate a replacement on the server for a retry.
2. Begin one PostgreSQL transaction.
3. Insert the reservation first using `INSERT ... ON CONFLICT (id) DO NOTHING`.
4. If the insert affected zero rows, fetch the existing reservation. Check ownership before comparing the stay; return it only for the same owner and stay. Do not update inventory for this retry.
5. If inserted, increment `room_type_inventory.total_reserved` for every night in `[start_date, end_date)` in the same transaction.
6. Require the update to affect exactly the number of stay nights. A partial window is an error; roll back the entire transaction, including the reservation insert.
7. Let the database constraint reject any over-limit row. Translate the check-constraint violation into the domain error/HTTP `409 Conflict` used by the API.

### Exact overbooking rule

The database guarantee is the integer-safe constraint:

```sql
CHECK (total_reserved * 10 <= total_inventory * 11)
```

It represents a floor-rounded 110% ceiling. The matching application calculation is:

```php
intdiv($inventory * 11, 10)
```

Do not use `total_inventory * 1.1`, float casts, or a read-then-write availability check as the safety mechanism. Application checks may provide an early user-friendly response, but only the database constraint and transaction protect against concurrent requests.

### Cancel, reject, or expire

- Change reservation state and decrement inventory in the same transaction.
- Release inventory only on the first transition that owns the hold. A repeated cancellation or a rejection after inventory was already released must not decrement again.
- Check the affected date-row count and fail atomically if the expected inventory rows are missing.

## Design constraints

- Reservation and inventory stay in one database and one transaction.
- Do not replace the CHECK-based concurrency design with `SELECT ... FOR UPDATE` without an explicit architecture decision and evidence that locking is needed.
- Preserve half-open stay dates: check-in is included; checkout is excluded.
- Physical-room and room-type changes use `InventoryReconciler` in the same database transaction. Reject capacity reductions that would invalidate held reservations.
- Redis is a cache, not a lock or source of truth. Cache invalidation/update occurs after commit.
- Preserve foreign keys and delete restrictions for referenced users, hotels, and room types.
- Persist monetary values as integer cents.

## Migrations

- Never rewrite an applied/shared migration.
- A migration that drops or replaces `check_room_count` must recreate the exact integer-safe constraint. An unrelated migration does not need to repeat it.
- Verify the resulting database schema and migration behavior; a grep for the constraint name is not enough.
- Keep the implementation guide and tests aligned if the actual invariant changes. Do not update `CLAUDE.md` as a source of truth; shared project invariants live in `AGENTS.md`.

## Tests required before calling the change complete

- Idempotent retry: same UUID returns the existing reservation and does not increment inventory twice.
- Concurrent bookings at and around the 110% boundary, including fractional inventory cases.
- Constraint violation is translated to the expected domain error/409, not a 500.
- Partial inventory window causes full rollback.
- Cancellation, rejection, and expiry release inventory exactly once.
- Reservation write-path changes update the existing concurrency test suite (including `ReservationConcurrencyTest`) and relevant functional tests.

Run the narrow tests first, then the backend test suite from `backend/` with PHP `^8.5`. Report any test you could not run; do not claim success based on static inspection alone.
