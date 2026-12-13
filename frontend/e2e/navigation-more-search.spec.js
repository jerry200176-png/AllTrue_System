// @ts-check
import { test, expect } from '@playwright/test';
import { dismissOverlays } from './fixtures/dismissOverlays.js';

const localUrl = process.env.ONBOARDING_LOCAL_URL;
test.skip(!localUrl || !/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(localUrl), 'Requires local Vite');

/** @param {import('@playwright/test').Page} page */
async function mockTeacher(page, profileReady = Promise.resolve()) {
  const teacher = { id: 9002, name: '導覽測試', role: 'teacher', campuses: [1] };
  await page.route('**/api/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    let data = { data: [] };
    if (path === '/api/v1/auth/login') data = { data: { session: { access_token: 'local-e2e-only', user: teacher } } };
    if (path === '/api/v1/me') {
      await profileReady;
      data = teacher;
    }
    if (path.includes('/class-sessions')) data = { api_kind: 'projection', completeness: 'full', data: [], by_class: {} };
    if (path.includes('/branches')) data = { data: [{ id: 1, name: '測試分校' }] };
    return route.fulfill({ json: data });
  });
}

for (const mobile of [false, true]) {
  test(`teacher search survives a late profile response on ${mobile ? 'mobile' : 'desktop'}`, async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize(mobile ? { width: 390, height: 844 } : { width: 1440, height: 960 });
    const profile = Promise.withResolvers();
    await mockTeacher(page, profile.promise);
    await page.goto(localUrl);
    await page.locator('#login-account').fill('local-teacher');
    await page.locator('#login-password').fill('fixture-only');
    await page.locator('button.login-btn').click();

    const trigger = page.locator(mobile ? '#mobile-more-trigger' : 'nav.sidebar-nav .sidebar-more-trigger');
    const panel = page.locator(mobile ? '#mobile-more-sheet' : '.sidebar-more-panel');
    const input = mobile ? panel.getByRole('searchbox') : panel.locator('.sidebar-more-search-input');
    const result = panel.locator('.global-search-item').filter({ hasText: '科目數統計' });
    try {
      await trigger.click();
      await input.fill('科目數統計');
      await expect(result).toBeVisible();
    } finally {
      profile.resolve();
    }

    await expect(page.getByText('今日打卡狀態', { exact: false }).first()).toBeVisible();
    await dismissOverlays(page);
    await expect(input).toHaveValue('科目數統計');
    await result.click();
    await expect(page.locator('[data-guide="subject-units-header"]')).toBeVisible();
    await expect(panel).toHaveCount(0);
    expect(errors).toEqual([]);
  });
}

test('teacher can search and recover in the mobile More sheet', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.addInitScript(() => {
    localStorage.setItem('alltrue_session', JSON.stringify({
      access_token: 'local-e2e-only',
      user: { id: 9002, role: 'teacher', name: '導覽測試' },
    }));
    localStorage.setItem('app_branch', '1');
  });
  await mockTeacher(page);

  await page.goto(localUrl);
  await expect(page.getByText('今日打卡狀態', { exact: false }).first()).toBeVisible();

  const moreTrigger = page.locator('#mobile-more-trigger');
  await moreTrigger.click();
  const sheet = page.locator('#mobile-more-sheet');
  const search = sheet.getByRole('searchbox');
  await expect(sheet).toBeVisible();
  await expect(search).toHaveAttribute('placeholder', /搜尋學生、老師、課程或功能/);
  await expect(search).toBeFocused();

  await search.fill('學習檢測');
  await expect(sheet.locator('.global-search-item')).toHaveCount(0);
  await search.fill('題庫管理');
  await expect(sheet.locator('.global-search-item')).toHaveCount(0);

  await search.fill('科目數統計');
  await expect(sheet.locator('.global-search-item')).toHaveText([/科目數統計/]);
  await expect(sheet.getByRole('button', { name: '內部聊天', exact: true })).toHaveCount(0);
  await sheet.locator('.global-search-item').filter({ hasText: '科目數統計' }).click();
  await expect(sheet).toHaveCount(0);
  await expect(page.locator('[data-guide="subject-units-header"]')).toBeVisible();

  await moreTrigger.click();
  await search.fill('不存在的功能');
  await expect(sheet.locator('.global-search-empty')).toContainText('找不到符合');
  await search.fill('');
  await expect(sheet.locator('.global-search-item').filter({ hasText: '科目數統計' })).toBeVisible();

  await search.fill('科目數統計');
  await search.press('Escape');
  await expect(sheet).toHaveCount(0);
  await expect(moreTrigger).toBeFocused();
});
