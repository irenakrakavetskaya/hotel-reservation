---
applyTo: "frontend/**"
---

# Frontend — Next.js 16 / React 19

Read the root `AGENTS.md` first. This file adds frontend-specific guidance.

## Rendering and data fetching

- Use React Server Components by default. Add `"use client"` only for browser APIs, interactive state, event handlers, or client-only libraries.
- Prefer server-side fetching for hotel/room browse and detail pages. Use caching/revalidation only where stale data is acceptable. Booking availability must be refreshed and must not accidentally reuse a stale cached response.
- Do not add React Query, Redux, or another state library unless existing patterns cannot meet a concrete requirement and the user approves the dependency.
- Keep request/response types aligned with the backend OpenAPI contract. Do not use TypeScript `any` to bypass missing types.

## Authentication boundary

- The access token is stored in an HttpOnly cookie. Never expose the raw JWT to Client Components, browser storage, client-visible props, URLs, or logs.
- Browser-side customer mutations use the same-origin Next.js route handler under `app/api/customer/`; admin mutations use `app/api/admin/`. The server-side handler reads the HttpOnly cookie and attaches the Bearer token to the upstream Symfony request.
- Preserve strict allow-lists for proxy paths and HTTP methods. Never turn a route handler into an unrestricted open proxy.
- Use existing wrappers such as `customerApi` and `hotelApi` in `lib/api.ts`. Do not make ad-hoc browser requests directly to Symfony that bypass the proxy/auth boundary.
- Server-side page reads may attach the token in server-only code when required. Keep cookie/secret-reading modules server-only; never import them into Client Components.
- Admin layout/session checks are a UI gate, not the authorization boundary. Symfony access control and voters enforce protected operations.

## Booking and idempotency

- Generate the reservation UUID when the user enters the confirm-booking flow. Persist/reuse it per stay using the existing `lib/reservation-key.ts` and `sessionStorage` behavior.
- A timeout, connection reset, or ambiguous network failure does not prove that the server did not create the reservation. Retry with the same idempotency key; do not mint a new key.
- Clear the stored key only after a definitive response establishing the outcome. Keep it stable across refresh/retry for the same stay.
- Disable submit while a request is in flight for UX; backend idempotency and the database constraint provide correctness.
- The Rooms field is bounded by inventory. `maxOccupancy` means guests per room, not the maximum number of rooms.
- Preserve half-open stay dates: checkout day is not an occupied night.

## Admin, generated API, and verification

- Admin UI checks do not replace backend authorization. Never trust a client-supplied role or an unverified decoded JWT to authorize backend operations.
- `lib/openapi.d.ts` is generated from root `openapi.json`; never hand-edit it.
- After backend API/DTO/OpenAPI changes, regenerate the backend snapshot, then run `npm run gen:api` and `npm run check:api` from `frontend/`.
- Preserve same-origin API-doc routes and server-side token handling. Do not expose credentials to Swagger/client JavaScript or persist authorization state.
- If the frontend runs from a built Docker image without a source mount, rebuild the service after route changes; stale images can make new routes appear to return 404.
- Run `npm run lint`, `npm run typecheck`, and `npm test` from `frontend/` for relevant changes. Add/update tests for booking retries, auth/proxy allow-lists, role-gated UI, and form behavior when affected.
