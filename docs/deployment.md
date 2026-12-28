# Deployment

## Current deployment status

Deployment is **not configured**.

The GitLab staging and production jobs are manual placeholders. If run, they fail with a clear not-configured message and do not contact a server.

The reusable GitHub deployment workflow is not called by CI. Its staging and production jobs also deliberately fail without contacting a host.

Do not remove the failing placeholder steps or connect deployment to CI until the target, deployment procedure and safeguards have been provisioned and reviewed.

## Deployment prerequisites

Before enabling deployment:

- Choose and provision deployment targets.
- Use separate staging and production credentials, databases, volumes, networks, Compose project names and deployment paths, even if they share a VM.
- Install Docker Compose.
- Create a separately reviewed production configuration.
- Configure TLS, private service networking and persistent storage.
- Configure monitoring and health checks.
- Test backups and restoration.
- Agree on rollback and database-recovery procedures.

The production service set needs:

- TLS reverse proxy.
- Backend.
- Frontend.
- Scheduler.
- Report-results consumer.
- Report worker.
- PostgreSQL.
- Redis.
- RabbitMQ.
- Centrifugo.

Do not use `docker/docker-compose.yml` unchanged as the production configuration.

Keep database, broker, Redis and Centrifugo API ports private. Configure HTTPS, WebSocket routing and matching backend public assets.

The report worker currently disables PostgreSQL TLS. Use a trusted private network or change and review its transport security before deployment.

## Runtime configuration

Use unique strong secrets, not development defaults.

### Backend settings

Configure:

```dotenv
APP_ENV=prod
APP_SECRET=
DATABASE_URL=
REDIS_URL=
JWT_PASSPHRASE=
MESSENGER_REPORT_TRANSPORT_DSN=
REPORTS_DIR=
CENTRIFUGO_URL=
CENTRIFUGO_API_KEY=
CENTRIFUGO_TOKEN_SECRET=
CENTRIFUGO_ALLOWED_ORIGINS=
RESERVATION_EXPIRY_ENABLED=0
RESERVATION_EXPIRY_SCHEDULE_ENABLED=0
RESERVATION_PENDING_TTL_SECONDS=900
```

Mount JWT keys securely.

Expiry is disabled initially. Follow the coordinated activation procedure in
[operations](operations.md) before enabling it; never enable a mixed set of
legacy and expiry-aware writers. Keep the enabled flag set after activation.

Configure the report worker's AMQP and database settings. Provision a read-only report database role.

### Frontend settings

Configure:

```dotenv
API_SERVER_URL=
NEXT_PUBLIC_API_URL=
AUTH_COOKIE_SECURE=true
```

Keep frontend runtime and build-time API URLs consistent.

The GitHub Actions build accepts optional repository variable `NEXT_PUBLIC_API_URL`, defaulting to `/v1`, and sets `AUTH_COOKIE_SECURE=true`.

### Report storage

Use persistent report storage readable by PHP-FPM.

Mount the report volume read-only in the API.

### Image registry access

Ensure the deployment host can pull all three GHCR images using credentials valid for subsequent pulls.

Do not rely on a temporary workflow token.

## GitHub environments

Create `staging` and `production` under repository **Settings → Environments**.

Configure branch/tag restrictions and required reviewers where supported.

Verify that these protections are available for the repository's plan and visibility. A workflow environment reference alone does not configure protection.

Production approval must be independent of staging.

If reliable approval is unavailable, keep automated deployment disabled and use a separately authorized manual procedure.

## SSH configuration

For each GitHub environment, configure:

**Secrets**

- `SSH_HOST`
- `SSH_USER`
- `SSH_PRIVATE_KEY`
- `SSH_KNOWN_HOSTS`

**Variable**

- `DEPLOY_PATH`

Install the corresponding public key on the target.

Verify the host-key fingerprint through an independent trusted channel before storing the known-hosts entry.

Do not trust unverified `ssh-keyscan` output or put credentials in the repository, workflow arguments or logs.

For GitLab deployment, use protected CI/CD variables. Prefer environment-scoped variables and file variables where appropriate.

## Implementing the GitHub deployment workflow

Review `.github/workflows/deploy.yml` before enabling it.

The workflow must:

1. Retain the environment allow-list and attach the correct GitHub environment to each deployment job.
2. Read environment-scoped secrets and variables from the deployment job.
3. Validate `commit`, `backend_image`, `frontend_image`, `worker_image` and CI run ID against the successful run's release manifest.
4. Add trusted-release and stale-release checks.
5. Never deploy `latest` or interpolate untrusted inputs into shell commands.
6. Use SSH with strict host-key checking and restricted key permissions.
7. Pull exact image digests.
8. Run the reviewed one-shot migration/provisioning step.
9. Update the intended services.
10. Run readiness and safe smoke tests.

The scheduler and results consumer must use the backend image digest.

Migrations must remain compatible with the currently running application.

Smoke tests should cover:

- API.
- Frontend.
- Scheduler.
- Report generation and results.
- WebSocket routing.

On failure, stop and follow the approved recovery procedure. Preserve persistent data. Do not automatically reverse migrations or restore a database.

Keep active deployments from being canceled and serialize deployments sharing a target.

The current shared concurrency group is conservative across both environments. GitHub may replace an older pending run. Prevent an older approved run from overwriting a newer release.

## Release and rollback safeguards

GitHub CI uploads a `release-images-<run ID>-<attempt>` artifact containing the tested commit and immutable image digests.

Deployment should use the tested commit and the three digest references from this artifact.

The existing manual **Validate release** workflow checks:

- Selected ref.
- Repository-specific image names and digests.
- CI run.
- Current-attempt manifest.

It does not deploy, access deployment secrets or contact a host.

A successful CI run and manifest are not cryptographic attestation. They do not prove that an arbitrary tag points to a trusted commit. Tag ancestry or equivalent protection is still required.

The validation workflow does not verify GitHub environment protections, image pullability, prior deployment to the target or stale-deployment safety.

Rollback validation is not rollback approval or execution.

## GitLab deployment

The GitLab pipeline in `.gitlab-ci.yml` contains manual staging and production placeholders.

Before enabling deployment:

- Choose a deployment target.
- Set real environment URLs.
- Replace both placeholder scripts with target-specific deployment mechanisms.
- Configure protected CI/CD credentials.
- Configure runtime settings.
- Pull commit/tag-specific images.
- Define migration, health-check and rollback procedures.

Keep production manual-gated until a rollback approach has been agreed.

## Enablement sequence

Only after implementation and review:

1. Add an approved caller for the reusable deployment workflow after successful tests and image builds in `.github/workflows/ci.yml`.
2. Pass the tested commit and three digest references from the validated release artifact.
3. Preserve environment approval and ensure caller concurrency cannot cancel a deployment.
4. Test invalid-input rejection and deployment failures.
5. Perform a controlled staging deployment, including a rollback exercise.
6. Require separate production approval.
7. Keep GitLab CI until GitHub checks and staging have been verified and a separate cutover is approved.

## Related documentation

- [Operations](operations.md)
- [CI/CD](ci-cd.md)
- [Staging recovery](staging-recovery.md)