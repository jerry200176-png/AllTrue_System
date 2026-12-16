import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

// Fixture-only specs (pilot-mount.html on the fake-data Vite server) must skip themselves when the
// live-site UI Smoke run sets SMOKE_BASE_URL, and must stay in the UI-foundation matcher.
const read = (name) => readFileSync(new URL(`../../${name}`, import.meta.url), 'utf8');
const FIXTURE_ONLY = ['ui-foundation-layout-guard', 'ui-foundation-overlay-gallery'];

test('fixture-only specs skip under SMOKE_BASE_URL', () => {
  for (const name of FIXTURE_ONLY) {
    assert.match(read(`e2e/${name}.spec.js`), /^test\.skip\(Boolean\(process\.env\.SMOKE_BASE_URL\),/m, `${name} must skip in UI Smoke`);
  }
});

test('UI foundation config still runs the fixture-only specs and does not set SMOKE_BASE_URL', () => {
  const text = read('playwright.ui-foundation.config.js');
  for (const name of FIXTURE_ONLY) assert.ok(text.includes(name), `${name} must stay in the ui-foundation matcher`);
  assert.ok(!text.includes('SMOKE_BASE_URL'));
});

// Load the same Playwright config in an isolated module instance for each mode.
// No server or browser is started by reading this config.
async function serverFor({ ci, fixture, boundary, course }) {
  const prior = process.env;
  try {
    process.env = {
      ...prior, CI: ci ? '1' : '', TRUEFIT_FIXTURE: fixture ? '1' : '',
      TRUEFIT_PRODUCTION_BOUNDARY: boundary ? '1' : '', VITE_COURSE_MANAGER_V1: course ? 'true' : '',
    };
    const config = new URL('../../playwright.ui-foundation.config.js', import.meta.url);
    config.searchParams.set('variant', JSON.stringify({ ci, fixture, boundary, course }));
    return (await import(config.href)).default.webServer;
  } finally {
    process.env = prior;
  }
}

test('only normal CI uses the bundled page fixtures, including the course flag job', async () => {
  for (const course of [false, true]) {
    const server = await serverFor({ ci: true, course });
    assert.match(server.command, /^npm run sync-release-notes && node e2e\/fixtures\/ui-foundation\/ci-server\.mjs$/);
    assert.equal(server.url, 'http://127.0.0.1:5177/pilot-mount.html');
    assert.equal(server.reuseExistingServer, false);
  }
});

test('local development and both TrueFit modes retain their own servers', async () => {
  for (const options of [{}, { ci: true, fixture: true }]) {
    const server = await serverFor(options);
    assert.match(server.command, /&& npx vite --config vite\.ui-foundation\.config\.js$/);
    assert.equal(server.url, 'http://127.0.0.1:5177/pilot-mount.html');
    assert.equal(server.reuseExistingServer, !options.ci);
  }
  const boundary = await serverFor({ ci: true, boundary: true });
  assert.match(boundary.command, /vite build .*--mode production .*&& npx vite preview .*--port 5178 --strictPort/);
  assert.equal(boundary.url, 'http://127.0.0.1:5178/pilot-mount.html');
});
