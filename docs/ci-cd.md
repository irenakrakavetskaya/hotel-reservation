# CI/CD

The repository contains GitLab CI and GitHub Actions pipelines.

Both currently validate and build the application. Deployment jobs are placeholders and do not deploy to a server.

## GitLab CI

Pipeline definition: `.gitlab-ci.yml`

Stages:

```text
lint → test → build → deploy
```

Merge requests get their own pipelines. Duplicate branch pipelines are suppressed for pushes when an open merge request already exists.

On other branches and merge requests, backend and frontend lint/test jobs are selected by changed paths. Both areas are checked on the default branch and tags.

### Backend checks

- PHP 8.5.
- PHPUnit.
- PostgreSQL 18 service.
- Dedicated `hotel_reservations_test` database.
- Separate Redis service for the atomic cache-version integration test.

### Frontend checks

- Node.js 26 LTS.
- Frontend lint and tests.
- Frontend Docker image also defaults to Node 26.

### Docker images

Images are built and pushed only on the default branch and tags.

Image tags:

- Short commit SHA.
- Git tag.
- `latest` only for default-branch builds.

### Deployment jobs

Staging and production jobs are manual placeholders.

If run, they fail with a clear not-configured message and do not deploy to a server. They do not block the rest of the pipeline.

Before enabling deployment, choose a target, set real environment URLs, replace both placeholder scripts with target-specific deployment mechanisms, and configure protected CI/CD variables.

Prefer environment-scoped variables and file variables where appropriate.

The deployment procedure must define runtime settings, image selection, migrations, health checks and rollback.

## GitHub Actions

Main CI workflow:

`.github/workflows/ci.yml`

Backend, frontend and Go worker checks run on:

- Pull requests.
- Branch pushes.
- Tags.

On successful `master` and tag builds, the workflow publishes backend, frontend and report-worker images to GHCR.

Configure repository Actions and GHCR package permissions before publishing.

### Image tags

| Build type | Tags |
|---|---|
| Default branch | `commit-<full SHA>` and `latest` |
| Git tag | `release-<Git tag>` |

Tag builds do not update `latest`.

Invalid or overlong Git tags fail the build rather than being silently rewritten.

Publishing is serialized per ref without canceling an active build. GitHub may replace an older pending build for the same ref.

### Release artifact

Each successful build uploads:

```text
release-images-<run ID>-<attempt>
```

The artifact contains the tested commit and immutable image digests.

The frontend build accepts optional repository variable `NEXT_PUBLIC_API_URL`, defaulting to `/v1`.

The build sets:

```dotenv
AUTH_COOKIE_SECURE=true
```

## Manual release validation

Workflow:

`.github/workflows/validate-release.yml`

This workflow validates release metadata but does not deploy.

### Validate a release

1. Ensure the validation workflow exists on the default branch.
2. Find a completed successful **CI** push run for the release.
3. Download its `release-images-<run ID>-<attempt>` artifact.
4. In GitHub Actions, choose **Validate release** → **Run workflow**.
5. For `release` mode, select a branch or tag resolving to the artifact's commit and containing the validation workflows and script.
6. Enter the environment, CI run ID, commit and the three image references from `release-images.json`.
7. Check the validation result.

The workflow checks:

- Selected ref.
- Repository-specific image names and digests.
- CI run.
- Current-attempt manifest.

The manual caller skips both deployment jobs and accesses no deployment secrets or host.

Invalid or unavailable artifacts fail validation.

### Validate an older release for rollback

Select `master`, choose `rollback`, and provide a single-line reason of 10–500 characters.

Do not include secrets in the reason.

The target must be an older ancestor of the current `master` tip and must have its own successful CI push run and matching, unexpired artifact.

Rollback attempts record the actor, reason, target and result in the run summary. This audit is subject to GitHub Actions retention.

### Validation limitations

This workflow is not a deployment or cryptographic attestation.

A successful CI run and manifest do not prove that an arbitrary tag points to a trusted commit. Tag ancestry or equivalent protection is still required.

The workflow does not verify:

- GitHub environment protections.
- Image pullability.
- Whether the target was previously deployed.
- Stale-deployment safety.

Rollback validation is not rollback approval or execution.

Run local validation checks with Bash and `jq`:

```bash
bash .github/tests/validate-release.sh
```

## Reusable deployment workflow

The reusable deployment workflow is not called by CI.

Its separate `staging` and `production` jobs deliberately fail without contacting a host.

Their shared concurrency group prevents simultaneous deployments. GitHub may replace an older pending run.

Do not connect this workflow to CI until deployment infrastructure, secrets, environment protections, trusted-release checks, migration compatibility, health checks and rollback/recovery procedures have been reviewed.

See [Deployment](deployment.md) for the future implementation and enablement sequence.