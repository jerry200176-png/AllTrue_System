// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { isFontCdn } from './fixtures/fontCdn.js';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const evidenceDir = process.env.UI_FOUNDATION_SHOT_DIR || path.resolve(__dirname, '../../docs/design/evidence');
const outDir = process.env.BINDING_MGMT_SHOT_DIR || path.join(evidenceDir, 'binding-management-clarity');
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '402', width: 402, height: 874 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];

const rows = [
  { id: 101, student_id: 201, student_name: '林小明', line_user_id_masked: 'U•••1234', campus_id: 1, campus_name: '內湖分校', bound_at: '2026-09-08T09:30:00+08:00', verified_at: '2026-09-08T09:35:00+08:00', status: 'verified' },
  { id: 102, student_id: 202, student_name: '陳小華', line_user_id_masked: 'U•••5678', campus_id: 1, campus_name: '內湖分校', bound_at: '2026-09-07T14:15:00+08:00', verified_at: null, status: 'unverified' },
];

async function installMock(page, { rejectFirstUnbind = false, holdFirstUnbind = false, holdFirstSearch = false, singleRow = false } = {}) {
  let listErrors = 0;
  const audit = { mutations: [], reads: [], release: null, releaseList: null, staleSearchRequest: null, releaseSearch: null, removed: [] };
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (method !== 'GET') {
      audit.mutations.push({ method, path: url.pathname, body: route.request().postData() });
      if (method !== 'DELETE' || url.pathname !== '/api/v1/bindings/101') {
        return route.fulfill({ status: 400, json: { message: 'Unexpected mock mutation' } });
      }
      if (holdFirstUnbind && audit.mutations.length === 1) {
        await new Promise((resolve) => { audit.release = resolve; });
      }
      if (rejectFirstUnbind && audit.mutations.length === 1) {
        return route.fulfill({ status: 422, json: { message: '測試拒絕：綁定未解除' } });
      }
      audit.removed.push(101);
      return route.fulfill({ status: 200, json: { status: 'deleted', binding_id: Number(url.pathname.split('/').pop()) } });
    }
    audit.reads.push({ path: url.pathname, query: Object.fromEntries(url.searchParams) });
    if (url.pathname.endsWith('/me')) {
      return route.fulfill({ json: { id: 9001, name: '合成主任', role: 'director', campuses: [1], capabilities: [] } });
    }
    if (url.pathname.endsWith('/me/pin/status')) {
      return route.fulfill({ json: { verified: true, pin_set: true } });
    }
    if (url.pathname.endsWith('/branches') || url.pathname.endsWith('/campuses')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([{ id: 1, name: '內湖分校' }, { id: 2, name: '大安分校' }]) });
    }
    if (url.pathname.endsWith('/binding-requests')) return route.fulfill({ json: { enabled: false, data: [] } });
    if (url.pathname.endsWith('/bindings/stats')) {
      if (mode === 'error') return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '綁定資料暫時無法載入' }) });
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ bound_count: (singleRow ? 1 : 2) - audit.removed.length, student_total: 8, unverified_bound_count: 1 }) });
    }
    if (url.pathname.endsWith('/bindings') && method === 'GET') {
      if (mode === 'error' && listErrors++ === 0) return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '綁定資料暫時無法載入' }) });
      if (mode === 'loading' && !audit.releaseList) {
        await new Promise(resolve => { audit.releaseList = resolve; });
      }
      const sourceRows = url.searchParams.get('page') === '2'
        ? [{ ...rows[1], id: 103, student_name: '第二頁學生' }]
        : (singleRow ? rows.slice(0, 1) : rows);
      const data = mode === 'empty' ? [] : sourceRows.filter((row) => !audit.removed.includes(row.id)).map((row) => mode === 'long' && row.id === 101
        ? { ...row, student_name: '測試學生超長姓名驗證卡片折行與操作仍可達' }
        : row);
      if (holdFirstSearch && url.searchParams.has('student_name') && !audit.releaseSearch) {
        audit.staleSearchRequest = route.request();
        await new Promise(resolve => { audit.releaseSearch = resolve; });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data, meta: { last_page: 2, total: data.length + 20 } }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
  return audit;
}

async function assertNoConsoleOrFailedRequests(page) {
  const consoleErrors = [];
  const failedRequests = [];
  page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
  page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
  return { consoleErrors, failedRequests };
}

for (const [width, height] of [[375, 800], [390, 844], [402, 874], [1536, 784]]) {
  for (const size of ['standard', 'medium', 'large']) {
    test(`binding search and expanded statistics fit @${width} ${size}`, async ({ page, browserName }) => {
      await page.setViewportSize({ width, height });
      const audit = await installMock(page);
      await page.route('**/api/v1/bindings/stats*', route => route.fulfill({
        json: { bound_count: 1304, student_total: 2501, unverified_bound_count: 75 },
      }));
      await page.goto('/binding-management-pilot-mount.html');
      await page.evaluate(textSize => { document.documentElement.dataset.textSize = textSize; }, size);

      const filters = page.getByRole('search', { name: '綁定篩選' });
      const stats = page.locator('[data-guide="binding-stats"]');
      const disclosure = stats.locator('summary');
      const listRows = page.locator(width < 768 ? '.bmp-mobile-card' : '.bmp-table tbody tr');
      await expect(listRows).toHaveCount(rows.length);
      await expect(disclosure).toContainText('52.1%');
      await page.evaluate(() => document.fonts.ready);
      await page.screenshot({ path: path.join(outDir, `${browserName}-search-${width}-${size}.png`) });
      await disclosure.click();
      await expect(stats.getByText('1304', { exact: true })).toBeVisible();
      for (const [index, row] of rows.entries()) {
        const name = listRows.nth(index).getByText(row.student_name, { exact: true });
        await expect(name).toBeVisible();
        const nameLines = await name.evaluate(element => {
          const range = document.createRange();
          range.selectNodeContents(element);
          const style = getComputedStyle(element);
          const lineHeight = parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.4;
          return range.getBoundingClientRect().height / lineHeight;
        });
        expect(nameLines).toBeLessThanOrEqual(1.6);
      }
      const rowEdges = await listRows.evaluateAll(elements => elements.map(row => row.getBoundingClientRect().left));
      expect(Math.max(...rowEdges) - Math.min(...rowEdges)).toBeLessThanOrEqual(1);
      const controls = filters.locator('input, select, button');
      await expect(controls).toHaveCount(4);
      for (const control of [disclosure, ...await controls.all()]) {
        const bounds = await control.boundingBox();
        expect(bounds?.height).toBeGreaterThanOrEqual(44);
        expect(bounds?.width).toBeGreaterThanOrEqual(44);
      }
      if (width < 768) {
        const filtersWidth = await filters.evaluate(element => element.clientWidth);
        expect(await stats.evaluate(element => element.clientWidth)).toBe(filtersWidth);
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
      expect(audit.mutations).toEqual([]);
    });
  }
}

test.describe('Binding Management clarity browser verification', () => {
  test('populated list uses cards on mobile and remains a table on desktop', async ({ page }) => {
    await installMock(page);
    const diagnostics = await assertNoConsoleOrFailedRequests(page);
    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto(`/binding-management-pilot-mount.html`);
      await page.waitForSelector('.bmp-page');
      await expect(page.getByRole('heading', { name: '家長 LINE 綁定' })).toBeVisible();
      await expect(page.getByRole('button', { name: '重新整理' })).toBeVisible();
      await expect(page.getByLabel('搜尋學生姓名')).toBeVisible();
      await expect(page.locator('.bmp-page strong').filter({ hasText: '林小明' })).toHaveCount(2);
      await expect(page.getByText('未驗證', { exact: true })).toHaveCount(3);
      if (viewport.width < 768) {
        await expect(page.locator('.bmp-mobile-list')).toBeVisible();
        await expect(page.locator('.bmp-mobile-card')).toHaveCount(2);
        await expect(page.locator('.bmp-desktop-table')).toBeHidden();
        await expect(page.getByRole('button', { name: '解除此筆綁定' }).first()).toBeVisible();
      } else {
        await expect(page.locator('.bmp-desktop-table')).toBeVisible();
        await expect(page.locator('.bmp-mobile-list')).toBeHidden();
        await expect(page.getByRole('button', { name: '解除 林小明 的綁定', exact: true })).toBeVisible();
      }
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2);
      expect(overflow).toBe(true);
      const controls = await page.locator('button, input, select').evaluateAll((nodes) => nodes.filter((node) => {
        const style = getComputedStyle(node);
        const rect = node.getBoundingClientRect();
        return style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 0 && rect.height > 0;
      }).map((node) => ({ text: node.textContent?.trim(), width: node.getBoundingClientRect().width, height: node.getBoundingClientRect().height })));
      expect(controls.filter((control) => control.width <= 0 || control.height < 44)).toEqual([]);
      await page.screenshot({ path: path.join(outDir, `populated-${viewport.name}.png`), fullPage: true });
    }
    expect(diagnostics.consoleErrors).toEqual([]);
    expect(diagnostics.failedRequests).toEqual([]);
  });

  test('portrait keeps the search and scope controls ahead of expandable statistics', async ({ page }) => {
    const audit = await installMock(page);
    for (const [width, height] of [[390, 844], [402, 874]]) {
      await page.setViewportSize({ width, height });
      await page.goto('/binding-management-pilot-mount.html');
      const filters = page.getByRole('search', { name: '綁定篩選' });
      const search = filters.getByRole('searchbox', { name: '搜尋學生姓名' });
      const campus = filters.getByLabel('分校');
      const status = filters.getByLabel('狀態');
      const stats = page.locator('[data-guide="binding-stats"]');
      const disclosure = stats.locator('summary');
      const guide = page.getByTestId('binding-guide').locator('summary');
      await expect(disclosure).toContainText('25.0%');
      await expect(campus).toBeDisabled();
      await expect(campus.locator('option:checked')).toHaveText('內湖分校');
      await expect(search).toHaveCSS('font-size', '17px');
      await expect(disclosure).toHaveCSS('font-size', '15px');
      await expect(guide).toHaveCSS('font-size', '15px');
      await page.evaluate(() => { document.documentElement.dataset.textSize = 'large'; });
      await expect(search).toHaveCSS('font-size', '19px');
      await expect(disclosure).toHaveCSS('font-size', '17px');
      await expect(guide).toHaveCSS('font-size', '17px');
      await page.evaluate(() => document.fonts.ready);
      const [searchBox, campusBox, statusBox] = await filters.locator('input, select').evaluateAll(
        elements => elements.map(element => element.getBoundingClientRect().toJSON()),
      );
      const [statsBox, guideBox] = await Promise.all([disclosure.boundingBox(), guide.boundingBox()]);
      for (const box of [searchBox, campusBox, statusBox, statsBox, guideBox]) {
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x + box.width).toBeLessThanOrEqual(width);
      }
      expect(searchBox.bottom).toBeLessThan(campusBox.top);
      expect(campusBox.right).toBeLessThan(statusBox.left);
      expect(Math.abs(campusBox.bottom - statusBox.bottom)).toBeLessThanOrEqual(1);
      expect(campusBox.bottom).toBeLessThan(statsBox.y);
      await expect(stats.getByText('已綁定 LINE')).toBeHidden();
      await disclosure.focus();
      await page.keyboard.press('Enter');
      await expect(stats.getByText('已綁定 LINE')).toBeVisible();
      await expect(stats.getByText('2/8')).toBeVisible();
      const expanded = await stats.boundingBox();
      expect(expanded.width).toBeGreaterThanOrEqual(searchBox.width);
      await page.keyboard.press('Enter');
      await expect(stats.getByText('已綁定 LINE')).toBeHidden();
      await guide.click();
      await expect(page.getByTestId('binding-guide').getByText('家長換了手機號碼', { exact: true })).toBeVisible();
      await guide.click();

      const listRequest = page.waitForRequest(request => {
        const url = new URL(request.url());
        return request.method() === 'GET' && url.pathname.endsWith('/bindings') && url.searchParams.get('status') === 'unverified';
      });
      await status.selectOption('unverified');
      const params = new URL((await listRequest).url()).searchParams;
      expect(params.get('campus_id')).toBe('1');
      expect(params.get('page')).toBe('1');
    }
    expect(audit.mutations).toEqual([]);
  });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`app shell keeps binding controls in portrait at ${width}`, async ({ page }) => {
      const audit = await installMock(page);
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
      });
      await page.goto('/pilot-mount.html?page=app&app_page=binding-management');

      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      const title = main.getByRole('heading', { name: '家長 LINE 綁定', exact: true });
      const search = main.getByRole('searchbox', { name: '搜尋學生姓名' });
      const list = main.getByRole('region', { name: /^綁定清單/ });
      const action = list.getByRole('button', { name: '解除此筆綁定' }).first();
      await expect(main.getByLabel('分校')).toBeDisabled();
      const firstName = list.getByRole('article').getByText('林小明', { exact: true });
      await expect(firstName).toBeInViewport({ ratio: 1 });
      await expect(search).toBeInViewport({ ratio: 1 });
      const [nameBox, navigationBox] = await Promise.all([
        firstName.boundingBox(),
        page.locator('.mobile-bottom-nav').boundingBox(),
      ]);
      expect(nameBox.y + nameBox.height).toBeLessThanOrEqual(navigationBox.y);
      await main.getByTestId('binding-guide').locator('summary').click({ trial: true });
      expect((await title.boundingBox()).x).toBe(16);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);

      const pageAxe = await new AxeBuilder({ page }).include('main .bmp-page').analyze();
      expect(pageAxe.violations.map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) }))).toEqual([]);
      await action.click();
      const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定', exact: true });
      const cancel = dialog.getByRole('button', { name: '取消', exact: true });
      await expect(cancel).toBeInViewport({ ratio: 1 });
      await dialog.evaluate(async element => {
        await Promise.allSettled(element.getAnimations({ subtree: true }).map(animation => animation.finished));
      });
      const dialogAxe = await new AxeBuilder({ page }).include('[role="alertdialog"]').analyze();
      expect(dialogAxe.violations.map(({ id, nodes }) => ({
        id, targets: nodes.map(({ target, failureSummary }) => ({ target, failureSummary })),
      }))).toEqual([]);
      await cancel.click();
      await expect(dialog).toBeHidden();
      await expect(action).toBeFocused();
      expect(audit.mutations).toEqual([]);
    });
  }

  test('unbind confirmation is keyboard reachable and preserves the destructive action boundary', async ({ page }) => {
    const audit = await installMock(page);
    await page.goto('/binding-management-pilot-mount.html');
    await page.waitForSelector('.bmp-desktop-table');
    await page.getByRole('button', { name: '解除 林小明 的綁定', exact: true }).click();
    const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定' });
    await expect(dialog).toContainText('林小明');
    await expect(dialog.getByRole('button', { name: '取消' })).toBeVisible();
    await expect(dialog.getByRole('button', { name: '確認解除' })).toBeVisible();
    await expect(dialog.getByRole('button', { name: '取消' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('button', { name: '解除 林小明 的綁定', exact: true })).toBeFocused();
    expect(audit.mutations).toEqual([]);
  });

  test('loading, empty, error recovery, and long Chinese content remain usable', async ({ page }) => {
    const audit = await installMock(page);
    await page.goto('/binding-management-pilot-mount.html?mode=loading');
    try {
      await expect.poll(() => audit.releaseList !== null).toBe(true);
      await expect(page.getByRole('status', { name: '載入中' })).toBeVisible();
    } finally {
      audit.releaseList?.();
    }
    await expect(page.locator('.bmp-desktop-table')).toBeVisible();

    await page.goto('/binding-management-pilot-mount.html?mode=empty');
    await expect(page.getByText('沒有符合條件的綁定')).toBeVisible();

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/binding-management-pilot-mount.html?mode=error');
    await expect(page.getByRole('alert')).toContainText('無法載入綁定資料');
    await expect(page.getByRole('alert')).toContainText('目前無法讀取綁定清單，請重試。');
    await page.getByRole('button', { name: '重試' }).click();
    await expect(page.locator('.bmp-mobile-card')).toHaveCount(2);

    await page.goto('/binding-management-pilot-mount.html?mode=long');
    await expect(page.locator('.bmp-mobile-card').first()).toContainText('測試學生超長姓名');
    await expect(page.getByRole('button', { name: '解除此筆綁定' }).first()).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2);
    expect(overflow).toBe(true);
  });
});

test('a late search cannot restore the binding removed at 402', async ({ page }) => {
  const audit = await installMock(page, { holdFirstSearch: true });
  await page.setViewportSize({ width: 402, height: 560 });
  await page.goto('/binding-management-pilot-mount.html');
  const firstCard = page.locator('.bmp-mobile-card').first();
  await expect(firstCard).toContainText('林小明');
  // Dispatch both events before the debounced search can replace the selected card.
  await page.evaluate(() => {
    const search = document.querySelector('#bmp-search');
    const trigger = document.querySelector('.bmp-mobile-card__action');
    if (!(search instanceof HTMLInputElement) || !(trigger instanceof HTMLElement)) throw new Error('Missing binding controls');
    search.value = '小';
    search.dispatchEvent(new Event('input', { bubbles: true }));
    trigger.click();
  });
  const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定' });
  const list = page.locator('.bmp-mobile-list');
  try {
    await expect.poll(() => audit.releaseSearch !== null).toBe(true);
    await dialog.getByRole('button', { name: '確認解除', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByLabel('搜尋學生姓名')).toBeFocused();
    const stale = page.waitForResponse(r => r.request() === audit.staleSearchRequest);
    audit.releaseSearch?.();
    await stale;
    await page.waitForLoadState('networkidle');
    await expect(list).toContainText('陳小華');
    await expect(list).not.toContainText('林小明');
    expect(audit.mutations).toEqual([{ method: 'DELETE', path: '/api/v1/bindings/101', body: null }]);
    expect(audit.reads.filter(r => r.path === '/api/v1/bindings' && r.query.student_name === '小')).toHaveLength(2);
  } finally {
    audit.releaseSearch?.();
  }
});

test('a campus switch invalidates an open unbind and isolates an in-flight result', async ({ page }) => {
  await page.setViewportSize({ width: 402, height: 874 });
  const accepted = Promise.withResolvers();
  const writes = [];
  const listReads = [];
  const statsReads = [];
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'DELETE') {
      writes.push(url.pathname);
      await accepted.promise;
      return route.fulfill({ json: { status: 'deleted', binding_id: Number(url.pathname.split('/').pop()) } });
    }
    if (request.method() !== 'GET') return route.fulfill({ status: 405, json: {} });
    const campus = Number(url.searchParams.get('campus_id'));
    if (url.pathname.endsWith('/binding-requests')) return route.fulfill({ json: { enabled: false, data: [] } });
    if (url.pathname.endsWith('/bindings/stats')) {
      statsReads.push(campus);
      return route.fulfill({ json: { student_total: 1, bound_count: 1, unverified_bound_count: 0 } });
    }
    if (url.pathname.endsWith('/bindings')) {
      listReads.push(campus);
      return route.fulfill({ json: { data: [{
        id: campus === 1 ? 601 : 602, student_id: campus, student_name: campus === 1 ? '合成原校學生' : '合成新校學生',
        campus_id: campus, campus_name: campus === 1 ? '內湖分校' : '大安分校', line_user_id_masked: 'U****TEST',
        status: 'verified',
      }] } });
    }
    return route.fulfill({ json: [] });
  });
  await page.goto('/binding-management-pilot-mount.html?mode=switch-branch');
  const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定' });
  const action = name => page.locator('.bmp-mobile-card').filter({ hasText: name }).getByRole('button', { name: '解除此筆綁定' });
  const oldCampusAction = action('合成原校學生');
  const newCampusAction = action('合成新校學生');
  const changeCampus = id => page.evaluate(id => window.__setBindingCampus(id), id);
  await oldCampusAction.click();
  await changeCampus(2);
  await expect(dialog).toHaveCount(0);
  await expect(newCampusAction).toBeEnabled();
  expect(writes).toEqual([]);

  await changeCampus(1);
  await oldCampusAction.click();
  const request = page.waitForRequest(req => req.method() === 'DELETE' && new URL(req.url()).pathname.endsWith('/bindings/601'));
  try {
    await dialog.getByRole('button', { name: '確認解除' }).click();
    await request;
    await changeCampus(2);
    await expect(dialog).toHaveCount(0);
    await expect(newCampusAction).toBeDisabled();
  } finally {
    accepted.resolve();
  }
  await expect(newCampusAction).toBeEnabled();
  expect(writes).toEqual(['/api/v1/bindings/601']);
  expect(listReads).toEqual([1, 2, 1, 2]);
  expect(statsReads).toEqual([1, 2, 1, 2]);
});

for (const role of ['director', 'super_admin']) {
  test(`one unbind stays pending and removes its row across directory changes for ${role}`, async ({ page }) => {
    await page.setViewportSize({ width: 402, height: 874 });
    const finishWrite = Promise.withResolvers();
    const writes = [];
    let removed = false;
    let listReads = 0;
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (request.method() === 'DELETE') {
        writes.push(url.pathname);
        await finishWrite.promise;
        removed = true;
        return route.fulfill({ json: { status: 'deleted', binding_id: Number(url.pathname.split('/').pop()) } });
      }
      if (request.method() !== 'GET') return route.fulfill({ status: 405, json: {} });
      if (url.pathname.endsWith('/bindings/stats')) {
        return route.fulfill({ json: { student_total: 2, bound_count: removed ? 1 : 2, unverified_bound_count: 0 } });
      }
      if (url.pathname.endsWith('/bindings')) {
        listReads += 1;
        const student = { id: 601, student_id: 51, student_name: '合成解除學生', campus_id: 1, campus_name: '內湖分校', status: 'verified' };
        const otherStudent = { ...student, id: 603, student_id: 53, student_name: '合成保留學生' };
        return route.fulfill({ json: { data: removed ? [otherStudent] : [student, otherStudent] } });
      }
      return route.fulfill({ json: [] });
    });
    await page.goto(`/binding-management-pilot-mount.html?mode=switch-branch&role=${role}`);
    const cards = page.locator('.bmp-mobile-card');
    const target = cards.filter({ hasText: '合成解除學生' });
    const trigger = target.getByRole('button', { name: '解除此筆綁定' });
    const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定' });
    await trigger.click();
    const sent = page.waitForRequest(req => req.method() === 'DELETE');
    try {
      await dialog.getByRole('button', { name: '確認解除' }).click();
      await sent;
      if (role === 'director') {
        await page.evaluate(() => window.__remountBindingDirectory());
      } else {
        await page.locator('#bmp-campus').evaluate(element => {
          const select = /** @type {HTMLSelectElement} */ (element);
          // Trigger the model update independently of the dialog's modal overlay.
          select.value = '1';
          select.dispatchEvent(new Event('change', { bubbles: true }));
        });
      }
      await expect.poll(() => listReads).toBe(2);
      await expect(dialog).toHaveCount(0);
      await expect(trigger).toBeDisabled();
      await trigger.dispatchEvent('click');
      await expect(dialog).toHaveCount(0);
    } finally {
      finishWrite.resolve();
    }
    await expect(target).toHaveCount(0);
    await expect(cards.filter({ hasText: '合成保留學生' })).toBeVisible();
    await expect(page.locator('[data-guide="binding-stats"] summary')).toContainText('50.0%');
    expect(writes).toEqual(['/api/v1/bindings/601']);
  });
}

// Preserve #2660 coverage against deployed canonical #2846; never use production bindings.
test('shared pagination remains visible and campus-scoped on mobile and desktop', async ({ page }) => {
  const audit = await installMock(page);
  for (const width of [390, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/binding-management-pilot-mount.html');
    const pager = page.locator('.bmp-pagination');
    await expect(pager).toBeVisible();
    await expect(pager.getByRole('button', { name: '上一頁' })).toBeDisabled();
    await pager.getByRole('button', { name: '下一頁' }).click();
    await expect(page.locator('.bmp-page-info')).toContainText('第 2 / 2 頁');
    await expect(pager.getByRole('button', { name: '下一頁' })).toBeDisabled();
    const visibleList = page.locator(width === 390 ? '.bmp-mobile-list' : '.bmp-desktop-table');
    await expect(visibleList).toContainText('第二頁學生');
    expect(audit.reads.filter((r) => r.path === '/api/v1/bindings').at(-1).query)
      .toEqual({ page: '2', per_page: '20', campus_id: '1' });
    await pager.getByRole('button', { name: '上一頁' }).click();
    await expect(page.locator('.bmp-page-info')).toContainText('第 1 / 2 頁');
  }
  expect(audit.mutations).toEqual([]);
});

for (const width of [390, 402, 1440]) {
  const mobile = width < 768;
  async function openFirst(page) {
    await page.setViewportSize({ width, height: mobile ? 560 : 900 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    if (mobile) await page.addInitScript(() => {
      localStorage.setItem('alltrue_text_size', 'large');
      document.documentElement.setAttribute('data-text-size', 'large');
    });
    await page.goto('/binding-management-pilot-mount.html');
    const opener = mobile
      ? page.getByRole('button', { name: '解除此筆綁定' }).first()
      : page.getByRole('button', { name: '解除 林小明 的綁定', exact: true });
    await opener.click();
    const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定' });
    await expect(dialog).toBeVisible();
    return { dialog, opener };
  }

  test(`cancel never sends an unbind mutation at ${width}`, async ({ page }) => {
    const audit = await installMock(page);
    const { dialog, opener } = await openFirst(page);
    await expect(dialog.getByText('內湖分校', { exact: true })).toBeVisible();
    await expect(dialog.getByText('U•••1234', { exact: true })).toBeVisible();
    for (const name of ['取消', '確認解除']) {
      const button = dialog.getByRole('button', { name, exact: true });
      await expect(button).toBeInViewport();
      expect(await button.evaluate(el => el instanceof HTMLElement ? el.offsetHeight : 0)).toBeGreaterThanOrEqual(44);
    }
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await dialog.getByRole('button', { name: '取消' }).click();
    await expect(dialog).toBeHidden();
    await expect(opener).toBeFocused();
    expect(audit.mutations).toEqual([]);
  });

  test(`successful unbind closes confirmation once and preserves other rows at ${width}`, async ({ page }) => {
    const audit = await installMock(page);
    const { dialog } = await openFirst(page);
    await dialog.getByRole('button', { name: '確認解除' }).click();
    await expect(dialog).toBeHidden();
    expect(audit.mutations).toEqual([{ method: 'DELETE', path: '/api/v1/bindings/101', body: null }]);
    const visibleList = page.locator(mobile ? '.bmp-mobile-list' : '.bmp-desktop-table');
    await expect(visibleList).not.toContainText('林小明');
    await expect(visibleList).toContainText('陳小華');
    await expect(page.getByLabel('搜尋學生姓名')).toBeFocused();
    await expect.poll(() => audit.reads.filter((r) => r.path === '/api/v1/bindings/stats').length).toBe(2);
  });

  test(`last-row success closes dialog and refreshes the empty list at ${width}`, async ({ page }) => {
    const audit = await installMock(page, { singleRow: true });
    const { dialog } = await openFirst(page);
    await dialog.getByRole('button', { name: '確認解除' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByText('沒有符合條件的綁定')).toBeVisible();
    expect(audit.mutations).toEqual([{ method: 'DELETE', path: '/api/v1/bindings/101', body: null }]);
    await expect.poll(() => audit.reads.filter((r) => r.path === '/api/v1/bindings').length).toBe(2);
  });

  test(`pending guard and failed-unbind retry preserve confirmation at ${width}`, async ({ page }) => {
    const audit = await installMock(page, { rejectFirstUnbind: true, holdFirstUnbind: true });
    const { dialog } = await openFirst(page);
    const confirm = dialog.getByRole('button', { name: '確認解除' });
    await confirm.click();
    await expect(confirm).toBeDisabled();
    await confirm.dispatchEvent('click');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeVisible();
    await expect.poll(() => audit.mutations.length).toBe(1);
    audit.release();
    await expect(dialog.getByRole('alert')).toContainText('測試拒絕：綁定未解除');
    await expect(confirm).toBeEnabled();
    await expect(page.locator(mobile ? '.bmp-mobile-card' : '.bmp-desktop-table tbody tr')).toHaveCount(2);
    await confirm.click();
    await expect(dialog).toBeHidden();
    expect(audit.mutations).toEqual(Array(2).fill({ method: 'DELETE', path: '/api/v1/bindings/101', body: null }));
  });
}

for (const [width, response] of [
  [320, { status: 500, json: { message: 'Server Error' } }],
  [390, { status: 200, json: { status: 'deleted', binding_id: 987 } }],
  [1280, { status: 200, json: {} }],
]) {
  test('in-app 699 + 700: channel evidence and read-only recovery at ' + width, async ({ page }) => {
    await page.setViewportSize({ width, height: width < 768 ? 650 : 880 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const audit = await installMock(page);
    let deletes = 0;
    await page.route('**/api/v1/bindings/101', route => {
      expect(route.request().method()).toBe('DELETE');
      deletes++;
      return route.fulfill(response);
    });
    await page.route('**/api/v1/bindings/stats**', route => route.fulfill({
      json: { bound_count: 1, student_total: 2, recent_line_replies: [
        { at: '2026-12-29T17:51:01+08:00', outcome: 'accepted' },
        { at: '2026-12-29T17:45:20+08:00', outcome: 'unknown' },
        { at: '2026-12-29T17:43:11+08:00', outcome: 'rejected' },
      ] },
    }));
    await page.goto('/binding-management-pilot-mount.html');
    const guide = page.getByTestId('binding-guide');
    await guide.locator('summary').click();
    await expect(guide.getByText('家長沒有收到任何回覆')).toBeVisible();
    await expect(guide).toContainText('17:51');
    await expect(guide).toContainText('LINE 拒收');
    await expect(guide).toContainText('LINE 已受理');
    await expect(guide).not.toContainText('已送達');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await guide.locator('summary').click();
    await page.getByRole('button', { name: width < 768 ? '解除此筆綁定' : '解除 林小明 的綁定', exact: true }).first().click();
    const dialog = page.getByRole('alertdialog');
    await dialog.getByRole('button', { name: '確認解除' }).click();
    await expect(dialog.getByRole('alert')).toContainText('還無法確認是否已解除');
    await expect(dialog).not.toContainText('Server Error');
    await expect(dialog.getByRole('button', { name: '確認解除' })).toHaveCount(0);
    const before = audit.reads.filter(r => r.path.endsWith('/bindings')).length;
    const recheck = dialog.getByRole('button', { name: '重新查詢清單' });
    await expect(recheck).toBeInViewport();
    await recheck.click();
    await expect(dialog).toBeHidden();
    await expect.poll(() => audit.reads.filter(r => r.path.endsWith('/bindings')).length).toBe(before + 1);
    expect(deletes).toBe(1);
    expect(audit.mutations).toEqual([]);
  });
}
