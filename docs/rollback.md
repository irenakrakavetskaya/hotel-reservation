# Backup and rollback (draft)

**Not an operational runbook.** This document describes requirements for a
future, reviewed deployment and recovery procedure. Production infrastructure,
backup locations, service names, approval settings and recovery commands must
be established and tested before use. Do not execute a database restore or
enable deployment based on this draft alone.

## Current project state

- The GitHub [deployment workflow](../.github/workflows/deploy.yml) is not
  called by CI. Its staging and production deploy jobs deliberately fail; no
  rollback deployment workflow exists. Local staging backup and manual restore
  guidance is in [staging-recovery.md](./staging-recovery.md); it is not a
  production procedure.
- The [manual validation workflow](../.github/workflows/validate-release.yml)
  validates a release but does not deploy or perform a rollback. Normal mode
  requires the selected ref's SHA to match the release commit. Rollback mode
  requires the current `master` validator, an older ancestor, a reason and
  matching successful CI push evidence; it records an attempt in the Actions
  run summary, which is subject to Actions retention. It does not establish a
  prior deployment, image pullability, authorization or provenance.
- CI records the tested commit and backend, frontend and report-worker image
  digests in a `release-images-<run ID>-<attempt>` artifact. Rollback needs the
  complete compatible release and configuration, not `latest`, a single
  mutable tag or a short SHA. Artifact retention and image availability must
  be managed separately for the required rollback period.
- [Development Compose](../docker/docker-compose.yml) includes source and
  vendor mounts and development defaults. It is not a production deployment
  configuration. A production stack, separate environment resources,
  permissions, verified SSH host keys, monitoring, backups and recovery
  procedures remain to be provisioned and reviewed.
- The backend has an `/internal/health` readiness route checking PostgreSQL and
  Redis; it must only be exposed through a private listener. The existing
  development proxy does not route this path to the backend. The report worker
  has `/healthz`, which checks its database and RabbitMQ connectivity; neither
  probe establishes that the whole application or report flow is healthy.
  The backend probe runs in a separate PHP CLI process with a five-second
  deadline and requires the `timeout` executable in the runtime image.

See the [deployment guide](./deployment.md) for current deployment status and
prerequisites. The [GitHub deployment plan](./github_deploy.md) is a historical
proposal, not an execution checklist.

## Before deployment is enabled

For each environment, an operator must document and review the actual target,
Compose project and deployment path, service inventory, database and storage
locations, backup tooling, access permissions, approval process and incident
contacts. Staging and production need separate resources and credentials.
Do not assume the development service names or `.env` variables are present
on the VM.

The agreed objectives are a recovery point objective (RPO) of at most 24 hours,
a recovery time objective (RTO) of at most 24 hours, and at most one hour of
write downtime. One authorized admin or staff member may approve data loss.
Measure RPO from the consistent recovery point to the incident, RTO from incident
start to restored service, and write downtime from blocking writes until they
resume. A small local drill cannot establish production-scale compliance.

Target coordinated backups every 12 hours and before each deployment. Monitor
backup age from the recovery point, alert before it reaches 24 hours, and alert
immediately on a failed or missed backup; the interval alone is not an RPO
guarantee. Define retention periods and an off-host storage policy before
production; local staging storage is not an off-host backup.

Confirm that GitHub environment
protection and required reviewers are available and configured for the
repository's plan and visibility. Environment names alone do not enable
protection. Production requires independent manual approval; if reliable
approval is unavailable, keep automated deployment disabled and use a
separately authorized manual procedure.

On 2026-11-30, `staging` had a required-reviewer rule and
`production` had none; both allowed administrator bypass and had no configured
deployment branch policy. These settings can change: recheck them before
enablement. GitHub requires only one listed reviewer, and that approval alone
does not establish the application's admin or staff authorization.

Keep a durable, access-controlled release record for each successful
deployment: environment, commit, all three immutable image references, CI run
and artifact, deployment time, compatible configuration and migration/schema
state. Identify the last known-good release and verify that all its digests
can still be pulled. The scheduler and report-results consumer must use the
same backend digest as the corresponding release.

## Backups and recovery readiness

Before each deployment, take a pre-deploy database backup, verify its
successful completion and confirm the available recovery set satisfies the
agreed recovery point objective; stop the deployment on failure. A nonempty
compressed file alone does not establish that a dump completed successfully
or can be restored. Any future backup automation must detect failures from
every pipeline stage, validate the backup and make incomplete output
distinguishable from a completed backup.

The approved backup and recovery design must cover:

- PostgreSQL data and schema, migration state, ownership, permissions and
  required global roles. Plan how the restricted report-reader role is
  provisioned and verified after recovery.
- Persistent report files and RabbitMQ state, including in-flight and queued
  work. Specify how their recovery points relate to the database snapshot and
  how to handle missing, duplicate or replayed jobs and results. A database
  dump alone is not a consistent snapshot of these systems.
- Redis persistence and scheduler state, including a verified post-quiescence
  snapshot or an explicit reconstruction and reconciliation procedure. Local
  staging format 2 captures a checked RDB snapshot; a successful archive still
  does not establish that scheduler state is safely restorable.
- Separately protected JWT keys and passphrase, TLS keys and certificates,
  application and service credentials, configuration versions and compatible
  immutable image references, associated with each recovery point.
- Encryption, restricted backup access, off-host copies, integrity checking,
  retention and monitoring. Do not delete backups automatically without an
  approved retention policy and confirmation that recoverable copies remain.
- Repeated restore drills in isolated staging or another dedicated recovery
  environment, including data, roles, report access and message handling.
  Record backup time, restore duration, limitations and evidence of success.

## Responding to an incident

1. Declare the incident, identify the affected environment and stop or
   serialize further deployments to its actual target. Establish an incident
   lead and obtain the appropriate authorization; a normal stale-release
   prevention rule must not be bypassed implicitly. An intentional rollback
   to an older release needs an explicit, audited authorization.
2. Record the deployed commit and image digests, migration state, symptoms,
   relevant events and the last known-good release. Preserve diagnostic
   evidence and backups without exposing credentials or sensitive data.
3. Decide whether an application-only rollback is safe. Confirm that the old
   release is compatible with the **current** schema and data, runtime
   configuration, report files, queued messages and other services. If this
   cannot be established, stop and use the reviewed recovery decision process;
   do not assume that skipping migrations makes an old version safe.

### Application-only rollback

After authorization and compatibility checks, use the future reviewed
environment-specific deployment procedure to restore all three exact digests
and their compatible configuration. Verify that scheduler and report-results
consumer use the chosen backend image and that the proxy serves matching
backend assets. Do not automatically reverse migrations or restore a database.
If rollback or verification fails, keep the incident open and follow the
approved escalation and recovery plan.

### Database or persistent-data recovery

Restoring an earlier snapshot can discard reservations, payments, report state
and other writes after its recovery point. The incident lead must identify the
recovery point and expected loss, assess external effects, communicate downtime
and obtain explicit approval before any destructive recovery.

Under the reviewed, environment-specific procedure:

1. Block incoming writes and quiesce **all** database writers, scheduled jobs,
   report producers, consumers and workers, plus any external clients or
   administrative jobs. Drain or isolate in-flight work as the recovery design
   requires; confirm writes are stopped rather than assuming stopping the
   backend alone is sufficient.
2. Preserve the affected data and evidence as directed by the recovery plan.
   Verify the selected backup, target environment, credentials, available
   capacity and isolation. Restore and validate in an isolated environment
   first when practicable; never point an unverified restore at production.
3. Restore the authorized recovery point using the reviewed target-specific
   procedure. Reconcile database state, roles and grants, report files and
   RabbitMQ messages according to their recovery points. Address duplicate,
   missing or replayed report jobs before resuming consumers.
4. Deploy a release compatible with the recovered schema and data. Do not run
   automatic reverse migrations or automatically restore data on deployment
   failure. Resume services and writes only after the checks below and explicit
   incident-lead approval.

This draft deliberately contains no production restore commands: the correct
procedure depends on the provisioned database, backup format, roles and
recovery strategy.

## Verify and close

Use the reviewed health and smoke-test plan for the actual environment:

- Check service readiness, application error rates and the running image
  digests. Verify database and Redis access, scheduler operation, RabbitMQ,
  report worker and result consumer, shared report-file access and WebSocket
  routing. Worker `/healthz` is one dependency check, not an end-to-end test.
- Check the frontend and API through their intended routes and exercise login
  and reservation/report flows with approved, isolated test data. Do not create
  or cancel real customer reservations as a smoke test. Confirm inventory
  and reservation state remain consistent.
- Monitor after traffic resumes. Record the incident, approval, recovery point,
  any data loss and reconciliation, chosen release digests, verification
  results and follow-up actions. Fix the cause before redeployment.

## Before production enablement

- [ ] Production topology, service inventory and recovery commands are reviewed.
- [ ] Backups and off-host copies are monitored, retained and restore-tested
      against the agreed recovery objectives, including roles and report data.
- [ ] Queue and report-file recovery and reconciliation have been rehearsed.
- [ ] A controlled staging exercise restores a known-good release by digest,
      tests failure handling, and verifies all application and reporting flows.
- [ ] Migration compatibility, explicit rollback authorization, target
      serialization and stale-release handling are defined and tested.
- [ ] Production protection and independent manual approval are verified; if
      unavailable, automated deployment remains disabled.
- [ ] Operators have reviewed this document and replaced its assumptions with
      an environment-specific, tested runbook.
