# Claude Code entry point

Use [AGENTS.md](AGENTS.md) as the canonical project guide. It contains the current
architecture, verified commands, domain-specific customization links, and invariants.

Detailed design belongs in [docs/IMPLEMENTATION_PLAN.md](docs/IMPLEMENTATION_PLAN.md);
layer-specific behavior belongs in `.claude/rules/` and `.claude/skills/`.

Quick reminders (details in AGENTS.md):

- Backend tests need the `*_test` DB; follow the Docker and lint guidance in AGENTS.md, including the PHP version check.
- Frontend: `npm run lint`, `npm run typecheck`, `npm test` from `frontend/`.
- Never edit applied migrations; add a new one.
- Nothing is committed unless asked; commit messages are action-verb-led with the Co-authored-by trailer.
