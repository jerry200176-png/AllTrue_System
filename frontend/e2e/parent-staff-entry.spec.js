import { test, expect } from '@playwright/test';

// #6584: teachers who open the system inside LINE land on the parent sign-in. The link there must reach the staff
// sign-in and stay, not be sent back by the LINE entry rule in App.vue (lib/lineEntry.js).
test.use({
  userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Safari Line/14.1.0',
  viewport: { width: 390, height: 844 },
});

test.beforeEach(async ({ page }) => {
  // Force fake preview data and keep all network requests on the loopback server.
  await page.route('**/*', (route) => {
    const url = new URL(route.request().url());
    if (url.origin !== 'http://127.0.0.1:5189') return route.abort();
    if (url.pathname === '/api/preview-config') return route.fulfill({ json: {} });
    return route.continue();
  });
});

test('inside LINE, the staff link on the parent sign-in reaches the staff sign-in and stays there', async ({ page }, testInfo) => {
  const staffAccount = page.getByPlaceholder('請輸入登入帳號或姓名');
  const staffLink = page.getByRole('link', { name: '老師／職員登入', exact: true });

  await page.goto('/');
  await expect(staffLink).toBeVisible();
  await expect(page).toHaveURL(/#\/parent$/); // the LINE default still applies to a bare visit
  await expect(staffAccount).toHaveCount(0);
  expect((await staffLink.boundingBox()).height).toBeGreaterThanOrEqual(44);
  await page.screenshot({ path: testInfo.outputPath('line-parent-sign-in.png'), fullPage: true });

  await staffLink.click();
  await expect(staffAccount).toBeVisible();
  await expect(page).toHaveURL(/\/\?staff=1$/);
  await page.screenshot({ path: testInfo.outputPath('line-staff-sign-in.png'), fullPage: true });

  await page.reload();
  await expect(staffAccount).toBeVisible();
  await expect(staffLink).toHaveCount(0);
  await expect(page).toHaveURL(/\/\?staff=1$/);
});
