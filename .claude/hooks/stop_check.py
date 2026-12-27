#!/usr/bin/env python3
"""Stop hook: before the agent says it is done, check that the files this branch changed (committed or not) parse.

  *.php            php -l
  *.js *.mjs *.cjs node --check
Only commands that parse: this runs without anyone approving a command, so it must not execute what the branch wrote.
Do not add eslint, vitest or a repo script here: they load config, packages or modules a branch can replace. eslint
(undefined names, .vue files) and PHPStan stay in CI, and guard_bash.py runs scripts/agent-prepush.sh on `git push`.

Exit 2 (stderr is the reason, Claude keeps working) only when a check ran and found a problem. "Cannot run" exits 0
with a note, and never hides a problem already found. A reminder, not a gate: required CI checks decide.
"""
import json
import os
import re
import shutil
import subprocess
import sys
import time

ROOT = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".."))
CHECKS = {".php": ("php", "-l"), ".js": ("node", "--check"), ".mjs": ("node", "--check"), ".cjs": ("node", "--check")}
BUDGET = 75  # seconds for all commands together; settings.json gives the hook 90, and being killed loses the result
START = time.monotonic()


def run(*args):
    return subprocess.run(args, cwd=ROOT, capture_output=True, text=True, errors="replace",
                          timeout=max(0.1, BUDGET - (time.monotonic() - START)))


def summary(path, output):
    """File, line and a fixed error type only: the raw output quotes the source line, which may hold uncommitted data."""
    m = re.search(r" on line (\d+)", output) or re.search(re.escape(os.path.basename(path)) + r":(\d+)", output)
    return f"{json.dumps(path, ensure_ascii=False)}{f' 第 {m.group(1)} 行' if m else ''}：語法錯誤"


def git(*args):
    r = run("git", *args)
    if r.returncode:
        raise OSError("git " + args[0])
    return r.stdout


def main():
    if json.load(sys.stdin).get("stop_hook_active"):
        return 0
    notes, fails = [], []
    try:
        base = git("merge-base", "origin/main", "HEAD").strip()
        # base..worktree covers commits, staged and unstaged edits; new files come from ls-files.
        out = git("diff", "--name-only", "--no-renames", "--diff-filter=d", "-z", base) \
            + git("ls-files", "--others", "--exclude-standard", "-z")
        for f in sorted(set(out.split("\0"))):
            check = CHECKS.get(os.path.splitext(f)[1])
            if not check or not os.path.isfile(os.path.join(ROOT, f)):
                continue
            if not shutil.which(check[0]):
                notes.append(f"沒有 {check[0]}")
                continue
            r = run(*check, "./" + f)
            if r.returncode:
                fails.append(summary(f, r.stdout + r.stderr))
    except subprocess.TimeoutExpired:
        notes.append("逾時")
    except OSError as e:
        notes.append(f"無法執行 {e}，可能沒有 origin/main")

    note = f"stop_check: 部分沒檢查（{'、'.join(dict.fromkeys(notes))}），以 CI 為準" if notes else ""
    if fails:
        sys.stderr.write("還不能收工：這次改的檔案有語法錯，修好再結束。\n" + "\n".join(fails)[:6000] + f"\n{note}\n")
        return 2
    if note:
        print(json.dumps({"systemMessage": note}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
