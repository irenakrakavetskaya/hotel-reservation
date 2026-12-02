# Report status notifications: current behavior

> **Status: implemented.** This document replaces the earlier proposal to add
> Centrifugo. It describes the current report notification flow; it is not an
> implementation checklist.

## Notification flow

Symfony publishes best-effort report invalidations to Centrifugo after report
changes commit. Messages identify the changed report; PostgreSQL and the report
HTTP endpoints remain authoritative. The Go worker does not publish directly
to browsers or write report state.

The staff reports page:

- Fetches the report list over the same-origin admin API proxy.
- Obtains a short-lived connection token from the staff-only API endpoint and
  subscribes to the `staff-reports` channel over WebSocket.
- Fetches the changed report over HTTP when it receives a valid invalidation;
  it refreshes the list for reports not currently displayed.
- Refreshes the list after connecting or reconnecting and every 30 seconds to
  reconcile missed notifications.
- Shows that live updates are unavailable when the socket disconnects; HTTP
  refresh continues.

Events are invalidations, not authoritative status updates. Delivery is
best-effort, so clients must not rely on receiving every event.

## Authentication and infrastructure

Only staff and administrators can obtain a connection token. The frontend
session JWT stays in its HttpOnly cookie and is attached by the server-side
admin proxy; the browser receives only the short-lived Centrifugo token.
Token refresh checks current API authorization. A token already issued can
remain usable until its two-minute expiry after logout or role changes.

Keep Centrifugo's HTTP publishing API and secrets private to the application
network. The browser connects through the same-origin WebSocket route. For
local origin configuration, port changes must match the browser's public
origin. Deployment-specific TLS, WebSocket routing, and secrets are covered
in [deployment.md](deployment.md) and [operations.md](operations.md).

## Future considerations

- Immediate invalidation of already-issued tokens after logout or role changes
  would require a separate disconnect/revocation mechanism; short expiry alone
  does not provide immediate revocation.
- Best-effort publication has a commit-to-publish failure window. Stronger
  delivery guarantees would require durable retry, such as a transactional
  notification outbox; do not assume WebSocket delivery is durable.
- Preserve periodic HTTP reconciliation even if notification delivery is
  improved, because it repairs missed events and keeps the UI tied to
  authoritative state.
