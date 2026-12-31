// ABOUTME: Runs the test files an R3/T3 PR changed (control-plane node tests, backend PHPUnit, frontend vitest), on its exact head, inside a container without network or secrets,
// ABOUTME: and reports pass / fail / unverified for claude-review.yml. Runs from the default branch only (#6872).
// Trust model: this script, its test command and its list of files come from the default branch. The PR head is data:
// it is read with git (never executed on the runner) and executed only inside the sandbox, on a throwaway copy. The
// result is this step's output, written out here, outside the container; no file the PR's code can write is read back.
// What it cannot rule out: a test file written to pass whatever the code does. That stays with the reviewer.
// Reverse acceptance: once the changed tests pass on the head, the same tests are run again on a copy in which every
// changed file that is not a test, a document or a harness file (the fix) is back at its merge-base version. At least
// one suite must then fail; if all still pass, the tests do not depend on the fix and the result is `unverified`.
// result: `pass` (every changed test file ran and passed, and failed without the fix), `fail` (the run exited with failures) or `unverified`
// (nothing could be proven: no test changed, tests of a kind this script cannot run, a changed harness file, a
// sandbox problem). Only `pass` lets an R3/T3 Claude App review count in review-gate.mjs.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

export const MAX_TEST_FILES = 40;
// Built on the runner from SANDBOX_DOCKERFILE (default branch; every base pinned by digest): PHP 8.2 with the extensions
// CI installs, Node 22, and the tools the tests call (git, jq, python3, composer). The plain node image lacked jq and
// php, which four control-plane test files need.
export const SANDBOX_IMAGE = 'review-evidence-sandbox:local';
export const SANDBOX_DOCKERFILE = '.github/docker/review-evidence.Dockerfile';
// The same MySQL 8.0 as ci.yml's service, pinned by digest. It gets no network at all; PHPUnit joins its loopback.
export const MYSQL_IMAGE = 'mysql:8.0@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b';
const SHA40 = /^[0-9a-f]{40}$/;
const NODE_TEST = /^(scripts|\.github\/scripts)\/[A-Za-z0-9_./-]+\.test\.mjs$/;
// The two suites backend/phpunit.xml runs. Other files under backend/tests (base classes, helpers) are not run here.
const PHP_TEST = /^backend\/tests\/(Unit|Feature)\/[A-Za-z0-9_/]+Test\.php$/;
// Files that decide how a suite behaves: a PR that changes one could change what a run means.
const HARNESS = ['package.json', 'package-lock.json', '.npmrc', '.node-version', '.nvmrc',
  'backend/phpunit.xml', 'backend/composer.json', 'backend/composer.lock', 'backend/tests/bootstrap.php', 'backend/.env.example',
  'frontend/package.json', 'frontend/package-lock.json', 'frontend/vitest.config.js', 'frontend/.npmrc',
  'scripts/requirements-credential-expiry.txt'];
// The two globs of frontend/vitest.config.js: component and composable tests under a __tests__ directory. Other
// frontend tests (plain-node files under src/lib, files listed one by one in the config, Playwright) are not run here.
// The script tests ci.yml discovers: `python3 -m unittest discover -s scripts/tests -p 'test_*.py'` (top level only).
const PYTHON_TEST = /^scripts\/tests\/test_[A-Za-z0-9_]+\.py$/;
// Script tests the sandbox cannot run: NGINX will not start without the capabilities every container here drops, so
// this file would fail for a reason that says nothing about the PR. A change to it stays `unsupported-tests`.
export const PYTHON_UNRUNNABLE = ['scripts/tests/test_alltrue_mtls_relay.py'];
const VITEST_TEST = /^frontend\/src\/(components|composables)\/(?:[A-Za-z0-9_.-]+\/)*__tests__\/(?:[A-Za-z0-9_.-]+\/)*[A-Za-z0-9_.-]+\.test\.js$/;

// By path alone. `test:node`, `test:phpunit`, `test:vitest` and `test:python` are what this script can run; `test:other` is a test it
// cannot run yet; `test:support` is backend test code that is not a test itself (base classes, fixtures, workers): it
// stays at the PR's version, is not run by itself and does not stop the changed tests from being run; `fix` is every
// other file that is not a document (the files a reverse acceptance run would take back out).
export function classify(p) {
  if (HARNESS.includes(p)) return 'harness';
  if (NODE_TEST.test(p)) return 'test:node';
  if (PHP_TEST.test(p)) return 'test:phpunit';
  if (VITEST_TEST.test(p)) return 'test:vitest';
  if (PYTHON_TEST.test(p) && !PYTHON_UNRUNNABLE.includes(p)) return 'test:python';
  if (/^backend\/tests\/.+\.php$/.test(p) && !/Test\.php$/.test(p)) return 'test:support';
  if (/^(backend\/tests|scripts\/tests|tests)\//.test(p) || /^frontend\/e2e[^/]*\//.test(p) || /\.(test|spec)\.[a-z]+$/.test(p) || /(^|\/)test_[^/]*\.py$/.test(p)) return 'test:other';
  if (/^docs\//.test(p) || /\.md$/.test(p)) return 'doc';
  return 'fix';
}

// stdout of `git diff --name-status --no-renames -z` -> [{status, path}], or null when it is not exactly that.
export function parseChanges(z) {
  if (typeof z !== 'string' || !z.endsWith('\0')) return null;
  const parts = z.slice(0, -1).split('\0');
  if (parts.length % 2) return null;
  const out = [];
  for (let i = 0; i < parts.length; i += 2) {
    if (!/^[AMDT]$/.test(parts[i]) || !parts[i + 1]) return null;
    out.push({ status: parts[i], path: parts[i + 1] });
  }
  return out;
}

const unverified = (reason) => ({ result: 'unverified', reason });

export const MAX_FIX_FILES = 500;
// changes: parseChanges() output. -> {restore, remove}: the paths a reverse acceptance takes back to the merge base
// (changed or deleted by the PR: checked out from the base) and the paths it deletes (added by the PR). null when the
// changes are unreadable.
export function fixFiles(changes) {
  if (!Array.isArray(changes) || changes.some((c) => !c || typeof c.path !== 'string' || !c.path || !/^[AMDT]$/.test(c.status ?? ''))) return null;
  const fix = changes.filter((c) => classify(c.path) === 'fix');
  const paths = (keep) => [...new Set(fix.filter(keep).map((c) => c.path))].sort();
  return { restore: paths((c) => c.status !== 'A'), remove: paths((c) => c.status === 'A') };
}

// changes: parseChanges() output. -> {result: 'run', files} or {result: 'unverified', reason}.
export function planEvidence(changes) {
  if (!Array.isArray(changes) || !changes.length
    || changes.some((c) => !c || typeof c.path !== 'string' || !c.path || !/^[AMDT]$/.test(c.status ?? ''))) return unverified('unreadable-diff');
  const kinds = changes.map((c) => ({ ...c, kind: classify(c.path) }));
  if (kinds.some((c) => c.kind === 'harness')) return unverified('harness-changed');
  if (kinds.every((c) => c.kind === 'doc')) return unverified('docs-only');
  const tests = kinds.filter((c) => c.kind.startsWith('test:') && c.kind !== 'test:support' && c.status !== 'D');
  if (!tests.length) return unverified('no-test-changed');
  if (tests.some((c) => c.kind === 'test:other')) return unverified('unsupported-tests');
  const files = [...new Set(tests.map((c) => c.path))].sort();
  if (files.length > MAX_TEST_FILES) return unverified('too-many-test-files');
  return { result: 'run', files };
}

const NAME = /^[a-z0-9-]+$/;
function checked({ dir, name, uid, gid }) {
  if (typeof dir !== 'string' || !path.isAbsolute(dir) || /[:,\s]/.test(dir)) throw new Error('sandbox dir must be an absolute path without separators');
  if (!NAME.test(name || '')) throw new Error('sandbox name');
  if (!Number.isInteger(uid) || !Number.isInteger(gid)) throw new Error('sandbox user');
}
// What every container that touches the PR copy shares: no capabilities, the runner's unprivileged user, only the copy mounted.
const confined = ({ dir, name, uid, gid }) => ['run', '--rm', '--name', name, '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
  '--tmpfs', '/tmp:rw,exec,nosuid,size=1g', '--pids-limit', '512', '--memory', '4g', '--user', `${uid}:${gid}`, '--volume', `${dir}:/w`];

// The docker arguments for one run. dir: absolute path of the throwaway copy of the PR head.
export function sandboxArgs({ dir, name, files, uid, gid }) {
  checked({ dir, name, uid, gid });
  if (!Array.isArray(files) || !files.length || files.some((f) => !NODE_TEST.test(f))) throw new Error('sandbox files');
  return [...confined({ dir, name, uid, gid }), '--network', 'none', '--read-only', '--env', 'HOME=/tmp', '--env', 'CI=true', '--workdir', '/w',
    SANDBOX_IMAGE, 'node', '--test', '--test-reporter=tap', ...files];
}

// A repository-relative path as git prints it: never absolute, never climbing out.
const inside = (f) => typeof f === 'string' && f !== '' && !path.isAbsolute(f) && !f.split('/').includes('..');
const offline = ({ dir, name, uid, gid }) => [...confined({ dir, name, uid, gid }), '--network', 'none', '--read-only', '--env', 'HOME=/tmp', '--workdir', '/w', SANDBOX_IMAGE];

// Reverse acceptance, step 1: delete the files the PR added. Run inside the sandbox on the copy; `--` ends the options.
export function removeArgs({ dir, name, uid, gid, remove }) {
  checked({ dir, name, uid, gid });
  if (!Array.isArray(remove) || !remove.length || !remove.every(inside)) throw new Error('paths to remove');
  return [...offline({ dir, name, uid, gid }), 'rm', '-f', '--', ...remove];
}

// Reverse acceptance, step 2: check the merge-base version of the changed and deleted files out over the copy.
// --literal-pathspecs: a file name is never read as pathspec magic. Git runs inside the sandbox, on the copy's own
// .git, so nothing here touches the checkout the runner reads.
export function revertArgs({ dir, name, uid, gid, base, restore }) {
  checked({ dir, name, uid, gid });
  if (!SHA40.test(base || '')) throw new Error('merge base');
  if (!Array.isArray(restore) || !restore.length || !restore.every(inside)) throw new Error('paths to restore');
  return [...offline({ dir, name, uid, gid }), 'git', '--literal-pathspecs', 'checkout', base, '--', ...restore];
}

// `docker build` of the sandbox image. The context is the Dockerfile's own directory on the default branch.
export function buildArgs(dockerfile) {
  if (typeof dockerfile !== 'string' || !path.isAbsolute(dockerfile) || /\s/.test(dockerfile)) throw new Error('sandbox Dockerfile path');
  return ['build', '--quiet', '--tag', SANDBOX_IMAGE, '--file', dockerfile, path.dirname(dockerfile)];
}

// The throwaway database: no network, data in memory, the fixed non-secret credentials of backend/phpunit.xml.
export function mysqlArgs({ name }) {
  if (!NAME.test(name || '')) throw new Error('database name');
  return ['run', '--detach', '--name', name, '--network', 'none', '--tmpfs', '/var/lib/mysql:rw,size=2g',
    '--env', 'MYSQL_ROOT_PASSWORD=root', '--env', 'MYSQL_DATABASE=AllTrue_test', '--env', 'MYSQL_USER=admin', '--env', 'MYSQL_PASSWORD=ci-ephemeral', MYSQL_IMAGE];
}

// Lets the test user create the per-worker databases, as ci.yml does. Run in the database container as its root user:
// no PR code is involved, and the grant covers only schemas named AllTrue_test*.
export function grantArgs({ db }) {
  if (!NAME.test(db || '')) throw new Error('database name');
  return ['exec', db, 'mysql', '-uroot', '-proot', '-e', "GRANT ALL PRIVILEGES ON `AllTrue\\_test%`.* TO 'admin'@'%'; FLUSH PRIVILEGES;"];
}

// Downloads the packages the lock file names. The one step with network, kept apart from the PR: `dir` is a directory
// holding composer.json and composer.lock only (unchanged files, or planEvidence said harness-changed); the PR copy
// is not mounted. No script, no plugin and no autoloader: nothing but composer's own download and unpack runs.
export function composerArgs({ dir, name, uid, gid }) {
  checked({ dir, name, uid, gid });
  return [...confined({ dir, name, uid, gid }), '--env', 'HOME=/tmp', '--workdir', '/w',
    SANDBOX_IMAGE, 'composer', 'install', '--no-scripts', '--no-plugins', '--no-autoloader', '--no-interaction', '--prefer-dist', '--no-progress'];
}

// Builds the class map over the PR copy once the downloaded packages are copied in. No network, no script, no plugin.
export function autoloadArgs({ dir, name, uid, gid }) {
  checked({ dir, name, uid, gid });
  return [...confined({ dir, name, uid, gid }), '--network', 'none', '--read-only', '--env', 'HOME=/tmp', '--workdir', '/w/backend',
    SANDBOX_IMAGE, 'composer', 'dump-autoload', '--no-scripts', '--no-plugins', '--optimize', '--no-interaction'];
}

// PHPUnit on the listed files (phpunit.evidence.xml, see phpunitConfig), started the way ci.yml starts a shard:
// paratest with Laravel's ParallelRunner, one database per worker (AllTrue_test_test_N). Some tests only hold under
// that runner (they assert the worker database name), so a plain `phpunit` run would fail them falsely.
// It joins the database container's network namespace, which holds a loopback and nothing else: 127.0.0.1:3306 is
// the throwaway MySQL, and no other host exists.
// No migrate command is run: the tests build their own schema (RefreshDatabase) in those databases.
// GITHUB_ACTIONS=true is the literal ci.yml runs under: tests/bootstrap.php otherwise takes a local-developer file lock
// that deadlocks tests run in a separate process. It is a fixed word, not a value taken from the runner.
export function phpunitArgs({ dir, name, db, uid, gid }) {
  checked({ dir, name, uid, gid });
  if (!NAME.test(db || '')) throw new Error('database name');
  return [...confined({ dir, name, uid, gid }), '--network', `container:${db}`, '--read-only',
    '--env', 'HOME=/tmp', '--env', 'CI=true', '--env', 'GITHUB_ACTIONS=true', '--env', 'APP_ENV=testing', '--env', 'LARAVEL_PARALLEL_TESTING=1', '--workdir', '/w/backend',
    SANDBOX_IMAGE, 'php', 'vendor/bin/paratest', '--configuration=phpunit.evidence.xml', '--runner=\\Illuminate\\Testing\\ParallelRunner', '--processes=4', '--no-coverage', '--colors=never'];
}

// backend/phpunit.xml with its <testsuites> replaced by the listed files (the way ci.yml builds a shard config).
export function phpunitConfig(xml, files) {
  if (typeof xml !== 'string' || xml.split('<testsuites>').length !== 2 || xml.split('</testsuites>').length !== 2) throw new Error('phpunit.xml: expected one <testsuites> block');
  if (!Array.isArray(files) || !files.length || files.some((f) => !PHP_TEST.test(f))) throw new Error('phpunit files');
  const suite = `<testsuites><testsuite name="Evidence">${files.map((f) => `<file>./${f.slice('backend/'.length)}</file>`).join('')}</testsuite></testsuites>`;
  return xml.replace(/<testsuites>[\s\S]*?<\/testsuites>/, () => suite);
}

// Writes a file this script owns into the PR copy. The PR may have put a link under that name: the name is removed
// first (no PR code is running yet, so nothing can put it back), so the write never follows a link out of the copy;
// the directory must be a real one.
export function placeFile(target, text) {
  if (!fs.lstatSync(path.dirname(target)).isDirectory()) throw new Error(`${path.dirname(target)} is not a plain directory`);
  fs.rmSync(target, { force: true });
  fs.writeFileSync(target, text);
}

// The runner's final TAP summary, or null unless every count is there. A test file's own output comes before it.
export function readTap(out) {
  if (typeof out !== 'string') return null;
  const n = {};
  for (const key of ['tests', 'pass', 'fail', 'cancelled', 'skipped']) {
    const all = [...out.matchAll(new RegExp(`^# ${key} (\\d+)$`, 'gm'))];
    if (!all.length) return null;
    n[key] = Number(all.at(-1)[1]);
  }
  return n;
}

// run: {status, stdout, error} of the sandbox process; files: the planned test files. The exit code decides; the
// summary must agree with a pass. A file that defines no test is reported by the runner as one passing test named
// after the file: that proves nothing, so it is not a pass. That includes a script of top-level assertions without
// any test(): the runner cannot show that one of its assertions ran, and the file's source is not evidence.
export function judge(run, files = []) {
  if (!run || typeof run !== 'object') return unverified('sandbox-error');
  if (run.error?.code === 'ETIMEDOUT') return unverified('sandbox-timeout');
  if (run.error?.code === 'ENOBUFS') return unverified('sandbox-output-too-large');
  if (run.error || (run.status !== 0 && run.status !== 1)) return unverified('sandbox-error'); // docker itself: 125-127, killed, not started
  const tap = readTap(run.stdout);
  if (!tap) return unverified('no-test-summary');
  const detail = `${tap.tests} tests, ${tap.pass} passed, ${tap.fail} failed, ${tap.skipped} skipped`;
  if (run.status === 1) return { result: 'fail', detail };
  const empty = (f) => run.stdout.split('\n').some((l) => /^ok \d+ - /.test(l) && l.replace(/^ok \d+ - /, '') === f);
  if (tap.pass === 0 || !Array.isArray(files) || files.some(empty)) return unverified('no-tests-ran');
  if (tap.fail !== 0 || tap.cancelled !== 0) return unverified('inconsistent-summary');
  return { result: 'pass', detail };
}

// The program every Python run executes: ci.yml's own discovery (same start directory, so the same imports), one changed
// file at a time, and one summary line this script reads. `unproven` counts files in which no test passed and none
// failed: a file without a test, or one whose tests were all skipped. A file that cannot be imported is a failed test.
export const PYTHON_RUNNER = `import sys, unittest
total = dict(files=0, tests=0, failed=0, skipped=0, unproven=0)
for name in sys.argv[1:]:
    suite = unittest.defaultTestLoader.discover('scripts/tests', pattern=name)
    result = unittest.TextTestRunner(stream=sys.stdout, verbosity=1).run(suite)
    failed = len(result.failures) + len(result.errors) + len(result.unexpectedSuccesses)
    skipped = len(result.skipped) + len(result.expectedFailures)
    total['files'] += 1
    total['tests'] += result.testsRun
    total['failed'] += failed
    total['skipped'] += skipped
    if failed == 0 and result.testsRun - skipped <= 0:
        total['unproven'] += 1
print('review-evidence-python: ' + ' '.join(k + '=' + str(v) for k, v in total.items()), flush=True)
sys.exit(1 if total['failed'] else 0)
`;

// Without network, on the copy. The packages the tests import (PyYAML) and the tools they call are in the image:
// nothing is installed here and no file of the PR decides how the run is started.
export function pythonArgs({ dir, name, files, uid, gid }) {
  checked({ dir, name, uid, gid });
  if (!Array.isArray(files) || !files.length || files.some((f) => !PYTHON_TEST.test(f) || PYTHON_UNRUNNABLE.includes(f))) throw new Error('python files');
  return [...confined({ dir, name, uid, gid }), '--network', 'none', '--read-only', '--env', 'HOME=/tmp', '--env', 'CI=true', '--env', 'PYTHONDONTWRITEBYTECODE=1', '--workdir', '/w',
    SANDBOX_IMAGE, 'python3', '-c', PYTHON_RUNNER, ...files.map((f) => f.slice('scripts/tests/'.length))];
}

// run: the sandbox process; files: the planned files. The exit code decides; the program's last summary line must
// agree with it and cover every file that was asked for.
export function judgePython(run, files) {
  if (!run || typeof run !== 'object') return unverified('sandbox-error');
  if (run.error?.code === 'ETIMEDOUT') return unverified('sandbox-timeout');
  if (run.error?.code === 'ENOBUFS') return unverified('sandbox-output-too-large');
  if (run.error || (run.status !== 0 && run.status !== 1)) return unverified('sandbox-error');
  const last = typeof run.stdout === 'string' ? [...run.stdout.matchAll(/^review-evidence-python: files=(\d+) tests=(\d+) failed=(\d+) skipped=(\d+) unproven=(\d+)$/gm)].at(-1) : null;
  if (!last) return unverified('no-test-summary');
  const [count, tests, failed, skipped, unproven] = last.slice(1).map(Number);
  if (!Array.isArray(files) || count !== files.length || (run.status === 1) !== (failed > 0)) return unverified('inconsistent-summary');
  const passed = Math.max(0, tests - failed - skipped);
  const detail = `${tests} tests, ${passed} passed, ${failed} failed, ${skipped} skipped`;
  if (run.status === 1) return { result: 'fail', detail };
  if (unproven > 0 || passed === 0) return unverified('no-tests-ran');
  return { result: 'pass', detail };
}

// The packages frontend/package-lock.json names. Network, kept apart from the PR like composerArgs: `dir` holds the
// two manifests only. --ignore-scripts: no package's install script runs (none is needed to run the unit tests).
export function npmArgs({ dir, name, uid, gid }) {
  checked({ dir, name, uid, gid });
  return [...confined({ dir, name, uid, gid }), '--env', 'HOME=/tmp', '--env', 'NPM_CONFIG_UPDATE_NOTIFIER=false', '--workdir', '/w',
    SANDBOX_IMAGE, 'npm', 'ci', '--ignore-scripts', '--no-audit', '--no-fund'];
}

const frontend = ({ dir, name, uid, gid }) => [...confined({ dir, name, uid, gid }), '--network', 'none', '--read-only',
  '--env', 'HOME=/tmp', '--env', 'CI=true', '--env', 'NO_COLOR=1', '--env', 'NPM_CONFIG_UPDATE_NOTIFIER=false', '--workdir', '/w/frontend', SANDBOX_IMAGE];

// What `npm run test:unit` does first (package.json `pretest:unit`): writes the generated release-note modules that
// App.vue imports. Without network; package.json is unchanged (harness), the scripts it starts are PR code in the sandbox.
export function syncArgs({ dir, name, uid, gid }) {
  checked({ dir, name, uid, gid });
  return [...frontend({ dir, name, uid, gid }), 'npm', 'run', 'sync-release-notes'];
}

// vitest on the listed files, without network, with ci.yml's pool. --expect.requireAssertions: a test that executes
// no assertion fails, so a pass means every test asserted something (the whole suite passes with it).
export function vitestArgs({ dir, name, files, uid, gid }) {
  checked({ dir, name, uid, gid });
  if (!Array.isArray(files) || !files.length || files.some((f) => !VITEST_TEST.test(f))) throw new Error('vitest files');
  return [...frontend({ dir, name, uid, gid }), 'node', 'node_modules/vitest/vitest.mjs', 'run', '--pool=threads', '--expect.requireAssertions',
    ...files.map((f) => f.slice('frontend/'.length))];
}

// vitest's final summary: ` Test Files  1 failed | 2 passed (3)` and `      Tests  1 failed | 10 passed | 1 skipped (12)`
// (or `Tests  no tests`). -> {tests, passed, failed, skipped, failedFiles} or null unless both lines are there.
export function readVitest(out) {
  if (typeof out !== 'string') return null;
  const last = (label) => [...out.matchAll(new RegExp(`^ *${label} +(no tests|(?:\\d+ [a-z]+(?: \\| )?)+ \\((\\d+)\\))$`, 'gm'))].at(-1);
  const files = last('Test Files');
  const tests = last('Tests');
  if (!files || !tests) return null;
  const count = (m, word) => Number(m[1].match(new RegExp(`(\\d+) ${word}\\b`))?.[1] ?? 0);
  return { tests: Number(tests[2] ?? 0), passed: count(tests, 'passed'), failed: count(tests, 'failed'), skipped: count(tests, 'skipped') + count(tests, 'todo'), failedFiles: count(files, 'failed') };
}

// run: {status, stdout, error} of the vitest container. A file that fails to load fails as a file (its tests are
// never collected), so the line counts it as one failure.
export function judgeVitest(run) {
  if (!run || typeof run !== 'object') return unverified('sandbox-error');
  if (run.error?.code === 'ETIMEDOUT') return unverified('sandbox-timeout');
  if (run.error?.code === 'ENOBUFS') return unverified('sandbox-output-too-large');
  if (run.error || (run.status !== 0 && run.status !== 1)) return unverified('sandbox-error');
  const sum = readVitest(run.stdout);
  if (!sum) return unverified('no-test-summary');
  const said = `${run.stdout}\n${run.stderr ?? ''}`; // vitest names the cause on stderr
  // A failed file with no failed test either defines no test (vitest names each such file) or did not load. When every
  // failed file is of the first kind nothing is proven, whatever the other files did; a file that did not load is a
  // failure (and, with the fix taken out, the red a reverse acceptance looks for).
  const empty = new Set([...said.matchAll(/^Error: No test suite found in file (\S+)$/gm)].map((m) => m[1])).size;
  if (run.status === 1 && sum.failed === 0 && sum.failedFiles > 0 && empty >= sum.failedFiles) return unverified('no-tests-ran');
  if (sum.tests === 0 && (run.status === 0 || sum.failedFiles === 0)) return unverified('no-tests-ran');
  if (run.status === 0 && sum.passed === 0) return unverified('no-tests-ran');
  // Failed tests already make their file a failed file; files count only when no test failed (they never loaded).
  const unloaded = sum.failed === 0 ? sum.failedFiles : 0;
  const detail = `${sum.tests + unloaded} tests, ${sum.passed} passed, ${sum.failed + unloaded} failed, ${sum.skipped} skipped`;
  if (run.status === 1) return { result: 'fail', detail };
  if (sum.failed !== 0 || sum.failedFiles !== 0) return unverified('inconsistent-summary');
  return { result: 'pass', detail };
}

// PHPUnit's final summary: `OK (N tests, M assertions)` or `Tests: N, Assertions: M, Failures: F, ...`, whichever
// comes last. -> {tests, assertions, failed, skipped, risky} or null.
export function readPhpunit(out) {
  if (typeof out !== 'string') return null;
  const all = [...out.matchAll(/^(?:OK \((\d+) tests?, (\d+) assertions?\)|Tests: (\d+), Assertions: (\d+)((?:, [A-Za-z ]+: \d+)*)\.)$/gm)];
  if (!all.length) return null;
  const [, okTests, okAssertions, tests, assertions, rest = ''] = all.at(-1);
  const count = (...names) => names.reduce((n, name) => n + Number(rest.match(new RegExp(`, ${name}: (\\d+)`))?.[1] ?? 0), 0);
  return { tests: Number(okTests ?? tests), assertions: Number(okAssertions ?? assertions), failed: count('Failures', 'Errors'), skipped: count('Skipped', 'Incomplete'), risky: count('Risky') };
}

// run: {status, stdout, error} of the PHPUnit container. Exit 1 (failures) or 2 (errors) with a summary is a failure;
// without one (a fatal error, an empty suite: paratest then exits 1 with `No tests executed!`) nothing is known. Exit 0
// must agree with a summary in which a test ran and at least one assertion executed.
export function judgePhpunit(run) {
  if (!run || typeof run !== 'object') return unverified('sandbox-error');
  if (run.error?.code === 'ETIMEDOUT') return unverified('sandbox-timeout');
  if (run.error?.code === 'ENOBUFS') return unverified('sandbox-output-too-large');
  if (run.error || ![0, 1, 2].includes(run.status)) return unverified('sandbox-error');
  const sum = readPhpunit(run.stdout);
  if (!sum) return unverified('no-test-summary');
  const detail = `${sum.tests} tests, ${Math.max(0, sum.tests - sum.failed - sum.skipped)} passed, ${sum.failed} failed, ${sum.skipped} skipped`;
  if (run.status !== 0) return { result: 'fail', detail };
  if (sum.failed !== 0) return unverified('inconsistent-summary');
  if (sum.tests - sum.skipped <= 0) return unverified('no-tests-ran');
  if (sum.assertions <= 0) return unverified('no-assertions-ran'); // PHPUnit counts the assertions that executed
  // `Risky` is a test that asserted nothing. PHPUnit exits 0 for it here (no failOnRisky in backend/phpunit.xml), and
  // the total above is the other tests' assertions: such a test must not pass on their strength.
  if (sum.risky !== 0) return unverified('risky-tests');
  return { result: 'pass', detail };
}

const RUNNERS = { node: 'node --test', phpunit: 'phpunit', vitest: 'vitest', python: 'python unittest' };
// The one line the reviewer must copy into its comment and claude-review.mjs verify looks for. Built from numbers and
// fixed words only, never from text the PR controls.
// parts: [{kind, files, detail}] per suite that produced counts; `files` + `detail` alone mean one node run.
// revert: {state: 'not-run'} or {state: 'red'|'green'|'unverified', suites: [{kind, state: 'red'|'green'|'unknown'}]}.
// A pass is written only with a red reverse run in which a suite went red; red is never written for anything else.
export function evidenceLine({ runId, head, result, files, detail, reason, parts = [{ kind: 'node', files, detail }], revert = { state: 'not-run' } }) {
  if (!Number.isInteger(runId) || runId <= 0 || !SHA40.test(head || '')) throw new Error('evidence line: run or head');
  const counted = Array.isArray(parts) && parts.length > 0 && parts.every((x) => Object.hasOwn(RUNNERS, x?.kind) && Number.isInteger(x.files) && x.files > 0
    && /^\d+ tests, \d+ passed, \d+ failed, \d+ skipped$/.test(x.detail || ''));
  const runs = counted ? parts.map((x) => `${RUNNERS[x.kind]} on ${x.files} changed test file(s): ${x.detail}`).join('; ') : '';
  let back = 'not-run';
  if (revert?.state !== 'not-run') {
    const suites = revert?.suites;
    if (!['red', 'green', 'unverified'].includes(revert?.state) || !Array.isArray(suites) || !suites.length
      || suites.some((x) => !Object.hasOwn(RUNNERS, x?.kind) || !['red', 'green', 'unknown'].includes(x.state))) throw new Error('evidence line: reverse run');
    if ((revert.state === 'red') !== suites.some((x) => x.state === 'red')) throw new Error('evidence line: reverse run');
    back = `${revert.state} (${suites.map((x) => `${RUNNERS[x.kind]} ${x.state}`).join(', ')})`;
  }
  const red = revert?.state === 'red';
  let what;
  if (result === 'unverified') {
    if (!/^[a-z-]+$/.test(reason || '') || red) throw new Error('evidence line: reason');
    what = `reason=${reason}${runs ? `; ${runs}` : ''}`;
  } else if (result === 'pass' || result === 'fail') {
    if (!counted || red !== (result === 'pass') || (result === 'fail' && back !== 'not-run')) throw new Error('evidence line: detail');
    what = runs;
  } else throw new Error('evidence line: result');
  return `Evidence (isolated run ${runId}, head ${head}): tests=${result}; ${what}; revert-to-red=${back}`;
}

// The tail of the sandbox output for the job log. Every line is prefixed and stripped of `::` / `##[` and control
// characters, so text printed by PR code cannot issue a workflow command (set an output, mask, annotate).
export function safeLog(text, max = 60) {
  if (typeof text !== 'string' || !text) return '';
  return text.split(/\r?\n|\r/).filter(Boolean).slice(-max)
    .map((l) => `  | ${l.replace(/[^\x20-\x7e]/g, '?').replaceAll('::', ': :').replaceAll('##[', '# #[').slice(0, 300)}`).join('\n');
}

// git(...args) -> stdout, in the untouched checkout of the PR head; sandbox(files, kind, revert) -> {status, stdout, error},
// called once per suite (`node`, `phpunit`) with that suite's files. Every suite runs: one failure fails the evidence,
// otherwise one suite that proves nothing leaves it unverified. When all pass, every suite runs once more with
// revert = {base, restore, remove} (see fixFiles): the result is a pass only if at least one suite then fails.
// -> {result, line, reason?, stdout}. Anything that throws or does not add up is `unverified`.
export function gatherEvidence({ head, runId, base, git, sandbox }) {
  let got;
  let stdout = '';
  try {
    if (!SHA40.test(head || '') || git('rev-parse', 'HEAD').trim() !== head) got = unverified('head-mismatch');
    else {
      const from = git('merge-base', 'HEAD', `refs/remotes/origin/${base}`).trim();
      const changes = parseChanges(git('diff', '--name-status', '--no-renames', '-z', from, 'HEAD'));
      const plan = planEvidence(changes);
      if (plan.result === 'run') {
        const suites = Object.keys(RUNNERS).map((kind) => ({ kind, files: plan.files.filter((f) => classify(f) === `test:${kind}`) })).filter((x) => x.files.length);
        const run = (revert) => suites.map(({ kind, files }) => {
          const ran = sandbox(files, kind, revert);
          if (typeof ran?.stdout === 'string') stdout += ran.stdout;
          return { kind, files: files.length, ...(kind === 'node' ? judge(ran, files) : kind === 'phpunit' ? judgePhpunit(ran) : kind === 'vitest' ? judgeVitest(ran) : judgePython(ran, files)) };
        });
        const runs = run();
        const parts = runs.filter((x) => x.detail);
        const failed = runs.some((x) => x.result === 'fail');
        const unknown = runs.find((x) => x.result !== 'pass' && x.result !== 'fail');
        if (failed) got = { result: 'fail', parts };
        else if (unknown || !runs.length) got = unverified(unknown?.reason ?? 'evidence-error');
        else {
          // Every changed test passes on the head. Do they fail without the fix?
          const fix = fixFiles(changes);
          if (!fix.restore.length && !fix.remove.length) got = { ...unverified('nothing-to-revert'), parts };
          else if (fix.restore.length + fix.remove.length > MAX_FIX_FILES) got = { ...unverified('too-many-fix-files'), parts };
          else {
            const back = run({ base: from, ...fix }).map((x) => ({ kind: x.kind, state: x.result === 'fail' ? 'red' : x.result === 'pass' ? 'green' : 'unknown' }));
            if (back.some((x) => x.state === 'red')) got = { result: 'pass', parts, revert: { state: 'red', suites: back } };
            else if (back.some((x) => x.state === 'unknown')) got = { ...unverified('revert-unverified'), parts, revert: { state: 'unverified', suites: back } };
            else got = { ...unverified('revert-stayed-green'), parts, revert: { state: 'green', suites: back } };
          }
        }
      } else got = plan;
    }
  } catch { got = unverified('evidence-error'); }
  // A result that cannot be written as a line is not evidence: without the line it must not read as a pass.
  let line = '';
  try { line = evidenceLine({ runId, head, ...got }); } catch { got = unverified('evidence-error'); }
  return { ...got, line, stdout };
}

const minutes = (n) => n * 60 * 1000;
const BROKEN = { status: 125, stdout: '', error: null }; // judged as sandbox-error: nothing is known about the tests

// One suite, start to finish. docker(args, timeoutMs) -> {status, stdout, error}; readHead(path) -> the file's text
// in the reviewed commit; image() -> true once the sandbox image is built. -> the test run's {status, stdout, error},
// or BROKEN when a step before the tests failed. revert: {base, restore, remove} to take the fix out of the copy first.
// Whatever happens (a failed step, a timeout, a throw), both container names are force-removed and the temporary
// directory is deleted: a container outliving its docker client is the timeout case.
export function runSuite({ kind, files, prDir, tmpRoot, user, tag, image, docker, readHead, sleep, revert }) {
  const tmp = fs.mkdtempSync(path.join(tmpRoot, 'evidence-'));
  const name = `${tag}-${kind}`;
  const db = `${name}-db`;
  try {
    if (!image()) return BROKEN;
    // The suite works on its own copy (with its .git: some tests read history), so nothing PR code writes reaches
    // the checkout that git is run against, or the other suite.
    const dir = path.join(tmp, 'w');
    fs.cpSync(prDir, dir, { recursive: true, verbatimSymlinks: true });
    // Reverse acceptance: take the fix out before anything else is written to or run on the copy.
    if (revert?.remove?.length && docker(removeArgs({ dir, name, ...user, remove: revert.remove }), minutes(5)).status !== 0) return BROKEN;
    if (revert?.restore?.length && docker(revertArgs({ dir, name, ...user, base: revert.base, restore: revert.restore }), minutes(5)).status !== 0) return BROKEN;
    if (kind === 'node') return docker(sandboxArgs({ dir, name, files, ...user }), minutes(10));
    if (kind === 'python') return docker(pythonArgs({ dir, name, files, ...user }), minutes(15));
    if (kind === 'vitest') {
      // Download apart from the PR copy, bring the packages in (replacing whatever the PR shipped under that name), then
      // everything else without network.
      const deps = path.join(tmp, 'deps');
      fs.mkdirSync(deps);
      for (const f of ['package.json', 'package-lock.json']) fs.writeFileSync(path.join(deps, f), readHead(`frontend/${f}`));
      if (docker(npmArgs({ dir: deps, name, ...user }), minutes(10)).status !== 0) return BROKEN;
      const modules = path.join(dir, 'frontend', 'node_modules');
      fs.rmSync(modules, { recursive: true, force: true });
      fs.cpSync(path.join(deps, 'node_modules'), modules, { recursive: true, verbatimSymlinks: true });
      if (docker(syncArgs({ dir, name, ...user }), minutes(5)).status !== 0) return BROKEN;
      return docker(vitestArgs({ dir, name, files, ...user }), minutes(20));
    }
    // phpunit. Settings come from the untouched checkout (unchanged files, or the plan said harness-changed).
    const plain = (rel) => { const f = path.join(prDir, rel); if (!fs.lstatSync(f).isFile()) throw new Error(`${rel} is not a plain file`); return fs.readFileSync(f, 'utf8'); };
    placeFile(path.join(dir, 'backend', 'phpunit.evidence.xml'), phpunitConfig(plain('backend/phpunit.xml'), files));
    placeFile(path.join(dir, 'backend', '.env'), plain('backend/.env.example')); // as ci.yml does before PHPUnit
    // Download apart from the PR copy, then bring the packages in and build the class map without network.
    const deps = path.join(tmp, 'deps');
    fs.mkdirSync(deps);
    for (const f of ['composer.json', 'composer.lock']) fs.writeFileSync(path.join(deps, f), readHead(`backend/${f}`));
    if (docker(composerArgs({ dir: deps, name, ...user }), minutes(10)).status !== 0) return BROKEN;
    const vendor = path.join(dir, 'backend', 'vendor');
    fs.rmSync(vendor, { recursive: true, force: true }); // whatever the PR shipped under that name, a link included
    fs.cpSync(path.join(deps, 'vendor'), vendor, { recursive: true, verbatimSymlinks: true });
    if (docker(autoloadArgs({ dir, name, ...user }), minutes(5)).status !== 0) return BROKEN;
    if (docker(mysqlArgs({ name: db }), minutes(5)).status !== 0) return BROKEN;
    let up = false;
    for (let i = 0; i < 60 && !up; i++) {
      up = docker(['exec', db, 'mysqladmin', 'ping', '-h', '127.0.0.1', '-uroot', '-proot', '--silent'], minutes(1)).status === 0;
      if (!up) sleep(2000);
    }
    if (!up || docker(grantArgs({ db }), minutes(1)).status !== 0) return BROKEN;
    return docker(phpunitArgs({ dir, name, db, ...user }), minutes(20));
  } finally {
    for (const c of [name, db]) { try { docker(['rm', '-f', c], minutes(1)); } catch { /* keep removing */ } }
    fs.rmSync(tmp, { recursive: true, force: true });
  }
}

// One docker call -> {status, stdout, stderr, error}. stderr is kept apart: it is never printed or put in the evidence.
export function dockerRun(args, timeout, exec = execFileSync) {
  const text = (x) => (typeof x === 'string' ? x : '');
  try { return { status: 0, stdout: exec('docker', args, { encoding: 'utf8', maxBuffer: 32 << 20, timeout, stdio: ['ignore', 'pipe', 'pipe'] }), stderr: '', error: null }; }
  catch (e) { return { status: e.status ?? null, stdout: text(e.stdout), stderr: text(e.stderr), error: Number.isInteger(e.status) ? null : e }; }
}

function main() {
  const prDir = path.resolve(process.env.PR_DIR || 'pr');
  const git = (...a) => execFileSync('git', ['-C', prDir, ...a], { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] });
  const docker = dockerRun;
  let built;
  const image = () => (built ??= docker(buildArgs(new URL(`../../${SANDBOX_DOCKERFILE}`, import.meta.url).pathname), minutes(10)).status === 0);
  const sandbox = (files, kind, revert) => runSuite({ kind, files, revert, prDir, tmpRoot: process.env.RUNNER_TEMP || os.tmpdir(), user: { uid: process.getuid(), gid: process.getgid() },
    tag: `review-evidence-${process.pid}`, image, docker, readHead: (f) => git('show', `HEAD:${f}`), sleep: (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms) });
  const got = gatherEvidence({ head: process.env.HEAD_SHA || '', runId: Number(process.env.GITHUB_RUN_ID), base: process.env.DEFAULT_BRANCH || 'main', git, sandbox });
  console.log(safeLog(got.stdout));
  console.log(`review-evidence: ${got.result}${got.reason ? ` (${got.reason})` : ''}`);
  console.log(got.line || 'review-evidence: no evidence line could be built');
  if (process.env.GITHUB_OUTPUT) fs.appendFileSync(process.env.GITHUB_OUTPUT, `result=${got.result}\nline=${got.line}\n`);
}

if (import.meta.url === `file://${process.argv[1]}`) main();
