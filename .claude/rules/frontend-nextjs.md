# Frontend rules — Next.js 16 / React 19

Read this before changing files under `frontend/`. These rules supplement the shared invariants in the root `AGENTS.md`.

## Rendering and data fetching

- Use React Server Components by default. Add `"use client"` only for browser APIs, local interactive state, event handlers, or client-only libraries.
- Prefer server-side data fetching for hotel/room browse and detail pages. Use Next.js fetch caching/revalidation only where the data can safely be stale; availability used to confirm a booking must be refreshed and must not accidentally reuse a stale cached response.
- Do not add React Query, Redux, or another state/data library unless the existing patterns cannot meet a concrete requirement and the user approves the dependency.
- Keep request/response types aligned with the backend OpenAPI contract. Do not use TypeScript `any` to bypass a missing type; define or regenerate the correct type.

## Authentication boundary — critical

- The JWT/access token is stored in an HttpOnly cookie. Client Components must never receive the raw token. Do not read it with browser JavaScript, put it in `localStorage`/`sessionStorage`, expose it in props, include it in a URL, or log it.
- Browser-side customer mutations use the existing same-origin proxy under `app/api/customer/[...path]/route.ts`; admin mutations use `app/api/admin/[...path]/route.ts`. These server route handlers read the HttpOnly cookie and attach the Bearer token to the upstream Symfony request.
- Preserve strict allow-lists for proxy paths and HTTP methods. Do not turn the route handler into an unrestricted open proxy.
- Use the existing API wrappers (`customerApi`, `hotelApi`, and the project's server-side API helpers in `lib/api.ts`) rather than ad-hoc direct browser calls to Symfony.
- Server-side page reads may attach the token in server-only code when required. Keep modules that access cookies/secrets server-only; never import them into a Client Component.
- Admin layout/session decoding is a UI gate, not the authorization boundary. Symfony access control and voters must enforce every protected operation.

## Booking and idempotency

- Generate the reservation UUID when the user enters the confirm-booking flow, then persist/reuse it per stay using the existing `lib/reservation-key.ts` and `sessionStorage` behavior.
- A timeout, connection reset, or ambiguous network failure is not proof that the server did not create the reservation. Retry with the same idempotency key; do not mint a new key.
- Clear the stored key only after a definitive response that establishes the outcome. Keep the key stable across refresh/retry for the same stay.
- Disable the submit action while a request is in flight to reduce accidental duplicate clicks. This is UX only; backend idempotency and the database constraint provide correctness.
- The Rooms field is limited by available inventory. `maxOccupancy` is guests per room, not a maximum number of rooms.
- Preserve the API's half-open stay-date convention: checkout day is not an occupied night.

## Admin and authorization

- Admin routes live under `/admin`. Server-side session checks may hide or redirect UI, but they do not replace backend authorization.
- Keep role-dependent UI consistent with the API role model. Do not trust a client-supplied role or a decoded-but-unverified JWT to authorize a backend operation.
- Admin writes go through the same-origin admin proxy and its allow-listed methods/paths. Customer mutations go through the customer proxy.

## Generated API and documentation assets

- `lib/openapi.d.ts` is generated from the root `openapi.json`. Never hand-edit it.
- After a backend API/DTO/OpenAPI change, run `npm run gen:api` and `npm run check:api` from `frontend/` after the backend snapshot is regenerated and checked.
- API docs are served through same-origin routes. Preserve the existing server-side token handling and same-origin restrictions; do not expose credentials to Swagger/client JavaScript or persist authorization state.
- If the frontend is running from a built Docker image without a source mount, rebuild the frontend service after route changes. A stale image can make a newly added route appear to return 404.

## Verification

- From `frontend/`, run `npm run lint`, `npm run typecheck`, and `npm test` for relevant changes.
- For API contract changes, also run `npm run check:api` after generating types.
- Add or update tests for booking retries, auth/proxy allow-lists, role-gated UI, and form behavior when those areas change. Test the behavior visible to the user, not only helper implementation details.
- Keep components focused and colocate related tests/styles according to the existing project structure. Avoid broad refactors mixed into feature fixes.
