# Claude Code entry point

@AGENTS.md

Claude-specific configuration lives in `.claude/`:

- Read the matching file in `.claude/rules/` before changing backend, frontend, Git/CI, or report-worker code.
- Read the relevant skill in `.claude/skills/` for API scaffolding,
  reservation-domain work, or `/ub-mode`.
- Keep shared project facts and invariants in `AGENTS.md`; do not maintain a second, conflicting copy here.

Do not commit, push, create a release, or deploy unless the user explicitly asks. Ask before adding dependencies. Report the checks actually run and any that remain outstanding.
