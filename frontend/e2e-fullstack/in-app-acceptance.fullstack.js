// @ts-check
// ABOUTME: Full-stack acceptance cases for in-app report fixes (#6866): a director logs in and clicks the real app against real Laravel + MySQL.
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

test('in-app 697: a report the reporter just added to shows as recently updated again', async ({ page }) => {
  // Guards commit 3e5bc5cb71 (PR #6822, issue #6792): a new reply on an older report used to leave its time and its
  // place in the list unchanged, so the person handling it did not see that the problem had happened again.
  const shortDay = (offsetDays) => taipeiDay(offsetDays).label.split('/').map(Number).join('/');   // "M/D", as the list prints it
  await page.goto('/?app_page=bugs');
  await page.getByRole('button', { name: '進階篩選' }).click();
  await page.getByLabel('排序').selectOption({ label: '最近更新' });

  const rows = page.getByRole('region', { name: '回報列表' }).getByRole('listitem');
  // Yesterday's reply counts even though it was saved before the fix, and today's internal note does not count.
  await expect(rows).toContainText(['合成回報：先前已補充', '合成回報：較新的問題', '合成回報：舊的問題']);
  await expect(rows.nth(0)).toContainText(`更新 ${shortDay(-1)} `);
  await expect(rows.nth(1)).not.toContainText('則留言');
  await expect(rows.nth(1)).not.toContainText(`更新 ${shortDay(0)} `);

  await rows.filter({ hasText: '合成回報：舊的問題' }).getByRole('button').click();
  await page.getByLabel('留言內容').fill('合成補充：今天仍然看得到這個問題');
  await page.getByRole('button', { name: '送出', exact: true }).click();

  // The oldest report is now the most recently updated one, dated today, with the reply counted.
  await expect(rows.nth(0)).toContainText('合成回報：舊的問題');
  await expect(rows.nth(0)).toContainText(`更新 ${shortDay(0)} `);
  await expect(rows.nth(0)).toContainText('1 則留言');
});

test('in-app 697: a next- or previous-month date on the course calendar switches to that month', async ({ page }) => {
  // Guards commit 3894883131 (PR #6823, issue #6792): the greyed dates of the neighbouring month could not be clicked.
  // This one is screen-only. It only reads, so it does not depend on the lesson case above.
  await page.getByRole('button', { name: '課程查找' }).click();
  await page.getByRole('button', { name: '查看上課日期' }).click();
  const manager = page.getByTestId('course-manager');
  await manager.getByTestId('course-manager-view-calendar').click();
  const calendar = manager.getByTestId('course-session-calendar');
  const month = calendar.getByText(/^\d{4}年\d{1,2}月$/);
  await expect(month).toBeVisible();
  const neighbour = calendar.getByRole('gridcell', { name: /^切換至 / });
  const greyed = calendar.locator('button:not([data-date])').filter({ hasText: /\d/ });
  // A month that starts on Monday and is exactly four weeks has no neighbouring dates; the month after it does.
  if (await greyed.count() === 0) await calendar.getByRole('button', { name: '下個月' }).click();

  await expect(neighbour.first(), 'a date of the neighbouring month is offered as a way to switch').toBeVisible();
  const [, year, target] = (await neighbour.first().getAttribute('aria-label')).match(/切換至 (\d+) 年 (\d+) 月/);
  await neighbour.first().click();
  await expect(month).toHaveText(`${year}年${target}月`);
});
