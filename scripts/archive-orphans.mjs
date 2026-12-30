#!/usr/bin/env node
// ABOUTME: Lists files under docs/archive that no surviving tracked file refers to by path or name.
// ABOUTME: Run with no flag to print them, or with --check to exit 1 while any remain.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ARCHIVE = 'docs/archive/';

// Kept whether or not anything refers to them.
const PROTECTED = [
  [/^docs\/archive\/[^/]+$/, '封存區最上層文件（docs/INDEX.md 以清單與萬用字元列出）'],
  [/^docs\/archive\/control-plane-shadow-v1\//, '整個資料夾被 docs/INDEX.md、.gitignore、security-filter-repo.sh 引用，含 ADR 與審查紀錄'],
  [/\/(README\.md|TOPIC-INDEX\.md|list-plans-by-topic\.py)$/, '資料夾的索引與索引工具'],
  [/incident|huang-pinhao|billing_void|reconciliation|data-ops|runbook/i, '事故、正式資料處理或操作手冊紀錄'],
  [/security|_pii_|備份/i, '資安、個資或備份相關紀錄'],
];

const tracked = execFileSync('git', ['ls-files', '-z'], { cwd: root, maxBuffer: 64 * 1024 * 1024 })
  .toString('utf8')
  .split('\0')
  .filter(Boolean);
const archived = tracked.filter((file) => file.startsWith(ARCHIVE));

function read(file) {
  const full = path.join(root, file);
  if (!fs.existsSync(full) || !fs.lstatSync(full).isFile()) return '';
  return fs.readFileSync(full, 'utf8').normalize('NFC');
}

// A reference is the file name, its name without extension, or the URL-encoded name.
function namesOf(file) {
  const base = path.posix.basename(file).normalize('NFC');
  const stem = base.replace(/(\.plan)?\.[^.]+$/, '');
  return [stem.length >= 12 ? stem : base, encodeURI(base)];
}

const kept = new Map();
for (const file of archived) {
  const rule = PROTECTED.find(([pattern]) => pattern.test(file));
  if (rule) kept.set(file, rule[1]);
  else if (read(file).includes('法遵')) kept.set(file, '內文有法遵考量');
}

const orphans = new Set(archived.filter((file) => !kept.has(file)));
// This script names files in its own rules, so it does not count as a referrer.
const self = 'scripts/archive-orphans.mjs';
const queue = tracked.filter((file) => file !== self && !orphans.has(file));

// Each surviving file can keep further archived files alive.
while (queue.length > 0) {
  const source = queue.pop();
  const text = read(source);
  for (const file of orphans) {
    if (!namesOf(file).some((name) => text.includes(name))) continue;
    orphans.delete(file);
    kept.set(file, `被 ${source} 引用`);
    queue.push(file);
  }
}

const list = [...orphans].sort();
const bytes = list.reduce((sum, file) => sum + fs.statSync(path.join(root, file)).size, 0);
const summary = `${archived.length} archived, ${kept.size} kept, ${list.length} unreferenced (${bytes} bytes)`;

if (process.argv.includes('--kept')) {
  for (const [file, reason] of [...kept].sort()) console.log(`${file}\t${reason}`);
} else if (process.argv.includes('--check')) {
  for (const file of list) console.error(file);
  console.log(summary);
  process.exitCode = list.length > 0 ? 1 : 0;
} else {
  for (const file of list) console.log(file);
  console.error(summary);
}
