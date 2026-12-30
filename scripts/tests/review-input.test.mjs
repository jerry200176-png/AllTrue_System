// ABOUTME: Tests for the files the Claude App reviewer reads a PR from: one patch file per changed file, an index,
// ABOUTME: and the `Files read: X/Y` line that claude-review.mjs verify needs before it accepts a pass (#6872).
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { INPUT_DIR, buildInput, filesReadLine, splitDiff, writeInput } from '../../.github/scripts/review-input.mjs';
import { CLAUDE_APP, CLAUDE_LOGIN, CLAUDE_REVIEW_WORKFLOW, claudeRunMarker } from '../../.github/scripts/review-gate.mjs';
import { verifyOutcome } from '../../.github/scripts/claude-review.mjs';

const H = 'a'.repeat(40);
const RUN = 4242;
const file = (filename, o = {}) => ({ filename, status: 'modified', additions: 2, deletions: 1, patch: `@@ -1,2 +1,3 @@\n a\n-b\n+c\n+d`, ...o });
const diffOf = (...parts) => parts.map(([a, b, body]) => `diff --git a/${a} b/${b}\nindex 1..2 100644\n--- a/${a}\n+++ b/${b}\n${body}\n`).join('');

test('review input: splitDiff cuts a unified diff into one piece per file, keyed by the new path', () => {
  const d = diffOf(['x/a.php', 'x/a.php', '@@ -1 +1 @@\n-1\n+2'], ['old name.md', 'new name.md', '@@ -1 +1 @@\n-a\n+b']);
  const parts = splitDiff(d);
  assert.deepEqual([...parts.keys()], ['x/a.php', 'new name.md']);
  assert.ok(parts.get('x/a.php').startsWith('diff --git a/x/a.php b/x/a.php\n'));
  assert.ok(parts.get('x/a.php').includes('+2') && !parts.get('x/a.php').includes('+b'));
  assert.ok(parts.get('new name.md').endsWith('+b\n'));
  assert.ok(parts.get('x/a.php').endsWith('+2\n')); // every piece ends with exactly one newline
  // a line inside a patch that merely looks like a header neither starts a new file nor renames this one
  const tricky = splitDiff(diffOf(['a', 'a', '@@ -1 +1,3 @@\n+ diff --git a/z b/z\n+++ b/other\n+rename to elsewhere']));
  assert.deepEqual([...tricky.keys()], ['a']);
  assert.ok(tricky.get('a').endsWith('+ diff --git a/z b/z\n+++ b/other\n+rename to elsewhere\n'));
  // a file with no ---/+++ lines (binary, mode change) and a deleted file are still keyed by their path
  const bare = splitDiff('diff --git a/img/x y.png b/img/x y.png\nBinary files differ\ndiff --git a/gone.txt b/gone.txt\ndeleted file mode 100644\n--- a/gone.txt\n+++ /dev/null\n@@ -1 +0,0 @@\n-x\n');
  assert.deepEqual([...bare.keys()], ['img/x y.png', 'gone.txt']);
  assert.deepEqual([...splitDiff('diff --git a/old/n.php b/new/n.php\nsimilarity index 100%\nrename from old/n.php\nrename to new/n.php\n').keys()], ['new/n.php']);
  for (const empty of ['', null, undefined, 'not a diff', 7]) assert.equal(splitDiff(empty).size, 0, String(empty));
});

test('review input: every changed file gets its own numbered patch file and a line in the index', () => {
  const files = [file('backend/app/A.php'), file('docs/x.md', { status: 'added', additions: 30, deletions: 0, patch: Array.from({ length: 31 }, (_, i) => `+line ${i}`).join('\n') }), file('gone.txt', { status: 'removed' })];
  const got = buildInput({ files, diff: '' });
  assert.deepEqual([got.total, got.withPatch, got.withoutPatch], [3, 3, 0]);
  assert.deepEqual(got.patches.map((p) => p.name), ['001.patch', '002.patch', '003.patch']);
  assert.equal(got.patches[0].text, `${files[0].patch}\n`);
  assert.equal(got.index, [
    '# Files changed in this pull request: 3 (3 with a patch file, 0 without)',
    '# Read every patch file listed below, to its last line, before you decide.',
    `001  modified  +2 -1  backend/app/A.php  ->  ${INPUT_DIR}/001.patch (5 lines)`,
    `002  added  +30 -0  docs/x.md  ->  ${INPUT_DIR}/002.patch (31 lines)`,
    `003  removed  +2 -1  gone.txt  ->  ${INPUT_DIR}/003.patch (5 lines)`,
    '',
  ].join('\n'));
  // names come from a counter, never from the PR: a path cannot place a file anywhere
  const odd = buildInput({ files: [file('../../etc/passwd'), file('a\nb\u001b[31m.php'), file('x'.repeat(400))], diff: '' });
  assert.deepEqual(odd.patches.map((p) => p.name), ['001.patch', '002.patch', '003.patch']);
  assert.ok(odd.index.includes('  ../../etc/passwd  ->'));
  assert.ok(odd.index.includes('  a?b?[31m.php  ->')); // control characters cannot break the index into extra lines
  assert.equal(odd.index.split('\n').length, 6);
  assert.ok(odd.index.split('\n')[4].length < 400);
  // more than 999 files still sort and stay unique
  const many = buildInput({ files: Array.from({ length: 1001 }, (_, i) => file(`f${i}.txt`)), diff: '' });
  assert.deepEqual([many.patches[0].name, many.patches.at(-1).name, new Set(many.patches.map((p) => p.name)).size], ['0001.patch', '1001.patch', 1001]);
});

test('review input: a file GitHub returns without a patch is taken from the whole diff, or named as having none', () => {
  const big = file('backend/big.php', { patch: undefined, additions: 900, deletions: 0 });
  const bin = file('frontend/logo.png', { patch: undefined, additions: 0, deletions: 0, status: 'added' });
  const moved = file('new/name.php', { patch: undefined, status: 'renamed', previous_filename: 'old/name.php', additions: 0, deletions: 0 });
  const diff = diffOf(['backend/big.php', 'backend/big.php', '@@ -0,0 +1,2 @@\n+one\n+two']);
  const got = buildInput({ files: [file('a.php'), big, bin, moved], diff });
  assert.deepEqual([got.total, got.withPatch, got.withoutPatch], [4, 2, 2]);
  assert.deepEqual(got.patches.map((p) => p.name), ['001.patch', '002.patch']);
  assert.ok(got.patches[1].text.includes('+two'));
  const lines = got.index.split('\n');
  assert.equal(lines[0], '# Files changed in this pull request: 4 (2 with a patch file, 2 without)');
  assert.match(lines[3], /^002 {2}modified {2}\+900 -0 {2}backend\/big\.php {2}-> {2}\.review-input\/002\.patch \(\d+ lines\)$/);
  assert.equal(lines[4], '003  added  +0 -0  frontend/logo.png  ->  no patch (binary, or too large for GitHub to show): say so in your comment');
  assert.equal(lines[5], '004  renamed  +0 -0  new/name.php (was old/name.php)  ->  no patch (binary, or too large for GitHub to show): say so in your comment');
  // nothing readable at all is refused: the reviewer would have nothing to read
  for (const bad of [{ files: [] }, { files: null }, { files: [null] }, { files: [{ status: 'modified' }] }, { files: 'x' }]) assert.throws(() => buildInput({ diff: '', ...bad }), JSON.stringify(bad));
});

test('review input: writeInput replaces the directory and writes only the index and the numbered patches', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'review-input-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const outside = path.join(root, 'outside');
  fs.mkdirSync(outside);
  fs.writeFileSync(path.join(outside, 'keep.txt'), 'keep');
  fs.symlinkSync(outside, path.join(root, INPUT_DIR)); // something already sits under that name
  const got = buildInput({ files: [file('a.php'), file('b.php')], diff: '' });
  writeInput(root, got);
  assert.equal(fs.lstatSync(path.join(root, INPUT_DIR)).isDirectory(), true);
  assert.deepEqual(fs.readdirSync(path.join(root, INPUT_DIR)).sort(), ['001.patch', '002.patch', 'FILES.md']);
  assert.equal(fs.readFileSync(path.join(root, INPUT_DIR, 'FILES.md'), 'utf8'), got.index);
  assert.deepEqual(fs.readdirSync(outside), ['keep.txt']);
  for (const bad of [{ patches: [{ name: '../x.patch', text: 'x' }] }, { patches: [{ name: 'FILES.md', text: 'x' }] }, { patches: [{ name: '1.txt', text: 'x' }] }]) {
    assert.throws(() => writeInput(root, { ...got, ...bad }), JSON.stringify(bad));
  }
});

// --- the verdict job: the comment must say how many patch files were read; a pass needs all of them ---
const bot = (body) => ({ user: { login: CLAUDE_LOGIN, type: 'Bot' }, performed_via_github_app: { slug: CLAUDE_APP }, body });
const body = (verdict, read) => `${read}\nRe-ran: gh pr checks\n<!-- independent-review:v1 sha=${H} verdict=${verdict} -->\n${claudeRunMarker(RUN)}`;
const v = (verdict, read, o = {}) => verifyOutcome({ structured: JSON.stringify({ verdict, summary: 's' }), comments: [bot(body(verdict, read))], pr: { head: { sha: H } }, head: H, runId: RUN, scope: 'lower', input: { withPatch: '12' }, ...o });

test('review input: verify needs `Files read: X/Y` with the real Y, and a pass needs X = Y', () => {
  assert.equal(filesReadLine(12, 12), 'Files read: 12/12');
  assert.deepEqual(v('pass', 'Files read: 12/12'), { ok: true, why: 'pass' });
  const no = (r, re) => { assert.equal(r.ok, false); assert.match(r.why, re); };
  no(v('pass', 'Files read: 11/12'), /read 11 of 12 patch files/);
  no(v('pass', 'Files read: 0/12'), /read 0 of 12/);
  no(v('pass', 'Files read: 12/13'), /Files read: X\/12/); // the total is the job's, not the reviewer's
  no(v('pass', 'Files read: 13/12'), /Files read: X\/12/);
  no(v('pass', 'I read everything'), /Files read: X\/12/);
  no(v('pass', '  Files read: 12/12'), /Files read: X\/12/); // on its own line, exactly
  no(v('pass', 'Files read: 12/12 (all)'), /Files read: X\/12/);
  no(v('pass', 'Files read: 12/12\nFiles read: 3/12'), /more than one/);
  // a verdict that is not a pass may report a partial read, but must still report it
  assert.match(v('unverified', 'Files read: 5/12').why, /verdict: unverified/);
  assert.match(v('fail', 'Files read: 1/12').why, /verdict: fail/);
  no(v('unverified', 'the diff was cut off'), /Files read: X\/12/);
  no(v('fail', ''), /Files read: X\/12/);
  // the count must have come from the job: a missing or unreadable count never lets a pass through
  for (const withPatch of ['', '0', '-1', 'x', '1.5', undefined, null, 12]) no(v('pass', 'Files read: 12/12', { input: { withPatch } }), /number of patch files/);
  // the verdict job always hands the job's count over (a caller without `input` is a unit test of the older rules)
  assert.ok(fs.readFileSync(new URL('../../.github/scripts/claude-review.mjs', import.meta.url), 'utf8').includes('input: { withPatch: process.env.INPUT_WITH_PATCH } });'));
  no(v('pass', 'Files read: 12/12', { input: null }), /number of patch files/);
  // every comment of the run must hold up
  no(v('pass', 'Files read: 12/12', { comments: [bot(body('pass', 'Files read: 12/12')), bot(body('pass', 'Files read: 2/12'))] }), /read 2 of 12/);
});

// --- the workflow ---
test('claude review workflow: the reviewer reads the change from per-file patch files written by a default-branch step', () => {
  const wf = fs.readFileSync(new URL(`../../${CLAUDE_REVIEW_WORKFLOW}`, import.meta.url), 'utf8');
  const jobOf = (id) => wf.split(`\n  ${id}:\n`)[1]?.split(/\n  [a-z_]+:\n/)[0];
  const review = jobOf('review');
  // written before the reviewer starts, by the default-branch script, with the job's read-only token
  const step = review.split('      - name: Write the change as one patch file per changed file\n')[1]?.split('      - name:')[0];
  assert.match(step, /        id: input\n/);
  assert.match(step, /          GH_TOKEN: \$\{\{ github\.token \}\}\n/);
  assert.match(step, /        run: node \.github\/scripts\/review-input\.mjs\n/);
  assert.ok(review.indexOf('Write the change as one patch file per changed file') < review.indexOf('anthropics/claude-code-action@'));
  assert.ok(review.indexOf('Checkout default branch only') < review.indexOf('Write the change as one patch file per changed file'));
  assert.doesNotMatch(step, /secrets\./);
  assert.match(review, /      files: \$\{\{ steps\.input\.outputs\.with_patch \}\}\n/);
  // the prompt: read the index, then every patch file to its end, and account for it
  assert.ok(review.includes(`${INPUT_DIR}/FILES.md`));
  assert.match(review, /Files read: X\/\$\{\{ steps\.input\.outputs\.with_patch \}\}/);
  assert.match(review, /You may give pass only when X equals/);
  assert.doesNotMatch(review, /Read the change only with/); // `gh pr diff` output is cut off for a large change
  assert.match(review, /--max-turns 200\n/);
  assert.match(review, /    timeout-minutes: 45\n    permissions:\n      contents: read\n      pull-requests: read\n      issues: read\n      id-token: write/);
  // still read-only tools, still no PR checkout, still not the verdict script
  assert.deepEqual(wf.match(/--allowedTools "([^"]+)"/)?.[1].split(','), ['Read', 'Grep', 'Glob', 'Bash(gh pr view:*)', 'Bash(gh pr diff:*)', 'Bash(gh pr checks:*)', 'Bash(gh pr comment:*)']);
  assert.doesNotMatch(review, /claude-review\.mjs|path: pr|HEAD_SHA \}\}\n\s+path:/);
  // the verdict job gets the count from the job output, not from the comment
  assert.match(jobOf('verdict'), /          INPUT_WITH_PATCH: \$\{\{ needs\.review\.outputs\.files \}\}\n/);
  assert.match(fs.readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8'), /node --test scripts\/tests\/review-input\.test\.mjs/);
});
