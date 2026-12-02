# Coding Agent Usage

The local [Go coding agent](../coding-agent/) uses the GitHub Copilot SDK to
inspect the repository, propose a plan, make approved edits, and run approved
checks. It is separate from the Go report worker. It loads the project guide
and applicable rules, and exposes guarded tools rather than a general shell.

## 1. Before starting

The agent requires:

- Linux with `openat2` support.
- Go 1.26 or newer.
- Git.
- An authenticated GitHub account with Copilot access.
- Any project dependencies needed for the checks you intend to run.

Check your Go version and current Git changes:

```bash
go version
git status
```

**Important:** The agent refuses to edit files that already have uncommitted
Git changes. Commit, stash, or otherwise resolve changes in the files you
intend to give it access to, while preserving any work you need.

Prompts, source-code excerpts, and tool results may be sent to GitHub Copilot.
Make sure this is allowed by your organization's data-sharing policy.

## 2. Start the agent

From the repository root, execute:

```bash
cd coding-agent/cmd/agent
go tool bundler
go run . -root ../../..
```

| Command | Purpose |
|---|---|
| `cd coding-agent/cmd/agent` | Navigate to the Go agent's entry point. |
| `go tool bundler` | Download and bundle the SDK-matched runtime. |
| `go run . -root ../../..` | Start the agent and specify the repository root. |

The `-root ../../..` argument tells the agent to work with the main
Symfony/Next.js repository, not just the `coding-agent` directory.
Run the bundler again if you change the SDK version or build platform.
You can optionally select a model using `-model`, provided it is available
to your Copilot account.

## 3. Give the agent a task

When the agent starts, confirm the data-sharing prompt. It then displays:

```text
Task:
```

Enter your task in natural language on **one line**, for example:

```text
Add a city filter to hotel search: update the form and API request, adjust backend search if necessary, add tests, and follow the existing architecture.
```

Be specific about the expected result, requirements, constraints, and relevant
business logic.

## 4. Review the implementation plan

The agent inspects the project and proposes a plan, for example:

```text
1. Inspect the existing hotel search implementation.
2. Update the frontend search form.
3. Update API request handling.
4. Update the Symfony search service.
5. Add tests.
```

Enter `y` to approve the plan or `n` to reject it. **Approving the plan does
not yet authorize editing files**; it only allows the agent to proceed.

## 5. Approve the files it can modify

After approving the plan, enter the exact repository-relative paths the agent
may edit, separated by commas **on one line**, for example:

```text
frontend/app/page.tsx, frontend/tests/app/pages.test.tsx
```

The agent cannot use its editing tool to modify files outside this scope. For
a task involving both Symfony and Next.js, an illustrative scope could be:

```text
backend/src/Domain/Hotel/Service/HotelService.php, backend/tests/Functional/HotelControllerTest.php, frontend/app/page.tsx, frontend/tests/app/pages.test.tsx
```

Only enter paths actually needed for the proposed plan. If the agent later
needs another file, restart with a revised scope.

## 6. Review and approve individual changes

The agent displays each proposed file change. Approve or reject each one
separately. Check:

- Is the implementation consistent with the existing architecture?
- Does it introduce unnecessary abstractions or modify unrelated code?
- Are error cases handled and tests updated?
- Are there any security issues?

Do not approve changes automatically. The agent refuses files with
pre-existing Git modifications. New files are allowed only when their parent
directory already exists.

## 7. Approve checks

The agent can request permission to run fixed checks. Examples include:

| Project | Available checks |
|---|---|
| Symfony | PHPUnit, lint/static analysis, OpenAPI verification. |
| Next.js | ESLint, typecheck, API-type verification, tests. |
| Go report worker | Tests. |

The agent asks for approval separately for each check. Review what it wants to
execute before approving it. A frontend build is not currently an agent check.

Backend tests use disposable PostgreSQL and Redis containers and require
separate setup, migration, and test approvals. API generation also uses a
scratch workspace. Both `openapi.json` and `frontend/lib/openapi.d.ts` must be
included in the approved file scope, and resulting changes require approval.
These workflows require local Docker images and installed dependencies; see the
[agent guide](../coding-agent/README.md) for prerequisites and details.

## 8. Review the final result

After checks finish, the agent provides a final report. Inspect the Git status
and review the diff:

```bash
git status
git diff
```

Ordinary `git diff` does not display untracked files. Check them with:

```bash
git status --short
```

The agent does not automatically install dependencies, commit changes, or
push changes. You remain responsible for reviewing and committing the final
implementation. Use Ctrl-C to cancel the agent.

## 9. Complete workflow at a glance

1. **Start the agent:** Run the bundler and Go application.
2. **Describe the task:** Explain what you want to implement.
3. **Approve the plan:** Review the proposed implementation.
4. **Define file permissions:** Enter the exact files the agent can modify.
5. **Review individual changes:** Approve or reject each modification.
6. **Approve checks:** Allow tests, linters, or other fixed checks individually.
7. **Review the result:** Inspect the final report and Git diff.

## 10. Important safety limitation

**The agent is not a sandbox.** This means:

- File permissions restrict agent edits but do not make executed code safe.
- Approved checks execute actual project code.
- Tests can access databases, Redis, Docker, and other resources.
- Output filtering cannot guarantee that secrets are detected.
- Prompts and source excerpts may be transmitted to Copilot.

Be particularly careful when approving commands, database operations, and
generated changes.
