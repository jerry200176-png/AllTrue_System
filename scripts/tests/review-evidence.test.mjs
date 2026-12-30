// ABOUTME: Tests for the isolated test evidence behind an R3/T3 Claude App review (#6872): what is run, how it is judged,
// ABOUTME: how the result is bound to the review comment, the verdict job and the review gate, and the workflow contract.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { MAX_TEST_FILES, MYSQL_IMAGE, PYTHON_RUNNER, PYTHON_UNRUNNABLE, SANDBOX_DOCKERFILE, SANDBOX_IMAGE, autoloadArgs, buildArgs, classify, composerArgs, dockerRun, evidenceLine, fixFiles, gatherEvidence, grantArgs, judge, judgePhpunit, judgePython, judgeVitest, mysqlArgs, npmArgs, parseChanges, phpunitArgs, phpunitConfig, placeFile, planEvidence, pythonArgs, readPhpunit, readTap, readVitest, removeArgs, revertArgs, runSuite, safeLog, sandboxArgs, syncArgs, vitestArgs } from '../../.github/scripts/review-evidence.mjs';
import { CLAUDE_APP, CLAUDE_EVIDENCE_JOB, CLAUDE_LOGIN, CLAUDE_REVIEW_JOB, CLAUDE_REVIEW_WORKFLOW, CODEX_LOGIN, bindRuns, claudeRunMarker, claudeRunTitle, evidenceRunOk, gateMarker, reviewGate, reviewMarker } from '../../.github/scripts/review-gate.mjs';
import { decideReview, verifyOutcome } from '../../.github/scripts/claude-review.mjs';

const H = 'a'.repeat(40);
const RUN = 4242;
const OWNER = 'jerry200176-png';
const REPO_NAME = 'o/r';
const T0 = '2026-12-24T01:00:00Z';
const ch = (path, status = 'M') => ({ status, path });
const RED = { state: 'red', suites: [{ kind: 'node', state: 'red' }] };

// --- what counts as a test, a fix, a document or a file that decides how tests run ---
test('evidence: classify sorts changed paths by what they are, by path alone', () => {
  const kinds = {
    'scripts/tests/land-queue.test.mjs': 'test:node', 'scripts/ci/gov.test.mjs': 'test:node', '.github/scripts/x.test.mjs': 'test:node',
    'backend/tests/Feature/BillingTest.php': 'test:phpunit', 'backend/tests/Unit/Billing/MoneyTest.php': 'test:phpunit',
    'backend/tests/TestCase.php': 'test:support', 'backend/tests/Feature/Support/Helper.php': 'test:support', 'backend/tests/Support/cancelled-lesson-worker.php': 'test:support',
    'backend/tests/Acceptance/SeedTest.php': 'test:other', 'backend/tests/Feature/a b/XTest.php': 'test:other', 'backend/tests/Feature/X-Test.php': 'test:other', // named as tests, but not run here
    'backend/tests/Support/fixture.json': 'test:other', 'backend/tests/Feature/snapshot.sql': 'test:other',
    'frontend/src/components/__tests__/A.test.js': 'test:vitest', 'frontend/src/components/course-management/__tests__/B.test.js': 'test:vitest',
    'frontend/src/composables/calendar/__tests__/useX.openEdit.test.js': 'test:vitest', 'frontend/src/components/__tests__/sub/C.test.js': 'test:vitest',
    'frontend/src/lib/roleCapabilities.test.js': 'test:other', 'frontend/src/components/A.test.js': 'test:other', 'frontend/src/components/__tests__/A.spec.js': 'test:other',
    'frontend/src/components/__tests__/a b.test.js': 'test:other', 'frontend/src/views/__tests__/A.test.js': 'test:other', 'frontend/src/components/__tests__/A.test.ts': 'test:other',
    'frontend/src/a.spec.js': 'test:other',
    'frontend/src/a.test.ts': 'test:other', 'frontend/e2e/login.spec.js': 'test:other', 'frontend/e2e-fullstack/origins.js': 'test:other',
    'scripts/tests/test_x.py': 'test:python', 'scripts/tests/y.test.sh': 'test:other', 'scripts/tests/odd name.test.mjs': 'test:other',
    'scripts/tests/a$(id).test.mjs': 'test:other', 'tools/z.test.mjs': 'test:other',
    'package.json': 'harness', 'package-lock.json': 'harness', '.npmrc': 'harness', '.node-version': 'harness', '.nvmrc': 'harness',
    'backend/phpunit.xml': 'harness', 'backend/composer.json': 'harness', 'backend/composer.lock': 'harness', 'backend/tests/bootstrap.php': 'harness', 'backend/.env.example': 'harness',
    'frontend/package.json': 'harness', 'frontend/package-lock.json': 'harness', 'frontend/vitest.config.js': 'harness', 'frontend/.npmrc': 'harness',
    'docs/sop/MERGE_SOP.md': 'doc', 'README.md': 'doc', 'docs/changes/x.yml': 'doc', 'backend/README.md': 'doc',
    '.github/scripts/review-gate.mjs': 'fix', '.github/workflows/ci.yml': 'fix', 'backend/app/Models/User.php': 'fix', 'frontend/vite.config.js': 'fix',
    'scripts/governance/pr_requires_security.py': 'fix', 'frontend/src/App.vue': 'fix',
  };
  for (const [p, kind] of Object.entries(kinds)) assert.equal(classify(p), kind, p);
});

test('evidence: parseChanges reads git diff --name-status -z and refuses anything else', () => {
  assert.deepEqual(parseChanges('M\0a.mjs\0A\0b c.md\0D\0d\0T\0e\0'), [ch('a.mjs'), ch('b c.md', 'A'), ch('d', 'D'), ch('e', 'T')]);
  for (const bad of ['', 'M\0', 'M\0a\0X', 'M\0ab', 'M\0a\0A\0bc', 'R100\0a\0b\0', 'U\0a\0', 'M\0\0', null, undefined, 7]) assert.equal(parseChanges(bad), null, JSON.stringify(bad));
});

test('evidence: planEvidence runs only the changed node tests and names why anything else cannot be verified', () => {
  const fix = ch('.github/scripts/review-gate.mjs');
  const t1 = ch('scripts/tests/land-queue.test.mjs');
  const t2 = ch('scripts/tests/new.test.mjs', 'A');
  assert.deepEqual(planEvidence([fix, t1, t2, ch('docs/x.md')]), { result: 'run', files: [t1.path, t2.path] });
  assert.deepEqual(planEvidence([t2, t1, t1]), { result: 'run', files: [t1.path, t2.path] }); // sorted, deduplicated; a test-only PR still runs
  assert.deepEqual(planEvidence([fix, ch('scripts/tests/typed.test.mjs', 'T')]), { result: 'run', files: ['scripts/tests/typed.test.mjs'] });
  const no = (changes, reason) => assert.deepEqual(planEvidence(changes), { result: 'unverified', reason }, reason);
  no([ch('docs/x.md'), ch('README.md', 'A')], 'docs-only');
  no([fix], 'no-test-changed');
  no([fix, ch('docs/x.md')], 'no-test-changed');
  no([fix, ch('scripts/tests/gone.test.mjs', 'D')], 'no-test-changed'); // a deleted test is nothing to run
  no([ch('scripts/tests/gone.test.mjs', 'D')], 'no-test-changed');
  const php = ch('backend/tests/Feature/BillingTest.php');
  assert.deepEqual(planEvidence([fix, t1, php]), { result: 'run', files: [php.path, t1.path] }); // backend and control-plane tests together
  assert.deepEqual(planEvidence([ch('backend/app/Models/User.php'), php]), { result: 'run', files: [php.path] });
  no([fix, t1, ch('frontend/e2e/login.spec.js')], 'unsupported-tests'); // one test file that cannot be run (Playwright) leaves the whole change unverified
  no([fix, t1, ch('frontend/src/lib/roleCapabilities.test.js')], 'unsupported-tests'); // frontend tests outside __tests__ are not run yet
  const vt = ch('frontend/src/components/__tests__/A.test.js', 'A');
  assert.deepEqual(planEvidence([ch('frontend/src/components/A.vue'), vt]), { result: 'run', files: [vt.path] });
  assert.deepEqual(planEvidence([fix, t1, php, vt]), { result: 'run', files: [php.path, vt.path, t1.path] });
  for (const h of ['frontend/package.json', 'frontend/package-lock.json', 'frontend/vitest.config.js', 'frontend/.npmrc']) no([fix, vt, ch(h)], 'harness-changed');
  // backend test support files (base classes, fixtures in PHP) are test code: they travel with the PR's version, are
  // not run by themselves and do not make the change unverifiable
  const support = ch('backend/tests/Support/CancelledLessonFixtures.php', 'A');
  assert.deepEqual(planEvidence([fix, php, support, ch('backend/tests/TestCase.php')]), { result: 'run', files: [php.path] });
  no([fix, support], 'no-test-changed'); // nothing runnable changed
  no([support], 'no-test-changed');
  for (const h of ['backend/phpunit.xml', 'backend/composer.lock', 'backend/composer.json', 'backend/tests/bootstrap.php', 'backend/.env.example']) no([fix, php, ch(h)], 'harness-changed');
  no([fix, php, ch('backend/phpunit.xml', 'T')], 'harness-changed'); // also when it only turns into a link
  no([fix, ch('frontend/src/a.spec.js', 'A')], 'unsupported-tests');
  no([fix, t1, ch('package.json')], 'harness-changed');
  no([ch('.npmrc', 'A'), ch('docs/x.md')], 'harness-changed');
  no([fix, t1, ch('package-lock.json', 'D')], 'harness-changed');
  no([fix, ...Array.from({ length: MAX_TEST_FILES + 1 }, (_, i) => ch(`scripts/tests/t${i}.test.mjs`, 'A'))], 'too-many-test-files');
  assert.equal(planEvidence([fix, ...Array.from({ length: MAX_TEST_FILES }, (_, i) => ch(`scripts/tests/t${i}.test.mjs`, 'A'))]).result, 'run');
  for (const bad of [null, undefined, [], 'x', [null], [{ status: 'M' }], [{ path: 'a' }], [ch('a', 'R')], [ch('', 'M')], [ch(7)]]) no(bad, 'unreadable-diff');
});

// --- judging one sandbox run ---
const tap = (o = {}) => { const n = { tests: 3, pass: 3, fail: 0, cancelled: 0, skipped: 0, ...o }; return `TAP version 13\nok 1 - a\n1..${n.tests}\n# tests ${n.tests}\n# suites 0\n# pass ${n.pass}\n# fail ${n.fail}\n# cancelled ${n.cancelled}\n# skipped ${n.skipped}\n# todo 0\n# duration_ms 5\n`; };

test('evidence: readTap takes the final summary and needs every count', () => {
  assert.deepEqual(readTap(tap()), { tests: 3, pass: 3, fail: 0, cancelled: 0, skipped: 0 });
  // a test file printing its own summary earlier cannot replace the runner's final one
  assert.deepEqual(readTap(`# tests 99\n# pass 99\n# fail 0\n# cancelled 0\n# skipped 0\n${tap({ tests: 2, pass: 1, fail: 1 })}`), { tests: 2, pass: 1, fail: 1, cancelled: 0, skipped: 0 });
  for (const bad of ['', 'ok 1', tap().replace(/# fail 0\n/, ''), tap().replace('# tests 3', '# tests x'), tap().replace('# pass 3', '  # pass 3'), null, undefined]) assert.equal(readTap(bad), null, JSON.stringify(bad));
});

test('evidence: judge passes only an exit 0 with at least one passing test and no failure; the exit code decides a failure', () => {
  const j = (o = {}) => judge({ status: 0, stdout: tap(), error: null, ...o });
  assert.deepEqual(j(), { result: 'pass', detail: '3 tests, 3 passed, 0 failed, 0 skipped' });
  assert.deepEqual(j({ status: 1, stdout: tap({ pass: 2, fail: 1 }) }), { result: 'fail', detail: '3 tests, 2 passed, 1 failed, 0 skipped' });
  assert.equal(j({ status: 1 }).result, 'fail'); // exit 1 with a clean-looking summary is still a failure
  const no = (o, reason) => assert.deepEqual(j(o), { result: 'unverified', reason }, reason);
  no({ stdout: tap({ tests: 0, pass: 0 }) }, 'no-tests-ran');
  no({ stdout: tap({ pass: 0, skipped: 3 }) }, 'no-tests-ran'); // everything skipped proves nothing
  // a file without a single test is reported as one passing test named after the file
  const files = ['scripts/tests/a.test.mjs', 'scripts/tests/b.test.mjs'];
  assert.equal(judge({ status: 0, stdout: tap(), error: null }, files).result, 'pass');
  assert.deepEqual(judge({ status: 0, stdout: `ok 2 - scripts/tests/b.test.mjs\n${tap()}`, error: null }, files), { result: 'unverified', reason: 'no-tests-ran' });
  assert.equal(judge({ status: 0, stdout: `ok 2 - scripts/tests/b.test.mjs.bak\n    ok 1 - scripts/tests/b.test.mjs\n${tap()}`, error: null }, files).result, 'pass');
  assert.equal(judge({ status: 0, stdout: tap(), error: null }, null).reason, 'no-tests-ran');
  // also a script of top-level assertions: the runner cannot show that an assertion ran, and the source is not evidence
  assert.equal(judge({ status: 0, stdout: `ok 2 - scripts/tests/b.test.mjs\n${tap()}`, error: null }, files, ['scripts/tests/b.test.mjs']).reason, 'no-tests-ran');
  no({ stdout: tap({ pass: 2, fail: 1 }) }, 'inconsistent-summary');
  no({ stdout: tap({ pass: 2, cancelled: 1 }) }, 'inconsistent-summary');
  no({ stdout: 'ok 1' }, 'no-test-summary');
  no({ status: 1, stdout: '' }, 'no-test-summary');
  for (const status of [2, 125, 126, 127, 137, null, undefined, '0', -1]) no({ status }, 'sandbox-error');
  no({ error: { code: 'ETIMEDOUT' } }, 'sandbox-timeout');
  no({ error: { code: 'ETIMEDOUT' }, status: null }, 'sandbox-timeout');
  no({ error: { code: 'ENOBUFS' } }, 'sandbox-output-too-large');
  no({ error: { code: 'ENOENT' } }, 'sandbox-error');
  no({ error: { signal: 'SIGKILL' }, status: null }, 'sandbox-error');
  assert.deepEqual(judge(null), { result: 'unverified', reason: 'sandbox-error' });
});

// --- the sandbox PR code runs in ---
test('evidence: the sandbox has no network, no capabilities, no host environment and only the throwaway copy mounted', () => {
  const args = sandboxArgs({ dir: '/tmp/copy', name: 'ev-1', files: ['scripts/tests/a.test.mjs', 'scripts/tests/b.test.mjs'], uid: 1001, gid: 118 });
  const flag = (name) => args[args.indexOf(name) + 1];
  assert.deepEqual(args.slice(0, 2), ['run', '--rm']);
  assert.equal(flag('--network'), 'none');
  assert.equal(flag('--cap-drop'), 'ALL');
  assert.equal(flag('--security-opt'), 'no-new-privileges');
  assert.ok(args.includes('--read-only'));
  assert.equal(flag('--user'), '1001:118');
  assert.equal(flag('--name'), 'ev-1');
  assert.equal(flag('--workdir'), '/w');
  assert.deepEqual(args.filter((a, i) => args[i - 1] === '--volume'), ['/tmp/copy:/w']); // the copy and nothing else
  assert.deepEqual(args.filter((a, i) => args[i - 1] === '--env'), ['HOME=/tmp', 'CI=true']); // fixed values only, nothing from the runner
  for (const never of ['--privileged', '--env-file', '--pid', '--ipc', '--network=host', '--cap-add', '--device', '-e', '-v']) assert.ok(!args.includes(never), never);
  assert.doesNotMatch(args.join(' '), /docker\.sock|GITHUB_|ACTIONS_|TOKEN|--net(work)?[ =]host/);
  // the fixed command, then the planned files; the image is pinned to a digest
  const at = args.indexOf(SANDBOX_IMAGE);
  assert.deepEqual(args.slice(at), [SANDBOX_IMAGE, 'node', '--test', '--test-reporter=tap', 'scripts/tests/a.test.mjs', 'scripts/tests/b.test.mjs']);
  assert.equal(SANDBOX_IMAGE, 'review-evidence-sandbox:local'); // built on the runner from the default-branch Dockerfile (pins below)
  for (const bad of [{ dir: 'relative' }, { dir: '/tmp/a:b' }, { files: [] }, { files: ['--flag.test.mjs'] }, { files: ['backend/tests/Feature/XTest.php'] }, { name: 'a b' }, { uid: 'root' }, { gid: undefined }]) {
    assert.throws(() => sandboxArgs({ dir: '/tmp/copy', name: 'ev-1', files: ['scripts/tests/a.test.mjs'], uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  }
});

test('evidence: the evidence line is one plain line naming the run, the exact head and the result', () => {
  const line = evidenceLine({ runId: RUN, head: H, result: 'pass', files: 2, detail: '3 tests, 3 passed, 0 failed, 0 skipped', revert: RED });
  assert.equal(line, `Evidence (isolated run ${RUN}, head ${H}): tests=pass; node --test on 2 changed test file(s): 3 tests, 3 passed, 0 failed, 0 skipped; revert-to-red=red (node --test red)`);
  // a pass exists only with the fix taken out and a suite gone red; a failure never ran the reverse
  for (const revert of [undefined, { state: 'not-run' }, { state: 'green', suites: RED.suites }, { state: 'unverified', suites: RED.suites }, { state: 'red', suites: [] }, { state: 'red' }, { state: 'red', suites: [{ kind: 'node', state: 'green' }] },
    { state: 'red', suites: [{ kind: 'playwright', state: 'red' }] }, { state: 'red', suites: [{ kind: 'node', state: 'maybe' }] }, 'red']) {
    assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'pass', files: 2, detail: '3 tests, 3 passed, 0 failed, 0 skipped', revert }), JSON.stringify(revert));
  }
  assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'fail', files: 1, detail: '3 tests, 2 passed, 1 failed, 0 skipped', revert: RED }));
  assert.equal(evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'revert-stayed-green', files: 1, detail: '3 tests, 3 passed, 0 failed, 0 skipped', revert: { state: 'green', suites: [{ kind: 'node', state: 'green' }, { kind: 'phpunit', state: 'green' }] } }),
    `Evidence (isolated run ${RUN}, head ${H}): tests=unverified; reason=revert-stayed-green; node --test on 1 changed test file(s): 3 tests, 3 passed, 0 failed, 0 skipped; revert-to-red=green (node --test green, phpunit green)`);
  assert.equal(evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'revert-unverified', revert: { state: 'unverified', suites: [{ kind: 'phpunit', state: 'unknown' }] } }),
    `Evidence (isolated run ${RUN}, head ${H}): tests=unverified; reason=revert-unverified; revert-to-red=unverified (phpunit unknown)`);
  assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'x', revert: { state: 'red', suites: RED.suites } })); // red is a pass or nothing
  const greenSuite = [{ kind: 'node', state: 'green' }];
  for (const revert of [{ state: 'maybe', suites: greenSuite }, { state: 'green', suites: [] }, { state: 'green' }, { state: 'unverified', suites: [{ kind: 'node' }] }, { state: 'green', suites: [{ kind: 'x', state: 'green' }] }, null]) {
    assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'x', revert }), JSON.stringify(revert));
  }
  // a failure on the head is never followed by a reverse run
  for (const revert of [{ state: 'green', suites: greenSuite }, { state: 'unverified', suites: [{ kind: 'node', state: 'unknown' }] }]) {
    assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'fail', files: 1, detail: '3 tests, 2 passed, 1 failed, 0 skipped', revert }), JSON.stringify(revert));
  }
  assert.equal(evidenceLine({ runId: RUN, head: H, result: 'fail', files: 1, detail: '3 tests, 2 passed, 1 failed, 0 skipped' }),
    `Evidence (isolated run ${RUN}, head ${H}): tests=fail; node --test on 1 changed test file(s): 3 tests, 2 passed, 1 failed, 0 skipped; revert-to-red=not-run`);
  assert.equal(evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'docs-only' }),
    `Evidence (isolated run ${RUN}, head ${H}): tests=unverified; reason=docs-only; revert-to-red=not-run`);
  for (const l of [line, evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'x' })]) assert.match(l, /^[A-Za-z0-9 ():;=,.-]+$/); // safe inside a quoted shell argument
  // nothing but the three results, and no free text from the PR
  for (const bad of [{ result: 'maybe' }, { result: 'pass', detail: 'x`y' }, { result: 'pass', detail: undefined }, { result: 'unverified', reason: 'a b' }, { result: 'unverified' }, { head: 'abc' }, { runId: 'x' }, { result: 'pass', files: 0 }]) {
    assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'pass', files: 1, detail: '1 tests, 1 passed, 0 failed, 0 skipped', revert: RED, ...bad }), JSON.stringify(bad));
  }
});

test('evidence: test output printed to the job log cannot issue workflow commands', () => {
  const out = safeLog('ok\n::set-output name=result::pass\n  ::error::x\n##[set-output name=result;]pass\n\u001b[31mred\u0007\n' + 'x\n'.repeat(100), 5);
  const lines = out.split('\n');
  assert.equal(lines.length, 5);
  assert.equal(safeLog('\u001b[31mred\u0007 caf\u00e9'), '  | ?[31mred? caf?');
  for (const l of safeLog('::set-output name=result::pass\n ::add-mask::x\n##[group]y\r::warning::z').split('\n')) {
    assert.ok(l.startsWith('  | '), l);
    assert.doesNotMatch(l, /::|##\[|[\r\u001b\u0007]/);
  }
  assert.equal(safeLog(''), '');
  assert.equal(safeLog(null), '');
});

// --- the whole evidence step, against a real git repository and a real `node --test` (run directly: the sandbox
// command itself is covered above; a container is only available on the runner) ---
function repo(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'evidence-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const git = (...a) => execFileSync('git', ['-C', dir, '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', ...a], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  const write = (rel, text) => { fs.mkdirSync(path.dirname(path.join(dir, rel)), { recursive: true }); fs.writeFileSync(path.join(dir, rel), text); };
  git('init', '-q', '-b', 'main');
  write('scripts/lib.mjs', 'export const twice = (n) => n + 1; // wrong on purpose: the change under test fixes it\n');
  write('docs/a.md', 'a\n');
  git('add', '-A'); git('commit', '-qm', 'base');
  git('update-ref', 'refs/remotes/origin/main', 'HEAD');
  git('checkout', '-qb', 'feat/x');
  const commit = (files) => { for (const [rel, text] of Object.entries(files)) write(rel, text); git('add', '-A'); git('commit', '-qm', 'change'); return git('rev-parse', 'HEAD').trim(); };
  // Stand-in for the container: runs the files directly, in a copy when the fix is to be taken out first (the same two
  // commands the sandbox runs: remove what the change added, check out the base version of the rest).
  const direct = (files, kind, revert) => {
    let cwd = dir;
    if (revert) {
      cwd = fs.mkdtempSync(path.join(os.tmpdir(), 'evidence-revert-'));
      t.after(() => fs.rmSync(cwd, { recursive: true, force: true }));
      fs.cpSync(dir, cwd, { recursive: true, verbatimSymlinks: true });
      if (revert.remove.length) execFileSync('rm', ['-f', '--', ...revert.remove], { cwd });
      if (revert.restore.length) execFileSync('git', ['--literal-pathspecs', 'checkout', revert.base, '--', ...revert.restore], { cwd, stdio: 'ignore' });
    }
    try { return { status: 0, stdout: execFileSync(process.execPath, ['--test', '--test-reporter=tap', ...files], { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { PATH: process.env.PATH } }), error: null }; } catch (e) { return { status: e.status, stdout: e.stdout, error: e.status === null ? e : null }; }
  };
  return { git, commit, direct };
}
const passing = "import test from 'node:test';\nimport assert from 'node:assert/strict';\nimport { twice } from '../lib.mjs';\ntest('twice', () => assert.equal(twice(2), 4));\n";

test('evidence: gatherEvidence runs the changed tests of the exact head and reports pass, fail or why it could not tell', (t) => {
  const { git, commit, direct } = repo(t);
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing });
  const run = (o = {}) => gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: direct, ...o });
  const good = run();
  assert.equal(good.result, 'pass');
  assert.equal(good.line, `Evidence (isolated run ${RUN}, head ${head}): tests=pass; node --test on 1 changed test file(s): 1 tests, 1 passed, 0 failed, 0 skipped; revert-to-red=red (node --test red)`);
  // the sandbox gets exactly the planned files
  let seen;
  const reverts = [];
  run({ sandbox: (files, kind, revert) => { seen = files; reverts.push(revert); return direct(files, kind, revert); } });
  assert.deepEqual(seen, ['scripts/tests/lib.test.mjs']);
  // first the head as it is, then the head with the fix taken back to the merge base
  assert.deepEqual(reverts, [undefined, { base: git('merge-base', 'HEAD', 'refs/remotes/origin/main').trim(), restore: ['scripts/lib.mjs'], remove: [] }]);
  // the checkout must be the head the review is for
  const moved = run({ head: 'b'.repeat(40) });
  assert.deepEqual([moved.result, moved.reason], ['unverified', 'head-mismatch']);
  assert.match(moved.line, new RegExp(`head ${'b'.repeat(40)}\\): tests=unverified; reason=head-mismatch`));
  assert.equal(run({ head: 'abc' }).line, '');
  // a result whose line cannot be written is never a pass (the job that marks passing evidence reads the result)
  for (const runId of [NaN, 0, -1, '7', undefined]) assert.deepEqual([run({ runId }).result, run({ runId }).reason, run({ runId }).line], ['unverified', 'evidence-error', ''], String(runId));
  // anything that throws is unverified, never a pass
  assert.equal(run({ sandbox: () => { throw new Error('docker missing'); } }).reason, 'evidence-error');
  assert.equal(run({ git: () => { throw new Error('git broke'); } }).reason, 'evidence-error');
  assert.equal(run({ base: 'nope' }).reason, 'evidence-error');
  assert.equal(run({ sandbox: () => ({ status: 125, stdout: '', error: null }) }).reason, 'sandbox-error');
  let ran = 0;
  const red = commit({ 'scripts/tests/lib.test.mjs': passing.replace('4));', '5));') });
  const failed = gatherEvidence({ head: red, runId: RUN, base: 'main', git, sandbox: direct });
  assert.equal(failed.result, 'fail');
  assert.match(failed.line, /tests=fail; node --test on 1 changed test file\(s\): 1 tests, 0 passed, 1 failed/);
  const empty = commit({ 'scripts/tests/lib.test.mjs': '// no tests; an assertion only in comments:\n// assert.equal(1, 2);\n/* assert(false) */\n' });
  assert.equal(gatherEvidence({ head: empty, runId: RUN, base: 'main', git, sandbox: direct }).reason, 'no-tests-ran');
  // a script of top-level assertions has no test() call: a green exit shows no executed assertion, so it is unverified;
  // a red exit is still a failure
  const topLevel = "import assert from 'node:assert/strict';\nimport { twice } from '../lib.mjs';\nassert.equal(twice(2), 4);\n";
  const asScript = commit({ 'scripts/tests/lib.test.mjs': topLevel });
  assert.equal(gatherEvidence({ head: asScript, runId: RUN, base: 'main', git, sandbox: direct }).reason, 'no-tests-ran');
  const redScript = commit({ 'scripts/tests/lib.test.mjs': topLevel.replace(', 4)', ', 5)') });
  assert.equal(gatherEvidence({ head: redScript, runId: RUN, base: 'main', git, sandbox: direct }).result, 'fail');
  const docs = commit({ 'scripts/tests/lib.test.mjs': passing, 'package.json': '{"type":"module"}\n' });
  const harness = gatherEvidence({ head: docs, runId: RUN, base: 'main', git, sandbox: (f, k, r) => { ran++; return direct(f, k, r); } });
  assert.deepEqual([harness.result, harness.reason, ran], ['unverified', 'harness-changed', 0]); // nothing from the PR ran
});

test('evidence: a PR that changes no test is unverified without starting the sandbox', (t) => {
  const { git, commit } = repo(t);
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n' });
  const never = () => { throw new Error('must not run'); };
  assert.equal(gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: never }).reason, 'no-test-changed');
  const docs = commit({ 'scripts/lib.mjs': 'export const twice = (n) => n + 1; // wrong on purpose: the change under test fixes it\n', 'docs/a.md': 'b\n' }); // the source is back as it was
  assert.equal(gatherEvidence({ head: docs, runId: RUN, base: 'main', git, sandbox: never }).reason, 'docs-only');
});

// --- the review gate: an R3/T3 Claude App pass counts only with the evidence job of the cited run ---
const bot = (body, o = {}) => ({ user: { login: CLAUDE_LOGIN, type: 'Bot' }, performed_via_github_app: { slug: CLAUDE_APP }, body, unedited: true, reviewRun: true, evidenceRun: true, created_at: T0, updated_at: T0, ...o });
const posted = (body, app, o = {}) => ({ user: { login: OWNER }, body, unedited: true, created_at: T0, updated_at: T0, ...(app ? { performed_via_github_app: { slug: app } } : {}), ...o });
const gate = (comments, scope) => reviewGate(comments, H, OWNER, scope, () => false, null, []);
const second = posted(gateMarker('security-data-reviewer', H), 'chatgpt-codex-connector');
const okRun = (o = {}) => ({ id: RUN, path: CLAUDE_REVIEW_WORKFLOW, event: 'workflow_run', head_branch: 'main', status: 'completed', conclusion: 'success',
  display_title: claudeRunTitle(77, H), repository: { full_name: REPO_NAME }, head_repository: { full_name: REPO_NAME }, ...o });
const job = (name, o = {}) => ({ name, status: 'completed', conclusion: 'success', ...o });
const okJobs = (...evidence) => [job('Decide'), job(CLAUDE_REVIEW_JOB), ...evidence];

test('review gate: an R3/T3 Claude App pass without isolated test evidence is not a review; R0-R2 is unchanged', () => {
  const pass = bot(reviewMarker(H));
  assert.equal(gate([pass, second], 'r3').ok, true);
  for (const evidenceRun of [false, undefined, null, 'true', 1]) {
    const bare = bot(reviewMarker(H), { evidenceRun });
    for (const scope of ['r3', 'R3', undefined, null, 'unknown']) {
      const g = gate([bare, second], scope);
      assert.equal(g.ok, false, `${evidenceRun} ${scope}`);
      assert.match(g.why, /Claude App pass on aaaaaaa has no isolated test evidence/);
    }
    assert.deepEqual(gate([bare], 'lower'), { ok: true, via: 'claude-review' }, String(evidenceRun)); // R0-R2: no evidence needed
  }
  // since #6873 one Claude App pass can be an R3/T3 PR's only review: exactly then the evidence is what stands behind it
  assert.deepEqual(gate([pass], 'r3'), { ok: true, via: 'claude-review' });
  for (const evidenceRun of [false, undefined, 'true']) assert.equal(gate([bot(reviewMarker(H), { evidenceRun })], 'r3').ok, false, String(evidenceRun));
  // the run binding and the fail veto still apply
  // with #6873 merged, a valid Claude App pass with isolated test evidence satisfies R3 on its own,
  // while missing evidence, missing run binding, and any fail veto still block
  assert.deepEqual(gate([pass], 'r3'), { ok: true, via: 'claude-review' });
  assert.equal(gate([bot(reviewMarker(H), { evidenceRun: false })], 'r3').ok, false);
  assert.match(gate([bot(reviewMarker(H), { evidenceRun: false })], 'r3').why, /Claude App pass on aaaaaaa has no isolated test evidence/);
  assert.equal(gate([bot(reviewMarker(H), { reviewRun: false })], 'r3').ok, false);
  assert.equal(gate([bot(reviewMarker(H), { reviewRun: false }), second], 'r3').ok, false);
  assert.equal(gate([pass, second, bot(`<!-- independent-review:v1 sha=${H} verdict=fail -->`, { evidenceRun: false })], 'r3').ok, false);
  // an unevidenced Claude pass does not block the other lanes, and never fills R3 even alongside a clean Codex review
  const codex = { user: { login: CODEX_LOGIN }, updated_at: '2026-10-21T05:00:00Z', body: `<!-- codex-review-state:v1 ${JSON.stringify({ code_review: { commit_sha: H, has_unresolved_findings: false, status: 'completed' } })} -->` };
  assert.equal(gate([codex, bot(reviewMarker(H), { evidenceRun: false })], 'r3').ok, false);
  assert.deepEqual(gate([codex, bot(reviewMarker(H), { evidenceRun: false }), second], 'r3'), { ok: true, via: 'codex' });
  // Codex clean but no second reviewer: the unevidenced Claude pass does not fill that place, and the reason says so
  assert.equal(gate([codex, bot(reviewMarker(H), { evidenceRun: false })], 'r3').why, 'R3 needs a security-data-reviewer marker on aaaaaaa; the Claude App pass on aaaaaaa has no isolated test evidence (R3/T3 needs it)');
  assert.deepEqual(gate([codex, pass], 'r3'), { ok: true, via: 'codex' });
  assert.equal(gate([codex], 'r3').why, 'R3 needs a security-data-reviewer marker on aaaaaaa');
  assert.deepEqual(gate([bot(reviewMarker(H), { evidenceRun: false }), posted(reviewMarker(H), 'chatgpt-codex-connector')], 'r3'), { ok: true, via: 'independent-review' });
  // the explanation is only for a pass that lacks evidence, not for one that is blocked for another reason
  const findings = { ...codex, body: codex.body.replace('"has_unresolved_findings":false', '"has_unresolved_findings":true') };
  assert.match(gate([findings, pass, second], 'r3').why, /^Codex reported unresolved findings on aaaaaaa$/);
  assert.match(gate([findings, bot(reviewMarker(H), { evidenceRun: false }), second], 'r3').why, /^Codex reported unresolved findings on aaaaaaa; the Claude App pass on aaaaaaa has no isolated test evidence/);
  // an `unverified` marker is neither a pass nor a veto
  const unverified = bot(`<!-- independent-review:v1 sha=${H} verdict=unverified -->`);
  assert.equal(gate([unverified], 'lower').ok, false);
  assert.deepEqual(gate([codex, unverified], 'lower'), { ok: true, via: 'codex' });
  assert.equal(gate(null, 'r3').ok, false);
});

test('review gate: evidenceRunOk needs the evidence job to have succeeded; bindRuns sets it only on a verified run', () => {
  assert.equal(CLAUDE_EVIDENCE_JOB, 'Tests re-run on exact head');
  assert.equal(evidenceRunOk(okJobs(job(CLAUDE_EVIDENCE_JOB))), true);
  assert.equal(evidenceRunOk([...okJobs(job(CLAUDE_EVIDENCE_JOB, { conclusion: 'failure' })), job(CLAUDE_EVIDENCE_JOB)]), true); // a re-run attempt that passed
  for (const jobs of [okJobs(), okJobs(job(CLAUDE_EVIDENCE_JOB, { conclusion: 'skipped' })), okJobs(job(CLAUDE_EVIDENCE_JOB, { conclusion: 'failure' })), okJobs(job(CLAUDE_EVIDENCE_JOB, { conclusion: 'cancelled' })),
    okJobs(job(CLAUDE_EVIDENCE_JOB, { status: 'in_progress', conclusion: null })), okJobs(job(CLAUDE_EVIDENCE_JOB, { status: 'in_progress' })), okJobs(job('Run changed tests in isolation')), okJobs(job(`${CLAUDE_EVIDENCE_JOB} `)), [null], null, undefined, 'x']) {
    assert.equal(evidenceRunOk(jobs), false, JSON.stringify(jobs));
  }
  const body = `ok\n${reviewMarker(H)}\n${claudeRunMarker(RUN)}`;
  const raw = (o = {}) => { const c = bot(body, o); delete c.reviewRun; delete c.evidenceRun; return c; };
  const bound = (run, jobs, c = raw()) => bindRuns([c], 77, H, REPO_NAME, () => ({ run, jobs })).map((x) => [x.reviewRun, x.evidenceRun])[0];
  assert.deepEqual(bound(okRun(), okJobs(job(CLAUDE_EVIDENCE_JOB))), [true, true]);
  assert.deepEqual(bound(okRun(), okJobs()), [true, false]);
  assert.deepEqual(bound(okRun(), okJobs(job(CLAUDE_EVIDENCE_JOB, { conclusion: 'skipped' }))), [true, false]);
  // evidence in a run that is not a verified review of this PR and head counts for nothing
  assert.deepEqual(bound(okRun({ conclusion: 'failure' }), okJobs(job(CLAUDE_EVIDENCE_JOB))), [false, false]);
  assert.deepEqual(bound(okRun({ display_title: claudeRunTitle(77, 'b'.repeat(40)) }), okJobs(job(CLAUDE_EVIDENCE_JOB))), [false, false]);
  assert.deepEqual(bound(okRun(), [job('Decide'), job(CLAUDE_EVIDENCE_JOB)]), [false, false]);
  // nothing a comment carries in can pre-set the flag, and only the Claude App identity is looked up
  assert.deepEqual(bound(okRun(), okJobs(), raw({ evidenceRun: true })), [true, false]);
  assert.deepEqual(bindRuns([{ ...posted(body, 'meta-muse-ai'), evidenceRun: true }], 77, H, REPO_NAME, () => ({ run: okRun(), jobs: okJobs(job(CLAUDE_EVIDENCE_JOB)) }))[0].evidenceRun, false);
  assert.deepEqual(bindRuns([raw()], 77, H, REPO_NAME, () => { throw new Error('api down'); }).map((x) => [x.reviewRun, x.evidenceRun]), [[false, false]]);
  // end to end: bound comments through the gate
  const through = (jobs, scope) => gate([...bindRuns([raw()], 77, H, REPO_NAME, () => ({ run: okRun(), jobs })), second], scope).ok;
  assert.equal(through(okJobs(job(CLAUDE_EVIDENCE_JOB)), 'r3'), true);
  assert.equal(through(okJobs(), 'r3'), false);
  assert.equal(through(okJobs(), 'lower'), true);
});

// --- claude-review.mjs: decide and verify ---
test('claude review: decide reports the risk scope and re-reviews an R3/T3 head whose pass has no evidence', () => {
  const pr = { state: 'open', draft: false, base: { ref: 'main' }, head: { sha: H, repo: { full_name: REPO_NAME } } };
  const d = (o = {}) => decideReview({ pr, head: H, repo: REPO_NAME, states: { A: 'pass' }, comments: [], scope: 'lower', ...o });
  assert.equal(d().scope, 'lower');
  for (const scope of ['r3', 'R3', undefined, null, '', 'lower ']) assert.equal(d({ scope }).scope, 'r3', String(scope)); // anything but exactly `lower` is R3
  assert.equal(d({ pr: null, scope: 'lower' }).scope, 'lower');
  for (const scope of ['r3', undefined, 'x']) assert.equal(d({ pr: null, scope }).scope, 'r3', String(scope)); // also when the review is skipped
  const pass = (o) => bot(reviewMarker(H), o);
  assert.equal(d({ comments: [pass()] }).run, false);
  assert.equal(d({ comments: [pass({ evidenceRun: false })] }).run, false); // R0-R2: a verified pass settles the head
  assert.match(d({ comments: [pass()], scope: 'r3' }).why, /verified pass/);
  for (const evidenceRun of [false, undefined, 'true']) assert.equal(d({ comments: [pass({ evidenceRun })], scope: 'r3' }).run, true, String(evidenceRun));
  assert.equal(d({ comments: [pass({ evidenceRun: true, reviewRun: false })], scope: 'r3' }).run, true);
  // an `unverified` verdict settles the head like a fail does: the same head is not reviewed again and again
  const unverified = bot(`<!-- independent-review:v1 sha=${H} verdict=unverified -->`, { reviewRun: false, evidenceRun: false });
  for (const scope of ['lower', 'r3']) assert.match(d({ comments: [unverified], scope }).why, /already reviewed.*unverified/);
  assert.equal(d({ comments: [bot(`<!-- independent-review:v1 sha=${'b'.repeat(40)} verdict=unverified -->`)], scope: 'r3' }).run, true);
  assert.equal(d({ comments: [posted(`<!-- independent-review:v1 sha=${H} verdict=unverified -->`, 'meta-muse-ai')], scope: 'r3' }).run, true);
});

test('claude review: verify binds the evidence line into the comment and refuses an R3/T3 pass without passing evidence', () => {
  const pr = { head: { sha: H } };
  const line = evidenceLine({ runId: RUN, head: H, result: 'pass', files: 1, detail: '3 tests, 3 passed, 0 failed, 0 skipped', revert: RED });
  const body = (verdict = 'pass', extra = line) => `Re-ran: ${extra}\n<!-- independent-review:v1 sha=${H} verdict=${verdict} -->\n${claudeRunMarker(RUN)}`;
  const v = (o = {}) => verifyOutcome({ structured: JSON.stringify({ verdict: 'pass', summary: 's' }), comments: [bot(body())], pr, head: H, runId: RUN, scope: 'r3', evidence: { result: 'pass', line }, ...o });
  assert.deepEqual(v(), { ok: true, why: 'pass' });
  const no = (o, re) => { const r = v(o); assert.equal(r.ok, false, JSON.stringify(o)); assert.match(r.why, re); };
  // the comment must carry the line unchanged
  no({ comments: [bot(body('pass', 'gh pr checks'))] }, /evidence line/);
  no({ comments: [bot(body('pass', line.replace('tests=pass', 'tests=PASS')))] }, /evidence line/);
  no({ comments: [bot(body()), bot(body('pass', 'gh pr checks'))] }, /evidence line/);
  // R3/T3: no pass unless the isolated run passed
  const bad = (result, reason) => ({ result, line: evidenceLine({ runId: RUN, head: H, result, files: 1, detail: '3 tests, 2 passed, 1 failed, 0 skipped', reason }) });
  for (const evidence of [bad('fail'), bad('unverified', 'docs-only'), { result: '', line: '' }, { result: undefined, line: undefined }, undefined, null, { result: 'PASS', line }, { result: 'pass', line: '' }, { result: 'pass', line: line.replace(H, 'b'.repeat(40)) },
    { result: 'pass', line: line.replace('revert-to-red=red (', 'revert-to-red=green (') }, { result: 'pass', line: line.replace(/; revert-to-red=.*$/, '; revert-to-red=not-run') }, { result: 'pass', line: line.replace('; revert-to-red=red (node --test red)', '') }]) {
    for (const scope of ['r3', undefined, 'unknown']) no({ scope, evidence, comments: [bot(body('pass', evidence?.line || 'x'))] }, /without passing isolated test evidence/);
  }
  // ...while a fail or an unverified verdict is still recorded as what it is
  const says = (verdict, evidence) => v({ structured: JSON.stringify({ verdict, summary: 's' }), evidence, comments: [bot(body(verdict, evidence.line))] });
  assert.match(says('fail', bad('fail')).why, /verdict: fail/);
  assert.match(says('unverified', bad('unverified', 'no-test-changed')).why, /verdict: unverified/);
  assert.equal(says('unverified', bad('unverified', 'no-test-changed')).ok, false);
  no({ structured: JSON.stringify({ verdict: 'unverified', summary: 's' }) }, /does not match/); // says unverified, posted pass
  no({ comments: [bot(`${body()}\n<!-- independent-review:v1 sha=${H} verdict=unverified -->`)] }, /does not match/);
  // R0-R2: unchanged, no evidence job ran and none is asked for
  assert.deepEqual(v({ scope: 'lower', evidence: { result: '', line: '' }, comments: [bot(body('pass', 'gh pr checks'))] }), { ok: true, why: 'pass' });
  assert.deepEqual(v({ scope: 'lower', evidence: undefined, comments: [bot(body('pass', 'gh pr checks'))] }), { ok: true, why: 'pass' });
});

// --- the workflow contract ---
test('claude review workflow: PR code runs only in the evidence job, which has no secret, no write scope and no id-token', () => {
  const wf = fs.readFileSync(new URL(`../../${CLAUDE_REVIEW_WORKFLOW}`, import.meta.url), 'utf8');
  const jobOf = (id) => wf.split(`\n  ${id}:\n`)[1]?.split(/\n  [a-z_]+:\n/)[0];
  assert.deepEqual(wf.match(/^  [a-z_]+:$/gm).filter((l) => !['  workflow_run:', '  workflow_dispatch:', '  contents:'].includes(l)), ['  decide:', '  evidence:', '  evidence_ok:', '  review:', '  verdict:']);
  const ev = jobOf('evidence');
  assert.match(ev, /    needs: decide\n    if: \$\{\{ needs\.decide\.outputs\.run == 'true' && needs\.decide\.outputs\.scope != 'lower' \}\}\n/);
  assert.match(ev, /\n    permissions:\n      contents: read\n    outputs:\n/); // the only scope: read access to a public repository
  assert.doesNotMatch(ev, /secrets\.|id-token|: write|github\.token|GH_TOKEN|GITHUB_TOKEN|claude-code-action|environment:/);
  // two checkouts: the trusted scripts from the default branch, and the PR head as data in its own directory
  assert.equal(ev.match(/uses: actions\/checkout@[0-9a-f]{40}/g)?.length, 2);
  assert.equal(ev.match(/persist-credentials: false/g)?.length, 2);
  assert.match(ev, /ref: \$\{\{ github\.event\.repository\.default_branch \}\}\n          path: trusted\n/);
  assert.match(ev, /ref: \$\{\{ env\.HEAD_SHA \}\}\n          path: pr\n/);
  assert.doesNotMatch(ev, /submodules|lfs:/);
  // only the default-branch script is executed on the runner, and nothing else is
  assert.deepEqual(ev.match(/^        run: .*$/gm), ['        run: node trusted/.github/scripts/review-evidence.mjs']);
  assert.doesNotMatch(ev, /run: \|/);
  assert.match(ev, /result: \$\{\{ steps\.run\.outputs\.result \}\}\n      line: \$\{\{ steps\.run\.outputs\.line \}\}\n/);
  // the PR head is checked out nowhere else
  for (const id of ['decide', 'evidence_ok', 'review', 'verdict']) assert.doesNotMatch(jobOf(id), /HEAD_SHA \}\}\n          path|path: pr|review-evidence\.mjs/, id);
  assert.equal(wf.match(/path: pr\n/g)?.length, 1);
  // the job the gate reads: runs only for a passing result, runs nothing from anywhere
  const okJob = jobOf('evidence_ok');
  assert.ok(okJob.startsWith(`    name: ${CLAUDE_EVIDENCE_JOB}\n    needs: evidence\n    if: \${{ needs.evidence.outputs.result == 'pass' }}\n`));
  assert.match(okJob, /\n    permissions: \{\}\n/);
  assert.doesNotMatch(okJob, /uses:|secrets\.|\$\{\{ needs\.evidence\.outputs\.line/);
  assert.equal(wf.match(new RegExp(`name: ${CLAUDE_EVIDENCE_JOB}\n`, 'g')).length, 1);
  // the reviewer and the verdict job get the trusted result, not anything the PR wrote
  assert.match(jobOf('review'), /    needs: \[decide, evidence\]\n    if: \$\{\{ !cancelled\(\) && needs\.decide\.outputs\.run == 'true' \}\}\n/);
  assert.ok(jobOf('review').includes("${{ needs.evidence.outputs.line || 'none' }}"));
  assert.ok(jobOf('review').includes('${{ needs.decide.outputs.scope }}'));
  assert.match(jobOf('review'), /"enum":\["pass","fail","unverified"\]/);
  assert.match(jobOf('review'), /Do not run tests, scripts or any code from the PR\./);
  const verdict = jobOf('verdict');
  assert.match(verdict, /    needs: \[decide, evidence, review\]\n    if: \$\{\{ !cancelled\(\) && needs\.decide\.outputs\.run == 'true' && needs\.review\.result == 'success' \}\}\n/);
  assert.match(verdict, /SCOPE: \$\{\{ needs\.decide\.outputs\.scope \}\}\n/);
  assert.match(verdict, /EVIDENCE_RESULT: \$\{\{ needs\.evidence\.outputs\.result \}\}\n/);
  assert.match(verdict, /EVIDENCE_LINE: \$\{\{ needs\.evidence\.outputs\.line \}\}\n/);
  assert.match(jobOf('decide'), /scope: \$\{\{ steps\.decide\.outputs\.scope \}\}\n/);
  // the zizmor exception says what the workflow now does
  const zizmor = fs.readFileSync(new URL('../../.github/zizmor.yml', import.meta.url), 'utf8');
  assert.match(zizmor.split('      - claude-review.yml')[0].split('      - review-gate.yml')[1], /container without network/);
  // this file runs in CI
  assert.match(fs.readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8'), /node --test scripts\/tests\/review-evidence\.test\.mjs/);
});

// --- backend PHPUnit in the same kind of sandbox, against a throwaway MySQL that shares only its loopback (#6872) ---
test('evidence: the sandbox image is built from pinned bases and copies nothing from a build context', () => {
  const df = fs.readFileSync(new URL(`../../${SANDBOX_DOCKERFILE}`, import.meta.url), 'utf8');
  assert.equal(SANDBOX_DOCKERFILE, '.github/docker/review-evidence.Dockerfile');
  const from = df.match(/^FROM .*$/gm);
  assert.equal(from.length, 3);
  for (const l of from) assert.match(l, /^FROM (node:22-trixie|composer:2|php:8\.2-cli-trixie)@sha256:[0-9a-f]{64}( AS [a-z]+)?$/, l);
  assert.doesNotMatch(df, /^ADD /m);
  for (const l of df.match(/^COPY .*$/gm)) assert.match(l, /^COPY --from=(node|composer) /, l); // from the pinned stages only
  assert.doesNotMatch(df, /curl[^\n]*\|\s*(ba)?sh|wget /);
  for (const tool of ['git', 'jq', 'python3', 'unzip']) assert.match(df, new RegExp(`apt-get install [^\\n]*\\b${tool}\\b`), tool);
  assert.match(df, /docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype/); // tests build JPEG fixtures
  for (const ext of ['pdo_mysql', 'bcmath', 'zip', 'gd', 'intl']) assert.match(df, new RegExp(`docker-php-ext-install [^\\n]*\\b${ext}\\b`), ext);
  assert.match(df, /^ && printf 'memory_limit=-1\\n' > \/usr\/local\/etc\/php\/conf\.d\/[a-z-]+\.ini$/m); // the image default (128M) ends a larger PHPUnit run with a fatal error
  // the build reads the Dockerfile's own directory and nothing else
  const args = buildArgs('/trusted/.github/docker/review-evidence.Dockerfile');
  assert.deepEqual(args, ['build', '--quiet', '--tag', SANDBOX_IMAGE, '--file', '/trusted/.github/docker/review-evidence.Dockerfile', '/trusted/.github/docker']);
  for (const bad of ['relative/Dockerfile', '', null, '/a b/Dockerfile']) assert.throws(() => buildArgs(bad), String(bad));
  assert.match(MYSQL_IMAGE, /^mysql:8\.0@sha256:[0-9a-f]{64}$/);
});

test('evidence: the throwaway MySQL has no network; PHPUnit joins only its loopback; composer runs no script or plugin', () => {
  const flag = (args, name) => args[args.indexOf(name) + 1];
  const db = mysqlArgs({ name: 'ev-db' });
  assert.deepEqual(db.slice(0, 2), ['run', '--detach']);
  assert.equal(flag(db, '--network'), 'none');
  assert.equal(flag(db, '--name'), 'ev-db');
  assert.equal(db.at(-1), MYSQL_IMAGE);
  assert.ok(db.includes('--tmpfs')); // the data lives in memory and goes with the container
  assert.ok(!db.includes('--volume') && !db.includes('--publish') && !db.includes('-p'));
  // the same fixed, non-secret credentials as backend/phpunit.xml and ci.yml
  assert.deepEqual(db.filter((a, i) => db[i - 1] === '--env').sort(), ['MYSQL_DATABASE=AllTrue_test', 'MYSQL_PASSWORD=ci-ephemeral', 'MYSQL_ROOT_PASSWORD=root', 'MYSQL_USER=admin']);

  const run = phpunitArgs({ dir: '/tmp/copy', name: 'ev-php', db: 'ev-db', uid: 1001, gid: 118 });
  assert.equal(flag(run, '--network'), 'container:ev-db');
  assert.equal(flag(run, '--cap-drop'), 'ALL');
  assert.equal(flag(run, '--security-opt'), 'no-new-privileges');
  assert.ok(run.includes('--read-only'));
  assert.equal(flag(run, '--user'), '1001:118');
  assert.equal(flag(run, '--workdir'), '/w/backend');
  assert.deepEqual(run.filter((a, i) => run[i - 1] === '--volume'), ['/tmp/copy:/w']);
  assert.deepEqual(run.filter((a, i) => run[i - 1] === '--env'), ['HOME=/tmp', 'CI=true', 'GITHUB_ACTIONS=true', 'APP_ENV=testing', 'LARAVEL_PARALLEL_TESTING=1']); // fixed words, as in ci.yml; nothing read from the runner
  assert.deepEqual(run.slice(run.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'php', 'vendor/bin/paratest', '--configuration=phpunit.evidence.xml', '--runner=\\Illuminate\\Testing\\ParallelRunner', '--processes=4', '--no-coverage', '--colors=never']);
  // the same runner and flags as ci.yml's shard step, so a test that only holds under the parallel runner is not failed falsely
  const ci = fs.readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8');
  for (const same of ['LARAVEL_PARALLEL_TESTING=1 ./vendor/bin/paratest', "--runner='\\Illuminate\\Testing\\ParallelRunner'", '--processes=4']) assert.ok(ci.includes(same), same);
  // the per-worker databases: granted by the database's own root user, for the throwaway schema names only, as ci.yml does
  assert.deepEqual(grantArgs({ db: 'ev-db' }), ['exec', 'ev-db', 'mysql', '-uroot', '-proot', '-e', "GRANT ALL PRIVILEGES ON `AllTrue\\_test%`.* TO 'admin'@'%'; FLUSH PRIVILEGES;"]);
  assert.ok(ci.includes("GRANT ALL PRIVILEGES ON \\`AllTrue\\_test%\\`.* TO 'admin'@'%'; FLUSH PRIVILEGES;"));
  for (const bad of ['a b', '', undefined, 'x;y']) assert.throws(() => grantArgs({ db: bad }), String(bad));
  assert.doesNotMatch(run.join(' ').replace('GITHUB_ACTIONS=true', ''), /migrate|--force|artisan|docker\.sock|GITHUB_|ACTIONS_|TOKEN|--network host/);

  // dependencies are downloaded in a directory that holds composer.json and composer.lock only: the PR copy is not mounted
  const deps = composerArgs({ dir: '/tmp/deps', name: 'ev-deps', uid: 1001, gid: 118 });
  assert.equal(flag(deps, '--cap-drop'), 'ALL');
  assert.equal(flag(deps, '--security-opt'), 'no-new-privileges');
  assert.equal(flag(deps, '--user'), '1001:118');
  assert.equal(flag(deps, '--workdir'), '/w');
  assert.deepEqual(deps.filter((a, i) => deps[i - 1] === '--volume'), ['/tmp/deps:/w']);
  assert.ok(!deps.includes('--network')); // the one step that downloads: packages named by the lock file
  assert.deepEqual(deps.slice(deps.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'composer', 'install', '--no-scripts', '--no-plugins', '--no-autoloader', '--no-interaction', '--prefer-dist', '--no-progress']);
  assert.deepEqual(deps.filter((a, i) => deps[i - 1] === '--env'), ['HOME=/tmp']);
  // the class map is built from the PR copy afterwards, without network, and runs no script or plugin either
  const auto = autoloadArgs({ dir: '/tmp/copy', name: 'ev-auto', uid: 1001, gid: 118 });
  assert.equal(flag(auto, '--network'), 'none');
  assert.equal(flag(auto, '--cap-drop'), 'ALL');
  assert.ok(auto.includes('--read-only'));
  assert.equal(flag(auto, '--workdir'), '/w/backend');
  assert.deepEqual(auto.filter((a, i) => auto[i - 1] === '--volume'), ['/tmp/copy:/w']);
  assert.deepEqual(auto.slice(auto.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'composer', 'dump-autoload', '--no-scripts', '--no-plugins', '--optimize', '--no-interaction']);
  for (const bad of [{ dir: 'rel' }, { name: '' }, { uid: null }]) assert.throws(() => autoloadArgs({ dir: '/tmp/copy', name: 'ev-auto', uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  for (const args of [db, run, deps, auto]) for (const never of ['--privileged', '--cap-add', '--env-file', '--pid', '--device']) assert.ok(!args.includes(never), never);
  for (const bad of [{ dir: 'rel' }, { dir: '/a:b' }, { name: 'A' }, { uid: '0' }, { db: 'x y' }, { db: undefined }]) assert.throws(() => phpunitArgs({ dir: '/tmp/copy', name: 'ev-php', db: 'ev-db', uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  for (const bad of [{ dir: 'rel' }, { name: '' }, { gid: null }]) assert.throws(() => composerArgs({ dir: '/tmp/copy', name: 'ev-deps', uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  assert.throws(() => mysqlArgs({ name: 'a b' }));
});

test('evidence: phpunitConfig keeps the repository settings and replaces only the list of tests', () => {
  const xml = fs.readFileSync(new URL('../../backend/phpunit.xml', import.meta.url), 'utf8');
  const out = phpunitConfig(xml, ['backend/tests/Feature/BillingTest.php', 'backend/tests/Unit/Billing/MoneyTest.php']);
  assert.match(out, /<testsuites><testsuite name="Evidence"><file>\.\/tests\/Feature\/BillingTest\.php<\/file><file>\.\/tests\/Unit\/Billing\/MoneyTest\.php<\/file><\/testsuite><\/testsuites>/);
  assert.equal(out.match(/<testsuite /g).length, 1);
  assert.doesNotMatch(out, /<directory suffix="Test\.php">/);
  // everything else is byte for byte the repository's: the throwaway database, the testing environment
  const rest = (x) => x.replace(/<testsuites>[\s\S]*?<\/testsuites>/, '');
  assert.equal(rest(out), rest(xml));
  for (const keep of ['bootstrap="tests/bootstrap.php"', 'name="DB_DATABASE" value="AllTrue_test"', 'name="DB_HOST" value="127.0.0.1"', 'name="APP_ENV" value="testing"']) assert.ok(out.includes(keep), keep);
  for (const bad of [['scripts/tests/a.test.mjs'], ['backend/tests/TestCase.php'], ['frontend/src/components/__tests__/A.test.js'], ['backend/tests/Feature/a"b/XTest.php'], [], null]) assert.throws(() => phpunitConfig(xml, bad), JSON.stringify(bad));
  for (const bad of ['', '<phpunit/>', `${xml}<testsuites></testsuites>`, null]) assert.throws(() => phpunitConfig(bad, ['backend/tests/Feature/BillingTest.php']), String(bad).slice(0, 20));
});

test('evidence: placeFile never follows a link the PR left where a trusted file goes', (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'place-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const outside = path.join(dir, 'outside.txt');
  fs.writeFileSync(outside, 'keep');
  fs.mkdirSync(path.join(dir, 'w', 'backend'), { recursive: true });
  const target = path.join(dir, 'w', 'backend', 'phpunit.evidence.xml');
  placeFile(target, 'one');
  assert.equal(fs.readFileSync(target, 'utf8'), 'one');
  placeFile(target, 'two'); // an existing file is replaced, not appended to
  assert.equal(fs.readFileSync(target, 'utf8'), 'two');
  fs.rmSync(target);
  fs.symlinkSync(outside, target); // the PR ships the name as a link to a file outside the copy
  placeFile(target, 'three');
  assert.equal(fs.readFileSync(outside, 'utf8'), 'keep');
  assert.equal(fs.lstatSync(target).isSymbolicLink(), false);
  assert.equal(fs.readFileSync(target, 'utf8'), 'three');
  // a directory that is itself a link is refused
  fs.symlinkSync(dir, path.join(dir, 'w', 'linked'));
  assert.throws(() => placeFile(path.join(dir, 'w', 'linked', 'x.xml'), 'no'), /not a plain directory/);
  assert.equal(fs.existsSync(path.join(dir, 'x.xml')), false);
  assert.throws(() => placeFile(path.join(dir, 'w', 'missing', 'x.xml'), 'no'));
});

const phpOk = (tests = 9, assertions = 42) => `PHPUnit 11.5.58 by Sebastian Bergmann and contributors.\n\n.........  9 / 9 (100%)\n\nTime: 00:05.693, Memory: 62.50 MB\n\nOK (${tests} tests, ${assertions} assertions)\n`;
const phpBad = (rest = 'Failures: 1') => `PHPUnit 11.5.58\n\nF..\n\nFAILURES!\nTests: 3, Assertions: 5, ${rest}.\n`;

test('evidence: readPhpunit takes the final PHPUnit summary', () => {
  assert.deepEqual(readPhpunit(phpOk()), { tests: 9, assertions: 42, failed: 0, skipped: 0, risky: 0 });
  assert.deepEqual(readPhpunit(phpOk(1, 1).replace('1 tests, 1 assertions', '1 test, 1 assertion')), { tests: 1, assertions: 1, failed: 0, skipped: 0, risky: 0 });
  assert.deepEqual(readPhpunit(phpBad()), { tests: 3, assertions: 5, failed: 1, skipped: 0, risky: 0 });
  assert.deepEqual(readPhpunit(phpBad('Errors: 2, Failures: 1, Skipped: 1, Incomplete: 1, Risky: 1')), { tests: 3, assertions: 5, failed: 3, skipped: 2, risky: 1 });
  assert.deepEqual(readPhpunit('OK, but there were issues!\nTests: 4, Assertions: 9, Warnings: 1, Deprecations: 2, Skipped: 1.\n'), { tests: 4, assertions: 9, failed: 0, skipped: 1, risky: 0 });
  // text a test printed earlier cannot replace the real, later summary
  assert.deepEqual(readPhpunit(`OK (99 tests, 99 assertions)\n${phpBad()}`), { tests: 3, assertions: 5, failed: 1, skipped: 0, risky: 0 });
  assert.deepEqual(readPhpunit(`Tests: 9, Assertions: 9, Failures: 9.\n${phpOk(2, 2)}`), { tests: 2, assertions: 2, failed: 0, skipped: 0, risky: 0 });
  for (const bad of ['', 'No tests executed!', '  OK (3 tests, 3 assertions)', 'OK (x tests, 3 assertions)', 'Tests: 3', null, undefined]) assert.equal(readPhpunit(bad), null, String(bad));
});

test('evidence: judgePhpunit passes only an exit 0 whose summary shows a test that ran and no failure', () => {
  const j = (o = {}) => judgePhpunit({ status: 0, stdout: phpOk(), error: null, ...o });
  assert.deepEqual(j(), { result: 'pass', detail: '9 tests, 9 passed, 0 failed, 0 skipped' });
  assert.deepEqual(j({ status: 1, stdout: phpBad() }), { result: 'fail', detail: '3 tests, 2 passed, 1 failed, 0 skipped' });
  assert.deepEqual(j({ status: 2, stdout: phpBad('Errors: 3') }), { result: 'fail', detail: '3 tests, 0 passed, 3 failed, 0 skipped' });
  assert.equal(j({ status: 1 }).result, 'fail'); // the exit code decides
  const no = (o, reason) => assert.deepEqual(j(o), { result: 'unverified', reason }, reason);
  no({ status: 1, stdout: 'No tests executed!\n' }, 'no-test-summary'); // what paratest prints for a file without a test
  no({ status: 2, stdout: 'PHP Fatal error:  Uncaught Error\n' }, 'no-test-summary'); // could be the sandbox: not called a failure
  no({ stdout: '' }, 'no-test-summary');
  no({ stdout: 'OK (3 tests, 3 assertions)\nTests: 3, Assertions: 3, Skipped: 3.\n' }, 'no-tests-ran');
  no({ stdout: phpBad() }, 'inconsistent-summary');
  no({ stdout: phpOk(3, 0) }, 'no-assertions-ran'); // tests that assert nothing prove nothing
  no({ stdout: 'OK, but there were issues!\nTests: 3, Assertions: 0, Risky: 3.\n' }, 'no-assertions-ran');
  // a test that asserts nothing is `risky`, and PHPUnit still exits 0 (backend/phpunit.xml has no failOnRisky): it must
  // not pass on the strength of the assertions another test made
  no({ stdout: 'OK, but there were issues!\nTests: 2, Assertions: 1, Risky: 1.\n' }, 'risky-tests');
  no({ stdout: 'OK, but there were issues!\nTests: 9, Assertions: 40, PHPUnit Deprecations: 3, Skipped: 1, Risky: 2.\n' }, 'risky-tests');
  assert.equal(j({ stdout: 'OK, but there were issues!\nTests: 9, Assertions: 40, PHPUnit Deprecations: 3, Skipped: 1.\n' }).result, 'pass'); // deprecations and a skip are not that
  assert.equal(j({ status: 1, stdout: 'Tests: 2, Assertions: 1, Failures: 1, Risky: 1.\n' }).result, 'fail'); // a failure stays a failure
  for (const status of [3, 125, 126, 127, 137, 255, null, undefined, '0']) no({ status }, 'sandbox-error');
  no({ error: { code: 'ETIMEDOUT' } }, 'sandbox-timeout');
  no({ error: { code: 'ENOBUFS' } }, 'sandbox-output-too-large');
  no({ error: { code: 'ENOENT' } }, 'sandbox-error');
  assert.deepEqual(judgePhpunit(undefined), { result: 'unverified', reason: 'sandbox-error' });
});

test('evidence: with backend and control-plane tests both must pass, and the line names each run', (t) => {
  const { git, commit } = repo(t);
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing, 'backend/app/A.php': '<?php\n', 'backend/tests/Feature/ATest.php': '<?php\n', 'backend/tests/Unit/BTest.php': '<?php\n' });
  const calls = [];
  const fake = (results, back) => (files, kind, revert) => { calls.push(revert ? [kind, files, 'reverted'] : [kind, files]); return (revert ? back : results)[kind]; };
  const okNode = { status: 0, stdout: tap(), error: null };
  const okPhp = { status: 0, stdout: phpOk(), error: null };
  const redNode = { status: 1, stdout: tap({ pass: 2, fail: 1 }), error: null };
  const redPhp = { status: 1, stdout: phpBad(), error: null };
  const run = (results, back = { node: okNode, phpunit: redPhp }) => { calls.length = 0; return gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: fake(results, back) }); };
  const both = run({ node: okNode, phpunit: okPhp });
  assert.equal(both.result, 'pass');
  assert.equal(both.line, `Evidence (isolated run ${RUN}, head ${head}): tests=pass; node --test on 1 changed test file(s): 3 tests, 3 passed, 0 failed, 0 skipped; phpunit on 2 changed test file(s): 9 tests, 9 passed, 0 failed, 0 skipped; revert-to-red=red (node --test green, phpunit red)`);
  const nodeFiles = ['scripts/tests/lib.test.mjs'];
  const phpFiles = ['backend/tests/Feature/ATest.php', 'backend/tests/Unit/BTest.php'];
  assert.deepEqual(calls, [['node', nodeFiles], ['phpunit', phpFiles], ['node', nodeFiles, 'reverted'], ['phpunit', phpFiles, 'reverted']]);
  assert.match(both.line, /^[A-Za-z0-9 ():;=,.-]+$/);
  const part = { kind: 'node', files: 1, detail: '1 tests, 1 passed, 0 failed, 0 skipped' };
  assert.match(evidenceLine({ runId: RUN, head, result: 'pass', parts: [part], revert: RED }), /tests=pass; node --test on 1 changed/); // the same call with a good part is fine
  for (const parts of [[{ ...part, kind: 'playwright' }], [{ ...part, kind: 'toString' }], [{ ...part, kind: undefined }], [part, { ...part, files: 0 }], [part, { ...part, detail: 'x' }], [], null]) {
    assert.throws(() => evidenceLine({ runId: RUN, head, result: 'pass', parts, revert: RED }), JSON.stringify(parts));
    assert.throws(() => evidenceLine({ runId: RUN, head, result: 'fail', parts }), JSON.stringify(parts));
  }
  // one failing run fails the whole evidence; the other run is still reported
  const red = run({ node: okNode, phpunit: { status: 1, stdout: phpBad(), error: null } });
  assert.equal(red.result, 'fail');
  assert.match(red.line, /tests=fail; node --test on 1 changed test file\(s\): 3 tests, 3 passed, 0 failed, 0 skipped; phpunit on 2 changed test file\(s\): 3 tests, 2 passed, 1 failed, 0 skipped; revert-to-red=not-run$/);
  assert.equal(calls.length, 2); // a head that fails is not run a second time
  assert.equal(run({ node: { status: 1, stdout: tap({ pass: 2, fail: 1 }), error: null }, phpunit: okPhp }).result, 'fail');
  // one run that proves nothing leaves the whole evidence unverified, whatever the other says
  for (const results of [{ node: okNode, phpunit: { status: 125, stdout: '', error: null } }, { node: { status: 125, stdout: '', error: null }, phpunit: okPhp }, { node: okNode, phpunit: undefined }]) {
    const u = run(results);
    assert.deepEqual([u.result, u.reason], ['unverified', 'sandbox-error']);
    assert.match(u.line, /tests=unverified; reason=sandbox-error;/);
  }
  assert.equal(run({ node: { status: 125, stdout: '', error: null }, phpunit: { status: 1, stdout: phpBad(), error: null } }).result, 'fail'); // a real failure is not hidden by the other run's trouble
  // the job log gets both outputs
  assert.ok(both.stdout.includes('# pass 3') && both.stdout.includes('OK (9 tests') && both.stdout.includes('FAILURES!'));
});

// --- the containers and the copy are removed however a run ends ---
test('evidence: runSuite removes every container and its temporary directory on success, failure, timeout and throw', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'suite-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const prDir = path.join(root, 'pr');
  fs.mkdirSync(path.join(prDir, 'backend', 'tests', 'Unit'), { recursive: true });
  fs.mkdirSync(path.join(prDir, 'scripts', 'tests'), { recursive: true });
  fs.writeFileSync(path.join(prDir, 'backend', 'phpunit.xml'), fs.readFileSync(new URL('../../backend/phpunit.xml', import.meta.url)));
  fs.writeFileSync(path.join(prDir, 'backend', '.env.example'), 'APP_NAME=x\n');
  fs.writeFileSync(path.join(prDir, 'backend', 'tests', 'Unit', 'ATest.php'), '<?php\n');
  fs.writeFileSync(path.join(prDir, 'scripts', 'tests', 'a.test.mjs'), '');
  fs.symlinkSync('/etc/hostname', path.join(prDir, 'backend', 'vendor')); // a PR-shipped vendor link is replaced, never written through
  const tmpRoot = path.join(root, 'tmp');
  fs.mkdirSync(tmpRoot);
  const head = { 'backend/composer.json': '{"name":"x/y"}', 'backend/composer.lock': '{"packages":[]}' };
  const ok = { status: 0, stdout: '', error: null };
  const suite = (kind, files, respond, o = {}) => {
    const calls = [];
    const seen = {};
    const docker = (args) => {
      calls.push(args);
      const verb = args[0] === 'run' ? args.slice(args.indexOf(args.find((a) => a === 'review-evidence-sandbox:local' || a.startsWith('mysql:')))).slice(0, 3).join(' ') : args.slice(0, 2).join(' ');
      // what each step finds on disk when it starts
      if (verb.includes('composer install')) {
        const deps = args[args.indexOf('--volume') + 1].split(':')[0];
        seen.deps = fs.readdirSync(deps).sort();
        fs.mkdirSync(path.join(deps, 'vendor', 'bin'), { recursive: true });
        fs.writeFileSync(path.join(deps, 'vendor', 'bin', 'paratest'), 'x');
      }
      if (verb.includes('vendor/bin/paratest')) {
        const copy = args[args.indexOf('--volume') + 1].split(':')[0];
        seen.config = fs.readFileSync(path.join(copy, 'backend', 'phpunit.evidence.xml'), 'utf8');
        seen.env = fs.readFileSync(path.join(copy, 'backend', '.env'), 'utf8');
        seen.vendor = fs.lstatSync(path.join(copy, 'backend', 'vendor')).isDirectory() && fs.existsSync(path.join(copy, 'backend', 'vendor', 'bin', 'paratest'));
      }
      return respond(verb, args) ?? ok;
    };
    let result, thrown;
    try { result = runSuite({ kind, files, prDir, tmpRoot, user: { uid: 1001, gid: 118 }, tag: 'review-evidence-7', image: () => o.image ?? true, docker, readHead: (f) => head[f], sleep: () => {} }); } catch (e) { thrown = e; }
    const removed = calls.filter((a) => a[0] === 'rm').map((a) => a.slice(1));
    return { result, thrown, calls, removed, seen, left: fs.readdirSync(tmpRoot) };
  };
  const php = ['backend/tests/Unit/ATest.php'];
  const everyContainer = [['-f', 'review-evidence-7-phpunit'], ['-f', 'review-evidence-7-phpunit-db']];

  // the happy path, step by step
  const good = suite('phpunit', php, (verb) => (verb.includes('paratest') ? { status: 0, stdout: 'OK (1 test, 1 assertion)\n', error: null } : null));
  assert.equal(good.result.stdout, 'OK (1 test, 1 assertion)\n');
  assert.deepEqual(good.calls.filter((a) => a[0] !== 'rm').map((a) => (a[0] === 'run' ? a.find((x) => ['install', 'dump-autoload', 'vendor/bin/paratest'].includes(x)) ?? 'mysql' : a.slice(0, 1)[0] + (a.includes('mysqladmin') ? ' ping' : ' grant'))),
    ['install', 'dump-autoload', 'mysql', 'exec ping', 'exec grant', 'vendor/bin/paratest']);
  assert.deepEqual(good.seen.deps, ['composer.json', 'composer.lock']); // the download step saw the two manifests and nothing from the PR copy
  assert.match(good.seen.config, /<file>\.\/tests\/Unit\/ATest\.php<\/file>/);
  assert.equal(good.seen.env, 'APP_NAME=x\n');
  assert.equal(good.seen.vendor, true);
  assert.equal(fs.readFileSync('/etc/hostname', 'utf8').length > 0, true);
  assert.deepEqual(good.removed, everyContainer);
  assert.deepEqual(good.left, []);

  // every way a run can stop: the containers are force-removed and nothing is left on disk
  const stops = {
    'image build failed': [() => null, { image: false }],
    'composer failed': [(verb) => (verb.includes('composer install') ? { status: 1, stdout: '', error: null } : null)],
    'autoload failed': [(verb) => (verb.includes('dump-autoload') ? { status: 1, stdout: '', error: null } : null)],
    'database did not start': [(verb) => (verb.startsWith('mysql:') ? { status: 125, stdout: '', error: null } : null)],
    'database never ready': [(verb, args) => (args.includes('mysqladmin') ? { status: 1, stdout: '', error: null } : null)], // the grant itself would succeed
    'tests timed out': [(verb) => (verb.includes('paratest') ? { status: null, stdout: '', error: { code: 'ETIMEDOUT' } } : null)],
    'tests failed': [(verb) => (verb.includes('paratest') ? { status: 1, stdout: 'Tests: 1, Assertions: 1, Failures: 1.\n', error: null } : null)],
    'docker threw': [(verb) => { if (verb.includes('paratest')) throw new Error('docker vanished'); return null; }],
  };
  for (const [name, [respond, o]] of Object.entries(stops)) {
    const r = suite('phpunit', php, respond, o);
    assert.deepEqual(r.removed, everyContainer, name);
    assert.deepEqual(r.left, [], name);
    if (name === 'docker threw') assert.match(String(r.thrown), /docker vanished/);
    else if (name === 'tests timed out') assert.equal(judgePhpunit(r.result).reason, 'sandbox-timeout');
    else if (name === 'tests failed') assert.equal(judgePhpunit(r.result).result, 'fail');
    else assert.equal(judgePhpunit(r.result).reason, 'sandbox-error', name); // nothing known about the tests
    if (['image build failed', 'composer failed', 'autoload failed', 'database did not start', 'database never ready'].includes(name)) assert.ok(!r.calls.some((a) => a.includes('vendor/bin/paratest')), name);
  }
  // a grant that fails stops before any test runs
  const noGrant = suite('phpunit', php, (verb, args) => (args.includes('GRANT ALL PRIVILEGES ON `AllTrue\\_test%`.* TO \'admin\'@\'%\'; FLUSH PRIVILEGES;') ? { status: 1, stdout: '', error: null } : null));
  assert.ok(!noGrant.calls.some((a) => a.includes('vendor/bin/paratest')));
  assert.deepEqual(noGrant.removed, everyContainer);

  // the node suite: one container, no database, no download
  const node = suite('node', ['scripts/tests/a.test.mjs'], (verb) => (verb.includes('node --test') ? { status: 0, stdout: 'x', error: null } : null));
  assert.equal(node.result.stdout, 'x');
  assert.deepEqual(node.calls.filter((a) => a[0] === 'run').length, 1);
  assert.deepEqual(node.removed, [['-f', 'review-evidence-7-node'], ['-f', 'review-evidence-7-node-db']]);
  assert.deepEqual(node.left, []);
  const nodeThrew = suite('node', ['scripts/tests/a.test.mjs'], () => { throw new Error('boom'); });
  assert.deepEqual([nodeThrew.removed.length, nodeThrew.left.length], [2, 0]);

  // settings the PR turned into links are not read
  fs.rmSync(path.join(prDir, 'backend', '.env.example'));
  fs.symlinkSync('/etc/hostname', path.join(prDir, 'backend', '.env.example'));
  const linked = suite('phpunit', php, () => null);
  assert.match(String(linked.thrown), /not a plain file/);
  assert.deepEqual([linked.removed.length, linked.left.length], [2, 0]);
  assert.ok(!linked.calls.some((a) => a[0] === 'run'));
});

test('evidence: a docker call returns its exit code, stdout and stderr, whether it ends well or not', () => {
  const ok = dockerRun(['run', 'x'], 5, (cmd, args, opts) => { assert.deepEqual([cmd, args, opts.timeout, opts.stdio, opts.encoding], ['docker', ['run', 'x'], 5, ['ignore', 'pipe', 'pipe'], 'utf8']); return 'out'; });
  assert.deepEqual(ok, { status: 0, stdout: 'out', stderr: '', error: null });
  const boom = (e) => dockerRun(['run'], 5, () => { throw Object.assign(new Error('x'), e); });
  assert.deepEqual(boom({ status: 1, stdout: 'summary', stderr: 'Error: No test suite found in file /w/a' }), { status: 1, stdout: 'summary', stderr: 'Error: No test suite found in file /w/a', error: null });
  const killed = boom({ status: null, code: 'ETIMEDOUT', stdout: Buffer.from('x'), stderr: undefined });
  assert.deepEqual([killed.status, killed.stdout, killed.stderr, killed.error.code], [null, '', '', 'ETIMEDOUT']);
});

// --- frontend component tests (vitest), offline, with dependencies downloaded apart from the PR copy (#6872) ---
test('evidence: vitest runs offline on the changed files; npm downloads apart from the PR and runs no install script', () => {
  const flag = (args, name) => args[args.indexOf(name) + 1];
  const deps = npmArgs({ dir: '/tmp/deps', name: 'ev-deps', uid: 1001, gid: 118 });
  assert.equal(flag(deps, '--cap-drop'), 'ALL');
  assert.equal(flag(deps, '--security-opt'), 'no-new-privileges');
  assert.equal(flag(deps, '--user'), '1001:118');
  assert.equal(flag(deps, '--workdir'), '/w');
  assert.deepEqual(deps.filter((a, i) => deps[i - 1] === '--volume'), ['/tmp/deps:/w']); // the two manifests only, never the PR copy
  assert.ok(!deps.includes('--network')); // the one step that downloads
  assert.deepEqual(deps.slice(deps.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'npm', 'ci', '--ignore-scripts', '--no-audit', '--no-fund']);
  assert.deepEqual(deps.filter((a, i) => deps[i - 1] === '--env'), ['HOME=/tmp', 'NPM_CONFIG_UPDATE_NOTIFIER=false']);

  // the generated release-note modules some components import: the same step package.json runs before the unit tests
  const sync = syncArgs({ dir: '/tmp/copy', name: 'ev-sync', uid: 1001, gid: 118 });
  assert.equal(flag(sync, '--network'), 'none');
  assert.ok(sync.includes('--read-only'));
  assert.equal(flag(sync, '--workdir'), '/w/frontend');
  assert.deepEqual(sync.slice(sync.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'npm', 'run', 'sync-release-notes']);
  const pkg = JSON.parse(fs.readFileSync(new URL('../../frontend/package.json', import.meta.url), 'utf8'));
  assert.equal(pkg.scripts['pretest:unit'], 'npm run sync-release-notes'); // what `npm run test:unit` does first in ci.yml

  const files = ['frontend/src/components/__tests__/A.test.js', 'frontend/src/composables/calendar/__tests__/useX.test.js'];
  const run = vitestArgs({ dir: '/tmp/copy', name: 'ev-vitest', files, uid: 1001, gid: 118 });
  assert.equal(flag(run, '--network'), 'none');
  assert.equal(flag(run, '--cap-drop'), 'ALL');
  assert.equal(flag(run, '--security-opt'), 'no-new-privileges');
  assert.ok(run.includes('--read-only'));
  assert.equal(flag(run, '--user'), '1001:118');
  assert.equal(flag(run, '--workdir'), '/w/frontend');
  assert.deepEqual(run.filter((a, i) => run[i - 1] === '--volume'), ['/tmp/copy:/w']);
  assert.deepEqual(run.filter((a, i) => run[i - 1] === '--env'), ['HOME=/tmp', 'CI=true', 'NO_COLOR=1', 'NPM_CONFIG_UPDATE_NOTIFIER=false']);
  // the fixed command (not `npm run`, not npx), ci.yml's pool, and every test must execute an assertion
  assert.deepEqual(run.slice(run.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'node', 'node_modules/vitest/vitest.mjs', 'run', '--pool=threads', '--expect.requireAssertions',
    'src/components/__tests__/A.test.js', 'src/composables/calendar/__tests__/useX.test.js']);
  assert.match(fs.readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8'), /npm run test:unit:cov -- --pool=threads/);
  for (const args of [deps, sync, run]) {
    for (const never of ['--privileged', '--cap-add', '--env-file', '--pid', '--device', 'npx']) assert.ok(!args.includes(never), never);
    assert.doesNotMatch(args.join(' '), /docker\.sock|GITHUB_|ACTIONS_|TOKEN|--network host/);
  }
  for (const bad of [{ files: [] }, { files: ['scripts/tests/a.test.mjs'] }, { files: ['frontend/src/lib/x.test.js'] }, { files: ['frontend/src/components/__tests__/--config.test.js', '-x'] }, { files: null }, { dir: 'rel' }, { name: 'A' }, { uid: '1' }]) {
    assert.throws(() => vitestArgs({ dir: '/tmp/copy', name: 'ev-vitest', files, uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  }
  for (const make of [npmArgs, syncArgs]) for (const bad of [{ dir: 'rel' }, { name: '' }, { gid: null }]) assert.throws(() => make({ dir: '/tmp/copy', name: 'ev-x', uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  // the image carries npm from the pinned node stage
  const df = fs.readFileSync(new URL(`../../${SANDBOX_DOCKERFILE}`, import.meta.url), 'utf8');
  assert.match(df, /^COPY --from=node \/usr\/local\/lib\/node_modules\/npm \/usr\/local\/lib\/node_modules\/npm$/m);
});

const vt = (tests = '  12 passed (12)', files = '  2 passed (2)') => `\n ✓ src/components/__tests__/A.test.js (7 tests) 120ms\n\n Test Files${files}\n      Tests${tests}\n   Start at  11:10:06\n   Duration  20.06s\n\n`;

test('evidence: readVitest takes the final summary of files and tests', () => {
  assert.deepEqual(readVitest(vt()), { tests: 12, passed: 12, failed: 0, skipped: 0, failedFiles: 0 });
  assert.deepEqual(readVitest(vt('  1 failed | 10 passed | 1 skipped (12)', '  1 failed | 1 passed (2)')), { tests: 12, passed: 10, failed: 1, skipped: 1, failedFiles: 1 });
  assert.deepEqual(readVitest(vt('  3 passed | 2 skipped | 1 todo (6)')), { tests: 6, passed: 3, failed: 0, skipped: 3, failedFiles: 0 });
  // a file that cannot be loaded fails as a file while every collected test passes
  assert.deepEqual(readVitest(vt('  5775 passed (5775)', '  2 failed | 489 passed (491)')), { tests: 5775, passed: 5775, failed: 0, skipped: 0, failedFiles: 2 });
  assert.deepEqual(readVitest(vt('  no tests', '  1 failed (1)')), { tests: 0, passed: 0, failed: 0, skipped: 0, failedFiles: 1 });
  // text a test printed earlier cannot replace the real, later summary
  assert.deepEqual(readVitest(` Test Files  9 passed (9)\n      Tests  99 passed (99)\n${vt('  1 failed | 1 passed (2)', '  1 failed (1)')}`), { tests: 2, passed: 1, failed: 1, skipped: 0, failedFiles: 1 });
  for (const bad of ['', 'No test files found, exiting with code 1', ' Test Files  1 passed (1)\n', '      Tests  1 passed (1)\n', vt('  x passed (1)'), vt('  1 passed'), null, undefined]) assert.equal(readVitest(bad), null, String(bad).slice(0, 30));
});

test('evidence: judgeVitest passes only an exit 0 whose summary shows passing tests and no failed file', () => {
  const j = (o = {}) => judgeVitest({ status: 0, stdout: vt(), error: null, ...o });
  assert.deepEqual(j(), { result: 'pass', detail: '12 tests, 12 passed, 0 failed, 0 skipped' });
  assert.deepEqual(j({ status: 1, stdout: vt('  1 failed | 10 passed | 1 skipped (12)', '  1 failed | 1 passed (2)') }), { result: 'fail', detail: '12 tests, 10 passed, 1 failed, 1 skipped' });
  // a file that failed to load counts as a failure in the line, so `0 failed` is never printed next to tests=fail
  assert.deepEqual(j({ status: 1, stdout: vt('  7 passed (7)', '  1 failed | 1 passed (2)') }), { result: 'fail', detail: '8 tests, 7 passed, 1 failed, 0 skipped' });
  assert.equal(j({ status: 1 }).result, 'fail'); // the exit code decides
  const no = (o, reason) => assert.deepEqual(j(o), { result: 'unverified', reason }, reason);
  no({ status: 1, stdout: 'No test files found, exiting with code 1\n' }, 'no-test-summary');
  // a file without a test proves nothing; a file that cannot be loaded (a missing import) is a failing test file
  no({ status: 1, stdout: `Error: No test suite found in file /w/frontend/src/components/__tests__/A.test.js\n${vt('  no tests', '  1 failed (1)')}` }, 'no-tests-ran');
  assert.deepEqual(j({ status: 1, stdout: `Error: Failed to resolve import "./gone.js" from "src/components/__tests__/A.test.js". Does the file exist?\n${vt('  no tests', '  1 failed (1)')}` }),
    { result: 'fail', detail: '1 tests, 0 passed, 1 failed, 0 skipped' });
  // one empty file and one that cannot load: the load failure is a failure
  assert.deepEqual(j({ status: 1, stdout: `Error: No test suite found in file /w/x\nError: Failed to resolve import\n${vt('  no tests', '  2 failed (2)')}` }), { result: 'fail', detail: '2 tests, 0 passed, 2 failed, 0 skipped' });
  // vitest prints those two errors on stderr while the summary on stdout is the same for both (seen in a real run),
  // so the run must carry stderr and the judge must read it
  const emptyOut = vt('  no tests', '  1 failed (1)');
  no({ status: 1, stdout: emptyOut, stderr: ' FAIL  src/components/__tests__/A.test.js\nError: No test suite found in file /w/frontend/src/components/__tests__/A.test.js\n' }, 'no-tests-ran');
  assert.deepEqual(j({ status: 1, stdout: emptyOut, stderr: 'Error: Failed to resolve import "./gone.js" from "src/components/__tests__/A.test.js". Does the file exist?\n' }), { result: 'fail', detail: '1 tests, 0 passed, 1 failed, 0 skipped' });
  for (const stderr of ['', undefined, null, 7]) assert.equal(j({ status: 1, stdout: emptyOut, stderr }).result, 'fail', String(stderr));
  // an empty file next to files whose tests pass: still nothing proven for it, and not a failure
  const mixedOut = vt('  7 passed (7)', '  1 failed | 1 passed (2)');
  const emptyErr = (...files) => files.map((f) => ` FAIL  ${f}\nError: No test suite found in file /w/frontend/${f}\n`).join('');
  no({ status: 1, stdout: mixedOut, stderr: emptyErr('src/components/__tests__/A.test.js') }, 'no-tests-ran');
  no({ status: 1, stdout: vt('  7 passed (7)', '  2 failed | 1 passed (3)'), stderr: emptyErr('src/components/__tests__/A.test.js', 'src/components/__tests__/B.test.js') }, 'no-tests-ran');
  // every failed file must be named as empty: one more failed file than that is a file that did not load
  const twoFailed = vt('  7 passed (7)', '  2 failed | 1 passed (3)');
  assert.deepEqual(j({ status: 1, stdout: twoFailed, stderr: emptyErr('src/components/__tests__/A.test.js') }), { result: 'fail', detail: '9 tests, 7 passed, 2 failed, 0 skipped' });
  assert.equal(j({ status: 1, stdout: twoFailed, stderr: emptyErr('src/components/__tests__/A.test.js', 'src/components/__tests__/A.test.js') }).result, 'fail'); // the same file named twice counts once
  // a failing test is a failure whatever else is empty
  assert.equal(j({ status: 1, stdout: vt('  1 failed | 6 passed (7)', '  2 failed (2)'), stderr: emptyErr('src/components/__tests__/A.test.js', 'src/components/__tests__/B.test.js') }).result, 'fail');
  no({ status: 0, stdout: vt('  no tests', '  1 passed (1)') }, 'no-tests-ran');
  no({ status: 1, stdout: vt('  no tests', '  1 passed (1)') }, 'no-tests-ran'); // a red exit with nothing collected and no failed file
  no({ stdout: vt('  3 skipped (3)') }, 'no-tests-ran');
  no({ stdout: vt('  1 failed | 2 passed (3)') }, 'inconsistent-summary');
  no({ stdout: vt('  3 passed (3)', '  1 failed | 1 passed (2)') }, 'inconsistent-summary');
  no({ stdout: '' }, 'no-test-summary');
  for (const status of [2, 125, 126, 127, 137, null, undefined, '0']) no({ status }, 'sandbox-error');
  no({ error: { code: 'ETIMEDOUT' } }, 'sandbox-timeout');
  no({ error: { code: 'ENOBUFS' } }, 'sandbox-output-too-large');
  no({ error: { code: 'ENOENT' } }, 'sandbox-error');
  assert.deepEqual(judgeVitest(null), { result: 'unverified', reason: 'sandbox-error' });
});

test('evidence: a change with frontend, backend and control-plane tests runs three suites and names each', (t) => {
  const { git, commit } = repo(t);
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing, 'backend/tests/Feature/ATest.php': '<?php\n',
    'frontend/src/components/A.vue': '<template/>\n', 'frontend/src/components/__tests__/A.test.js': '// x\n' });
  const calls = [];
  const out = { node: { status: 0, stdout: tap(), error: null }, phpunit: { status: 0, stdout: phpOk(), error: null }, vitest: { status: 0, stdout: vt(), error: null } };
  const redVitest = { status: 1, stdout: vt('  1 failed | 11 passed (12)', '  1 failed (1)'), error: null };
  // with the fix taken out (the reverse run) only the frontend test goes red: that is enough
  const run = (results, back = { ...out, vitest: redVitest }) => { calls.length = 0; return gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: (files, kind, revert) => { calls.push(revert ? [kind, files, 'reverted'] : [kind, files]); return (revert ? back : results)[kind]; } }); };
  const all = run(out);
  assert.equal(all.result, 'pass');
  assert.ok(all.line.endsWith('; revert-to-red=red (node --test green, phpunit green, vitest red)'));
  const stayed = run(out, out); // every suite still green without the fix: the tests do not need it
  assert.deepEqual([stayed.result, stayed.reason], ['unverified', 'revert-stayed-green']);
  assert.ok(stayed.line.includes('revert-to-red=green (node --test green, phpunit green, vitest green)'));
  run(out);
  assert.match(all.line, /tests=pass; node --test on 1 changed test file\(s\): 3 tests, 3 passed, 0 failed, 0 skipped; phpunit on 1 changed test file\(s\): 9 tests, 9 passed, 0 failed, 0 skipped; vitest on 1 changed test file\(s\): 12 tests, 12 passed, 0 failed, 0 skipped; /);
  const each = [['node', ['scripts/tests/lib.test.mjs']], ['phpunit', ['backend/tests/Feature/ATest.php']], ['vitest', ['frontend/src/components/__tests__/A.test.js']]];
  assert.deepEqual(calls, [...each, ...each.map((c) => [...c, 'reverted'])]);
  assert.match(all.line, /^[A-Za-z0-9 ():;=,.-]+$/);
  assert.equal(run({ ...out, vitest: redVitest }).result, 'fail');
  assert.deepEqual(calls, each); // a failure on the head is reported without a reverse run
  const broken = run({ ...out, vitest: { status: 125, stdout: '', error: null } });
  assert.deepEqual([broken.result, broken.reason], ['unverified', 'sandbox-error']);
  assert.equal(run({ ...out, vitest: undefined }).result, 'unverified');
  // each suite is judged by its own reader: a PHPUnit summary is not a vitest result
  assert.equal(run({ ...out, vitest: out.phpunit }).reason, 'no-test-summary');
  assert.equal(run({ ...out, phpunit: out.vitest }).reason, 'no-test-summary');
});

test('evidence: runSuite for vitest downloads apart from the copy, replaces any shipped node_modules and cleans up', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'suite-vitest-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const prDir = path.join(root, 'pr');
  fs.mkdirSync(path.join(prDir, 'frontend', 'src', 'components', '__tests__'), { recursive: true });
  fs.writeFileSync(path.join(prDir, 'frontend', 'src', 'components', '__tests__', 'A.test.js'), '');
  fs.symlinkSync('/etc', path.join(prDir, 'frontend', 'node_modules')); // a PR-shipped link is replaced, never written through
  const tmpRoot = path.join(root, 'tmp');
  fs.mkdirSync(tmpRoot);
  const head = { 'frontend/package.json': '{"name":"x"}', 'frontend/package-lock.json': '{"lockfileVersion":3}' };
  const files = ['frontend/src/components/__tests__/A.test.js'];
  const suite = (respond = () => null) => {
    const calls = [];
    const seen = {};
    const docker = (args) => {
      calls.push(args);
      const cmd = args[0] === 'run' ? args.slice(args.indexOf(SANDBOX_IMAGE) + 1).slice(0, 3).join(' ') : args[0];
      const mounted = args[0] === 'run' ? args[args.indexOf('--volume') + 1].split(':')[0] : '';
      if (cmd === 'npm ci --ignore-scripts') {
        seen.deps = fs.readdirSync(mounted).sort();
        fs.mkdirSync(path.join(mounted, 'node_modules', 'vitest'), { recursive: true });
        fs.writeFileSync(path.join(mounted, 'node_modules', 'vitest', 'vitest.mjs'), 'x');
      }
      if (cmd.startsWith('node node_modules/vitest/vitest.mjs')) {
        const nm = path.join(mounted, 'frontend', 'node_modules');
        seen.modules = fs.lstatSync(nm).isDirectory() && fs.existsSync(path.join(nm, 'vitest', 'vitest.mjs'));
      }
      return respond(cmd) ?? { status: 0, stdout: 'ran', error: null };
    };
    let result, thrown;
    try { result = runSuite({ kind: 'vitest', files, prDir, tmpRoot, user: { uid: 1, gid: 1 }, tag: 'review-evidence-8', image: () => true, docker, readHead: (f) => head[f], sleep: () => {} }); } catch (e) { thrown = e; }
    const steps = calls.filter((a) => a[0] === 'run').map((a) => a.slice(a.indexOf(SANDBOX_IMAGE) + 1).slice(0, 3).join(' '));
    return { result, thrown, steps, seen, removed: calls.filter((a) => a[0] === 'rm').map((a) => a[2]), left: fs.readdirSync(tmpRoot) };
  };
  const good = suite();
  assert.deepEqual(good.steps, ['npm ci --ignore-scripts', 'npm run sync-release-notes', 'node node_modules/vitest/vitest.mjs run']);
  assert.deepEqual(good.seen.deps, ['package-lock.json', 'package.json']);
  assert.equal(good.seen.modules, true);
  assert.equal(good.result.stdout, 'ran');
  assert.deepEqual(good.removed, ['review-evidence-8-vitest', 'review-evidence-8-vitest-db']);
  assert.deepEqual(good.left, []);
  assert.ok(fs.existsSync('/etc/hostname')); // the link's target is untouched
  for (const failing of ['npm ci --ignore-scripts', 'npm run sync-release-notes']) {
    const r = suite((cmd) => (cmd === failing ? { status: 1, stdout: '', error: null } : null));
    assert.ok(!r.steps.includes('node node_modules/vitest/vitest.mjs run'), failing);
    assert.equal(judgeVitest(r.result).reason, 'sandbox-error', failing);
    assert.deepEqual([r.removed.length, r.left.length], [2, 0], failing);
  }
  const threw = suite((cmd) => { if (cmd.startsWith('node node_modules')) throw new Error('docker vanished'); return null; });
  assert.match(String(threw.thrown), /docker vanished/);
  assert.deepEqual([threw.removed.length, threw.left.length], [2, 0]);
  const timedOut = suite((cmd) => (cmd.startsWith('node node_modules') ? { status: null, stdout: '', error: { code: 'ETIMEDOUT' } } : null));
  assert.equal(judgeVitest(timedOut.result).reason, 'sandbox-timeout');
  assert.deepEqual([timedOut.removed.length, timedOut.left.length], [2, 0]);
});

// --- reverse acceptance: with the fix taken out, the changed tests must fail (#6872) ---
test('evidence: fixFiles lists what a reverse acceptance takes back out: every changed file that is not a test, a document or a harness file', () => {
  assert.deepEqual(fixFiles([ch('backend/app/A.php'), ch('scripts/new.mjs', 'A'), ch('scripts/gone.mjs', 'D'), ch('scripts/typed.mjs', 'T'), ch('.github/workflows/ci.yml'),
    ch('scripts/tests/a.test.mjs'), ch('backend/tests/Unit/ATest.php', 'A'), ch('backend/tests/TestCase.php'), ch('docs/x.md'), ch('README.md', 'A'), ch('package.json')]),
  { restore: ['.github/workflows/ci.yml', 'backend/app/A.php', 'scripts/gone.mjs', 'scripts/typed.mjs'], remove: ['scripts/new.mjs'] });
  assert.deepEqual(fixFiles([ch('scripts/tests/a.test.mjs'), ch('docs/x.md')]), { restore: [], remove: [] });
  assert.deepEqual(fixFiles([ch('a.mjs'), ch('a.mjs')]), { restore: ['a.mjs'], remove: [] });
  for (const bad of [null, undefined, 'x', [null], [{ status: 'M' }], [ch('a', 'R')]]) assert.equal(fixFiles(bad), null, JSON.stringify(bad));
});

test('evidence: the fix is taken out inside the sandbox, by fixed commands, with paths taken literally', () => {
  const flag = (args, name) => args[args.indexOf(name) + 1];
  const base = 'c'.repeat(40);
  const back = revertArgs({ dir: '/tmp/copy', name: 'ev-1', uid: 1001, gid: 118, base, restore: ['backend/app/A.php', ':(top)x', '-rf'] });
  assert.equal(flag(back, '--network'), 'none');
  assert.equal(flag(back, '--cap-drop'), 'ALL');
  assert.ok(back.includes('--read-only'));
  assert.equal(flag(back, '--user'), '1001:118');
  assert.equal(flag(back, '--workdir'), '/w');
  assert.deepEqual(back.filter((a, i) => back[i - 1] === '--volume'), ['/tmp/copy:/w']);
  // --literal-pathspecs: a path such as `:(top)x` is a file name, not git pathspec magic; `--` ends the options
  assert.deepEqual(back.slice(back.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'git', '--literal-pathspecs', 'checkout', base, '--', 'backend/app/A.php', ':(top)x', '-rf']);
  const gone = removeArgs({ dir: '/tmp/copy', name: 'ev-1', uid: 1001, gid: 118, remove: ['scripts/new.mjs', '-rf'] });
  assert.equal(flag(gone, '--network'), 'none');
  assert.ok(gone.includes('--read-only'));
  assert.deepEqual(gone.slice(gone.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'rm', '-f', '--', 'scripts/new.mjs', '-rf']);
  const ok = { dir: '/tmp/copy', name: 'ev-1', uid: 1, gid: 1, base, restore: ['a'] };
  for (const bad of [{ base: 'main' }, { base: 'abc' }, { base: undefined }, { restore: [] }, { restore: ['/etc/passwd'] }, { restore: ['a/../../b'] }, { restore: ['..'] }, { restore: [''] }, { restore: [7] }, { restore: 'a' }, { dir: 'rel' }, { name: 'A b' }]) {
    assert.throws(() => revertArgs({ ...ok, ...bad }), JSON.stringify(bad));
  }
  for (const bad of [{ remove: [] }, { remove: ['/etc/passwd'] }, { remove: ['a/../b'] }, { remove: null }, { uid: 'x' }]) assert.throws(() => removeArgs({ dir: '/tmp/copy', name: 'ev-1', uid: 1, gid: 1, remove: ['a'], ...bad }), JSON.stringify(bad));
});

test('evidence: a pass needs the changed tests to fail once the fix is taken out; anything else is unverified', (t) => {
  const { git, commit, direct } = repo(t);
  // the fix and a test that needs it
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing });
  const real = gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: direct });
  assert.equal(real.result, 'pass');
  assert.match(real.line, /tests=pass; .*; revert-to-red=red \(node --test red\)$/);
  // a test that passes with or without the fix proves nothing about the fix
  const loose = commit({ 'scripts/tests/lib.test.mjs': passing.replace('assert.equal(twice(2), 4)', "assert.equal(typeof twice(2), 'number')") });
  const green = gatherEvidence({ head: loose, runId: RUN, base: 'main', git, sandbox: direct });
  assert.deepEqual([green.result, green.reason], ['unverified', 'revert-stayed-green']);
  assert.match(green.line, /tests=unverified; reason=revert-stayed-green; node --test on 1 changed test file\(s\): 1 tests, 1 passed, 0 failed, 0 skipped; revert-to-red=green \(node --test green\)$/);
  // a new source file the test imports: taking it out breaks the import, which is red
  const added = commit({ 'scripts/extra.mjs': 'export const one = 1;\n', 'scripts/tests/lib.test.mjs': `${passing}import { one } from '../extra.mjs';\ntest('one', () => assert.equal(one, 1));\n` });
  const seen = [];
  const withNew = gatherEvidence({ head: added, runId: RUN, base: 'main', git, sandbox: (f, k, r) => { seen.push(r); return direct(f, k, r); } });
  assert.equal(withNew.result, 'pass');
  assert.deepEqual([seen[1].restore, seen[1].remove], [['scripts/lib.mjs'], ['scripts/extra.mjs']]);
});

test('evidence: a change with nothing to take out, or a reverse run that proves nothing, is unverified', (t) => {
  const { git, commit, direct } = repo(t);
  let runs = 0;
  const counted = (f, k, r) => { runs++; return direct(f, k, r); };
  // tests only: there is no fix to take out
  const only = commit({ 'scripts/tests/lib.test.mjs': passing.replace('twice(2), 4', 'twice(2), 3') });
  const none = gatherEvidence({ head: only, runId: RUN, base: 'main', git, sandbox: counted });
  assert.deepEqual([none.result, none.reason, runs], ['unverified', 'nothing-to-revert', 1]);
  assert.match(none.line, /tests=unverified; reason=nothing-to-revert; node --test on 1 changed test file\(s\): 1 tests, 1 passed, 0 failed, 0 skipped; revert-to-red=not-run$/);
  // tests and documents only
  const docs = commit({ 'docs/a.md': 'b\n' });
  assert.equal(gatherEvidence({ head: docs, runId: RUN, base: 'main', git, sandbox: direct }).reason, 'nothing-to-revert');
  // the reverse run broke down (sandbox trouble, a fatal error without a summary): not red, not green
  const fixed = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing });
  for (const broken of [{ status: 125, stdout: '', error: null }, { status: 1, stdout: '', error: null }, { status: null, stdout: '', error: { code: 'ETIMEDOUT' } }, undefined]) {
    const u = gatherEvidence({ head: fixed, runId: RUN, base: 'main', git, sandbox: (f, k, r) => (r ? broken : direct(f, k, r)) });
    assert.deepEqual([u.result, u.reason], ['unverified', 'revert-unverified'], JSON.stringify(broken));
    assert.match(u.line, /; revert-to-red=unverified \(node --test unknown\)$/);
  }
  assert.equal(gatherEvidence({ head: fixed, runId: RUN, base: 'main', git, sandbox: (f, k, r) => { if (r) throw new Error('boom'); return direct(f, k, r); } }).reason, 'evidence-error');
  // too many files to take out is not attempted
  const many = commit(Object.fromEntries(Array.from({ length: 501 }, (_, i) => [`scripts/gen/f${i}.mjs`, `export default ${i};\n`])));
  runs = 0;
  const big = gatherEvidence({ head: many, runId: RUN, base: 'main', git, sandbox: counted });
  assert.deepEqual([big.result, big.reason, runs], ['unverified', 'too-many-fix-files', 1]);
});

test('evidence: runSuite takes the fix out before anything else touches the copy, and stops if that fails', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'suite-revert-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const prDir = path.join(root, 'pr');
  fs.mkdirSync(path.join(prDir, 'scripts', 'tests'), { recursive: true });
  fs.writeFileSync(path.join(prDir, 'scripts', 'tests', 'a.test.mjs'), '');
  const tmpRoot = path.join(root, 'tmp');
  fs.mkdirSync(tmpRoot);
  const base = 'c'.repeat(40);
  const suite = (revert, respond = () => null) => {
    const calls = [];
    const docker = (args) => { calls.push(args); return respond(args) ?? { status: 0, stdout: 'ran', error: null }; };
    const result = runSuite({ kind: 'node', files: ['scripts/tests/a.test.mjs'], prDir, tmpRoot, user: { uid: 1, gid: 1 }, tag: 'review-evidence-9', image: () => true, docker, readHead: () => '', sleep: () => {}, revert });
    const steps = calls.filter((a) => a[0] === 'run').map((a) => a.slice(a.indexOf(SANDBOX_IMAGE) + 1, a.indexOf(SANDBOX_IMAGE) + 3).join(' '));
    return { result, steps, removed: calls.filter((a) => a[0] === 'rm').length, left: fs.readdirSync(tmpRoot) };
  };
  assert.deepEqual(suite(undefined).steps, ['node --test']);
  const both = suite({ base, restore: ['scripts/lib.mjs'], remove: ['scripts/new.mjs'] });
  assert.deepEqual(both.steps, ['rm -f', 'git --literal-pathspecs', 'node --test']);
  assert.equal(both.result.stdout, 'ran');
  assert.deepEqual(suite({ base, restore: ['scripts/lib.mjs'], remove: [] }).steps, ['git --literal-pathspecs', 'node --test']);
  assert.deepEqual(suite({ base, restore: [], remove: ['scripts/new.mjs'] }).steps, ['rm -f', 'node --test']);
  // a revert step that fails: no test runs on a half-reverted copy, and everything is still cleaned up
  for (const failing of ['rm', 'git']) {
    const r = suite({ base, restore: ['scripts/lib.mjs'], remove: ['scripts/new.mjs'] }, (args) => (args.includes(failing) && args[0] === 'run' ? { status: 1, stdout: '', error: null } : null));
    assert.ok(!r.steps.includes('node --test'), failing);
    assert.equal(judge(r.result, ['scripts/tests/a.test.mjs']).reason, 'sandbox-error', failing);
    assert.deepEqual([r.removed, r.left.length], [2, 0], failing);
  }
});

// --- Python script tests (scripts/tests/test_*.py), run the way ci.yml discovers them (#6872) ---
const py = (o = {}) => { const n = { files: 1, tests: 5, failed: 0, skipped: 0, unproven: 0, ...o }; return `.....\n----------------------------------------------------------------------\nRan ${n.tests} tests in 0.1s\n\nOK\nreview-evidence-python: files=${n.files} tests=${n.tests} failed=${n.failed} skipped=${n.skipped} unproven=${n.unproven}\n`; };

test('evidence: Python script tests are a kind of their own; one that needs what the sandbox cannot give stays unsupported', () => {
  assert.equal(classify('scripts/tests/test_deploy_activation_state.py'), 'test:python');
  assert.equal(classify('scripts/tests/test_a.py'), 'test:python');
  // not a discovered test: other names, other directories, sub-directories, odd characters
  for (const p of ['scripts/tests/helper.py', 'scripts/tests/__init__.py', 'scripts/tests/sub/test_a.py', 'scripts/tests/test_a.pyc', 'scripts/tests/test-a.py', 'scripts/tests/test_a b.py',
    'scripts/tests/test_.py', 'scripts/tests/fixtures/test_a.py', 'tests/test_a.py', 'scripts/bug-writeback/test_writeback_cursor.py', 'scripts/credential-fingerprint-audit.test.py']) assert.equal(classify(p), 'test:other', p);
  assert.equal(classify('scripts/post-deploy-verify.py'), 'fix');
  // NGINX refuses to start without the capabilities the sandbox drops: this file cannot be proven here
  assert.deepEqual(PYTHON_UNRUNNABLE, ['scripts/tests/test_alltrue_mtls_relay.py']);
  for (const p of PYTHON_UNRUNNABLE) {
    assert.equal(classify(p), 'test:other', p);
    assert.ok(fs.existsSync(new URL(`../../${p}`, import.meta.url)), `${p} is gone: drop it from the list`);
    assert.deepEqual(planEvidence([ch('scripts/x.py'), ch(p)]), { result: 'unverified', reason: 'unsupported-tests' });
  }
  assert.deepEqual(planEvidence([ch('scripts/post-deploy-verify.py'), ch('scripts/tests/test_b.py', 'A'), ch('scripts/tests/test_a.py'), ch('scripts/tests/test_gone.py', 'D'), ch('docs/x.md')]),
    { result: 'run', files: ['scripts/tests/test_a.py', 'scripts/tests/test_b.py'] });
  // the packages the tests import come from the image; the file CI installs them from is part of the harness
  assert.equal(classify('scripts/requirements-credential-expiry.txt'), 'harness');
  // the fix behind a Python test is taken out like any other
  assert.deepEqual(fixFiles([ch('scripts/post-deploy-verify.py'), ch('scripts/new.sh', 'A'), ch('scripts/tests/test_a.py'), ch('docs/x.md')]), { restore: ['scripts/post-deploy-verify.py'], remove: ['scripts/new.sh'] });
});

test('evidence: Python tests run offline by one fixed program that loads only the changed files', () => {
  const flag = (args, name) => args[args.indexOf(name) + 1];
  const files = ['scripts/tests/test_a.py', 'scripts/tests/test_deploy_activation_state.py'];
  const run = pythonArgs({ dir: '/tmp/copy', name: 'ev-python', files, uid: 1001, gid: 118 });
  assert.equal(flag(run, '--network'), 'none');
  assert.equal(flag(run, '--cap-drop'), 'ALL');
  assert.equal(flag(run, '--security-opt'), 'no-new-privileges');
  assert.ok(run.includes('--read-only'));
  assert.equal(flag(run, '--user'), '1001:118');
  assert.equal(flag(run, '--workdir'), '/w');
  assert.deepEqual(run.filter((a, i) => run[i - 1] === '--volume'), ['/tmp/copy:/w']);
  assert.deepEqual(run.filter((a, i) => run[i - 1] === '--env'), ['HOME=/tmp', 'CI=true', 'PYTHONDONTWRITEBYTECODE=1']);
  // python3 -c <the program below> <file names>: no pip, no setup.py, no module or path taken from the PR's settings
  assert.deepEqual(run.slice(run.indexOf(SANDBOX_IMAGE)), [SANDBOX_IMAGE, 'python3', '-c', PYTHON_RUNNER, 'test_a.py', 'test_deploy_activation_state.py']);
  for (const never of ['--privileged', '--cap-add', '--env-file', '--pid', '--device', 'pip', 'pytest']) assert.ok(!run.includes(never), never);
  assert.doesNotMatch(run.filter((a) => a !== PYTHON_RUNNER).join(' '), /docker\.sock|GITHUB_|ACTIONS_|TOKEN|--network host/);
  for (const bad of [{ files: [] }, { files: null }, { files: ['scripts/tests/a.test.mjs'] }, { files: ['scripts/tests/test_a.py', '-v'] }, { files: ['scripts/tests/sub/test_a.py'] }, { files: ['scripts/tests/test_*.py'] },
    { files: ['scripts/tests/test_alltrue_mtls_relay.py'] }, { dir: 'rel' }, { name: 'A' }, { uid: '0' }]) {
    assert.throws(() => pythonArgs({ dir: '/tmp/copy', name: 'ev-python', files, uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  }
  // the program: ci.yml's own discovery (same start directory, so the same imports), one file at a time, and one summary
  assert.match(fs.readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8'), /python3 -m unittest discover -s scripts\/tests -p 'test_\*\.py'/);
  assert.match(PYTHON_RUNNER, /defaultTestLoader\.discover\('scripts\/tests', pattern=name\)/);
  assert.match(PYTHON_RUNNER, /sys\.exit\(1 if total\['failed'\] else 0\)/);
  // the image has what the script tests import or call and CI's runner provides
  const df = fs.readFileSync(new URL(`../../${SANDBOX_DOCKERFILE}`, import.meta.url), 'utf8');
  for (const tool of ['python3-yaml', 'openssh-client']) assert.match(df, new RegExp(`apt-get install [^\\n]*\\b${tool}\\b`), tool);
  assert.doesNotMatch(df, /pip install|nginx/);
});

test('evidence: the fixed Python program reports what each file did (run for real: CI and the sandbox image both have python3)', (t) => {
  assert.equal(spawnSync('python3', ['--version']).status, 0, 'python3 is needed to run this test');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'py-runner-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const dir = path.join(root, 'scripts', 'tests');
  fs.mkdirSync(dir, { recursive: true });
  const write = (name, body) => fs.writeFileSync(path.join(dir, name), body);
  const cls = (body) => `import unittest\nclass T(unittest.TestCase):\n${body}\n`;
  write('test_ok.py', cls('    def test_a(self):\n        self.assertEqual(1, 1)\n    def test_b(self):\n        self.assertTrue(True)'));
  write('test_red.py', cls('    def test_a(self):\n        self.assertEqual(1, 2)\n    def test_b(self):\n        pass'));
  write('test_empty.py', '# nothing here\n');
  write('test_skipped.py', cls('    def test_a(self):\n        self.skipTest("no tool")'));
  write('test_broken.py', 'import module_that_is_not_there\n');
  write('test_other.py', cls('    def test_never_asked_for(self):\n        raise SystemExit(3)'));
  const go = (...names) => { const r = spawnSync('python3', ['-c', PYTHON_RUNNER, ...names], { cwd: root, encoding: 'utf8', env: { ...process.env, PYTHONDONTWRITEBYTECODE: '1' } }); return { status: r.status, last: r.stdout.trim().split('\n').at(-1) }; };
  assert.deepEqual(go('test_ok.py'), { status: 0, last: 'review-evidence-python: files=1 tests=2 failed=0 skipped=0 unproven=0' });
  assert.deepEqual(go('test_ok.py', 'test_red.py'), { status: 1, last: 'review-evidence-python: files=2 tests=4 failed=1 skipped=0 unproven=0' });
  assert.deepEqual(go('test_empty.py', 'test_ok.py'), { status: 0, last: 'review-evidence-python: files=2 tests=2 failed=0 skipped=0 unproven=1' });
  assert.deepEqual(go('test_skipped.py'), { status: 0, last: 'review-evidence-python: files=1 tests=1 failed=0 skipped=1 unproven=1' });
  assert.deepEqual(go('test_broken.py'), { status: 1, last: 'review-evidence-python: files=1 tests=1 failed=1 skipped=0 unproven=0' }); // a file that cannot be imported is a failure
  assert.deepEqual(go('test_other.py'), { status: 1, last: 'review-evidence-python: files=1 tests=1 failed=1 skipped=0 unproven=0' }); // a test that tries to end the process
  // what the judge makes of the real output
  const real = (...names) => { const r = spawnSync('python3', ['-c', PYTHON_RUNNER, ...names], { cwd: root, encoding: 'utf8' }); return judgePython({ status: r.status, stdout: r.stdout, stderr: r.stderr, error: null }, names); };
  assert.deepEqual(real('test_ok.py'), { result: 'pass', detail: '2 tests, 2 passed, 0 failed, 0 skipped' });
  assert.deepEqual(real('test_ok.py', 'test_red.py'), { result: 'fail', detail: '4 tests, 3 passed, 1 failed, 0 skipped' });
  assert.deepEqual(real('test_empty.py', 'test_ok.py'), { result: 'unverified', reason: 'no-tests-ran' });
  assert.deepEqual(real('test_skipped.py'), { result: 'unverified', reason: 'no-tests-ran' });
  assert.equal(real('test_broken.py').result, 'fail');
});

test('evidence: judgePython passes only an exit 0 whose summary covers every file with a test that ran', () => {
  const j = (o = {}, files = ['scripts/tests/test_a.py']) => judgePython({ status: 0, stdout: py(), error: null, ...o }, files);
  assert.deepEqual(j(), { result: 'pass', detail: '5 tests, 5 passed, 0 failed, 0 skipped' });
  assert.deepEqual(j({ stdout: py({ tests: 9, skipped: 2, files: 2 }) }, ['a', 'b']), { result: 'pass', detail: '9 tests, 7 passed, 0 failed, 2 skipped' });
  assert.deepEqual(j({ status: 1, stdout: py({ failed: 2 }) }), { result: 'fail', detail: '5 tests, 3 passed, 2 failed, 0 skipped' });
  assert.deepEqual(j({ status: 1, stdout: py({ tests: 1, failed: 3 }) }), { result: 'fail', detail: '1 tests, 0 passed, 3 failed, 0 skipped' }); // class-level errors can outnumber tests
  assert.equal(j({ status: 1, stdout: py({ failed: 1, unproven: 1, files: 2 }) }, ['a', 'b']).result, 'fail'); // a real failure beside an empty file is a failure
  const no = (o, reason, files) => assert.deepEqual(j(o, files), { result: 'unverified', reason }, reason);
  no({ stdout: py({ unproven: 1 }) }, 'no-tests-ran');
  no({ stdout: py({ tests: 0 }) }, 'no-tests-ran');
  no({ stdout: py({ tests: 3, skipped: 3 }) }, 'no-tests-ran');
  no({ stdout: py({ failed: 1 }) }, 'inconsistent-summary'); // a failure in a green exit
  no({ status: 1 }, 'inconsistent-summary'); // a red exit without a failure in the summary
  no({ stdout: py({ files: 1 }) }, 'inconsistent-summary', ['a', 'b']); // fewer files than were asked for
  no({ stdout: py({ files: 3 }) }, 'inconsistent-summary', ['a', 'b']);
  no({}, 'inconsistent-summary', null);
  no({ stdout: 'Ran 5 tests in 0.1s\n\nOK\n' }, 'no-test-summary'); // unittest's own text is not the summary
  no({ stdout: '' }, 'no-test-summary');
  no({ status: 1, stdout: 'Traceback (most recent call last):\n' }, 'no-test-summary'); // the program died before its summary
  no({ stdout: ' review-evidence-python: files=1 tests=5 failed=0 skipped=0 unproven=0\n' }, 'no-test-summary');
  no({ stdout: 'review-evidence-python: files=1 tests=5 failed=0 skipped=0\n' }, 'no-test-summary');
  // text a test printed earlier cannot replace the real, later summary
  assert.equal(j({ status: 1, stdout: `${py()}${py({ failed: 1 })}` }).result, 'fail');
  no({ stdout: `${py()}${py({ unproven: 1 })}` }, 'no-tests-ran');
  for (const status of [2, 125, 126, 127, 137, null, undefined, '0']) no({ status }, 'sandbox-error');
  no({ error: { code: 'ETIMEDOUT' } }, 'sandbox-timeout');
  no({ error: { code: 'ENOBUFS' } }, 'sandbox-output-too-large');
  no({ error: { code: 'ENOENT' } }, 'sandbox-error');
  assert.deepEqual(judgePython(null, ['a']), { result: 'unverified', reason: 'sandbox-error' });
});

test('evidence: a change with a Python test runs it, names it in the line and needs it red without the fix', (t) => {
  const { git, commit } = repo(t);
  const head = commit({ 'scripts/post-deploy-verify.py': 'X = 1\n', 'scripts/tests/test_deploy.py': '# x\n', 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing });
  const calls = [];
  const out = { node: { status: 0, stdout: tap(), error: null }, python: { status: 0, stdout: py(), error: null } };
  const redPy = { status: 1, stdout: py({ failed: 1 }), error: null };
  const run = (results, back = { ...out, python: redPy }) => { calls.length = 0; return gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: (files, kind, revert) => { calls.push(revert ? [kind, files, 'reverted'] : [kind, files]); return (revert ? back : results)[kind]; } }); };
  const all = run(out);
  assert.equal(all.result, 'pass');
  assert.equal(all.line, `Evidence (isolated run ${RUN}, head ${head}): tests=pass; node --test on 1 changed test file(s): 3 tests, 3 passed, 0 failed, 0 skipped; python unittest on 1 changed test file(s): 5 tests, 5 passed, 0 failed, 0 skipped; revert-to-red=red (node --test green, python unittest red)`);
  assert.match(all.line, /^[A-Za-z0-9 ():;=,.-]+$/);
  const each = [['node', ['scripts/tests/lib.test.mjs']], ['python', ['scripts/tests/test_deploy.py']]];
  assert.deepEqual(calls, [...each, ...each.map((c) => [...c, 'reverted'])]);
  assert.equal(run({ ...out, python: redPy }).result, 'fail');
  assert.deepEqual(calls, each);
  const stayed = run(out, out);
  assert.deepEqual([stayed.result, stayed.reason], ['unverified', 'revert-stayed-green']);
  const empty = run({ ...out, python: { status: 0, stdout: py({ unproven: 1 }), error: null } });
  assert.deepEqual([empty.result, empty.reason], ['unverified', 'no-tests-ran']);
  // each suite is judged by its own reader
  assert.equal(run({ ...out, python: out.node }).reason, 'no-test-summary');
  assert.equal(run({ ...out, node: out.python }).reason, 'no-test-summary');
  // the summary must cover the files that were asked for
  assert.equal(run({ ...out, python: { status: 0, stdout: py({ files: 2 }), error: null } }).reason, 'inconsistent-summary');
});

test('evidence: runSuite for Python runs the one offline command on the copy and cleans up', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'suite-python-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const prDir = path.join(root, 'pr');
  fs.mkdirSync(path.join(prDir, 'scripts', 'tests'), { recursive: true });
  fs.writeFileSync(path.join(prDir, 'scripts', 'tests', 'test_a.py'), '');
  const tmpRoot = path.join(root, 'tmp');
  fs.mkdirSync(tmpRoot);
  const suite = (respond = () => ({ status: 0, stdout: py(), error: null }), revert) => {
    const calls = [];
    let result, thrown;
    try { result = runSuite({ kind: 'python', files: ['scripts/tests/test_a.py'], revert, prDir, tmpRoot, user: { uid: 1, gid: 1 }, tag: 'review-evidence-9', image: () => true, docker: (args) => { calls.push(args); return respond(args); }, readHead: () => { throw new Error('not needed'); }, sleep: () => {} }); } catch (e) { thrown = e; }
    return { result, thrown, runs: calls.filter((a) => a[0] === 'run'), removed: calls.filter((a) => a[0] === 'rm').map((a) => a[2]), left: fs.readdirSync(tmpRoot) };
  };
  const good = suite();
  assert.equal(judgePython(good.result, ['scripts/tests/test_a.py']).result, 'pass');
  assert.equal(good.runs.length, 1);
  assert.deepEqual(good.runs[0].slice(good.runs[0].indexOf(SANDBOX_IMAGE) + 1), ['python3', '-c', PYTHON_RUNNER, 'test_a.py']);
  assert.equal(good.runs[0][good.runs[0].indexOf('--network') + 1], 'none');
  assert.notEqual(good.runs[0][good.runs[0].indexOf('--volume') + 1].split(':')[0], prDir); // a copy, never the checkout
  assert.deepEqual([good.removed.length, good.left.length], [2, 0]);
  // the fix is taken out first, in its own containers, then the same command
  const back = suite(undefined, { base: H, restore: ['scripts/post-deploy-verify.py'], remove: ['scripts/new.sh'] });
  assert.deepEqual(back.runs.map((a) => a[a.indexOf(SANDBOX_IMAGE) + 1]), ['rm', 'git', 'python3']);
  const threw = suite((args) => { if (args.includes('python3')) throw new Error('docker vanished'); return { status: 0, stdout: '', error: null }; });
  assert.match(String(threw.thrown), /docker vanished/);
  assert.deepEqual([threw.removed.length, threw.left.length], [2, 0]);
  const timedOut = suite((args) => (args.includes('python3') ? { status: null, stdout: '', error: { code: 'ETIMEDOUT' } } : { status: 0, stdout: '', error: null }));
  assert.equal(judgePython(timedOut.result, ['scripts/tests/test_a.py']).reason, 'sandbox-timeout');
  assert.deepEqual([timedOut.removed.length, timedOut.left.length], [2, 0]);
  assert.equal(runSuite({ kind: 'python', files: ['scripts/tests/test_a.py'], prDir, tmpRoot, user: { uid: 1, gid: 1 }, tag: 'review-evidence-9', image: () => false, docker: () => { throw new Error('must not run'); }, readHead: () => '', sleep: () => {} }).status, 125);
});
