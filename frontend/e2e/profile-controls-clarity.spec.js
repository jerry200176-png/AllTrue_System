// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';

async function installProfileMocks(page, mode = 'profile') {
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname === '/api/v1/me' && request.method() === 'GET') {
      if (mode === 'loading') return new Promise(() => {});
      if (mode === 'error') {
        return route.fulfill({
          status: 500,
          contentType: 'application/json',
          body: JSON.stringify({ message: '個人資料暫時無法載入' }),
        });
      }
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          id: 9001,
          role: mode === 'hq' ? 'super_admin' : 'director',
          name: mode === 'long' ? '測試主任超長姓名用來驗證個人資料表單在手機上仍然可讀且不會推出視窗' : '測試主任',
          email: mode === 'long' ? 'director-with-a-long-login@example.test' : 'director@example.test',
          phone: '0912345678',
          notification_preferences: {
            in_app_enabled: true,
            email_enabled: false,
            line_enabled: false,
            quiet_hours_start: '22:00',
            quiet_hours_end: '08:00',
            event_tuition: true,
            event_learning_review: true,
            event_attendance: true,
            event_system: true,
          },
          security_summary: { recent_logins: [], active_sessions: [] },
        }),
      });
    }
    if (url.pathname === '/api/v1/admin/ai-activity') {
      return route.fulfill({ json: { data: { days: 30, operations: [], reads: {
        total: 5, refused: 3, by_source: [], failure_counts: { access_denied: 2, not_found: 1 },
      } } } });
    }
    if (url.pathname.endsWith('/notification-preferences') && request.method() === 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: {} }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
}

test.describe('Profile controls real Vue page', () => {
  for (const mode of ['hq', 'profile']) {
    test(`AI read reasons in the security tab respect the role (${mode})`, async ({ page }) => {
      await installProfileMocks(page, mode);
      await page.setViewportSize({ width: 390, height: 844 });
      await page.goto('/pilot-mount.html?page=profile');
      await page.getByRole('tab', { name: '安全性' }).click();
      await expect(page.locator('#profile-panel-security')).toBeVisible();
      const reasons = page.getByRole('list', { name: '未成功的原因' });
      if (mode === 'hq') {
        await expect(page.getByTestId('aia-reads')).toHaveText('共記錄 5 次讀取，其中 3 次未成功。');
        await expect(reasons).toBeHidden();
        const summary = page.getByText('查看原因', { exact: true });
        await summary.focus();
        await page.keyboard.press('Enter');
        await expect(reasons.getByRole('listitem')).toHaveText([
          '權限攔截（2 次）。請使用已授權的查詢範圍。',
          '查無可讀資料（1 次）。請確認查詢對象及範圍。',
        ]);
        await page.keyboard.press('Space');
        await expect(reasons).toBeHidden();
        await expect(summary).toBeFocused();
      } else {
        await expect(page.getByTestId('ai-activity')).toHaveCount(0);
      }
    });
  }

  const viewports = [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ];

  for (const viewport of viewports) {
    test(`keeps profile controls reachable with long content @${viewport.name}`, async ({ page }) => {
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
      });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
      await installProfileMocks(page, 'long');
      await page.setViewportSize(viewport);
      await page.goto('/pilot-mount.html?page=profile&mode=long');

      await expect(page.getByText('個人資料管理')).toBeVisible();
      const tabs = page.locator('.profile-tabs [role="tab"]');
      await expect(tabs).toHaveCount(3);
      await expect(page.locator('#profile-panel-profile')).toHaveAttribute('role', 'tabpanel');
      await expect(page.getByRole('button', { name: '儲存基本資料' })).toBeVisible();

      const profileControls = page.locator('#profile-panel-profile input:not([type="file"]):not([type="checkbox"]), #profile-panel-profile .actions button, .profile-tabs [role="tab"]');
      const dimensions = await profileControls.evaluateAll((elements) => elements.map((element) => ({
        height: element.getBoundingClientRect().height,
        visible: Boolean(element.offsetWidth || element.offsetHeight || element.getClientRects().length),
      })));
      expect(dimensions.every(({ visible }) => visible)).toBe(true);
      expect(dimensions.every(({ height }) => height >= 44)).toBe(true);
      if (viewport.name === '390' || viewport.name === '1440') {
        await page.screenshot({
          path: `/tmp/alltrue-profile-after-20260909/vue-profile-long-profile-${viewport.name}.png`,
          fullPage: true,
        });
      }

      await page.getByRole('tab', { name: '安全性' }).click();
      await expect(page.locator('#profile-panel-security')).toBeVisible();
      await expect(page.locator('#profile-panel-security')).toHaveAttribute('aria-labelledby', 'profile-tab-security');
      await expect(page.getByRole('button', { name: '重新整理' })).toBeVisible();
      await expect(page.getByText('目前尚無登入紀錄。')).toBeVisible();

      await page.getByRole('tab', { name: '通知偏好' }).click();
      await expect(page.locator('#profile-panel-notifications')).toBeVisible();
      await expect(page.getByRole('button', { name: '儲存通知偏好' })).toBeVisible();
      await expect(page.locator('#profile-panel-notifications .switch-row')).toHaveCount(7);
      const switchRowsMeetTouchFloor = await page.locator('#profile-panel-notifications .switch-row').evaluateAll((rows) => rows.every((row) => row.getBoundingClientRect().height >= 44));
      expect(switchRowsMeetTouchFloor).toBe(true);

      const activeTab = page.getByRole('tab', { name: '通知偏好' });
      await activeTab.focus();
      await expect(activeTab).toBeFocused();
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);
      await page.screenshot({
        path: `/tmp/alltrue-profile-after-20260909/vue-profile-long-${viewport.name}.png`,
        fullPage: true,
      });
    });
  }

  test('avatar conflict stays visible and the next confirmed upload can succeed on mobile', async ({ page }, testInfo) => {
    await installProfileMocks(page);
    await page.setViewportSize({ width: 375, height: 812 });
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'base64');
    const file = { name: 'avatar.png', mimeType: 'image/png', buffer: png };
    let writes = 0;
    let refreshes = 0;
    await page.route('**/storage/avatars/*/*.jpg', route => route.fulfill({ contentType: 'image/png', body: png }));
    await page.route('**/api/v1/me', route => {
      if (!writes) return route.fallback();
      refreshes += 1;
      return route.fulfill({ json: { avatar_url: '/storage/avatars/9001/other.jpg' } });
    });
    await page.route('**/api/v1/me/avatar', route => {
      expect(route.request().method()).toBe('POST');
      writes += 1;
      if (writes === 1) return route.fulfill({ status: 409, json: { message: '頭像已變更，請重新整理後再試。' } });
      return route.fulfill({ json: { avatar_url: '/storage/avatars/9001/retry.jpg' } });
    });
    await page.goto('/pilot-mount.html?page=profile');
    const input = page.getByLabel('上傳個人頭像');
    const confirm = page.getByRole('button', { name: '確認並上傳' });
    await input.setInputFiles(file);
    await confirm.click();
    const result = page.locator('.profile-center-page .section-msg');
    await expect(result).toHaveText('頭像已變更，請重新整理後再試。');
    await expect(result).toHaveClass(/error/);
    await expect(input).toBeEnabled();
    expect(refreshes).toBe(0);
    await expect(page.getByAltText('個人頭像')).toHaveCount(0);
    await expect(page.getByText('頭像更新成功。')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    await page.screenshot({ path: testInfo.outputPath('avatar-conflict.png'), fullPage: true });
    await input.setInputFiles(file);
    await confirm.click();
    await expect(result).toHaveText('頭像更新成功。');
    await expect(page.getByAltText('個人頭像')).toHaveAttribute('src', '/storage/avatars/9001/retry.jpg');
    await page.screenshot({ path: testInfo.outputPath('avatar-retry.png'), fullPage: true });
    expect(writes).toBe(2);
    expect(refreshes).toBe(0);
  });

  test('#4488 save result stays readable while the pointer rests on the button', async ({ page }) => {
    await installProfileMocks(page);
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/pilot-mount.html?page=profile');
    const save = page.locator('#profile-panel-profile button.at-submit');
    await expect(save).toHaveAccessibleName('儲存基本資料');
    await save.click();
    await expect(save).toHaveAccessibleName('已儲存');
    await expect(save).toHaveClass(/at-submit--success/);
    // The success message above can shift the button, so put the pointer back on it.
    await save.hover();
    const readColors = () => save.evaluate((button) => {
      const probe = document.createElement('span');
      probe.style.background = 'var(--ds-success-wash)';
      probe.style.color = 'var(--ds-success-text)';
      button.parentElement.appendChild(probe);
      const expected = `${getComputedStyle(probe).backgroundColor} / ${getComputedStyle(probe).color}`;
      probe.remove();
      const actual = `${getComputedStyle(button).backgroundColor} / ${getComputedStyle(button).color}`;
      return { hovered: button.matches(':hover'), matches: actual === expected, actual, expected };
    });
    // Poll past AtButton's background transition.
    await expect.poll(async () => (await readColors()).matches).toBe(true);
    expect((await readColors()).hovered).toBe(true);
  });

  test('keeps profile loading state explicit', async ({ page }) => {
    await installProfileMocks(page, 'loading');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=profile&mode=loading');
    await expect(page.getByRole('status')).toContainText('載入中...');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
    await page.screenshot({ path: '/tmp/alltrue-profile-after-20260909/vue-profile-loading-390.png', fullPage: true });
  });

  test('surfaces profile load errors without a blank workspace', async ({ page }) => {
    await installProfileMocks(page, 'error');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=profile&mode=error');
    await expect(page.getByText('個人資料暫時無法載入')).toBeVisible();
    await expect(page.getByRole('tab', { name: '基本資料' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
  });
});
