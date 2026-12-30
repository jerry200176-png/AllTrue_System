#!/usr/bin/env bash
# ABOUTME: Runs review-evidence.mjs for real on a GitHub runner: builds the sandbox image, then expects `pass` for a
# ABOUTME: change that touches known-good tests, `fail` once a failing test is added, and no container or copy left.
# Called by review-evidence-selftest.yml on pull requests that change the sandbox. No secret is used or needed.
# The three backend files are the ones that failed in a sandbox unlike CI's (ICU, per-worker database, JPEG); the
# first frontend file needs the generated release-note modules (the sync step).
set -euo pipefail

repo="$(git rev-parse --show-toplevel)"
work="$(mktemp -d "${RUNNER_TEMP:-/tmp}/evidence-selftest-XXXXXX")"
trap 'rm -rf "$work"' EXIT
mkdir "$work/tmp"
git clone -q "$repo" "$work/pr"
cd "$work/pr"
git config user.name selftest
git config user.email selftest@example.invalid
git checkout -q --detach HEAD
# The change under test starts here: everything after this commit is "the PR".
git update-ref refs/remotes/origin/main HEAD

run_evidence() { # $1 = run id; prints the result
  local out="$work/out-$1.txt"
  RUNNER_TEMP="$work/tmp" GITHUB_OUTPUT="$out" GITHUB_RUN_ID="$1" HEAD_SHA="$(git rev-parse HEAD)" PR_DIR="$work/pr" DEFAULT_BRANCH=main \
    node "$repo/.github/scripts/review-evidence.mjs" >&2
  sed -n 's/^result=//p' "$out"
  sed -n 's/^line=//p' "$out" >&2
}
expect() { # $1 = what, $2 = wanted, $3 = got
  if [ "$2" != "$3" ]; then echo "::error::review-evidence self-test: $1: expected $2, got $3"; exit 1; fi
  echo "ok: $1 -> $3"
}

for f in scripts/tests/pr-overlap.test.mjs backend/tests/Unit/BugSafetyScreenTest.php \
  backend/tests/Feature/ExistingCourseCreditAllocationStorageTest.php backend/tests/Feature/SwipePhotoTest.php \
  frontend/src/components/__tests__/KeptPageCampus.test.js frontend/src/composables/__tests__/supabaseMutationContract.test.js; do
  [ -f "$f" ] || { echo "::error::review-evidence self-test: $f is gone; pick another known-good test in $0"; exit 1; }
  printf '\n// review-evidence self-test\n' >> "$f"
done
printf '\n// review-evidence self-test\n' >> backend/app/Models/User.php
git commit -qam "self-test: touch known-good tests"
expect "known-good control-plane and backend tests" pass "$(run_evidence 1)"

mkdir -p backend/tests/Unit
cat > backend/tests/Unit/ReviewEvidenceSelftestRedTest.php <<'PHP'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReviewEvidenceSelftestRedTest extends TestCase
{
    public function test_this_fails_on_purpose(): void
    {
        $this->assertSame(1, 2);
    }
}
PHP
git add -A
git commit -qm "self-test: add a failing backend test"
expect "a failing backend test" fail "$(run_evidence 2)"

git rm -q backend/tests/Unit/ReviewEvidenceSelftestRedTest.php
printf '\n// no test here\n' > scripts/tests/review-evidence-selftest-empty.test.mjs
git add -A
git commit -qm "self-test: add a test file that checks nothing"
expect "a test file that checks nothing" unverified "$(run_evidence 3)"

left="$(docker ps -a --format '{{.Names}}' | grep -c '^review-evidence-' || true)"
expect "containers left behind" 0 "$left"
expect "temporary directories left behind" 0 "$(find "$work/tmp" -mindepth 1 -maxdepth 1 | wc -l | tr -d ' ')"
echo "review-evidence self-test: all good"
