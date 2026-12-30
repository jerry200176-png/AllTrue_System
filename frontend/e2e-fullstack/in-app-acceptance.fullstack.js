// @ts-check
// ABOUTME: Full-stack acceptance cases for backend-only fixes (#6866): a director logs in and clicks the real app against real Laravel + MySQL.
// ABOUTME: Each case must go red when its fix is removed; the PR that adds a case records which file was removed and which line failed.
//
// For the next reviewer:
// - Data comes only from backend/tests/Acceptance/fullstack_seed.php (made-up people). Names used here must match it.
// - Do not replace a click with page.route() or a direct API call. The point of this file is that nothing is faked.
// - Do not add retries or a "wait and try again" around an assertion: the cases change data, so a second try
//   does not start from the same place.
import { test, expect } from '@playwright/test';

test.beforeEach(async ({ page, baseURL }) => {
  // These cases write data. Refuse anything that is not the loopback stack from the config.
  expect(baseURL, 'full-stack cases run only against the local stack').toMatch(/^http:\/\/127\.0\.0\.1:\d+$/);
  await page.goto('/');
  await page.locator('#login-account').fill('e2e-director');
  await page.locator('#login-password').fill('e2e-only-not-a-secret');
  await page.getByRole('button', { name: '登入', exact: true }).click();
  await expect(page.getByRole('button', { name: '今日工作台' })).toBeVisible();
});

/** "MM/DD" for a day relative to today in Taipei, as the lesson list prints it. */
function taipeiDay(offsetDays = 0) {
  const taipei = new Date(Date.now() + 8 * 3600_000 + offsetDays * 86_400_000);
  return {
    label: `${String(taipei.getUTCMonth() + 1).padStart(2, '0')}/${String(taipei.getUTCDate()).padStart(2, '0')}`,
    weekday: taipei.getUTCDay() === 0 ? 7 : taipei.getUTCDay(),   // 1 = Monday ... 7 = Sunday, as the form uses
  };
}

test('in-app 698: adding a weekly slot keeps the past lessons and attendance as they were', async ({ page }) => {
  // The seeded course meets on Mondays. Add a second weekday that is neither Monday nor today, so every
  // earlier date on that weekday is clearly in the past and today's own row cannot change mid-test.
  const added = [2, 3].map((d) => taipeiDay(d)).find((d) => d.weekday !== 1);
  const weekdayName = ['一', '二', '三', '四', '五', '六', '日'][added.weekday - 1];
  const today = taipeiDay().label;

  await page.getByRole('button', { name: '課程查找' }).click();
  await page.getByRole('button', { name: '查看上課日期' }).click();
  const manager = page.getByTestId('course-manager');
  const lessonRows = manager.locator('.cmw__session-row');
  // Past lessons are the rows already marked or still waiting for attendance. "預排" and "已建立" are future rows.
  const pastLessons = async () => (await lessonRows.allInnerTexts())
    .map((text) => text.trim().replace(/\s+/g, ' '))
    .filter((text) => !text.startsWith(today) && /已上|未點名/.test(text));

  await expect(lessonRows.first()).toBeVisible();
  const before = await pastLessons();
  expect(before.length, 'the seed gives the course at least one marked lesson and one unmarked past lesson').toBeGreaterThanOrEqual(2);
  expect(before[0]).toContain('已上');

  await manager.getByRole('tab', { name: '設定' }).click();
  await manager.getByRole('button', { name: '＋ 新增時段' }).click();
  await manager.getByLabel('第2天星期').selectOption(String(added.weekday));
  await manager.getByLabel('第2天開始時間').selectOption('10:00');
  await manager.getByRole('button', { name: '儲存課程設定' }).click();
  await expect(page.getByText('已儲存')).toBeVisible();

  await manager.getByRole('tab', { name: '堂次' }).click();
  // The edit took effect: the new weekday is on the list from now on.
  await expect(lessonRows.filter({ hasText: `（${weekdayName}）` }).first()).toBeVisible();
  // in-app 698: nothing before today may change. Without the fix the new weekday is also filled into past weeks.
  expect(await pastLessons()).toEqual(before);
});

test('in-app 700: a director can remove a parent LINE binding from the binding list', async ({ page }) => {
  await page.goto('/?app_page=binding-management');
  await page.getByRole('button', { name: '解除 綁定學生 的綁定', exact: true }).click();
  const dialog = page.getByRole('alertdialog', { name: '解除 LINE 綁定', exact: true });
  await dialog.getByRole('button', { name: '確認解除', exact: true }).click();

  // in-app 700: the removal used to wait on its own lock and fail. Success here means the dialog closes and
  // the list no longer has the student.
  await expect(page.getByText('沒有符合條件的綁定')).toBeVisible();
  await expect(page.getByRole('button', { name: '解除 綁定學生 的綁定', exact: true })).toHaveCount(0);
});
