#!/usr/bin/env bash
# ABOUTME: Runs review-evidence.mjs for real on a GitHub runner: builds the sandbox image, then walks one made-up change
# ABOUTME: through pass (tests fail without the fix), fail, and the unverified cases, and checks nothing is left behind.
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
expect_line() { # $1 = run id, $2 = text the evidence line of that run must contain
  if ! grep -qF -- "$2" "$work/out-$1.txt"; then echo "::error::review-evidence self-test: run $1: the evidence line lacks: $2"; exit 1; fi
  echo "ok: run $1 says: $2"
}

# 1. A fix with tests that need it, in all four suites, next to known-good tests that do not.
for f in scripts/tests/pr-overlap.test.mjs backend/tests/Unit/BugSafetyScreenTest.php \
  backend/tests/Feature/ExistingCourseCreditAllocationStorageTest.php backend/tests/Feature/SwipePhotoTest.php \
  frontend/src/components/__tests__/KeptPageCampus.test.js frontend/src/composables/__tests__/supabaseMutationContract.test.js; do
  [ -f "$f" ] || { echo "::error::review-evidence self-test: $f is gone; pick another known-good test in $0"; exit 1; }
  printf '\n// review-evidence self-test\n' >> "$f"
done
py_known=scripts/tests/test_deploy_activation_state.py
[ -f "$py_known" ] || { echo "::error::review-evidence self-test: $py_known is gone; pick another known-good test in $0"; exit 1; }
printf '\n# review-evidence self-test\n' >> "$py_known"
cat > scripts/review_evidence_selftest_lib.py <<'PY'
ANSWER = 42
PY
cat > scripts/tests/test_review_evidence_selftest.py <<'PY'
import importlib.util
import pathlib
import unittest

LIB = pathlib.Path(__file__).resolve().parents[1] / "review_evidence_selftest_lib.py"


class ReviewEvidenceSelftest(unittest.TestCase):
    def test_the_fix_is_there(self):
        spec = importlib.util.spec_from_file_location("review_evidence_selftest_lib", LIB)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        self.assertEqual(module.ANSWER, 42)
PY
cat > scripts/review-evidence-selftest-lib.mjs <<'JS'
export const answer = () => 42;
JS
cat > scripts/tests/review-evidence-selftest.test.mjs <<'JS'
import test from 'node:test';
import assert from 'node:assert/strict';
import { answer } from '../review-evidence-selftest-lib.mjs';

test('the fix is there', () => assert.equal(answer(), 42));
JS
cat > backend/app/Support/ReviewEvidenceSelftest.php <<'PHP'
<?php

namespace App\Support;

class ReviewEvidenceSelftest
{
    public static function answer(): int
    {
        return 42;
    }
}
PHP
cat > backend/tests/Unit/ReviewEvidenceSelftestTest.php <<'PHP'
<?php

namespace Tests\Unit;

use App\Support\ReviewEvidenceSelftest;
use PHPUnit\Framework\TestCase;

class ReviewEvidenceSelftestTest extends TestCase
{
    public function test_the_fix_is_there(): void
    {
        $this->assertSame(42, ReviewEvidenceSelftest::answer());
    }
}
PHP
cat > frontend/src/composables/reviewEvidenceSelftest.js <<'JS'
export const answer = () => 42;
JS
cat > frontend/src/composables/__tests__/reviewEvidenceSelftest.test.js <<'JS'
import { expect, it } from 'vitest';
import { answer } from '../reviewEvidenceSelftest.js';

it('the fix is there', () => { expect(answer()).toBe(42); });
JS
git add -A
git commit -qm "self-test: a fix and tests that need it"
expect "a fix with tests that need it" pass "$(run_evidence 1)"
expect_line 1 "revert-to-red=red (node --test red, phpunit red, vitest red, python unittest red)"

# 2. The same, plus a test that fails on the head.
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
expect_line 2 "revert-to-red=not-run"

# 3. The fix stays, but no test needs it any more: taking it out leaves everything green.
git rm -q backend/tests/Unit/ReviewEvidenceSelftestRedTest.php
cat > scripts/tests/review-evidence-selftest.test.mjs <<'JS'
import test from 'node:test';
import assert from 'node:assert/strict';

test('passes with or without the fix', () => assert.equal(1 + 1, 2));
JS
cat > backend/tests/Unit/ReviewEvidenceSelftestTest.php <<'PHP'
<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ReviewEvidenceSelftestTest extends TestCase
{
    public function test_passes_with_or_without_the_fix(): void
    {
        $this->assertSame(2, 1 + 1);
    }
}
PHP
cat > frontend/src/composables/__tests__/reviewEvidenceSelftest.test.js <<'JS'
import { expect, it } from 'vitest';

it('passes with or without the fix', () => { expect(1 + 1).toBe(2); });
JS
cat > scripts/tests/test_review_evidence_selftest.py <<'PY'
import unittest


class ReviewEvidenceSelftest(unittest.TestCase):
    def test_passes_with_or_without_the_fix(self):
        self.assertEqual(1 + 1, 2)
PY
git add -A
git commit -qm "self-test: tests that do not need the fix"
expect "tests that pass without the fix" unverified "$(run_evidence 3)"
expect_line 3 "reason=revert-stayed-green"

# 4. Test files that check nothing: node, vitest (which would otherwise count as a failure) and Python.
printf '\n// no test here\n' > scripts/tests/review-evidence-selftest-empty.test.mjs
printf '// no test here\n' > frontend/src/composables/__tests__/reviewEvidenceSelftestEmpty.test.js
printf '# no test here\n' > scripts/tests/test_review_evidence_selftest_empty.py
git add -A
git commit -qm "self-test: add a test file that checks nothing"
expect "a test file that checks nothing" unverified "$(run_evidence 4)"
expect_line 4 "reason=no-tests-ran"

left="$(docker ps -a --format '{{.Names}}' | grep -c '^review-evidence-' || true)"
expect "containers left behind" 0 "$left"
expect "temporary directories left behind" 0 "$(find "$work/tmp" -mindepth 1 -maxdepth 1 | wc -l | tr -d ' ')"
echo "review-evidence self-test: all good"
