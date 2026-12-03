
#!/usr/bin/env bash
# Shared skills in `.agents/skills` are the canonical source.
# Mirror its skills for Claude Code and GitHub Copilot without deleting
# agent-specific or unrelated skills from the target directories.
set -euo pipefail

root="$(git rev-parse --show-toplevel)"
source_dir="$root/.agents/skills"

if [[ ! -d "$source_dir" ]]; then
    echo "Missing canonical skills directory: $source_dir" >&2
    exit 1
fi

for target in "$root/.claude/skills" "$root/.github/skills"; do
    mkdir -p "$target"

    # Sync shared skills only. Agent-specific skills are maintained separately.
    for skill in reservation-domain ub-mode pre-commit-review; do
        cp -R "$source_dir/$skill" "$target/"
    done
done

echo "Skill mirrors updated from .agents/skills."
echo "Unrelated and agent-specific skills were preserved."
echo "Review the diff before committing."

