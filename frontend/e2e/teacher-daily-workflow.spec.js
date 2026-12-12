// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { isFontCdn } from './fixtures/fontCdn.js';
import { openPageFromSidebarSearch } from './fixtures/openPageFromSidebarSearch.js';

test.use({ timezoneId: 'Asia/Taipei' });

const session = {
  access_token: 'e2e-teacher-token',
  token: 'e2e-teacher-token',
  user: { id: 9001, role: 'teacher', name: '測試老師', must_change_password: false },
};

async function installTeacherMocks(page, mode = 'normal') {
  const longLesson = mode === 'long' || mode === 'long-weekly';
  const localToday = await page.evaluate(() => {
    const date = new Date();
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  });
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    if (request.method() !== 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }
    const path = new URL(request.url()).pathname;
    const url = new URL(request.url());
    if (mode === 'overdue-error'
      && path.endsWith('/class-sessions')
      && url.searchParams.get('end') !== localToday) {
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '補填提醒資料暫時無法載入' }) });
    }
    const attendance = path.endsWith('/me/today-attendance');
    if (mode === 'error' && (attendance || path.includes('/class-sessions'))) {
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '今日課表暫時無法載入' }) });
    }
    if (attendance || path.includes('/class-sessions')) {
      const rows = mode === 'empty' ? [] : mode === 'time-order' ? [
        { id: 110, class_session_id: 110, student_id: 410, student_class_id: 210, branch_id: 1, session_date: localToday, start_time: '10:00', end_time: '12:00', student_name: '上午課程學生', subject_name: '數學', status: 'scheduled', learning_record_status: 'approved', learning_record_id: 310 },
        { id: 113, class_session_id: 113, student_id: 413, student_class_id: 213, branch_id: 1, session_date: localToday, start_time: '13:00', end_time: '15:00', student_name: '下午課程學生', subject_name: '化學', status: 'scheduled', learning_record_status: 'missing' },
        { id: 114, class_session_id: 114, student_id: 414, student_class_id: 214, branch_id: 9, session_date: localToday, start_time: '13:00', end_time: '15:00', student_name: '跨校同時段學生', subject_name: '物理', status: 'scheduled', learning_record_status: 'missing' },
      ] : [
        { id: 101, class_session_id: 101, student_id: 401, student_class_id: 201, branch_id: 1, session_date: localToday, start_time: '09:00', end_time: '10:00', student_name: longLesson ? '測試學生超長姓名用於驗證課表操作區折行與可達性' : '測試學生甲', subject_name: longLesson ? '英文進階閱讀與寫作' : '數學', status: 'scheduled', learning_record_status: 'changes_requested', learning_record_id: 301 },
        { id: 102, class_session_id: 102, student_id: 402, student_class_id: 202, branch_id: 1, session_date: localToday, start_time: '10:30', end_time: '11:30', student_name: '測試學生乙', subject_name: '英文', status: 'scheduled',
          ...(mode === 'long-weekly' ? { learning_record_status: 'pending', learning_record_id: 302, learning_record_body_filled: true } : { learning_record_status: 'missing' }) },
        { id: 103, class_session_id: 103, student_id: 403, student_class_id: 203, branch_id: 1, session_date: localToday, start_time: '13:00', end_time: '14:00', student_name: '請假學生', subject_name: '自然', status: 'leave_requested', learning_record_status: 'missing' },
      ];
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(attendance
          ? { api_kind: 'teacher_today_attendance', date: localToday, projected_count: 0,
            data: rows.filter(row => row.status === 'scheduled') }
          : { api_kind: 'projection', completeness: 'full', data: rows, by_class: {} }),
      });
    }
    if (path.includes('/teacher-attendance/today')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'normal', sign_in_dt: `${localToday} 08:40:00`, first_class_start_time: '09:00' }) });
    }
    if (path.includes('/me/learning-pending-summary')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ total: 2, changes_requested_learning_records: 1 }) });
    }
    if (path.includes('/me/awaiting-reply-count')) {
      if (mode === 'feedback-error') {
        return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '家長回覆資料暫時無法載入' }) });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ awaiting_reply_count: mode === 'empty' ? 0 : 1 }) });
    }
    if (path.includes('/learning-progress-summary')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ summary: { expected_sessions: 2, completed_sessions: 1, completion_rate_pct: 50, streak_days: 0 }, by_day: [] }) });
    }
    if (path.includes('/learning-record-feedbacks/analytics')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: null }) });
    }
    if (path.includes('/adoption/task-tracker')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    }
    if (path.includes('/teachers')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });
  await page.addInitScript((value) => localStorage.setItem('alltrue_session', JSON.stringify(value)), session);
}

test.describe('Teacher daily workflow real Vue page', () => {
  const viewports = [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ];

  for (const viewport of viewports) {
    test(`keeps teacher actions reachable with long content @${viewport.name}`, async ({ page }) => {
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
      });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
      await installTeacherMocks(page, 'long');
      await page.setViewportSize(viewport);
      await page.goto('/pilot-mount.html?page=teacher&mode=long');
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.locator('[data-guide="teacher-home-today"]')).toBeVisible();

      const actionable = page.locator('.th-next-action__cta, .th-work-task__cta, .th-fill-btn, .th-report-btn, .icon-btn');
      await expect(actionable.first()).toBeVisible();
      const dimensions = await actionable.evaluateAll((elements) => elements.map((element) => ({
        height: element.getBoundingClientRect().height,
        visible: Boolean(element.offsetWidth || element.offsetHeight || element.getClientRects().length),
      })));
      expect(dimensions.every(({ visible }) => visible)).toBe(true);
      expect(dimensions.filter(({ height }) => height > 0).every(({ height }) => height >= 44)).toBe(true);
      const nextAction = page.locator('.th-next-action__cta');
      await nextAction.focus();
      await expect(nextAction).toBeFocused();
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);
      await page.locator('.th-page').screenshot({
        path: `${process.env.TEACHER_DAILY_SHOT_DIR || 'test-results/teacher-daily'}/vue-teacher-long-${viewport.name}.png`,
      });
    });
  }

  test('keeps the teacher work queue explicit while data is loading', async ({ page }) => {
    await installTeacherMocks(page);
    await page.route('**/api/v1/**', async () => new Promise(() => {}));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=teacher&mode=loading');
    const loading = page.getByRole('status', { name: '今日工作載入中', exact: true });
    await expect(loading).toHaveAttribute('aria-busy', 'true');
    await expect(loading.locator('[data-slot="skeleton"]')).toHaveCount(3);
    await expect(loading.locator('[data-slot="skeleton"]').first()).toBeVisible();
    await expect(page.getByText('正在整理今天的任務，等一下就會顯示。')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
    await page.locator('.th-page').screenshot({
      path: `${process.env.TEACHER_DAILY_SHOT_DIR || '/tmp/alltrue-teacher-after-20260909'}/vue-teacher-loading-390.png`,
    });
  });

  test('prioritizes actionable work and excludes leave-requested sessions', async ({ page }) => {
    await installTeacherMocks(page);
    const secondaryRequests = [];
    page.on('request', (request) => {
      if (request.url().includes('/learning-progress-summary') || request.url().includes('/feedbacks/analytics')) {
        secondaryRequests.push(request.url());
      }
    });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=teacher');
    const companion = page.locator('[data-guide="teacher-home-companion"]');
    await expect(companion).toBeVisible();
    const sectionOrder = await page.locator('.th-page > [data-guide]').evaluateAll((nodes) => nodes.map((node) => node.dataset.guide));
    expect(sectionOrder.indexOf('teacher-home-today')).toBeLessThan(sectionOrder.indexOf('teacher-home-companion'));
    await expect(companion.getByRole('heading', { name: '先完成最重要的一件事' })).toBeVisible();
    await expect(companion.locator('img')).toHaveAttribute('alt', '');
    const queueLink = companion.getByRole('link', { name: '查看今日任務' });
    await expect(queueLink).toHaveAttribute('href', '#teacher-work-queue-title');
    await queueLink.click();
    await expect(page.locator('#teacher-work-queue-title')).toBeFocused();
    await expect(page.getByRole('heading', { name: '今天要完成' })).toBeVisible();
    const priorityDisclosure = page.locator('.th-priority-disclosure');
    await expect(priorityDisclosure.getByText('查看排序規則')).toBeVisible();
    await expect(priorityDisclosure.locator('.th-priority-rules')).toBeHidden();
    await priorityDisclosure.locator('summary').click();
    await expect(priorityDisclosure.getByRole('heading', { name: '今天的處理順序' })).toBeVisible();
    await expect(priorityDisclosure.locator('.th-priority-rules__item')).toHaveCount(3);
    await expect(priorityDisclosure.locator('.th-work-task')).toHaveCount(0);
    const nextAction = page.locator('[data-guide="teacher-next-action"]');
    await expect(nextAction).toBeVisible();
    await expect(nextAction.getByText('現在先做')).toBeVisible();
    await expect(nextAction.getByRole('heading', { name: '評量需要修改' })).toBeVisible();
    await expect(nextAction.getByRole('button', { name: '修改評量' })).toBeVisible();
    await expect(nextAction.locator('.th-next-action__cta')).toHaveAttribute('data-variant', 'default');
    const secondaryCta = page.locator('.th-work-task__cta').first();
    await expect(secondaryCta).toBeVisible();
    await expect(secondaryCta).toHaveAttribute('data-variant', 'ghost');
    await expect(secondaryCta).not.toHaveClass(/(?:^|\s)tw:bg-primary(?:\s|$)/);
    await expect(page.getByRole('button', { name: '開始點名' }).first()).toBeVisible();
    await expect(page.locator('.th-work-task').getByText('請假學生')).toHaveCount(0);
    const clockinCard = page.getByRole('button', { name: /今日打卡狀態/ });
    await expect(clockinCard).toHaveAttribute('type', 'button');
    await expect(clockinCard).toHaveAttribute('aria-describedby', 'teacher-clockin-status');
    await clockinCard.press('Space');
    await expect.poll(() => page.evaluate(() => window.__pilotLastNavigation)).toBe('attendance');
    await expect(page.getByRole('button', { name: '上一週' })).toHaveAttribute('aria-label', '上一週');
    await expect(page.getByRole('button', { name: '下一週' })).toHaveAttribute('aria-label', '下一週');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
    expect(overflow).toBeTruthy();
    expect(await page.locator('.th-work-task__cta').first().isVisible()).toBeTruthy();
    expect(secondaryRequests).toHaveLength(0);
    await expect(page.locator('[data-guide="teacher-secondary-actions"]')).toBeVisible();
  });

  test('opens the last selected schedule discrepancy after an earlier lookup returns', async ({ page }) => {
    await installTeacherMocks(page, 'time-order');
    let finishFirst;
    const firstPending = new Promise(resolve => { finishFirst = resolve; });
    await page.route('**/schedule-discrepancies/active-for-session?**', async route => {
      const id = new URL(route.request().url()).searchParams.get('class_session_id');
      if (id === '110') await firstPending;
      return route.fulfill({ json: { discrepancy: { id: Number(id), status: 'pending', notes: '回報堂次 ' + id } } });
    });
    await page.setViewportSize({ width: 402, height: 874 });
    await page.goto('/pilot-mount.html?page=teacher&mode=time-order');
    const buttons = page.getByRole('button', { name: '回報課表有誤' });
    const request = page.waitForRequest('**/active-for-session?class_session_id=110');
    await buttons.first().click();
    await request;
    await buttons.nth(1).click();
    const dialog = page.getByRole('dialog', { name: '已回報出入' });
    await expect(dialog).toContainText('回報堂次 113');
    const firstResponse = page.waitForResponse('**/active-for-session?class_session_id=110');
    finishFirst();
    await firstResponse;
    await expect(page.locator('.th-report-btn--active')).toHaveCount(2);
    await expect(dialog).toContainText('回報堂次 113');
    await dialog.getByRole('button', { name: '我知道了' }).click();
    const reopened = page.getByRole('button', { name: '查看課表回報' }).nth(1);
    await expect(reopened).toBeFocused();
    await reopened.click();
    await expect(dialog).toContainText('回報堂次 113');
  });

  test('discards a schedule report lookup when the teacher changes week', async ({ page }) => {
    await installTeacherMocks(page, 'time-order');
    let release;
    const pending = new Promise(resolve => { release = resolve; });
    await page.route('**/active-for-session?**', async route => {
      await pending;
      await route.fulfill({ json: { discrepancy: { id: 77, status: 'pending' } } });
    });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=teacher&mode=time-order');
    const lookup = page.waitForRequest('**/active-for-session?**');
    await page.getByRole('button', { name: '回報課表有誤' }).first().click();
    await lookup;
    await page.getByRole('button', { name: '下一週' }).click();
    const response = page.waitForResponse('**/active-for-session?**');
    release();
    await (await response).finished();
    await page.getByRole('button', { name: '上一週' }).click();
    await expect(page.getByRole('button', { name: '回報課表有誤' }).first()).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);
  });

  test('retries a failed schedule report lookup before offering any changes', async ({ page }) => {
    await installTeacherMocks(page, 'time-order');
    let attempts = 0;
    await page.route('**/active-for-session?**', route => ++attempts === 1
      ? route.fulfill({ status: 500, json: {} })
      : route.fulfill({ json: { discrepancy: { id: 54, status: 'pending', notes: '原回報' } } }));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=teacher&mode=time-order');
    await page.getByRole('button', { name: '回報課表有誤' }).first().click();
    await expect(page.getByRole('alert')).toHaveText('無法查詢此堂回報，請再點旗標重試。');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.getByRole('button', { name: '重試查詢回報' }).click();
    await expect(page.getByRole('dialog', { name: '已回報出入' })).toContainText('原回報');
    expect(attempts).toBe(2);
  });

  test('orders same-tier attendance and learning work by class time', async ({ page }) => {
    await installTeacherMocks(page, 'time-order');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=teacher&mode=time-order');

    const nextAction = page.locator('[data-guide="teacher-next-action"]');
    await expect(nextAction.getByRole('heading', { name: '待點名' })).toBeVisible();
    await expect(nextAction).toContainText('10:00–12:00');
    await expect(nextAction.getByRole('button', { name: '開始點名' })).toBeVisible();

    const followingTasks = page.locator('.th-work-task');
    await expect(followingTasks.nth(0)).toContainText('13:00–15:00');
    await expect(followingTasks.nth(0).getByRole('button', { name: '開始點名' })).toBeVisible();
    await expect(followingTasks.nth(1)).toContainText('13:00–15:00');
    await expect(followingTasks.nth(1).getByRole('button', { name: '填寫評量' })).toBeVisible();
    await expect(followingTasks.nth(2)).toContainText('跨校同時段學生');
    await expect(followingTasks.nth(2).getByRole('button', { name: '開始點名' })).toBeVisible();
    await expect(followingTasks.nth(3).getByRole('button', { name: '填寫評量' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
      await page.evaluate(() => document.documentElement.clientWidth),
    );
  });

  test('shows a clear empty state without horizontal overflow', async ({ page }) => {
    await installTeacherMocks(page, 'empty');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=teacher&mode=empty');
    await expect(page.locator('[data-guide="teacher-home-companion"]')).toContainText('今天的課務完成了');
    await expect(page.locator('[data-guide="teacher-home-companion"]').getByRole('link', { name: '查看今日摘要' })).toBeVisible();
    await expect(page.getByText('今天沒有待完成工作')).toBeVisible();
    await expect(page.getByRole('button', { name: '查看本週課表' })).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
    expect(overflow).toBeTruthy();
  });

  test('keeps the first attendance action visible on mobile', async ({ page }) => {
    await installTeacherMocks(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=attendance&role=teacher');
    await expect(page.getByRole('heading', { name: '先完成今日點名' })).toBeVisible();
    await expect(page.getByRole('button', { name: '開始點名' }).first()).toBeVisible();
    await expect(page.locator('[data-guide="attendance-pending-list"]')).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
    expect(overflow).toBeTruthy();
  });

  test('keeps the work queue readable on desktop', async ({ page }) => {
    await installTeacherMocks(page);
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/pilot-mount.html?page=teacher');
    await expect(page.getByRole('heading', { name: '今天要完成' })).toBeVisible();
    await expect(page.locator('[data-guide="teacher-next-action"]')).toBeVisible();
    await expect(page.locator('[data-guide="teacher-next-action"] .th-next-action__cta')).toHaveAttribute('data-variant', 'default');
    await expect(page.locator('.th-work-task__cta').first()).toHaveAttribute('data-variant', 'ghost');
    await expect(page.getByRole('button', { name: '修改評量' })).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
    expect(overflow).toBeTruthy();
  });

  for (const viewport of [{ width: 390, height: 844 }, { width: 1280, height: 720 }]) {
    test(`shows the first actionable work in the initial viewport @${viewport.width}`, async ({ page }) => {
      await installTeacherMocks(page);
      await page.setViewportSize(viewport);
      await page.goto('/pilot-mount.html?page=teacher');
      const nextAction = page.locator('[data-guide="teacher-next-action"]');
      await expect(nextAction).toBeVisible();
      await expect(nextAction.locator('.th-next-action__cta')).toBeVisible();
      const bounds = await nextAction.boundingBox();
      expect(bounds).not.toBeNull();
      expect(bounds.y + bounds.height).toBeLessThanOrEqual(viewport.height);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
        await page.evaluate(() => document.documentElement.clientWidth),
      );
    });
  }

  test('surfaces a schedule error without hiding the workbench', async ({ page }) => {
    await installTeacherMocks(page, 'error');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=teacher');
    await expect(page.getByRole('heading', { name: '今天要完成' })).toBeVisible();
    await expect(page.getByText('無法載入課表，請稍後重試')).toBeVisible();
    await expect(page.getByRole('region', { name: '今天要完成', exact: true }).getByRole('alert')).toContainText('今天的工作清單尚未完整載入');
    await expect(page.getByText('今天沒有待完成工作')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '重新整理今日任務' })).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
    expect(overflow).toBeTruthy();
  });

  test('keeps actionable work visible when parent reply data fails', async ({ page }) => {
    await installTeacherMocks(page, 'feedback-error');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=teacher');
    await expect(page.locator('[data-guide="teacher-next-action"]')).toBeVisible();
    await expect(page.getByRole('button', { name: '修改評量' })).toBeVisible();
    await expect(page.getByRole('alert')).toContainText('家長回覆資料暫時無法載入');
    await expect(page.getByText('其他工作仍可繼續處理')).toBeVisible();
    await expect(page.getByText('今天的工作清單尚未完整載入')).toHaveCount(0);
  });

  test('keeps current actions visible when overdue learning data fails', async ({ page }) => {
    await installTeacherMocks(page, 'overdue-error');
    await page.setViewportSize({ width: 412, height: 915 });
    await page.goto('/pilot-mount.html?page=teacher');
    await expect(page.locator('[data-guide="teacher-next-action"]')).toBeVisible();
    await expect(page.getByRole('button', { name: '修改評量' })).toBeVisible();
    await expect(page.getByRole('alert')).toContainText('補填提醒資料暫時無法載入');
    await expect(page.getByText('其他工作仍可繼續處理')).toBeVisible();
    await expect(page.getByText('今天的工作清單尚未完整載入')).toHaveCount(0);
  });
});

async function installTeacherWorkbenchMocks(page, mode = 'normal') {
  await page.clock.setFixedTime(new Date('2026-11-24T16:00:00+08:00'));
  await installTeacherMocks(page, mode);
  await page.route('**/api/v1/me', route => route.fulfill({ json: { ...session.user, campuses: [1] } }));
  await page.route('**/api/v1/branches', route => route.fulfill({ json: { data: [{ id: 1, name: '測試分校' }] } }));
}

for (const width of [375, 1280]) {
  test(`teacher home checks today's projected lessons without creating sessions @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await installTeacherWorkbenchMocks(page, 'empty');
    const attendanceReads = [];
    const mutations = [];
    const singleDay = [];
    page.on('request', request => {
      const { pathname, searchParams } = new URL(request.url());
      if (pathname.endsWith('/me/today-attendance')) attendanceReads.push(request.method());
      if (!pathname.includes('/class-sessions')) return;
      if (request.method() !== 'GET') mutations.push(request.method());
      if (searchParams.has('start') && searchParams.get('start') === searchParams.get('end')) singleDay.push(pathname);
    });
    await page.route('**/api/v1/me/today-attendance', route => route.fulfill({ json: {
      api_kind: 'teacher_today_attendance', date: '2026-11-24', projected_count: 2, data: [],
    } }));
    await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');

    const queue = page.getByRole('region', { name: '今天要完成', exact: true });
    const review = queue.getByRole('button', { name: '核對預排', exact: true });
    await expect(review).toBeVisible();
    await expect(queue).toContainText('今天有 2 堂預排');
    await expect(queue).toContainText('2 項');
    await expect(queue.getByText('今天沒有待完成工作')).toHaveCount(0);
    await expect(queue.getByRole('button', { name: '開始點名' })).toHaveCount(0);
    await expect(page.getByText('今天的課務完成了', { exact: true })).toHaveCount(0);
    expect(await queue.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    expect(attendanceReads.length).toBeGreaterThan(0);
    expect(attendanceReads.every(method => method === 'GET')).toBe(true);
    expect(singleDay).toEqual([]);
    expect(mutations).toEqual([]);
    await review.click();
    await expect(page).toHaveURL(/app_page=attendance/);
  });
}

test('teacher opens subject statistics through the staff search used by UI smoke', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await installTeacherWorkbenchMocks(page);
  await page.route('**/api/v1/finance/subject-units/timeline?**', route => route.fulfill({
    json: { scope: { role: 'teacher', campus_ids: [1] }, teacher_contributions: [], days: [] },
  }));
  await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
  await openPageFromSidebarSearch(page, {
    role: 'teacher',
    pageKey: 'subject-units',
    readySelector: '[data-guide="subject-units-header"]',
  });
  await expect(page).toHaveURL(/app_page=subject-units/);
});

test.describe('installed teacher workbench in iPhone portrait', () => {
  test.use({ isMobile: true, hasTouch: true, deviceScaleFactor: 3 });

  for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
    test(`keeps today's clock-in status, time and recovery readable in portrait @${viewport.width}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installTeacherWorkbenchMocks(page);
      const attempts = [];
      let canRecover = false;
      await page.route('**/api/v1/teacher-attendance/today', route => {
        attempts.push(route.request().method());
        if (!canRecover) return route.fulfill({ status: 503, json: {} });
        return route.fulfill({ json: {
          status: 'normal', sign_in_dt: '2026-11-24 08:40:00', first_class_start_time: '09:00',
        } });
      });
      await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
      const card = page.getByRole('button', { name: /今日打卡狀態/ });
      await expect(card.getByText('今日打卡狀態', { exact: true })).toHaveCSS('font-size', '19px');
      await expect(card.getByText('無法確認', { exact: true })).toBeVisible();
      await expect(card.getByText('打卡狀態無法載入，請稍後重新整理。')).toHaveCSS('font-size', '17px');
      await expect(card.getByText('未簽退', { exact: true })).toHaveCount(0);

      const failedReads = attempts.length;
      expect(failedReads).toBeGreaterThan(0);
      canRecover = true;
      const retry = page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/teacher-attendance/today'));
      await page.locator('[data-guide="teacher-home-header"]').getByRole('button', { name: '重新整理', exact: true }).tap();
      expect((await retry).method()).toBe('GET');
      await expect(card.getByText('上班中', { exact: true })).toBeVisible();
      await expect(card.getByText('08:40', { exact: true })).toHaveCSS('font-size', '22px');
      await expect(card.getByText('未簽退', { exact: true })).toBeVisible();
      await expect(card.getByText('第一堂課：09:00', { exact: true })).toBeVisible();
      const box = await card.boundingBox();
      expect(box?.height).toBeGreaterThanOrEqual(44);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const { violations } = await new AxeBuilder({ page }).include('.th-clockin-card')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
      expect(attempts.length).toBeGreaterThan(failedReads);
      expect([...new Set(attempts)]).toEqual(['GET']);
      await card.tap();
      await expect(page).toHaveURL(/app_page=attendance/);
      await page.goBack();
      await expect(card.getByText('08:40', { exact: true })).toBeVisible();
    });

    test(`teacher workbench follows the large text setting and opens details in portrait @${viewport.width}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installTeacherWorkbenchMocks(page, 'long');
      await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');

      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      const primaryAction = main.locator('[data-guide="teacher-next-action"]').getByRole('button');
      await expect(primaryAction).toBeInViewport({ ratio: 1 });
      expect(await primaryAction.evaluate(button => {
        const { x, y, width, height } = button.getBoundingClientRect();
        return button.contains(document.elementFromPoint(x + width / 2, y + height / 2));
      })).toBe(true);

      const header = main.locator('[data-guide="teacher-home-header"]');
      expect(await header.evaluate(element => {
        const shell = element.closest('.main-content');
        return Math.round(element.getBoundingClientRect().left - shell.getBoundingClientRect().left + shell.scrollLeft);
      })).toBe(16);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="teacher-home-today"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
      const refresh = header.getByRole('button', { name: '重新整理', exact: true });
      const monthlySummary = page.locator('summary').filter({ hasText: '我的本月打卡紀錄' });
      const prioritySummary = page.locator('summary').filter({ hasText: '查看排序規則' });
      await expect(header.getByRole('heading', { name: '教學工作台', exact: true })).toHaveCSS('font-size', '34px');
      await expect(refresh).toBeVisible();
      await expect.poll(() => refresh.evaluate(node => {
        const { width, height } = node.getBoundingClientRect();
        return Math.min(width, height);
      })).toBeGreaterThanOrEqual(48);
      for (const summary of [monthlySummary, prioritySummary]) {
        await expect(summary).toBeVisible();
        await expect.poll(() => summary.evaluate(node => node.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
      }

      const monthlyReport = page.getByRole('heading', { name: /我的月出勤表/ });
      await monthlySummary.press('Space');
      await expect(monthlyReport).toBeVisible();
      await monthlySummary.press('Space');
      await expect(monthlyReport).toBeHidden();
      await expect(monthlySummary).toBeFocused();

      const priorityRules = page.getByRole('heading', { name: '今天的處理順序', exact: true });
      await prioritySummary.tap();
      await expect(priorityRules).toBeVisible();
      await prioritySummary.tap();
      await expect(priorityRules).toBeHidden();

      const [request] = await Promise.all([
        page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/class-sessions/projection')),
        refresh.tap(),
      ]);
      expect(request.method()).toBe('GET');
      await expect(refresh).toBeEnabled();
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    });

    test(`retries the work queue in place without losing focus @${viewport.width}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installTeacherWorkbenchMocks(page);
      let unavailable = true;
      const retryMethods = [];
      await page.route(/\/api\/v1\/(class-sessions|me\/today-attendance)/, route => {
        if (unavailable) return route.fulfill({ status: 503, json: { message: '合成課表暫時無法載入' } });
        retryMethods.push(route.request().method());
        return route.fallback();
      });
      await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');

      const queue = page.getByRole('region', { name: '今天要完成', exact: true });
      const notice = queue.getByRole('alert').filter({ hasText: '今天的工作清單尚未完整載入' });
      const retry = notice.getByRole('button', { name: '重新整理', exact: true });
      await expect(notice.getByText(/點名或評量/)).toHaveCSS('font-size', '19px');
      await expect.poll(() => retry.evaluate(node => node.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
      await expect(queue.getByText('今天沒有待完成工作')).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);

      unavailable = false;
      await retry.tap();
      await expect(notice).toBeHidden();
      await expect(queue.getByRole('button', { name: '修改評量', exact: true })).toBeVisible();
      await expect(queue.getByRole('heading', { name: '今天要完成', exact: true })).toBeFocused();
      expect(retryMethods.length).toBeGreaterThan(0);
      expect(retryMethods.every(method => method === 'GET')).toBe(true);
    });

    test(`keeps long task details and the attendance action usable in portrait @${viewport.width}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installTeacherWorkbenchMocks(page, 'long');
      await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');

      const priority = page.getByRole('article', { name: '評量需要修改', exact: true });
      const details = priority.getByText(/測試學生超長姓名用於驗證課表操作區折行與可達性/);
      const attendanceTask = page.locator('[data-guide="teacher-secondary-actions"]').getByRole('article').filter({ hasText: '測試學生乙' });
      const attendance = attendanceTask.getByRole('button', { name: '開始點名', exact: true });
      await expect(details).toHaveCSS('font-size', '17px');
      await expect(priority.getByRole('button', { name: '修改評量', exact: true })).toHaveAttribute('data-variant', 'default');
      await expect(attendance).toHaveAttribute('data-variant', 'ghost');
      await expect.poll(() => attendance.evaluate(node => node.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);

      await attendance.tap();
      await expect(page).toHaveURL(/app_page=attendance/);
      await expect(page.getByRole('heading', { name: '出缺勤管理', exact: true })).toBeVisible();
      await page.goBack();
      await expect(priority.getByRole('button', { name: '修改評量', exact: true })).toBeVisible();
    });

    test(`keeps weekly lesson details and actions readable in portrait @${viewport.width}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installTeacherWorkbenchMocks(page, 'long-weekly');
      await page.route('**/api/v1/branches', route => route.fulfill({
        json: [{ id: 1, name: '測試分校', code: 'test' }],
      }));
      const lookups = [];
      await page.route('**/active-for-session?**', route => {
        lookups.push(new URL(route.request().url()).searchParams.get('class_session_id'));
        if (lookups.length === 1) return route.fulfill({ status: 503, json: {} });
        return route.fulfill({ json: { discrepancy: { id: 54, status: 'pending', notes: '合成課表回報' } } });
      });
      await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');

      const schedule = page.getByRole('region', { name: /本週課表/ });
      const name = '測試學生超長姓名用於驗證課表操作區折行與可達性';
      const lesson = schedule.locator('.th-event').filter({ hasText: name });
      const details = lesson.getByRole('button', { name: new RegExp(`查看課程詳情.*${name}.*英文進階閱讀與寫作`) });
      const student = details.getByText(name, { exact: true });
      const report = lesson.getByRole('button', { name: '回報課表有誤', exact: true });
      const submittedLesson = schedule.locator('.th-event').filter({ hasText: '測試學生乙' });
      await expect(submittedLesson.getByText('已送出待審', { exact: true })).toBeVisible();
      const viewAssessment = submittedLesson.getByRole('button', { name: /^查看評量.*等待主任核准/ });
      await expect(viewAssessment).toHaveText('查看評量', { timeout: 3000 });
      await expect(student).toHaveCSS('font-size', '19px');
      await expect(student).toHaveCSS('white-space', 'normal');
      await expect(lesson.getByText('英文進階閱讀與寫作', { exact: true })).toBeVisible();
      await expect(details.getByText('測試', { exact: true })).toBeVisible();
      await expect(lesson.getByText('需修改', { exact: true })).toBeVisible();
      expect(await student.evaluate(node => node.getBoundingClientRect().height / parseFloat(getComputedStyle(node).lineHeight))).toBeGreaterThan(1);
      for (const control of [details, report, viewAssessment, lesson.getByRole('button', { name: '開啟需修改的評量' }),
        schedule.getByRole('button', { name: '下一週', exact: true })]) {
        const box = await control.boundingBox();
        expect(box?.width).toBeGreaterThanOrEqual(44);
        expect(box?.height).toBeGreaterThanOrEqual(44);
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="teacher-home-week"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);

      await report.tap();
      await expect(lesson.getByRole('alert')).toContainText('無法查詢此堂回報');
      await lesson.getByRole('button', { name: '重試查詢回報', exact: true }).tap();
      const dialog = page.getByRole('dialog', { name: '已回報出入' });
      await expect(dialog).toContainText('合成課表回報');
      await dialog.getByRole('button', { name: '我知道了' }).tap();
      await expect(lesson.getByRole('button', { name: '查看課表回報', exact: true })).toBeFocused();
      expect(lookups).toEqual(['101', '101']);

      await details.tap();
      await expect(page).toHaveURL(/app_page=learning/);
      await page.goBack();
      await expect(details).toBeVisible();
    });

    test(`keeps today's work available when the next week needs retry @${viewport.width}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installTeacherWorkbenchMocks(page);
      let nextWeekUnavailable = true;
      const requests = [];
      await page.route('**/api/v1/class-sessions/projection?**', route => {
        const request = route.request();
        const params = new URL(request.url()).searchParams;
        if (params.get('start') !== '2026-11-30') return route.fallback();
        requests.push([request.method(), ...params.entries()]);
        if (nextWeekUnavailable) return route.fulfill({ status: 503, json: { message: '合成下週課表載入失敗' } });
        return route.fulfill({ json: { api_kind: 'projection', completeness: 'full', data: [{
          id: 770, class_session_id: 770, student_id: 771, student_class_id: 772, branch_id: 1,
          session_date: '2026-12-01', start_time: '14:00', end_time: '15:00', student_name: '下週合成學生',
          subject_name: '數學', status: 'scheduled', learning_record_status: 'missing',
        }], by_class: {} } });
      });
      await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');

      const today = page.getByRole('region', { name: '今天要完成', exact: true });
      const assessment = today.getByRole('article').filter({ hasText: '測試學生乙' }).getByRole('button', { name: '填寫評量', exact: true });
      const schedule = page.locator('[data-guide="teacher-home-week"]');
      const scheduleHeading = schedule.getByRole('heading', { name: /本週課表/ });
      const retry = schedule.getByRole('button', { name: '重試', exact: true });
      await expect(assessment).toBeVisible();
      await schedule.getByRole('button', { name: '下一週', exact: true }).tap();
      await expect(retry).toBeVisible();
      await expect(assessment).toBeVisible();
      await expect(schedule.getByText('無排課', { exact: true })).toHaveCount(0);
      await expect(schedule.getByText(/仍顯示.*上次成功載入/)).toHaveCount(0);
      await expect.poll(() => retry.evaluate(node => node.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);

      await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
      await expect(retry).toBeVisible();
      nextWeekUnavailable = false;
      await retry.tap();
      await expect(retry).toBeHidden();
      await expect(scheduleHeading).toBeFocused();
      await schedule.locator('summary').filter({ hasText: '12/1' }).tap();
      const nextLesson = schedule.getByRole('button', { name: /查看課程詳情.*下週合成學生.*數學/ });
      await expect(nextLesson).toBeVisible();
      await expect(assessment).toBeVisible();

      nextWeekUnavailable = true;
      await page.locator('[data-guide="teacher-home-header"]').getByRole('button', { name: '重新整理', exact: true }).tap();
      await expect(schedule.getByText(/仍顯示這週上次成功載入/)).toBeVisible();
      await expect(nextLesson).toBeVisible();
      await expect(assessment).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      expect(requests).toEqual(Array(3).fill(['GET', ['start', '2026-11-30'], ['end', '2026-12-06']]));
    });
  }
});

test('614 teacher opens the selected missing assessment on first entry and can return to the list', async ({ page }) => {
  await installTeacherWorkbenchMocks(page);
  await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
  const fill = page.getByRole('button', { name: '填寫評量', exact: true }).first();
  await fill.click();
  await expect(page).toHaveURL(/app_page=learning/);
  const form = page.locator('.lr-modal--learning-form');
  await expect(form.getByRole('heading', { name: '新增學習評量' })).toBeVisible();
  await expect(form.locator('.lr-readonly-field').filter({ hasText: '英文' })).toBeVisible();
  await form.getByRole('button', { name: '關閉評量', exact: true }).click();
  await expect(form).toBeHidden();
  await page.goBack();
  await expect(fill).toBeVisible();
  await page.getByRole('button', { name: /課表與評量/ }).first().click();
  await expect(page.getByRole('heading', { name: '評量待辦' })).toBeVisible();
  await expect(form).toHaveCount(0);
});

for (const status of ['attended', 'cancelled', 'absent', 'already-assessed', 'assessment-inaccessible']) {
  test(`614 overdue task opens its own week and respects current session status: ${status}`, async ({ page }) => {
    await installTeacherWorkbenchMocks(page);
    const date = '2026-11-20';
    const hasAssessment = ['already-assessed', 'assessment-inaccessible'].includes(status);
    if (hasAssessment) {
      await page.route('**/api/v1/learning-records?**', route => {
        const params = new URL(route.request().url()).searchParams;
        const exact = params.get('for_conflict_lookup') === '1' && params.get('class_session_id') === '901';
        if (exact && status === 'assessment-inaccessible') return route.fulfill({ status: 403, json: {} });
        const record = { id: 309, ClassSessionID: 901, StudentClassID: 201, TeacherID: 9001,
          student_id: 401, SessionDate: date, Subject: '物理', Status: 'changes_requested', Progress: '已填的物理進度' };
        return route.fulfill({ json: { data: exact ? [record] : [], current_page: 1, last_page: 1 } });
      });
    }
    let checkedSession = false;
    await page.route('**/api/v1/class-sessions?**', async route => {
      const params = new URL(route.request().url()).searchParams;
      const isTaskList = params.get('end') === '2026-11-23';
      const isTarget = params.get('start') === date && params.get('end') === date;
      if (!isTaskList && !isTarget) return route.fallback();
      if (isTarget) checkedSession = true;
      await route.fulfill({ json: { data: [{
        id: 901, student_id: 401, student_class_id: 201, branch_id: 1,
        session_date: date, start_time: '09:00', end_time: '10:00',
        student_name: '測試學生', subject_name: '物理',
        status: isTaskList || hasAssessment ? 'attended' : status,
        learning_record_status: isTarget && hasAssessment ? 'changes_requested' : 'missing',
        learning_record_id: isTarget && hasAssessment ? 309 : null,
      }], last_page: 1 } });
    });
    await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
    const task = page.locator('.th-work-task, .th-next-action').filter({ hasText: '補填過期評量' });
    const absentDialog = status === 'absent' ? page.waitForEvent('dialog').then(async dialog => {
      const message = dialog.message();
      await dialog.dismiss();
      return message;
    }) : null;
    await task.getByRole('button', { name: '填寫評量' }).click();
    await expect.poll(() => checkedSession).toBe(true);
    await expect(page.locator('.ts-week-label')).toHaveText('11/16 — 11/22');
    const form = page.locator('.lr-modal--learning-form');
    if (status === 'already-assessed') {
      await expect(form.getByPlaceholder('紀錄本次上課內容...')).toHaveValue('已填的物理進度');
    } else if (status === 'assessment-inaccessible') {
      await expect(page.getByRole('alert').filter({ hasText: '無法開啟所選評量' })).toBeVisible();
      await expect(form).toHaveCount(0);
    } else if (status === 'absent' || status === 'cancelled') {
      if (absentDialog) expect(await absentDialog).toContain('缺席');
      await expect(form).toHaveCount(0);
    } else {
      await expect(form.locator('.lr-readonly-field').filter({ hasText: date })).toBeVisible();
      await expect(form.locator('.lr-readonly-field').filter({ hasText: '物理' })).toBeVisible();
    }
  });
}

test('614 delayed course loading keeps the submitted assessment on the later selected lesson', async ({ page }) => {
  await installTeacherWorkbenchMocks(page);
  let release;
  const coursesReady = new Promise(resolve => { release = resolve; });
  await page.route('**/api/v1/student-classes?**', async route => {
    await coursesReady;
    await route.fulfill({ json: { data: [{ ID: 201, StudentID: 401, Subject: '數學', student_name: '測試學生' }] } });
  });
  const lesson = { student_id: 401, student_class_id: 201, teacher_id: 9001, branch_id: 1,
    session_date: '2026-11-24', student_name: '測試學生', subject_name: '數學', status: 'attended' };
  await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: { data: [
    { ...lesson, id: 101, start_time: '09:00', end_time: '10:00', learning_record_status: 'approved' },
    { ...lesson, id: 102, start_time: '14:00', end_time: '15:00', learning_record_status: 'missing' },
  ] } }));
  await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
  await page.getByRole('button', { name: '填寫評量', exact: true }).first().click();
  const form = page.locator('.lr-modal--learning-form');
  await expect(form).toBeVisible();
  const hydrated = page.waitForResponse(r => new URL(r.url()).searchParams.get('student_class_ids') === '201'
    && new URL(r.url()).pathname.endsWith('/class-sessions'));
  release();
  await (await hydrated).finished();
  await form.getByPlaceholder('紀錄本次上課內容...').fill('合成進度');
  const submission = page.waitForRequest(r => r.method() === 'POST' && new URL(r.url()).pathname.endsWith('/learning-records'));
  await form.locator('button[type=submit]').click();
  const body = (await submission).postDataJSON();
  expect(Number(body.ClassSessionID)).toBe(102);
  expect(body.StartTime).toMatch(/^14:00/);
});

test('614 an existing assessment outside page one opens by its exact record and session', async ({ page }) => {
  await installTeacherWorkbenchMocks(page);
  const existing = { id: 301, ClassSessionID: 101, StudentClassID: 201, TeacherID: 9001, student_id: 401,
    SessionDate: '2026-11-24', StartTime: '09:00', EndTime: '10:00', Subject: '數學', Status: 'changes_requested', Progress: '原本的進度' };
  await page.route('**/api/v1/learning-records?**', route => {
    const params = new URL(route.request().url()).searchParams;
    const matches = params.get('for_conflict_lookup') === '1' && params.get('class_session_id') === '101';
    return route.fulfill({ json: { data: matches ? [existing] : [], current_page: 1, last_page: 1 } });
  });
  await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
  await page.getByRole('button', { name: '修改評量', exact: true }).first().click();
  const form = page.locator('.lr-modal--learning-form');
  await expect(form.getByRole('heading', { name: '編輯評量' })).toBeVisible();
  await expect(form.getByPlaceholder('紀錄本次上課內容...')).toHaveValue('原本的進度');
});

test('614 switching campuses invalidates an outstanding exact assessment lookup', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await installTeacherWorkbenchMocks(page);
  await page.route('**/api/v1/me', route => route.fulfill({ json: { ...session.user, campuses: [1, 2], branch_ids: [1, 2] } }));
  await page.route('**/api/v1/branches', route => route.fulfill({ json: [{ id: 1, name: '甲校' }, { id: 2, name: '乙校' }] }));
  let releaseLookup;
  const gate = new Promise(resolve => { releaseLookup = resolve; });
  const isLookup = req => new URL(req.url()).searchParams.has('for_conflict_lookup');
  await page.route('**/api/v1/learning-records?**', async route => {
    const lookup = isLookup(route.request());
    if (lookup) await gate;
    const data = lookup ? [{ id: 301, ClassSessionID: 101, StudentClassID: 201, TeacherID: 9001,
      student_id: 401, SessionDate: '2026-11-24', Status: 'changes_requested', Progress: '甲校原評量' }] : [];
    await route.fulfill({ json: { data, current_page: 1, last_page: 1 } });
  });
  await page.goto('/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1');
  const lookupStarted = page.waitForRequest(isLookup);
  await page.getByRole('button', { name: '修改評量', exact: true }).first().click();
  const lookup = await lookupStarted;
  const settled = Promise.race([
    page.waitForEvent('requestfinished', req => req === lookup),
    page.waitForEvent('requestfailed', req => req === lookup),
  ]);
  await page.locator('#sidebar-branch-select').selectOption('2');
  releaseLookup();
  await settled;
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await expect(page.locator('#sidebar-branch-select')).toHaveValue('2');
  await expect(page.locator('.lr-modal--learning-form')).toHaveCount(0);
  await expect(page.getByRole('alert').filter({ hasText: '無法開啟所選評量' })).toHaveCount(0);
});
