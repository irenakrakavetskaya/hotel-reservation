# Architecture

## System overview

The Hotel Reservation System is a modular hotel reservation platform for browsing hotels and rooms, checking availability, booking stays, processing mock payments, managing inventory, and generating reservation reports.

The application consists of a Symfony modular monolith, a Next.js frontend,
a Go worker for asynchronous PDF generation, and an optional Go assistant
service using the Copilot SDK.

## Technology stack

| Area | Technology |
|---|---|
| Backend | Symfony 8, PHP 8.5, Doctrine ORM |
| Database | PostgreSQL 18 |
| Cache | Redis 7 |
| Frontend | Next.js 16, React 19, TypeScript |
| Reverse proxy | Nginx |
| Message broker | RabbitMQ |
| Background reports | Go worker |
| Hotel assistant | Go service, Copilot SDK |
| Real-time notifications | Centrifugo WebSockets |
| Local infrastructure | Docker Compose |

## Backend structure

The backend follows a modular monolith architecture. Domain code is organized under:

`backend/src/Domain/{Hotel,Reservation,Rate,Payment,User,Report,Assistant}`

The main domain modules are:

- **Hotel** — hotels, rooms, and room types.
- **Reservation** — reservation lifecycle and inventory coordination.
- **Rate** — room rates and rate recomputation.
- **Payment** — mock payment processing.
- **User** — authentication, users, and roles.
- **Report** — report generation and processing.
- **Assistant** — authenticated assistant requests, user-scoped short-lived
  conversation history, rate limits, and the internal Go service client.

These modules belong to one Symfony application rather than independently deployed services.

## Main application flows

### Hotel browsing and availability

The frontend communicates with the Symfony API to retrieve hotels, room types, and availability.

Redis provides cache-aside reads for hotels, room types, rooms, availability, and rates. PostgreSQL remains the source of truth.

### Reservation processing

The client supplies `reservationID` when creating a reservation and reuses it for retries. The identifier is the reservation primary key and provides idempotency.

Reservation and inventory writes share one PostgreSQL transaction. The database `check_room_count` constraint enforces the 10% overbooking ceiling.

Stay dates use the half-open interval `[startDate, endDate)`.

Cancellation rejects partial inventory release and rolls back the transaction.

Cache entries are invalidated or refreshed only after successful database writes. Redis cache generations are incremented atomically.

### Authentication

Next.js route handlers store JWTs in an HttpOnly, SameSite=Lax cookie. JWTs are never stored in browser local storage.

The API reloads current user roles from the database for each request. The frontend reflects role changes at the next login because roles are also included in the JWT.

### Hotel assistant

When enabled, the customer chat at `/assistant` sends messages through the
same-origin Next.js proxy. Symfony authenticates and rate-limits each request,
keeps the last five exchanges in Redis for 30 minutes under a
user-and-conversation-scoped key, and calls the internal Go service using a
shared secret. The Go service uses only public hotel, room-type, and
availability APIs as Copilot tools; it has no reservation tools and no
published Compose port. The GitHub token is available only to the Go service.
The feature is disabled unless the Compose profile and frontend feature flag
are enabled.

### Asynchronous report generation

Report generation uses an asynchronous workflow:

1. Symfony creates a report request and records an outbox entry.
2. The scheduler publishes pending entries to RabbitMQ every 10 seconds.
3. The Go worker generates the PDF.
4. The Symfony results consumer updates the report status.
5. The PDF is stored in the shared `reports_data` volume.
6. The API provides access to completed reports.

The report worker uses a read-only database role. The API mounts report storage read-only.

### Real-time notifications

Symfony sends best-effort report invalidations to Centrifugo after committed report changes.

Staff browsers receive WebSocket notifications and fetch authoritative report state over HTTP. The frontend also reconciles report state every 30 seconds and after reconnection.

WebSocket messages are notifications, not the source of truth.

## Important consistency rules

- PostgreSQL is the source of truth; Redis is a read accelerator.
- Reservation and inventory mutations share a database transaction.
- Cache invalidation happens after successful database writes.
- Reservation IDs provide idempotency.
- Stay dates use half-open intervals.
- Report generation is asynchronous.
- The assistant is read-only and never receives reservation data.
- WebSocket notifications are reconciled against authoritative HTTP responses.

## Related documentation

- [API](api.md)
- [Development](development.md)
- [Operations](operations.md)
- [Deployment](deployment.md)