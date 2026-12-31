// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';

const campuses = [
  { id: 4101, name: '台北總校超長分校名稱用來驗證手機版資訊仍然可讀', code: 'taipei-main', SwipeWindowMinutes: 30, active: true, Token: 'token-a', LineNotifyID: '', TelegramToken: '', TelegramChatID: '' },
  { id: 4102, name: '台中分校', code: 'taichung', SwipeWindowMinutes: 45, active: false, Token: '', LineNotifyID: '', TelegramToken: '', TelegramChatID: '' },
];

async function installBranchMocks(page, mode = 'long') {
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'GET' && url.pathname === '/api/v1/admin/campuses') {
      if (mode === 'loading') return new Promise(() => {});
      if (mode === 'error') {
        return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '分校資料暫時無法載入' }) });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mode === 'empty' ? [] : campuses) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
}

test.describe('Branch Management real Vue page', () => {
  const viewports = [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ];

  for (const viewport of viewports) {
    test(`keeps branch controls reachable with long content @${viewport.name}`, async ({ page }) => {
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
      });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
      await installBranchMocks(page, 'long');
      await page.setViewportSize(viewport);
      await page.goto('/pilot-mount.html?page=branch-management&mode=long');

      await expect(page.getByText('分校管理')).toBeVisible();
      await expect(page.getByRole('button', { name: '新增分校' })).toBeVisible();
      await expect(page.getByRole('button', { name: '編輯' }).first()).toBeVisible();
      await expect(page.getByRole('button', { name: '刪除' }).first()).toBeVisible();
      if (viewport.name === '390' || viewport.name === '1440') {
        await page.screenshot({ path: `/tmp/alltrue-branch-management-after-20260909/vue-branch-management-normal-${viewport.name}.png`, fullPage: true });
      }
      const controls = page.locator('.branch-mgmt button:visible');
      const dimensions = await controls.evaluateAll((elements) => elements.map((element) => ({
        height: element.getBoundingClientRect().height,
        visible: Boolean(element.offsetWidth || element.offsetHeight || element.getClientRects().length),
      })));
      expect(dimensions.every(({ visible }) => visible)).toBe(true);
      expect(dimensions.every(({ height }) => height >= 44)).toBe(true);

      const editTrigger = page.getByRole('button', { name: '編輯' }).first();
      await editTrigger.click();
      const dialog = page.getByRole('dialog');
      await expect(dialog).toBeVisible();
      await expect(dialog).toHaveAttribute('aria-modal', 'true');
      await expect(dialog).toBeFocused();
      const dialogRect = await dialog.evaluate((element) => {
        const rect = element.getBoundingClientRect();
        return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom };
      });
      expect(dialogRect.left).toBeGreaterThanOrEqual(0);
      expect(dialogRect.top).toBeGreaterThanOrEqual(0);
      expect(dialogRect.right).toBeLessThanOrEqual(viewport.width);
      expect(dialogRect.bottom).toBeLessThanOrEqual(viewport.height);
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
      await expect(editTrigger).toBeFocused();

      await page.getByRole('button', { name: '刪除' }).first().click();
      await expect(page.getByRole('dialog')).toContainText('確認刪除');
      await page.getByRole('dialog').getByRole('button', { name: '取消' }).click();
      await expect(page.getByRole('dialog')).toBeHidden();
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);
    });
  }

  test('makes branch empty and loading states explicit', async ({ page }) => {
    await installBranchMocks(page, 'empty');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=branch-management&mode=empty');
    await expect(page.getByText('尚無分校資料')).toBeVisible();

    await page.unroute('**/api/v1/**');
    await installBranchMocks(page, 'loading');
    await page.reload();
    await expect(page.getByRole('status')).toContainText('載入中');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
  });

  test('surfaces branch load errors with retry', async ({ page }) => {
    await installBranchMocks(page, 'error');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=branch-management&mode=error');
    await expect(page.getByRole('alert')).toContainText('分校資料暫時無法載入');
    await expect(page.getByRole('button', { name: '重新載入' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
  });
});

// #6941: use the real editor with synthetic status responses. No traffic to a real reader.
for (const width of [390, 1440]) {
  test(`reader test waits for a new report and generation stays local @${width}`, async ({ page }) => {
    let reads = 0;
    const writes = [];
    await installBranchMocks(page);
    await page.route('**/api/v1/admin/campuses', route => {
      if (route.request().method() !== 'GET') return route.abort();
      return route.fulfill({ json: [{ ...campuses[0], has_swipe_token: true }] });
    });
    await page.route('**/api/v1/admin/campuses/4101/reader-status', route =>
      route.fulfill({ json: { campus_id: 4101, heartbeat: ++reads === 1 ? 'before' : 'after' } }));
    page.on('request', req => { if (req.method() !== 'GET') writes.push(req.method()); });
    await page.setViewportSize({ width, height: 844 });
    await page.goto('/pilot-mount.html?page=branch-management');
    await page.getByRole('button', { name: '編輯', exact: true }).click();
    const input = page.getByTestId('reader-code');
    expect(await input.inputValue() === '').toBe(true);
    await page.getByTestId('reader-check').click();
    await expect(page.getByTestId('reader-result')).toContainText('等待');
    await expect(page.getByTestId('reader-result')).toContainText('連線成功');
    await page.getByTestId('reader-generate').click();
    await expect(input).toHaveAttribute('type', 'password');
    expect(await input.evaluate(el => el.value.length)).toBe(64);
    await expect(page.getByTestId('reader-check')).toHaveCount(0);
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('舊碼會立即失效');
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await page.getByRole('button', { name: '儲存變更' }).click();
    await expect(dialog).toContainText('請先另存');
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
    expect(writes).toEqual([]);
  });
}
