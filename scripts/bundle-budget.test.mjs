import assert from 'node:assert/strict';
import test from 'node:test';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { gzipSync } from 'node:zlib';
import { buildReport, summarizeAssets } from './bundle-budget.mjs';
import { parentStartup, PARENT_APP_LIMIT, PARENT_STARTUP_LIMIT } from '../frontend/scripts/parent-startup-budget.mjs';

const cssFixture = [
  { name: 'index-ABC123.css', size: 104537 },
  { name: 'CourseManagement-XYZ.css', size: 69666 },
  { name: 'LearningRecordsPage-XYZ.css', size: 69393 },
  { name: 'RocRankBadge-XYZ.css', size: 57 },
];

test('sums entry-prefixed chunks into initial, separate from lazy chunks', () => {
  const result = summarizeAssets(cssFixture, { entryPrefix: 'index-' });
  assert.equal(result.initial, 104537);
});

test('identifies the largest lazy-route chunk by name and size', () => {
  const result = summarizeAssets(cssFixture, { entryPrefix: 'index-' });
  assert.deepEqual(result.largestLazy, { name: 'CourseManagement-XYZ.css', size: 69666 });
});

test('reports total size and chunk count across all chunks, including the entry chunk', () => {
  const result = summarizeAssets(cssFixture, { entryPrefix: 'index-' });
  assert.equal(result.total, 104537 + 69666 + 69393 + 57);
  assert.equal(result.count, 4);
});

test('sums multiple entry-prefixed files into initial (mirrors Vite multi-entry output)', () => {
  const files = [
    { name: 'index-a.css', size: 100 },
    { name: 'index-b.css', size: 50 },
    { name: 'Lazy-c.css', size: 10 },
  ];
  const result = summarizeAssets(files, { entryPrefix: 'index-' });
  assert.equal(result.initial, 150);
  assert.equal(result.total, 160);
});

test('largestLazy is null when every chunk is an entry chunk (no lazy routes)', () => {
  const files = [{ name: 'index-a.css', size: 10 }];
  const result = summarizeAssets(files, { entryPrefix: 'index-' });
  assert.equal(result.largestLazy, null);
});

test('throws instead of silently reporting a 0 KB metric when no chunk matches the entry prefix', () => {
  // This is the failure mode a Vite output-naming change would trigger: the
  // pre-#1273 bash step would have computed CSS_SIZE="" -> CSS_KB=0 and
  // reported the budget as satisfied. This must fail loudly instead.
  const files = [{ name: 'Lazy-only.css', size: 10 }];
  assert.throws(
    () => summarizeAssets(files, { entryPrefix: 'index-', label: 'css' }),
    /no entry chunk found matching prefix "index-" for css/
  );
});

test('buildReport scans a real directory, excludes .map files, and matches summarizeAssets', () => {
  const dir = mkdtempSync(join(tmpdir(), 'bundle-budget-test-'));
  try {
    writeFileSync(join(dir, 'index-abc.js'), 'x'.repeat(10));
    writeFileSync(join(dir, 'index-abc.js.map'), 'x'.repeat(999));
    writeFileSync(join(dir, 'index-abc.css'), 'x'.repeat(20));
    writeFileSync(join(dir, 'Lazy-xyz.css'), 'x'.repeat(5));

    const report = buildReport(dir);

    assert.equal(report.js.initial, 10);
    assert.equal(report.js.count, 1, '.js.map must be excluded from the chunk count');
    assert.equal(report.css.initial, 20);
    assert.equal(report.css.total, 25);
    assert.deepEqual(report.css.largestLazy, { name: 'Lazy-xyz.css', size: 5 });
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('buildReport throws when the JS entry chunk is missing (Vite naming change)', () => {
  const dir = mkdtempSync(join(tmpdir(), 'bundle-budget-test-'));
  try {
    writeFileSync(join(dir, 'main-abc.js'), 'x'.repeat(10)); // renamed away from index-*
    writeFileSync(join(dir, 'index-abc.css'), 'x'.repeat(20));

    assert.throws(() => buildReport(dir), /no entry chunk found matching prefix "index-" for js/);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

// #6195 — budget the parent entry's actual static dependency graph, including
// Vite's route preload, not every route the same user could eventually open.
function parentBundle() {
  const js = (code, imports, css = []) => ({
    type: 'chunk', code, imports, viteMetadata: { importedCss: new Set(css) },
  });
  return {
    'renamed.js': { ...js('start', ['shared.js'], ['common.css']), isEntry: true,
      dynamicImports: ['unrelated.js', 'next.js'] },
    'shared.js': js('shared', ['cycle.js'], ['common.css']),
    'cycle.js': js('cycle', ['shared.js']),
    'next.js': { ...js('portal', ['shared.js', 'input.js'], ['portal.css']),
      facadeModuleId: '/checkout/src/pages/ParentPortal.vue', dynamicImports: ['transcript.js'] },
    'input.js': js('form', [], ['common.css']),
    'common.css': { type: 'asset', source: '.common{}' },
    'portal.css': { type: 'asset', source: Buffer.from('.login{}') },
    'unrelated.js': js('employee-only', []),
    'transcript.js': js('later', []),
  };
}

test('parent startup includes the entry, portal, transitive imports and style assets once', () => {
  const expected = ['start', 'shared', 'cycle', 'portal', 'form', '.common{}', '.login{}']
    .reduce((total, file) => total + gzipSync(file, { level: 6 }).length, 0);
  const report = parentStartup(parentBundle());
  assert.deepEqual(report, { files: 7, bytes: expected, appBytes: expected });
  assert.equal(parentStartup(parentBundle(), expected).bytes, expected);
  assert.throws(() => parentStartup(parentBundle(), expected - 1), /exceed/i);
});

test('a second static import from a shared chunk is charged even after a rename', () => {
  const bundle = parentBundle();
  const base = parentStartup(bundle);
  bundle['cycle.js'].imports.push('transcript.js');
  assert.equal(parentStartup(bundle).bytes, base.bytes + gzipSync('later').length);
});

test('parent budget never reports a deceptively small result for an incomplete graph', () => {
  for (const change of [
    b => { delete b['renamed.js']; },
    b => { delete b['next.js']; },
    b => { b['next.js'].facadeModuleId = '/other/ParentPortal.vue'; },
    b => { delete b['input.js']; },
    b => { delete b['common.css']; },
    b => { delete b['cycle.js'].imports; },
    b => { delete b['shared.js'].viteMetadata; },
    b => { b['next.js'].viteMetadata.importedCss = null; },
    b => { b['renamed.js'].code = ''; },
    b => { b['portal.css'].source = Buffer.alloc(0); },
    b => { b['renamed.js'].viteMetadata.importedCss.add('shared.js'); },
  ]) {
    const bundle = parentBundle();
    change(bundle);
    assert.throws(() => parentStartup(bundle), /parent startup/i);
  }
});

test('an extracted shared chunk still contains the parent module when its facade is virtual', () => {
  const bundle = parentBundle();
  const expected = parentStartup(bundle);
  const portal = bundle['next.js'];
  portal.modules = { 'D:\\work\\src\\pages\\ParentPortal.vue': {} };
  portal.facadeModuleId = null;
  assert.deepEqual(parentStartup(bundle), expected);
});

test('a build without full telemetry cannot spend its savings on more application code', () => {
  const bundle = parentBundle();
  const total = parentStartup(bundle).bytes;
  assert.equal(PARENT_STARTUP_LIMIT, 285_000);
  assert.equal(PARENT_APP_LIMIT, 230_000);
  assert.throws(() => parentStartup(bundle, total, total - 1), /application.*exceed/i);
  bundle['input.js'].name = 'vendor-sentry';
  const app = total - gzipSync('form', { level: 6 }).length;
  assert.deepEqual(parentStartup(bundle, total, app), { files: 7, bytes: total, appBytes: app });
  assert.throws(() => parentStartup(bundle, total - 1, app), /startup.*exceed/i);
});
