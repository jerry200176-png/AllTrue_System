// @ts-check
import { test, expect } from '@playwright/test';
import { installLineIntegrationMock, lineStatus } from './fixtures/lineIntegration.js';

test('keeps LINE setup controls usable on mobile and keyboard disclosures explicit', async ({ page }) => {
  const savedBodies = [];
  await installLineIntegrationMock(page, { savedBodies });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/pilot-mount.html?page=line-integration');

  await expect(page.getByLabel('頻道授權碼')).toHaveAttribute('type', 'password');
  await page.getByRole('button', { name: '顯示' }).first().click();
  await expect(page.getByLabel('頻道授權碼')).toHaveAttribute('type', 'text');

  const firstStep = page.getByRole('button', { name: /建立 LINE 官方帳號/ });
  await expect(firstStep).toHaveAttribute('aria-expanded', 'true');
  await firstStep.click();
  await expect(firstStep).toHaveAttribute('aria-expanded', 'false');
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    await page.evaluate(() => document.documentElement.clientWidth),
  );
  expect(savedBodies).toEqual([]);
});

test('retains the LINE settings API payload while presenting save feedback accessibly', async ({ page }) => {
  const savedBodies = [];
  await installLineIntegrationMock(page, { savedBodies });
  await page.goto('/pilot-mount.html?page=line-integration');

  await page.getByLabel('頻道授權碼').fill(' token ');
  await page.getByLabel('頻道密鑰').fill(' secret ');
  await page.getByLabel('手機開啟代碼').fill('1234567890-AbCdEfGh');
  await page.getByRole('button', { name: '儲存設定' }).click();

  await expect(page.getByRole('status')).toContainText('已儲存');
  expect(savedBodies).toEqual([{
    branch_id: 1,
    messaging_channel_token: 'token',
    messaging_channel_secret: 'secret',
    liff_id: '1234567890-AbCdEfGh',
  }]);
});

for (const [width, height] of [[390, 844], [402, 874]]) {
  test(`keeps LINE setup links and instructions usable in portrait @${width}`, async ({ page }) => {
    const savedBodies = [];
    const notifyBodies = [];
    await installLineIntegrationMock(page, { savedBodies, notifyBodies });
    await page.addInitScript(() => {
      localStorage.setItem('alltrue_text_size', 'large');
      let copiedText = '';
      Object.defineProperty(navigator, 'clipboard', { value: {
        writeText: async text => { copiedText = text; },
        readText: async () => copiedText,
      } });
    });
    await page.setViewportSize({ width, height });
    await page.goto('/pilot-mount.html?page=line-integration');
    const webhook = page.getByRole('region', { name: 'Webhook 網址' });
    const lineUrl = webhook.getByText(lineStatus.webhook_url, { exact: true });
    await expect(lineUrl).toHaveCSS('font-size', '17px');
    const copyUrl = webhook.getByRole('button', { name: '複製 LINE 網址' });
    const copyBounds = await copyUrl.boundingBox();
    expect(copyBounds.width).toBeGreaterThanOrEqual(44);
    expect(copyBounds.height).toBeGreaterThanOrEqual(44);
    await copyUrl.press('Enter');
    await expect(webhook.getByRole('button', { name: '已複製 LINE 網址' })).toBeVisible();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(lineStatus.webhook_url);

    const steps = page.getByRole('region', { name: '設定步驟' });
    const first = steps.getByRole('button', { name: /建立 LINE 官方帳號/ });
    await expect(first).toHaveAttribute('aria-expanded', 'true');
    await first.press('Enter');
    await expect(first).toHaveAttribute('aria-expanded', 'false');
    const target = await first.getAttribute('aria-controls');
    const disclosure = steps.locator(`[id="${target}"]`);
    await expect(disclosure).toHaveCount(1);
    await expect(disclosure).toBeHidden();

    const parentGuide = page.getByRole('region', { name: '家長綁定說明' });
    await parentGuide.getByRole('button', { name: '複製家長簡版' }).click();
    await expect(parentGuide.getByRole('button', { name: '已複製家長簡版' })).toBeVisible();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toContain('綁定 學生姓名');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    expect(savedBodies).toEqual([]);
    expect(notifyBodies).toEqual([]);
  });
}

for (const [width, height] of [[390, 844], [402, 874]]) {
  test(`copies only the selected campus webhook when an older status arrives @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.addInitScript(() => {
      sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
      let copiedText = '';
      Object.defineProperty(navigator, 'clipboard', { value: {
        writeText: async text => { copiedText = text; },
        readText: async () => copiedText,
      } });
    });
    const savedBodies = [];
    const campuses = [{ id: 1, name: '甲分校', code: 'alpha' }, { id: 2, name: '乙分校', code: 'beta' }];
    await installLineIntegrationMock(page, { savedBodies, campuses });
    const holdOld = Promise.withResolvers();
    const urlFor = (id) => `https://guide.example.test/api/v1/line/webhook/${id}`;
    let delay = false;
    await page.route('**/api/v1/line/status**', async route => {
      const id = Number(new URL(route.request().url()).searchParams.get('branch_id') || '1');
      if (id === 1 && delay) await holdOld.promise;
      return route.fulfill({ json: { ...lineStatus, campus_id: id, campus_name: campuses[id - 1].name, webhook_url: urlFor(id) } });
    });
    try {
      await page.goto('/pilot-mount.html?page=app');
      const branch = page.getByRole('combobox', { name: '分校', exact: true });
      await branch.selectOption('1');
      await page.getByRole('navigation').getByRole('button', { name: /更多/ }).click();
      const more = page.getByRole('dialog', { name: '更多功能', exact: true });
      await more.getByRole('searchbox').fill('家長 LINE 通知');
      await more.getByRole('button', { name: /家長 LINE 通知/ }).click();

      const webhook = page.getByRole('region', { name: 'Webhook 網址' });
      await expect(webhook.getByText(urlFor(1), { exact: true })).toBeVisible();
      delay = true;
      const previousRequest = page.waitForRequest('**/api/v1/line/status?branch_id=1');
      await page.locator('[data-guide="line-header"]').getByRole('button', { name: '重新整理', exact: true }).click();
      await previousRequest;
      await branch.selectOption('2');
      await expect(webhook.getByText(urlFor(2), { exact: true })).toBeVisible();
      const previousResponse = page.waitForResponse('**/api/v1/line/status?branch_id=1');
      holdOld.resolve();
      await (await previousResponse).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

      const telegram = 'https://guide.example.test/api/v1/telegram/webhook/2';
      await expect(webhook.getByText(urlFor(2), { exact: true })).toBeVisible();
      await expect(webhook.getByText(telegram, { exact: true })).toBeVisible();
      await webhook.getByRole('button', { name: '複製 LINE 網址' }).click();
      expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(urlFor(2));
      await webhook.getByRole('button', { name: '複製 Telegram 網址' }).click();
      expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(telegram);
      expect(savedBodies).toEqual([]);
    } finally {
      holdOld.resolve();
    }
  });
}
