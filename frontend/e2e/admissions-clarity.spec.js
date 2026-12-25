// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';

const inquiry = {
  id: 7101,
  campus_id: 1,
  status: 'new',
  student_name: '林小安超長姓名用來驗證招生清單與詳情在手機仍然可讀',
  parent_name: '林媽媽',
  parent_phone: '0912-345-678',
  grade: '國中一年級',
  school_name: '台北市立示範國民中學',
  subject: '英文',
  preferred_slots: ['平日晚上', '週六下午'],
  public_notes: '希望加強長篇閱讀與段落寫作，家長希望先了解老師教學方式與可安排時段。',
  owner_id: null,
  owner_name: null,
  next_action: 'claim',
  follow_up_at: '2099-12-31',
  staff_notes: '',
  history: [{ occurred_at: '2026-09-09T08:00:00Z', reason_code: 'submit' }],
};

const detail = { ...inquiry };

async function installAdmissionMocks(page, mode = 'normal') {
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname.endsWith('/branches')) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([{ id: 1, name: '大安分校' }, { id: 2, name: '木柵分校' }]) });
      return;
    }
    if (url.pathname === '/api/v1/admission-inquiries' && request.method() === 'GET') {
      if (mode === 'loading') return new Promise(() => {});
      if (mode === 'error') {
        await route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: '招生詢問暫時無法載入' }) });
        return;
      }
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: mode === 'empty' ? [] : [inquiry] }) });
      return;
    }
    if (url.pathname === '/api/v1/admission-inquiries/7101' && request.method() === 'GET') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(detail) });
      return;
    }
    if (url.pathname === '/api/v1/teachers' && request.method() === 'GET') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([{ id: 81, name: '王老師' }]) });
      return;
    }
    if (url.pathname.startsWith('/api/v1/admission-inquiries/')) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
      return;
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
}

test.describe('Admissions Director workflow real Vue page', () => {
  const viewports = [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ];

  for (const viewport of viewports) {
    test(`keeps inquiry actions reachable with long content @${viewport.name}`, async ({ page }) => {
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
      });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
      await installAdmissionMocks(page);
      await page.setViewportSize(viewport);
      await page.goto('/pilot-mount.html?page=admissions&branch=1');

      await expect(page.getByRole('heading', { name: '新生問班' })).toBeVisible();
      await expect(page.getByRole('heading', { name: '林小安超長姓名用來驗證招生清單與詳情在手機仍然可讀' })).toBeVisible();
      await expect(page.getByRole('button', { name: '由我負責' })).toBeVisible();
      await expect(page.getByRole('button', { name: '記錄已電訪聯絡' })).toBeVisible();

      const controls = page.locator('.admission-page-staff button:visible');
      const dimensions = await controls.evaluateAll((elements) => elements.map((element) => ({
        height: element.getBoundingClientRect().height,
        visible: Boolean(element.offsetWidth || element.offsetHeight || element.getClientRects().length),
      })));
      expect(dimensions.every(({ visible }) => visible)).toBe(true);
      expect(dimensions.every(({ height }) => height >= 44)).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);

      if (viewport.name === '390' || viewport.name === '1440') {
        await page.screenshot({ path: `/tmp/alltrue-admissions-after-20260909/vue-admissions-normal-${viewport.name}.png`, fullPage: true });
      }
    });
  }

  test('supports the one-next-action workflow and status feedback', async ({ page }) => {
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await installAdmissionMocks(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=admissions&branch=1');

    await page.getByRole('button', { name: '由我負責' }).click();
    await expect(page.getByRole('button', { name: '由我負責' })).toBeVisible();
    await page.getByRole('button', { name: /家長已明確預約/ }).click();
    await expect(page.getByRole('button', { name: '建立試聽（帶入學生資料）' })).toBeVisible();
    const copy = page.getByRole('button', { name: '複製大安分校問班連結', exact: true });
    await expect(copy).toContainText('複製大安分校問班連結');
    await expect(page.getByRole('button', { name: '查看表單（公開問班）', exact: true })).toContainText('查看表單');
    await copy.click();
    await expect(page.getByRole('button', { name: '已複製大安分校問班連結' })).toBeVisible();
  });

  test('makes empty and loading states explicit', async ({ page }) => {
    await installAdmissionMocks(page, 'empty');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=admissions&branch=1');
    await expect(page.getByRole('heading', { name: '目前沒有新詢問' })).toBeVisible();
    await expect(page.getByRole('button', { name: '複製大安分校問班連結' }).last()).toBeVisible();

    await page.unroute('**/api/v1/**');
    await installAdmissionMocks(page, 'loading');
    await page.reload();
    await expect(page.getByRole('status', { name: '載入詢問中' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
  });

  test('surfaces controlled load errors without unexpected console or request failures', async ({ page }) => {
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => {
      if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
    await installAdmissionMocks(page, 'error');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=admissions&branch=1');
    await expect(page.getByRole('alert')).toContainText('招生詢問暫時無法載入');
    await expect(page.getByRole('heading', { name: '目前沒有新詢問' })).toHaveCount(0);
    await expect(page.locator('.admission-stats-strip')).toHaveCount(0);
    await installAdmissionMocks(page, 'empty');
    await page.getByRole('button', { name: '重新整理' }).click();
    await expect(page.getByRole('heading', { name: '目前沒有新詢問' })).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
    expect(consoleErrors.filter((message) => !message.includes('status of 503 (Service Unavailable)'))).toEqual([]);
    expect(failedRequests).toEqual([]);
  });
});

for (const width of [390, 1280]) {
  test('finds inquiry 51 and keeps the correct week, record and follow-up day @' + width, async ({ page }) => {
    const visits = [];
    const writes = [];
    await installAdmissionMocks(page);
    await page.route('**/api/v1/admission-inquiries**', async route => {
      const request = route.request();
      const url = new URL(request.url());
      const endpoint = url.pathname.split('/admission-inquiries')[1];
      if (!endpoint && request.method() === 'GET') {
        const current = Number(url.searchParams.get('page') || 1);
        visits.push([url.searchParams.get('campus_id'), current]);
        const data = Array.from({ length: current === 1 ? 50 : 1 }, (_, i) => ({
          id: current === 1 ? 100 - i : 50, campus_id: 1, status: 'new', subject: '英文',
          student_name: current === 1 ? '林***' : '張***', parent_phone: '******5678',
        }));
        return route.fulfill({ json: { data, current_page: current, last_page: 2, total: 51,
          summary: { this_week: 7, due: 5, unclaimed: 51 } } });
      }
      if (request.method() === 'GET' && ['/100', '/50'].includes(endpoint)) {
        return route.fulfill({ json: { ...detail, id: Number(endpoint.slice(1)),
          student_name: endpoint === '/50' ? '張同學' : '林同學', follow_up_at: '2026-12-13T16:00:00.000000Z' } });
      }
      if (request.method() === 'POST' && endpoint === '/50/follow-up') {
        writes.push([endpoint, request.postDataJSON().follow_up_at]);
        return route.fulfill({ json: {} });
      }
      return route.fulfill({ status: 404, json: {} });
    });
    await page.setViewportSize({ width, height: 844 });
    await page.goto('/pilot-mount.html?page=admissions&branch=1');
    await expect(page.locator('.admission-queue-item')).toHaveCount(50);
    await expect(page.getByText('本週新問班 7 筆')).toBeVisible();
    await expect(page.getByText('共 51 筆詢問')).toBeVisible();
    if (process.env.ADMISSIONS_SHOT_DIR) {
      await page.screenshot({ path: process.env.ADMISSIONS_SHOT_DIR + '/page-1-' + width + '.png', fullPage: true });
    }
    const next = page.getByRole('button', { name: '下一頁' });
    expect((await next.boundingBox())?.height).toBeGreaterThanOrEqual(44);
    await next.click();
    await expect(page.locator('.admission-queue-item')).toHaveCount(1);
    await expect(page.locator('.admission-queue-item')).toBeFocused();
    await expect(next).toBeDisabled();
    await expect(page.getByRole('heading', { name: '張同學' })).toBeVisible();
    await expect(page.getByLabel('下次追蹤日期')).toHaveValue('2026-12-14');
    if (process.env.ADMISSIONS_SHOT_DIR) {
      await page.screenshot({ path: process.env.ADMISSIONS_SHOT_DIR + '/page-2-' + width + '.png', fullPage: true });
    }
    await page.getByRole('button', { name: '儲存追蹤' }).click();
    await expect.poll(() => visits.length).toBe(3);
    await expect(page.getByRole('heading', { name: '張同學' })).toBeVisible();
    await page.getByRole('button', { name: '上一頁' }).click();
    await expect(page.getByRole('heading', { name: '林同學' })).toBeVisible();
    expect(visits).toEqual([['1', 1], ['1', 2], ['1', 2], ['1', 1]]);
    expect(writes).toEqual([['/50/follow-up', '2026-12-14']]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  });
}
