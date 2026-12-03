---
name: pre-commit-review
description: Review staged, unstaged, and untracked changes before committing. Identify correctness, security, data integrity, architecture, migration, and testing issues. Use when reviewing pending Git changes before a commit.
argument-hint: "[optional scope or focus]"
user-invocable: true
disable-model-invocation: true
---

# Pre-Commit Review

Perform a read-only code review of all uncommitted changes in the current repository.

## 1. Identify the changes

- Inspect the Source Control changes provided through `#changes`.
- Check `git status --short` to identify staged, unstaged, and untracked files.
- Review both staged and unstaged diffs.
- Inspect relevant untracked files because they might not appear in a normal Git diff.
- Read surrounding implementation and related tests when needed to understand the changes.
- Read the applicable project instructions before evaluating the code:
  - `AGENTS.md`
  - `.github/copilot-instructions.md`
  - Relevant `.github/instructions/*.instructions.md` files
  - Relevant skill documentation, when applicable.

Do not review ignored files or unrelated existing changes.

If there are no uncommitted changes, report that and stop.

## 2. Review criteria

### Correctness and edge cases
- Incorrect business logic, off-by-one errors, and invalid assumptions.
- Null, missing, empty, and unexpected input handling.
- Race conditions, transaction boundaries, and concurrency.
- Resource cleanup, exception handling, and failure recovery.
- Security vulnerabilities, authorization gaps, and sensitive data exposure.

### Architecture and conventions
- Follow existing Symfony, Next.js, TypeScript, and Go project patterns.
- Respect domain boundaries and separation of concerns.
- Avoid unnecessary abstractions, duplicated logic, and hidden coupling.
- Preserve API contracts and backwards compatibility where required.
- Check server/client boundaries in Next.js.

### Database and migrations
- Check query correctness, indexes, constraints, and transaction safety.
- Do not modify migrations that have already been applied.
- Ensure new migrations have safe and meaningful rollback behavior.
- Check data consistency and compatibility with existing records.

### Tests
- Verify that changed business logic has appropriate unit or integration tests.
- Check edge cases and failure scenarios, not only happy paths.
- Check that tests use the dedicated test database and do not target development data.
- Identify missing regression tests.

### Project-specific critical invariants

Pay particular attention to these rules:

- Reservation creation must preserve UUID-based idempotency.
- Inventory updates must remain transactional and safe under concurrent requests.
- Reservation release must not decrement inventory more than once.
- Preserve the integer-safe database constraint:
  `CHECK (total_reserved * 10 <= total_inventory * 11)`.
- Preserve same-origin API proxy behavior and HttpOnly JWT cookie security.
- Do not expose authentication tokens or secrets in logs or client-side code.
- Preserve report-worker message processing and failure-handling guarantees.
- Do not weaken existing CI, recovery, or backup safety checks.

## 3. Finding severity

Classify findings as:

- **Critical** — security vulnerability, data corruption or loss, broken reservation/inventory integrity, or a serious production outage.
- **Major** — functional bug, significant regression, missing transaction protection, broken API behavior, or important missing test coverage.
- **Minor** — low-impact correctness issue, maintainability problem, or project convention violation.

Report actual defects and meaningful risks, not stylistic preferences or speculative concerns.

Do not report an issue merely because a pattern could theoretically be improved.

## 4. Output format

Start with a short summary:

- Files reviewed.
- Overall result: Issues found / No findings / Review incomplete.
- Any relevant limitations.

Then group findings by severity:

### Critical
- **[Short issue title]**
  - File: `path/to/file.php:123`
  - Problem: Explain the concrete defect and its impact.
  - Suggested fix: Provide an exact replacement snippet or a precise implementation recommendation.

### Major
...

### Minor
...

For each finding:
- Cite the exact file path and current line number.
- Explain why the current implementation is incorrect or risky.
- Provide a minimal replacement snippet when a localized fix is clear.
- Do not invent line numbers or code that was not inspected.
- Avoid duplicate findings for the same underlying problem.

If no findings are identified, explicitly state:

`No actionable findings identified in the reviewed changes.`

Also list important checks that could not be verified.

## 5. Review restrictions

- This is a read-only review.
- Do not edit, format, or automatically fix files.
- Do not stage, unstage, commit, push, or discard changes.
- Do not run destructive commands.
- Do not install dependencies or change project configuration.
- Do not claim that tests pass unless they were actually executed.
- Do not treat existing unrelated problems as regressions introduced by the current changes.
- Do not approve the changes automatically; leave the commit decision to the developer.
