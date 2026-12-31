// ABOUTME: Writes a pull request's change as one patch file per changed file plus an index, for the Claude App reviewer to read.
// ABOUTME: Runs from the default branch with a read-only token; reads the GitHub API and never checks out or executes PR code.
// Why (#6872): the reviewer used to read the change with `gh pr diff`, whose output the tool cuts off for a large
// change, so it could only say "unverified: the diff was cut off". Files it can page through with Read have no such
// limit. The reviewer must then report `Files read: X/Y`; Y is the number written here, which claude-review.mjs verify
// gets from the job output (not from the comment), and a pass needs X = Y.
// File names come from a counter, never from the PR, and paths are printed with control characters replaced.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

export const INPUT_DIR = '.review-input';
const INDEX = 'FILES.md';
const PATCH_NAME = /^\d{3,}\.patch$/;
const MAX_PATH = 300;

export const filesReadLine = (read, total) => `Files read: ${read}/${total}`;

// One line, printable, bounded: a path from the PR cannot add lines to the index or hide the rest of it.
const shown = (s) => {
  const clean = String(s).replace(/[\u0000-\u001f\u007f-\u009f\u2028\u2029]/g, '?');
  return clean.length > MAX_PATH ? `${clean.slice(0, MAX_PATH)}…` : clean;
};
const count = (n) => (Number.isInteger(n) && n >= 0 ? n : 0);

// The path a `diff --git` section is about: its `+++ b/` or `rename to` header line, which comes before any hunk
// (a hunk line that looks like one starts with a further `+`, `-` or space, or follows the real one).
function sectionPath(lines) {
  for (const l of lines.slice(1)) {
    if (l.startsWith('+++ b/')) return l.slice(6);
    if (l.startsWith('rename to ')) return l.slice(10);
  }
  const rest = lines[0].slice('diff --git a/'.length); // neither (deleted, binary, mode change): `a/P b/P`
  const half = (rest.length - 3) / 2;
  return Number.isInteger(half) && half > 0 && rest.slice(half) === ` b/${rest.slice(0, half)}` ? rest.slice(0, half) : undefined;
}

// A unified diff of the whole PR -> Map(path -> that file's section, ending in a newline).
export function splitDiff(diff) {
  const out = new Map();
  if (typeof diff !== 'string') return out;
  let cur = null;
  const flush = () => {
    if (!cur) return;
    const p = sectionPath(cur);
    if (p !== undefined && !out.has(p)) out.set(p, `${cur.join('\n').replace(/\n+$/, '')}\n`);
  };
  for (const l of diff.split('\n')) {
    if (l.startsWith('diff --git a/')) { flush(); cur = [l]; } else if (cur) cur.push(l);
  }
  flush();
  return out;
}

// files: the PR's files as the GitHub API lists them; diff: the whole PR as a unified diff ('' when unreadable), used
// for a file the API lists without a patch. -> {total, withPatch, withoutPatch, patches: [{name, text}], index}.
export function buildInput({ files, diff }) {
  if (!Array.isArray(files) || !files.length) throw new Error('no changed files to read');
  if (files.some((f) => !f || typeof f.filename !== 'string' || !f.filename)) throw new Error('a changed file has no name');
  const whole = splitDiff(diff);
  const width = Math.max(3, String(files.length).length);
  const patches = [];
  const rows = files.map((f, i) => {
    const id = String(i + 1).padStart(width, '0');
    const body = typeof f.patch === 'string' && f.patch ? f.patch : whole.get(f.filename);
    const was = typeof f.previous_filename === 'string' && f.previous_filename ? ` (was ${shown(f.previous_filename)})` : '';
    const head = `${id}  ${/^[a-z]+$/.test(f.status || '') ? f.status : 'changed'}  +${count(f.additions)} -${count(f.deletions)}  ${shown(f.filename)}${was}  ->  `;
    if (!body) return `${head}no patch (binary, or too large for GitHub to show): say so in your comment`;
    const text = body.endsWith('\n') ? body : `${body}\n`;
    patches.push({ name: `${id}.patch`, text });
    return `${head}${INPUT_DIR}/${id}.patch (${text.split('\n').length - 1} lines)`;
  });
  const total = files.length;
  const index = [
    `# Files changed in this pull request: ${total} (${patches.length} with a patch file, ${total - patches.length} without)`,
    '# Read every patch file listed below, to its last line, before you decide.',
    ...rows, '',
  ].join('\n');
  return { total, withPatch: patches.length, withoutPatch: total - patches.length, patches, index };
}

// Replaces <root>/.review-input with the index and the numbered patch files, and nothing else.
export function writeInput(root, input) {
  for (const p of input.patches) if (!PATCH_NAME.test(p?.name || '')) throw new Error(`refusing to write ${p?.name}: not a numbered patch file`);
  const dir = path.join(root, INPUT_DIR);
  fs.rmSync(dir, { recursive: true, force: true }); // a symlink is removed itself, not what it points at
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(dir, INDEX), input.index);
  for (const p of input.patches) fs.writeFileSync(path.join(dir, p.name), p.text);
}

const REPO = process.env.REPO || process.env.GITHUB_REPOSITORY;
const gh = (...args) => execFileSync('gh', args, { encoding: 'utf8', maxBuffer: 256 << 20 });

function main() {
  const n = process.env.PR_NUMBER || '';
  const head = process.env.HEAD_SHA || '';
  if (!/^[1-9]\d{0,9}$/.test(n) || !/^[0-9a-f]{40}$/.test(head)) throw new Error('PR_NUMBER and HEAD_SHA are required');
  const pr = () => JSON.parse(gh('api', `/repos/${REPO}/pulls/${n}`));
  const before = pr();
  if (before.head?.sha !== head) throw new Error(`PR head is ${before.head?.sha}, not ${head}`);
  const files = JSON.parse(gh('api', `/repos/${REPO}/pulls/${n}/files?per_page=100`, '--paginate', '--slurp')).flat();
  // The API lists at most 3000 files: a longer change would be reported as fully read when it was not.
  if (files.length !== before.changed_files) throw new Error(`the API listed ${files.length} of ${before.changed_files} changed files`);
  let diff = '';
  if (files.some((f) => typeof f?.patch !== 'string' || !f.patch)) {
    try { diff = gh('api', '-H', 'Accept: application/vnd.github.diff', `/repos/${REPO}/pulls/${n}`); } catch (e) {
      console.log(`whole diff unreadable (${String(e?.message).split('\n')[0]}); files without a patch stay marked as such`);
    }
  }
  const input = buildInput({ files, diff });
  if (pr().head?.sha !== head) throw new Error('head moved while the change was being read');
  writeInput(process.cwd(), input);
  console.log(`review input for #${n} ${head}: ${input.total} files, ${input.withPatch} patch files, ${input.withoutPatch} without a patch`);
  if (process.env.GITHUB_OUTPUT) fs.appendFileSync(process.env.GITHUB_OUTPUT, `total=${input.total}\nwith_patch=${input.withPatch}\n`);
}

if (import.meta.url === `file://${process.argv[1]}`) main();
