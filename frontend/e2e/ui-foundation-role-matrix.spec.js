// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';
import { PARENT_DASHBOARD } from './fixtures/ui-foundation/apiMocks.js';

/**
 * #983 role matrix: deterministic parent portal coverage.
 *
 * This mounts the real ParentPortal.vue and mocks only its read APIs, so the
 * role path runs on every UI-foundation PR without production credentials.
 */
test('parent portal: mobile home exposes announcements and billing status', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.addInitScript(() => {
    localStorage.setItem('parent_portal_token', 'e2e-parent-token');
  });

  const errors = [];
  const failedRequests = [];
  page.on('pageerror', (error) => errors.push(String(error)));
  page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.includes('/parent/dashboard')) {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(PARENT_DASHBOARD),
      });
    }
    if (url.pathname.includes('/parent/notification-preferences')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ learning_feedback_push: false }) });
    }
    if (route.request().method() !== 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/pilot-mount.html?page=parent');
  await expect(page.locator('[data-guide="parent-portal-root"]')).toBeVisible();
  await expect(page.locator('[data-guide="parent-student-card"]')).toContainText('測試學生甲');
  const home = page.locator('[data-guide="parent-home"]');
  await expect(home.locator('[data-slot="card"]')).toHaveCount(3);
  await expect(home).toContainText('目前沒有排定的課，有安排會通知您');
  await expect(home).toContainText('有課程待繳');
  await expect(home.getByRole('button', { name: '繳費方式', exact: true })).toBeVisible();
  await expect(home).toContainText('目前沒有新回饋');
  for (const gone of ['進度中心', '本次學習重點', '需要留意']) await expect(page.getByText(gone)).toHaveCount(0);
  await page.getByRole('tab', { name: /學習/ }).click();
  await expect(page.getByText('公告', { exact: true })).toBeVisible();
  await expect(page.getByText('這是給家長看的公告。', { exact: true })).toBeVisible();

  const homeTab = page.locator('#parent-tab-home');
  await homeTab.focus();
  await expect(homeTab).toBeFocused();
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('#parent-tab-schedule')).toBeFocused();
  const focusStyle = await page.locator('#parent-tab-schedule').evaluate((el) => {
    const style = getComputedStyle(el);
    return { outlineStyle: style.outlineStyle, outlineWidth: style.outlineWidth, minHeight: el.getBoundingClientRect().height };
  });
  expect(focusStyle.outlineStyle).toBe('solid');
  expect(Number.parseFloat(focusStyle.outlineWidth)).toBeGreaterThanOrEqual(3);
  expect(focusStyle.minHeight).toBeGreaterThanOrEqual(52);

  await page.locator('.pp-tab').filter({ hasText: '繳費' }).click();
  await expect(page.getByText('有課程要繳費', { exact: true })).toBeVisible();
  await expect(page.getByTestId('parent-billing-courses')).toContainText('數學');

  const layout = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
  expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  expect(failedRequests, `失敗請求：\n${failedRequests.join('\n')}`).toEqual([]);
});

for (const width of [375, 1280]) {
  test(`parent portal: the home balance matches billing without a second read at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 812 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(() => localStorage.setItem('parent_portal_token', 'e2e-bill'));
    let reads = 0;
    const writes = [];
    await page.route('**/api/v1/**', (route) => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (request.method() !== 'GET' && /invoice|billing|payment/.test(path)) writes.push(path);
      if (!path.endsWith('/parent/dashboard')) return route.fulfill({ json: { data: [] } });
      reads++;
      return route.fulfill({ json: {
        ...PARENT_DASHBOARD, invoices_available: true, amount_due: 6000, amount_due_status: 'unpaid',
        amount_due_date: '2026-07-17', amount_due_count: 1,
        invoices: [{ id: 1, StudentClassID: 9401, TotalAmount: 7500, Status: 'partial', amount_due: 6000,
          amount_applied: 1500, DueDate: '2026-07-17', billing_period: '2026-07' }],
      } });
    });
    await page.goto('/pilot-mount.html?page=parent');
    const card = page.locator('[data-guide="parent-home-money"]');
    await expect(card).toContainText('$6,000');
    await expect(page.locator('#parent-tab-billing .pp-tab-badge')).toHaveText('1');
    await expect(card).toContainText('繳費期限 7/17');
    await card.getByRole('button', { name: '繳費方式' }).click();
    await expect(page.getByTestId('parent-billing-summary')).toContainText('$6,000');
    const row = page.getByTestId('parent-bill-row');
    await expect(row).toContainText('已繳 $1,500');
    await expect(row).toContainText('還要繳 $6,000');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    expect(reads).toBe(1);
    expect(writes).toEqual([]);
  });
}

test('parent portal: an empty account has nothing due and does not claim a payment was received', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.addInitScript(() => localStorage.setItem('parent_portal_token', 'e2e-empty'));
  await page.route('**/api/v1/**', (route) => route.fulfill({ json: route.request().url().includes('/parent/dashboard') ? {
    ...PARENT_DASHBOARD, classes: [], payment_alerts: [], invoices: [], invoices_available: true,
    amount_due: 0, amount_due_status: 'not_due', amount_due_count: 0,
  } : { data: [] } }));
  await page.goto('/pilot-mount.html?page=parent');
  const card = page.locator('[data-guide="parent-home-money"]');
  await expect(card.getByText('目前不用繳費', { exact: true })).toBeVisible();
  await expect(card.getByRole('button')).toHaveCount(0);
  await page.locator('#parent-tab-billing').click();
  await expect(page.getByTestId('parent-billing-summary')).toHaveText('目前不用繳費');
});

test('parent portal: an uncertain balance replaces a stale reminder without a payment prompt', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.addInitScript(() => localStorage.setItem('parent_portal_token', 'e2e-review'));
  await page.route('**/api/v1/**', (route) => route.fulfill({ json: route.request().url().includes('/parent/dashboard') ? {
    ...PARENT_DASHBOARD, invoices_available: true, amount_due: null, amount_due_status: 'review_required',
    amount_due_count: 0, payment_alerts: [{ class_id: 9401, subject: '數學' }],
    invoices: [{ id: 1, StudentClassID: 9401, TotalAmount: 7500, Status: 'paid', amount_due: null, amount_applied: 1500 }],
  } : { data: [] } }));
  await page.goto('/pilot-mount.html?page=parent');
  const card = page.locator('[data-guide="parent-home-money"]');
  await expect(card).toContainText('帳務確認中');
  await expect(page.locator('#parent-tab-billing .pp-tab-badge')).toHaveCount(0);
  await card.getByRole('button', { name: '查看帳務' }).click();
  await expect(page.getByTestId('parent-billing-summary')).toHaveText('帳務確認中');
  await expect(page.getByTestId('parent-bill-row')).not.toContainText('$');
});

test('parent portal: primary navigation remains usable through loading and error states', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.addInitScript(() => {
    localStorage.setItem('parent_portal_token', 'e2e-parent-state-token');
  });

  const errors = [];
  const failedRequests = [];
  page.on('pageerror', (error) => errors.push(String(error)));
  page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
  let releaseDashboard;
  const dashboardResponse = new Promise((resolve) => { releaseDashboard = resolve; });
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.includes('/parent/dashboard')) {
      await dashboardResponse;
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '測試中的資料服務暫時無法使用' }) });
    }
    if (url.pathname.includes('/parent/notification-preferences')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ learning_feedback_push: false }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/pilot-mount.html?page=parent');
  await expect(page.locator('.pp-skeleton-card').first()).toBeVisible();
  await page.screenshot({ path: '/tmp/parent-tab-focus-loading-390.png', fullPage: false });
  releaseDashboard();
  await expect(page.getByRole('alert')).toContainText('資料暫時載入不了，請稍後再看');
  await expect(page.getByRole('button', { name: '重新載入', exact: true })).toBeVisible();
  await page.screenshot({ path: '/tmp/parent-tab-focus-error-390.png', fullPage: false });

  const layout = await page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));
  expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
  expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  expect(failedRequests, `失敗請求：\n${failedRequests.join('\n')}`).toEqual([]);
});

async function runPopulatedParentPortal(page, viewport) {
  await page.setViewportSize(viewport);
  await page.addInitScript(() => {
    localStorage.setItem('parent_portal_token', 'e2e-parent-populated-token');
  });

  const dashboardCalls = [];
  const mutationCalls = [];
  const errors = [];
  const failedRequests = [];
  page.on('pageerror', (error) => errors.push(String(error)));
  page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
  let selectedStudentId = 2000;
  let replyPosted = false;
  const recordOne = {
    id: 7101,
    Subject: '數學',
    SessionDate: '2026-09-08',
    StartTime: '16:00',
    EndTime: '17:00',
    teacher_name: '測試老師',
    Performance: 'good',
    HomeworkStatus: 'assigned',
    Content: '完成分數應用題與錯題訂正。',
    Comment: '這是一段較長的繁體中文學習建議：下次課堂會先複習錯題，再逐步進入新單元；回家後也請陪孩子整理解題步驟，若有不清楚的地方，可以在這裡留言給老師。',
    NextWeekTestScope: '分數四則運算',
    parent_feedback: {
      id: 8101,
      content: '孩子回家後有練習錯題。',
      updated_at: '2026-09-08T11:00:00Z',
      has_unread_reply: true,
      replies: [{ id: 9101, author_role: 'teacher', author_name: '測試老師', content: '收到，謝謝家長回饋。', created_at: '2026-09-09T10:00:00Z' }],
    },
  };
  const recordTwo = {
    id: 7102,
    Subject: '英文',
    SessionDate: '2026-09-01',
    StartTime: '16:00',
    EndTime: '17:00',
    teacher_name: '測試老師',
    Performance: 'needs_attention',
    HomeworkStatus: 'missing',
    Content: '閱讀短文與單字練習。',
    Comment: '請回家複習本週單字。',
    NextWeekTestScope: 'Unit 3 vocabulary',
    parent_feedback: null,
  };

  const dashboardFor = (pageNumber, campusId = null) => ({
    student: { id: selectedStudentId, name: selectedStudentId === 2000 ? '測試學生甲' : '測試學生乙', grade: 'J1', school: '測試國中', campus_id: campusId || (selectedStudentId === 2000 ? 1 : 2), campus_name: campusId === '2' || selectedStudentId === 2001 ? '石牌分校' : '大安分校', line_linked: false },
    students: [{ id: 2000, name: '測試學生甲' }, { id: 2001, name: '測試學生乙' }],
    identity_group_id: 77,
    cross_campus_access: 'actions',
    enrollments: [
      { student_id: 2000, campus_id: 1, campus_name: '大安分校' },
      { student_id: 2000, campus_id: 2, campus_name: '石牌分校' },
    ],
    progress_summary: {
      week_label: '9/7–9/13',
      week_progress: { attended: 1, scheduled: 2 },
      next_session: { date: '2026-09-15', start_time: '16:00', end_time: '17:00', subject: '數學', is_today: false },
      payment: { paid_courses: 1, total_courses: 1, status: 'paid' },
      pending_total: 1,
      pending_actions: [{ key: 'feedback', count: 1 }],
    },
    learning_records: pageNumber === 1 ? [recordOne] : [recordTwo],
    learning_records_meta: { page: pageNumber, per_page: 10, total: 2, has_more: pageNumber === 1 },
    attendance_history: [
      ...Array.from({ length: 12 }, (_, index) => ({
        id: 5000 + index,
        date: `2026-09-${String(12 - index).padStart(2, '0')}`,
        time: '16:00–17:00',
        subject: index === 0 ? '這是一個需要換行顯示的超長課程名稱：數學與自然科學綜合複習' : '數學',
        teacher_name: index === 0 ? '這是一個需要換行顯示的超長老師姓名測試資料' : '測試老師',
        Status: index === 2 ? 'late' : 'present',
        status_label: index === 2 ? '遲到' : '出席',
      })),
    ],
    upcoming_sessions: [{ id: 6201, SessionDate: '2099-09-20', StartTime: '16:00', EndTime: '17:00', Status: 'scheduled', Subject: '數學' }],
    classes: [],
    remaining_sessions_total: 0,
    remaining_by_subject: {},
    payment_alerts: [],
    invoices: [],
    announcements: [],
  });

  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname.includes('/parent/dashboard')) {
      const pageNumber = Number(url.searchParams.get('lr_page') || 1);
      const campusId = url.searchParams.get('campus_id');
      dashboardCalls.push({ page: pageNumber, scope: url.searchParams.get('scope'), campusId: url.searchParams.get('campus_id') });
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(dashboardFor(pageNumber, campusId)) });
    }
    if (url.pathname.includes('/parent/notification-preferences')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ learning_feedback_push: false }) });
    }
    if (url.pathname.includes('/parent/learning-records/7101/feedback/reply')) {
      replyPosted = true;
      mutationCalls.push({ path: url.pathname, method: request.method(), body: request.postDataJSON() });
      return route.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ reply: { id: 9201, created_at: '2026-09-10T10:00:00Z' } }) });
    }
    if (url.pathname.includes('/parent/learning-records/7101/feedback')) {
      const feedback = {
        ...recordOne.parent_feedback,
        replies: replyPosted
          ? [...recordOne.parent_feedback.replies, { id: 9201, author_role: 'parent', author_name: '我（家長）', content: '謝謝老師，我們會繼續複習。', created_at: '2026-09-10T10:00:00Z' }]
          : recordOne.parent_feedback.replies,
      };
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ feedback }) });
    }
    if (url.pathname.includes('/parent/switch-student')) {
      selectedStudentId = 2001;
      mutationCalls.push({ path: url.pathname, method: request.method(), body: request.postDataJSON() });
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ token: 'e2e-parent-student-2', student: { id: 2001 }, students: [{ id: 2000, name: '測試學生甲' }, { id: 2001, name: '測試學生乙' }] }) });
    }
    if (url.pathname.includes('/parent/sessions/6201/leave')) {
      mutationCalls.push({ path: url.pathname, method: request.method(), body: request.postDataJSON() });
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ message: '請假申請已送出。', session: { id: 6201, status: 'leave_requested' } }) });
    }
    if (request.method() !== 'GET') {
      mutationCalls.push({ path: url.pathname, method: request.method(), body: request.postDataJSON() });
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/pilot-mount.html?page=parent');
  await expect(page.locator('[data-guide="parent-portal-root"]')).toBeVisible();
  const home = page.locator('[data-guide="parent-home"]');
  await expect(home.locator('[data-slot="card"]')).toHaveCount(3);
  await expect(home.locator('[data-guide="parent-home-next-lesson"]')).toContainText('數學');
  await expect(home.locator('[data-guide="parent-home-money"]')).toContainText('本期學費已繳清，謝謝您');
  await expect(home.locator('[data-guide="parent-home-feedback"]')).toContainText('收到，謝謝家長回饋。');
  await expect(home.locator('[data-guide="parent-home-feedback"]')).toContainText('新');
  const homeButtons = home.getByRole('button');
  await expect(homeButtons).toHaveCount(2);
  for (let index = 0; index < await homeButtons.count(); index += 1) {
    const button = homeButtons.nth(index);
    const box = await button.boundingBox();
    expect(box?.height, `home button ${index} height at ${viewport.width}`).toBeGreaterThanOrEqual(44);
    await button.focus();
    await expect(button).toBeFocused();
    const ring = await button.evaluate((el) => {
      const style = getComputedStyle(el);
      return { outlineStyle: style.outlineStyle, boxShadow: style.boxShadow };
    });
    expect(ring.outlineStyle === 'solid' || ring.boxShadow !== 'none', `home button ${index} focus ring at ${viewport.width}`).toBe(true);
  }
  await page.screenshot({ path: `/tmp/parent-home-after-${viewport.width}.png`, fullPage: true });
  await home.getByRole('button', { name: '查看回饋並回覆老師', exact: true }).click();
  await expect(page.locator('#parent-tab-learning')).toHaveAttribute('aria-selected', 'true');
  const attendance = page.locator('#pp-attendance-section');
  await expect(attendance).toHaveAttribute('aria-labelledby', 'parent-attendance-title');
  await expect(page.getByRole('heading', { name: '出缺勤紀錄', exact: true })).toBeVisible();
  await expect(attendance.locator('.pp-timeline-item')).toHaveCount(10);
  await expect(attendance).toContainText('這是一個需要換行顯示的超長課程名稱');
  const attendanceMore = attendance.getByRole('button', { name: /顯示更多/ });
  await expect(attendanceMore).toBeVisible();
  const attendanceMoreBox = await attendanceMore.boundingBox();
  expect(attendanceMoreBox?.height, `attendance more height at ${viewport.width}`).toBeGreaterThanOrEqual(44);
  await attendanceMore.focus();
  await expect(attendanceMore).toBeFocused();
  const attendanceFocusStyle = await attendanceMore.evaluate((el) => {
    const style = getComputedStyle(el);
    return { outlineStyle: style.outlineStyle, outlineWidth: style.outlineWidth };
  });
  expect(attendanceFocusStyle.outlineStyle, `attendance more focus at ${viewport.width}`).toBe('solid');
  expect(Number.parseFloat(attendanceFocusStyle.outlineWidth), `attendance more focus width at ${viewport.width}`).toBeGreaterThanOrEqual(3);
  await attendanceMore.click();
  await expect(attendance.locator('.pp-timeline-item')).toHaveCount(12);
  const jumpToFeedback = page.locator('.pp-lr-engage-jump');
  await expect(jumpToFeedback).toBeVisible();
  await jumpToFeedback.click();
  const pendingFeedbackRecord = page.locator('.pp-report').filter({ hasText: '英文' }).first();
  await expect(pendingFeedbackRecord.locator('.pp-feedback-box')).toBeVisible();
  await expect(pendingFeedbackRecord.locator('textarea[aria-label="給老師的回饋"]')).toBeFocused();
  await page.keyboard.press('Tab');
  await page.screenshot({ path: `/tmp/parent-header-after-${viewport.width}.png`, fullPage: false });

  for (const selector of ['.pp-btn-logout', '.pp-chip:not([disabled])', '#parent-campus-scope']) {
    const control = page.locator(selector).first();
    await expect(control).toBeVisible();
    const box = await control.boundingBox();
    expect(box?.width, `${selector} width at ${viewport.width}`).toBeGreaterThanOrEqual(44);
    expect(box?.height, `${selector} height at ${viewport.width}`).toBeGreaterThanOrEqual(44);
    await control.focus();
    await expect(control).toBeFocused();
    const focusStyle = await control.evaluate((el) => {
      const style = getComputedStyle(el);
      return { outlineStyle: style.outlineStyle, outlineWidth: style.outlineWidth };
    });
    expect(focusStyle.outlineStyle, `${selector} focus style at ${viewport.width}`).toBe('solid');
    expect(Number.parseFloat(focusStyle.outlineWidth), `${selector} focus width at ${viewport.width}`).toBeGreaterThanOrEqual(3);
  }

  const learningTab = page.locator('#parent-tab-learning');
  const homeTab = page.locator('#parent-tab-home');
  await homeTab.focus();
  await expect(homeTab).toBeFocused();
  await page.keyboard.press('ArrowRight');
  await expect(page.locator('#parent-tab-schedule')).toBeFocused();
  await page.screenshot({ path: `/tmp/parent-tab-focus-after-${viewport.width}.png`, fullPage: false });
  const focusStyle = await page.locator('#parent-tab-schedule').evaluate((el) => {
    const style = getComputedStyle(el);
    return { outlineStyle: style.outlineStyle, outlineWidth: style.outlineWidth, minHeight: el.getBoundingClientRect().height };
  });
  expect(focusStyle.outlineStyle).toBe('solid');
  expect(Number.parseFloat(focusStyle.outlineWidth)).toBeGreaterThanOrEqual(3);
  expect(focusStyle.minHeight).toBeGreaterThanOrEqual(52);
  await learningTab.click();
  await expect(learningTab).toHaveAttribute('aria-selected', 'true');

  const firstRecord = page.locator('.pp-report').filter({ hasText: '數學' }).first();
  await expect(firstRecord).toBeVisible();
  await firstRecord.locator('.pp-expand-icon').click();
  await expect(firstRecord.getByText('完成分數應用題與錯題訂正。', { exact: true })).toBeVisible();
  await expect(firstRecord).toContainText('這是一段較長的繁體中文學習建議');
  await expect(firstRecord.getByRole('textbox', { name: '回覆老師' })).toBeVisible();

  await firstRecord.getByRole('textbox', { name: '回覆老師' }).fill('謝謝老師，我們會繼續複習。');
  await firstRecord.getByRole('button', { name: '回覆老師', exact: true }).click();
  await expect.poll(() => mutationCalls.some((call) => call.path.endsWith('/feedback/reply'))).toBe(true);
  await expect(firstRecord).toContainText('謝謝老師，我們會繼續複習。');
  await page.screenshot({ path: `/tmp/parent-portal-populated-${viewport.width}.png`, fullPage: true });

  const loadMoreButton = page.getByRole('button', { name: /載入更多/ });
  if (await loadMoreButton.count()) await loadMoreButton.click();
  await expect(page.locator('.pp-report')).toHaveCount(2);
  await expect(page.locator('.pp-lr-subject-heading').filter({ hasText: '英文' })).toBeVisible();
  expect(dashboardCalls.some((call) => call.page === 2)).toBe(true);

  await page.getByRole('tab', { name: /課表/ }).click();
  await page.getByRole('button', { name: '請假', exact: true }).click();
  await page.getByPlaceholder('例如：身體不適、學校活動、臨時有事').fill('測試資料：家庭行程');
  await page.getByRole('button', { name: '送出請假', exact: true }).click();
  await expect(page.getByText('請假申請已送出。', { exact: true })).toBeVisible();
  expect(mutationCalls.some((call) => call.path.endsWith('/sessions/6201/leave'))).toBe(true);

  await page.getByRole('tab', { name: /學習/ }).click();
  await page.locator('#parent-campus-scope').selectOption('2');
  await expect.poll(() => dashboardCalls.at(-1)?.campusId).toBe('2');
  await expect(page.locator('[data-guide="parent-student-card"]')).toContainText('石牌分校');
  await page.getByRole('button', { name: '測試學生乙', exact: true }).click();
  await expect(page.locator('[data-guide="parent-student-card"]')).toContainText('測試學生乙');
  const layout = await page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));
  expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
  expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  expect(failedRequests, `失敗請求：\n${failedRequests.join('\n')}`).toEqual([]);
}

test('parent portal: header remains clear for empty and long Traditional Chinese data', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.addInitScript(() => {
    localStorage.setItem('parent_portal_token', 'e2e-parent-header-token');
  });

  const errors = [];
  const failedRequests = [];
  await page.on('pageerror', (error) => errors.push(String(error)));
  await page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.includes('/parent/dashboard')) {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          student: { id: 2000, name: '這是一個需要換行顯示的超長學生姓名測試資料', grade: '國三', school: '這是一個需要換行顯示的超長學校名稱', campus_id: 1, campus_name: '臺北市中心分校' },
          students: [{ id: 2000, name: '這是一個需要換行顯示的超長學生姓名測試資料' }, { id: 2001, name: '另一位學生' }],
          enrollments: [{ student_id: 2000, campus_id: 1, campus_name: '臺北市中心分校' }, { student_id: 2000, campus_id: 2, campus_name: '新北市新店區第二分校' }],
          cross_campus_access: 'actions',
          progress_summary: { week_label: '9/7–9/13', week_progress: { attended: 0, scheduled: 0 }, payment: { paid_courses: 0, total_courses: 0, status: 'none' }, pending_total: 0 },
          learning_records: [], learning_records_meta: { total: 0, has_more: false }, attendance_history: [], upcoming_sessions: [], classes: [], remaining_sessions_total: 0, remaining_by_subject: {}, payment_alerts: [], invoices: [], announcements: [],
        }),
      });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/pilot-mount.html?page=parent');
  await expect(page.locator('[data-guide="parent-student-card"]')).toBeVisible();
  await expect(page.locator('#parent-student-switcher-label')).toHaveText(/切換學生/);
  await expect(page.locator('#parent-campus-switcher-label')).toHaveText(/分校範圍/);
  await expect(page.locator('[data-guide="parent-home"] [data-slot="card"]')).toHaveCount(3);
  await expect(page.locator('[data-guide="parent-home"]')).toContainText('本期學費已繳清，謝謝您');
  for (const selector of ['.pp-btn-logout', '.pp-chip:not([disabled])', '#parent-campus-scope']) {
    const box = await page.locator(selector).first().boundingBox();
    expect(box?.width, `${selector} width`).toBeGreaterThanOrEqual(44);
    expect(Math.round(box?.height ?? 0), `${selector} height`).toBeGreaterThanOrEqual(44);
  }
  await page.screenshot({ path: '/tmp/parent-header-after-long-390.png', fullPage: false });
  const layout = await page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));
  expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
  expect(errors).toEqual([]);
  expect(failedRequests).toEqual([]);
});

for (const [name, viewport] of [
  ['mobile', { width: 390, height: 844 }],
  ['mobile-wide', { width: 412, height: 915 }],
  ['tablet', { width: 768, height: 1024 }],
  ['desktop-compact', { width: 1280, height: 900 }],
  ['desktop', { width: 1440, height: 900 }],
]) {
  test(`parent portal: populated assessment interactions ${name}`, async ({ page }) => {
    await runPopulatedParentPortal(page, viewport);
  });
}

test('parent portal: a cancelled desktop guide drag does not consume the next activation', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.route('**/api/v1/**', route => route.fulfill({ json: { data: [] } }));
  await page.goto('/pilot-mount.html?page=app&parent=1');
  await page.locator('html[data-pilot-page="app"][data-pilot-ready="1"]').waitFor({ state: 'attached' });
  const guide = page.getByRole('button', { name: '開啟本頁導覽' });
  await expect(page.locator('[data-guide="parent-login-card"]')).toBeVisible();
  await guide.evaluate(button => {
    button.addEventListener('pointerdown', event => {
      button.dataset.testPointerId = String(event.pointerId);
    }, { once: true });
  });
  const { x, y, width, height } = await guide.boundingBox();
  await page.mouse.move(x + width / 2, y + height / 2);
  await page.mouse.down();
  await page.mouse.move(80, 380, { steps: 8 });
  await expect(guide).toHaveClass(/is-dragging/);
  await guide.dispatchEvent('pointercancel', {
    pointerId: Number(await guide.getAttribute('data-test-pointer-id')),
  });
  await expect(guide).not.toHaveClass(/is-dragging/);

  await guide.press('Enter');
  const dialog = page.getByRole('dialog', { name: '家長查詢入口' });
  await expect(dialog).toBeVisible();
  await page.mouse.up();
  await dialog.getByRole('button', { name: '關閉導覽' }).click();
  await page.setViewportSize({ width: 390, height: 844 });
  await guide.click();
  await expect(dialog).toBeVisible();
});

test.describe('parent portal: portrait navigation', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [model, width, height] of [['iPhone 17', 402, 874], ['iPhone 17e', 390, 844]]) {
    test(`page guide returns to its parent opener on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('parent_portal_token', 'e2e-parent-guide');
        localStorage.setItem('alltrue_text_size', 'large');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await page.route('**/api/v1/**', route => {
        if (new URL(route.request().url()).pathname.endsWith('/parent/dashboard')) {
          return route.fulfill({ json: PARENT_DASHBOARD });
        }
        return route.fulfill({ json: { data: [] } });
      });

      await page.goto('/pilot-mount.html?page=app&parent=1');
      const parent = page.locator('[data-guide="parent-portal-root"]');
      const selectedTab = page.locator('#parent-tab-schedule');
      await selectedTab.tap();
      await expect(selectedTab).toHaveAttribute('aria-selected', 'true');

      const guide = page.getByRole('button', { name: '開啟本頁導覽' });
      await expect(guide).toHaveCSS('position', 'static');
      await guide.scrollIntoViewIfNeeded();
      const firstControl = await guide.boundingBox();
      const portalBox = await parent.boundingBox();
      expect(firstControl.y + firstControl.height).toBeLessThanOrEqual(portalBox.y);
      expect(firstControl.height).toBeGreaterThanOrEqual(44);
      expect(firstControl.x + firstControl.width).toBeLessThanOrEqual(width);

      await guide.tap();
      const dialog = page.getByRole('dialog', { name: '家長查詢入口' });
      const close = dialog.getByRole('button', { name: '關閉導覽' });
      await expect(dialog.locator('#guide-tour-title')).toHaveCSS('font-size', '24px');
      await expect(dialog.locator('.guide-tour-popover-text')).toHaveCSS('font-size', '19px');
      await expect(dialog.getByRole('button', { name: '跳過教學' })).toHaveCSS('font-size', '17px');
      await expect(close).toBeInViewport({ ratio: 1 });
      const closeBox = await close.boundingBox();
      expect(closeBox.height).toBeGreaterThanOrEqual(44);
      expect(closeBox.width).toBeGreaterThanOrEqual(44);
      await close.tap();
      await expect(dialog).toHaveCount(0);
      await expect(guide).toBeFocused();
      await expect(selectedTab).toHaveAttribute('aria-selected', 'true');

      await guide.press('Enter');
      await expect(dialog).toBeVisible();
      await close.press('Escape');
      await expect(dialog).toHaveCount(0);
      await expect(guide).toBeFocused();
      await expect(selectedTab).toHaveAttribute('aria-selected', 'true');
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    });

    test(`large text and leave cancellation on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.clock.setFixedTime(new Date('2026-12-07T00:00:00+08:00'));
      await page.emulateMedia({ reducedMotion: 'reduce' });
      await page.addInitScript(() => {
        localStorage.setItem('parent_portal_token', 'e2e-parent-portrait');
        localStorage.setItem('alltrue_text_size', 'large');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      const session = {
        id: 9931, Subject: '直向驗收數學課', SessionDate: '2026-12-08', StartTime: '10:00', EndTime: '11:00',
        Status: 'scheduled', is_past_or_started: false, is_late_leave: false,
      };
      const writes = [];
      await page.route('**/api/v1/**', route => {
        const pathname = new URL(route.request().url()).pathname;
        if (pathname === '/api/v1/parent/events') return route.fulfill({ status: 204 });
        if (route.request().method() !== 'GET') {
          writes.push(pathname);
          return route.fulfill({ status: 405, json: { message: 'Read-only fixture' } });
        }
        if (pathname.endsWith('/parent/dashboard')) {
          return route.fulfill({ json: { ...PARENT_DASHBOARD, upcoming_sessions: [session] } });
        }
        return route.fulfill({ json: { data: [] } });
      });

      const expectPortrait = async (panel) => {
        await expect(page.locator(`#parent-panel-${panel}`)).toBeVisible();
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow, panel).toBeLessThanOrEqual(1);
      };
      const expectTouchTarget = async (button) => {
        await expect(button).toBeVisible();
        const box = await button.boundingBox();
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      };

      await page.goto('/pilot-mount.html?page=parent');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
      await expect(page.locator('#parent-panel-home')).toContainText(session.Subject);
      await expectPortrait('home');
      for (const panel of ['schedule', 'learning', 'billing', 'home']) {
        const tab = page.locator(`#parent-tab-${panel}`);
        await expectTouchTarget(tab);
        await expect(tab).toBeInViewport({ ratio: 0.99 });
        await tab.tap();
        await expect(tab).toHaveAttribute('aria-selected', 'true');
        await expectPortrait(panel);
      }

      const settings = page.getByRole('button', { name: '設定', exact: true });
      await expectTouchTarget(settings);
      await settings.tap();
      await expectPortrait('settings');
      await expect(page.getByRole('radio', { name: '大', exact: true })).toHaveAttribute('aria-checked', 'true');
      await settings.tap();
      await expectPortrait('home');

      await page.locator('#parent-tab-schedule').tap();
      const leave = page.getByRole('button', { name: '請假', exact: true });
      await leave.tap();
      const reason = page.getByRole('textbox', { name: '請假原因（選填）' });
      await expect(reason).toBeVisible();
      await expectPortrait('schedule');
      await expectTouchTarget(page.getByRole('button', { name: '送出請假', exact: true }));
      const cancel = page.getByRole('button', { name: '取消', exact: true });
      await expectTouchTarget(cancel);
      await cancel.tap();
      await expect(leave).toBeVisible();
      await expect(reason).toHaveCount(0);
      expect(writes).toEqual([]);
    });
  }
});
