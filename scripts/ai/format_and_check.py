#!/usr/bin/env python3
"""Best-effort post-edit formatter shared by Claude Code and GitHub Copilot.

The hook payload formats differ between assistants and product surfaces. This
adapter accepts common path-bearing fields, validates every path against the
repository root, and formats PHP/TS/JS/Go files when the local tool exists.
Go formatting is intentionally repository-wide: no report-worker-only filter.
"""
from __future__ import annotations

import json
import os
import subprocess
import sys
from pathlib import Path
from typing import Any

PATH_KEYS = {
    "file_path", "filepath", "filePath", "path", "target_file", "targetFile",
    "file", "filename",
}
WRITE_TOOLS = {"write", "edit", "create", "apply_patch", "replace"}


def repo_root(event: dict[str, Any]) -> Path:
    candidates = [os.environ.get("CLAUDE_PROJECT_DIR"), event.get("cwd"), os.getcwd()]
    for candidate in candidates:
        if not candidate:
            continue
        path = Path(str(candidate)).expanduser().resolve()
        for directory in (path, *path.parents):
            if (directory / ".git").exists() or (directory / "AGENTS.md").is_file():
                return directory
    raise RuntimeError("could not locate repository root (.git or AGENTS.md)")


def decode_nested(value: Any) -> Any:
    if isinstance(value, str):
        stripped = value.strip()
        if stripped.startswith(("{", "[")):
            try:
                return json.loads(stripped)
            except json.JSONDecodeError:
                return value
    return value


def collect_paths(value: Any, found: set[str] | None = None) -> set[str]:
    if found is None:
        found = set()
    value = decode_nested(value)
    if isinstance(value, dict):
        for key, child in value.items():
            if key in PATH_KEYS and isinstance(child, str):
                found.add(child)
            else:
                collect_paths(child, found)
    elif isinstance(value, list):
        for child in value:
            collect_paths(child, found)
    return found


def run(command: list[str], cwd: Path, label: str) -> None:
    try:
        result = subprocess.run(command, cwd=cwd, check=False, timeout=60)
    except (OSError, subprocess.TimeoutExpired) as exc:
        print(f"formatter: {label} could not run: {exc}", file=sys.stderr)
        return
    if result.returncode:
        print(f"formatter: {label} exited with status {result.returncode}", file=sys.stderr)


def safe_file(root: Path, raw: str) -> Path | None:
    candidate = Path(raw).expanduser()
    if not candidate.is_absolute():
        candidate = root / candidate
    try:
        resolved = candidate.resolve(strict=True)
        resolved.relative_to(root.resolve())
    except (OSError, ValueError):
        return None
    if not resolved.is_file() or resolved.is_symlink():
        return None
    return resolved


def main() -> int:
    try:
        event = json.load(sys.stdin)
        if not isinstance(event, dict):
            return 0
        tool = str(event.get("tool_name") or event.get("toolName") or "").lower()
        # Claude and Copilot may wrap arguments differently. If a tool name is
        # present and is clearly not a write/edit operation, do nothing.
        if tool and not any(part in tool for part in WRITE_TOOLS):
            return 0
        root = repo_root(event)
        paths = collect_paths(event)
        for raw in sorted(paths):
            file = safe_file(root, raw)
            if file is None:
                continue
            rel = file.relative_to(root).as_posix()
            if file.suffix == ".go":
                gofmt = shutil_which("gofmt")
                if gofmt:
                    run([gofmt, "-w", str(file)], root, f"gofmt {rel}")
                else:
                    print(f"formatter: gofmt unavailable; skipped {rel}", file=sys.stderr)
            elif file.suffix == ".php" and rel.startswith("backend/"):
                fixer = root / "backend/vendor/bin/php-cs-fixer"
                if fixer.is_file():
                    # Run from the repository root, so the backend's rules must be named explicitly.
                    config = root / "backend/.php-cs-fixer.dist.php"
                    run([str(fixer), "fix", "--quiet", "--using-cache=no", f"--config={config}", str(file)], root, f"PHP-CS-Fixer {rel}")
            elif file.suffix in {".js", ".jsx", ".ts", ".tsx", ".mjs", ".cjs"} and rel.startswith("frontend/"):
                eslint = root / "frontend/node_modules/.bin/eslint"
                if eslint.is_file():
                    run([str(eslint), "--fix", str(file)], root, f"ESLint {rel}")
        return 0
    except Exception as exc:  # hooks must not obscure the assistant's primary edit
        print(f"formatter: skipped after unexpected error: {exc}", file=sys.stderr)
        return 0


def shutil_which(command: str) -> str | None:
    from shutil import which
    return which(command)


if __name__ == "__main__":
    raise SystemExit(main())
