# Proposal (not implemented): Redux in the frontend

> This is an optional state-management proposal, not a description of the
> current frontend. The application currently uses local component state and
> server-rendered data; Redux Toolkit and React Redux are not installed.

## Current state
- Next.js 16 App Router, no state library. Server Components fetch data (`lib/server-api.ts`); the JWT is in an HttpOnly cookie and read only on the server (`AuthNav`, `lib/session.ts`).
- Client state is local `useState` in 9 client components: `BookingForm` (11 states: dates, rooms, availability, reservation, loading flags, error, auth modal), `SearchForm`, `LoginForm`, `RegisterForm`, `ReservationCard`, `AuthModal`, admin forms.
- Booking idempotency key lives in `sessionStorage` (`lib/reservation-key.ts`).
- Mutations go through `customerApi`/`hotelApi` in `lib/api.ts` and the same-origin proxies `app/api/{customer,admin}`.

## Constraints that shape the design
- The JWT must never reach client state. Redux must not store the token. At most it stores a derived `{ email, roles }` passed in from the server layout.
- Server Components cannot read the store. Keep server data fetching as is; use Redux only for client-side/shared UI state.
- Next.js needs a per-request store (no module-level singleton) to avoid leaking state between users in SSR.
- The AGENTS.md rule says to ask before adding a dependency, so this needs approval: `@reduxjs/toolkit`, `react-redux`.

## Where Redux actually helps (and where it doesn't)
Good candidates:
1. **Booking/search draft**: destination, dates, room count are shared between `SearchForm` -> hotel page -> `BookingForm`. Today they travel via URL params.
2. **Reservation lifecycle in `BookingForm`**: `idle -> checking -> booked(pending) -> paid | rejected | canceled`, with the loading flags and error as one slice (or a createAsyncThunk each) instead of 6 booleans.
3. **My reservations**: `ReservationCard` mutates a local copy. A shared `reservations` slice (or RTK Query) keeps the list and a card's cancel in sync.
4. **Auth UI state**: `isAuthOpen` modal, current user summary for client components (login without full reload).

Poor candidates (keep local `useState`): form field touched/error state (Login/Register), dropdown `isOpen/activeIndex`, password visibility.
Also keep URL as the source of truth for shareable search params; Redux should mirror it, not replace it.

## Recommended approach
- Redux Toolkit with RTK Query, not hand-written reducers/fetch. RTK Query's `baseQuery` wraps the existing `lib/api.ts` calls, so 401/409 handling stays in one place.
- Structure:
  - `frontend/lib/store/store.ts` with `makeStore()`
  - `frontend/lib/store/hooks.ts` with typed `useAppDispatch`, `useAppSelector`
  - `frontend/lib/store/StoreProvider.tsx`, a `'use client'` component using `useRef` to create the store once per request, mounted in `app/layout.tsx`
  - `frontend/lib/store/slices/{booking,auth,search}Slice.ts`
  - `frontend/lib/store/api.ts` (RTK Query: reservations, availability)
- Idempotency: the key stays in `sessionStorage` via `lib/reservation-key.ts`. Do not put it in Redux-persist; the thunk reads/clears it so retry semantics are unchanged (reuse after network error, clear after a definitive response).
- Hydration: the server layout passes the derived user summary and the initial availability/reservations as props to `StoreProvider` to preload state (avoids a flash and keeps SSR output equal to client).
- Tests: Vitest slice reducer tests, plus `BookingForm` tests wrapped in a test `StoreProvider` helper. Existing tests in `frontend/tests/` need the wrapper.

## Todos
1. Get approval to add `@reduxjs/toolkit` and `react-redux`.
2. Add per-request store, typed hooks and `StoreProvider` in `app/layout.tsx`.
3. Migrate `BookingForm` to a `booking` slice/thunks (keep idempotency behaviour).
4. Migrate `ReservationCard` and the reservations list to RTK Query/slice.
5. Auth UI slice (modal and user summary from the server).
6. Update tests, run `npm run lint`, `npm run typecheck`, `npm test`.
7. Update AGENTS.md and `.claude/rules/frontend-nextjs.md` (state conventions).

## Alternatives
- Zustand or React Context + `useReducer`: far less boilerplate; likely enough here, since shared state is small.
- Honest assessment: the app is mostly server-rendered with little cross-component state, so Redux is a modest win. The largest benefit is `BookingForm`'s state machine; a `useReducer` would capture most of it without a dependency.