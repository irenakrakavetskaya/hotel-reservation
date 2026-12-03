# GitHub Copilot instructions

Use the repository's root `AGENTS.md` as the shared source of project facts, architecture, safety requirements, and verified commands.

Before editing, select the matching instructions:

- Backend Symfony/PHP: `.github/instructions/backend-symfony.instructions.md`
- Frontend Next.js/TypeScript: `.github/instructions/frontend-nextjs.instructions.md`
- Git, migrations, Docker, GitHub Actions, GitLab CI, and hooks: `.github/instructions/git-ci.instructions.md`

For specialized workflows, read the matching skill:

- Reservation/inventory correctness: `.github/skills/reservation-domain/SKILL.md`
- Reduced-step workflow when requested: `.github/skills/ub-mode/SKILL.md`

For a new `/v1` API endpoint, also consult the API scaffold skill and the OpenAPI documentation. For Go changes, format every touched `.go` file with `gofmt`, regardless of its directory; do not limit formatting to `report-worker/`.

Preserve user changes. Do not add dependencies, commit, push, tag, release, or deploy unless the user explicitly approves. Report the checks actually run and any that could not be run. Do not claim that a hook or local check replaces CI.


## Code Review Expectations

When reviewing code changes:

- Prioritize correctness, security, data integrity, and regressions over style preferences.
- Follow `AGENTS.md` and all applicable instructions in `.github/instructions/`.
- Preserve existing architectural boundaries and documented business invariants.
- Check both the changed code and relevant surrounding implementation.
- Report only actionable findings with exact file paths and line numbers.
- Distinguish Critical, Major, and Minor findings.
- Explain the impact and suggest a minimal fix.
- Do not modify files when asked to review.
- Do not claim that tests or checks passed unless they were actually run.

For a complete pre-commit review, use the `/pre-commit-review` skill.
