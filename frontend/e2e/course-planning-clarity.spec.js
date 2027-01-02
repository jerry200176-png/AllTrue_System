import { once } from 'node:events';
import { createServer } from 'node:http';
import { expect, test } from '@playwright/test';
import { installLocalClassSessionReads } from './fixtures/classSessionReadResponder.js';
import {
  expectAmendedCoursePlanning, installCoursePlanningRead, readCoursePlanningWindow, SESSION_DATES_PATH,
} from './fixtures/coursePlanningDetails.js';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { installReadOnlyAppGuard, isKnownStatefulRead, KNOWN_POST_READ_PATHS } from './fixtures/readOnlyAppGuard.js';

const course = {
  id: 9009, student_id: 9002, student_name: '合成堂數課程學生', teacher_id: 9003, teacher_name: '合成老師',
  branch_id: 1, subject: '數學', subject_name: '數學', class_type: 'one_on_two', Stop: 1, status: 'inactive',
  closed_reason: 'contract_amended', history_reason: null, is_active_course: false, ScheduleMode: 'count',
  payment_type: 'session', payment_status: 'paid', sessions_purchased: 4, sessions_used: 2, remaining_sessions: 2,
  start_time: '17:00', end_time: '19:00', duration_hours: 2, start_date: '2026-08-05', first_class_date: '2026-08-05',
  days_of_week: [3],
};
const sessions = ['2026-08-05', '2026-08-12'].map((session_date, index) => ({
  id: 9100 + index, student_class_id: course.id, student_id: course.student_id, teacher_id: course.teacher_id,
  session_date, start_time: '17:00', end_time: '19:00', status: 'attended',
}));

test.use({ serviceWorkers: 'block' });

test.describe('6686: single-lesson cancellation on a phone', () => {
  test.use({ viewport: { width: 390, height: 844 }, timezoneId: 'Asia/Taipei', isMobile: true, hasTouch: true });

  for (const [entry, action] of [
    ['calendar', 'confirm'], ['course', 'confirm'], ['calendar', 'refusal'],
    ['calendar', 'teacher'], ['calendar', 'exit preview'], ['course', 'exit preview'],
    ['calendar', 'reschedule later'], ['course', 'reschedule later'],
  ]) {
    test(`${entry} — ${action}`, async ({ page, context, baseURL }, info) => {
      test.setTimeout(90_000); // Two complete mobile views and a cold build on shared CI.
      const teacher = action === 'teacher';
      const origin = new URL(baseURL).origin;
      expect(new URL(origin).hostname).toBe('127.0.0.1');
      await page.clock.setFixedTime(new Date('2030-01-07T09:00:00+08:00'));
      const active = { ...course, Stop: 0, status: 'active', is_active_course: true, closed_reason: null,
        start_date: '2029-12-26', first_class_date: '2029-12-26', payment_status: 'unpaid', charge: 6400,
        rate_unit: 'session', rate_per_30min: 1600 };
      if (teacher) active.teacher_id = 9001;
      const lessons = sessions.map((row, i) => ({ ...row, teacher_id: active.teacher_id, branch_id: 1, student_name: active.student_name,
        session_date: i ? '2030-01-16' : '2030-01-09', status: 'scheduled' }));
      const target = lessons[0]; // The selected lesson, not the contract's last reservation.
      const path = `/api/v1/student-classes/${active.id}/contract-amendment/lesson`;
      const refusal = '這堂課已有出席、課程紀錄或扣堂，無法直接減堂。';
      const preview = {
        student_class_id: active.id, student_id: active.student_id, original_session_count: 4, new_session_count: 3,
        completed_sessions: 2, original_remaining_sessions: 2, new_remaining_sessions: 1, forfeited_sessions: 1,
        original_charge: 6400, new_charge: 4800, financial_mutation: 'charge', executable: true, preview_token: 'local-lesson-preview',
        affected_future_scheduled_count: 1, affected_future_scheduled: [{ session_id: target.id, date: target.session_date,
          start_time: target.start_time, end_time: target.end_time }], affected_future_schedules_count: 0, affected_future_schedules: [],
      };
      const writes = [];
      await context.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort('blockedbyclient');
        const p = url.pathname;
        if (!p.startsWith('/api/v1/')) return route.continue();
        const reply = json => route.fulfill({ json });
        if (request.method() === 'POST' && p === SESSION_DATES_PATH) return reply({ [active.id]: { materialized: lessons, projected: [] } });
        if (request.method() === 'POST' && p === '/api/v1/adoption/events') return route.fulfill({ status: 204, body: '' });
        if (!['GET', 'HEAD'].includes(request.method())) {
          writes.push([request.method(), p, request.postDataJSON()]);
          if (p === '/api/v1/class-sessions/' + target.id) return reply({ session: { ...target, status: 'cancelled' } });
          if (p === path + '/preview') return action === 'refusal' ? route.fulfill({ status: 422, json: { message: refusal } }) : reply(preview);
          if (p !== path) return route.abort('blockedbyclient');
          target.status = 'cancelled';
          Object.assign(active, { sessions_purchased: 3, remaining_sessions: 1, charge: 4800 });
          return reply({ message: '已取消選取的課程，合約改為 3 堂、剩餘 1 堂。', preview,
            cancelled_session_ids: [target.id], cancelled_schedule_ids: [], financial_mutation: 'charge',
            after: { ID: active.id, SessionCount: 3, Charge: 4800, UsedSessions: 2, RemainingSessions: 1 } });
        }
        if (p === '/api/v1/me') return reply({ id: 9001, role: teacher ? 'teacher' : 'director',
          name: teacher ? active.teacher_name : '合成主任', campuses: [1], must_change_password: false });
        if (p === '/api/v1/campuses' || p === '/api/v1/branches') return reply([{ id: 1, name: '合成分校' }]);
        if (p === '/api/v1/class-sessions/projection') return reply({ api_kind: 'projection', completeness: 'full',
          data: lessons, by_class: { [active.id]: lessons } });
        const data = p === '/api/v1/student-classes' ? [active] : p === '/api/v1/class-sessions' ? lessons
          : p === '/api/v1/teachers' ? [{ id: active.teacher_id, username: active.teacher_name, name: active.teacher_name, branch_ids: [1] }]
          : p === '/api/v1/students' ? [{ id: active.student_id, name: active.student_name }] : [];
        return reply({ data, total: data.length, current_page: 1, last_page: 1 });
      });
      if (entry === 'calendar') {
        await page.goto('/pilot-mount.html?page=calendar&role=' + (teacher ? 'teacher' : 'director'));
        if (!teacher) await page.getByRole('button', { name: '週檢視', exact: true }).click();
        await page.getByRole('button', { name: /2030-01-09 17:00.*合成堂數課程學生/ }).click();
      } else {
        await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=${active.student_id}&course_id=${active.id}`);
        await dismissOverlays(page);
        const manager = page.getByTestId('course-manager');
        await manager.getByRole('tab', { name: '堂次', exact: true }).click();
        await manager.getByTestId('course-manager-view-list').click();
        await manager.locator('.cmw__session-row').filter({ hasText: '01/09' }).click();
      }
      const editor = page.locator('.session-edit-modal');
      await expect(editor).toContainText(target.session_date);
      if (teacher) {
        await expect(page.getByRole('dialog', { name: '單堂詳細資訊' })).toBeVisible();
        await expect(page.getByRole('button', { name: /取消本堂|之後再排|少算一堂/ })).toHaveCount(0);
        await page.screenshot({ path: info.outputPath('teacher.png'), animations: 'disabled' });
        expect(writes).toEqual([]);
        return;
      }
      await editor.getByRole('button', { name: /取消本堂|取消堂次/ }).click();
      await expect(page.getByRole('button', { name: '之後再排', exact: true })).toHaveCount(0);
      await expect(page.getByTestId('cancel-defer-note')).toBeVisible();
      const ordinaryCancel = page.getByRole('button', { name: '確定取消本堂', exact: true });
      const reduce = page.getByRole('button', { name: '不上了，少算一堂', exact: true });
      for (const choice of [ordinaryCancel, reduce]) {
        await expect(choice).toBeVisible();
        await expect(choice).toBeEnabled();
      }
      await reduce.evaluate(el => el.scrollIntoView({ block: 'center' }));
      await page.screenshot({ path: info.outputPath(entry + '-choices.png'), animations: 'disabled' });
      expect(writes).toEqual([]);
      if (action === 'reschedule later') {
        await ordinaryCancel.click();
        await expect(editor).toBeHidden();
        expect(writes).toEqual([['PATCH', '/api/v1/class-sessions/' + target.id, expect.objectContaining({
          status: 'cancelled', expected: { student_class_id: active.id, session_date: target.session_date,
            start_time: target.start_time, end_time: target.end_time, status: 'scheduled' },
        })]]);
        return;
      }
      await reduce.click();
      const confirm = page.getByRole('button', { name: '確認少算一堂', exact: true });
      const request = ['POST', path + '/preview', { class_session_id: target.id }];
      if (action === 'refusal') {
        const reason = page.getByText(refusal, { exact: true });
        await expect(reason).toBeVisible();
        await reason.evaluate(el => el.scrollIntoView({ block: 'center' }));
        await page.screenshot({ path: info.outputPath(entry + '-refusal.png'), animations: 'disabled' });
        await expect(confirm).toHaveCount(0);
        expect(writes).toEqual([request]);
        return;
      }
      const summary = page.getByTestId('lesson-reduction-preview');
      await expect(summary).toContainText(/4\s*堂?[\s\S]*3\s*堂/);
      await expect(summary).toContainText(/6,?400[\s\S]*4,?800/);
      expect(writes).toEqual([request]);
      await confirm.evaluate(el => el.scrollIntoView({ block: 'center' }));
      await page.screenshot({ path: info.outputPath(entry + '-preview.png'), animations: 'disabled' });
      if (action === 'exit preview') {
        if (entry === 'course') {
          await editor.getByRole('button', { name: '返回選擇' }).click();
          await editor.getByRole('button', { name: '不取消' }).click();
        }
        await editor.getByRole('button', { name: '關閉', exact: true }).click();
        await expect(editor).toBeHidden();
        expect(writes).toEqual([request]);
        return;
      }
      await confirm.dblclick();
      await expect(editor).toBeHidden();
      expect(writes).toEqual([request, ['POST', path, { class_session_id: target.id,
        preview_token: preview.preview_token, reason: expect.stringMatching(/\S/) }]]);
    });
  }
});

for (const { width, joining } of [...[375, 1280].map(width => ({ width })), { width: 390, joining: true }]) {
  test(`manual package calendar ${joining ? 'joins a full group' : 'checks an alternating draft and commits it once'} @${width}`, async ({ page, context, baseURL }) => {
    const origin = new URL(baseURL).origin;
    expect(new URL(origin).hostname).toBe('127.0.0.1');
    const member = { ...course, subject: '英文', PackageID: 7001, scheduling_policy: 'manual_occurrence', days_of_week: [],
      status: 'active', Stop: 0, closed_reason: null, is_active_course: true, sessions_purchased: 8, sessions_used: 0, remaining_sessions: 8 };
    const plan = { id: 7001, name: '英國文八堂', class_type: 'one_on_one', remaining_sessions: 8, future_planned_sessions: 0,
      manual_batch_limit: 52, manual_available_sessions: 8, members: ['英文', '國文'].map((subject, i) => ({ student_class_id: member.id + i, subject, teacher_id: 21 + i,
        teacher_name: ['老師甲', '老師乙'][i], start_date: '2026-08-01', start_time: '17:00', scheduling_policy: 'manual_occurrence' })) };
    if (joining) Object.assign(plan, { class_type: 'one_on_two', future_planned_sessions: 8, manual_available_sessions: 0,
      manual_group_slots: [{ session_id: 152, student_class_id: 9010, date: '2026-08-25', start_time: '18:15' }] });
    const writes = [];
    const checks = [];
    await page.setViewportSize({ width, height: 844 });
    await page.clock.install({ time: new Date('2026-08-20T20:00:00+08:00') });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await context.route(url => url.origin !== origin, route => route.abort('blockedbyclient'));
    await installLocalClassSessionReads(context, origin);
    await context.route(url => url.origin === origin && url.pathname.startsWith('/api/v1/') && !isKnownStatefulRead(origin, 'GET', url), route => {
      const req = route.request();
      const { pathname } = new URL(req.url());
      if (req.method() !== 'GET') {
        if (pathname.endsWith('/manual-sessions/check')) return route.fulfill({ json: { can_add: true } });
        if (pathname.endsWith('/7001/manual-sessions/batch-check')) {
          const dates = req.postDataJSON().sessions;
          checks.push(dates);
          if (dates[3]?.student_class_id === 9010) return route.fulfill({ json: { can_book: false,
            conflicts: [{ index: 3, date: dates[3].date, code: 'cross_campus', message: '老師同時在其他分校上課。' }] } });
          return route.fulfill({ json: { can_book: true, slot_count: dates.length, preview_digest: 'a'.repeat(64),
            teacher_ids: { 9009: 21, 9010: 22 }, available_sessions: joining ? 0 : 8 - dates.length, end_times: dates.map(() => '19:00') } });
        }
        writes.push([pathname, req.postDataJSON()]);
        return route.fulfill({ status: 201, json: { can_book: true, created_count: joining ? 1 : 8, replayed: false } });
      }
      if (pathname === '/api/v1/me') return route.fulfill({ json: { id: 9001, role: 'director', name: 'Director', campuses: [1] } });
      if (pathname.endsWith('/branches') || pathname.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
      if (pathname.endsWith('/course-packages/7001')) return route.fulfill({ json: plan });
      const data = pathname.endsWith('/student-classes') ? [member] : [];
      return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
    await installCoursePlanningRead(page, origin, {
      branchId: 1, courseId: member.id, readWindow: () => ({ materialized: [], projected: [] }),
    });
    await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=${member.student_id}&course_id=${member.id}`);
    await dismissOverlays(page);
    const manager = page.getByTestId('course-manager');
    await manager.getByRole('tab', { name: '堂次', exact: true }).click();
    await manager.getByTestId('course-manager-schedule-cta').click();
    await page.getByRole('button', { name: '批次排課', exact: true }).click();
    const dialog = page.getByTestId('package-batch-dialog');
    if (joining) {
      await dialog.getByLabel('加入已排時段').selectOption({ label: '2026-08-25 18:15' });
      await expect(dialog.getByText(/確認後剩 0 堂/)).toBeVisible();
      expect(checks).toEqual([[{ date: '2026-08-25', start_time: '18:15', student_class_id: 9009, join_session_id: 152 }]]);
      await dialog.getByRole('button', { name: '確認排入 1 堂' }).click();
      await expect(dialog).toHaveCount(0);
      expect(writes).toEqual([['/api/v1/course-packages/7001/manual-sessions/batch', { sessions: checks[0], preview_digest: 'a'.repeat(64) }]]);
      return;
    }
    await dialog.getByLabel('首堂日期').fill('2026-08-21');
    await dialog.getByRole('button', { name: '排草稿' }).click();
    const save = dialog.getByRole('button', { name: '確認排入 8 堂' });
    const issue = dialog.getByRole('button', { name: /09\/11 老師跨校衝堂 · 查看/ });
    await expect(issue).toBeInViewport();
    await expect(save).toBeDisabled();
    expect(checks[0].map(s => s.student_class_id)).toEqual([9009, 9010, 9009, 9010, 9009, 9010, 9009, 9010]);
    await issue.click();
    await expect(dialog.getByText('老師同時在其他分校上課。', { exact: true })).toBeInViewport();
    await dialog.getByLabel('2026-09-11 科目').selectOption('0');
    await expect(save).toBeEnabled();
    await dialog.getByLabel('堂數', { exact: true }).fill('99');
    await expect(dialog.getByRole('button', { name: '排草稿' })).toBeDisabled();
    expect(writes).toEqual([]);
    expect(await dialog.evaluate(el => Array.from(el.querySelectorAll('form > div')).every(node => node.scrollWidth <= node.clientWidth + 1))).toBe(true);
    await save.click();
    await expect(dialog).toHaveCount(0);
    expect(writes).toEqual([['/api/v1/course-packages/7001/manual-sessions/batch', { sessions: checks.at(-1), preview_digest: 'a'.repeat(64) }]]);
  });
}

for (const width of [390, 1440]) {
  test(`amended course shows two unarranged sessions @${width}`, async ({ page, context, baseURL }) => {
    const origin = new URL(baseURL).origin;
    expect(new URL(origin).hostname).toBe('127.0.0.1');
    await page.setViewportSize({ width, height: 900 });
    const blocked = await installReadOnlyAppGuard(context, origin);
    await context.route((url) => url.origin !== origin, (route) => route.abort('blockedbyclient'));
    await installLocalClassSessionReads(context, origin);
    await context.route((url) => url.origin === origin && url.pathname.startsWith('/api/v1/')
        && !isKnownStatefulRead(origin, 'GET', url), async (route) => {
      const request = route.request();
      if (request.method() !== 'GET') return route.fallback();
      const url = new URL(request.url());
      const data = url.pathname === '/api/v1/student-classes' && url.searchParams.get('branch_id') === '1' ? [course] : [];
      await route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
    const { served, limits } = await installCoursePlanningRead(page, origin, {
      branchId: 1, courseId: course.id, readWindow: () => ({ materialized: sessions, projected: [] }),
    });

    await page.goto('/pilot-mount.html?page=course&mode=normal');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    const group = page.locator('.student-group-card').filter({ hasText: course.student_name });
    const toggle = group.locator('.student-group-toggle');
    if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click();
    const row = group.locator(`.course-row[data-contract-id="${course.id}"]`);
    await expect(row).toBeVisible();
    await expectAmendedCoursePlanning(page, group, row, { mobile: width < 640 });

    expect(served).toContain(2);
    expect(limits).toEqual([]);
    expect(blocked).toEqual([]);
  });
}

test('blocked backfill opens the cancelled lesson recovery dialog on a phone', async ({ page, context, baseURL }) => {
  const origin = new URL(baseURL).origin;
  expect(new URL(origin).hostname).toBe('127.0.0.1');
  const monthly = { ...course, status: 'active', Stop: 0, closed_reason: null,
    is_active_course: true, ScheduleMode: 'date', payment_type: 'monthly', end_date: '2026-08-31' };
  const path = `/api/v1/student-classes/${course.id}/add-session`;
  const cancelled = { ...sessions[0], status: 'cancelled' };
  const writes = [];
  await page.setViewportSize({ width: 390, height: 844 });
  await page.clock.install({ time: new Date('2026-08-20T20:00:00+08:00') });
  await context.route((url) => url.origin !== origin, route => route.abort('blockedbyclient'));
  await installLocalClassSessionReads(context, origin);
  await context.route((url) => url.origin === origin && url.pathname.startsWith('/api/v1/')
      && !isKnownStatefulRead(origin, 'GET', url), route => {
    const { pathname } = new URL(route.request().url());
    if (route.request().method() === 'POST') {
      if (pathname === path + '/check') return route.fulfill({ json: {
        can_add: false, conflict_type: 'original_session', error_code: 'USE_ORIGINAL_SESSION', conflict_session_id: cancelled.id,
        message: '這堂課已取消，可復原。', suggested_actions: ['查看本課程堂次'],
      } });
      if (pathname.endsWith('/manual-sessions/check')) return route.fulfill({ json: { can_add: true } });
      writes.push(pathname);
      return route.abort('blockedbyclient');
    }
    if (route.request().method() !== 'GET') return route.abort('blockedbyclient');
    if (pathname === `/api/v1/class-sessions/${cancelled.id}/recovery`) {
      return route.fulfill({ json: { available: true, previous_status: 'scheduled', audit_id: 9 } });
    }
    if (pathname === '/api/v1/me') return route.fulfill({ json: {
      id: 9001, role: 'director', name: 'Synthetic Director', campuses: [1], must_change_password: false,
    } });
    if (pathname === '/api/v1/campuses' || pathname === '/api/v1/branches') {
      return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
    }
    const data = pathname === '/api/v1/student-classes' ? [monthly] : [];
    return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
  });
  await installCoursePlanningRead(page, origin, {
    branchId: 1, courseId: course.id, readWindow: () => ({ materialized: [cancelled], projected: [] }),
  });
  await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=${course.student_id}&course_id=${course.id}`);
  await dismissOverlays(page);
  const manager = page.getByTestId('course-manager');
  await manager.getByRole('tab', { name: '堂次', exact: true }).click();
  await manager.getByTestId('course-manager-schedule-cta').click();
  await page.getByTestId('manual-session-backfill').click();
  const modal = page.getByRole('dialog', { name: '補登' });
  await expect(modal.getByRole('button', { name: '確認送出' })).toBeDisabled();
  await expect(modal.getByText('這堂課已取消，可復原。')).toBeVisible();
  await expect(modal.getByText('查看本課程堂次')).toHaveCount(0);
  await expect(modal.getByRole('button', { name: '重新檢查' })).toHaveCount(0);
  await modal.getByRole('button', { name: '查看原堂次' }).click();
  await manager.getByTestId('drawer-restore-cancelled').click();
  await expect(page.getByLabel('復原原因')).toBeVisible();
  expect(writes).toEqual([]);
});

test('moving a one-hour lesson keeps its own duration on a two-hour contract', async ({ page, context, baseURL }) => {
  await editOneHourLesson(page, context, baseURL, false);
});

test('correct an ended substitute when the teacher lookup is offline @375', async ({ page, context, baseURL }) => {
  await editOneHourLesson(page, context, baseURL, true);
});

test('#6783: a shared lesson conflict opens the exact other subject at 375px without resubmitting', async ({ page, context, baseURL }, info) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await editOneHourLesson(page, context, baseURL, false, info);
});

async function editOneHourLesson(page, context, baseURL, correction, conflict = null) {
  page.setDefaultTimeout(10_000);
  const origin = new URL(baseURL).origin;
  expect(new URL(origin).hostname).toBe('127.0.0.1');
  const activeCourse = { ...course, status: 'active', Stop: 0, closed_reason: null, is_active_course: true };
  const lesson = { ...sessions[0], start_time: '17:15', end_time: '18:15', status: 'scheduled' };
  const sibling = { ...activeCourse, id: 9010, subject: '物理', subject_name: '物理', teacher_id: 9004, teacher_name: '合成代課' };
  const occupied = { ...lesson, id: 9200, student_class_id: sibling.id, teacher_id: 9004 };
  if (correction) {
    await page.setViewportSize({ width: 375, height: 812 });
    Object.assign(lesson, { teacher_id: 9004, teacher_name: '合成代課', substitute_notice: true });
  }
  await page.clock.install({ time: new Date(correction ? '2026-08-05T19:00:00+08:00' : '2026-08-03T09:00:00+08:00') });
  await context.route((url) => url.origin !== origin, (route) => route.abort('blockedbyclient'));
  await installLocalClassSessionReads(context, origin);
  await context.route((url) => url.origin === origin && url.pathname.startsWith('/api/v1/')
      && !isKnownStatefulRead(origin, 'GET', url), (route) => {
    const request = route.request();
    if (request.method() !== 'GET') return route.abort('blockedbyclient');
    const { pathname } = new URL(request.url());
    if (pathname === '/api/v1/me') return route.fulfill({ json: {
      id: 9001, role: 'director', name: 'Synthetic Director', campuses: [1], must_change_password: false,
    } });
    if (pathname === '/api/v1/campuses' || pathname === '/api/v1/branches') {
      return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
    }
    const data = pathname === '/api/v1/student-classes' ? (conflict ? [activeCourse, sibling] : [activeCourse])
      : pathname === '/api/v1/class-sessions' ? (conflict ? [lesson, occupied] : [lesson]) : [];
    return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
  });
  await installCoursePlanningRead(page, origin, {
    branchId: 1, courseId: course.id,
    readWindow: () => ({ materialized: [lesson], projected: [] }),
  });

  const writes = [];
  await page.route('**/api/v1/teachers?**', route => route.fulfill({ json: { data: [
    { id: 9003, username: '合成老師', branch_ids: [1], role: 'teacher' },
    { id: 9004, username: '合成代課', branch_ids: [1], role: 'teacher' },
    ...(correction ? [{ id: 9005, username: '其他老師', branch_ids: [1], role: 'teacher' }] : []),
  ] } }));
  await page.route('**/api/v1/teachers/availability?**', route => {
    if (correction) return route.abort('failed');
    const q = new URL(route.request().url()).searchParams;
    expect(q.get('date')).toBe(conflict ? '2026-08-05' : '2026-08-06');
    expect(q.get('exclude_student_id')).toBe(String(course.student_id));
    expect(q.getAll('teacher_ids[]')).toEqual(['9004']);
    expect([q.get('start_time'), q.get('end_time')]).toEqual(conflict ? ['17:15', '18:15'] : ['19:00', '20:00']);
    return route.fulfill({ json: { date: q.get('date'), teachers: [{ teacher_id: 9004, busy_slots: [] }] } });
  });
  await page.route('**/api/v1/class-sessions/*/substitute', route => route.fulfill({ json: correction ? { class_session_id: lesson.id, restored_teacher_id: 9003 } : {
    class_session_id: lesson.id, substitute_teacher_id: 9004, rescheduled: true,
    session_date: '2026-08-06', start_time: '19:00', end_time: '20:00',
  } }));
  page.on('request', request => {
    const url = new URL(request.url());
    if (request.method() === 'POST' && KNOWN_POST_READ_PATHS.includes(url.pathname)) return;
    if (url.origin === origin && url.pathname.startsWith('/api/v1/') && request.method() !== 'GET') {
      writes.push([request.method(), url.pathname, request.postDataJSON()]);
    }
  });
  await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=${course.student_id}&course_id=${course.id}`);
  await dismissOverlays(page);
  const manager = page.getByTestId('course-manager');
  await expect(manager).toBeVisible();
  await manager.getByRole('tab', { name: '堂次', exact: true }).click();
  await manager.getByTestId('course-manager-view-list').click();
  await manager.getByRole('button', { name: /調課或換老師 08\/05.*17:15–18:15/ }).click();
  const editor = page.locator('.session-edit-modal');
  await expect(editor.getByRole('heading', { name: /改這堂課/ })).toBeVisible();
  const newStart = editor.getByLabel('新開始時間');
  await expect(newStart).toHaveValue('17:15');
  await expect(editor.locator('.computed-end-time')).toHaveText('18:15');
  await expect(editor.getByLabel('新日期')).toHaveValue('2026-08-05');
  await expect(editor.getByLabel(/不換老師/)).toBeChecked();
  await expect(editor.getByRole('button', { name: '選擇新時間或老師' })).toBeDisabled();
  if (conflict) {
    await page.route('**/api/v1/class-sessions/9100/substitute', route => route.fulfill({ status: 422, json: {
      code: 'lesson_subject_conflict', message: '同方案的物理在 2026-08-05 17:15 已有堂次。這次沒有換老師，請先核對原課。',
      existing_lesson: { course_id: sibling.id, session_id: occupied.id },
    } }));
    await editor.getByLabel(/不換老師/).uncheck();
    await editor.getByTestId('lesson-teacher').selectOption('9004');
    await editor.getByRole('button', { name: '確認換老師' }).click();
    const prompt = page.getByRole('alertdialog');
    await expect(prompt).toContainText('物理在 2026-08-05 17:15');
    await expect(prompt.getByRole('button', { name: '留在這裡' })).toBeFocused();
    await expect(prompt).toHaveCSS('opacity', '1');
    await page.screenshot({ path: conflict.outputPath('existing.png'), animations: 'disabled' });
    await installCoursePlanningRead(page, origin, {
      branchId: 1, courseId: sibling.id,
      readWindow: () => ({ materialized: [occupied, { ...occupied, id: 9201, session_date: '2026-08-12' }], projected: [] }),
    });
    await prompt.getByRole('button', { name: '查看已排的課' }).click();
    await expect(editor).toBeHidden();
    await expect(manager).toContainText('物理');
    await expect(manager.getByRole('button', { name: '查看全部堂次' })).toBeVisible();
    await expect(manager.getByRole('button', { name: /調課或換老師 08\/05.*17:15–18:15/ })).toBeVisible();
    await expect(manager.getByRole('button', { name: /調課或換老師 08\/12/ })).toHaveCount(0);
    await page.screenshot({ path: conflict.outputPath('focused.png'), animations: 'disabled' });
    await manager.getByRole('button', { name: '查看全部堂次' }).click();
    await expect(manager.getByRole('button', { name: /調課或換老師 08\/12/ })).toBeVisible();
    expect(writes).toEqual([['POST', '/api/v1/class-sessions/9100/substitute', { substitute_teacher_id: 9004, reason: null }]]);
    return;
  }
  if (correction) {
    await editor.getByLabel(/不換老師/).uncheck();
    await expect(editor.getByText('查不到老師的空堂')).toBeVisible();
    const picker = editor.getByTestId('lesson-teacher');
    await expect(picker.getByRole('option')).toHaveCount(2);
    await picker.selectOption('9003');
    await editor.getByRole('button', { name: '回正班老師', exact: true }).click();
    await expect(editor).toBeHidden();
    expect(writes).toEqual([['POST', '/api/v1/class-sessions/9100/substitute', {
      substitute_teacher_id: 9003, reason: null,
    }]]);
    return;
  }
  await editor.getByLabel('新日期').fill('2026-08-06');
  await expect(newStart).toHaveValue('17:15');
  await expect(editor.locator('.computed-end-time')).toHaveText('18:15');
  await newStart.selectOption('19:00');
  await expect(editor.locator('.computed-end-time')).toHaveText('20:00');
  await editor.getByLabel(/不換老師/).uncheck();
  await editor.getByTestId('lesson-teacher').selectOption('9004');
  await editor.getByRole('button', { name: '確認調課並換老師' }).click();
  await expect(editor).toBeHidden();
  expect(writes).toEqual([['POST', '/api/v1/class-sessions/9100/substitute', {
    substitute_teacher_id: 9004, reason: null,
    new_date: '2026-08-06', new_start_time: '19:00', new_end_time: '20:00',
  }]]);
}

// #6582: 08/12 was moved to 08/14, so the server plans neither; 08/19 passed without a lesson row; 08/26 is next.
test('a passed planned date reads 未點名 and still opens the make-up entry @375', async ({ page, context, baseURL }) => {
  page.setDefaultTimeout(10_000);
  const origin = new URL(baseURL).origin;
  expect(new URL(origin).hostname).toBe('127.0.0.1');
  const monthly = { ...course, status: 'active', Stop: 0, closed_reason: null, is_active_course: true,
    ScheduleMode: 'date', payment_type: 'monthly', end_date: '2026-08-31' };
  const held = [sessions[0], { ...sessions[1], session_date: '2026-08-14' }];
  const planned = ['2026-08-19', '2026-08-26'].map(session_date => ({ kind: 'projected', student_class_id: course.id,
    session_date, start_time: '17:00', end_time: '19:00', status: 'projected' }));
  const opened = [];
  await page.setViewportSize({ width: 375, height: 812 });
  await page.clock.install({ time: new Date('2026-08-20T07:00:00+08:00') }); // still 08-19 in UTC
  await context.route((url) => url.origin !== origin, route => route.abort('blockedbyclient'));
  await installLocalClassSessionReads(context, origin);
  await context.route((url) => url.origin === origin && url.pathname.startsWith('/api/v1/')
      && !isKnownStatefulRead(origin, 'GET', url), route => {
    const { pathname } = new URL(route.request().url());
    if (pathname === '/api/v1/class-sessions/ensure-projected') {
      opened.push(route.request().postDataJSON().session_date);
      return route.fulfill({ status: 422, json: { message: '合成回應' } });
    }
    if (route.request().method() !== 'GET') return route.abort('blockedbyclient');
    if (pathname === '/api/v1/me') return route.fulfill({ json: {
      id: 9001, role: 'director', name: 'Synthetic Director', campuses: [1], must_change_password: false,
    } });
    if (pathname === '/api/v1/campuses' || pathname === '/api/v1/branches') {
      return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
    }
    const data = pathname === '/api/v1/student-classes' ? [monthly] : [];
    return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
  });
  await installCoursePlanningRead(page, origin, {
    branchId: 1, courseId: course.id, readWindow: () => ({ materialized: held, projected: planned }),
  });
  await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=${course.student_id}&course_id=${course.id}`);
  await dismissOverlays(page);
  const manager = page.getByTestId('course-manager');
  await manager.getByRole('tab', { name: '堂次', exact: true }).click();

  const list = manager.getByTestId('course-manager-session-list');
  await expect(list.getByRole('button', { name: /08\/19.*未點名/ })).toBeVisible();
  await expect(list.getByRole('button', { name: /08\/26.*預排/ })).toBeVisible();
  await expect(list.getByText('預排', { exact: true })).toHaveCount(1);
  await expect(list.getByText(/08\/12/)).toHaveCount(0);

  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  await list.getByRole('button', { name: /08\/19.*未點名/ }).click();
  await expect.poll(() => opened).toEqual(['2026-08-19']);
});

// The month grid is behind a build flag, so it is checked on the drawer fixture (planned: 09/24 and 09/29).
test('month grid reads 未點名 before today and 預排 after @375', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.clock.install({ time: new Date('2026-09-25T07:00:00+08:00') }); // still 09-24 in UTC
  await page.goto('/pilot-mount.html?page=course-manager&tab=sessions');
  await page.getByTestId('course-manager-view-calendar').click();
  await expect(page.getByTestId('csc-day-2026-09-24')).toContainText('未點名');
  expect(await page.getByTestId('csc-day-2026-09-24').locator('.csc-label').evaluate(el => el.scrollWidth <= el.clientWidth && el.offsetHeight < 20)).toBe(true); // one line, not cut
  await expect(page.getByTestId('csc-day-2026-09-29')).toContainText('預排');
  await expect(page.locator('.csc-legend')).toContainText('未點名');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
});

// Reverse acceptance for in-app 697 (issue #6792, fix #6823 in CourseSessionCalendar.vue).
// What the director sees: the September grid's last row carries next month's dates; pressing 10/1 switches to
// October, where that day's lesson and its whole start time are readable, also on a phone at large text.
// Every assertion is on drawn text or clipping. With #6823 removed the 10/1 cell reads only "1" and is disabled, so
// finding it fails on both sizes. With only its start-time part removed (the .csc-label--mat rule and the <wbr>
// markup), "17:30 +1" is cut to an ellipsis in the phone-width cell and the clipping check fails on mobile; the
// fixture puts two lessons on that day because a lone "17:30" fits the old cell and would not show the cut.
for (const { name, width, height, large } of [
  { name: 'desktop', width: 1280, height: 900 },
  { name: 'mobile', width: 375, height: 812, large: true },
]) {
  test(`director ${name}: in-app 697 月曆最後一列的下個月日期可切換月份，看得到當天的課與完整開始時間`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.clock.install({ time: new Date('2026-09-25T12:00:00+08:00') });
    if (large) await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.goto('/pilot-mount.html?page=course-manager&tab=sessions&mode=next-month-lesson');
    await page.getByTestId('course-manager-view-calendar').click();
    const calendar = page.getByTestId('course-session-calendar');
    await expect(calendar.locator('.csc-month')).toHaveText('2026年9月');
    await expect(calendar.getByText('17:30')).toHaveCount(0); // the October lesson is not on the September page

    const nextMonthDate = calendar.locator('.csc-grid button').filter({ hasText: /^\s*10\/1\s*$/ });
    await expect(nextMonthDate).toBeVisible();
    await nextMonthDate.click();

    await expect(calendar.locator('.csc-month')).toHaveText('2026年10月');
    const lessonDay = calendar.getByTestId('csc-day-2026-10-01');
    await expect(lessonDay).toBeVisible();
    const startTime = lessonDay.locator('.csc-label').first();
    await expect(startTime).toHaveText('17:30 +1'); // two lessons that day: first start time, plus one more
    // Whole time on screen: the drawn text stays inside its label box (an ellipsis cut leaves the text wider than the box,
    // while scrollWidth still equals clientWidth, so measure the text itself) and inside the viewport.
    expect(await startTime.evaluate((el) => {
      const range = document.createRange();
      range.selectNodeContents(el);
      const text = range.getBoundingClientRect();
      const box = el.getBoundingClientRect();
      return text.left >= box.left - 1 && text.right <= box.right + 1 && text.top >= box.top - 1 && text.bottom <= box.bottom + 1;
    })).toBe(true);
    await expect(startTime).toBeInViewport({ ratio: 1 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  });
}

test('course details serve only the selected local course data', async ({ page, context, baseURL }) => {
  const origin = new URL(baseURL).origin;
  expect(new URL(origin).hostname).toBe('127.0.0.1');
  const blocked = await installReadOnlyAppGuard(context, origin);
  const sourceWindows = [];
  const { served, limits } = await installCoursePlanningRead(page, origin, {
    branchId: 1, courseId: course.id,
    readWindow: (window) => {
      sourceWindows.push(window);
      return { materialized: [...sessions, { ...sessions[1], student_class_id: 42 }], projected: [] };
    },
  });
  const mount = origin + '/course-planning-test';
  await page.route(mount, (route) => route.fulfill({ contentType: 'text/html', body: '<title>Course planning</title>' }));
  await page.goto(mount);

  const result = await page.evaluate(async ({ path, courseId }) => {
    const body = { branch_id: 1, courses: [{ id: courseId }], range_start: '2026-08-10', range_end: '2026-08-31' };
    const read = async (query, input = body, method = 'POST') => {
      try {
        const response = await fetch(path + query, {
          method, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(input),
        });
        return await response.json();
      } catch { return null; }
    };
    return {
      selected: await read('?branch_id=1'),
      repeated: await read('?branch_id=1'),
      secondWindow: await read('?branch_id=1', { ...body, range_end: '2026-08-30' }),
      denied: await Promise.all([
        read('?branch_id=2'),
        read('?branch_id=1&branch_id=2'),
        read('?branch_id=1', { ...body, branch_id: 2 }),
        read('?branch_id=1', { ...body, courses: [{ id: courseId + 1 }] }),
        read('?branch_id=1', { ...body, range_end: '2026-08-01' }),
        read('?branch_id=1', { ...body, range_start: '0001-01-01', range_end: '9999-12-31' }),
        read('?branch_id=1', { ...body, range_end: '2026-08-29' }),
        read('?branch_id=1', body, 'PUT'),
      ]),
    };
  }, { path: SESSION_DATES_PATH, courseId: course.id });

  expect(result.selected).toEqual({ [course.id]: { materialized: [sessions[1]], projected: [] } });
  expect(result.repeated).toEqual(result.selected);
  expect(result.secondWindow).toEqual(result.selected);
  expect(result.denied).toEqual(Array(8).fill(null));
  expect(served).toEqual([1, 1, 1]);
  expect(limits.sort()).toEqual(['date window exceeds 366 days', 'more than two distinct date windows']);
  expect(sourceWindows).toEqual([
    { branchId: 1, courseId: course.id, start: '2026-08-10', end: '2026-08-31' },
    { branchId: 1, courseId: course.id, start: '2026-08-10', end: '2026-08-30' },
  ]);
  expect(blocked.every((entry) => entry.origin === origin && entry.path === SESSION_DATES_PATH)).toBe(true);
  expect(blocked.map((entry) => entry.method).sort()).toEqual([...Array(7).fill('POST'), 'PUT']);
});

test('course planning reads use a canonical GET and decline redirects', async ({ request }) => {
  const received = [];
  const payload = { [course.id]: { materialized: sessions, projected: [] }, 42: { materialized: [], projected: [] } };
  const server = createServer((req, res) => {
    received.push([req.method, req.url]);
    if (req.url.includes('range_start=2026-08-02')) {
      res.writeHead(307, { Location: '/other' }).end();
      return;
    }
    const json = req.url.includes('range_start=2026-08-03')
      ? { [course.id]: { materialized: [], projected: [{ ...sessions[1], student_class_id: 42 }] } }
      : payload;
    res.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(json));
  });
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  try {
    const origin = `http://127.0.0.1:${server.address().port}`;
    const window = { branchId: 1, courseId: course.id, start: '2026-08-01', end: '2026-08-31' };
    const read = (overrides = {}) => readCoursePlanningWindow(request, origin, { ...window, ...overrides }, 'synthetic-session');
    await expect(read()).resolves.toEqual(payload[course.id]);
    await expect(read({ branchId: 0 })).rejects.toThrow('invalid course planning read scope');
    await expect(read({ start: '0001-01-01', end: '9999-12-31' })).rejects.toThrow('exceeds the acceptance date limit');
    await expect(read({ start: '2026-08-02' })).rejects.toThrow('course planning read returned HTTP 307');
    await expect(read({ start: '2026-08-03' })).rejects.toThrow('rows outside the selected course or dates');
    expect(received).toEqual([
      ['GET', `${SESSION_DATES_PATH}?branch_id=1&range_start=2026-08-01&range_end=2026-08-31`],
      ['GET', `${SESSION_DATES_PATH}?branch_id=1&range_start=2026-08-02&range_end=2026-08-31`],
      ['GET', `${SESSION_DATES_PATH}?branch_id=1&range_start=2026-08-03&range_end=2026-08-31`],
    ]);
  } finally {
    await new Promise((resolve) => server.close(resolve));
  }
});

test('monthly backfill shows the assessment result on a phone', async ({ page, context, baseURL }) => {
  const origin = new URL(baseURL).origin;
  expect(new URL(origin).hostname).toBe('127.0.0.1');
  const monthly = { ...course, status: 'active', Stop: 0, closed_reason: null,
    is_active_course: true, ScheduleMode: 'date', payment_type: 'monthly', end_date: '2026-08-31' };
  const path = `/api/v1/student-classes/${course.id}/add-session`;
  const success = '已補登月結堂次，待老師填寫評量';
  const submissions = [];
  let failedOnce = false;
  await page.setViewportSize({ width: 390, height: 844 });
  await page.clock.install({ time: new Date('2026-08-20T20:00:00+08:00') });
  await context.route((url) => url.origin !== origin, route => route.abort('blockedbyclient'));
  await installLocalClassSessionReads(context, origin);
  await context.route((url) => url.origin === origin && url.pathname.startsWith('/api/v1/')
      && !isKnownStatefulRead(origin, 'GET', url), route => {
    const { pathname } = new URL(route.request().url());
    if (route.request().method() === 'POST') {
      if (pathname === path + '/check') {
        if (!failedOnce && route.request().postDataJSON().duration_minutes === 47) {
          failedOnce = true;
          return route.fulfill({ status: 503, json: {} });
        }
        return route.fulfill({ json: { can_add: true, conflict_type: 'none', is_ended: true } });
      }
      if (pathname === path) {
        submissions.push(route.request().postDataJSON());
        return route.fulfill({ status: 201, json: { message: success, no_total_increase: true } });
      }
      if (pathname.endsWith('/manual-sessions/check')) return route.fulfill({ json: { can_add: true } });
      return route.abort('blockedbyclient');
    }
    if (route.request().method() !== 'GET') return route.abort('blockedbyclient');
    if (pathname === '/api/v1/me') return route.fulfill({ json: {
      id: 9001, role: 'director', name: 'Synthetic Director', campuses: [1], must_change_password: false,
    } });
    if (pathname === '/api/v1/campuses' || pathname === '/api/v1/branches') {
      return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
    }
    const data = pathname === '/api/v1/student-classes' ? [monthly] : [];
    return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
  });
  await installCoursePlanningRead(page, origin, {
    branchId: 1, courseId: course.id, readWindow: () => ({ materialized: [], projected: [] }),
  });
  await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=${course.student_id}&course_id=${course.id}`);
  await dismissOverlays(page);
  const manager = page.getByTestId('course-manager');
  await manager.getByRole('tab', { name: '堂次', exact: true }).click();
  await manager.getByTestId('course-manager-schedule-cta').click();
  await page.getByTestId('manual-session-backfill').click();
  const modal = page.getByRole('dialog', { name: '補登' });
  const billingHelp = modal.locator('details');
  await expect(billingHelp.locator('summary')).toHaveText('補登會計入月結');
  await expect(billingHelp.locator('p')).not.toBeVisible();
  await billingHelp.locator('summary').click();
  await expect(billingHelp.locator('p')).toContainText('評量待填的堂次也會計費');
  await billingHelp.locator('summary').click();
  const autoApprove = modal.getByLabel('同時核准評量並登記出席');
  await expect(autoApprove).not.toBeChecked();
  const duration = modal.getByLabel('時長（分鐘）');
  const submit = modal.getByRole('button', { name: '確認送出' });
  await duration.fill('');
  await expect(modal.getByText('時長請填 30 到 480 分鐘的整數。')).toBeVisible();
  await expect(submit).toBeDisabled();
  await duration.fill('47');
  await expect(modal.getByText('暫時無法核對課表，請重新檢查。')).toBeVisible();
  await expect(submit).toBeDisabled();
  await modal.getByRole('button', { name: '重新檢查' }).click();
  await expect(submit).toBeEnabled();
  await duration.fill('45');
  await autoApprove.check();
  await modal.getByRole('button', { name: '確認補登（已上課＋自動核准）' }).click();
  const confirm = page.getByRole('alertdialog', { name: '這堂課已經過去，要補登嗎？' });
  await confirm.getByRole('button', { name: '取消', exact: true }).click();
  await expect(confirm).toBeHidden();
  await expect(modal).toBeVisible();
  expect(submissions).toHaveLength(0);
  await autoApprove.uncheck();
  const messages = [];
  page.on('dialog', async dialog => { messages.push(dialog.message()); await dialog.accept(); });
  await modal.getByRole('button', { name: '確認送出' }).click();
  await expect.poll(() => messages).toEqual([success]);
  expect(submissions).toHaveLength(1);
  expect(submissions[0].duration_minutes).toBe(45);
  expect(submissions[0].auto_approve).toBe(false);
  expect(submissions[0].expected_is_ended).toBe(true);
});

for (const [width, entry] of [[360, 'list'], [1280, 'list'], [360, 'pinned'], [360, 'unavailable'], [360, 'handoff'], [360, 'reopen']]) {
  test('#6781 shared booking reads only available subjects @' + width + ' ' + entry, async ({ page, context, baseURL }) => {
    const origin = new URL(baseURL).origin;
    expect(new URL(origin).hostname).toBe('127.0.0.1');
    const handoff = entry === 'handoff';
    let restored = 0;
    const revisit = entry === 'reopen';
    const deepLink = entry === 'pinned' || entry === 'unavailable';
    const lookups = [];
    // Two visible courses still do not prove the list is complete.
    const hiddenSubject = entry === 'list';
    const first = { ...course, PackageID: 7020, status: 'active', Stop: 0, closed_reason: null,
      is_active_course: true, package_remaining_sessions: 2, package_future_planned_sessions: 2 };
    if (entry === 'pinned') Object.assign(first, { branch_id: 2, student: { id: first.student_id, CampusID: 1 } });
    const sibling = { ...first, id: course.id + 1, subject: '歷史', subject_name: '歷史' };
    let siblingLoads = 0;
    if (revisit) {
      await page.route(url => url.origin === origin && url.pathname === '/api/v1/class-sessions'
        && url.searchParams.get('student_class_id') === String(sibling.id), route => {
        if (route.request().method() !== 'GET') return route.fallback();
        siblingLoads++;
        return route.fulfill({ json: { data: [{ ...sessions[0], student_class_id: sibling.id,
          session_date: '2026-08-26', status: 'scheduled', start_time: '16:35', end_time: '18:35' }] } });
      });
    }
    const unrelated = { ...first, id: course.id + 2, PackageID: 7040, subject: '地理', subject_name: '地理' };
    const attempted = [];
    await page.setViewportSize({ width, height: 820 });
    await page.clock.install({ time: new Date('2026-08-20T20:00:00+08:00') });
    await context.route(url => url.origin !== origin, route => route.abort('blockedbyclient'));
    await installLocalClassSessionReads(context, origin);
    await context.route(url => url.origin === origin && url.pathname.startsWith('/api/v1/') && !isKnownStatefulRead(origin, 'GET', url), route => {
      const req = route.request();
      const path = new URL(req.url()).pathname;
      if (req.method() === 'POST' && path === '/api/v1/student-classes/' + course.id + '/manual-sessions/check') {
        return route.fulfill({ status: 422, json: { can_add: false, error_code: 'PACKAGE_LIMIT', remaining_sessions: 2,
          future_planned_sessions: 2, available_sessions: 0, projected_future_planned_sessions: 3, renewal_warning: true,
          message: '共用方案剩餘堂數已排滿，請先續課再排課', start_time: '17:00', end_time: '19:00', duration_minutes: 120 } });
      }
      if (req.method() !== 'GET') {
        if (/student-classes|course-packages|class-sessions|schedules/.test(path)) attempted.push(path);
        return route.abort('blockedbyclient');
      }
      if (path === '/api/v1/me') return route.fulfill({ json: { id: 9001, role: 'director', name: 'Synthetic Director', campuses: [1] } });
      if (path === '/api/v1/campuses' || path === '/api/v1/branches') return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
      const params = new URL(req.url()).searchParams;
      const pinned = params.get('course_id');
      if (handoff && path === '/api/v1/student-classes' && !params.has('student_id')) {
        restored++;
        return route.fulfill({ json: { data: [], total: 0, current_page: 1, last_page: 1 } });
      }
      if (path === '/api/v1/student-classes' && !pinned && params.has('campus_id') && params.has('student_id')) {
        lookups.push([params.get('campus_id'), params.get('student_id')]);
        if (entry === 'unavailable') return route.fulfill({ status: 503, json: {} });
      }
      if (hiddenSubject && path === '/api/v1/student-classes' && params.has('campus_id') && !pinned) {
        const third = { ...first, id: course.id + 10, subject: '音樂', subject_name: '音樂' };
        return route.fulfill({ json: { data: [first, sibling, unrelated, third], total: 4, current_page: 1, last_page: 1 } });
      }
      const filtered = pinned || (revisit && !params.has('campus_id'));
      const data = path === '/api/v1/student-classes' ? (filtered ? [first] : [first, sibling, unrelated]) : [];
      return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
    await installCoursePlanningRead(page, origin, {
      branchId: 1, courseId: course.id, readWindow: () => ({ materialized: [], projected: [] }),
    });
    const manager = page.getByTestId('course-manager');
    const openFromList = async () => {
      const group = page.locator('.student-group-card').filter({ hasText: course.student_name });
      const toggle = group.locator('.student-group-toggle');
      await expect(toggle).toBeVisible();
      if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click();
      const row = group.locator('.course-row[data-contract-id="' + first.id + '"]');
      const primary = row.getByTestId('course-row-primary');
      if (await primary.getAttribute('data-action') === 'manual-session') await primary.click();
      else {
        await row.getByRole('button', { name: /更多課程操作/ }).click();
        await page.getByRole('menuitem', { name: '排課', exact: true }).click();
      }
    };
    if (handoff) {
      await page.goto('/pilot-mount.html?page=course&mode=manual-session&student_id=' + course.student_id + '&course_id=' + course.id);
      await dismissOverlays(page);
    } else if (deepLink) {
      await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=' + course.student_id + '&course_id=' + course.id);
      await dismissOverlays(page);
      await manager.getByRole('tab', { name: '堂次', exact: true }).click();
      await manager.getByTestId('course-manager-schedule-cta').click();
    } else {
      await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
      await dismissOverlays(page);
      await openFromList();
    }
    const modal = page.getByRole('dialog', { name: '排課', exact: true });
    await expect(modal).toContainText('還有 2 堂，已排 2 堂');
    await expect(modal).not.toContainText('先續課');
    await expect(modal).not.toContainText('地理');
    await expect(modal.getByRole('button', { name: '建立這一堂' })).toBeDisabled();
    expect(await modal.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    if (entry === 'unavailable') await expect(modal).toContainText('其他科目暫時無法載入', { timeout: 5000 });
    await expect.poll(() => lookups).toEqual([['1', String(first.student_id)]]);
    await expect(modal.getByTestId('review-shared-lesson')).toHaveCount(entry === 'unavailable' ? 1 : hiddenSubject ? 3 : 2, { timeout: 5000 });
    if (hiddenSubject) {
      await expect(modal.getByRole('button', { name: /查看音樂堂次/ })).toBeVisible();
      expect(await modal.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    }
    await expect(modal).not.toContainText('地理');
    const subject = entry === 'unavailable' ? '數學' : '歷史';
    await modal.getByRole('button', { name: new RegExp('查看' + subject + '堂次') }).click();
    await expect(modal).toHaveCount(0);
    if (handoff || deepLink || await manager.isVisible()) {
      await expect(manager.locator('#cm-title')).toContainText(subject);
      await expect(manager.getByTestId('course-manager-sessions')).toBeVisible();
    } else {
      await expect(page.locator('#course-usage-session-heading-' + sibling.id)).toBeVisible();
    }
    if (revisit) {
      const displayed = manager.getByTestId('course-manager-sessions');
      await expect(displayed).toContainText('16:35');
      expect(siblingLoads).toBe(1);
      await manager.getByRole('button', { name: '關閉', exact: true }).click();
      await expect(manager).toBeHidden();
      const refreshed = page.waitForResponse(r => new URL(r.url()).pathname === '/api/v1/student-classes'
        && new URL(r.url()).searchParams.get('status') === 'active');
      await page.locator('#course-filter-status').selectOption('active');
      await refreshed;
      await openFromList();
      await modal.getByRole('button', { name: /查看歷史堂次/ }).click();
      await expect.poll(() => siblingLoads).toBe(2);
      await expect(displayed).toContainText('16:35');
    }
    if (handoff) {
      expect(restored).toBe(0);
      await manager.getByRole('button', { name: '關閉', exact: true }).click();
      await expect(manager).not.toBeVisible();
      await expect.poll(() => restored).toBe(1);
    }
    expect(attempted).toEqual([]);
  });
}

for (const width of [375, 1280]) {
  test('shared pool rebalance checks the shortfall and the exact version @' + width, async ({ page, context, baseURL }) => {
    const origin = new URL(baseURL).origin;
    expect(new URL(origin).hostname).toBe('127.0.0.1');
    const member = { ...course, PackageID: 7001, package_can_rebalance: true, package_remaining_sessions: 8,
      status: 'active', Stop: 0, closed_reason: null, is_active_course: true, sessions_purchased: 8, sessions_used: 0, remaining_sessions: 8 };
    const preview = { dry_run: true, preview_token: 'synthetic-confirmation', today: '2027-01-04', past_unrecorded_sessions: 0, remaining_sessions: 8, planned_after: 6,
      shortfall_reason: '另有 2 堂不補課。', subjects: [{ subject: '數學', before: 0, after: 4, removed: [],
      added: [6, 8, 10, 12].map(d => '2027-01-' + String(d).padStart(2, '0') + ' 15:00–16:00') },
    { subject: '英文', before: 8, after: 2, added: [],
      removed: [6, 8, 10, 12, 14, 16].map(d => '2027-01-' + String(d).padStart(2, '0') + ' 17:00–18:00') }] };
    const writes = [];
    await page.setViewportSize({ width, height: 844 });
    await page.clock.install({ time: new Date('2026-08-20T20:00:00+08:00') });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await context.route(url => url.origin !== origin, route => route.abort('blockedbyclient'));
    await installLocalClassSessionReads(context, origin);
    await context.route(url => url.origin === origin && url.pathname.startsWith('/api/v1/') && !isKnownStatefulRead(origin, 'GET', url), route => {
      const req = route.request();
      const path = new URL(req.url()).pathname;
      if (req.method() === 'POST' && path === '/api/v1/course-packages/7001/rebalance') {
        const body = req.postDataJSON();
        writes.push(body);
        if (body.dry_run === true) return route.fulfill({ json: preview });
        if (width === 375) return route.fulfill({ status: 409, json: { code: 'pool_changed', message: '課表或堂數已變動，請重新預覽。' } });
        return route.fulfill({ json: { ...preview, dry_run: false } });
      }
      if (req.method() !== 'GET') return route.abort('blockedbyclient');
      if (path.endsWith('/me')) return route.fulfill({ json: { id: 9001, role: 'director', name: 'Director', campuses: [1] } });
      if (path.endsWith('/branches') || path.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
      const data = path.endsWith('/student-classes') ? [member] : [];
      return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
    await installCoursePlanningRead(page, origin, {
      branchId: 1, courseId: member.id, readWindow: () => ({ materialized: [], projected: [] }),
    });
    await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=' + member.student_id + '&course_id=' + member.id);
    await dismissOverlays(page);
    const manager = page.getByTestId('course-manager');
    await manager.getByRole('tab', { name: '堂次', exact: true }).click();
    const start = manager.getByRole('button', { name: '預覽各科排課', exact: true });
    await start.click();
    const dialog = page.getByRole('alertdialog');
    await expect(dialog).toContainText('重排後預計上課 6 堂');
    await expect(dialog).toContainText('另有 2 堂不補課');
    await expect(dialog).toContainText('數學　0 → 4 堂');
    await expect(dialog).toContainText('新增 2027-01-06 15:00–16:00');
    await expect(dialog).toContainText('移除 2027-01-16 17:00–18:00');
    await expect(dialog.getByRole('button', { name: '取消', exact: true })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(manager).toBeVisible();
    expect(writes).toEqual([{ dry_run: true }]);
    await start.click();
    const confirm = dialog.getByRole('button', { name: '重排未來課程' });
    await expect(confirm).toBeInViewport({ ratio: 1 });
    await confirm.click();
    await expect(dialog).toHaveCount(0);
    await expect(start).toBeEnabled();
    if (width === 375) await expect(manager.getByRole('alert').filter({ hasText: '請重新預覽' })).toBeVisible();
    expect(writes).toEqual([{ dry_run: true }, { dry_run: true }, { dry_run: false, preview_token: preview.preview_token }]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  });
}

for (const width of [375, 1280]) {
  test(`inferred date does not look like the sixth confirmed lesson @${width}`, async ({ page, context, baseURL }) => {
    const origin = new URL(baseURL).origin;
    expect(new URL(origin).hostname).toBe('127.0.0.1');
    const active = {
      ...course, status: 'active', Stop: 0, is_active_course: true, closed_reason: null,
      sessions_purchased: 6, sessions_used: 1, remaining_sessions: 5, days_of_week: [5],
      start_date: '2027-01-01', first_class_date: '2027-01-01', end_date: '2027-01-29',
      start_time: '19:00', end_time: '21:00',
    };
    const materialized = ['2026-12-28', '2027-01-02', '2027-01-15', '2027-01-22', '2027-01-29']
      .map((session_date, i) => ({
        ...sessions[0], id: 9101 + i, session_date, status: i ? 'scheduled' : 'attended',
        start_time: ['15:00', '10:00'][i] || '19:00', end_time: ['17:00', '12:00'][i] || '21:00',
        is_contract_exception: i < 2,
      }));
    const projected = [{ student_class_id: active.id, kind: 'projected', status: 'projected',
      session_date: '2027-01-08', start_time: '19:00', end_time: '21:00' }];
    await page.setViewportSize({ width, height: 900 });
    await page.clock.setFixedTime(new Date('2026-12-29T21:30:00+08:00'));
    const blocked = await installReadOnlyAppGuard(context, origin);
    await context.route(url => url.origin !== origin, route => route.abort('blockedbyclient'));
    await installLocalClassSessionReads(context, origin);
    await context.route(url => url.origin === origin && url.pathname.startsWith('/api/v1/')
      && !isKnownStatefulRead(origin, 'GET', url), route => {
      if (route.request().method() !== 'GET') return route.fallback();
      const data = new URL(route.request().url()).pathname === '/api/v1/student-classes' ? [active] : [];
      return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
    const { limits } = await installCoursePlanningRead(page, origin, {
      branchId: 1, courseId: active.id, readWindow: () => ({ materialized, projected }),
    });

    await page.goto('/pilot-mount.html?page=course&mode=normal');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    const group = page.locator('.student-group-card').filter({ hasText: active.student_name });
    const toggle = group.locator('.student-group-toggle');
    if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click();
    const row = group.locator(`.course-row[data-contract-id="${active.id}"]`);
    const manager = row.getByTestId('course-manager-open');
    const drawer = page.getByTestId('course-manager');
    const usingDrawer = await manager.isVisible();
    if (usingDrawer) {
      await manager.click();
      await drawer.getByRole('tab', { name: '堂次', exact: true }).click();
      await drawer.getByTestId('course-manager-view-list').click();
    } else {
      await row.getByRole('button', { name: /更多課程操作/ }).click();
      await page.getByRole('menuitem', { name: '詳情', exact: true }).click();
    }
    const root = usingDrawer ? drawer : group;
    const hint = root.getByText(/01\/08 是預排/);
    await expect(hint).toContainText('已上 1 堂、已排未上 4 堂');
    await expect(hint).toContainText('尚有 1 堂未安排');
    await expect(hint).toBeVisible();
    expect(await hint.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    const inferred = root.getByRole('button', { name: /01\/08.*預排/ });
    await expect(inferred).toBeVisible();
    await hint.scrollIntoViewIfNeeded();
    if (!usingDrawer) {
      await expect(inferred).toContainText('預排・未建課');
      expect(await inferred.evaluate(el => el.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
    }
    await expect(inferred).not.toContainText('第6堂');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await inferred.click();
    await expect(page.getByText(/若已改期，請先核對新日期。確定還要上這堂課，再補排/)).toBeVisible();
    await expect(page.getByRole('button', { name: '補排此堂' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: '補排此堂' })).toHaveCount(0);
    await expect(hint).toContainText('尚有 1 堂未安排');
    expect(limits).toEqual([]);
    expect(blocked).toEqual([]);
  });
}
