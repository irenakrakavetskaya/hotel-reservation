
# Rules — Git, migrations, Docker, and CI

Read the root `AGENTS.md` first. These instructions apply to Git hooks, migrations, reservation write-path tests, Docker configuration, and either CI system. GitLab CI and GitHub Actions have different syntax and execution semantics; do not transfer rules between them blindly.

## Safe repository operations

- Preserve staged, unstaged, and untracked work. Do not reset, stash, checkout, clean, or overwrite unrelated changes without explicit approval.
- Do not commit, push, tag, create releases, or deploy unless the user explicitly asks.
- Local hooks are convenience checks, not a security boundary or substitute for CI. They can be bypassed; CI must independently enforce required checks.
- Configure `core.hooksPath` only in the current clone and only when requested: `git config core.hooksPath .githooks`. Do not change global Git configuration.

## Migrations and database invariants

- Applied/shared migrations are immutable. Add a new migration to correct a schema change.
- Preserve `check_room_count` exactly: `CHECK (total_reserved * 10 <= total_inventory * 11)`. If a migration drops or replaces it, recreate the exact constraint in that migration. Unrelated migrations need not repeat it.
- Verify the resulting schema and test migrations against a disposable/test database. A text search for the constraint name is not proof of correctness.
- Reservation writes must retain the documented idempotency/transaction pattern and concurrency tests. Update or explicitly justify not updating tests, including fractional 110% ceiling cases.
- Never run integration tests against development or production databases. Backend integration tests use `hotel_reservations_test` and truncate data.

## GitLab CI

- Preserve the agreed `.gitlab-ci.yml` stage order: `lint → test → build → deploy`, unless the user explicitly approves an architecture change.
- Keep production deployment manually gated until the rollback/recovery procedure is agreed and implemented.
- Preserve the OpenAPI snapshot gate: API contract changes regenerate/check root `openapi.json` and frontend `lib/openapi.d.ts` in the same change.

## GitHub Actions

- Preserve explicit job dependencies so image publication cannot start before required lint/test jobs succeed. Use `needs` deliberately; GitLab stage ordering does not apply to GitHub Actions.
- Keep image tags, digests, release artifacts, and deployment provenance consistent with release/recovery docs. Do not invent mutable tags or claim an image is deployable without verifying its digest and source commit.
- Do not add production deployment automation or secrets handling beyond documented workflows without explicit approval and a reviewed recovery path.

## Docker and local runtime

- The `backend_vendor` named volume can shadow `/app/vendor` from the image and is not automatically refreshed by an image rebuild. Preserve the `migrate` service's Composer install and ownership repair when editing `docker/docker-compose.yml`.
- If a Composer package/bundle is missing inside a running container, verify whether the named volume is stale; follow documented `docker compose run --rm --no-deps migrate` recovery rather than hiding the problem in application code.
- Keep test database configuration isolated. Do not run destructive migrations or delete volumes from a user's existing stack without confirmation.
- Keep secrets out of Compose files, Docker build args, workflow logs, and committed examples.

## Hooks, formatting, and whitespace

- Shared post-edit formatting must run `gofmt` on every touched `.go` file anywhere in the repository, not only under `report-worker/`. Pre-commit checks staged Go files with `gofmt -d`.
- PHP and frontend formatters must use the repository's installed local binaries; do not invoke `npx` in a way that can download a missing package implicitly.
- Hooks should fail clearly when a required check cannot run, but must not claim CI equivalence. Report the commands actually run.
- Preserve existing line endings in files not intentionally edited. Use `git diff --check`; for known CRLF files, `git -c core.whitespace=cr-at-eol diff --check` avoids false positives without normalizing unrelated files.
