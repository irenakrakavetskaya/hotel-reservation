# Historical plan: OpenAPI implementation

> **Status: the core plan is implemented; do not treat the steps below as
> outstanding work.** The repository has a generated OpenAPI snapshot,
> protected documentation routes, generated frontend types, and contract
> tests. See [api.md](api.md) for the current contract and regeneration
> commands. Reassess any remaining ideas against the current implementation
> before turning them into work.

## Goal and decisions

Document every current Symfony `/v1` operation using Nelmio, commit a deterministic generated OpenAPI JSON snapshot, and generate committed TypeScript declarations without requiring a running backend. Retain the existing frontend API wrappers and browser proxies; replacing them with `openapi-fetch` is out of scope.

The user approved Nelmio, `openapi-typescript`, and Symfony Asset if needed for Swagger UI. Provide Swagger UI in production as well as development, protected for staff/admin through the existing frontend session and verified by Symfony. Allow interactive requests using a separately supplied bearer token, never the HttpOnly session token. No changes to the report worker or its message contract are planned.

## Proposal assessment and improvements

- The proposed `^/api` path filter misses this project's `/v1` routes. Use an anchored `/v1` pattern and exclude documentation routes from the API contract.
- Backend controller/DTO metadata is the source of the generated specification; committed `openapi.json` is a reproducible snapshot, not an independent source of truth. A generated-file diff alone cannot catch undocumented behavior or attributes that were never updated.
- Use the existing response DTOs, not entities. Do not introduce serialization groups unless the actual serializer uses them. Explicitly document manually parsed inputs and array-built responses, especially the login firewall route, reservation `reservationID`/`hotelID`/`roomTypeID` request fields versus response `reservationId`, availability queries, and PDF responses. Verify actual error formats and statuses rather than assuming one global error shape.
- `--no-pretty=false` is not the documented dump syntax. `--format=json` is already pretty-printed; check the installed command's exact flags. Generate to a temporary file before comparison/replacement, and make generation deterministic.
- The proposed browser-side `openapi-fetch` client ignores existing HttpOnly-token proxies, error handling, caching, and environment-specific URLs; no client or token-flow migration is needed. Use generated types alongside existing wrappers, without changing runtime behavior.
- `git diff` paths must be relative to the invocation directory: from `backend/`, root `openapi.json` is `../openapi.json`; likewise check the actual frontend output path. Ensure checks catch missing/untracked output as well as modifications.
- The existing CI area rules do not match root `openapi.json` or necessarily cross-area changes. Make both backend snapshot checks and frontend type checks run for relevant backend, frontend, root spec, generator/config and CI changes, while preserving stage order.
- Restricting only `/api/doc` is insufficient: this deployment sends `/v1/` to Symfony and other paths to Next.js. The Next admin layout decodes JWT claims without signature verification and is explicitly only a UI gate, so it cannot authorize protected documents. Symfony must validate the JWT and current staff role for UI and spec requests, independently of the frontend check.
- A separate bearer credential entered into Swagger is distinct from the HttpOnly session token. Avoid persisting it and do not forward it to third-party origins; use same-origin API URLs, local UI assets, and verify response headers and browser behavior. Document that Try it out performs real operations.
- The proposal omits installed UI prerequisites: Nelmio's documentation requires Twig and Asset; Twig is present, Asset is not currently in the lockfile. Confirm compatible dependency versions and required asset installation using the selected package version.
- The Go worker exposes a health endpoint and consumes messages; it is not part of this `/v1` API. Do not add a separate Go specification without a concrete need.

## Implementation todos

1. **Establish toolchain and contract inventory**
   - Resolve and lock compatible Nelmio and UI dependencies in `backend/composer.json` and `backend/composer.lock`; lock `openapi-typescript` as a frontend dev dependency. Keep the existing PHP/Node versions and deployment behavior.
   - Inventory `debug:router` `/v1` methods against controllers, DTOs, validation, security and functional tests. Capture request and response shapes, including nullable/optional fields, status codes, headers, media types, role/ownership rules, reservation idempotency, date bounds and integer minor-unit prices. Treat behavior rather than stale comments as authoritative.

2. **Generate a complete, accurate OpenAPI snapshot**
   - Configure Nelmio for `/v1`, document JWT bearer authentication per operation with public operations explicitly unsecured, and annotate schemas and parameters using existing DTO metadata where accurate and explicit OpenAPI metadata where required.
   - Cover all current operations, including Symfony's login firewall response, registration, hotel/room CRUD, availability, reservations, payment, user management, report creation/list/download and realtime token. Include route parameters, query defaults, actual HTTP codes, `Location`/`Retry-After` where applicable, JSON arrays/objects, empty bodies and `application/pdf`.
   - Add a reproducible Composer dump command and committed root `openapi.json`; avoid embedding environment-specific hosts, secrets or timestamps. Define a relative server URL that combines correctly with `/v1` paths and works through the same-origin proxy.

3. **Provide protected interactive documentation**
   - Register Swagger UI and schema routes under a specific protected backend `/v1/admin/...` prefix with an explicit `ROLE_STAFF` access-control rule before the general `/v1` rule. Ensure admin inheritance, backend JWT verification and live role checks apply to both routes, irrespective of how they are accessed. Exclude these routes from the described API.
   - Provide a narrow same-origin Next.js admin docs page/proxy that forwards the HttpOnly session JWT only server-side for documentation requests; do not broaden existing API proxy allowlists. Both HTML and schema access must fail closed on missing, invalid, expired or demoted credentials; do not rely solely on decoded frontend claims. Use private/no-store caching and handle upstream failures explicitly.
   - Serve Swagger assets locally with correct routing in Docker/nginx and standalone deployment; no publicly exposed generated schema or unauthenticated documentation routes. Configure Swagger to use the protected same-origin spec URL and allow Try it out using only a manually supplied separate bearer JWT, not persisted or copied from the session. Limit interactive API requests to the configured same-origin API and document real mutation effects.

4. **Generate types without changing clients**
   - Add `frontend` scripts that generate a committed declaration file from `../openapi.json` and check freshness using the installed CLI's `--check`. Keep existing `lib/api.ts`, auth/session handling, proxy allowlists, Next caching and error behavior unchanged. Make the declarations available to existing code without requiring runtime generation or a backend service.
   - Verify generated types represent required versus optional and nullable values, request/response field casing, binary downloads and the actual `/v1` paths. Add a focused TypeScript compile-time usage check for representative request/response types.

5. **Validate and integrate CI**
   - Add a route-method coverage test comparing the Symfony router with the generated operation set, excluding documentation routes and implicit HEAD/OPTIONS; fail for missing or unexpected documented operations.
   - Add focused functional contract tests against actual JSON output and OpenAPI schemas for representative auth, reservation, availability, staff, error, and binary response paths, including field casing and status codes. Use the existing isolated `*_test` database; do not modify reservation write logic.
   - Add backend and frontend authorization tests for anonymous, forged/expired, customer, staff, admin and demoted users, direct schema/UI access, protected proxying, no-store headers and absence of session-token leakage. Validate Swagger's separate-token requests and same-origin assets in a browser/stack smoke test.
   - Add CI validation for spec syntax, deterministic generation and stale/missing snapshots and types; arrange dependencies and change rules so checks run when any relevant source or artifact changes. Verify checks fail with intentionally stale fixtures and pass after regeneration. Update README with routes, production access, separate-token safety, regeneration, and limitations; update the project guide with verified commands if they change.
   - Run focused backend PHPUnit tests, `composer lint`, frontend `npm run lint`, `npm run typecheck`, relevant frontend tests, the OpenAPI/type checks and Docker smoke tests. Confirm production-mode routing and assets; preserve existing behavior and unrelated worktree files.

## Notes and limitations

- Check installed Nelmio, swagger-php and OpenAPI versions rather than assuming branch-head compatibility or a specific command option. Official references: https://symfony.com/bundles/NelmioApiDocBundle/current/commands.html and https://openapi-ts.dev/cli.
- CI snapshot equality and route coverage detect stale or missing metadata, but cannot prove every runtime field or error matches the schema. Functional contract tests reduce this risk; future API changes must update metadata and tests.
- Direct bearer-protected backend documentation access remains available only to authenticated staff if the backend route is reachable; frontend session protection is an additional access path, not a substitute for backend authorization.
