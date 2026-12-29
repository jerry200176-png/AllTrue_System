// Run from frontend after vite build. All requests, including /api and telemetry,
// terminate in Playwright. No web server or production session is needed.
import { strict as assert } from 'node:assert';
import { existsSync, statSync } from 'node:fs';
import { resolve, sep } from 'node:path';
import { chromium, webkit } from '@playwright/test';

const root = resolve(process.argv[2] || 'dist_build');
assert.ok(existsSync(resolve(root, 'index.html')), 'Build the frontend first');
const origin = 'http://127.0.0.1:17887';
const engine = process.argv.includes('--webkit') ? webkit : chromium;
const browser = await engine.launch({ executablePath: process.env.PLAYWRIGHT_BROWSER_PATH });
try {
  for (const ext of ['css', 'js']) await checkRetry(ext);
} finally {
  await browser.close();
}

async function checkRetry(ext) {
  const page = await browser.newPage({ viewport: { width: 360, height: 740 }, serviceWorkers: 'block' });
  page.setDefaultTimeout(60_000);
  const user = { id: 900329, name: 'Acceptance', role: 'director', campuses: [1], must_change_password: false };
  await page.addInitScript((user) => {
    const fixture = { access_token: 'offline-fixture', user, expires_at: Math.floor(Date.now() / 1000) + 3600 };
    localStorage.setItem('alltrue_session', JSON.stringify(fixture));
    localStorage.setItem('app_branch', '1');
    sessionStorage.setItem('alltrue_brand_intro_seen_token', fixture.access_token);
  }, user);
  let online = false;
  let boots = 0;
  let loaded = 0;
  const requests = new Set();
  let writes = 0;
  let release;
  const hold = new Promise(resolve => { release = resolve; });
  const targets = path => path.includes('/BugReportLauncher-') && path.endsWith('.' + ext);
  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin !== origin) return route.abort();
    const path = url.pathname;
    if (request.method() !== 'GET') {
      if (path.includes('bug-report')) writes++;
      return route.fulfill({ status: 204, body: '' });
    }
    if (path.startsWith('/api/')) return route.fulfill({ json: path === '/api/v1/me' ? user : { data: [] } });
    if (path === '/') boots++;
    if (targets(path)) {
      requests.add(url.href);
      if (!online) {
        await hold;
        return route.abort('failed');
      }
      loaded++;
    }
    const file = resolve(root, '.' + (path === '/' ? '/index.html' : path));
    if (!file.startsWith(root + sep) || !existsSync(file) || !statSync(file).isFile()) return route.abort();
    return route.fulfill({ path: file });
  });
  const nextDownload = () => page.waitForRequest(r => targets(new URL(r.url()).pathname));
  const first = nextDownload();
  await page.goto(origin, { waitUntil: 'commit' });
  await first;
  await page.evaluate(() => {
    window.pendingDraft = '保留原稿';
    for (const description of ['第一份', '最後一份']) {
      window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: { description }, bubbles: true }));
    }
  });
  release();
  const retry = page.getByRole('button', { name: '重新載入工具' });
  const area = page.locator('#bug-report-description');
  await retry.waitFor();
  for (const width of [320, 390, 1280]) {
    await page.setViewportSize({ width, height: 740 });
    // A clickable button can still be partly hidden under the desktop sidebar.
    const exposed = await retry.evaluate(async button => {
      await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      const label = button.closest('[role="alert"]').querySelector('span');
      return button.getBoundingClientRect().height >= 44 &&
        document.documentElement.scrollWidth <= document.documentElement.clientWidth &&
        [label, button].every(el => Array.from(el.getClientRects()).every(rect =>
          [rect.left + 5, rect.right - 5].every(x => el.contains(document.elementFromPoint(x, rect.top + rect.height / 2)))));
    });
    assert.ok(exposed, 'Retry notice or action obscured at ' + width + 'px');
  }
  // Fail twice. A previous Chrome module-map failure must not short-circuit
  // the second download, and Vite must not skip a failed CSS preload.
  await Promise.all([nextDownload(), retry.click()]);
  await retry.waitFor();
  assert.equal(await area.count(), 0);
  assert.match(await retry.locator('..').innerText(), /先儲存/);
  online = true;
  await Promise.all([nextDownload(), retry.click()]);
  await area.waitFor();
  assert.equal(await area.inputValue(), '最後一份');
  assert.equal(await page.evaluate(() => window.pendingDraft), '保留原稿');
  assert.equal(await page.evaluate(() => Array.from(document.styleSheets)
    .some(s => s.href?.includes('BugReportLauncher-') && s.cssRules.length > 0)), true);
  assert.deepEqual({ boots, loaded, writes, forms: await area.count() }, { boots: 1, loaded: 1, writes: 0, forms: 1 });
  if (ext === 'js') {
    assert.equal(requests.size, 3);
    assert.equal(new Set(Array.from(requests, url => new URL(url).pathname)).size, 1);
  }
  await page.close();
  console.log(engine.name(), ext, 'passed');
}
