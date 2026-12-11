#!/usr/bin/env bash
# Local pre-push run of scripts/governance/check_pr_declaration.py. Body: $1 (agent-prepush passes commit messages
# plus the open PR's body), else the open PR's body; with neither it skips (CI still enforces it).
set -euo pipefail
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
if [ -n "${1:-}" ]; then
  python3 -I -c 'import json,sys; print(json.dumps({"body": open(sys.argv[1], encoding="utf-8", errors="replace").read()}))' "$1" > "$tmp/pr.json"
else
  command -v gh >/dev/null || { echo "skip: gh not installed"; exit 0; }
  gh pr view --json body > "$tmp/pr.json" 2>/dev/null || { echo "skip: no open PR for this branch"; exit 0; }
fi
base="$(git merge-base origin/main HEAD)"
python3 -I - "$base" > "$tmp/files.json" <<'PY'
import json, subprocess, sys
base = sys.argv[1]
git = lambda *a: subprocess.check_output(["git", *a], text=True)
print(json.dumps([{"filename": p, "patch": git("diff", f"{base}...HEAD", "--", p)} for p in git("diff", "--name-only", f"{base}...HEAD").split("\n") if p]))
PY
python3 scripts/governance/check_pr_declaration.py --pr-json "$tmp/pr.json" --files-json "$tmp/files.json"
