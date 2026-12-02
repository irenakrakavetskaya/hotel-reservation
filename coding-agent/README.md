# Local coding agent

This Linux-only CLI uses the Copilot SDK to inspect this repository, request
approval for a plan and individual file replacements, and run explicitly
approved checks. It requires Go 1.26+, Git, and a Linux kernel with `openat2`
support. It is not a sandbox: approved checks execute repository code with
the current user's operating-system permissions.

## Setup

Authenticate with a supported Copilot account and ensure the repository's
data-sharing policy permits sending source excerpts to Copilot. The CLI asks
for confirmation before starting a session.

From `coding-agent/cmd/agent/`, download and embed the SDK-matched runtime
before building:

```sh
go tool bundler
go run . -root ../../..
```

The bundler is pinned in the module; generated runtime files are ignored by
Git. Run it again before a build for a different platform or SDK version.
Alternatively, configure a compatible runtime using `COPILOT_CLI_PATH`;
the SDK does not search `PATH`. Use `-model` to select an available model.

## Workflow and limitations

The first session has read-only tools. Approve its plan and enter the exact
relative paths permitted for edits. Each proposed replacement or deletion is
displayed and requires separate approval. The agent refuses protected,
ignored, symlinked, hard-linked, oversized, binary, or potentially sensitive
files and files with pre-existing Git changes. Parent directories for new
files must exist. It does not install dependencies, commit, or push.

Checks are selected by name and separately approved. The current checks
include backend lint and OpenAPI verification, frontend lint, typecheck,
API-type check and tests, report-worker tests, and `backend-tests`.
The backend test operation separately requests approval for setup, migrations,
and tests. It copies inputs and installed dependencies into a private scratch
directory, generates test-only JWT keys, and uses fresh PostgreSQL and Redis
containers on a verified internal network with no published ports and temporary
storage. It never uses an existing database or Redis instance. Cleanup is
restricted to resources created by the operation.

The `generate_api` operation runs both generators in scratch with networking
disabled. Both `openapi.json` and `frontend/lib/openapi.d.ts` must be in the
approved scope. Every changed output is previewed and approved separately;
rejecting a later output does not undo an earlier approved change.

These two operations require the local Unix Docker socket and pre-existing
`docker_backend`, `postgres:18-alpine`, `redis:7-alpine`, and `node:22-alpine`
images as applicable; no images are pulled. They also require the installed
backend `vendor/` and, for generation, frontend `node_modules/`. Protected
environment and key files are excluded, and generated files remain subject to
the normal size, sensitivity, stale-write and scope checks. Scratch copying is
bounded and fails on unsafe dependency links or missing prerequisites.
Containers and internal networks are not a complete sandbox against hostile
project code or a hostile Docker daemon. An abrupt process termination or
Docker failure can leave scratch files or uniquely labeled Docker resources;
inspect and remove only resources from the affected invocation.

Output filtering is best effort, not a guarantee that secrets cannot leak.
Review the contents of the repository, prompts and generated diffs before
granting access. The agent checks for changed files immediately before
applying an edit, but cannot prevent another process with the same filesystem
access from racing its final write. Use an isolated worktree or stronger OS
isolation when concurrent or untrusted processes may touch the workspace.
Session data created by the CLI is removed on normal shutdown; SDK runtime
caches may be retained outside it.

## Validation

From `coding-agent/`:

```sh
go test -race ./...
go build ./...
```

After bundling, this unauthenticated test checks the actual runtime's tool
surface without sending a model prompt:

```sh
CODING_AGENT_RUNTIME_TEST=1 go test ./cmd/agent -run '^TestRuntimeToolSurface$' -count=1
```

The opt-in integration test exercises scratch generation and backend tests
using disposable Docker resources. It reads the current project and installed
dependencies, but never approves generated changes in the real workspace:

```sh
CODING_AGENT_ISOLATED_TEST=1 go test ./internal/agent -run '^TestIsolatedWorkflows$' -count=1 -timeout=25m
```

The live SDK smoke test is opt-in and may consume Copilot usage. With a
matching runtime and signed-in credentials, run it from `coding-agent/`:

```sh
CODING_AGENT_SMOKE=1 go test ./cmd/agent -run '^TestCopilotSmoke$' -count=1
```
