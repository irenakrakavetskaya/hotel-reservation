---
applyTo: "**/.github/workflows/**,**/.gitlab-ci.yml,**/backend/migrations/**,**/backend/src/Domain/Reservation/**,**/docker/**,**/.githooks/**"
---

# Git, migrations, Docker, and CI instructions

Use these instructions when changing Git hooks, migrations, reservation write-path tests, Docker configuration, or either CI system. Keep platform-specific behavior separate; GitLab and GitHub Actions do not share identical syntax or execution semantics.

## Git and safe repository operations

- Preserve the user's staged, unstaged, and untracked work. Do not reset, stash, checkout, clean, or overwrite unrelated changes without explicit approval.
- Do not commit, push, tag, create releases, or deploy unless the user explicitly asks.
- Local hooks are convenience checks, not a security boundary or substitute for CI. They can be bypassed with `--no-verify`; CI must independently enforce required checks.
- `core.hooksPath` should point to `.githooks` only when the user enables it for that clone (`git config core.hooksPath .githooks`). Do not change global Git configuration from a repository task.

## Migrations and database invariants

- Applied/shared migrations are immutable. Add a new migration to correct a schema change; never edit a migration that teammates or a deployed database may already have run.
- Preserve `check_room_count` exactly as integer math: `CHECK (total_reserved * 10 <= total_inventory * 11)`. If a migration drops or replaces it, recreate the exact constraint in that migration. An unrelated migration does not need to repeat the constraint.
- Review the resulting schema and test the migration against a disposable/test database. A text search for the constraint name is not sufficient evidence that the final schema preserves it.
- Reservation writes must retain the documented idempotency/transaction pattern and its concurrency tests. A change to the reservation write path must update or explicitly justify not updating the relevant concurrency tests, including fractional 110% ceiling cases.
- Never run integration tests against development or production databases. Backend integration tests use `hotel_reservations_test` and truncate data.

## GitLab CI

- Preserve the agreed `.gitlab-ci.yml` stage order: `lint → test → build → deploy`, unless the user explicitly approves an architecture change.
- Keep production deployment manually gated until the rollback/recovery procedure is agreed and implemented. Do not infer that staging and production have identical approvals.
- Preserve the OpenAPI snapshot gate: backend API contract changes regenerate/check root `openapi.json` and frontend `lib/openapi.d.ts` in the same change.

## GitHub Actions

- Preserve explicit job dependencies so image publication cannot start before required lint/test jobs succeed. Use `needs` deliberately; do not assume GitLab's stage ordering applies to GitHub Actions.
- Keep image tags, digests, release artifacts, and deployment provenance consistent with the repository's release/recovery documentation. Do not invent mutable tags or claim an image is deployable without verifying its digest and source commit.
- Do not add production deployment automation or secrets handling beyond the documented workflow without explicit approval and a reviewed recovery path.

## Docker and local runtime

- The `backend_vendor` named volume can shadow `/app/vendor` from the image and is not automatically refreshed by an image rebuild. Preserve the `migrate` service's Composer install and ownership repair when editing `docker/docker-compose.yml`.
- If a newly added Composer package/bundle is missing inside a running container, verify whether the named volume is stale; follow the repository's documented `docker compose run --rm --no-deps migrate` recovery rather than editing application code to hide the problem.
- Keep test database configuration isolated from the normal development database. Do not run destructive migrations or volume deletion against a user's existing stack without confirmation.
- Keep secrets out of Compose files, Docker build args, workflow logs, and committed examples. Use the existing environment-variable/secret-store pattern.

## OpenAPI and generated files

- For API contract changes, regenerate the root `openapi.json` from the backend, run `composer openapi:check`, then regenerate and check `frontend/lib/openapi.d.ts`.
- Do not hand-edit generated snapshots or generated TypeScript declarations. Review the generated diff for unintended contract changes.

## Whitespace and line endings

- Preserve existing line endings in files not being intentionally edited. Do not normalize unrelated CRLF files as part of a rules/hooks change.
- Before committing, run `git diff --check`; if an existing CRLF file produces a known false positive, use `git -c core.whitespace=cr-at-eol diff --check` for that check rather than rewriting the file solely to silence it.
