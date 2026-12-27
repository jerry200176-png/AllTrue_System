#!/usr/bin/env python3
"""Stop hook: before the agent says it is done, lint the files this branch changed (committed or not).

Same commands CI and scripts/agent-prepush.sh already use, limited to changed files so it stays in seconds:
  *.php               php -l
  frontend/src js/vue eslint (npm run lint:no-undef)
Why not all of scripts/agent-prepush.sh: it reads commits and the PR declaration, which often do not exist yet at
stop time, so unfinished work would always fail. guard_bash.py runs that list on `git push`. PHPStan is left to CI:
cloud sessions usually have no backend/vendor.

Exit 2 (stderr is the reason, Claude keeps working) only when a check ran and found a problem. "Cannot run" exits 0
with a note, and never hides a problem another check already found.
Like guard_bash.py, this runs without anyone approving a command, so it does not run code the branch changed: php -l
only parses, and eslint runs only when everything that decides which code it loads is as on main (eslint_trusted).
Outside this check: this hook file and settings.json themselves, and git-ignored node_modules.
A reminder, not a gate: required CI checks decide.
"""
import json
import os
import re
import shutil
import subprocess
import sys
import time

ROOT = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".."))
FRONTEND = os.path.join(ROOT, "frontend")
ESLINT = "node_modules/eslint/bin/eslint.js"
BUDGET = 75  # seconds for all commands together; settings.json gives the hook 90, and being killed loses the result
START = time.monotonic()


def run(args, cwd=ROOT):
    """The finished process, or None when it could not start or ran out of time."""
    try:
        return subprocess.run(args, cwd=cwd, capture_output=True, text=True, errors="replace",
                              timeout=max(0.1, BUDGET - (time.monotonic() - START)))
    except (OSError, subprocess.TimeoutExpired):
        return None


def git(*args):
    r = run(["git", *args])
    return r.stdout if r and r.returncode == 0 else None


def eslint_trusted(base, touched):
    """The config is main's (compared by content, so a deletion or an edit hidden from git diff counts), and its
    imports resolve to the installed packages: a package.json can redirect a name to a file of the branch (Node
    self-reference), and so can a node_modules path in git."""
    for name in ("eslint.config.js", "package.json"):
        try:
            with open(os.path.join(FRONTEND, name), encoding="utf-8", newline="") as fh:
                text = fh.read()
        except (OSError, ValueError):
            return False
        if git("show", f"{base}:frontend/{name}") != text:
            return False
    return not any("node_modules" in f.split("/") for f in touched)


def main():
    notes, fails = [], []
    if json.load(sys.stdin).get("stop_hook_active"):
        return 0
    base = (git("merge-base", "origin/main", "HEAD") or "").strip()
    if not base:
        print(json.dumps({"systemMessage": "stop_check: 沒檢查（找不到 origin/main），以 CI 為準"}, ensure_ascii=False))
        return 0
    # base..worktree covers commits, staged and unstaged edits; new files come from ls-files.
    diff = git("diff", "--name-only", "--no-renames", "-z", base)
    new = git("ls-files", "--others", "--exclude-standard", "-z")
    if diff is None or new is None:
        raise OSError("git")  # without the full list nothing below can be trusted
    touched = {f for f in (diff + new).split("\0") if f}  # deleted paths included
    files = sorted(f for f in touched if os.path.isfile(os.path.join(ROOT, f)))

    php = [f for f in files if f.endswith(".php")]
    if php and not shutil.which("php"):
        notes.append("沒有 php")
    elif php:
        for f in php:
            r = run(["php", "-l", "./" + f])
            if r is None:
                notes.append("php -l 逾時")
                break
            if r.returncode:
                fails.append((r.stdout + r.stderr).strip())

    js = [f[len("frontend/"):] for f in files if re.match(r"frontend/src/.*\.(js|vue)$", f)]
    if js and not (shutil.which("node") and os.path.isfile(os.path.join(FRONTEND, ESLINT))):
        notes.append("沒有 node 或 frontend/node_modules")
    elif js and not eslint_trusted(base, touched):
        notes.append("這個分支改了 eslint 的設定或套件")
    elif js:
        r = run(["node", ESLINT, "--config", "eslint.config.js", "--no-warn-ignored", "--", *js], FRONTEND)
        if r is None:
            notes.append("eslint 逾時")
        elif r.returncode == 1:  # 1 = lint errors; 2 = eslint itself broke
            fails.append(r.stdout.strip())
        elif r.returncode:
            notes.append("eslint 無法執行")

    skipped = f"stop_check: 部分沒檢查（{'、'.join(notes)}），以 CI 為準" if notes else ""
    if fails:
        sys.stderr.write("還不能收工：這次改的檔案沒過檢查，修好再結束。\n" + "\n".join(fails)[-4000:] + f"\n{skipped}\n")
        return 2
    if skipped:
        print(json.dumps({"systemMessage": skipped}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, AttributeError) as e:
        print(json.dumps({"systemMessage": f"stop_check: 沒檢查（{type(e).__name__}），以 CI 為準"}, ensure_ascii=False))
        sys.exit(0)
