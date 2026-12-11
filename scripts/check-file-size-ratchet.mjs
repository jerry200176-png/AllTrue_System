#!/usr/bin/env node
/**
 * File-size ratchet (#6196): a source file over MAX lines must be listed in scripts/file-size-limits.json and may
 * not grow past its listed limit; no new file may cross MAX. Limits only shrink (`--vs-base <ref>` checks that).
 * Each limit leaves 100-199 lines of room so a small fix is never blocked; a feature has to live in its own file.
 * Feature PRs need not edit the JSON when a file shrinks; lower the limits in a chore PR.
 * `--write` regenerates the JSON from the tree (first run / chore PR only).
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const LIMITS = 'scripts/file-size-limits.json';
export const MAX = 1500;
const DIRS = ['backend/app', 'frontend/src'];
const KEEP = /\.(php|vue|js|ts)$/;
const SKIP = /(?:^|\/)__tests__\/|\.(?:test|spec|generated)\./;

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else out.push(p);
  }
  return out;
}

export function check({ sizes, limits, baseLimits }) {
  const errors = [];
  for (const [file, lines] of Object.entries(sizes)) {
    if (lines <= MAX) continue;
    if (!(file in limits)) errors.push(`${file}: ${lines} lines > ${MAX}. Split it (see #6196); new files may not cross ${MAX} lines.`);
    else if (lines > limits[file]) errors.push(`${file}: ${lines} lines > its limit ${limits[file]}. Move the new code into its own class/component (#6196).`);
  }
  for (const [file, limit] of Object.entries(limits)) {
    if (!Number.isInteger(limit) || limit <= MAX) errors.push(`${LIMITS}: ${file} limit must be an integer above ${MAX}; remove the entry once the file is under ${MAX}`);
    if (baseLimits && !(file in baseLimits)) errors.push(`${LIMITS}: ${file} was added; the list can only shrink`);
    else if (baseLimits && limit > baseLimits[file]) errors.push(`${LIMITS}: ${file} limit rose ${baseLimits[file]} -> ${limit}; limits can only shrink`);
  }
  return errors;
}

function main() {
  const sizes = {};
  for (const dir of DIRS) {
    for (const abs of walk(path.join(ROOT, dir))) {
      const file = path.relative(ROOT, abs).split(path.sep).join('/');
      if (KEEP.test(file) && !SKIP.test(file)) sizes[file] = fs.readFileSync(abs, 'utf8').split('\n').length - 1;
    }
  }
  if (process.argv.includes('--write')) {
    // Limit = size rounded up to the next 100, plus 100: room for a small fix, not for a feature.
    const over = Object.fromEntries(Object.entries(sizes).filter(([, n]) => n > MAX)
      .map(([f, n]) => [f, Math.ceil(n / 100) * 100 + 100]).sort(([a], [b]) => a.localeCompare(b)));
    fs.writeFileSync(path.join(ROOT, LIMITS), `${JSON.stringify(over, null, 2)}\n`);
    return;
  }
  const limits = JSON.parse(fs.readFileSync(path.join(ROOT, LIMITS), 'utf8'));
  let baseLimits = null;
  const i = process.argv.indexOf('--vs-base');
  if (i !== -1) {
    const ref = process.argv[i + 1];
    execFileSync('git', ['rev-parse', '--verify', `${ref}^{commit}`], { cwd: ROOT, stdio: 'ignore' }); // fail closed on a bad ref
    let inBase = true;
    try {
      execFileSync('git', ['cat-file', '-e', `${ref}:${LIMITS}`], { cwd: ROOT, stdio: 'ignore' });
    } catch {
      inBase = false; // the base lacks the file: this is the introducing PR
    }
    // A base file that exists but is unreadable or invalid JSON throws here: fail closed.
    if (inBase) baseLimits = JSON.parse(execFileSync('git', ['show', `${ref}:${LIMITS}`], { cwd: ROOT, encoding: 'utf8' }));
  }
  const errors = check({ sizes, limits, baseLimits });
  if (errors.length) {
    console.error(errors.join('\n'));
    process.exit(1);
  }
  console.log(`file-size ratchet OK: ${Object.keys(limits).length} files over ${MAX} lines, none grew`);
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) main();
