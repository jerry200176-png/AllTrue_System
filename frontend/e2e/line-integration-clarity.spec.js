// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import path from 'node:path';
import { installLineIntegrationMock, lineStatus } from './fixtures/lineIntegration.js';

async function openInstalledSettings(page, textSize = 'standard') {
  await page.addInitScript(size => {
    localStorage.setItem('alltrue_text_size', size);
    sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
    Object.defineProperty(navigator, 'standalone', { value: true });
  }, textSize);
  await page.goto('/pilot-mount.html?page=app');
  await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('1');
  await page.getByRole('navigation').getByRole('button', { name: /更多/ }).tap();
  const more = page.getByRole('dialog', { name: '更多功能', exact: true });
  await more.getByRole('searchbox', { name: '搜尋學生、老師、課程或功能' }).fill('家長 LINE 通知');
  await more.getByRole('button', { name: /家長 LINE 通知/ }).tap();
  const main = page.getByRole('main');
  await expect(main).toHaveCount(1);
  return main.getByTestId('line-integration');
}

const campusStatuses = {
  1: { ...lineStatus, campus_name: '甲分校', liff_id_value: '1111111111-Synthetic', liff_configured: true },
  2: { ...lineStatus, campus_id: 2, campus_name: '乙分校' },
};
const campuses = Object.values(campusStatuses).map(({ campus_id, campus_name }) => ({ id: campus_id, name: campus_name }));
const settingsPath = '**/api/v1/line/settings';
const statusPath = '**/api/v1/line/status**';
const evidenceDir = process.env.UI_FOUNDATION_SHOT_DIR;

/** @param {import('@playwright/test').Locator} settings @param {string} fontSize */
async function expectSettingsLayout(settings, fontSize) {
  await expect(settings).toBeVisible();
  await expect(settings.getByText('設定分校：測試分校')).toBeVisible();
  await expect(settings.getByText('頻道授權碼', { exact: true })).toHaveCSS('font-size', fontSize);
  await expect(settings.getByRole('checkbox', { name: /學生刷卡時/ })).toBeChecked();
  const targets = settings.locator('[data-guide="line-header"] button, [data-guide="line-config"] input, [data-guide="line-config"] button, input[type="checkbox"]');
  const bounds = await targets.evaluateAll(elements => elements.map(element => element.getBoundingClientRect().toJSON()));
  expect(bounds.length).toBeGreaterThan(0);
  expect(bounds.every(box => box.width >= 44 && box.height >= 44)).toBe(true);
}

for (const [width, height] of [[375, 800], [1536, 784]]) {
  for (const [size, fontSize] of Object.entries({ standard: '17px', medium: '18px', large: '19px' })) {
    test(`LINE settings controls stay readable @${width} ${size}`, async ({ page, browserName }) => {
      await installLineIntegrationMock(page);
      await page.setViewportSize({ width, height });
      await page.addInitScript(textSize => localStorage.setItem('alltrue_text_size', textSize), size);
      await page.goto('/pilot-mount.html?page=line-integration');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      await expect(page.getByRole('main')).toHaveCount(1);
      await expectSettingsLayout(page.getByRole('main').getByTestId('line-integration'), fontSize);
      if (evidenceDir) await page.screenshot({ path: path.join(evidenceDir, 'line-integration', `${browserName}-${width}-${size}.png`) });
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
    });
  }
}

test('keeps LINE setup controls usable on mobile and keyboard disclosures explicit', async ({ page }) => {
  const savedBodies = [];
  await installLineIntegrationMock(page, { savedBodies });
  await page.addInitScript(() => {
    let text = '';
    Object.defineProperty(navigator, 'clipboard', { value: {
      writeText: async value => { text = value; },
      readText: async () => text,
    } });
  });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/pilot-mount.html?page=line-integration');

  await expect(page.getByLabel('頻道授權碼')).toHaveAttribute('type', 'password');
  await page.getByRole('button', { name: '顯示授權碼', exact: true }).click();
  await expect(page.getByLabel('頻道授權碼')).toHaveAttribute('type', 'text');

  const firstStep = page.getByRole('button', { name: /建立 LINE 官方帳號/ });
  await expect(firstStep).toHaveAttribute('aria-expanded', 'true');
  await firstStep.click();
  await expect(firstStep).toHaveAttribute('aria-expanded', 'false');
  await page.getByRole('button', { name: '複製 LINE 網址', exact: true }).click();
  await expect(page.getByRole('button', { name: '已複製 LINE 網址', exact: true })).toBeVisible();
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(lineStatus.webhook_url);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    await page.evaluate(() => document.documentElement.clientWidth),
  );
  const { violations } = await new AxeBuilder({ page }).include('[data-testid="line-integration"]')
    .withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze();
  expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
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

test.describe('LINE settings in the installed app', () => {
  test.use({ isMobile: true, hasTouch: true, deviceScaleFactor: 3 });

  for (const { width, height } of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
    for (const textSize of ['standard', 'medium', 'large']) {
      test(`reads and toggles LINE settings by touch @${width} ${textSize}`, async ({ page, browserName }) => {
        const notifyBodies = [];
        await installLineIntegrationMock(page, { notifyBodies });
        await page.setViewportSize({ width, height });
        const settings = await openInstalledSettings(page, textSize);
        await expectSettingsLayout(settings, { standard: '17px', medium: '18px', large: '19px' }[textSize]);
        const boundCount = settings.getByText('123 位', { exact: true });
        await expect(boundCount).toBeVisible();
        const feedback = page.getByRole('button', { name: '提供意見與建議', exact: true });
        await expect(feedback).toBeVisible();
        const feedbackBounds = await feedback.boundingBox();
        if (!feedbackBounds) throw new Error('Feedback launcher has no rendered bounds');
        const countClearsFeedback = await boundCount.evaluate((element, overlay) => {
          const text = document.createRange();
          text.selectNodeContents(element);
          const bounds = text.getBoundingClientRect();
          return bounds.right <= overlay.x || bounds.left >= overlay.x + overlay.width
            || bounds.top >= overlay.y + overlay.height || bounds.bottom <= overlay.y;
        }, feedbackBounds);
        expect(countClearsFeedback).toBe(true);
        if (evidenceDir) await page.screenshot({ path: path.join(evidenceDir, 'line-integration', `${browserName}-${width}-${textSize}.png`) });
        const notification = settings.getByRole('checkbox', { name: /學生刷卡時/ });
        await notification.tap();
        await expect(notification).not.toBeChecked();
        await expect(settings.getByRole('status')).toContainText('已儲存');
        expect(notifyBodies).toEqual([{ branch_id: 1, settings: { swipe: false } }]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      });
    }
  }

  test('clears LINE drafts on campus change and ignores a late status response', async ({ page }) => {
    const writes = [];
    await installLineIntegrationMock(page, { campuses });
    await page.setViewportSize({ width: 390, height: 844 });
    let delay = false;
    const oldStatus = Promise.withResolvers();
    const newStatus = Promise.withResolvers();
    await page.route(statusPath, async route => {
      const branch = Number(new URL(route.request().url()).searchParams.get('branch_id'));
      if (branch === 1 && delay) await oldStatus.promise;
      if (branch === 2) await newStatus.promise;
      return route.fulfill({ json: campusStatuses[branch] });
    });
    await page.route(settingsPath, route => {
      const body = route.request().postDataJSON();
      writes.push(body);
      return route.fulfill({ json: { status: { ...campusStatuses[body.branch_id], liff_id_value: body.liff_id } } });
    });

    try {
      const settings = await openInstalledSettings(page);
      const token = settings.getByLabel('頻道授權碼');
      const secret = settings.getByLabel('頻道密鑰');
      const liff = settings.getByLabel('手機開啟代碼');
      const save = settings.getByRole('button', { name: '儲存設定', exact: true });
      await expect(liff).toHaveValue(campusStatuses[1].liff_id_value);
      await token.fill('synthetic-campus-one-access');
      await secret.fill('synthetic-campus-one-secret');
      await settings.getByRole('button', { name: '顯示授權碼', exact: true }).tap();
      await expect(token).toHaveAttribute('type', 'text');

      delay = true;
      await Promise.all([
        page.waitForRequest('**/api/v1/line/status?branch_id=1'),
        settings.getByRole('button', { name: '重新整理', exact: true }).tap(),
      ]);
      await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('2');
      await expect(token).toHaveValue('');
      await expect(token).toHaveAttribute('type', 'password');
      await expect(secret).toHaveValue('');
      await expect(liff).toHaveValue('');
      await expect(save).toBeDisabled();
      await liff.press('Enter');
      expect(writes).toEqual([]);

      newStatus.resolve();
      await expect(settings.getByText('乙分校', { exact: true })).toBeVisible();
      const previousResponse = page.waitForResponse('**/api/v1/line/status?branch_id=1');
      oldStatus.resolve();
      await (await previousResponse).finished();
      await liff.fill('2222222222-Synthetic');
      await liff.press('Enter');
      await expect(settings.getByRole('status')).toContainText('已儲存設定');
      await expect(settings.getByText('乙分校', { exact: true })).toBeVisible();
      expect(writes).toEqual([{ branch_id: 2, liff_id: '2222222222-Synthetic' }]);
    } finally {
      oldStatus.resolve();
      newStatus.resolve();
    }
  });

  test('does not apply another campus save that finishes after switching', async ({ page }) => {
    const writes = [];
    await installLineIntegrationMock(page, { campuses });
    await page.setViewportSize({ width: 390, height: 844 });
    const oldSave = Promise.withResolvers();
    await page.route(statusPath, route => {
      const branch = Number(new URL(route.request().url()).searchParams.get('branch_id'));
      return route.fulfill({ json: campusStatuses[branch] });
    });
    await page.route(settingsPath, async route => {
      const body = route.request().postDataJSON();
      writes.push(body);
      if (body.branch_id === 1) await oldSave.promise;
      return route.fulfill({ json: { status: { ...campusStatuses[body.branch_id], liff_id_value: body.liff_id } } });
    });

    try {
      const settings = await openInstalledSettings(page);
      await expect(settings.getByText('甲分校', { exact: true })).toBeVisible();
      await settings.getByLabel('頻道授權碼').fill('synthetic-campus-one-access');
      await Promise.all([
        page.waitForRequest(settingsPath),
        settings.getByRole('button', { name: '儲存設定', exact: true }).tap(),
      ]);
      await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('2');
      await expect(settings.getByText('乙分校', { exact: true })).toBeVisible();
      await expect(settings.getByRole('button', { name: '儲存中…', exact: true })).toBeDisabled();
      oldSave.resolve();
      await expect(settings.getByRole('button', { name: '儲存設定', exact: true })).toBeEnabled();
      await expect(settings.getByText('乙分校', { exact: true })).toBeVisible();
      await expect(settings.getByText('已儲存設定', { exact: true })).toHaveCount(0);
      await expect(settings.getByLabel('手機開啟代碼')).toHaveValue('');
      expect(writes).toEqual([{
        branch_id: 1, liff_id: campusStatuses[1].liff_id_value, messaging_channel_token: 'synthetic-campus-one-access',
      }]);
    } finally {
      oldSave.resolve();
    }
  });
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
    expect(await page.evaluate(() => navigator.clipboard.readText())).toContain('綁定 學生姓名 家長手機\n例：綁定 王小明 0912345678'); // the format the LINE webhook really accepts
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
