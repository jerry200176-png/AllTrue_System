#!/usr/bin/env bash
# Fast pre-push checks: the one list for lefthook (people) and .claude/hooks/guard_bash.py (agents, on
# every `git push`, no install needed). Heavy suites (PHPUnit, vitest, vite build) stay in CI.
# Add a new fast check here, not in the guard. Skip once: LEFTHOOK=0 git push.
# The guard runs the committed copy, and only if it can verify every command in it: keep commands
# literal (no "$@", no `bash -c "$var"`, no eval), or the guard skips the whole list.
set -uo pipefail
cd "$(git rev-parse --show-toplevel)"
base="$(git merge-base origin/main HEAD 2>/dev/null)" || { echo "agent-prepush: skip (no origin/main; git fetch origin main)"; exit 0; }
files="$(git diff --name-only "$base"..HEAD)"
branch="$(git branch --show-current)"
log="$(mktemp)"
said="$(mktemp)"
body="$(mktemp)"
trap 'rm -f "$log" "$said" "$body"' EXIT
fail=0
touched() { grep -qE "$1" <<<"$files"; }
bad() { echo "FAIL  $1"; tail -n 25 <"$log"; fail=1; }

AGENT_PREFLIGHT_MODE=ci bash scripts/agent-preflight.sh >"$log" 2>&1 || bad preflight
# Branch name, generated release notes (staff card limits), workflow YAML, secrets, route registration and
# the PR size limit of presubmit CHECK 2.
node scripts/ci-preflight.mjs >"$log" 2>&1 || bad ci-preflight
if touched '^(frontend/|scripts/ui-legacy-pages\.json$|scripts/check-ui-ratchet\.mjs$)'; then
  node scripts/check-ui-ratchet.mjs --vs-base "$base" >"$log" 2>&1 || bad ui-ratchet
fi
if touched '^(backend/app/|frontend/src/|scripts/(file-size-limits\.json|check-file-size-ratchet\.mjs)$)'; then
  node scripts/check-file-size-ratchet.mjs --vs-base "$base" >"$log" 2>&1 || bad file-size-ratchet
fi
if touched '^(docs/design-style-baseline\.json|scripts/controller-db-baseline\.json)$'; then
  node scripts/check-ratchet-baseline-touch.mjs --base "$base" --branch "$branch" >"$log" 2>&1 || bad ratchet-baselines
fi
if touched '^(frontend/src/|frontend/eslint-unused-baseline\.json$|frontend/eslint\.config\.js$)' && [ -d frontend/node_modules ]; then
  node scripts/check-eslint-unused-baseline.mjs >"$log" 2>&1 || bad eslint-unused-baseline
fi
# A PHP file that does not parse only fails in CI minutes later (2026-12-11: a test file missing its class line passed here).
if touched '\.php$' && command -v php >/dev/null; then
  # A read loop, not `| xargs php -l`: the guard refuses php fed from a pipe and would block every push.
  : >"$log"; lint=0
  while IFS= read -r f; do php -l "$f" >/dev/null 2>>"$log" || lint=1; done < <(git diff --name-only --diff-filter=d "$base"..HEAD -- '*.php')
  [ "$lint" = 0 ] || bad php-lint
fi
# 2026-12-13 measure: an undeclared write route was the test that failed on the most branches (7 in two weeks).
# A route only in + or only in - is new or gone; the same route on both sides is an edit and needs no new line.
if touched '^backend/routes/' && ! touched '/write_route_inverses\.txt$'; then
  git diff -U0 "$base"..HEAD -- backend/routes | grep -oE "^[+-].*(Route::|->)(post|put|patch|delete)\('[^']+'" \
    | sed -E "s/^([+-]).*(Route::|->)(post|put|patch|delete)/\1\3/" | sort -k1.2 | uniq -u -s1 >"$log"
  [ ! -s "$log" ] || bad 'write-routes (add or remove the line in backend/tests/Fixtures/write_route_inverses.txt)'
fi
# Hidden zero-width / bidi / tag characters in agent instruction files (presubmit CHECK 0f).
python3 scripts/check-instruction-hidden-chars.py >"$log" 2>&1 || bad hidden-chars
# Presubmit checks that read the PR body (0b, 0d, 0e, 4A, 4B), before the PR exists. CI reads the PR body; here
# commit messages count too, so the first push can pass. Put the same lines in the PR body when you open it.
# 2026-12-11 measure: these five were 81 of the 163 branches that failed CI at least once in two weeks.
git log --format=%B "$base"..HEAD >"$said"
gh pr view --json body --jq .body >"$body" 2>/dev/null || :
cat "$body" >>"$said"
bash scripts/presubmit-local-declaration.sh "$said" >"$log" 2>&1 \
  || bad 'pr-declaration (put the Risk-Class and Autonomy-Tier lines above in a commit message now, and in the PR body)'
python3 scripts/check-recent-work-revert.py --base origin/main --head HEAD --body-file "$said" >"$log" 2>&1 \
  || bad 'rewrites (add the Rewrites line to a commit message now, and to the PR body)'
python3 scripts/check-test-weakening.py --base origin/main --head HEAD --body-file "$said" >"$log" 2>&1 \
  || bad 'test-weakening (fix the code, or add a Test-Weakening: <reason> line to a commit message and the PR body)'
# Exactly one Release-Impact value is allowed: the PR body wins once it exists (CI reads only the body).
[ -s "$body" ] || git log --format=%B "$base"..HEAD >"$body"
node scripts/check-production-release-classification.mjs --base origin/main --head HEAD --body-file "$body" >"$log" 2>&1 \
  || bad 'release-impact (add a Release-Impact: user-visible, internal or no-user-facing-note line to a commit message and the PR body)'
node scripts/check-release-notes-coverage.mjs --base origin/main --head HEAD >"$log" 2>&1 \
  || bad 'release-notes (docs/changes marker + docs/staff-updates entry)'

[ "$fail" = 0 ] || { echo "agent-prepush: fix the FAIL lines above, commit, push again."; exit 1; }
echo "agent-prepush: OK"
