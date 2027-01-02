// @ts-check
// ABOUTME: Full-stack acceptance case for in-app 701 (#6830): releasing a suspended teacher's card at one campus, on the real app and MySQL.
// ABOUTME: Separate file because it signs in as its own two-campus director; the PR that adds a case records what was removed and which line failed.
//
// For the next reviewer:
// - Guards commit dbdb7453a4 (PR #6842). The fix is in the screen (TeachersList.vue). It is checked here rather than
//   against a fake backend so that "the other campus still has its card" is read back from the real database.
// - Data comes only from backend/tests/Acceptance/fullstack_seed.php (made-up people and card numbers).
// - Same rules as in-app-acceptance.fullstack.js: no page.route(), no direct API calls, no retries.
import { test, expect } from '@playwright/test';

test.beforeEach(async ({ page, baseURL }) => {
  // This case writes data. Refuse anything that is not the loopback stack from the config.
  expect(baseURL, 'full-stack cases run only against the local stack').toMatch(/^http:\/\/127\.0\.0\.1:\d+$/);
  await page.goto('/');
  await page.locator('#login-account').fill('e2e-card-director');
  await page.locator('#login-password').fill('e2e-only-not-a-secret');
  await page.getByRole('button', { name: '登入', exact: true }).click();
  await expect(page.getByRole('button', { name: '今日工作台' })).toBeVisible();
});

test('in-app 701: releasing a suspended teacher’s card at one campus keeps the card at the other', async ({ page }) => {
  // A director without a PIN is offered one each time this page loads; go on without it.
  const skipPin = () => page.getByRole('button', { name: '暫不啟用，直接進入' }).click();
  await page.goto('/?app_page=teachers');
  await skipPin();
  await page.getByLabel('目前分校').selectOption({ label: '退卡甲校' });
  await page.getByRole('tab', { name: /^停用/ }).click();
  const teacher = page.getByRole('article').filter({ hasText: '合成停用老師' });
  const cards = teacher.locator('.rfid-line');
  await expect(cards).toHaveText([/退卡甲校\s*SYN-CARD-A/, /退卡乙校\s*SYN-CARD-B/]);

  // in-app 701: the director had no way to take the card back from a suspended teacher.
  await expect(teacher.getByRole('button', { name: '退卡', exact: true })).toBeVisible();
  await teacher.getByRole('button', { name: '退卡', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: '編輯老師' });
  // Only the campus being worked on is offered.
  await expect(dialog.getByRole('group', { name: '退卡甲校' }).getByLabel('退卡甲校 RFID 卡片')).toHaveValue('SYN-CARD-A');
  await expect(dialog.getByRole('group', { name: '退卡乙校' })).toHaveCount(0);
  await dialog.getByRole('button', { name: '解除綁定' }).click();
  await dialog.getByRole('button', { name: '儲存', exact: true }).click();
  await expect(dialog).toBeHidden();

  // Read the result back from the server: the first card is gone, the other campus still has its own.
  await page.reload();
  await skipPin();
  await page.getByRole('tab', { name: /^停用/ }).click();
  await expect(cards).toHaveText([/退卡乙校\s*SYN-CARD-B/]);
  await expect(teacher.getByRole('button', { name: '退卡', exact: true })).toHaveCount(0);

  // The other campus's card number must not turn up in the released campus's field, where saving would claim it.
  await teacher.getByRole('button', { name: '編輯', exact: true }).click();
  await expect(dialog.getByLabel('退卡乙校 RFID 卡片')).toHaveValue('SYN-CARD-B');
  await expect(dialog.getByLabel('退卡甲校 RFID 卡片')).toHaveValue('');
});
