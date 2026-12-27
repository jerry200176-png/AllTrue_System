#!/usr/bin/env python3
"""Stop hook: before the agent says it is done, lint the files this branch changed (committed or not).

Same commands CI and scripts/agent-prepush.sh already use, limited to changed files so it stays in seconds:
  *.php               php -l
  frontend/src js/vue eslint (npm run lint:no-undef)
Why not all of scripts/agent-prepush.sh: it reads commits and the PR declaration, which often do not exist yet at
stop time, so unfinished work would always fail. guard_bash.py runs that list on `git push`. PHPStan is left to CI:
cloud sessions usually have no backend/vendor.

Exit 2 (stderr is the reason, Claude keeps working) only when a check ran and found a problem. "Cannot run" exits 0
with a note. Like guard_bash.py, this runs without anyone approving a command, so it never runs a check the branch
itself edited: php -l only parses, and eslint is skipped when eslint.config.js differs from main.
A reminder, not a gate: required CI checks decide.
"""
import json
import os
import re
import shutil
import subprocess
import sys

ROOT = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".."))
FRONTEND = os.path.join(ROOT, "frontend")
ESLINT = "node_modules/eslint/bin/eslint.js"
LIMIT = 40  # seconds per command; settings.json gives the hook 90


def run(args, cwd=ROOT):
    return subprocess.run(args, cwd=cwd, capture_output=True, text=True, errors="replace", timeout=LIMIT)


def git(*args):
    r = run(["git", *args])
    return r.stdout if r.returncode == 0 else None


def main():
    notes, fails = [], []
    if json.load(sys.stdin).get("stop_hook_active"):
        return 0
    base = (git("merge-base", "origin/main", "HEAD") or "").strip()
    if not base:
        print(json.dumps({"systemMessage": "stop_check: 沒檢查（找不到 origin/main），以 CI 為準"}, ensure_ascii=False))
        return 0
    # base..worktree covers commits, staged and unstaged edits; new files come from ls-files.
    out = (git("diff", "--name-only", "--diff-filter=d", "-z", base) or "") \
        + (git("ls-files", "--others", "--exclude-standard", "-z") or "")
    files = sorted({f for f in out.split("\0") if f and os.path.isfile(os.path.join(ROOT, f))})

    php = [f for f in files if f.endswith(".php")]
    if php and not shutil.which("php"):
        notes.append("沒有 php")
    elif php:
        for f in php:
            r = run(["php", "-l", "./" + f])
            if r.returncode:
                fails.append((r.stdout + r.stderr).strip())

    js = [f[len("frontend/"):] for f in files if re.match(r"frontend/src/.*\.(js|vue)$", f)]
    if js and not (shutil.which("node") and os.path.isfile(os.path.join(FRONTEND, ESLINT))):
        notes.append("沒有 node 或 frontend/node_modules")
    elif js and "frontend/eslint.config.js" in files:
        notes.append("這個分支改了 eslint.config.js")
    elif js:
        r = run(["node", ESLINT, "--no-warn-ignored", "--", *js], FRONTEND)
        if r.returncode == 1:  # 1 = lint errors; 2 = eslint itself broke
            fails.append(r.stdout.strip())
        elif r.returncode:
            notes.append("eslint 無法執行")

    if fails:
        sys.stderr.write("還不能收工：這次改的檔案沒過檢查，修好再結束。\n" + "\n".join(fails)[-4000:] + "\n")
        return 2
    if notes:
        print(json.dumps({"systemMessage": f"stop_check: 部分沒檢查（{'、'.join(notes)}），以 CI 為準"}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, AttributeError, subprocess.SubprocessError) as e:
        print(json.dumps({"systemMessage": f"stop_check: 沒檢查（{type(e).__name__}），以 CI 為準"}, ensure_ascii=False))
        sys.exit(0)
