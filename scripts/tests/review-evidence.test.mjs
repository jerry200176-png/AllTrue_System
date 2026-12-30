// ABOUTME: Tests for the isolated test evidence behind an R3/T3 Claude App review (#6872): what is run, how it is judged,
// ABOUTME: how the result is bound to the review comment, the verdict job and the review gate, and the workflow contract.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { MAX_TEST_FILES, SANDBOX_IMAGE, classify, evidenceLine, gatherEvidence, judge, parseChanges, planEvidence, readTap, safeLog, sandboxArgs } from '../../.github/scripts/review-evidence.mjs';
import { CLAUDE_APP, CLAUDE_EVIDENCE_JOB, CLAUDE_LOGIN, CLAUDE_REVIEW_JOB, CLAUDE_REVIEW_WORKFLOW, CODEX_LOGIN, bindRuns, claudeRunMarker, claudeRunTitle, evidenceRunOk, gateMarker, reviewGate, reviewMarker } from '../../.github/scripts/review-gate.mjs';
import { decideReview, verifyOutcome } from '../../.github/scripts/claude-review.mjs';

const H = 'a'.repeat(40);
const RUN = 4242;
const OWNER = 'jerry200176-png';
const REPO_NAME = 'o/r';
const T0 = '2026-12-24T01:00:00Z';
const ch = (path, status = 'M') => ({ status, path });

// --- what counts as a test, a fix, a document or a file that decides how tests run ---
test('evidence: classify sorts changed paths by what they are, by path alone', () => {
  const kinds = {
    'scripts/tests/land-queue.test.mjs': 'test:node', 'scripts/ci/gov.test.mjs': 'test:node', '.github/scripts/x.test.mjs': 'test:node',
    'backend/tests/Feature/BillingTest.php': 'test:other', 'backend/tests/TestCase.php': 'test:other', 'frontend/src/a.spec.js': 'test:other',
    'frontend/src/a.test.ts': 'test:other', 'frontend/e2e/login.spec.js': 'test:other', 'frontend/e2e-fullstack/origins.js': 'test:other',
    'scripts/tests/test_x.py': 'test:other', 'scripts/tests/y.test.sh': 'test:other', 'scripts/tests/odd name.test.mjs': 'test:other',
    'scripts/tests/a$(id).test.mjs': 'test:other', 'tools/z.test.mjs': 'test:other',
    'package.json': 'harness', 'package-lock.json': 'harness', '.npmrc': 'harness', '.node-version': 'harness', '.nvmrc': 'harness',
    'docs/sop/MERGE_SOP.md': 'doc', 'README.md': 'doc', 'docs/changes/x.yml': 'doc', 'backend/README.md': 'doc',
    '.github/scripts/review-gate.mjs': 'fix', '.github/workflows/ci.yml': 'fix', 'backend/app/Models/User.php': 'fix', 'frontend/package.json': 'fix',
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
  no([fix, t1, ch('backend/tests/Feature/BillingTest.php')], 'unsupported-tests'); // one test that cannot be run leaves the whole change unverified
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
  assert.match(SANDBOX_IMAGE, /^node:22-bookworm@sha256:[0-9a-f]{64}$/);
  for (const bad of [{ dir: 'relative' }, { dir: '/tmp/a:b' }, { files: [] }, { files: ['--flag.test.mjs'] }, { files: ['backend/tests/XTest.php'] }, { name: 'a b' }, { uid: 'root' }, { gid: undefined }]) {
    assert.throws(() => sandboxArgs({ dir: '/tmp/copy', name: 'ev-1', files: ['scripts/tests/a.test.mjs'], uid: 1, gid: 1, ...bad }), JSON.stringify(bad));
  }
});

test('evidence: the evidence line is one plain line naming the run, the exact head and the result', () => {
  const line = evidenceLine({ runId: RUN, head: H, result: 'pass', files: 2, detail: '3 tests, 3 passed, 0 failed, 0 skipped' });
  assert.equal(line, `Evidence (isolated run ${RUN}, head ${H}): tests=pass; node --test on 2 changed test file(s): 3 tests, 3 passed, 0 failed, 0 skipped; revert-to-red=not-run`);
  assert.equal(evidenceLine({ runId: RUN, head: H, result: 'fail', files: 1, detail: '3 tests, 2 passed, 1 failed, 0 skipped' }),
    `Evidence (isolated run ${RUN}, head ${H}): tests=fail; node --test on 1 changed test file(s): 3 tests, 2 passed, 1 failed, 0 skipped; revert-to-red=not-run`);
  assert.equal(evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'docs-only' }),
    `Evidence (isolated run ${RUN}, head ${H}): tests=unverified; reason=docs-only; revert-to-red=not-run`);
  for (const l of [line, evidenceLine({ runId: RUN, head: H, result: 'unverified', reason: 'x' })]) assert.match(l, /^[A-Za-z0-9 ():;=,.-]+$/); // safe inside a quoted shell argument
  // nothing but the three results, and no free text from the PR
  for (const bad of [{ result: 'maybe' }, { result: 'pass', detail: 'x`y' }, { result: 'pass', detail: undefined }, { result: 'unverified', reason: 'a b' }, { result: 'unverified' }, { head: 'abc' }, { runId: 'x' }, { result: 'pass', files: 0 }]) {
    assert.throws(() => evidenceLine({ runId: RUN, head: H, result: 'pass', files: 1, detail: '1 tests, 1 passed, 0 failed, 0 skipped', ...bad }), JSON.stringify(bad));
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
  write('scripts/lib.mjs', 'export const twice = (n) => n + n;\n');
  write('docs/a.md', 'a\n');
  git('add', '-A'); git('commit', '-qm', 'base');
  git('update-ref', 'refs/remotes/origin/main', 'HEAD');
  git('checkout', '-qb', 'feat/x');
  const commit = (files) => { for (const [rel, text] of Object.entries(files)) write(rel, text); git('add', '-A'); git('commit', '-qm', 'change'); return git('rev-parse', 'HEAD').trim(); };
  const direct = (files) => { try { return { status: 0, stdout: execFileSync(process.execPath, ['--test', '--test-reporter=tap', ...files], { cwd: dir, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { PATH: process.env.PATH } }), error: null }; } catch (e) { return { status: e.status, stdout: e.stdout, error: e.status === null ? e : null }; } };
  return { git, commit, direct };
}
const passing = "import test from 'node:test';\nimport assert from 'node:assert/strict';\nimport { twice } from '../lib.mjs';\ntest('twice', () => assert.equal(twice(2), 4));\n";

test('evidence: gatherEvidence runs the changed tests of the exact head and reports pass, fail or why it could not tell', (t) => {
  const { git, commit, direct } = repo(t);
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n', 'scripts/tests/lib.test.mjs': passing });
  const run = (o = {}) => gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: direct, ...o });
  const good = run();
  assert.equal(good.result, 'pass');
  assert.equal(good.line, `Evidence (isolated run ${RUN}, head ${head}): tests=pass; node --test on 1 changed test file(s): 1 tests, 1 passed, 0 failed, 0 skipped; revert-to-red=not-run`);
  // the sandbox gets exactly the planned files
  let seen;
  run({ sandbox: (files) => { seen = files; return direct(files); } });
  assert.deepEqual(seen, ['scripts/tests/lib.test.mjs']);
  // the checkout must be the head the review is for
  const moved = run({ head: 'b'.repeat(40) });
  assert.deepEqual([moved.result, moved.reason], ['unverified', 'head-mismatch']);
  assert.match(moved.line, new RegExp(`head ${'b'.repeat(40)}\\): tests=unverified; reason=head-mismatch`));
  assert.equal(run({ head: 'abc' }).line, '');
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
  const empty = commit({ 'scripts/tests/lib.test.mjs': '// no tests\n' });
  assert.equal(gatherEvidence({ head: empty, runId: RUN, base: 'main', git, sandbox: direct }).reason, 'no-tests-ran');
  const docs = commit({ 'scripts/tests/lib.test.mjs': passing, 'package.json': '{"type":"module"}\n' });
  const harness = gatherEvidence({ head: docs, runId: RUN, base: 'main', git, sandbox: (f) => { ran++; return direct(f); } });
  assert.deepEqual([harness.result, harness.reason, ran], ['unverified', 'harness-changed', 0]); // nothing from the PR ran
});

test('evidence: a PR that changes no test is unverified without starting the sandbox', (t) => {
  const { git, commit } = repo(t);
  const head = commit({ 'scripts/lib.mjs': 'export const twice = (n) => 2 * n;\n' });
  const never = () => { throw new Error('must not run'); };
  assert.equal(gatherEvidence({ head, runId: RUN, base: 'main', git, sandbox: never }).reason, 'no-test-changed');
  const docs = commit({ 'scripts/lib.mjs': 'export const twice = (n) => n + n;\n', 'docs/a.md': 'b\n' });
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
  const line = evidenceLine({ runId: RUN, head: H, result: 'pass', files: 1, detail: '3 tests, 3 passed, 0 failed, 0 skipped' });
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
  for (const evidence of [bad('fail'), bad('unverified', 'docs-only'), { result: '', line: '' }, { result: undefined, line: undefined }, undefined, null, { result: 'PASS', line }, { result: 'pass', line: '' }, { result: 'pass', line: line.replace(H, 'b'.repeat(40)) }]) {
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
