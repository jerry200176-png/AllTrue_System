// ABOUTME: Runs the test files an R3/T3 PR changed, on its exact head, inside a container without network or secrets,
// ABOUTME: and reports pass / fail / unverified for claude-review.yml. Runs from the default branch only (#6872).
// Trust model: this script, its test command and its list of files come from the default branch. The PR head is data:
// it is read with git (never executed on the runner) and executed only inside the sandbox, on a throwaway copy. The
// result is this step's output, written out here, outside the container; no file the PR's code can write is read back.
// What it cannot rule out: a test file written to pass whatever the code does. That stays with the reviewer.
// result: `pass` (every changed test file ran and passed), `fail` (the run exited with failures) or `unverified`
// (nothing could be proven: no test changed, tests of a kind this script cannot run, a changed harness file, a
// sandbox problem). Only `pass` lets an R3/T3 Claude App review count in review-gate.mjs.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

export const MAX_TEST_FILES = 40;
// node:22-bookworm (git and python3 included: control-plane tests call both), pinned by digest.
export const SANDBOX_IMAGE = 'node:22-bookworm@sha256:9e8b1147e80ab337b0f2f41bfac690fea276ca07260da6131096cee403152d63';
const SHA40 = /^[0-9a-f]{40}$/;
const NODE_TEST = /^(scripts|\.github\/scripts)\/[A-Za-z0-9_./-]+\.test\.mjs$/;
// Files that decide how `node --test` behaves in the repository root: a PR that changes one could change what a run means.
const HARNESS = ['package.json', 'package-lock.json', '.npmrc', '.node-version', '.nvmrc'];

// By path alone. `test:node` is what this script can run; `test:other` is a test it cannot run yet; `fix` is every
// other file that is not a document (the files a reverse acceptance run would take back out).
export function classify(p) {
  if (HARNESS.includes(p)) return 'harness';
  if (NODE_TEST.test(p)) return 'test:node';
  if (/^(backend\/tests|scripts\/tests|tests)\//.test(p) || /^frontend\/e2e[^/]*\//.test(p) || /\.(test|spec)\.[a-z]+$/.test(p)) return 'test:other';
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

// changes: parseChanges() output. -> {result: 'run', files} or {result: 'unverified', reason}.
export function planEvidence(changes) {
  if (!Array.isArray(changes) || !changes.length
    || changes.some((c) => !c || typeof c.path !== 'string' || !c.path || !/^[AMDT]$/.test(c.status ?? ''))) return unverified('unreadable-diff');
  const kinds = changes.map((c) => ({ ...c, kind: classify(c.path) }));
  if (kinds.some((c) => c.kind === 'harness')) return unverified('harness-changed');
  if (kinds.every((c) => c.kind === 'doc')) return unverified('docs-only');
  const tests = kinds.filter((c) => c.kind.startsWith('test:') && c.status !== 'D');
  if (!tests.length) return unverified('no-test-changed');
  if (tests.some((c) => c.kind !== 'test:node')) return unverified('unsupported-tests');
  const files = [...new Set(tests.map((c) => c.path))].sort();
  if (files.length > MAX_TEST_FILES) return unverified('too-many-test-files');
  return { result: 'run', files };
}

// The docker arguments for one run. dir: absolute path of the throwaway copy of the PR head.
export function sandboxArgs({ dir, name, files, uid, gid }) {
  if (typeof dir !== 'string' || !path.isAbsolute(dir) || /[:,\s]/.test(dir)) throw new Error('sandbox dir must be an absolute path without separators');
  if (!/^[a-z0-9-]+$/.test(name || '')) throw new Error('sandbox name');
  if (!Number.isInteger(uid) || !Number.isInteger(gid)) throw new Error('sandbox user');
  if (!Array.isArray(files) || !files.length || files.some((f) => !NODE_TEST.test(f))) throw new Error('sandbox files');
  return ['run', '--rm', '--name', name,
    '--network', 'none', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--read-only',
    '--tmpfs', '/tmp:rw,exec,nosuid,size=1g', '--pids-limit', '512', '--memory', '4g',
    '--user', `${uid}:${gid}`, '--env', 'HOME=/tmp', '--env', 'CI=true',
    '--volume', `${dir}:/w`, '--workdir', '/w',
    SANDBOX_IMAGE, 'node', '--test', '--test-reporter=tap', ...files];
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
// after the file: that proves nothing, so it is not a pass.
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
  if (tap.tests === 0 || tap.pass === 0 || !Array.isArray(files) || files.some(empty)) return unverified('no-tests-ran');
  if (tap.fail !== 0 || tap.cancelled !== 0) return unverified('inconsistent-summary');
  return { result: 'pass', detail };
}

// The one line the reviewer must copy into its comment and claude-review.mjs verify looks for. Built from numbers and
// fixed words only, never from text the PR controls.
export function evidenceLine({ runId, head, result, files, detail, reason }) {
  if (!Number.isInteger(runId) || runId <= 0 || !SHA40.test(head || '')) throw new Error('evidence line: run or head');
  let what;
  if (result === 'unverified') {
    if (!/^[a-z-]+$/.test(reason || '')) throw new Error('evidence line: reason');
    what = `reason=${reason}`;
  } else if (result === 'pass' || result === 'fail') {
    if (!Number.isInteger(files) || files <= 0 || !/^\d+ tests, \d+ passed, \d+ failed, \d+ skipped$/.test(detail || '')) throw new Error('evidence line: detail');
    what = `node --test on ${files} changed test file(s): ${detail}`;
  } else throw new Error('evidence line: result');
  return `Evidence (isolated run ${runId}, head ${head}): tests=${result}; ${what}; revert-to-red=not-run`;
}

// The tail of the sandbox output for the job log. Every line is prefixed and stripped of `::` / `##[` and control
// characters, so text printed by PR code cannot issue a workflow command (set an output, mask, annotate).
export function safeLog(text, max = 60) {
  if (typeof text !== 'string' || !text) return '';
  return text.split(/\r?\n|\r/).filter(Boolean).slice(-max)
    .map((l) => `  | ${l.replace(/[^\x20-\x7e]/g, '?').replaceAll('::', ': :').replaceAll('##[', '# #[').slice(0, 300)}`).join('\n');
}

// git(...args) -> stdout, in the untouched checkout of the PR head; sandbox(files) -> {status, stdout, error}.
// -> {result, line, reason?, detail?, stdout?}. Anything that throws or does not add up is `unverified`.
export function gatherEvidence({ head, runId, base, git, sandbox }) {
  let got;
  let stdout = '';
  try {
    if (!SHA40.test(head || '') || git('rev-parse', 'HEAD').trim() !== head) got = unverified('head-mismatch');
    else {
      const from = git('merge-base', 'HEAD', `refs/remotes/origin/${base}`).trim();
      const plan = planEvidence(parseChanges(git('diff', '--name-status', '--no-renames', '-z', from, 'HEAD')));
      if (plan.result === 'run') {
        const ran = sandbox(plan.files);
        stdout = typeof ran?.stdout === 'string' ? ran.stdout : '';
        got = { ...judge(ran, plan.files), files: plan.files.length };
      } else got = plan;
    }
  } catch { got = unverified('evidence-error'); }
  let line = '';
  try { line = evidenceLine({ runId, head, ...got }); } catch { /* no line: the verdict job then has nothing to accept */ }
  return { ...got, line, stdout };
}

function main() {
  const prDir = path.resolve(process.env.PR_DIR || 'pr');
  const git = (...a) => execFileSync('git', ['-C', prDir, ...a], { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] });
  // The sandbox works on a copy (with its .git: some tests read history), so nothing PR code writes reaches the
  // checkout that git is run against here.
  const sandbox = (files) => {
    const tmp = fs.mkdtempSync(path.join(process.env.RUNNER_TEMP || os.tmpdir(), 'evidence-'));
    const name = `review-evidence-${process.pid}`;
    try {
      const dir = path.join(tmp, 'w');
      fs.cpSync(prDir, dir, { recursive: true, verbatimSymlinks: true });
      const args = sandboxArgs({ dir, name, files, uid: process.getuid(), gid: process.getgid() });
      try { return { status: 0, stdout: execFileSync('docker', args, { encoding: 'utf8', maxBuffer: 32 << 20, timeout: 10 * 60 * 1000, stdio: ['ignore', 'pipe', 'pipe'] }), error: null }; }
      catch (e) { return { status: e.status ?? null, stdout: typeof e.stdout === 'string' ? e.stdout : '', error: Number.isInteger(e.status) ? null : e }; }
    } finally {
      try { execFileSync('docker', ['rm', '-f', name], { stdio: 'ignore' }); } catch { /* already gone */ }
      fs.rmSync(tmp, { recursive: true, force: true });
    }
  };
  const got = gatherEvidence({ head: process.env.HEAD_SHA || '', runId: Number(process.env.GITHUB_RUN_ID), base: process.env.DEFAULT_BRANCH || 'main', git, sandbox });
  console.log(safeLog(got.stdout));
  console.log(`review-evidence: ${got.result}${got.reason ? ` (${got.reason})` : ''}`);
  console.log(got.line || 'review-evidence: no evidence line could be built');
  if (process.env.GITHUB_OUTPUT) fs.appendFileSync(process.env.GITHUB_OUTPUT, `result=${got.result}\nline=${got.line}\n`);
}

if (import.meta.url === `file://${process.argv[1]}`) main();
