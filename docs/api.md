# API

## Base URL

With the default Docker Compose configuration:

```text
http://localhost:8090/v1/
```

## OpenAPI documentation

Staff and administrators can access the documentation UI at:

```text
/admin/api-doc
```

The user must be signed in. Symfony verifies the session token and current staff role before returning the documentation.

The UI serves bundled assets and fetches its schema through an authorized same-origin proxy.

Direct backend access to the OpenAPI schema requires a staff bearer token:

```text
/v1/admin/api-doc/openapi.json
```

Documentation responses are not cached.

Swagger UI assets are bundled and work offline rather than loading from a third-party CDN. The Twig bundle is a runtime dependency, so the documentation UI is available in production installs as well as development.

### Swagger authorization

The Swagger **Authorize** button accepts a separately obtained API bearer token.

It does not use or expose the frontend's HttpOnly session cookie, and the token is not persisted by the UI.

Interactive requests can make real changes. Use test accounts and data when appropriate.

### Updating the API specification

After changing API controllers or DTOs, regenerate the OpenAPI specification and frontend types:

```bash
cd backend && composer openapi:dump && cd ../frontend && npm run gen:api
```

CI checks:

```bash
composer openapi:check
npm run check:api
```

The committed `openapi.json` is generated from backend metadata. Frontend type generation does not require a running backend.

Route and contract tests supplement these checks; generated-file comparisons alone cannot prove that documentation matches runtime behavior.

## Authentication

### Login

```http
POST /v1/auth/login
```

Request fields:

- `email`
- `password`

### Registration

```http
POST /v1/auth/register
```

Request fields:

- `email`
- `password`
- `passwordConfirmation`

Passwords must be between 8 and 255 characters.

Public registration always creates `ROLE_USER`. Staff and administrator roles must be provisioned by trusted administrators.

### Rate limits

Both limiters use the application cache (Redis).

| Operation | Limit |
|---|---|
| Login | 5 failed attempts per minute per username and IP |
| Registration | 10 requests per 15 minutes per client IP |

A limited registration request returns `429` with a `Retry-After` header.

## Roles and user management

`ROLE_ADMIN` inherits `ROLE_MANAGER`, which inherits `ROLE_STAFF`. A manager
currently has the same access as staff; only admins can manage users.

### List users

```http
GET /v1/admin/users?search=&role=&limit=&offset=
```

Lists every account. `role` is optional: `ROLE_STAFF`, `ROLE_MANAGER`,
`ROLE_ADMIN`, or `ROLE_USER` (accounts with no elevated role). Any other value
returns `422`.

### Update user roles

```http
PUT /v1/admin/users/{id}/roles
Content-Type: application/json
```

Example:

```json
{
  "roles": ["ROLE_STAFF"]
}
```

The last administrator cannot be demoted. This operation returns `409`.

Bootstrap the first administrator:

```bash
php bin/console app:user:promote <email> --role=ROLE_ADMIN
```

The API reloads current roles from the database for every request.

The frontend reflects role changes at the next login because roles are also included in its JWT.

## Hotels and room types

List hotels, optionally filtering by an exact city name:

```http
GET /v1/hotels?city=Paris
```

Omit `city` to list all hotels. The database filter is case-sensitive.

Retrieve room types:

```http
GET /v1/hotels/{hotelId}/room-types
```

Reads are public. Writes require staff access.

Creating a room type initializes rates and an inventory window. Its capacity
is zero until an active physical room is added. Changing `basePrice`
recomputes rates for dates with inventory; existing reservations keep their
original totals. Dates missing inventory have their old rates removed and
remain unbookable until inventory and rates are restored.

## Availability

Public availability endpoint:

```http
GET /v1/hotels/{hotelId}/room-types/{roomTypeId}/availability
```

Query parameters:

| Parameter | Description |
|---|---|
| `startDate` | Stay start date |
| `endDate` | Stay end date |
| `roomCount` | Requested number of rooms; defaults to `1` |

Stay dates use the half-open interval `[startDate, endDate)`.

## Reservations

Reservation creation, history, payment and cancellation require authentication.

The client supplies `reservationID` when creating a reservation and reuses it for retries. It is the reservation primary key and provides idempotency.

An identical stay by the same owner returns the existing reservation (201).
Reusing the ID for a different hotel, room type, dates, or room count returns
409 with `code: "reservation_id_reused"`. Another user, including staff,
receives 403 without the stay being compared.

Responses include nullable `expiresAt`, an ISO-8601 deadline. When expiry is
activated, pending reservations have a deadline; an expired hold has status
`expired`. Reusing its ID returns the expired reservation rather than reviving
the hold.

For a new reservation, `startDate` must be today or later in the application's
configured time zone; a past date returns HTTP 422. A retry of an existing
reservation remains valid after its start date.

### Reservation history

```http
GET /v1/reservations
```

### Mock payment

```http
POST /v1/payments
Content-Type: application/json
```

Example:

```json
{
  "reservationID": "<reservation-id>",
  "approved": true
}
```

`approved` is a boolean. Payment transitions pending reservations to paid or rejected.
When expiry is active, an overdue pending or expired reservation returns 409
with `code: "reservation_expired"` for either payment outcome. A pending
reservation may remain pending until the scheduled expiry job releases it.

### Cancellation

```http
DELETE /v1/reservations/{id}
```

Canceling an expired reservation returns it unchanged and does not release
inventory again.

## Hotel assistant

The read-only hotel assistant requires an authenticated `ROLE_USER` bearer
token. It can answer questions about hotels, room types, availability, and
prices; it cannot create or inspect reservations, take payments, or cancel
bookings.

```http
POST /v1/assistant
Content-Type: application/json
Authorization: Bearer <token>
```

```json
{
  "conversationId": "<uuid>",
  "message": "Do you have a room for two in Paris next weekend?"
}
```

`message` must contain 1–1,000 characters. A successful request returns
`{"reply":"..."}`. Symfony keeps at most five question/answer exchanges for
30 minutes, scoped to both the authenticated user and conversation UUID.
Requests are limited to 10 per minute and 100 per day per user; a limited
request returns `429` with `Retry-After`. If the internal assistant service is
unavailable, the API returns `503`.

Messages are sent to GitHub Copilot and its model provider. Do not include
personal, payment, or other sensitive information. Model answers are
informational; availability and prices should be rechecked on the room page
before booking.

## Reservation reports

The report API is staff-only.

### Create a report

```http
POST /v1/admin/reports
Content-Type: application/json
```

Example:

```json
{
  "from": "YYYY-MM-DD",
  "to": "YYYY-MM-DD"
}
```

### List reports

```http
GET /v1/admin/reports
```

Returns the latest 50 reports.

### Get report status

```http
GET /v1/admin/reports/{id}
```

### Download a report

```http
GET /v1/admin/reports/{id}/download
```

Downloads a completed PDF. An unfinished report returns `409`.

### Obtain a real-time connection token

```http
GET /v1/admin/realtime/token
```

Returns a short-lived connection token.

### Report semantics

- Date ranges use inclusive UTC dates.
- The maximum range is one year.
- The end date cannot be in the future.
- Reports filter by reservation creation date.
- Status counts reflect current reservation statuses.
- Revenue totals include current paid reservations in USD.

Reports do not represent historical payment or revenue figures.

## Cache behavior

Redis provides cache-aside reads for:

- Hotels
- Room types
- Rooms
- Availability
- Rates
- Inventory

Writes invalidate or refresh affected cached data after successful database writes.

PostgreSQL remains the source of truth.
