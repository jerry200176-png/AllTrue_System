// @ts-check
/**
 * Merge-acceptance visual evidence: real Vue pages (NotificationsCenter / StudentsList)
 * with deterministic API mocks. Does not use production SMOKE credentials.
 *
 * Static HTML harness under e2e/fixtures is design exploration only.
 */
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';
import { installVisualFonts } from './visual-fonts/install.js';
import AxeBuilder from '@axe-core/playwright';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { installCoursePlanningRead } from './fixtures/coursePlanningDetails.js';
import { installApiMocks } from './fixtures/ui-foundation/apiMocks.js';
import { installTeacherWorkbenchLayoutMock } from './fixtures/teacherWorkbenchLayout.js';
import { installFeedbackReportDetailLayoutMock, installFeedbackReportListLayoutMock } from './fixtures/feedbackReportListLayout.js';

test('a self-dismissing brand intro leaves the next action usable', async ({ page }) => {
  test.setTimeout(10_000);
  await page.setContent(`
    <button type="button">展開課程</button>
    <div class="brand-idle-layer" style="position:fixed;inset:0;pointer-events:none">開場動畫</div>
  `);
  const intro = page.locator('.brand-idle-layer');
  await expect(intro).toBeVisible();
  await page.evaluate(() => {
    setTimeout(() => document.querySelector('.brand-idle-layer')?.remove(), 1000);
    const action = document.querySelector('button');
    action?.addEventListener('click', () => action.setAttribute('data-clicked', 'yes'));
  });

  await dismissOverlays(page);
  await expect(intro).toHaveCount(0);
  const action = page.getByRole('button', { name: '展開課程', exact: true });
  await action.click();
  await expect(action).toHaveAttribute('data-clicked', 'yes');
});

test.describe('billing correction on iPhone', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height] of [[390, 844], [402, 874], [375, 812], [1280, 900]]) {
    const planned = width === 375 || width === 1280;
    test(`${planned ? 'confirms planned dates' : 'opens the existing scheduling form'} after adding unpaid lessons at ${width}px`, async ({ page, baseURL }) => {
      const director = { id: 9001, name: '合成主任', role: 'director', campuses: [1], must_change_password: false };
      const course = {
        id: 610, student_id: 99, student_name: '合成補排學生', subject: 'math', subject_name: '數學',
        teacher_id: 7, teacher_name: '合成老師', branch_id: 1, class_type: 'one_on_one', status: 'active',
        payment_type: 'session', payment_status: 'unpaid', ScheduleMode: 'count', sessions_purchased: 1,
        sessions_used: 1, remaining_sessions: 0, rate_per_30min: 500, start_time: '16:00',
        days_of_week: [2], duration_hours: 1,
      };
      const corrections = [];
      const unexpectedWrites = [];
      const schedulingChecks = [];
      let corrected = false;
      await page.setViewportSize({ width, height });
      await page.clock.setFixedTime(new Date('2026-12-09T03:00:00Z'));
      await page.addInitScript(user => {
        localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'local-e2e-only', user }));
        localStorage.setItem('alltrue_text_size', 'large');
        localStorage.setItem('app_branch', '1');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'local-e2e-only');
      }, director);
      await page.route('**/*', route => new URL(route.request().url()).origin === new URL(baseURL).origin
        ? route.fallback() : route.abort('blockedbyclient'));
      await page.route('**/api/v1/**', route => {
        const req = route.request();
        const { pathname } = new URL(req.url());
        if (pathname === '/api/v1/student-classes/610/billing-correction' && req.method() === 'POST') {
          const body = req.postDataJSON();
          corrections.push(body);
          const schedule = planned ? {
            sessions: ['2026-12-15', '2026-12-22', '2026-12-29', '2027-01-05', '2027-01-12', '2027-01-19', '2027-01-26']
              .map(session_date => ({ session_date, start_time: '16:00', end_time: '17:00' })),
            covered: 0, unplanned: 0, reason: null,
          } : { sessions: [], covered: 0, unplanned: 7, reason: 'conflict' };
          const outcome = { student_class_id: 610, old_session_count: 1, new_session_count: 8, old_charge: 500, new_charge: 4000,
            ...(width === 402 ? {} : { schedule_plan: schedule }) };
          if (body.preview) return route.fulfill({ json: { ...outcome, requires_confirmation: true, confirmation_token: 'a'.repeat(64), affected_scheduled_sessions: [] } });
          corrected = true;
          return route.fulfill({ json: { ...outcome, remaining_sessions: 7, payment_status: 'unpaid' } });
        }
        if (pathname === '/api/v1/student-classes/610/add-session/check' && req.method() === 'POST') {
          schedulingChecks.push(req.postDataJSON());
          return route.fulfill({ json: { conflict_type: 'teacher_busy', message: '合成時段衝堂' } });
        }
        if (pathname === '/api/v1/student-classes/session-dates' && req.method() === 'POST') {
          return route.fulfill({ json: { 610: { materialized: [], projected: [] } } });
        }
        if (req.method() !== 'GET' && req.method() !== 'HEAD') {
          unexpectedWrites.push(`${req.method()} ${pathname}`);
          return route.abort('blockedbyclient');
        }
        if (pathname === '/api/v1/me') return route.fulfill({ json: director });
        if (pathname === '/api/v1/branches' || pathname === '/api/v1/campuses') {
          return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
        }
        if (pathname.endsWith('/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (pathname === '/api/v1/student-classes') {
          return route.fulfill({ json: {
            data: [corrected ? { ...course, sessions_purchased: 8, remaining_sessions: 7 } : course],
            total: 1, current_page: 1, last_page: 1,
          } });
        }
        if (pathname === '/api/v1/class-sessions') {
          return route.fulfill({ json: { data: [{
            id: 680, student_class_id: 610, session_date: '2026-12-01', start_time: '16:00',
            end_time: '17:00', status: 'completed', branch_id: 1,
          }] } });
        }
        return route.fulfill({ json: { data: [], total: 0 } });
      });

      await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
      await dismissOverlays(page);
      const rowMenu = page.locator('[data-contract-id="610"] .action-menu-trigger');
      await rowMenu.tap();
      await page.getByRole('menuitem', { name: '合約／堂次調整' }).tap();
      await page.getByRole('button', { name: /未付款，更正堂數/ }).tap();

      const correction = page.getByTestId('billing-correction-dialog');
      const scheduling = page.getByRole('heading', { name: '補課／補登（總堂數不變）', exact: true });
      await correction.getByLabel('更正後購買堂數').fill('8');
      await expect(correction.getByLabel('更正後總費用')).not.toBeEditable();
      await expect(correction.getByLabel('更正後總費用')).toHaveValue('4000');
      await correction.getByLabel('更正原因').fill('原始堂數需更正');
      await correction.getByRole('button', { name: '預覽更正內容', exact: true }).tap();
      await expect(correction.getByText('請確認本次更正', { exact: true })).toBeVisible();
      await expect(scheduling).toHaveCount(0);
      expect(schedulingChecks).toEqual([]);

      await expect(correction).not.toContainText('取消超額預排');
      if (planned) {
        await expect(correction).toContainText('會多排 7 堂');
        await expect(correction.getByRole('list', { name: '確認後新增的堂次' }).getByRole('listitem')).toHaveCount(7);
        await expect(correction).toContainText('2026-12-15 16:00–17:00');
        await expect(correction).toContainText('2027-01-26 16:00–17:00');
        expect(await correction.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
        const confirm = correction.getByRole('button', { name: '確認更正並排課', exact: true });
        await correction.getByLabel('更正後購買堂數').fill('6');
        await expect(confirm).toHaveCount(0);
        await expect(correction.getByText('請確認本次更正', { exact: true })).toHaveCount(0);
        await correction.getByLabel('更正後購買堂數').fill('8');
        await correction.getByRole('button', { name: '預覽更正內容' }).tap();
        await expect(confirm).toBeInViewport({ ratio: 1 });
        await confirm.tap();
        await expect(correction).toBeHidden();
        await expect(page.getByText('未收款堂數已更正', { exact: true })).toBeVisible();
        await expect(scheduling).toHaveCount(0);
        expect(schedulingChecks).toEqual([]);
        expect(corrections.map(c => [c.with_schedule, c.preview, c.confirmation_token])).toEqual([
          [true, true, undefined], [true, true, undefined], [true, undefined, 'a'.repeat(64)],
        ]);
        expect(unexpectedWrites).toEqual([]);
        return;
      }
      if (width === 390) await expect(correction).toContainText('時段衝突，7 堂待排');
      await correction.getByRole('button', { name: '確認更正', exact: true }).tap();
      await expect(correction).toBeHidden();
      await expect(scheduling).toBeVisible();
      await expect(scheduling).toBeFocused();
      const form = page.getByRole('dialog', { name: '補課／補登（總堂數不變）' });
      await expect(form).toContainText('合成補排學生');
      await expect(form).toContainText('合成時段衝堂');
      await expect(form.getByRole('status')).toHaveText(/未收款堂數已更正.*已更新為 8 堂/);
      await expect(page.getByText('未收款堂數已更正', { exact: true })).toHaveCount(1);
      const submit = form.getByRole('button', { name: '確認送出', exact: true });
      const cancel = form.getByRole('button', { name: '取消', exact: true });
      await expect(submit).toBeDisabled();
      for (const label of ['本堂日期', '開始時間', '時長（分鐘）', '備註（選填）']) {
        const field = form.getByLabel(label, { exact: true });
        await expect(field).toBeEditable();
        expect((await field.boundingBox()).height).toBeGreaterThanOrEqual(44);
      }
      expect(await form.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);

      const shortHeight = height - 344;
      await page.setViewportSize({ width, height: shortHeight });
      await page.addStyleTag({ content: 'html { font-size: 125%; }' });
      for (const action of [cancel, submit]) {
        await expect(action).toBeInViewport({ ratio: 1 });
        expect((await action.boundingBox()).height).toBeGreaterThanOrEqual(44);
      }
      await form.getByLabel('備註（選填）').fill('合成補課備註');
      await expect(cancel).toBeInViewport({ ratio: 1 });
      expect(await form.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      const canTapCancel = await cancel.evaluate(button => {
        const { left, top, width, height } = button.getBoundingClientRect();
        return button.contains(document.elementFromPoint(left + width / 2, top + height / 2));
      });
      expect(canTapCancel, 'the cancel button receives touches above any overlay').toBe(true);
      await cancel.tap();
      await expect(form).toBeHidden();
      await expect(rowMenu).toBeFocused();
      expect(corrections).toEqual([
        { new_session_count: 8, new_charge: 4000, reason: '原始堂數需更正', with_schedule: true, preview: true },
        { new_session_count: 8, new_charge: 4000, reason: '原始堂數需更正', with_schedule: true, confirmation_token: 'a'.repeat(64) },
      ]);
      expect(schedulingChecks).toEqual([{ session_date: expect.any(String), start_time: '16:00', duration_minutes: 60 }]);
      expect(unexpectedWrites).toEqual([]);
    });
  }
});

test.describe('cancel course leave before an attended lesson', () => {
  for (const width of [390, 1280]) {
    const device = width === 390 ? 'student lesson actions on iPhone' : 'desktop';
    test(device + ' identifies the blocker and opens a draft at ' + width + 'px', async ({ page, baseURL }) => {
      const director = { id: 9001, name: '合成主任', role: 'director', campuses: [1], must_change_password: false };
      const course = {
        id: 610, student_id: 99, student_name: '合成請假學生', first_class_date: '2026-12-01', is_active_course: true, subject: 'Math', subject_name: '數學',
        teacher_id: 7, teacher_name: '合成老師', branch_id: 1, class_type: 'one_on_one', status: 'active',
        payment_type: 'session', payment_status: 'unpaid', ScheduleMode: 'count', sessions_purchased: 2,
        sessions_used: 1, remaining_sessions: 1, rate_per_30min: 500, start_time: '16:00',
        days_of_week: [2], duration_hours: 1,
      };
      const lessons = ['leave', 'attended'].map((status, index) => ({
        id: 680 + index, student_class_id: 610, session_date: index ? '2026-12-08' : '2026-12-01',
        start_time: '16:00', end_time: '17:00', status, branch_id: 1,
      }));
      const previews = [], writes = [];
      await page.setViewportSize({ width, height: 844 });
      await page.clock.setFixedTime(new Date('2026-12-09T03:00:00Z'));
      await page.addInitScript(user => {
        localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'local-e2e-only', user }));
        localStorage.setItem('alltrue_text_size', 'large');
        localStorage.setItem('app_branch', '1');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'local-e2e-only');
      }, director);
      await page.route('**/*', route => new URL(route.request().url()).origin === new URL(baseURL).origin
        ? route.fallback() : route.abort('blockedbyclient'));
      await page.route('**/api/v1/**', route => {
        const req = route.request();
        const { pathname } = new URL(req.url());
        if (pathname === '/api/v1/schedules/leave-cascade-preview') {
          previews.push(req.postDataJSON());
          return route.fulfill({ status: 422, json: { code: 'undo_leave_blocked',
            message: '後續堂次 2026-12-08 16:00 已有點名紀錄，無法自動取消請假。請保留原紀錄，交由總部核對。',
          } });
        }
        if (pathname === '/api/v1/student-classes/session-dates') {
          return route.fulfill({ json: { 610: { materialized: lessons, projected: [] } } });
        }
        if (req.method() !== 'GET' && req.method() !== 'HEAD') writes.push(pathname);
        if (pathname === '/api/v1/me') return route.fulfill({ json: director });
        if (pathname === '/api/v1/branches' || pathname === '/api/v1/campuses') {
          return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
        }
        if (pathname.endsWith('/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (pathname === '/api/v1/student-classes') return route.fulfill({ json: { data: [course], total: 1, current_page: 1, last_page: 1 } });
        if (pathname === '/api/v1/class-sessions') return route.fulfill({ json: { data: lessons } });
        return route.fulfill({ json: { data: [], total: 0 } });
      });
      await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
      await dismissOverlays(page);
      const row = page.locator('[data-contract-id="610"]');
      if (process.env.VITE_COURSE_MANAGER_V1 === 'true') {
        await row.getByRole('button', { name: /查看上課日期/ }).click();
        await page.getByTestId('course-manager-session-list').getByRole('button', { name: /請假/ }).click();
      } else {
        await row.locator('.action-menu-trigger').click();
        await page.getByRole('menuitem', { name: '詳情', exact: true }).click();
        await page.locator('.dates-chip-grid .date-chip').filter({ hasText: '請假' }).click();
      }
      const modal = page.locator('.session-edit-modal');
      expect(previews).toEqual([]);
      await modal.getByRole('button', { name: '取消請假', exact: true }).click();
      await expect(modal.getByRole('alert')).toContainText('2026-12-08 16:00');
      await expect(page.getByRole('alertdialog')).toHaveCount(0);
      expect(await modal.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      expect(previews).toEqual([{ action: 'undo_leave', class_session_id: 680 }]);
      await page.screenshot({ animations: 'disabled', path: path.join(outDir, 'leave-undo-' + width + '.png') });
      await modal.getByRole('button', { name: '填寫核對需求' }).click();
      await expect(page.locator('#bug-related-reference')).toBeVisible();
      await expect(page.locator('#bug-report-description')).toBeEditable();
      await expect(page.locator('#bug-related-reference')).toHaveValue('堂次ID 680');
      await expect(page.locator('#bug-report-description')).toHaveValue(/2026-12-08 16:00/);
      await page.screenshot({ animations: 'disabled', path: path.join(outDir, 'leave-review-' + width + '.png') });
      expect(writes).toEqual([]);
    });
  }
});

test.describe('student lesson actions on iPhone', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height, historical] of [[390, 844, false], [402, 874, false], [390, 844, true], [402, 874, true]]) {
    test(`identifies the ${historical ? 'historical cancelled' : 'second same-day'} lesson at ${width}px`, async ({ page, baseURL }) => {
      const director = { id: 9001, name: '合成主任', role: 'director', campuses: [1], must_change_password: false };
      const student = { id: 99, name: '合成堂次學生', status: 'active', enable: 1 };
      const current = { id: 501, student_id: 99, student_name: student.name, subject: 'Math', subject_name: '數學',
        class_type: 'one_on_one', schedule_mode: 'count', payment_type: 'session',
        status: 'active', branch_id: 1, teacher_name: '合成老師', sessions_purchased: 8, remaining_sessions: 6,
        history_reason: null, is_active_course: true };
      const history = { ...current, id: 502, status: 'inactive', history_reason: 'completed',
        closed_reason: 'completed', is_active_course: false, sessions_used: 8, remaining_sessions: 0 };
      const pendingAmendment = { ...history, id: 503, subject: 'English', subject_name: '英文',
        closed_reason: 'contract_amended', history_reason: null, payment_status: 'review_required' };
      const session = (id, courseId, date, start, end, status) => ({
        id, student_class_id: courseId, session_date: date, start_time: start, end_time: end, status, branch_id: 1,
      });
      const sessions = [
        session(701, 501, '2026-12-12', '15:00', '16:30', 'scheduled'),
        session(702, 501, '2026-12-12', '18:00', '19:30', 'scheduled'),
        session(703, 502, '2026-12-05', '15:00', '16:30', 'cancelled'),
        session(704, 502, '2026-12-05', '18:00', '19:30', 'completed'),
        session(705, 502, '2026-12-26', '15:00', '16:30', 'scheduled'),
      ];
      const writes = [];
      await page.setViewportSize({ width, height });
      await page.emulateMedia({ reducedMotion: 'reduce' });
      await page.clock.setFixedTime(new Date('2026-12-09T03:00:00Z'));
      await page.addInitScript((user) => {
        localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'local-e2e-only', user }));
        localStorage.setItem('alltrue_text_size', 'large');
        localStorage.setItem('app_branch', '1');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'local-e2e-only');
        Object.defineProperty(navigator, 'standalone', { value: true });
      }, director);
      await page.route('**/*', route => new URL(route.request().url()).origin === new URL(baseURL).origin
        ? route.fallback() : route.abort('blockedbyclient'));
      await page.route('**/api/v1/**', route => {
        const request = route.request();
        const { pathname, searchParams } = new URL(request.url());
        if (pathname === '/api/v1/me') return route.fulfill({ json: director });
        if (pathname === '/api/v1/branches' || pathname === '/api/v1/campuses') {
          return route.fulfill({ json: [{ id: 1, name: '合成分校', code: 'local' }] });
        }
        if (pathname.endsWith('/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (pathname === '/api/v1/students') return route.fulfill({ json: { data: [student], total: 1 } });
        if (pathname === '/api/v1/student-classes') {
          const courseId = searchParams.get('course_id');
          const courses = [current, history, pendingAmendment];
          const data = courseId ? courses.filter(course => course.id === Number(courseId)) : courses;
          return route.fulfill({ json: { data, total: data.length } });
        }
        if (pathname === '/api/v1/class-sessions') {
          const ids = (searchParams.get('student_class_ids') || searchParams.get('student_class_id') || '501,502').split(',');
          const hideHistoryFuture = searchParams.get('exclude_history_future') === '1';
          const data = sessions.filter(row => ids.includes(String(row.student_class_id))
            && !(hideHistoryFuture && row.id === 705));
          const byClass = ids.includes('501')
            ? { 501: [{ date: '2026-12-13', start_time: '17:00', end_time: '18:30' }] }
            : {};
          return route.fulfill({ json: { data, total: data.length, projected: { by_class: byClass } } });
        }
        if (request.method() !== 'GET' && /\/class-sessions\/|\/student-classes\/\d+/.test(pathname)) writes.push(pathname);
        return route.fulfill({ json: { data: [], total: 0 } });
      });
      await page.goto('/app-pilot-mount.html?app_page=students&branch_id=1');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
      await dismissOverlays(page);
      await page.getByRole('button', { name: '展開課程：合成堂次學生', exact: true }).tap();
      const workingCourses = page.getByRole('list', { name: '目前課程', exact: true });
      await expect(workingCourses.locator('[data-course-id="503"]')).toBeVisible();
      await expect(page.locator('[data-metric="active"] dd')).toHaveText('1');
      const source = historical ? page.locator('.student-course-dates--history') : page.locator('[data-course-id="501"]');
      if (historical) {
        await page.getByRole('button', { name: '歷史課程 1 筆', exact: true }).tap();
        await expect(source.getByText('2026-12-26', { exact: false })).toHaveCount(0);
      }
      const action = source.getByRole('button', { name: historical
        ? /堂次操作：2026-12-05.*15:00/ : /堂次操作：2026-12-12.*18:00/ });
      await expect(action).toBeVisible();
      if (!historical) {
        const forecast = source.getByRole('listitem').filter({ hasText: '2026-12-13' });
        await expect(forecast).toContainText('預排');
        await expect(forecast.getByRole('button')).toHaveCount(0);
      }
      const bounds = await action.boundingBox();
      expect(bounds.height).toBeGreaterThanOrEqual(44);
      expect(bounds.x).toBeGreaterThanOrEqual(0);
      expect(bounds.x + bounds.width).toBeLessThanOrEqual(width + 1);
      const lookup = page.waitForRequest(request => new URL(request.url()).searchParams.get('course_id') === (historical ? '502' : '501'));
      await action.tap();
      expect(new URL((await lookup).url()).searchParams.get('student_id')).toBe('99');
      const drawer = page.locator('[aria-labelledby="cm-title"]');
      await expect(drawer.getByRole('tab', { name: '堂次' })).toHaveAttribute('aria-selected', 'true');
      const list = drawer.getByTestId('course-manager-session-list');
      const showAll = drawer.getByRole('button', { name: '查看全部堂次', exact: true });
      if (historical) {
        await expect(list).toHaveCount(0);
        const cancelled = drawer.getByTestId('course-manager-cancelled-list');
        await expect(cancelled).toContainText('15:00');
        await expect(cancelled.getByRole('button', { name: '復原', exact: true })).toBeVisible();
      } else {
        await expect(list.getByTestId('lesson-reschedule')).toHaveCount(1);
        await expect(list.getByTestId('lesson-reschedule')).toHaveAccessibleName(/18:00/);
        await expect(list.getByTestId('lesson-reschedule')).toHaveAccessibleName(/調課或換老師/);
        await expect(list.getByTestId('lesson-substitute')).toHaveCount(0);
        await expect(list).not.toContainText('15:00');
      }
      await showAll.tap();
      await expect(showAll).toHaveCount(0);
      await expect(list).toContainText('18:00');
      if (historical) await expect(drawer.getByTestId('course-manager-cancelled-list')).toContainText('15:00');
      else await expect(list).toContainText('15:00');
      expect(await drawer.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      expect(writes).toEqual([]);
    });
  }
});

test.describe('course settings on iPhone', () => {
  for (const [model, width, height] of [['iPhone 17', 402, 874], ['iPhone 17e', 390, 844]]) {
    test(`large labels and direct field editing on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.route('**/api/v1/**', (route) => route.fulfill({ json: { data: [] } }));
      await page.goto('/pilot-mount.html?page=course-manager&tab=settings');
      const form = page.getByTestId('course-manager-settings').locator('.course-form-wrapper');

      await expect(form.getByRole('heading', { name: '基本資料' })).toHaveCSS('font-size', '24px');
      await expect(form.getByRole('combobox', { name: '科目' })).toHaveCSS('font-size', '19px');
      await expect(form.getByRole('combobox', { name: '老師' }).locator('option:checked')).toHaveText('測試老師');
      await form.getByRole('combobox', { name: '老師' }).selectOption('3001');
      const effectiveDate = form.getByTestId('teacher-effective-date');
      const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Taipei' }).format(new Date());
      await expect(effectiveDate).toHaveAttribute('max', today);
      await effectiveDate.fill('2099-12-31');
      await expect(form.getByRole('alert').filter({ hasText: '今天或更早' })).toBeVisible();
      await expect(form.getByRole('alert').filter({ hasText: /調課或換老師|代課/ })).toBeVisible();
      await effectiveDate.fill(today);
      await expect(effectiveDate).toHaveAttribute('aria-invalid', 'false');
      await expect(form.getByRole('alert').filter({ hasText: /調課或換老師|代課/ })).toHaveCount(0);
      await expect(form.getByLabel('繳費日期（選填）')).toHaveCSS('font-size', '19px');
      await expect(form.getByText(/每一列是一個固定時段/)).toHaveCSS('font-size', '17px');
      for (const control of await form.locator('input, select, textarea').all()) {
        if (!await control.isVisible()) continue;
        const box = await control.boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      }

      const rate = form.getByRole('spinbutton', { name: '單堂費用（元）' });
      await form.locator('label').filter({ hasText: '單堂費用（元）' }).click();
      await expect(rate).toBeFocused();
      await expect(rate).toHaveValue('1500');
      await expect(form.getByRole('spinbutton', { name: '購買堂數' })).toHaveValue('8');
      const memo = form.getByRole('textbox', { name: '備註' });
      await form.locator('label').filter({ hasText: /^備註$/ }).click();
      await expect(memo).toBeFocused();
      await memo.fill('教室已核對');
      await expect(memo).toHaveValue('教室已核對');
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const axe = await new AxeBuilder({ page }).include('.course-form-wrapper')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze();
      expect(axe.violations).toEqual([]);
    });
  }
});

test.describe('course dates on iPhone', () => {
  test.use({ hasTouch: true, isMobile: true });
  const managerEnabled = process.env.VITE_COURSE_MANAGER_V1 === 'true';

  for (const [model, width, height] of [['iPhone 17', 402, 874], ['iPhone 17e', 390, 844]]) {
    test(`opens the dates list ${managerEnabled ? 'in one tap' : 'through course details'} on ${model}`, async ({ page, baseURL }) => {
      const origin = new URL(baseURL).origin;
      await page.setViewportSize({ width, height });
      await page.clock.setFixedTime(new Date('2026-08-01T12:00:00+08:00'));
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.route('**/*', (route) => new URL(route.request().url()).origin === origin
        ? route.fallback() : route.abort('blockedbyclient'));
      await installApiMocks(page, 'normal', 'course');
      await page.route('**/api/v1/student-classes?**', (route) => route.fulfill({ json: {
        data: [{
          id: 801, student_id: 2000, student_name: '測試學生甲', subject: 'Math',
          teacher_id: 3000, teacher_name: '測試老師', status: 'active', branch_id: 1,
          first_class_date: '2026-08-05', class_type: 'one_on_one',
        }],
        total: 1, current_page: 1, last_page: 1,
      } }));
      const dates = ['2026-08-05', '2026-08-12'];
      const sessions = dates.map((session_date, index) => ({
        id: 810 + index, student_class_id: 801, student_id: 2000, teacher_id: 3000,
        session_date, start_time: '17:00', end_time: '19:00', status: 'scheduled', branch_id: 1,
      }));
      await installCoursePlanningRead(page, origin, {
        branchId: 1, courseId: 801, readWindow: async () => ({ materialized: sessions, projected: [] }),
      });

      await page.goto('/pilot-mount.html?page=course&mode=normal');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
      await dismissOverlays(page);
      const row = page.locator('[data-contract-id="801"]');
      const button = row.getByRole('button', {
        name: '查看上課日期：測試學生甲，數學，2026-08-05', exact: true,
      });
      if (!managerEnabled) {
        await expect(button).toHaveCount(0);
        await row.getByRole('button', { name: '數學 的更多課程操作' }).tap();
        await page.getByRole('menuitem', { name: '詳情', exact: true }).tap();
        const sessionDates = page.locator('.dates-panel .dates-chip-grid .chip-date');
        await expect(sessionDates).toHaveCount(2);
        await expect(sessionDates.nth(0)).toContainText('08/05');
        await expect(sessionDates.nth(1)).toContainText('08/12');
        return;
      }

      await expect(button).toBeVisible();
      await button.scrollIntoViewIfNeeded();
      const box = await button.boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(44);
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      await button.tap();

      const drawer = page.getByRole('dialog').and(page.getByTestId('course-manager'));
      await expect(drawer).toBeVisible();
      await expect(drawer.getByRole('tab', { name: '堂次', exact: true })).toHaveAttribute('aria-selected', 'true');
      const sessionDates = drawer.locator('.cmw__session-list .cmw__session-date');
      await expect(sessionDates).toHaveCount(2);
      await expect(sessionDates.nth(0)).toContainText('08/05');
      await expect(sessionDates.nth(1)).toContainText('08/12');
      await drawer.getByTestId('course-manager-close').tap();
      await expect(drawer).toHaveCount(0);

      await button.focus();
      await button.press('Enter');
      await expect(drawer.getByRole('tab', { name: '堂次', exact: true })).toHaveAttribute('aria-selected', 'true');
      await page.keyboard.press('Escape');
      await expect(drawer).toHaveCount(0);
      await expect(button).toBeFocused();
    });
  }
});

// #561/#562: exercise the actual paid-course entry and PUT, with synthetic records only.
for (const width of [375, 1280]) {
  test(`paid schedule-only entry preserves financial fields and errors @${width}`, async ({ page }, testInfo) => {
    const managerEnabled = process.env.VITE_COURSE_MANAGER_V1 === 'true';
    await page.setViewportSize({ width, height: 900 });
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort('blockedbyclient'));
    await installApiMocks(page, 'normal', 'course');
    const course = { id: 4201, student_id: 900561, student_name: '合成學生', subject: 'Math', teacher_id: 3000,
      teacher_name: '合成老師', data_source: 'laravel', branch_id: 1, branch_name: '合成分校', room_name: 'A',
      status: 'active', ScheduleMode: 'count', payment_type: 'session', class_type: 'one_on_one',
      sessions_purchased: 8, sessions_used: 3, remaining_sessions: 5, payment_status: 'paid',
      legacy_paid_flag_only: false, Rate: 1600, rate_per_30min: 1600, rate_unit: 'session', Charge: 12000, charge: 12000,
      first_class_date: '2030-01-07', SessionDuration: 120, week: 1, time: '20:00', duration_hours: 2, days_of_week: [1],
      day_time_slots: [{ day: 1, start_time: '20:00', duration_hours: 2 }], start_time: '20:00', end_time: '22:00' };
    const puts = [];
    let conflict = true;
    await page.route('**/api/v1/student-classes?**', (route) => route.fulfill({ json: {
      data: [course], total: 1, current_page: 1, last_page: 1,
    } }));
    await page.route('**/api/v1/student-classes/4201/editability', (route) => route.fulfill({ json: {
      editable: true, reasons: [], fields: {},
    } }));
    await page.route('**/api/v1/student-classes/4201', (route) => {
      if (route.request().method() !== 'PUT') return route.fulfill({ json: { data: course } });
      const body = route.request().postDataJSON();
      puts.push(body);
      if (conflict) return route.fulfill({ status: 409, json: { message: '合成衝堂：老師於此時段已有課程，請選其他時間。' } });
      Object.assign(course, { days_of_week: body.days_of_week, start_time: body.start_time,
        day_time_slots: body.day_time_slots.map((slot) => ({ ...slot, duration_hours: slot.duration_minutes / 60 })) });
      return route.fulfill({ json: { data: course, session_sync: { updated_future_sessions: 5 } } });
    });
    await page.route('**/api/v1/teachers?**', (route) => route.fulfill({ json: { data: [{ id: 3000, username: '合成老師', name: '合成老師' }] } }));
    await page.route('**/api/v1/class-sessions**', (route) => {
      const projected = new URL(route.request().url()).pathname.endsWith('/projection');
      const data = [{ id: 6201, student_class_id: 4201, student_id: 900561, session_date: '2030-01-07',
        start_time: '20:00', end_time: '22:00', status: 'scheduled', teacher_id: 3000, branch_id: 1 }];
      return route.fulfill({ json: projected
        ? { api_kind: 'projection', completeness: 'full', data: [], by_class: {} }
        : { data, total: 1, current_page: 1, last_page: 1 } });
    });
    await page.goto('/pilot-mount.html?page=course&mode=normal');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    if (managerEnabled) {
      await page.getByTestId('course-manager-open').click();
      await page.getByRole('tab', { name: '帳務', exact: true }).click();
    }
    const adjust = page.getByRole('button', { name: '合約／堂次調整', exact: true });
    const openAdjust = async () => {
      if (managerEnabled) await adjust.click();
      else {
        await page.locator('.course-row').getByRole('button', { name: /更多/ }).click();
        await page.getByRole('menuitem', { name: '合約／堂次調整', exact: true }).click();
      }
    };
    await openAdjust();
    const choice = page.getByRole('dialog', { name: '合約／堂次調整', exact: true });
    await expect(choice).toBeVisible();
    await expect(page.getByTestId('contract-adjust-schedule')).toBeVisible();
    await expect(page.getByTestId('contract-adjust-fixed-schedule')).toBeVisible();
    await expect(choice.getByRole('button', { name: /未付款，更正堂數/ })).toBeDisabled();
    // The overlay fades in for 200ms; audit its settled colours, as overlay-layout does.
    await choice.locator('..').evaluate(async (el) => {
      await Promise.all(el.getAnimations({ subtree: true }).map((animation) => animation.finished));
    });
    const a11y = await new AxeBuilder({ page }).include('.adjustment-choice-modal').analyze();
    expect(a11y.violations.filter((v) => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    const bounds = await choice.boundingBox();
    expect(bounds.x).toBeGreaterThanOrEqual(0);
    expect(bounds.x + bounds.width).toBeLessThanOrEqual(width + 1);
    await choice.screenshot({ path: testInfo.outputPath('paid-schedule-choice.png') });
    await page.keyboard.press('Tab');
    expect(await choice.evaluate((el) => el.contains(document.activeElement))).toBe(true);
    await page.keyboard.press('Escape');
    await expect(choice).toHaveCount(0);
    if (managerEnabled) await expect(adjust).toBeFocused();
    await openAdjust();
    await page.getByTestId('contract-adjust-schedule').click();
    if (managerEnabled) {
      await expect(page.getByRole('tab', { name: '堂次', exact: true })).toHaveAttribute('aria-selected', 'true');
      await expect(page.getByTestId('lesson-reschedule').first()).toBeVisible();
      await page.getByRole('tab', { name: '帳務', exact: true }).click();
    } else {
      await expect(page.locator('.session-edit-modal')).toContainText('2030-01-07');
      await page.locator('.session-edit-modal').getByRole('button', { name: '返回', exact: true }).click();
      await page.locator('.session-edit-modal').getByRole('button', { name: '關閉', exact: true }).click();
    }
    expect(puts).toEqual([]);
    await openAdjust();
    await page.getByTestId('contract-adjust-fixed-schedule').click();
    await expect(page.getByTestId('course-schedule-only')).toBeVisible();
    await expect(page.getByLabel('第1天時數', { exact: true })).toBeDisabled();
    await expect(page.getByLabel('第1天時數', { exact: true })).toHaveValue('2');
    await expect(page.locator('.course-form-wrapper')).not.toContainText('費用與繳費');
    await page.locator('.course-form-wrapper').screenshot({ path: testInfo.outputPath('paid-schedule-form.png') });
    await page.getByLabel('第1天星期', { exact: true }).selectOption('3');
    await page.getByLabel('第1天開始時間', { exact: true }).selectOption('18:00');
    const save = page.getByRole('button', { name: managerEnabled ? '儲存課程設定' : '儲存', exact: true });
    await save.click();
    await expect(page.getByText('合成衝堂：老師於此時段已有課程，請選其他時間。', { exact: true }).first()).toBeVisible();
    expect(puts).toHaveLength(1);
    const expected = { days_of_week: [3], start_time: '18:00', end_time: '20:00',
      day_time_slots: [{ day: 3, start_time: '18:00', duration_minutes: 120 }], force_rebuild_if_mismatch: true };
    expect(puts[0]).toEqual(expected);
    expect(course.Charge).toBe(12000);
    conflict = false;
    await save.click();
    await expect.poll(() => puts.length).toBe(2);
    expect(puts[1]).toEqual(expected);
    if (managerEnabled) await expect(page.getByLabel('第1天開始時間', { exact: true })).toHaveValue('18:00');
    else await expect(page.getByTestId('course-schedule-only')).toHaveCount(0);
    expect(course.sessions_purchased).toBe(8);
    expect(course.payment_status).toBe('paid');
    expect(course.Charge).toBe(12000);
    if (managerEnabled) {
      // #4916: back to the window's overview, then 設定 again: the full editor (with fees) returns, not schedule-only.
      // The earlier 409 toast (fixed, bottom) can cover the button; it times out on its own.
      await expect(page.locator('.twu-stack').getByText('合成衝堂：老師於此時段已有課程，請選其他時間。', { exact: true })).toHaveCount(0, { timeout: 15_000 });
      await page.getByTestId('course-manager-settings-back').click();
      await page.getByRole('tab', { name: '設定', exact: true }).click();
      await expect(page.getByTestId('course-schedule-only')).toHaveCount(0);
      await expect(page.locator('.course-form-wrapper')).toContainText('費用與繳費');
    }
    // A mixed 2h/1h cadence cannot promise unchanged lesson lengths after remapping weekdays.
    course.days_of_week = [3, 5];
    course.day_time_slots.push({ day: 5, start_time: '20:00', duration_hours: 1 });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    if (managerEnabled) {
      await page.getByTestId('course-manager-open').click();
      await page.getByRole('tab', { name: '帳務', exact: true }).click();
    }
    await openAdjust();
    await expect(page.getByTestId('contract-adjust-fixed-schedule')).toHaveCount(0);
    await expect(page.getByTestId('contract-adjust-schedule')).toBeVisible();
    // Native rounded 91min -> 1.5h is not proof that a 90min roundtrip preserves the contract.
    Object.assign(course, { SessionDuration: 91, duration_hours: 1.5, days_of_week: [1],
      day_time_slots: [{ day: 1, start_time: '20:00', duration_hours: 1.5 }] });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    if (managerEnabled) {
      await page.getByTestId('course-manager-open').click();
      await page.getByRole('tab', { name: '帳務', exact: true }).click();
    }
    await openAdjust();
    await expect(page.getByTestId('contract-adjust-fixed-schedule')).toHaveCount(0);
    await expect(page.getByTestId('contract-adjust-schedule')).toBeVisible();
    expect(pageErrors).toEqual([]);
  });
}
import path from 'node:path';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.UI_FOUNDATION_SHOT_DIR
  || path.resolve(__dirname, '../../docs/design/evidence/raw');

const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 900 },
  { name: '1440', width: 1440, height: 900 },
];

// #559 consolidates history; #527 newest-first order remains within each collection.
for (const viewport of [{ width: 375, height: 844 }, { width: 1280, height: 900 }]) {
  test(`single history collection with newest contracts in each list @${viewport.width}`, async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.setViewportSize(viewport);
    // Every response is synthetic. Any unmocked external request is blocked.
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort('blockedbyclient'));
    await installApiMocks(page, 'normal', 'course');
    const contract = (id, reason = null) => ({
      id, student_id: 900493, student_name: '合成學生', teacher_name: `Chronology${id}`,
      subject: 'english', first_class_date: id === 50 ? '2025-01-01' : `2026-0${id / 10}-01`, status: reason ? 'inactive' : 'active',
      history_reason: reason, closed_reason: reason, is_active_course: !reason,
      ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8,
      sessions_used: reason ? 8 : 3, remaining_sessions: reason ? 0 : 5, payment_status: 'paid',
    });
    await page.route('**/api/v1/student-classes?**', (route) => route.fulfill({ json: {
      data: [contract(50), { ...contract(40, 'completed'), closed_reason: 'settled_pending', payment_status: 'review_required', usage_balance_status: 'review_required' }, contract(30), contract(20, 'settled'), contract(10)],
      total: 5, current_page: 1, last_page: 1,
    } }));
    await page.goto('/pilot-mount.html?page=course&mode=normal');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    const toggles = page.locator('.history-section__toggle');
    await expect(toggles).toHaveCount(1);
    await expect(toggles).toContainText('2 筆');
    await expect(toggles).toContainText('1 筆需留意');
    const targets = await toggles.evaluateAll((buttons) => buttons.map((button) => button.getAttribute('aria-controls')));
    expect(new Set(targets).size).toBe(1);
    await toggles.focus();
    await page.keyboard.press('Enter');
    await expect(toggles).toHaveAttribute('aria-expanded', 'true');
    const rows = page.locator('.course-row, .history-course-card');
    await expect(rows).toHaveCount(5);
    expect(await rows.evaluateAll((nodes) => nodes.map((node) => Number(node.textContent.match(/Chronology(\d+)/)?.[1]))))
      .toEqual([50, 30, 10, 40, 20]);
    for (const [index, row] of (await rows.all()).entries()) {
      const date = ['2025-01-01', '2026-03-01', '2026-01-01', '2026-04-01', '2026-02-01'][index];
      // A course row shows 「開課 date」 as one line; a history card shows the label (dt) over the date (dd).
      const isHistory = await row.evaluate((node) => node.classList.contains('history-course-card'));
      if (isHistory) await expect(row.locator('dt', { hasText: '開課' }).locator('xpath=following-sibling::dd')).toHaveText(date);
      else await expect(row.getByText(`開課 ${date}`, { exact: true })).toBeVisible();
    }
    const positions = await rows.evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().top));
    expect(positions).toEqual([...positions].sort((a, b) => a - b));
    for (const row of await rows.all()) {
      await row.scrollIntoViewIfNeeded();
      await expect(row).toBeInViewport();
    }
    for (const id of targets) await expect(page.locator(`[id="${id}"]`)).toHaveCount(1);
    const accessibility = await new AxeBuilder({ page }).include('.history-section').analyze();
    expect(accessibility.violations.filter(v => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    const bounds = await page.locator('.group-table-wrap').first().boundingBox();
    expect(bounds.x).toBeGreaterThanOrEqual(0);
    expect(bounds.x + bounds.width).toBeLessThanOrEqual(viewport.width + 1);
    await rows.first().scrollIntoViewIfNeeded();
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `course-chronology-${viewport.width}.png`), fullPage: true });
    await toggles.focus();
    await page.keyboard.press('Space');
    await expect(toggles).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('.history-course-card')).toHaveCount(0);
    await expect(page.locator('.course-row')).toHaveCount(3);
    expect(pageErrors).toEqual([]);
  });
}

async function openPilot(page, { pageName, mode, viewport, authProfile = null, configure = null }) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  const mocks = await installApiMocks(page, mode, pageName, authProfile, authProfile?.onAuthRequest);
  if (authProfile?.initialActingAs) {
    await page.addInitScript((actingAs) => {
      localStorage.setItem('alltrue_acting_as', actingAs);
    }, authProfile.initialActingAs);
  }
  if (configure) await configure(page);
  await page.goto(`/pilot-mount.html?page=${pageName}&mode=${mode}`);
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
  return mocks;
}

// #5141 visual follow-up: normal learning fixtures must render an empty queue,
// not the strict production reader's error state for an incomplete page DTO.
for (const width of [375, 1280]) {
  test(`learning visual fixture normal empty page @${width}`, async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
    await openPilot(page, { pageName: 'learning', mode: 'normal', viewport: { width, height: 812 } });
    await expect(page.getByText('目前沒有待主任核准的評量', { exact: true })).toBeVisible();
    await expect(page.locator('.lr-error-state')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '重新載入', exact: true })).toHaveCount(0);
  });

  test(`learning visual fixture existing error state @${width}`, async ({ page }) => {
    await openPilot(page, { pageName: 'learning', mode: 'error', viewport: { width, height: 812 } });
    await expect(page.locator('.lr-error-state')).toBeVisible();
    await expect(page.getByText('評量資料載入失敗', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: '重新載入', exact: true })).toBeVisible();
    await expect(page.locator('.lr-empty-state')).toHaveCount(0);
  });
}

test.describe('UI foundation — real Vue page evidence', () => {
  test.describe.configure({ mode: 'serial' });

  const inboxModes = ['normal', 'loading', 'empty', 'error', 'long', 'disabled'];
  const studentModes = ['normal', 'empty', 'dense', 'long', 'focus', 'mobile-scroll'];

  for (const vp of viewports) {
    for (const mode of inboxModes) {
      test(`inbox ${mode} @${vp.name}`, async ({ page }) => {
        fs.mkdirSync(outDir, { recursive: true });
        const mocks = await openPilot(page, { pageName: 'inbox', mode: mode === 'disabled' ? 'disabled' : mode, viewport: vp });

        if (mode === 'loading') {
          await expect(page.getByTestId('at-skeleton')).toBeVisible({ timeout: 10_000 });
          await page.locator('.notifications-page').screenshot({
            path: path.join(outDir, `vue-inbox-loading-${vp.name}.png`),
          });
          mocks.releaseHang();
          return;
        }

        if (mode === 'empty') {
          await expect(page.getByText('目前沒有待辦案件')).toBeVisible({ timeout: 10_000 });
        } else if (mode === 'error') {
          await expect(page.getByText('案件狀態暫時無法更新').first()).toBeVisible({ timeout: 10_000 });
        } else {
          await expect(page.getByText('主任收件匣')).toBeVisible({ timeout: 10_000 });
          await expect(page.getByText('測試學生', { exact: false }).first()).toBeVisible({ timeout: 10_000 });
        }

        if (mode === 'disabled') {
          const prev = page.getByRole('button', { name: '上一頁' }).first();
          if (await prev.count()) {
            await expect(prev).toBeDisabled();
          } else {
            // Single-page mock still exposes primary CTA; assert disabled sync button on ops lane is N/A.
            // Ensure case CTA remains enabled while pager prev (if present) is disabled — already checked.
            await expect(page.getByRole('button', { name: '安排補課' }).first()).toBeEnabled();
          }
        }

        await page.locator('.notifications-page').screenshot({
          path: path.join(outDir, `vue-inbox-${mode}-${vp.name}.png`),
        });
      });
    }

    for (const mode of studentModes) {
      test(`students ${mode} @${vp.name}`, async ({ page }) => {
        fs.mkdirSync(outDir, { recursive: true });
        const apiMode = mode === 'focus' || mode === 'mobile-scroll' ? (mode === 'mobile-scroll' ? 'dense' : 'normal') : mode;
        await openPilot(page, { pageName: 'students', mode: apiMode, viewport: vp });

        await expect(page.getByText('學生管理')).toBeVisible({ timeout: 10_000 });

        if (mode === 'empty') {
          await expect(page.getByText('目前沒有進行中的學生/課程').or(page.getByText('目前無學生資料'))).toBeVisible({ timeout: 10_000 });
        } else {
          await expect(page.getByText('測試學生', { exact: false }).first()).toBeVisible({ timeout: 10_000 });
        }

        if (mode === 'focus') {
          const addBtn = page.getByRole('button', { name: '新增學生' }).first();
          await addBtn.focus();
          await expect(addBtn).toBeFocused();
        }

        if (mode === 'mobile-scroll' && vp.name === '390') {
          const wrap = page.locator('.table-scroll-wrap');
          await expect(wrap).toBeVisible();
          const scrollWidth = await wrap.evaluate((el) => el.scrollWidth);
          const clientWidth = await wrap.evaluate((el) => el.clientWidth);
          expect(scrollWidth).toBeGreaterThanOrEqual(clientWidth);
          await wrap.evaluate((el) => { el.scrollLeft = Math.min(120, el.scrollWidth); });
        }

        await page.locator('.students-page').screenshot({
          path: path.join(outDir, `vue-students-${mode}-${vp.name}.png`),
        });
      });
    }
  }

  test('inbox tabs expose a linked keyboard workspace', async ({ page }) => {
    await openPilot(page, {
      pageName: 'inbox',
      mode: 'normal',
      viewport: { width: 390, height: 844 },
    });

    const casesTab = page.getByRole('tab', { name: '待辦案件' });
    const opsTab = page.getByRole('tab', { name: '營運通知' });
    await expect(casesTab).toHaveAttribute('id', 'notifications-tab-cases');
    await expect(casesTab).toHaveAttribute('aria-controls', 'notifications-panel-cases');
    await expect(casesTab).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('#notifications-panel-cases')).toHaveAttribute('role', 'tabpanel');
    await expect(page.locator('#notifications-panel-cases')).toHaveAttribute('aria-labelledby', 'notifications-tab-cases');

    await opsTab.focus();
    await opsTab.press('Enter');
    await expect(opsTab).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('#notifications-panel-ops')).toHaveAttribute('role', 'tabpanel');
    await expect(page.locator('#notifications-panel-ops')).toHaveAttribute('aria-labelledby', 'notifications-tab-ops');
  });

  for (const vp of viewports) {
    test(`page header keeps actions reachable @${vp.name}`, async ({ page }) => {
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
      });
      page.on('requestfailed', (request) => { if (isFontCdn(request)) return;
        failedRequests.push(`${request.method()} ${request.url()} — ${request.failure()?.errorText || 'failed'}`);
      });

      await openPilot(page, {
        pageName: 'inbox',
        mode: 'long',
        viewport: vp,
      });

      const header = page.getByTestId('at-page-header');
      const action = header.getByRole('button', { name: '通知設定', exact: true });
      await expect(action).toBeVisible();
      await action.focus();
      await expect(action).toBeFocused();

      const metrics = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
      }));
      expect(metrics.scrollWidth).toBeLessThanOrEqual(metrics.clientWidth);

      const actionBox = await action.boundingBox();
      if (vp.width <= 768) {
        expect(actionBox?.height || 0).toBeGreaterThanOrEqual(44);
        expect(actionBox?.width || 0).toBeGreaterThan(0);
      }

      expect(consoleErrors, `瀏覽器 console errors：\n${consoleErrors.join('\n')}`).toEqual([]);
      expect(failedRequests, `失敗的網路請求：\n${failedRequests.join('\n')}`).toEqual([]);

      fs.mkdirSync(outDir, { recursive: true });
      await page.locator('.notifications-page').screenshot({
        path: path.join(outDir, `vue-inbox-page-header-long-${vp.name}.png`),
      });
    });
  }

  for (const vp of viewports) {
    test(`inbox operations controls remain reachable @${vp.name}`, async ({ page }) => {
      fs.mkdirSync(outDir, { recursive: true });
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
      });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));

      await openPilot(page, {
        pageName: 'inbox',
        mode: 'long',
        viewport: vp,
      });
      await page.getByRole('tab', { name: '營運通知' }).click();

      await expect(page.getByTestId('at-filter-bar')).toBeVisible();
      await expect(page.getByTestId('at-toolbar')).toBeVisible();
      const controls = page.locator('.at-filter-bar select, .at-filter-bar label:has(input[type="checkbox"]), .at-toolbar button, .notification-action');
      await expect(controls.first()).toBeVisible();
      await expect(page.getByRole('button', { name: '前往帳務中心' }).first()).toBeVisible();

      const dimensions = await controls.evaluateAll((elements) => elements.map((element) => ({
        height: element.getBoundingClientRect().height,
        visible: Boolean(element.offsetWidth || element.offsetHeight || element.getClientRects().length),
      })));
      expect(dimensions.every(({ visible }) => visible)).toBe(true);
      if (vp.width <= 640) {
        expect(dimensions.filter(({ height }) => height > 0).every(({ height }) => height >= 44)).toBe(true);
      }

      const firstAction = page.getByRole('button', { name: '前往帳務中心' }).first();
      await firstAction.focus();
      await expect(firstAction).toBeFocused();
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);

      await page.locator('.notifications-page').screenshot({
        path: path.join(outDir, `vue-inbox-operations-long-${vp.name}.png`),
      });
    });
  }

  test('inbox case pager reaches page 3 and item 51 after overlay dismissal', async ({ page }) => {
    await openPilot(page, {
      pageName: 'inbox',
      mode: 'disabled',
      viewport: { width: 390, height: 844 },
    });
    await dismissOverlays(page);

    const pager = page.getByTestId('case-pager');
    await expect(pager).toContainText('第 1 / 3 頁（共 51）');
    const next = pager.getByRole('button', { name: '下一頁', exact: true });
    await next.click();
    await expect(pager).toContainText('第 2 / 3 頁（共 51）');
    await next.click();
    await expect(pager).toContainText('第 3 / 3 頁（共 51）');
    await expect(page.getByText('測試學生第 51 筆', { exact: true })).toBeVisible();
    await expect(next).toBeDisabled();
  });

  test('inbox tuition report deep-links to tuition-collect instead of local mutation modal', async ({ page }) => {
    await openPilot(page, {
      pageName: 'inbox',
      mode: 'dialog',
      viewport: { width: 390, height: 844 },
    });

    await page.getByRole('tab', { name: '營運通知' }).click();
    const billingButton = page.getByRole('button', { name: '前往帳務中心' }).first();
    await expect(billingButton).toBeVisible();
    await expect(page.getByRole('button', { name: '標記已繳費' })).toHaveCount(0);
    await expect(page.getByRole('dialog', { name: '登記收款' })).toHaveCount(0);
  });

  test('student management opens a labelled add-student dialog and keeps school choices accessible', async ({ page }) => {
    await openPilot(page, {
      pageName: 'students',
      mode: 'normal',
      viewport: { width: 375, height: 420 },
    });
    const schools = Array.from({ length: 12 }, (_, index) => ({
      id: index + 1,
      canonical_name: `合成學校 ${index + 1}`,
      municipality: '測試縣市',
    }));
    await page.route('**/api/v1/schools?*', route => route.fulfill({ json: { data: schools } }));
    const addStudent = page.getByRole('button', { name: '新增學生', exact: true }).first();
    await addStudent.click();

    const dialog = page.getByRole('dialog', { name: '新增學生', exact: true });
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('aria-modal', 'true');
    await expect(dialog.getByRole('heading', { name: '新增學生', exact: true, level: 2 }).locator('#student-modal-title')).toBeVisible();
    await expect(dialog.getByRole('heading', { name: '基本資料', exact: true, level: 3 })).toBeVisible();
    await expect(dialog.getByRole('heading', { name: '家長資訊', exact: true, level: 3 })).toBeVisible();
    await expect(dialog.getByRole('textbox', { name: '姓名', exact: true })).toBeFocused();
    await expect(dialog.getByLabel('年級')).toBeVisible();
    await expect(dialog.getByLabel('家長姓名')).toBeVisible();
    await expect(dialog.getByLabel('家長手機')).toBeVisible();
    await page.keyboard.press('Shift+Tab');
    await expect(dialog.getByRole('button', { name: '儲存', exact: true })).toBeFocused();
    const a11y = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]').analyze();
    expect(a11y.violations.filter((violation) => ['serious', 'critical'].includes(violation.impact))).toEqual([]);

    const school = dialog.getByRole('combobox', { name: '就讀學校' });
    await school.fill('合成');
    const suggestions = dialog.getByRole('listbox');
    await expect(suggestions.getByRole('option')).toHaveCount(schools.length);
    const listBox = await suggestions.boundingBox();
    const parentField = await dialog.getByLabel('家長姓名').boundingBox();
    expect(listBox.y + listBox.height).toBeLessThanOrEqual(parentField.y);
    await suggestions.getByRole('option', { name: /合成學校 12/ }).click();
    await expect(school).toHaveValue('合成學校 12');

    await school.fill('合成');
    const options = suggestions.getByRole('option');
    await expect(options).toHaveCount(schools.length);
    await expect(options.first()).toHaveAttribute('aria-selected', 'true');
    for (let index = 1; index < schools.length; index++) await school.press('ArrowDown');
    const lastSchool = options.last();
    await expect(lastSchool).toHaveAttribute('aria-selected', 'true');
    await expect(lastSchool).toBeInViewport({ ratio: 1 });
    const activeOptionId = await lastSchool.getAttribute('id');
    expect(activeOptionId).toBeTruthy();
    await expect(school).toHaveAttribute('aria-activedescendant', activeOptionId ?? '');
    await school.press('Enter');
    await expect(school).toHaveValue('合成學校 12');
    await expect(school).not.toHaveAttribute('aria-activedescendant');

    await school.fill('合成');
    await expect(suggestions.getByRole('option')).toHaveCount(schools.length);
    await school.press('Escape');
    await expect(suggestions).toBeHidden();
    await expect(dialog).toBeVisible();
    await school.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(addStudent).toBeFocused();
  });

  test('student management edit dialog keeps guardian ownership and accessible controls', async ({ page }) => {
    const writes = [];
    page.on('request', (request) => {
      if (request.method() !== 'GET' && /^\/api\/v1\/students(?:\/\d+)?$/.test(new URL(request.url()).pathname)) {
        writes.push(request.method());
      }
    });
    await openPilot(page, { pageName: 'students', mode: 'normal', viewport: { width: 1536, height: 784 } });
    await page.route(/\/api\/v1\/students\/\d+\/guardians$/, route => route.fulfill({
      json: { guardians: [{ id: 1, display_name: '合成主要聯絡人', role: 'mother', is_primary: true }] },
    }));
    const menu = page.getByTestId('student-row').first().getByRole('button', { name: /^更多操作/ });
    await menu.click();
    await page.getByRole('menuitem', { name: '編輯', exact: true }).click();

    const dialog = page.getByRole('dialog', { name: '編輯學生' });
    await expect(dialog.getByRole('heading', { name: '編輯學生', exact: true, level: 2 })).toBeVisible();
    await expect(dialog.getByRole('heading', { name: '家長／監護人', exact: true, level: 3 })).toBeVisible();
    await expect(dialog.getByText('合成主要聯絡人 · 媽媽 · 主要聯絡人', { exact: true })).toBeVisible();
    await expect(dialog.getByLabel('家長姓名', { exact: true })).toHaveCount(0);
    await expect(dialog.getByLabel('監護人姓名', { exact: true })).toBeVisible();
    await expect(dialog.getByLabel('監護人手機', { exact: true })).toBeVisible();
    await expect(dialog.getByLabel('關係', { exact: true })).toBeVisible();
    await dialog.getByText('設為主要聯絡人', { exact: true }).click();
    await expect(dialog.getByRole('checkbox', { name: '設為主要聯絡人' })).toBeChecked();
    await expect(dialog.getByLabel('RFID')).toHaveAttribute('readonly', '');
    await expect(dialog.getByRole('button', { name: '前往家長 LINE 綁定' })).toBeVisible();
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(menu).toBeFocused();

    await menu.click();
    await page.getByRole('menuitem', { name: '編輯', exact: true }).click();
    const save = dialog.getByRole('button', { name: '儲存', exact: true });
    const bounds = await save.boundingBox();
    if (!bounds) throw new Error('Expected the edit action to have a visible position');
    const x = bounds.x + bounds.width / 2;
    const y = bounds.y + bounds.height / 2;
    await page.mouse.move(x, y);
    await page.keyboard.press('Escape');
    const duringDismissal = await page.getByRole('dialog', { name: '新增學生', exact: true }).count();
    await page.mouse.click(x, y);
    await expect(dialog).toBeHidden();
    expect(duringDismissal).toBe(0);
    expect(writes).toEqual([]);

    await menu.click();
    await page.getByRole('menuitem', { name: '編輯', exact: true }).click();
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu).toBeFocused();
  });

  test('student management grade promotion keeps cohort locks and server errors in the dialog', async ({ page }) => {
    await openPilot(page, { pageName: 'students', mode: 'normal', viewport: { width: 375, height: 700 } });
    await page.route('**/api/v1/grade-promotions/preview?*', route => route.fulfill({ json: {
      admin_date: '2026-08-01',
      season_year: 2026,
      data: [
        { student_id: 1, name: '合成學生甲', from_grade: 'J1', to_grade: 'J2', actionable: true },
        { student_id: 2, name: '合成學生乙', from_grade: 'J2', to_grade: 'J3', actionable: true },
        { student_id: 3, name: '合成學生丙', from_grade: 'H3', graduated: true, already_promoted: true },
      ],
    } }));
    let release;
    const beforeResponse = new Promise(resolve => { release = resolve; });
    await page.route('**/api/v1/grade-promotions/confirm', async route => {
      await beforeResponse;
      await route.fulfill({ status: 409, json: { message: '預覽資料已變動，請重新查詢。' } });
    });
    await page.getByRole('button', { name: '年級升級', exact: true }).click();
    const modal = page.getByRole('dialog', { name: '年級升級' });
    const first = modal.getByRole('checkbox', { name: '選取 合成學生甲' });
    const second = modal.getByRole('checkbox', { name: '選取 合成學生乙' });
    await expect(first).toBeChecked();
    await expect(second).toBeChecked();
    await expect(modal.getByRole('row', { name: /合成學生丙/ })).toContainText('本季已升級');
    await expect(modal.getByRole('row', { name: /合成學生丙/ }).getByRole('checkbox')).toHaveCount(0);
    await modal.getByRole('group', { name: '只升級這些年級' }).getByRole('button').first().click();
    await expect(second).toBeDisabled();
    await expect(second).not.toBeChecked();
    await first.click();
    await expect(modal.getByRole('button', { name: '確認升級（0）' })).toBeDisabled();
    await first.click();

    page.once('dialog', async confirm => { await confirm.accept(); });
    const posted = page.waitForRequest(request => request.url().endsWith('/grade-promotions/confirm') && request.method() === 'POST');
    try {
      await modal.getByRole('button', { name: '確認升級（1）' }).click();
      expect((await posted).postDataJSON()).toMatchObject({ only_grades: ['J1'], exclude_student_ids: [] });
      await expect(modal.getByRole('button', { name: '取消', exact: true })).toBeDisabled();
      await page.keyboard.press('Escape');
      await expect(modal).toBeVisible();
    } finally {
      release();
    }
    await expect(modal.getByRole('alert')).toHaveText('預覽資料已變動，請重新查詢。');
    await modal.getByRole('button', { name: '取消', exact: true }).click();
    await expect(modal).toBeHidden();
  });

  for (const vp of [
    { name: '375', width: 375, height: 800 },
    { name: '768', width: 768, height: 1024 },
    { name: '1536', width: 1536, height: 784 },
  ]) {
    test(`students course overview selects the next action @${vp.name}`, async ({ page }) => {
      const sessionRequests = [];
      page.on('request', (request) => {
        const url = new URL(request.url());
        if (url.pathname.endsWith('/class-sessions')) sessionRequests.push(request);
      });
      fs.mkdirSync(outDir, { recursive: true });
      await openPilot(page, { pageName: 'students', mode: 'normal', viewport: vp });

      const tableWrap = page.locator('.table-scroll-wrap');
      const initialScrollLeft = await tableWrap.evaluate((el) => el.scrollLeft);
      const studentRow = page.locator('[data-testid="student-row"]').first();
      await expect(studentRow).toHaveAttribute('tabindex', '0');
      await expect(studentRow).toHaveAttribute('data-expanded', 'false');
      await expect(studentRow.getByTestId('student-course-disclosure')).toHaveAttribute('aria-controls', /student-course-detail-/);
      await studentRow.focus();
      await studentRow.press('Enter');
      await expect(studentRow).toHaveAttribute('data-expanded', 'true');
      const workspace = page.getByTestId('student-course-workspace');
      await expect(workspace).toBeVisible({ timeout: 10_000 });
      await expect.poll(() => tableWrap.evaluate((el) => el.scrollLeft)).toBeLessThan(initialScrollLeft + 8);
      await expect(workspace.getByText('先看需要處理的課程')).toBeVisible();
      await expect(workspace.getByRole('heading', { name: '目前課程工作區', exact: true })).toBeVisible();
      await expect(workspace.getByText('逐筆核對合約與上課日期', { exact: true })).toBeVisible();
      await expect(workspace.getByRole('button', { name: /^堂次操作：/ })).toHaveCount(0);
      await expect.poll(() => sessionRequests.length).toBe(1);
      expect(new URL(sessionRequests[0].url()).searchParams.get('student_class_ids')).toBe('5001,5002,5003');
      await expect(workspace.getByTestId('course-overview-metric')).toHaveCount(3);
      await expect(workspace.getByTestId('course-overview-metric').filter({ hasText: '歷史' }).locator('dd')).toHaveText('1');

      const english = workspace.locator('[data-testid="course-picker-item"][data-course-id="5002"]');
      const math = workspace.locator('[data-testid="course-picker-item"][data-course-id="5001"]');
      await expect(english.locator('button')).toHaveAttribute('aria-pressed', 'true');
      await expect(math.locator('button')).toHaveAttribute('aria-pressed', 'false');
      // in-app 621 / 628: only the picked course is shown in the workspace.
      const card = (id) => workspace.locator(`article.student-course-card[data-course-id="${id}"]`);
      await expect(card(5002)).toBeVisible();
      await expect(card(5001)).toHaveCount(0);
      await expect(card(5002)).toContainText('4 堂');
      await expect(card(5002).getByRole('button', { name: '再顯示 1 堂' })).toBeVisible();
      await expect(card(5002).locator('.student-course-card__next-step')).toContainText('先處理課程續報');
      await expect(card(5002).locator('button.student-course-card__primary')).toHaveText(/續課/);
      await math.locator('button').click();
      await expect(card(5002)).toHaveCount(0);
      await expect(card(5001)).toContainText('7 堂');
      await expect(card(5001).getByRole('button', { name: '再顯示 4 堂' })).toBeVisible();
      await workspace.getByRole('button', { name: '全部展開上課日期' }).click();
      await expect(card(5001).getByRole('button', { name: '收合日期' })).toBeVisible();

      const historyToggle = page.locator('tr.course-detail-row').first().getByRole('button', { name: '歷史課程 1 筆' });
      await expect(historyToggle).toHaveAttribute('aria-expanded', 'false');
      const historyPanelId = await historyToggle.getAttribute('aria-controls');
      expect(historyPanelId).toMatch(/^student-history-\d+$/);
      const historyPanel = page.locator(`[id="${historyPanelId}"]`);
      await expect(historyPanel).toBeAttached();
      await expect(historyPanel.locator('.sl-history-body')).toBeHidden();
      await historyToggle.press('Enter');
      await expect(historyToggle).toHaveAttribute('aria-expanded', 'true');
      await expect(historyToggle).toBeFocused();
      await expect(historyPanel.locator('.sl-history-body')).toBeVisible();
      await expect(historyPanel.getByRole('button', { name: '編輯', exact: true })).toBeVisible();
      expect(await historyPanel.evaluate((el) => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await expect(page.locator('tr.course-detail-row').first().locator('.student-course-dates--history')).toContainText('2026-08-01（週六） 15:00–17:00');

      await math.locator('button').click();
      await expect(math.locator('button')).toHaveAttribute('aria-pressed', 'true');
      await expect(english.locator('button')).toHaveAttribute('aria-pressed', 'false');
      await expect(workspace.locator('article.student-course-card[data-course-id="5001"]')).toBeVisible();
      await expect(workspace.locator('article.student-course-card[data-course-id="5001"] .student-course-card__next-step')).toContainText('課程資料已齊全');
      await expect(workspace.locator('article.student-course-card[data-course-id="5001"]').getByRole('button', { name: '編輯課程' })).toBeVisible();
      await expect.poll(() => tableWrap.evaluate((el) => el.scrollLeft)).toBeLessThan(initialScrollLeft + 8);

      await page.locator('.students-page').screenshot({
        path: path.join(outDir, `vue-students-course-overview-${vp.name}.png`),
      });
      await historyToggle.press('Space');
      await expect(historyToggle).toHaveAttribute('aria-expanded', 'false');
      await expect(historyPanel.locator('.sl-history-body')).toBeHidden();

      await workspace.locator('article.student-course-card[data-course-id="5001"]').getByRole('button', { name: '編輯課程', exact: true }).click();
      const edit = page.getByRole('dialog', { name: '編輯課程', exact: true });
      await expect(edit).toBeVisible();
      await expect(edit.getByRole('button', { name: /補課／補登請至課程管理/ })).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(edit).toBeHidden();
    });
  }

  test('course editor keeps its target open while saving and allows retry after rejection', async ({ page }) => {
    await openPilot(page, {
      pageName: 'students', mode: 'normal', viewport: { width: 375, height: 800 },
      configure: (fixturePage) => fixturePage.route('**/api/v1/teachers?**', (route) =>
        route.fulfill({ json: [{ id: 3000, username: '合成老師', branch_id: Number(new URL(route.request().url()).searchParams.get('branch_id')) }] })),
    });
    await page.getByTestId('student-row').first().press('Enter');
    const entry = page.getByTestId('student-course-workspace');
    await entry.locator('[data-testid="course-picker-item"][data-course-id="5001"] button').click();
    await entry.locator('article.student-course-card[data-course-id="5001"]')
      .getByRole('button', { name: '編輯課程', exact: true }).click();
    const editor = page.getByRole('dialog', { name: '編輯課程', exact: true });
    await editor.getByRole('combobox', { name: '老師', exact: true }).selectOption('3000');
    const save = editor.getByRole('button', { name: /儲存/ });
    const cancel = editor.getByRole('button', { name: '取消', exact: true });
    await expect(save).toBeEnabled();
    let release;
    const hold = new Promise(resolve => { release = resolve; });
    let puts = 0;
    await page.route('**/api/v1/student-classes/5001', async route => {
      if (route.request().method() !== 'PUT') return route.fallback();
      puts += 1;
      if (puts === 1) {
        await hold;
        return route.fulfill({ status: 409, json: { message: '課程已變更，請重新確認。' } });
      }
      return route.fulfill({ json: { ok: true } });
    });
    const firstSave = page.waitForRequest(
      request => request.method() === 'PUT' && request.url().endsWith('/student-classes/5001'),
      { timeout: 8000 },
    );
    try {
      await save.click();
      const request = await firstSave;
      expect(request.postDataJSON()).not.toHaveProperty('paid_at');
      expect(request.postDataJSON()).not.toHaveProperty('force_rebuild_if_mismatch');
      await page.keyboard.press('Escape');
      await expect(editor).toBeVisible();
      await expect(save).toBeDisabled();
      await expect(cancel).toBeDisabled();
      await page.mouse.click(3, 3);
      await expect(editor).toBeVisible();
      await save.dispatchEvent('click');
    } finally {
      release();
    }
    await expect(editor.getByRole('alert').filter({ hasText: '課程已變更，請重新確認。' })).toBeVisible();
    await expect(save).toBeEnabled();
    expect(puts).toBe(1);
    await save.click();
    await expect(editor).toBeHidden();
    expect(puts).toBe(2);
  });

  test('student with only historical courses has a level-four course heading', async ({ page }) => {
    await openPilot(page, { pageName: 'students', mode: 'history-only', viewport: { width: 390, height: 844 } });
    await page.getByTestId('student-row').first().press('Enter');
    const courseDetails = page.locator('tr.course-detail-row').first();
    await expect(courseDetails.getByText('目前沒有進行中的課程')).toBeVisible();
    await courseDetails.getByRole('button', { name: '歷史課程 1 筆' }).press('Enter');
    const history = courseDetails.locator('.sl-history-card');
    await expect(history.getByRole('heading', { level: 4 })).toBeVisible();
  });

  test('student active and history dates distinguish load failure from real empty data', async ({ page, context }) => {
    const openStudentWorkspace = async (targetPage, mode) => {
      await openPilot(targetPage, { pageName: 'students', mode, viewport: { width: 1440, height: 900 } });
      await targetPage.locator('[data-testid="student-row"]').first().press('Enter');
      const workspace = targetPage.getByTestId('student-course-workspace');
      await expect(workspace).toBeVisible();
      await targetPage.locator('.sl-history-toggle').click();
      await expect(targetPage.locator('.sl-history-body')).toBeVisible();
      return targetPage;
    };

    // One picked active course + one history course (in-app 621 / 628: the workspace shows only the picked course).
    const failedPage = await openStudentWorkspace(page, 'error');
    await expect(failedPage.locator('.student-course-dates__state--error')).toHaveCount(2);
    // The error line must really be the danger colour: two text-colour classes on one element do not merge, the later CSS rule wins.
    expect(await failedPage.locator('.student-course-dates__state--error').first().evaluate((el) => {
      const probe = document.createElement('span');
      probe.style.color = 'var(--ds-danger-text)';
      el.append(probe);
      const same = getComputedStyle(el).color === getComputedStyle(probe).color;
      probe.remove();
      return same;
    })).toBe(true);
    await expect(failedPage.getByText('上課日期暫時無法載入。')).toHaveCount(2);
    await expect(failedPage.getByText('目前沒有可顯示的上課日期。')).toHaveCount(0);

    const emptyPage = await context.newPage();
    const emptyResultPage = await openStudentWorkspace(emptyPage, 'sessions-empty');
    await expect(emptyResultPage.locator('.student-course-dates__state--error')).toHaveCount(0);
    await expect(emptyResultPage.getByText('目前沒有可顯示的上課日期。')).toHaveCount(2);
  });

  for (const vp of [
    { name: '390', width: 390, height: 844 },
    { name: '402', width: 402, height: 874 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ]) {
    test(`director workbench @${vp.name}`, async ({ page }) => {
      const secondaryRequests = [];
      page.on('request', (request) => {
        if (/\/v1\/adoption\/(task-tracker|activity-log|weekly-metrics)/.test(request.url())) secondaryRequests.push(request.url());
      });
      await openPilot(page, { pageName: 'director', mode: 'normal', viewport: vp });

      await expect(page.getByRole('main', { name: '主任總覽' })).toBeVisible({ timeout: 10_000 });
      await expect(page.getByText('今日摘要', { exact: true })).toBeVisible();
      const layout = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
        primaryCtaCount: document.querySelectorAll('.director-task__action').length,
        primaryDecisionCount: document.querySelectorAll('.director-task').length,
        hiddenLegacyWorkbench: Boolean(document.querySelector('.workbench')),
      }));
      expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
      expect(layout.hiddenLegacyWorkbench).toBe(false);
      expect(layout.primaryDecisionCount).toBeLessThanOrEqual(7);
      const todayView = page.getByRole('tab', { name: '今天', exact: true });
      const todayPanel = page.getByRole('tabpanel', { name: '今天', exact: true });
      await expect(todayView).toHaveAttribute('aria-selected', 'true');
      await expect(todayPanel).toBeVisible();
      await expect(todayPanel).toHaveAttribute('tabindex', '0');
      await expect(todayView).toHaveAttribute('aria-controls', /.+/);
      expect(await todayView.getAttribute('aria-controls')).toBe(await todayPanel.getAttribute('id'));
      expect(await todayPanel.getAttribute('aria-labelledby')).toBe(await todayView.getAttribute('id'));
      await expect(page.locator('.director-workbench-v2__full')).toBeHidden();
      if (layout.primaryCtaCount > 0) {
        await expect(page.locator('.director-task__action').first()).toBeVisible();
        if (vp.width <= 768) {
          const ctaBox = await page.locator('.director-task__action').first().boundingBox();
          expect(ctaBox?.height || 0, '手機主任待辦主要操作必須有至少 44px 觸控高度').toBeGreaterThanOrEqual(44);
        }
      }
      expect(secondaryRequests).toEqual([]);
      fs.mkdirSync(outDir, { recursive: true });
      await page.locator('.director-workbench-v2').screenshot({ path: path.join(outDir, `vue-director-v2-focus-${vp.name}.png`) });

      const fullView = page.getByRole('tab', { name: '完整營運', exact: true });
      if (vp.width === 402) {
        await todayView.focus();
        await todayView.press('ArrowRight');
        await expect(fullView).toBeFocused();
      } else {
        await fullView.click();
      }
      await expect(fullView).toHaveAttribute('aria-selected', 'true');
      await expect(page.locator('.director-workbench-v2__focus')).toBeHidden();
      const fullPanel = page.getByRole('tabpanel', { name: '完整營運', exact: true });
      await expect(fullPanel).toBeVisible();
      await expect(fullPanel).toHaveAttribute('tabindex', '0');
      await expect(fullView).toHaveAttribute('aria-controls', /.+/);
      expect(await fullView.getAttribute('aria-controls')).toBe(await fullPanel.getAttribute('id'));
      expect(await fullPanel.getAttribute('aria-labelledby')).toBe(await fullView.getAttribute('id'));
      await expect.poll(() => secondaryRequests.length).toBeGreaterThan(0);
      await expect(page.getByText('近期紀錄與分析', { exact: true })).toBeVisible();
      await page.locator('.director-workbench-v2').screenshot({ path: path.join(outDir, `vue-director-v2-full-${vp.name}.png`) });
      if (vp.width === 402) {
        await fullView.press('Home');
        await expect(todayView).toBeFocused();
        await expect(todayView).toHaveAttribute('aria-selected', 'true');
        await expect(page.locator('.director-workbench-v2__full')).toBeHidden();
      }
    });
  }

  for (const vp of [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ]) {
    for (const mode of ['normal', 'empty', 'loading', 'error', 'long']) {
      test(`course leave workflow ${mode} @${vp.name}`, async ({ page }) => {
        const mocks = await openPilot(page, { pageName: 'course', mode, viewport: vp });

        if (mode === 'loading') {
          await expect(page.getByRole('status', { name: '課程資料載入中' })).toBeVisible({ timeout: 10_000 });
          mocks.releaseHang();
          return;
        }

        if (mode === 'error') {
          await expect(page.getByRole('alert')).toContainText('家長請假待辦載入失敗');
        } else if (mode === 'empty') {
          await expect(page.getByText('目前沒有待處理的家長請假')).toBeVisible({ timeout: 10_000 });
        } else {
          await expect(page.getByText('家長請假待處理', { exact: true })).toBeVisible({ timeout: 10_000 });
          await page.locator('.pending-leave-disclosure > summary').click();
          await expect(page.getByText('測試學生', { exact: false }).first()).toBeVisible();
          const action = page.getByRole('button', { name: '處理這筆請假' }).first();
          await expect(action).toBeVisible();
          await action.click();
          await expect.poll(() => page.evaluate(() => window.__pilotLastNavigation)).toEqual({
            target: 'director',
            section: 'exception-workflows',
            workflowId: 27,
          });
        }

        const layout = await page.evaluate(() => ({
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
        }));
        expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
        if (mode === 'normal' || mode === 'long') {
          fs.mkdirSync(outDir, { recursive: true });
          await page.locator('.course-page').screenshot({
            path: path.join(outDir, `vue-course-leave-${mode}-${vp.name}.png`),
          });
        }
      });
    }
  }

  test('manual booking keeps the latest date after a stale 422 response', async ({ page }) => {
    await openPilot(page, { pageName: 'course', mode: 'booking-race', viewport: { width: 1440, height: 900 } });

    // 課程查找 C-PR2: the row is one primary + ⋯, so 排課 now lives in the ⋯ menu.
    const moreMenu = page.locator('.am__trigger').first();
    await expect(moreMenu).toBeVisible({ timeout: 10_000 });
    await moreMenu.click();
    await page.getByRole('menuitem', { name: '排課' }).click();

    const dateInput = page.locator('.manual-session-modal input[type="date"]');
    await expect(dateInput).toBeVisible();
    // Ensure the initial request is in flight before changing the date.
    await expect.poll(() => page.locator('.manual-session-state').count()).toBeGreaterThan(0);

    const latestDate = await dateInput.inputValue().then((value) => {
      const date = new Date(`${value}T12:00:00`);
      date.setDate(date.getDate() + 1);
      return date.toISOString().slice(0, 10);
    });
    await dateInput.fill(latestDate);
    await dateInput.press('Tab');

    await expect(page.getByText('可以預約', { exact: true })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: '建立這一堂', exact: true })).toBeEnabled();
    // Let the deliberately delayed old 422 complete; it must not replace the
    // result for the date the director currently sees.
    await page.waitForTimeout(240);
    await expect(page.getByText('可以預約', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: '建立這一堂', exact: true })).toBeEnabled();
  });

  test('course management keeps disclosure and tab focus relationships explicit', async ({ page }) => {
    await openPilot(page, { pageName: 'course', mode: 'normal', viewport: { width: 1440, height: 900 } });

    const groupToggle = page.locator('.student-group-toggle').first();
    await expect(groupToggle).toBeVisible({ timeout: 10_000 });
    await expect(groupToggle).toHaveAttribute('aria-expanded', 'true');
    await expect(groupToggle).toHaveAttribute('aria-controls', /student-group-panel-courses/);
    await expect(page.getByRole('button', { name: '專注 測試學生甲', exact: true })).toBeVisible();

    await groupToggle.press('Space');
    await expect(groupToggle).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('[role="tabpanel"]')).toHaveCount(0);
    await groupToggle.press('Enter');
    await expect(groupToggle).toHaveAttribute('aria-expanded', 'true');

    const courseTab = page.getByRole('tab', { name: '課程資料', exact: true }).first();
    const billingTab = page.getByRole('tab', { name: '帳務資料', exact: true }).first();
    await expect(courseTab).toHaveAttribute('aria-selected', 'true');
    await expect(courseTab).toHaveAttribute('aria-controls', /student-group-panel-courses/);
    await expect(courseTab).toHaveAttribute('tabindex', '0');
    await expect(billingTab).toHaveAttribute('tabindex', '-1');
    await expect(page.locator('[role="tabpanel"]')).toBeVisible();
    await courseTab.press('ArrowRight');
    await expect(billingTab).toHaveAttribute('aria-selected', 'true');
    await expect(billingTab).toBeFocused();
    await expect(courseTab).toHaveAttribute('tabindex', '-1');
    await expect(billingTab).toHaveAttribute('tabindex', '0');
    await expect(page.locator('[role="tabpanel"]')).toHaveAttribute('aria-labelledby', /student-group-tab-billing/);
    await billingTab.press('ArrowLeft');
    await expect(courseTab).toBeFocused();
    await expect(courseTab).toHaveAttribute('aria-selected', 'true');
  });

  for (const vp of [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ]) {
    for (const mode of ['normal', 'empty', 'loading', 'error', 'long']) {
      test(`calendar view ${mode} @${vp.name}`, async ({ page }) => {
        await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
        const mocks = await openPilot(page, { pageName: 'calendar', mode, viewport: vp });

        if (mode === 'loading') {
          await expect(page.locator('.calendar-loading-overlay')).toBeVisible({ timeout: 10_000 });
          mocks.releaseHang();
        } else if (mode === 'error') {
          await expect(page.getByRole('alert')).toContainText('課表資料暫時無法載入', { timeout: 10_000 });
        } else {
          await expect(page.getByText('排課與調課', { exact: true })).toBeVisible({ timeout: 10_000 });
          await expect(page.getByRole('button', { name: '回到今天的課表' })).toBeVisible();
          if (mode === 'empty') {
            await expect(page.getByText('目前無老師資料', { exact: false })).toBeVisible();
          } else {
            await expect(page.getByText('測試老師', { exact: false }).first()).toBeVisible();
          }
        }

        const layout = await page.evaluate(() => ({
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
        }));
        expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
        if (mode === 'normal' || mode === 'long') {
          fs.mkdirSync(outDir, { recursive: true });
          await page.locator('.smart-cal-top').screenshot({ path: path.join(outDir, `vue-calendar-${mode}-${vp.name}.png`) });
        }
        if (mode === 'normal' && ['390', '1280'].includes(vp.name)) {
          await page.waitForLoadState('networkidle');
          const header = page.locator('[data-guide="calendar-header"] [data-slot="page-header"]');
          await expect(header).toHaveScreenshot(`calendar-header-${vp.name}.png`, { maxDiffPixelRatio: 0.001 });
          const dates = page.getByRole('group', { name: '選擇課表日期' });
          const today = dates.locator('[aria-current="date"]');
          await expect(today).toHaveAttribute('aria-pressed', 'true');
          // The strip is also saved as evidence, so an intended look change can refresh the baseline from the CI artifact.
          await dates.screenshot({ path: path.join(outDir, `calendar-days-strip-${vp.name}.png`) });
          await expect(dates).toHaveScreenshot(`calendar-days-${vp.name}.png`, { maxDiffPixelRatio: 0.001 });
          const nextDay = dates.getByRole('button', { name: /9\/16/ });
          await nextDay.focus();
          await nextDay.press('Enter');
          await expect(nextDay).toHaveAttribute('aria-pressed', 'true');
          await expect(today).toHaveAttribute('aria-pressed', 'false');
          await today.click();
          const schedule = header.getByRole('tab', { name: '課表', exact: true });
          const teachers = header.getByRole('tab', { name: '老師清單' });
          await schedule.focus();
          await schedule.press('ArrowRight');
          const teacherPanel = page.getByRole('tabpanel', { name: '老師清單' });
          await expect(teacherPanel).toBeVisible();
          await expect(teachers).toHaveAttribute('aria-controls', await teacherPanel.getAttribute('id'));
          await teachers.press('Home');
          const schedulePanel = page.getByRole('tabpanel', { name: '課表', exact: true });
          await expect(schedulePanel).toBeVisible();
          await expect(schedule).toHaveAttribute('aria-controls', await schedulePanel.getAttribute('id'));
        }
      });
    }
  }

  for (const width of [375, 1280]) {
    test(`populated calendar grid names and contrast in day and week views @${width}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await openPilot(page, { pageName: 'calendar', mode: 'normal', viewport: { width, height: 800 } });
      for (const view of ['日檢視', '週檢視']) {
        await page.getByRole('button', { name: view }).click();
        const card = page.locator('.course-block').first();
        await expect(card).toHaveAccessibleName(/2026-09-14 10:00.*測試學生甲.*一對一/);
        const grid = view === '日檢視' ? '.teacher-grid' : '.week-overview-grid';
        const report = await new AxeBuilder({ page }).include(grid)
          .withRules(['color-contrast', 'label-content-name-mismatch']).analyze();
        expect(report.violations).toEqual([]);
      }
    });
  }

  for (const width of [375, 800, 1280]) {
    test(`calendar grid headers scale and align with the time axis @${width}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await openPilot(page, { pageName: 'calendar', mode: 'normal', viewport: { width, height: 800 } });
      for (const [view, grid, header, label] of [
        ['日檢視', '.teacher-grid', '.teacher-col-header', '.teacher-col-name'],
        ['週檢視', '.week-overview-grid', '.day-col-header', '.day-col-date'],
      ]) {
        await page.getByRole('button', { name: view }).click();
        const column = page.locator(grid).locator(header).first();
        await expect(column).toBeVisible();
        let previousSize = 0;
        for (const size of ['standard', 'medium', 'large']) {
          await page.evaluate(size => { document.documentElement.dataset.textSize = size; }, size);
          const metrics = await column.evaluate((el, { grid, label }) => {
            const rect = el.getBoundingClientRect();
            const time = el.closest(grid).querySelector('.col-header-blank').getBoundingClientRect();
            return { aligned: Math.abs(rect.bottom - time.bottom) <= 1,
              font: parseFloat(getComputedStyle(el.querySelector(label)).fontSize),
              overflow: document.documentElement.scrollWidth > innerWidth };
          }, { grid, label });
          expect(metrics.aligned, `${view} ${width}px ${size}`).toBe(true);
          expect(metrics.overflow).toBe(false);
          expect(metrics.font).toBeGreaterThan(previousSize);
          previousSize = metrics.font;
        }
        if (view === '週檢視') {
          await expect(column).toHaveAttribute('aria-current', 'date');
          await expect(column.locator('.day-col-badge')).toHaveText('1 堂');
          // The full app sidebar can leave a 760px calendar in a 1280px viewport.
          if (width === 1280) {
            await page.locator('.week-overview-grid-wrapper').evaluate(el => { el.style.maxWidth = '760px'; });
          }
          const overlap = await column.evaluate(el => {
            const a = el.querySelector('.day-col-name').getBoundingClientRect();
            const b = el.querySelector('.day-col-badge').getBoundingClientRect();
            return Math.min(a.right, b.right) > Math.max(a.left, b.left) &&
              Math.min(a.bottom, b.bottom) > Math.max(a.top, b.top);
          });
          expect(overlap).toBe(false);
        }
      }
    });
  }

  for (const width of [375, 390, 1280]) {
    test(`director calendar course opens a readable lesson sheet @${width}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await openPilot(page, { pageName: 'calendar', mode: 'normal', viewport: { width, height: 800 } });
      const card = page.locator('.course-block').first();
      await card.press('Enter');
      const sheet = page.getByRole('dialog', { name: '單堂檢視', exact: true });
      await expect(sheet).toContainText('2026-09-14');
      await expect(sheet.getByRole('button', { name: /調課/ })).toBeVisible();
      await expect(sheet.getByRole('button', { name: /出缺勤/ })).toBeVisible();
      await expect(sheet.getByLabel('科目', { exact: true })).toBeDisabled();
      await expect(sheet.getByLabel('結算日', { exact: true })).toBeDisabled();
      await page.evaluate(() => { document.documentElement.dataset.textSize = 'large'; });
      const actions = await sheet.locator('.schedule-actions-btns button').evaluateAll(buttons => buttons.map(b => {
        const box = b.getBoundingClientRect();
        return { text: b.textContent.trim(), width: box.width, height: box.height, overflow: b.scrollWidth > b.clientWidth + 1 };
      }));
      for (const action of actions) {
        expect(action.width, action.text).toBeGreaterThanOrEqual(115);
        expect(action.height, action.text).toBeGreaterThanOrEqual(44);
        expect(action.overflow, action.text).toBe(false);
      }
      const report = await new AxeBuilder({ page }).include('.session-edit-modal').analyze();
      expect(report.violations.map(v => ({ rule: v.id, nodes: v.nodes.map(n => n.target) }))).toEqual([]);
      if (width !== 375) {
        await page.waitForLoadState('networkidle');
        const snapshot = `calendar-lesson-sheet-${width}`;
        if (process.env.UI_FOUNDATION_SHOT_DIR) {
          fs.mkdirSync(outDir, { recursive: true });
          await sheet.screenshot({ path: path.join(outDir, `${snapshot}-actual.png`), animations: 'disabled' });
        }
        // Chromium can shift the disabled native subject select's glyphs by one pixel.
        await expect(sheet).toHaveScreenshot(`${snapshot}.png`, {
          animations: 'disabled', maxDiffPixels: 250,
        });
      }
      for (const name of ['調課', '請假']) {
        const action = sheet.getByRole('button', { name: new RegExp(name) });
        await action.press('Enter');
        const followup = page.getByRole('dialog', { name: name === '調課' ? /^改這堂課$/ : new RegExp(name) });
        await expect(sheet).toHaveCount(0);
        await expect(followup.getByRole('heading')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(sheet).toHaveCount(0);
        await expect(followup).toBeVisible();
        if (name === '調課') {
          await followup.getByRole('button', { name: /取消|關閉/ }).first().click();
          await card.press('Enter');
        }
      }
    });
  }

  for (const width of [375, 390, 1280]) {
    test(`calendar teacher list shows the complete course and toggles with the keyboard @${width}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      await openPilot(page, { pageName: 'calendar', mode: 'long', viewport: { width, height: 800 } });
      await page.getByRole('tab', { name: '老師清單' }).click();
      const toggle = page.getByRole('button', { name: /測試老師.*堂/ });
      const table = page.getByRole('table', { name: '測試老師的課程' });
      await expect(table.getByRole('columnheader')).toHaveCount(5);
      const row = table.locator('tbody tr').first();
      await expect(row.getByRole('cell')).toHaveCount(5);
      await expect(row).toContainText('測試學生超長姓名驗證行事曆卡片折行');
      await expect(row).toContainText('10:00 ~ 12:00');
      const fits = await row.evaluate(el => [...el.cells].every(cell => {
        const box = cell.getBoundingClientRect();
        return box.left >= 0 && box.right <= window.innerWidth + 1 && cell.scrollWidth <= cell.clientWidth + 1;
      }));
      expect(fits).toBe(true);
      if (width !== 375) {
        await page.waitForLoadState('networkidle');
        await expect(page.locator('.teacher-card').first()).toHaveScreenshot(`calendar-course-list-${width}.png`, { maxDiffPixelRatio: 0.001 });
      }
      await toggle.focus();
      await toggle.press('Enter');
      await expect(table).toHaveCount(0);
      await toggle.press('Space');
      await expect(table).toBeVisible();
    });
  }

  for (const width of [390, 1280]) {
    test(`calendar toolbar date navigation and filters @${width}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      await openPilot(page, { pageName: 'calendar', mode: 'normal', viewport: { width, height: 900 } });
      const toolbar = page.locator('[data-guide="calendar-toolbar"]');
      const date = toolbar.getByLabel('選擇日期');
      await toolbar.getByRole('button', { name: '後一天' }).click();
      await expect(date).toHaveValue('2026-09-16');
      await toolbar.getByRole('button', { name: '前一天' }).click();
      await date.fill('2026-10-05');
      await expect(page.getByRole('banner')).toContainText('2026/10/5');
      await toolbar.getByRole('button', { name: '回到今天的課表' }).click();
      await expect(date).toHaveValue('2026-09-15');
      await toolbar.getByRole('button', { name: '週檢視' }).click();
      await expect(toolbar.getByRole('button', { name: '週檢視' })).toHaveAttribute('aria-pressed', 'true');
      await expect(toolbar.getByRole('button', { name: '下一週' })).toBeVisible();
      await toolbar.getByRole('button', { name: '日檢視' }).click();
      await toolbar.locator('summary').click();
      const teacher = toolbar.getByRole('searchbox', { name: '搜尋老師' });
      await teacher.fill('查無此人');
      await expect(page.getByText('目前無老師資料', { exact: false })).toBeVisible();
      await teacher.fill('');
      await expect(page.getByText('測試老師', { exact: true }).first()).toBeVisible();
      await expect(toolbar.getByRole('combobox', { name: '依教室篩選' })).toBeVisible();
      await expect(toolbar.getByRole('button', { name: '快速排課' })).toBeVisible();
      await page.waitForLoadState('networkidle');
      await page.evaluate(() => document.fonts.ready);
      // Chromium can shift native select text by a subpixel after scrolling the toolbar into view.
      await expect(toolbar).toHaveScreenshot(`calendar-toolbar-${width}.png`, { maxDiffPixelRatio: 0.002 });
    });
  }

  for (const vp of [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ]) {
    for (const mode of ['normal', 'empty', 'loading', 'error', 'long']) {
      test(`schedule discrepancy ${mode} @${vp.name}`, async ({ page }) => {
        const mocks = await openPilot(page, { pageName: 'discrepancy', mode, viewport: vp });

        if (mode === 'loading') {
          await expect(page.locator('.dsc-state-loading')).toBeVisible({ timeout: 10_000 });
          mocks.releaseHang();
        } else if (mode === 'error') {
          await expect(page.locator('.dsc-state-error')).toContainText('課表回報暫時無法載入', { timeout: 10_000 });
        } else {
          await expect(page.getByText('課表回報管理', { exact: true })).toBeVisible({ timeout: 10_000 });
          if (mode === 'empty') {
            await expect(page.getByText('目前沒有待處理的回報', { exact: true })).toBeVisible();
          } else {
            const action = vp.width <= 768
              ? page.locator('.dsc-mcard').first().getByRole('button', { name: '接手處理', exact: true })
              : page.getByRole('button', { name: '接手處理', exact: true }).first();
            await expect(action).toBeVisible();
            await action.click();
            const detail = vp.width <= 768
              ? page.locator('.dsc-mcard').first().locator('.dsc-resolve-form')
              : page.locator('.dsc-detail').first();
            await expect(detail).toBeVisible();
          }
        }

        const layout = await page.evaluate(() => ({
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
        }));
        expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
        if (mode === 'normal' || mode === 'long') {
          fs.mkdirSync(outDir, { recursive: true });
          await page.locator('.dsc-page').screenshot({ path: path.join(outDir, `vue-discrepancy-${mode}-${vp.name}.png`) });
        }
      });
    }
  }

  for (const vp of [
    { name: '390', width: 390, height: 844 },
    { name: '1440', width: 1440, height: 900 },
  ]) {
    test(`director workbench with urgent tasks @${vp.name}`, async ({ page }) => {
      await openPilot(page, { pageName: 'director', mode: 'dashboard', viewport: vp });
      await expect(page.getByRole('main', { name: '主任總覽' })).toBeVisible({ timeout: 10_000 });
      await expect(page.getByTestId('hero-marked')).toHaveText('還有 1 堂沒點名');
      await expect(page.getByRole('button', { name: /家長請假/ })).toBeVisible();
      const ctas = page.locator('.director-task__action');
      expect(await ctas.count()).toBeGreaterThan(0);
      await expect(ctas.first()).toBeVisible();
      fs.mkdirSync(outDir, { recursive: true });
      await page.locator('.director-workbench-v2').screenshot({ path: path.join(outDir, `vue-director-v2-urgent-focus-${vp.name}.png`) });
      const riskDisclosure = page.locator('.director-workbench-v2__focus .director-risk-disclosure');
      const riskSummary = riskDisclosure.locator('summary');
      await expect(riskSummary).toContainText('查看為什麼這些工作排在前面');
      if (vp.width === 390) {
        const standardSize = await riskSummary.evaluate((el) => parseFloat(getComputedStyle(el).fontSize));
        await page.getByRole('radio', { name: '大', exact: true }).click();
        expect(await riskSummary.evaluate((el) => parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThan(standardSize);
      }
      expect(await riskSummary.evaluate((el) => Math.round(el.getBoundingClientRect().height))).toBeGreaterThanOrEqual(44);
      await riskSummary.press('Enter');
      await expect(riskSummary).toBeFocused();
      await expect(riskDisclosure.locator('.director-top-risks').getByText('家長請假待主任處理', { exact: true })).toBeVisible();
      expect(await riskDisclosure.evaluate((el) => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await riskDisclosure.screenshot({ path: path.join(outDir, `vue-director-priority-open-${vp.name}.png`) });
      await riskSummary.press('Space');
      await expect(riskDisclosure.locator('.director-top-risks')).toBeHidden();
      const leaveTask = page.getByRole('button', { name: /家長請假/ });
      await leaveTask.click();
      await expect(page.getByText('家長請假', { exact: true })).toBeVisible();
      await expect(page.locator('.director-workbench-v2__full .director-risk-disclosure')).toHaveCount(0);
      await expect(page.getByRole('button', { name: '尋找補課時段', exact: true })).toBeVisible();
      await page.locator('.director-workbench-v2').screenshot({ path: path.join(outDir, `vue-director-v2-urgent-${vp.name}.png`) });
    });
  }

  // director-workbench-v2's 完整營運 view renders #schedule-sec/#evals-sec/#payments-sec
  // (surface-panel cards) with zero prior test coverage of their empty-state and count
  // wiring. (Note: PR #1515's AtCard/AtEmpty work-grid markup at the same IDs, further
  // down this file, is dead — permanently wrapped in `<template v-if="false">` since a
  // later redesign introduced director-workbench-v2; it never renders.)
  test('director 完整營運 cards show empty state with zero counts', async ({ page }) => {
    await openPilot(page, { pageName: 'director', mode: 'empty', viewport: { width: 1440, height: 900 } });
    await expect(page.getByRole('main', { name: '主任總覽' })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByTestId('hero-marked')).toHaveText('今天沒有課');
    await page.getByRole('tab', { name: '完整營運', exact: true }).click();
    await expect(page.locator('.director-workbench-v2__full')).toBeVisible();

    await expect(page.locator('#schedule-sec .surface-panel__count')).toHaveText('0 堂');
    await expect(page.locator('#schedule-sec')).toContainText('今天沒有課程。');

    await expect(page.locator('#evals-sec .surface-panel__count')).toHaveText('0 筆');
    await expect(page.locator('#evals-sec')).toContainText('目前沒有待審核評量。');

    await expect(page.locator('#payments-sec .surface-panel__count')).toHaveText('0');
    await expect(page.locator('.director-state[role="alert"]')).toHaveCount(0);
    await expect(page.locator('#payments-sec')).toContainText('目前沒有需要跟進的繳費提醒。');
  });

  test('director 完整營運 cards show counts and rows with data', async ({ page }) => {
    await openPilot(page, { pageName: 'director', mode: 'dashboard', viewport: { width: 1440, height: 900 } });
    await expect(page.getByRole('main', { name: '主任總覽' })).toBeVisible({ timeout: 10_000 });
    await page.getByRole('tab', { name: '完整營運', exact: true }).click();
    await expect(page.locator('.director-workbench-v2__full')).toBeVisible();

    await expect(page.locator('#schedule-sec .surface-panel__count')).toHaveText('1 堂');
    await expect(page.locator('#schedule-sec .director-schedule-row')).toHaveCount(1);

    await expect(page.locator('#evals-sec .surface-panel__count')).toHaveText('1 筆');
    await expect(page.locator('#evals-sec .director-evaluation-row')).toHaveCount(1);

    await expect(page.locator('#payments-sec .surface-panel__count')).toHaveText('1');
    await expect(page.locator('#payments-sec .director-payment-row')).toHaveCount(1);
  });

  test('billing top-level tabs show one selected panel', async ({ page }) => {
    await openPilot(page, { pageName: 'tuition', mode: 'normal', viewport: { width: 1440, height: 900 } });

    // Receipt history lives under 帳單與收款. 已結清課程 keeps its own list.
    const students = page.locator('#tuition-accounting-tab-students');
    const payments = page.getByRole('tab', { name: '收款紀錄', exact: true });
    const paymentPanel = page.getByRole('tabpanel', { name: '收款紀錄', exact: true });

    await expect(students).toHaveAttribute('aria-controls', 'tuition-accounting-panel-students');
    await expect(page.locator('#tuition-accounting-panel-students')).toHaveCount(1);
    await expect(paymentPanel).toHaveCount(0);

    await page.locator('[data-testid="tc-reminder-settled"]').click();
    await expect(page.locator('#tuition-accounting-panel-settled')).toBeVisible();
    await expect(page.locator('#tuition-accounting-panel-students')).toHaveCount(0);

    await students.click();
    await payments.click();
    await expect(students).toHaveAttribute('aria-selected', 'true');
    await expect(paymentPanel).toBeVisible();
    await expect(page.locator('#tuition-accounting-panel-settled')).toHaveCount(0);
  });

  for (const width of [1440, 390]) {
    test(`billing missing monthly invoices are discoverable at ${width}px`, async ({ page }) => {
      await openPilot(page, { pageName: 'tuition', mode: 'normal', viewport: { width, height: 900 } });
      const request = page.waitForRequest(req => req.url().includes('/student-classes?'));
      await page.locator('#tuition-accounting-tab-monthly').click();
      const query = await request;
      expect(query.method()).toBe('GET');
      expect(new URL(query.url()).searchParams.get('branch_id')).toBe('1');
      expect(new URL(query.url()).searchParams.get('schedule_mode')).toBe('date');
      const review = page.locator('#tuition-accounting-panel-monthly');
      await expect(review).toContainText('測試月結學生');
      await expect(review).toContainText('2026-09 · 已上 4 堂 · 試算 NT$ 6,000');
      await expect(review).toContainText('4 堂沒有帳單');
      await expect(review).toContainText('2 堂超出合約日期');
      await expect(review.getByRole('button', { name: '前往課程核對' })).toBeVisible();
      await expect(page.locator('#tuition-accounting-panel-receivables')).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
      fs.mkdirSync(outDir, { recursive: true });
      await page.screenshot({ path: path.join(outDir, `monthly-billing-review-${width}.png`), fullPage: true });
    });
  }

  test('teacher list tabs keep status workspace and RFID readable', async ({ page }) => {
    await openPilot(page, { pageName: 'teachers', mode: 'normal', viewport: { width: 390, height: 844 } });

    const active = page.getByRole('tab', { name: '正式老師', exact: true });
    const pending = page.getByRole('tab', { name: /^待審核/ });
    const suspended = page.getByRole('tab', { name: /^停用/ });
    const activePanel = page.locator('[data-teacher-panel="active"]');
    const pendingPanel = page.locator('[data-teacher-panel="pending"]');
    const suspendedPanel = page.locator('[data-teacher-panel="suspended"]');

    for (const [trigger, panel] of [[active, activePanel], [pending, pendingPanel], [suspended, suspendedPanel]]) {
      await expect(trigger).toHaveAttribute('aria-controls', /.+/);
      await expect(panel).toHaveAttribute('id', await trigger.getAttribute('aria-controls'));
      await expect(panel).toHaveAttribute('aria-labelledby', await trigger.getAttribute('id'));
      await expect(panel).toHaveAttribute('tabindex', '0');
    }
    await expect(activePanel).toBeVisible();
    await expect(activePanel).toContainText('測試老師甲');
    await expect(page.locator('.status-tag.active')).toContainText('在職');
    await expect(page.locator('.rfid-tag').first()).toHaveText('TEACHER-A-001');
    const hasHorizontalOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    );
    expect(hasHorizontalOverflow).toBe(false);

    await active.focus();
    await page.keyboard.press('ArrowDown');
    await expect(pending).toBeFocused();
    await expect(pending).toHaveAttribute('aria-selected', 'true');
    await expect(pendingPanel).toBeVisible();
    await expect(pendingPanel).toContainText('測試老師乙');
    await expect(activePanel).toBeHidden();
    await expect(activePanel.locator('.teacher-profile-card')).toHaveCount(0);
    await expect(page.locator('.status-tag.pending')).toContainText('待審核');

    await page.keyboard.press('End');
    await expect(suspended).toBeFocused();
    await expect(suspendedPanel).toBeVisible();
    await expect(suspendedPanel).toContainText('測試老師丙');
    await expect(pendingPanel).toBeHidden();
    await expect(pendingPanel.locator('.teacher-profile-card')).toHaveCount(0);
    await expect(page.locator('.status-tag.suspended')).toContainText('停用');

    await page.keyboard.press('ArrowRight');
    await expect(active).toBeFocused();
    await expect(activePanel).toBeVisible();
  });

  for (const width of [390, 1280]) {
    test(`attendance workspace header and daily summaries @${width}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await openPilot(page, { pageName: 'attendance', mode: 'normal', viewport: { width, height: 800 } });
      const header = page.getByRole('main').locator('[data-guide="attendance-header"]');
      await expect(header.getByRole('heading', { name: '出缺勤管理' })).toBeVisible();
      const student = page.getByRole('tabpanel', { name: '學生點名' });
      await student.locator('.att-secondary-summary > summary').first().click();
      const stats = student.locator('[data-slot="stat-strip"]');
      await expect(stats.locator('dt')).toHaveText(['已點名', '到班', '遲到', '缺席／請假']);
      await page.waitForLoadState('networkidle');
      await expect(header).toHaveScreenshot(`attendance-header-${width}.png`, { maxDiffPixelRatio: 0.001 });
      await expect(stats).toHaveScreenshot(`attendance-stats-${width}.png`, { maxDiffPixelRatio: 0.001 });
      const studentA11y = await new AxeBuilder({ page }).include('[data-guide="attendance-header"]').include('[data-slot="stat-strip"]').analyze();
      expect(studentA11y.violations).toEqual([]);
      await header.getByRole('tab', { name: '學生點名' }).press('End');
      const staff = page.getByRole('tabpanel', { name: '老師打卡' });
      await expect(staff).toBeVisible();
      await page.waitForLoadState('networkidle');
      await expect(header.getByRole('button', { name: '重新整理' })).toHaveCount(0);
      await staff.locator('.att-secondary-summary > summary').first().click();
      const accessibility = await new AxeBuilder({ page }).include('[data-guide="attendance-header"]').include('[data-slot="stat-strip"]').analyze();
      expect(accessibility.violations).toEqual([]);
      await header.getByRole('tab', { name: '老師打卡' }).press('Home');
      await expect(student).toBeVisible();
    });
  }

  test('teacher attendance opens the student workspace directly', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 });
    const teacherReads = [];
    page.on('request', r => { if (new URL(r.url()).pathname.includes('/teacher-attendance')) teacherReads.push(r.url()); });
    await installApiMocks(page, 'normal', 'attendance');
    await page.goto('/pilot-mount.html?page=attendance&role=teacher');
    await expect(page.getByRole('region', { name: '學生點名', exact: true })).toBeVisible();
    await expect(page.getByRole('tab', { name: '老師打卡' })).toHaveCount(0);
    await page.getByRole('button', { name: '重新整理', exact: true }).first().click();
    await page.waitForLoadState('networkidle');
    expect(teacherReads).toEqual([]);
  });

  test('director attendance keeps the action queue ahead of secondary context', async ({ page }) => {
    await openPilot(page, { pageName: 'attendance', mode: 'empty', viewport: { width: 1440, height: 900 } });

    const studentTab = page.getByRole('tab', { name: '學生點名' });
    const teacherTab = page.getByRole('tab', { name: '老師打卡' });
    const studentPanel = page.getByRole('tabpanel', { name: '學生點名' });
    await expect(studentTab).toHaveAttribute('aria-selected', 'true');
    await expect(studentTab).toHaveAttribute('aria-controls', await studentPanel.getAttribute('id'));
    await expect(studentPanel).toHaveAttribute('aria-labelledby', await studentTab.getAttribute('id'));
    await expect(studentPanel).toHaveAttribute('tabindex', '0');
    await expect(page.getByText('今日待點名堂次', { exact: true })).toBeVisible();
    await expect(studentPanel.locator(':scope > .att-secondary-summary')).not.toHaveAttribute('open', '');

    await studentTab.focus();
    await studentTab.press('ArrowRight');
    await expect(teacherTab).toBeFocused();
    const teacherPanel = page.getByRole('tabpanel', { name: '老師打卡' });
    await expect(teacherTab).toHaveAttribute('aria-selected', 'true');
    await expect(teacherTab).toHaveAttribute('aria-controls', await teacherPanel.getAttribute('id'));
    await expect(teacherPanel).toHaveAttribute('aria-labelledby', await teacherTab.getAttribute('id'));
    await expect(teacherPanel).toHaveAttribute('tabindex', '0');
    const anomalies = teacherPanel.getByRole('region', { name: '課表異常待處理' });
    await expect(anomalies).toBeVisible();
    await expect(anomalies.getByRole('heading', { name: /^課表異常待處理/ })).toBeVisible();
    await expect(teacherPanel.locator(':scope > .att-secondary-summary')).toHaveCount(3);
    await expect(teacherPanel.locator(':scope > .att-secondary-summary').first()).not.toHaveAttribute('open', '');
  });

  test('dual-capability staff keeps one identity while switching scoped work context', async ({ page }) => {
    const meRequests = [];
    await openPilot(page, {
      pageName: 'app',
      mode: 'normal',
      viewport: { width: 1440, height: 900 },
      authProfile: {
        userId: 9901,
        capabilities: ['director', 'teacher'],
        initialActingAs: 'director',
        onAuthRequest: (request) => meRequests.push(request),
      },
    });

    const modeSwitch = page.locator('[data-guide="app-staff-mode-switch"]');
    await expect(modeSwitch).toBeVisible({ timeout: 15_000 });
    await expect(modeSwitch.locator('button')).toHaveCount(2);
    await expect(modeSwitch.locator('button').filter({ hasText: '主任' })).toHaveClass(/active/);
    expect(meRequests[0]).toEqual({ actingAs: 'director', userId: 9901 });

    await modeSwitch.locator('button').filter({ hasText: '老師' }).click();
    await expect(page.locator('.account-role').first()).toContainText('老師');
    await expect.poll(() => meRequests.at(-1)?.actingAs).toBe('teacher');
    expect(meRequests.every((request) => request.userId === 9901)).toBe(true);
    await expect(modeSwitch.locator('button').filter({ hasText: '老師' })).toHaveClass(/active/);

    await modeSwitch.locator('button').filter({ hasText: '主任' }).click();
    await expect(page.locator('.account-role').first()).toContainText('主任');
    await expect.poll(() => meRequests.at(-1)?.actingAs).toBe('director');
    expect(meRequests.every((request) => request.userId === 9901)).toBe(true);
    await expect(modeSwitch.locator('button').filter({ hasText: '主任' })).toHaveClass(/active/);
  });
});

// Sequencing doc item 6: no horizontal overflow on the motion pages at 375 and 390.
test.describe('No horizontal overflow (director home, Login)', () => {
  for (const width of [375, 390]) {
    for (const [name, pageName, mode] of [['director-home', 'director', 'dashboard'], ['login', 'login', 'normal']]) {
      test(`${name} @${width}`, async ({ page }) => {
        await openPilot(page, { pageName, mode, viewport: { width, height: 812 } });
        await dismissOverlays(page);
        await page.waitForLoadState('networkidle');
        const wide = await page.evaluate(() => [...document.querySelectorAll('body *')]
          .filter((e) => e.getBoundingClientRect().right > window.innerWidth + 1)
          // ignore content clipped by an ancestor (decorative layers such as the Login aurora)
          .filter((e) => { for (let p = e.parentElement; p; p = p.parentElement) { const o = getComputedStyle(p).overflowX; if (o === 'hidden' || o === 'clip' || o === 'auto' || o === 'scroll') return false; } return true; })
          .map((e) => `${e.tagName}.${String(e.className).slice(0, 40)}`));
        expect(wide).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      });
    }
  }
});

// In-app #518 review: a confirm opened over the course drawer must stack above it and be clickable.
test('course drawer: a confirm dialog is topmost and clickable @drawer-confirm', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/pilot-mount.html?page=course-manager&mode=confirm');
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
  await expect(page.locator('[data-testid="course-manager"]')).toBeVisible();
  const confirm = page.getByRole('dialog', { name: '暫停課程？' });
  await expect(confirm).toBeVisible();
  const cancel = page.locator('[data-testid="confirm-cancel"]');
  const topmost = await cancel.evaluate((el) => {
    const r = el.getBoundingClientRect();
    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    return !!hit && (hit === el || el.contains(hit));
  });
  expect(topmost).toBe(true);
  await cancel.click({ timeout: 3000 });
});

// In-app #519: 新增課程 on 課程查找 opens the shared scheduler with the student still to be picked.
test('course page: 新增課程 opens the shared create-course form @create-course', async ({ page }) => {
  await openPilot(page, { pageName: 'course', mode: 'normal', viewport: { width: 1280, height: 900 } });
  await dismissOverlays(page);
  await page.locator('[data-testid="course-header-create"]').click();
  const form = page.locator('.universal-scheduler-modal').first();
  await expect(form).toBeVisible();
  await expect(form.locator('label:visible', { hasText: '學生 *' }).first()).toBeVisible();
});

// Visual regression (#4952). Tagged @visual: skipped by playwright.ui-foundation.config.js,
// run only by playwright.visual.config.js inside the pinned Playwright Docker image (npm run test:visual).
test.describe('Visual regression @visual', () => {
  test.beforeEach(installVisualFonts);

  const directorHome = ['director-home', 'director', 'dashboard'];
  const teacherHome = ['teacher-home', 'teacher', 'normal'];
  const pages = [
    directorHome,
    teacherHome,
    ['calendar', 'calendar', 'normal'],
    ['attendance', 'attendance', 'normal'],
    ['learning-records', 'learning', 'normal'],
    ['students', 'students', 'normal'],
    ['course-management', 'course', 'normal'],
    ['billing-center', 'tuition', 'normal'],
    ['login', 'login', 'normal'],
  ];
  test('login-dark @390', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
    await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
    await openPilot(page, { pageName: 'login', mode: 'normal', viewport: { width: 390, height: 844 } });
    await page.locator('html').evaluate(root => root.setAttribute('data-theme', 'dark'));
    await expect(page.locator('.login-card')).toHaveScreenshot('login-dark-390.png');
  });
  for (const vp of [
    { name: '1280', width: 1280, height: 900, scenarios: pages },
    { name: '375', width: 375, height: 812, scenarios: pages },
    { name: '390', width: 390, height: 844, scenarios: [directorHome, teacherHome] },
  ]) {
    test(`teacher-home fallback @${vp.name}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      let requested = false;
      await openPilot(page, { pageName: 'teacher', mode: 'normal', viewport: vp,
        configure: async p => {
          await installTeacherWorkbenchLayoutMock(p);
          await p.route('**/api/v1/me/week-hours', route => {
            requested = true;
            return route.fulfill({ status: 503, json: {} });
          });
        },
      });
      await dismissOverlays(page);
      await expect(page.locator('[data-guide="teacher-next-action"]').getByRole('button')).toBeVisible();
      await expect(page.locator('[data-guide="teacher-home-clockin"]')).toContainText('08:40');
      await page.waitForLoadState('networkidle');
      expect(requested).toBe(true);
      await expect(page.getByTestId('teacher-week-hours')).toHaveCount(0);
      await expect(page.locator('[data-guide="teacher-home-header"]')).toContainText('查看今日待辦與本週跨分校課表。');
      await expect(page).toHaveScreenshot(`teacher-home-fallback-${vp.name}.png`, {
        fullPage: true,
        mask: [page.locator('[class*="avatar"], time')],
      });
    });
    for (const [name, pageName, mode] of vp.scenarios) {
      test(`${name} @${vp.name}`, async ({ page }) => {
        await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
        const teacherWorkbench = name === 'teacher-home';
        await openPilot(page, { pageName, mode, viewport: vp,
          configure: teacherWorkbench ? installTeacherWorkbenchLayoutMock : null });
        await dismissOverlays(page);
        if (name === 'director-home') {
          await expect(page.getByTestId('hero-marked')).toHaveText('還有 1 堂沒點名');
        }
        if (teacherWorkbench) {
          await expect(page.locator('[data-guide="teacher-next-action"]').getByRole('button')).toBeVisible();
          await expect(page.locator('[data-guide="teacher-home-clockin"]')).toContainText('08:40');
          await expect(page.getByTestId('teacher-week-hours')).toHaveText('本週已上 6.5 小時（4 堂，以已點名為準）');
          await expect(page.getByTestId('teacher-week-hours')).toBeInViewport(); // no scrolling, however many lessons today has
        }
        await page.waitForLoadState('networkidle');
        await expect(page).toHaveScreenshot(`${name}-${vp.name}.png`, {
          fullPage: true,
          mask: [page.locator('[class*="avatar"], time')],
        });
      });
    }
  }
  for (const vp of [{ width: 1280, height: 900 }, { width: 390, height: 844 }]) {
    for (const { mode, heading } of [
      { mode: 'normal', heading: '我的意見與建議' },
      { mode: 'admin', heading: '意見與建議（處理中心）' },
    ]) {
      test(`feedback report list ${mode} @${vp.width}`, async ({ page }) => {
        await page.setViewportSize(vp);
        await page.clock.setFixedTime(new Date('2026-12-05T10:00:00+08:00'));
        await installFeedbackReportListLayoutMock(page);
        await page.goto(`/bug-reports-pilot-mount.html?mode=${mode}`);
        const title = page.getByRole('heading', { name: heading, exact: true });
        await expect(title).toBeVisible();
        await expect(title).toHaveCSS('font-weight', '700'); // PageHeader uses font-bold at both widths.
        await expect(page.locator('.bug-item')).toHaveCount(2);
        // A single status badge can change within the page-wide pixel tolerance.
        const resolved = page.locator('.bug-item').filter({ hasText: '上課提醒需要補充' });
        await expect(resolved.getByText(mode === 'admin' ? '待回報者確認' : '待我確認', { exact: true })).toBeVisible();
        await expect(page).toHaveScreenshot(`feedback-report-list-${mode}-${vp.width}.png`, { fullPage: true });
      });
      test(`feedback report detail ${mode} @${vp.width}`, async ({ page }) => {
        await page.setViewportSize(vp);
        await page.clock.setFixedTime(new Date('2026-12-05T10:00:00+08:00'));
        await installFeedbackReportDetailLayoutMock(page);
        await page.goto(`/bug-reports-pilot-mount.html?mode=${mode}`);
        await page.getByRole('button', { name: /附件內容顯示不全/ }).click();
        const detail = page.locator('.detail-card');
        await expect(detail.getByRole('heading', { name: '附件內容顯示不全', exact: true })).toBeVisible();
        await expect(detail.getByRole('textbox', { name: '留言內容' })).toBeVisible();
        await expect(page).toHaveScreenshot(`feedback-report-detail-${mode}-${vp.width}.png`, { fullPage: true });
      });
    }
    test(`feedback report verification @${vp.width}`, async ({ page }) => {
      await page.setViewportSize(vp);
      await page.clock.setFixedTime(new Date('2026-12-05T10:00:00+08:00'));
      await page.addInitScript(() => localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 42 } })));
      await installFeedbackReportDetailLayoutMock(page, { status: 'resolved', reporter_user_id: 42 });
      await page.goto('/bug-reports-pilot-mount.html?mode=normal');
      await page.getByRole('button', { name: /附件內容顯示不全/ }).click();
      const prompt = page.getByRole('alert').filter({ hasText: '請確認問題是否已修好' });
      await expect(prompt.getByRole('button', { name: '確認已修好', exact: true })).toBeVisible();
      await expect(prompt).toHaveScreenshot(`feedback-report-verification-${vp.width}.png`);
    });
  }

  // #4918: 課程管理 drawer (overview, 月曆, 帳務) from fixture props, no API.
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '375', width: 375, height: 812 }]) {
    for (const [name, tab, view] of [['course-manager-overview', 'overview'], ['course-manager-month', 'sessions', 'calendar'], ['course-manager-list', 'sessions', 'list'], ['course-manager-settings', 'settings'], ['course-manager-billing', 'billing']]) {
      test(`${name} @${vp.name}`, async ({ page }) => {
        await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await page.goto(`/pilot-mount.html?page=course-manager&tab=${tab}&mode=needs`);
        await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
        if (view) await page.locator(`[data-testid="course-manager-view-${view}"]`).click();
        if (name === 'course-manager-overview') {
          const remaining = page.getByTestId('course-manager-overview')
            .locator('[aria-label="營運狀態"] [aria-live="polite"]');
          await expect(remaining).toHaveText('剩 5 堂');
          await expect(remaining).toBeInViewport();
          expect(await remaining.evaluate(el =>
            el.scrollWidth <= el.clientWidth && el.scrollHeight <= el.clientHeight
          )).toBe(true);
        }
        await page.waitForLoadState('networkidle');
        await expect(page).toHaveScreenshot(`${name}-${vp.name}.png`, { fullPage: true });
      });
    }
  }
  // #4989: 版本更新 at 1280 and 390. The page reads a module generated from docs/staff-updates, so the dev
  // server's answer for that module is replaced with fixed fake notes: the baseline does not move with every new note.
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`release-notes @${vp.name}`, async ({ page }) => {
      const fakeNote = (n, extra = {}) => ({
        id: `visual-${n}`, version: `2026.09.${String(15 - n).padStart(2, '0')}`, publishedAt: `2026-09-${String(15 - n).padStart(2, '0')}`, date: `2026-09-${String(15 - n).padStart(2, '0')}`,
        title: `測試公告標題 ${n}`, summary: `這是第 ${n} 則測試公告的白話摘要，說明這次改了什麼。`, importance: 'digest',
        sections: [{ title: '你現在可以', items: [`測試操作說明 ${n}-1`, `測試操作說明 ${n}-2`] }], ...extra,
      });
      const staffUpdates = [
        fakeNote(1, { importance: 'major', effectiveAt: '2026-09-16' }),
        fakeNote(2, { sections: [{ title: '怎麼操作', items: ['先開啟測試頁面。', '再按下測試按鈕。'] }, { title: '要注意', items: ['這是測試資料。'] }] }),
        fakeNote(3, { importance: 'action_required' }),
        fakeNote(4, { importance: 'major' }),
        fakeNote(5),
        fakeNote(6),
      ];
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.route('**/staffUpdates.generated.js*', (route) => route.fulfill({
        contentType: 'text/javascript', body: `export const staffUpdates = ${JSON.stringify(staffUpdates)};`,
      }));
      await page.goto('/pilot-mount.html?page=release-notes&role=director');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await expect(page.getByTestId('release-note-featured')).toContainText('測試公告標題 1');
      await expect(page.getByTestId('release-note')).toHaveCount(3);
      // One 操作細節 is open in the baseline (set directly: no hover or focus ring in the picture).
      await page.locator('[data-testid="release-note"] details').first().evaluate((details) => { details.open = true; });
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`release-notes-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4989: 分校健康 at 1280 and 390 with three fixed fake branches (one of each colour); generated_at is fixed.
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`branch-health @${vp.name}`, async ({ page }) => {
      const dim = (status, label, extra = {}) => ({ status, label, source: '測試來源', signals: [{ key: 'a', label: '測試訊號', value: '3 筆' }], period: 'rolling_28_days', next_step: '先看測試項目', ...extra });
      const dims = (over = {}) => ({ students: dim('green', '穩定'), teaching: dim('green', '穩定'), parents: dim('unavailable', '待接資料', { signals: [], period: null }), teachers: dim('green', '穩定'), operations: dim('green', '穩定'), ...over });
      const data = [
        { branch_id: 1, branch_name: '測試分校甲', status: 'red', headline: '教師訊號需要優先查看，其他已接入訊號穩定。', dimensions: dims({ teachers: dim('red', '緊急') }) },
        { branch_id: 2, branch_name: '測試分校乙', status: 'yellow', headline: '教學訊號需要注意。', dimensions: dims({ teaching: dim('yellow', '需注意') }) },
        { branch_id: 3, branch_name: '測試分校丙', status: 'green', headline: '目前沒有紅色或黃色訊號。', dimensions: dims() },
      ];
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.route('**/api/v1/admin/branch-health', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data, meta: { generated_at: '2026-09-15T10:00:00+08:00' } }) }));
      await page.goto('/pilot-mount.html?page=branch-health&role=super_admin');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await expect(page.locator(vp.width <= 900 ? '.branch-health__mobile-card' : '.branch-health__table tbody tr')).toHaveCount(3);
      await expect(page.getByRole('heading', { name: '測試分校甲 詳情' })).toBeVisible();
      await page.mouse.move(0, 0);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`branch-health-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4989: 科目管理 at 1280 and 390 with three fixed fake subjects (one shared, two campus-owned).
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`subject-settings @${vp.name}`, async ({ page }) => {
      const data = [{ id: 1, name: '測試共用科目', campus_id: null }, { id: 2, name: '測試分校科目甲', campus_id: 1 }, { id: 3, name: '測試分校科目乙', campus_id: 1 }];
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.route('**/api/v1/**', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(new URL(route.request().url()).pathname === '/api/v1/subjects' ? data : { data: [] }) }));
      await page.goto('/pilot-mount.html?page=subject-settings');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await expect(page.locator(vp.width < 768 ? '.subject-mobile-card' : '.subject-table tbody tr')).toHaveCount(3);
      await page.mouse.move(0, 0);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`subject-settings-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4989: 衝突審查 at 1280 and 390 with two fixed fake conflicts (two LINE accounts each), as a super admin.
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`binding-conflicts @${vp.name}`, async ({ page }) => {
      const side = (id, campus, masked, day) => ({ id, campus_id: campus, campus_name: campus === 1 ? '測試分校甲' : '測試分校乙', line_user_id_masked: masked, bound_at: `2026-10-0${day}T12:00:00+08:00` });
      const data = { conflicts: [
        { id: 7, student_id: 7, student_name: '測試學生甲', campus_count: 2, bindings: [side(11, 1, 'U1111111…aaaa', 1), side(12, 2, 'U2222222…bbbb', 2)] },
        { id: 8, student_id: 8, student_name: '測試學生乙', campus_count: 1, bindings: [side(21, 1, 'U3333333…cccc', 3), side(22, 1, 'U4444444…dddd', 4)] },
      ] };
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.route('**/api/v1/**', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(new URL(route.request().url()).pathname === '/api/v1/bindings/conflicts' ? data : { data: [] }) }));
      await page.goto('/pilot-mount.html?page=binding-conflicts&role=super_admin');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await expect(page.locator(vp.width <= 720 ? '.bcrp-mobile-card' : '.bcrp-table tbody tr')).toHaveCount(2);
      await page.mouse.move(0, 0);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`binding-conflicts-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4989: 綁定健康度 at 1280 and 390 with fixed fake metrics; the clock is fixed because the header shows the load time.
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`binding-health @${vp.name}`, async ({ page }) => {
      const data = {
        overall: { bound_count: 82, student_total: 100 },
        weekly_summary: { bound: 7, unbound: 2, net: 5 },
        by_campus: [
          { campus_id: 1, campus_name: '測試分校甲', rate: 0.86, bound_count: 43, student_total: 50 },
          { campus_id: 2, campus_name: '測試分校乙', rate: 0.78, bound_count: 39, student_total: 50 },
        ],
        trend: { day: [60, 64, 63, 70, 75, 74, 82].map((bound, i) => ({ date: `2026-09-0${i + 1}`, bound })), week: [{ week: '2026-W35', bound: 70 }, { week: '2026-W36', bound: 82 }] },
        unbound_active: [
          { student_id: 11, student_name: '測試學生甲', campus_id: 1, campus_name: '測試分校甲' },
          { student_id: 12, student_name: '測試學生乙', campus_id: 2, campus_name: '測試分校乙' },
        ],
        anomalies: [
          { id: 101, type: '重複綁定', severity: 'warning', campus_id: 2, campus_name: '測試分校乙', student_name: '測試學生丙', occurred_at: '' },
          { id: 102, type: '綁定失效', severity: 'danger', campus_id: 1, campus_name: '測試分校甲', occurred_at: '' },
        ],
      };
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.route('**/api/v1/**', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(new URL(route.request().url()).pathname === '/api/v1/bindings/metrics' ? data : { data: [] }) }));
      await page.goto('/pilot-mount.html?page=binding-health&role=director');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await expect(page.locator('.bhd-metric')).toHaveCount(4);
      await expect(page.locator('.bhd-line')).toBeVisible();
      await page.mouse.move(0, 0);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`binding-health-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4989: 教室管理 at 1280 and 390 with three fixed fake rooms (two active, one inactive with a long memo).
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`classroom @${vp.name}`, async ({ page }) => {
      const data = [
        { id: 1, name: '測試教室甲', capacity: 12, memo: '靠窗，適合小組討論', is_active: true },
        { id: 2, name: '測試教室乙', capacity: 4, memo: '', is_active: true },
        { id: 3, name: '測試多功能教室', capacity: 24, memo: '設備收納於後方櫃體，請保持走道暢通', is_active: false },
      ];
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.route('**/api/v1/**', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify(new URL(route.request().url()).pathname === '/api/v1/rooms' ? data : { data: [] }) }));
      await page.goto('/pilot-mount.html?page=classroom');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await expect(page.locator(vp.width < 768 ? '.room-mobile-card' : '.room-table tbody tr')).toHaveCount(3);
      await page.mouse.move(0, 0);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`classroom-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4989: 課表回報管理 at 1280 and 390 with three fixed fake reports; the first one is opened on the 處理說明 form.
  for (const vp of [{ name: '1280', width: 1280, height: 900 }, { name: '390', width: 390, height: 844 }]) {
    test(`schedule-discrepancy @${vp.name}`, async ({ page }) => {
      const report = (id, extra) => ({
        id, reporter_name: '測試老師', branch_name: '測試分校', student_name: `測試學生${id}`, session_date: '2026-09-15',
        time_range: '10:00–12:00', corrected_time_range: null, discrepancy_type_label: '時段不符', status: 'pending',
        notes: '', class_session_id: 5000 + id, created_at: '2026-09-15T09:30:00', acknowledged_at: null, resolved_at: null, ...extra,
      });
      const data = [
        report(1, { corrected_time_range: '11:00–13:00', notes: '請確認調課後的時段。' }),
        report(2, { discrepancy_type_label: '缺少堂次', time_range: '', status: 'pending', subject: '數學' }),
        report(3, { status: 'pending', notes: '這是一段較長的回報備註，用來確認小螢幕上會自然折行。' }),
      ];
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await installApiMocks(page, 'normal', 'discrepancy');
      await page.route(/schedule-discrepancies\?/, (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data }) }));
      await page.goto('/pilot-mount.html?page=discrepancy&mode=normal');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      const first = vp.width <= 768 ? page.locator('.dsc-mcard').first() : page.locator('.dsc-table tbody tr').first();
      await expect(first).toContainText('測試學生1');
      await first.getByRole('button', { name: '接手處理', exact: true }).click();
      await page.mouse.move(0, 0);
      await page.waitForLoadState('networkidle');
      await expect(page).toHaveScreenshot(`schedule-discrepancy-${vp.name}.png`, { fullPage: true });
    });
  }

  // #4986 step 1: 家長首頁 3 cards at 390px, mocked dashboard (fake data only).
  test('parent-home @390', async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.addInitScript(() => localStorage.setItem('parent_portal_token', 'e2e-parent-visual-token'));
    await page.route('**/api/v1/**', (route) => {
      const url = new URL(route.request().url());
      const json = url.pathname.includes('/parent/dashboard') ? {
        student: { id: 1, name: '測試學生甲', grade: '國二', campus_id: 1, campus_name: '測試分校', line_linked: false },
        enrollments: [],
        cross_campus_access: 'actions',
        learning_records: [{ id: 1, Subject: '數學', SessionDate: '2026-09-12', Comment: '因式分解進步很多，回家複習講義。', parent_feedback: null }],
        learning_records_meta: { total: 1, has_more: false },
        attendance_history: [],
        upcoming_sessions: [{ id: 11, SessionDate: '2026-09-18', StartTime: '15:00', EndTime: '16:00', Status: 'scheduled', Subject: '英文' }],
        classes: [],
        payment_alerts: [{ class_id: 5, subject: '英文', remaining_sessions: 2, paid: false }],
        invoices: [{ id: 9, Status: 'unpaid', TotalAmount: 7200, DueDate: '2026-09-20', payments: [] }],
        announcements: [],
      } : { data: [] };
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(json) });
    });
    await page.goto('/pilot-mount.html?page=parent');
    await expect(page.locator('[data-guide="parent-home"] [data-slot="card"]')).toHaveCount(3);
    await page.waitForLoadState('networkidle');
    await expect(page).toHaveScreenshot('parent-home-390.png', { fullPage: true });
  });

  // 字級 大: same page with the large size saved (標準 is parent-home-390).
  // #4986 3 cards at 390px, mocked dashboard (fake data only).
  test('parent-home-large @390', async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.addInitScript(() => { localStorage.setItem('parent_portal_token', 'e2e-parent-visual-token'); localStorage.setItem('alltrue_text_size', 'large'); });
    await page.route('**/api/v1/**', (route) => {
      const url = new URL(route.request().url());
      const json = url.pathname.includes('/parent/dashboard') ? {
        student: { id: 1, name: '測試學生甲', grade: '國二', campus_id: 1, campus_name: '測試分校', line_linked: false },
        enrollments: [],
        cross_campus_access: 'actions',
        learning_records: [{ id: 1, Subject: '數學', SessionDate: '2026-09-12', Comment: '因式分解進步很多，回家複習講義。', parent_feedback: null }],
        learning_records_meta: { total: 1, has_more: false },
        attendance_history: [],
        upcoming_sessions: [{ id: 11, SessionDate: '2026-09-18', StartTime: '15:00', EndTime: '16:00', Status: 'scheduled', Subject: '英文' }],
        classes: [],
        payment_alerts: [{ class_id: 5, subject: '英文', remaining_sessions: 2, paid: false }],
        invoices: [{ id: 9, Status: 'unpaid', TotalAmount: 7200, DueDate: '2026-09-20', payments: [] }],
        announcements: [],
      } : { data: [] };
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(json) });
    });
    await page.goto('/pilot-mount.html?page=parent');
    await expect(page.locator('[data-guide="parent-home"] [data-slot="card"]')).toHaveCount(3);
    await page.waitForLoadState('networkidle');
    await expect(page).toHaveScreenshot('parent-home-large-390.png', { fullPage: true });
  });
});


// #527 redesign: real course page, existing mocks, no production traffic or baseline updates.
for (const width of [375, 1280]) {
  test(`course workbench preserves billing scroll and viewport bounds @${width}`, async ({ page }) => {
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort('blockedbyclient'));
    await openPilot(page, { pageName: 'course', mode: 'normal', viewport: { width, height: 900 } });
    await dismissOverlays(page);
    const bounds = await page.evaluate(() => ({ viewport: innerWidth, document: document.documentElement.scrollWidth, body: document.body.scrollWidth }));
    expect.soft(bounds.document).toBeLessThanOrEqual(width);
    expect.soft(bounds.body).toBeLessThanOrEqual(width);
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `course-workbench-default-${width}.png`), fullPage: true });
    const group = page.locator('.student-group-card').first();
    await group.getByRole('tab', { name: '帳務資料', exact: true }).click();
    const billing = group.locator('.student-billing-wrap');
    expect(await billing.evaluate((el) => getComputedStyle(el).overflowX)).toBe('auto');
    if (width === 375) {
      // Slice 6 of issue 4989 (approved change: it replaces the old assertion that the 375 table scrolls sideways, a known UX defect):
      // under 1024px each bill is a stacked card, nothing scrolls sideways, and every row action sits inside the viewport.
      await expect(billing.locator('tbody tr').first()).toBeVisible();
      expect(await billing.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
      const outside = await billing.evaluate((el, vw) => [...el.querySelectorAll('tbody button')].filter((b) => {
        const r = b.getBoundingClientRect();
        return r.width > 0 && (r.left < 0 || r.right > vw);
      }).length, width);
      expect(outside, 'every billing row action is inside the viewport without scrolling').toBe(0);
      const rows = billing.locator('tbody tr');
      for (let i = 0; i < await rows.count(); i += 1) {
        const row = rows.nth(i);
        await expect(row.locator('button:not(.action-menu-trigger):visible'), `row ${i} shows exactly one visible action button`).toHaveCount(1);
      }
      await page.screenshot({ path: path.join(outDir, `course-workbench-billing-${width}.png`) });
      // Every bill in this fixture is paid, so the ledger is the one visible primary action. The owed row's 更多 menu is asserted in the layout guard.
      const direct = rows.first().locator('.btn-invoices:visible');
      if (await direct.count()) {
        await direct.click();
      } else {
        await rows.first().locator('.action-menu-trigger:visible').click();
        await page.getByRole('menuitem', { name: '在這裡看帳務' }).click();
      }
    } else {
      await expect(billing.locator('tbody .btn-invoices').first()).toBeAttached();
      await billing.evaluate((el) => { el.scrollLeft = el.scrollWidth; });
      const ledger = billing.locator('tbody .btn-invoices').first();
      await ledger.scrollIntoViewIfNeeded();
      await expect(ledger).toBeInViewport();
      await page.screenshot({ path: path.join(outDir, `course-workbench-billing-${width}.png`) });
      await ledger.click();
    }
    await expect(page.getByText('學生帳務', { exact: true }).first()).toBeVisible();
  });
}

test('course workbench desktop tools stay clickable above the filter card', async ({ page }) => {
  await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
    ? route.fallback() : route.abort('blockedbyclient'));
  await openPilot(page, { pageName: 'course', mode: 'normal', viewport: { width: 1280, height: 900 } });
  await dismissOverlays(page);
  const tools = page.locator('.course-tools-menu');
  await tools.locator('summary').click();
  const collapse = tools.getByRole('button', { name: '全部收合', exact: true });
  const topmost = await collapse.evaluate((el) => {
    const rect = el.getBoundingClientRect();
    return el.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2));
  });
  expect(topmost).toBe(true);
  await collapse.click();
  await expect(page.locator('.student-group-toggle').first()).toHaveAttribute('aria-expanded', 'false');
  await tools.getByRole('button', { name: '全部展開', exact: true }).click();
  await expect(page.locator('.student-group-toggle').first()).toHaveAttribute('aria-expanded', 'true');
  fs.mkdirSync(outDir, { recursive: true });
  await page.screenshot({ path: path.join(outDir, 'course-workbench-tools-1280.png') });
});

for (const scenario of [
  { width: 390, height: 844, root: 16 },
  { width: 1280, height: 900, root: 16 },
  { width: 390, height: 844, root: 32 },
]) {
  test(`course contract workbench keeps facts, filters and actions reachable @${scenario.width}-root${scenario.root}`, async ({ page }) => {
    await page.setViewportSize({ width: scenario.width, height: scenario.height });
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort('blockedbyclient'));
    await installApiMocks(page, 'normal', 'course');
    const contract = (id, extra = {}) => ({
      id, student_id: 900527, student_name: '合成學生', teacher_name: id === 50 ? '合成老師甲' : id === 40 ? '合成老師乙' : '合成老師丙', subject: '英文',
      first_class_date: id === 50 ? '2025-01-01' : '2026-09-01', status: 'active',
      ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8,
      sessions_used: 3, remaining_sessions: 5, payment_status: 'unpaid', class_type: 'one_on_one', ...extra,
    });
    const contracts = [contract(50), contract(40, { status: 'inactive', history_reason: 'completed', closed_reason: 'completed', payment_status: 'paid' }),
      contract(30, { status: 'inactive', history_reason: 'settled_pending', closed_reason: 'settled_pending', usage_balance_status: 'review_required', sessions_used: 8, remaining_sessions: 0 })];
    await page.route('**/api/v1/student-classes?**', (route) => {
      const status = new URL(route.request().url()).searchParams.get('status');
      const data = status ? contracts.filter((row) => row.status === status) : contracts;
      return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
    await page.goto('/pilot-mount.html?page=course&mode=normal');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    await page.evaluate((rootSize) => { document.documentElement.style.fontSize = `${rootSize}px`; }, scenario.root);
    await expect(page.getByRole('heading', { level: 2, name: '課程查找', exact: true })).toBeVisible();
    const status = page.locator('#course-filter-status');
    expect(await status.evaluate((el) => el.closest('details') === null)).toBe(true);
    await status.selectOption('active');
    await expect(page.getByTestId('course-active-filters')).toContainText('進行中');
    await expect(page.locator('.course-row')).toHaveCount(1);
    await page.locator('.focus-btn').click();
    await expect(page.locator('.focus-mode-banner')).toContainText('篩選仍套用');
    await page.locator('.focus-mode-banner button').click();
    await expect(status).toHaveValue('active');
    await page.getByTestId('course-filter-clear').click();
    await expect(status).toHaveValue('');
    await expect(page.getByTestId('course-active-filters')).toHaveCount(0);
    await expect(page.locator('.course-row')).toHaveCount(2);
    await page.locator('.history-section__toggle').click();
    const cards = page.locator('.course-row, .history-course-card');
    // #559: pending reconciliation stays working, before the single history collection.
    expect(await cards.evaluateAll((rows) => rows.map((row) => Number(row.getAttribute('data-contract-id'))))).toEqual([50, 30, 40]);
    const primaryRow = page.locator('.course-row').filter({ has: page.locator('[data-course-id="50"]') });
    for (const field of await primaryRow.locator('[data-col], .cell-actions').all()) {
      await field.scrollIntoViewIfNeeded();
      await expect(field).toBeInViewport();
      const rect = await field.boundingBox();
      expect(rect.x).toBeGreaterThanOrEqual(0);
      expect(rect.x + rect.width).toBeLessThanOrEqual(scenario.width + 1);
    }
    const menu = primaryRow.getByRole('button', { name: /更多/ });
    await menu.scrollIntoViewIfNeeded();
    expect((await menu.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await menu.click();
    await expect(page.getByRole('menu')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu).toBeFocused();
    const quantityLabel = primaryRow.locator('[data-col="remaining"] .contract-field-label');
    const standardSize = await quantityLabel.evaluate((el) => parseFloat(getComputedStyle(el).fontSize));
    await page.getByRole('radio', { name: '大', exact: true }).click();
    expect(await quantityLabel.evaluate((el) => parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThan(standardSize);
    await page.getByRole('radio', { name: '標準', exact: true }).click();
    const manager = primaryRow.getByTestId('course-manager-open');
    if (process.env.VITE_COURSE_MANAGER_V1 === 'true') {
      await expect(manager).toBeVisible();
      await manager.click();
      await expect(page.getByTestId('course-manager')).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(page.getByTestId('course-manager')).toHaveCount(0);
      await expect(manager).toBeFocused();
    } else {
      await expect(manager).toHaveCount(0);
    }
    const usageNotice = page.locator('.course-row').filter({ has: page.locator('[data-course-id="30"]') }).getByTestId('course-usage-review');
    await expect(usageNotice.getByRole('button', { name: '查看上課紀錄', exact: true })).toBeVisible();
    await expect(usageNotice.getByRole('button', { name: '查看學生帳務', exact: true })).toBeVisible();
    const overflow = await page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) > innerWidth + 1);
    expect(overflow).toBe(false);
    fs.mkdirSync(outDir, { recursive: true });
    await primaryRow.scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(outDir, `course-workbench-${scenario.width}-root${scenario.root}.png`), fullPage: scenario.root === 16 });
  });
}

test.describe('installed App main landmarks', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
    for (const role of ['director', 'teacher']) {
      test(`attendance and exam grades each expose one main for ${role} @${viewport.width}`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await page.addInitScript(() => {
          localStorage.setItem('alltrue_text_size', 'large');
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
          Object.defineProperty(navigator, 'standalone', { value: true });
        });
        await page.route('**/api/v1/**', route => {
          const { pathname } = new URL(route.request().url());
          if (pathname === '/api/v1/me') {
            return route.fulfill({ json: { id: 9001, role, name: '測試人員', campuses: [1], must_change_password: false } });
          }
          if (pathname.endsWith('/branches') || pathname.endsWith('/campuses')) {
            return route.fulfill({ json: [{ id: 1, name: '測試分校', code: 'test' }] });
          }
          if (pathname === '/api/v1/me/pin/status') return route.fulfill({ json: { verified: true, pin_set: true } });
          return route.fulfill({ json: { data: [], unread_count: 0 } });
        });
        for (const [appPage, title] of [['attendance', '出缺勤管理'], ['exam-grades', '段考成績']]) {
          await page.goto(`/app-pilot-mount.html?app_page=${appPage}&role=${role}&branch_id=1`);
          const main = page.getByRole('main');
          await expect(main).toHaveCount(1);
          await expect(main.getByRole('heading', { name: title, exact: true })).toBeVisible();
          const header = main.locator('[data-slot="page-header"]');
          const bounds = await header.evaluate((element) => element.getBoundingClientRect().toJSON());
          expect(bounds.left, `${appPage} left page gutter`).toBe(16);
          expect(viewport.width - bounds.right, `${appPage} right page gutter`).toBe(16);
          expect(await main.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
          expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
        }
      });
    }
  }
});

// #5190: exercise the real shell, whose clipped overflow is invisible to document-width checks.
for (const width of [390, 412]) {
  for (const appPage of ['director', 'schedule-discrepancy']) {
    test(`account menu stays inside the real app shell on ${appPage} @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 915 });
      await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
        ? route.fallback() : route.abort('blockedbyclient'));
      await page.route('**/api/v1/**', async (route) => {
        const p = new URL(route.request().url()).pathname;
        if (route.request().method() !== 'GET') return route.fulfill({ json: { ok: true } });
        if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
        if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '測試分校', code: 'test' }] });
        if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
        if (p.includes('/schedule-discrepancies/summary')) return route.fulfill({ json: { pending: 0, acknowledged: 0, resolved: 0, withdrawn: 0 } });
        return route.fulfill({ json: { data: [] } });
      });
      await page.goto(`/pilot-mount.html?page=app&app_page=${appPage}`);
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
      await dismissOverlays(page);
      await expect(page.locator('.brand-idle-layer')).not.toBeVisible();
      if (appPage === 'schedule-discrepancy') await expect(page.getByTestId('schedule-discrepancy-page')).toBeVisible();
      const trigger = page.locator('.account-menu-trigger');
      await expect(trigger).toBeVisible();
      const geometry = await trigger.evaluate((el) => {
        const main = document.querySelector('.main-content');
        const bounds = el.getBoundingClientRect();
        const content = main.getBoundingClientRect();
        return { scrollWidth: main.scrollWidth, clientWidth: main.clientWidth, scrollLeft: main.scrollLeft,
          left: bounds.left, right: bounds.right, width: bounds.width, height: bounds.height,
          contentLeft: content.left, contentRight: content.right, viewportWidth: innerWidth };
      });
      fs.mkdirSync(outDir, { recursive: true });
      await page.screenshot({ path: path.join(outDir, `account-shell-${appPage}-${width}.png`) });
      expect.soft(geometry.scrollWidth, JSON.stringify(geometry)).toBe(geometry.clientWidth);
      expect.soft(geometry.scrollLeft).toBe(0);
      expect.soft(geometry.left).toBeGreaterThanOrEqual(geometry.contentLeft);
      expect.soft(geometry.right).toBeLessThanOrEqual(Math.min(geometry.contentRight, geometry.viewportWidth));
      expect.soft(geometry.width).toBeGreaterThanOrEqual(44);
      expect.soft(geometry.height).toBeGreaterThanOrEqual(44);
      // Native details remains keyboard operable after the layout change.
      await trigger.focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('.account-menu')).toHaveAttribute('open', '');
      await expect(page.getByRole('button', { name: '個人管理', exact: true })).toBeVisible();
      await page.keyboard.press('Enter');
      await expect(page.locator('.account-menu')).not.toHaveAttribute('open', '');
    });
  }
}

// #4989 課表回報管理 inside the REAL app shell (mocked API): 16px gutter, help panel below the title, toast above the phone nav.
for (const vp of [{ width: 390, height: 844, titleLines: 2 }, { width: 1280, height: 900, titleLines: 1 }]) {
  test(`schedule discrepancy in the app shell @${vp.width}`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const row = { id: 1, reporter_name: '測試老師', branch_name: '內湖分校', student_name: '測試學生', session_date: '2026-09-15', time_range: '10:00–12:00', corrected_time_range: '11:00–13:00', discrepancy_type_label: '時段不符', status: 'pending', notes: '請確認', class_session_id: 5, created_at: '2026-09-15T09:30:00' };
    await page.route('**/api/v1/**', async (route) => {
      const p = new URL(route.request().url()).pathname;
      if (route.request().method() !== 'GET') return route.fulfill({ json: { ok: true } });
      if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
      if (p.includes('/schedule-discrepancies/summary')) return route.fulfill({ json: { pending: 1, acknowledged: 0, resolved: 0, withdrawn: 0 } });
      if (p.includes('/schedule-discrepancies')) return route.fulfill({ json: { data: [row] } });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=app');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await page.getByText('老師回報課表不對').first().click();
    const root = page.getByTestId('schedule-discrepancy-page');
    await expect(root).toBeVisible();
    await expect(root.locator('.dsc-table tbody tr, .dsc-mcard').first()).toBeAttached();

    // Gutter: the first card sits shell 10px + page 6px (16px) inside the shell's content box on phones.
    // The shell must fit; do not compensate for the old clipped overflow by adding scrollLeft.
    if (vp.width === 390) {
      const gutter = await root.locator('.dsc-mcard').first().evaluate((el) => {
        const main = document.querySelector('.main-content');
        return Math.round(el.getBoundingClientRect().left - main.getBoundingClientRect().left);
      });
      expect(gutter).toBe(16);
    } else {
      // Table headers use the caption token, not the global 12px th rule.
      const th = await root.locator('.dsc-table th').first().evaluate((el) => parseFloat(getComputedStyle(el).fontSize));
      expect(th).toBeGreaterThanOrEqual(15);
      // The 回報時間 cell stays on one line and the row buttons sit side by side, not stacked.
      const layout = await root.locator('.dsc-table tbody tr').first().evaluate((tr) => {
        const ts = tr.querySelector('.dsc-ts');
        const lh = parseFloat(getComputedStyle(ts).lineHeight);
        const tops = [...tr.querySelectorAll('.dsc-row-ops button')].map((b) => Math.round(b.getBoundingClientRect().top));
        return { lines: Math.round(ts.getBoundingClientRect().height / lh), tops };
      });
      expect(layout.lines).toBe(1);
      expect(new Set(layout.tops).size).toBe(1);
    }

    // Help open: the panel is a full-width block below the title and the title keeps its lines.
    await page.locator('[data-testid="sdp-help"] > summary').click();
    const m = await page.evaluate(() => {
      const h2 = document.querySelector('[data-testid="sdp-help"] h2');
      const panel = document.querySelector('[data-testid="sdp-help"] [role="note"]');
      const header = document.querySelector('[data-testid="schedule-discrepancy-page"] header');
      const lh = parseFloat(getComputedStyle(h2).lineHeight);
      return { lines: Math.round(h2.getBoundingClientRect().height / lh), panelTop: panel.getBoundingClientRect().top, titleBottom: h2.getBoundingClientRect().bottom, panelW: panel.getBoundingClientRect().width, headerW: header.getBoundingClientRect().width };
    });
    expect(m.lines).toBeLessThanOrEqual(vp.titleLines);
    expect(m.panelTop).toBeGreaterThanOrEqual(m.titleBottom);
    expect(m.panelW).toBeGreaterThan(m.headerW * 0.95);
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `discrepancy-shell-help-${vp.width}.png`) });
    await page.locator('[data-testid="sdp-help"] > summary').click();

    // Toast: acknowledging shows feedback that is visible and does not touch the phone bottom nav.
    await root.getByRole('button', { name: /^(標記已確認|已確認)$/ }).locator('visible=true').first().click();
    const toast = page.locator('.dsc-toast');
    await expect(toast).toBeVisible();
    await expect(toast).toContainText('已標記為處理中');
    await expect(toast).toHaveCSS('opacity', '1');
    const box = await toast.boundingBox();
    expect(box.y).toBeGreaterThanOrEqual(0);
    // Nothing (topbar, bottom nav) is stacked above the toast: the element at its centre and sides is the toast.
    const covered = await page.evaluate(({ x, y, width: w, height: h }) => [[x + w / 2, y + h / 2], [x + 16, y + h / 2], [x + w - 16, y + h / 2]]
      .some(([px, py]) => !document.elementFromPoint(px, py)?.closest('.dsc-toast')), box);
    expect(covered).toBe(false);
    const nav = page.locator('.mobile-bottom-nav');
    if (await nav.isVisible()) {
      const nb = await nav.boundingBox();
      const overlap = box.x < nb.x + nb.width && box.x + box.width > nb.x && box.y < nb.y + nb.height && box.y + box.height > nb.y;
      expect(overlap).toBe(false);
    }
    const sw = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
    expect(sw[0]).toBeLessThanOrEqual(sw[1]);
    await page.screenshot({ path: path.join(outDir, `discrepancy-shell-toast-${vp.width}.png`) });
  });
}

// #4989 分校健康 inside the REAL app shell (mocked API): 16px phone gutter, title lines, 44px+ controls, th token size.
for (const vp of [{ width: 390, height: 844, titleLines: 2 }, { width: 1280, height: 900, titleLines: 1 }]) {
  test(`branch health in the app shell @${vp.width}`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const dim = (status, label) => ({ status, label, source: '測試來源', signals: [{ key: 'a', label: '測試訊號', value: '3 筆' }], period: 'current', next_step: '先看測試項目' });
    const dimensions = { students: dim('green', '穩定'), teaching: dim('yellow', '需注意'), parents: dim('unavailable', '待接資料'), teachers: dim('red', '緊急'), operations: dim('green', '穩定') };
    const data = [{ branch_id: 1, branch_name: '內湖分校', status: 'red', headline: '教師訊號需要優先查看。', dimensions }];
    await page.route('**/api/v1/**', async (route) => {
      const p = new URL(route.request().url()).pathname;
      if (route.request().method() !== 'GET') return route.fulfill({ json: { ok: true } });
      if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Admin', role: 'super_admin', campuses: [1], must_change_password: false, capabilities: [] } });
      if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
      if (p.includes('/admin/branch-health')) return route.fulfill({ json: { data, meta: { generated_at: '2026-09-15T10:00:00+08:00' } } });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=app&role=super_admin');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    // Reach the page like a person: phone 更多 sheet, desktop 系統管理 group.
    const entry = page.getByText('分校健康', { exact: true }).locator('visible=true');
    if (vp.width === 390) {
      await page.locator('.mobile-bottom-nav').getByText('更多').click();
      await page.getByPlaceholder(/搜尋學生、老師、課程或功能/).fill('分校健康');
    } else {
      await page.getByText('系統管理', { exact: true }).click();
    }
    await entry.first().click();
    const root = page.getByTestId('branch-health-board');
    await expect(root).toBeVisible();
    await expect(root.locator('.branch-health__table tbody tr, .branch-health__mobile-card').locator('visible=true').first()).toBeVisible();

    // The shell has no main landmark of its own: the page provides exactly one.
    await expect(page.locator('main, [role="main"]')).toHaveCount(1);
    const m = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="branch-health-board"]');
      const h2 = root.querySelector('h2');
      const lh = parseFloat(getComputedStyle(h2).lineHeight);
      const small = [...root.querySelectorAll('button')].filter((b) => b.getBoundingClientRect().width > 0 && b.getBoundingClientRect().height < 44).length;
      const th = root.querySelector('thead th');
      const first = root.querySelector('.branch-health__mobile-card, [data-slot="card"]');
      return {
        lines: Math.round(h2.getBoundingClientRect().height / lh), small, h1s: document.querySelectorAll('h1').length,
        thSize: th && th.getBoundingClientRect().width ? parseFloat(getComputedStyle(th).fontSize) : null,
        left: Math.round(first.getBoundingClientRect().left - root.parentElement.getBoundingClientRect().left),
        parentLeft: Math.round(root.parentElement.getBoundingClientRect().left),
        sw: [document.documentElement.scrollWidth, document.documentElement.clientWidth],
      };
    });
    expect(m.lines).toBeLessThanOrEqual(vp.titleLines);
    expect(m.small).toBe(0);
    expect(m.sw[0]).toBeLessThanOrEqual(m.sw[1]);
    if (vp.width === 390) {
      // Phone gutter: the first card's left edge sits 16px from the viewport (shell 10px + page 6px).
      const left = await root.locator('.branch-health__mobile-card').first().evaluate((el) => Math.round(el.getBoundingClientRect().left));
      expect(left).toBe(16);
    } else {
      expect(m.thSize).toBeGreaterThanOrEqual(15);
    }
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `branch-health-shell-${vp.width}.png`) });
  });
}

// #4989 科目管理 inside the REAL app shell (mocked API): 16px phone gutter, title lines, 44px+ controls, th token size,
// and both overlays (form dialog, delete confirm) inside the viewport, on top, and clear of the phone bottom nav.
for (const vp of [{ width: 375, height: 812 }, { width: 390, height: 844 }, { width: 402, height: 874 }, { width: 1280, height: 900 }]) {
  test(`subject settings in the app shell @${vp.width}`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const subjects = [{ id: 1, name: '測試共用科目', campus_id: null }, { id: 2, name: '測試分校科目', campus_id: 1 }];
    await page.route('**/api/v1/**', async (route) => {
      const p = new URL(route.request().url()).pathname;
      if (route.request().method() !== 'GET') return route.fulfill({ json: { ok: true } });
      if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
      if (p === '/api/v1/subjects') return route.fulfill({ json: subjects });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=app&app_page=subject-settings');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    const main = page.getByRole('main');
    await expect(main).toHaveCount(1);
    const root = main.getByTestId('subject-settings-page');
    await expect(root).toBeVisible();
    // The welcome overlay covers the page for a moment; a click retried under it would scroll the shell sideways.
    await expect(page.getByText('歡迎回來')).toBeHidden();
    const phone = vp.width < 768;
    const rows = root.locator(phone ? '.subject-mobile-card' : '.subject-table tbody tr');
    await expect(rows).toHaveCount(2);

    await expect(root.locator('main, [role="main"]')).toHaveCount(0);
    const m = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="subject-settings-page"]');
      const h2 = root.querySelector('h2');
      const lh = parseFloat(getComputedStyle(h2).lineHeight);
      const small = [...root.querySelectorAll('button')].filter((b) => b.getBoundingClientRect().width > 0 && b.getBoundingClientRect().height < 44).length;
      const th = root.querySelector('thead th');
      return {
        lines: Math.round(h2.getBoundingClientRect().height / lh), small, h1s: root.querySelectorAll('h1').length, h2s: root.querySelectorAll('h2').length,
        thSize: th && th.getBoundingClientRect().width ? parseFloat(getComputedStyle(th).fontSize) : null,
        thTransform: th ? getComputedStyle(th).textTransform : null,
        sw: [document.documentElement.scrollWidth, document.documentElement.clientWidth],
      };
    });
    expect(m.lines).toBe(1);
    expect(m.small).toBe(0);
    expect([m.h1s, m.h2s]).toEqual([0, 1]);
    expect(m.sw[0]).toBeLessThanOrEqual(m.sw[1]);
    if (phone) {
      // The card starts at the 16px gutter; its rows start inside the card border.
      const gutter = await root.locator('[data-slot="section-card"]').evaluate((el) => {
        const main = document.querySelector('.main-content');
        return Math.round(el.getBoundingClientRect().left - main.getBoundingClientRect().left + main.scrollLeft);
      });
      expect(gutter).toBe(16);
    } else {
      expect(m.thSize).toBeGreaterThanOrEqual(15);
      expect(m.thTransform).toBe('none');
    }
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `subject-settings-shell-${vp.width}.png`) });

    const assertReachable = async (dialog) => {
      const nav = page.locator('.mobile-bottom-nav');
      const nb = (await nav.isVisible()) ? await nav.boundingBox() : null;
      for (const button of await dialog.getByRole('button').all()) {
        const box = await button.boundingBox();
        expect(box.y).toBeGreaterThanOrEqual(0);
        expect(box.y + box.height).toBeLessThanOrEqual(vp.height);
        // Nothing (bottom nav, topbar) is stacked above the button's centre.
        const onTop = await button.evaluate((el) => {
          const r = el.getBoundingClientRect();
          return el.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
        });
        expect(onTop).toBe(true);
        if (nb) {
          const overlap = box.x < nb.x + nb.width && box.x + box.width > nb.x && box.y < nb.y + nb.height && box.y + box.height > nb.y;
          expect(overlap).toBe(false);
        }
      }
    };
    await root.getByRole('button', { name: '新增科目', exact: true }).click();
    const form = page.getByRole('dialog', { name: '新增科目', exact: true });
    await expect(form).toBeVisible();
    await expect(form.getByLabel('科目名稱')).toBeFocused();
    await assertReachable(form);
    await page.screenshot({ path: path.join(outDir, `subject-settings-shell-form-${vp.width}.png`) });
    await page.keyboard.press('Escape');
    await expect(form).toBeHidden();

    await rows.nth(1).getByRole('button', { name: '刪除', exact: true }).click();
    const confirm = page.getByRole('alertdialog', { name: '確認刪除', exact: true });
    await expect(confirm).toBeVisible();
    await expect(confirm).toContainText('確定要刪除科目「測試分校科目」嗎？若有課程使用此科目則無法刪除。');
    await assertReachable(confirm);
    await page.screenshot({ path: path.join(outDir, `subject-settings-shell-confirm-${vp.width}.png`) });
    await confirm.getByRole('button', { name: '取消', exact: true }).click();
    await expect(confirm).toBeHidden();
    // Opening and closing the overlays leaves the shell where it was.
    expect(await page.evaluate(() => document.querySelector('.main-content').scrollLeft)).toBe(0);
  });
}

// #4989 教室管理 inside the REAL app shell (mocked API): 16px phone gutter, title lines, 44px+ controls, th token size,
// both guide anchors, and both overlays (form dialog, delete confirm) inside the viewport, on top, and clear of the phone bottom nav.
for (const vp of [{ width: 375, height: 812 }, { width: 390, height: 844 }, { width: 402, height: 874 }, { width: 1280, height: 900 }]) {
  test(`classroom management in the app shell @${vp.width}`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const rooms = [{ id: 1, name: '測試教室甲', capacity: 12, memo: '靠窗', is_active: true }, { id: 2, name: '測試教室乙', capacity: 24, memo: '', is_active: false }];
    const writes = [];
    await page.route('**/api/v1/**', async (route) => {
      const p = new URL(route.request().url()).pathname;
      if (route.request().method() !== 'GET') {
        writes.push(`${route.request().method()} ${p}`);
        return route.fulfill({ json: { ok: true } });
      }
      if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
      if (p === '/api/v1/rooms') return route.fulfill({ json: rooms });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=app&app_page=classroom');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    const main = page.getByRole('main');
    await expect(main).toHaveCount(1);
    const root = main.getByTestId('classroom-page');
    await expect(root).toBeVisible();
    // The welcome overlay covers the page for a moment; a click retried under it would scroll the shell sideways.
    await expect(page.getByText('歡迎回來')).toBeHidden();
    const phone = vp.width < 768;
    const rows = root.locator(phone ? '.room-mobile-card' : '.room-table tbody tr');
    await expect(rows).toHaveCount(2);

    await expect(root.locator('main, [role="main"]')).toHaveCount(0);
    await expect(root.locator('[data-guide="classroom-header"]')).toBeVisible();
    const guideList = root.locator('[data-guide="classroom-table"]');
    await expect(guideList).toHaveCount(1);
    await expect(guideList).toBeVisible();
    await expect(guideList.locator(phone ? '.room-mobile-list' : '.room-table')).toBeVisible();
    const m = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="classroom-page"]');
      const h2 = root.querySelector('h2');
      const lh = parseFloat(getComputedStyle(h2).lineHeight);
      const small = [...root.querySelectorAll('button')].filter((b) => b.getBoundingClientRect().width > 0 && b.getBoundingClientRect().height < 44).length;
      const th = root.querySelector('thead th');
      return {
        lines: Math.round(h2.getBoundingClientRect().height / lh), small, h1s: root.querySelectorAll('h1').length, h2s: root.querySelectorAll('h2').length,
        thSize: th && th.getBoundingClientRect().width ? parseFloat(getComputedStyle(th).fontSize) : null,
        thTransform: th ? getComputedStyle(th).textTransform : null,
        sw: [document.documentElement.scrollWidth, document.documentElement.clientWidth],
      };
    });
    expect(m.lines).toBe(1);
    expect(m.small).toBe(0);
    expect([m.h1s, m.h2s]).toEqual([0, 1]);
    expect(m.sw[0]).toBeLessThanOrEqual(m.sw[1]);
    if (phone) {
      // The card starts at the 16px gutter; its rows start inside the card border.
      const gutter = await root.locator('[data-slot="section-card"]').evaluate((el) => {
        const main = document.querySelector('.main-content');
        return Math.round(el.getBoundingClientRect().left - main.getBoundingClientRect().left + main.scrollLeft);
      });
      expect(gutter).toBe(16);
    } else {
      expect(m.thSize).toBeGreaterThanOrEqual(15);
      expect(m.thTransform).toBe('none');
      // The table fits its card: no sideways scroll inside it at 1280.
      const fit = await guideList.locator('[data-slot="table-container"]').evaluate((el) => [el.scrollWidth, el.clientWidth]);
      expect(fit[0]).toBeLessThanOrEqual(fit[1]);
    }
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `classroom-shell-${vp.width}.png`) });

    const assertReachable = async (dialog) => {
      const nav = page.locator('.mobile-bottom-nav');
      const nb = (await nav.isVisible()) ? await nav.boundingBox() : null;
      for (const button of await dialog.getByRole('button').all()) {
        const box = await button.boundingBox();
        expect(box.y).toBeGreaterThanOrEqual(0);
        expect(box.y + box.height).toBeLessThanOrEqual(vp.height);
        // Nothing (bottom nav, topbar) is stacked above the button's centre.
        const onTop = await button.evaluate((el) => {
          const r = el.getBoundingClientRect();
          return el.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
        });
        expect(onTop).toBe(true);
        if (nb) {
          const overlap = box.x < nb.x + nb.width && box.x + box.width > nb.x && box.y < nb.y + nb.height && box.y + box.height > nb.y;
          expect(overlap).toBe(false);
        }
      }
    };
    await root.getByRole('button', { name: '新增教室', exact: true }).click();
    const form = page.getByRole('dialog', { name: '新增教室', exact: true });
    await expect(form).toBeVisible();
    await expect(form.getByLabel('教室名稱')).toBeFocused();
    await assertReachable(form);
    // A name of spaces only is refused next to the field, with both errors still clear of the bottom nav.
    await form.getByLabel('教室名稱').fill('   ');
    await form.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(form.getByRole('alert')).toHaveText('請輸入教室名稱');
    await expect(form.getByLabel('教室名稱')).toBeFocused();
    await assertReachable(form);
    expect(writes).toEqual([]);
    await page.screenshot({ path: path.join(outDir, `classroom-shell-form-${vp.width}.png`) });
    await page.keyboard.press('Escape');
    await expect(form).toBeHidden();

    // The shell's floating feedback button can sit over the last card; the page leaves room to scroll the row clear of it.
    const del = rows.nth(1).getByRole('button', { name: '刪除教室：測試教室乙', exact: true });
    await del.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    await del.click();
    const confirm = page.getByRole('alertdialog', { name: '確認刪除', exact: true });
    await expect(confirm).toBeVisible();
    await expect(confirm).toContainText('確定要刪除教室「測試教室乙」嗎？此操作無法復原。');
    await assertReachable(confirm);
    await page.screenshot({ path: path.join(outDir, `classroom-shell-confirm-${vp.width}.png`) });
    await confirm.getByRole('button', { name: '取消', exact: true }).click();
    await expect(confirm).toBeHidden();
    expect(writes).toEqual([]);
    // Opening and closing the overlays leaves the shell where it was.
    const content = page.locator('.main-content').filter({ has: root });
    expect(await content.evaluate((element) => element.scrollLeft)).toBe(0);
  });
}

// #4989 衝突審查 inside the REAL app shell (mocked API, fake data): 16px phone gutter, title lines, 44px+ controls,
// th token size, the confirm inside the viewport, on top, and clear of the phone bottom nav, and a refusal reason shown in view.
for (const vp of [{ width: 375, height: 812 }, { width: 390, height: 844 }, { width: 402, height: 874 }, { width: 1280, height: 900 }]) {
  test(`binding conflict review in the app shell @${vp.width}`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const side = (id, masked) => ({ id, campus_id: 1, campus_name: '內湖分校', line_user_id_masked: masked, bound_at: '2026-10-01T12:00:00+08:00' });
    const conflicts = [
      { id: 7, student_id: 7, student_name: '測試學生甲', campus_count: 1, bindings: [side(11, 'U1111111…aaaa'), side(12, 'U2222222…bbbb')] },
      { id: 8, student_id: 8, student_name: '測試學生乙', campus_count: 1, bindings: [side(21, 'U3333333…cccc'), side(22, 'U4444444…dddd')] },
    ];
    const writes = [];
    const reads = [];
    await page.route('**/api/v1/**', async (route) => {
      const url = new URL(route.request().url());
      const p = url.pathname;
      if (route.request().method() !== 'GET') {
        writes.push(`${route.request().method()} ${p} ${route.request().postData()}`);
        return route.fulfill({ status: 422, json: { message: '測試：此衝突已由他人處理' } });
      }
      if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
      if (p === '/api/v1/bindings/conflicts') { reads.push(url.search); return route.fulfill({ json: { conflicts } }); }
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=app&app_page=binding-conflicts');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    const root = page.getByTestId('binding-conflicts-page');
    await expect(root).toBeVisible();
    // The welcome overlay covers the page for a moment; a click retried under it would scroll the shell sideways.
    await expect(page.getByText('歡迎回來')).toBeHidden();
    const phone = vp.width <= 720;
    const rows = root.locator(phone ? '.bcrp-mobile-card' : '.bcrp-table tbody tr');
    await expect(rows).toHaveCount(2);
    // A director reads only the own campus, and the filter is locked on it.
    expect(reads.length).toBeGreaterThanOrEqual(1);
    expect([...new Set(reads)]).toEqual(['?campus_id=1']);
    await expect(root.getByRole('combobox', { name: '分校', exact: true })).toBeDisabled();

    await expect(page.getByRole('main')).toHaveCount(1);
    await expect(page.getByRole('main').getByTestId('binding-conflicts-page')).toBeVisible();
    const m = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="binding-conflicts-page"]');
      const h2 = root.querySelector('h2');
      const lh = parseFloat(getComputedStyle(h2).lineHeight);
      const small = [...root.querySelectorAll('button, select')].filter((b) => b.getBoundingClientRect().width > 0 && b.getBoundingClientRect().height < 44).length;
      const th = root.querySelector('thead th');
      return {
        lines: Math.round(h2.getBoundingClientRect().height / lh), small, h1s: root.querySelectorAll('h1').length, h2s: root.querySelectorAll('h2').length,
        thSize: th && th.getBoundingClientRect().width ? parseFloat(getComputedStyle(th).fontSize) : null,
        thTransform: th ? getComputedStyle(th).textTransform : null,
        sw: [document.documentElement.scrollWidth, document.documentElement.clientWidth],
      };
    });
    expect(m.lines).toBe(1);
    expect(m.small).toBe(0);
    expect([m.h1s, m.h2s]).toEqual([0, 1]);
    expect(m.sw[0]).toBeLessThanOrEqual(m.sw[1]);
    if (phone) {
      // Phone gutter: shell 10px + page 6px = 16px, in the scroll container's own coordinates (#5189).
      const gutter = await rows.first().evaluate((el) => {
        const main = document.querySelector('.main-content');
        return Math.round(el.getBoundingClientRect().left - main.getBoundingClientRect().left + main.scrollLeft);
      });
      expect(gutter).toBe(16);
    } else {
      expect(m.thSize).toBeGreaterThanOrEqual(15);
      expect(m.thTransform).toBe('none');
      // The table fits its card: no sideways scroll inside it at 1280.
      const fit = await root.locator('.bcrp-table').evaluate((el) => [el.scrollWidth, el.clientWidth]);
      expect(fit[0]).toBeLessThanOrEqual(fit[1]);
    }
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `binding-conflicts-shell-${vp.width}.png`) });

    const assertReachable = async (dialog) => {
      const nav = page.locator('.mobile-bottom-nav');
      const nb = (await nav.isVisible()) ? await nav.boundingBox() : null;
      for (const button of await dialog.getByRole('button').all()) {
        const box = await button.boundingBox();
        expect(box.y).toBeGreaterThanOrEqual(0);
        expect(box.y + box.height).toBeLessThanOrEqual(vp.height);
        // Nothing (bottom nav, topbar) is stacked above the button's centre.
        const onTop = await button.evaluate((el) => {
          const r = el.getBoundingClientRect();
          return el.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
        });
        expect(onTop).toBe(true);
        if (nb) {
          const overlap = box.x < nb.x + nb.width && box.x + box.width > nb.x && box.y < nb.y + nb.height && box.y + box.height > nb.y;
          expect(overlap).toBe(false);
        }
      }
    };
    // The shell's floating feedback button can sit over the last card; the page leaves room to scroll the row clear of it.
    const accountLabel = '解除此綁定：測試學生乙 U4444444…dddd';
    const remove = rows.nth(1).getByRole('button', {
      name: phone ? `${accountLabel}，內湖分校` : accountLabel, exact: true,
    });
    await remove.evaluate((el) => el.scrollIntoView({ block: 'center' }));
    await remove.click();
    const confirm = page.getByRole('alertdialog', { name: '解除此綁定', exact: true });
    await expect(confirm).toBeVisible();
    await expect(confirm).toContainText('學生 測試學生乙 綁定了 2 個 LINE 帳號。確認解除 U4444444…dddd 的綁定嗎？');
    await expect(confirm.getByRole('button', { name: '取消', exact: true })).toBeFocused();
    await assertReachable(confirm);
    await page.screenshot({ path: path.join(outDir, `binding-conflicts-shell-confirm-${vp.width}.png`) });
    // A refused request: one POST with the director's action; the dialog closes and the reason is an alert on that student, in view.
    await confirm.getByRole('button', { name: '確認解除', exact: true }).click();
    await expect(confirm).toBeHidden();
    const reason = rows.nth(1).getByRole('alert');
    await expect(reason).toHaveText('測試：此衝突已由他人處理');
    await expect(reason).toBeInViewport();
    await expect(rows.first().getByRole('alert')).toHaveCount(0);
    expect(writes).toEqual(['POST /api/v1/bindings/conflicts/8/resolve {"action":"delete","binding_id":22}']);
    await page.screenshot({ path: path.join(outDir, `binding-conflicts-shell-resolve-error-${vp.width}.png`) });
    // Opening the confirm again takes the reason away; 取消 sends nothing.
    await remove.click();
    await expect(reason).toHaveCount(0);
    await confirm.getByRole('button', { name: '取消', exact: true }).click();
    await expect(confirm).toBeHidden();
    expect(writes).toHaveLength(1);
    // Opening and closing the overlay leaves the shell where it was.
    expect(await page.evaluate(() => document.querySelector('.main-content').scrollLeft)).toBe(0);
  });
}

// #4989 綁定健康度 inside the REAL app shell (mocked API, fake data): 16px phone gutter, one title line, 44px+ controls,
// no sideways scroll, the director's own campus only, and nothing but reads.
for (const vp of [{ width: 375, height: 812 }, { width: 390, height: 844 }, { width: 402, height: 874 }, { width: 1280, height: 900 }]) {
  test(`binding health in the app shell @${vp.width}`, async ({ page }) => {
    await page.setViewportSize({ width: vp.width, height: vp.height });
    const metrics = {
      overall: { bound_count: 82, student_total: 100 },
      weekly_summary: { bound: 7, unbound: 2, net: 5 },
      by_campus: [{ campus_id: 1, campus_name: '內湖分校', rate: 0.82, bound_count: 82, student_total: 100 }],
      trend: { day: [{ date: '2026-09-01', bound: 72 }, { date: '2026-09-02', bound: 78 }, { date: '2026-09-03', bound: 82 }], week: [{ week: '2026-W35', bound: 70 }, { week: '2026-W36', bound: 82 }] },
      unbound_active: [
        { student_id: 11, student_name: '測試學生甲', campus_id: 1, campus_name: '內湖分校' },
        { student_id: 12, student_name: '測試學生乙', campus_id: 1, campus_name: '內湖分校' },
      ],
      anomalies: [{ id: 101, type: '重複綁定', severity: 'warning', campus_id: 1, campus_name: '內湖分校', student_name: '測試學生丙', occurred_at: '2026-09-09T09:30:00' }],
    };
    const writes = [];
    const reads = [];
    let fail = false;
    await page.route('**/api/v1/**', async (route) => {
      const url = new URL(route.request().url());
      const p = url.pathname;
      if (route.request().method() !== 'GET') {
        writes.push(`${route.request().method()} ${p}`);
        return route.fulfill({ status: 422, json: { message: 'unexpected write' } });
      }
      if (p.endsWith('/me')) return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      if (p.endsWith('/branches') || p.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (p.includes('/notifications')) return route.fulfill({ json: { data: [], unread_count: 0 } });
      if (p === '/api/v1/bindings/metrics') {
        reads.push(url.search);
        return fail ? route.fulfill({ status: 503, json: { message: '測試：綁定健康資料暫時無法載入' } }) : route.fulfill({ json: metrics });
      }
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=app&app_page=binding-health');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    const root = page.getByTestId('binding-health-page');
    await expect(root).toBeVisible();
    // The welcome overlay covers the page for a moment; a click retried under it would scroll the shell sideways.
    await expect(page.getByText('歡迎回來')).toBeHidden();
    await expect(root.locator('.bhd-metric')).toHaveCount(4);
    // A director reads only the own campus.
    expect(reads.length).toBeGreaterThanOrEqual(1);
    expect([...new Set(reads)]).toEqual(['?campus_id=1']);

    await expect(page.getByRole('main')).toHaveCount(1);
    await expect(page.getByRole('main').getByTestId('binding-health-page')).toBeVisible();
    const m = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="binding-health-page"]');
      const h2 = root.querySelector('h2');
      const lh = parseFloat(getComputedStyle(h2).lineHeight);
      const small = [...root.querySelectorAll('button, select')].filter((b) => b.getBoundingClientRect().width > 0 && b.getBoundingClientRect().height < 44).length;
      return {
        lines: Math.round(h2.getBoundingClientRect().height / lh), small, h1s: root.querySelectorAll('h1').length, h2s: root.querySelectorAll('h2').length,
        sw: [document.documentElement.scrollWidth, document.documentElement.clientWidth],
        columns: [...root.querySelectorAll('.bhd-grid')].map((g) => getComputedStyle(g).gridTemplateColumns.split(' ').length),
      };
    });
    expect(m.lines).toBe(1);
    expect(m.small).toBe(0);
    expect([m.h1s, m.h2s]).toEqual([0, 1]);
    expect(m.sw[0]).toBeLessThanOrEqual(m.sw[1]);
    const phone = vp.width <= 768;
    expect(m.columns).toEqual(phone ? [1, 1] : [2, 2]);
    if (phone) {
      // Phone gutter: shell 10px + page 6px = 16px, in the scroll container's own coordinates (#5189).
      const gutter = await root.locator('.bhd-metric').first().evaluate((el) => {
        const main = document.querySelector('.main-content');
        return Math.round(el.getBoundingClientRect().left - main.getBoundingClientRect().left + main.scrollLeft);
      });
      expect(gutter).toBe(16);
    }
    fs.mkdirSync(outDir, { recursive: true });
    await page.screenshot({ path: path.join(outDir, `binding-health-shell-${vp.width}.png`) });

    // 週 is a pressed toggle; the chart stays in its card.
    await root.getByRole('button', { name: '週', exact: true }).click();
    await expect(root.getByRole('button', { name: '週', exact: true })).toHaveAttribute('aria-pressed', 'true');
    const chart = await root.locator('.bhd-line').boundingBox();
    expect(chart.x).toBeGreaterThanOrEqual(0);
    expect(chart.x + chart.width).toBeLessThanOrEqual(vp.width);

    // A failed reload is announced, in view, and 重試 brings the numbers back.
    fail = true;
    await root.getByRole('button', { name: '重新整理', exact: true }).click();
    const alert = root.getByRole('alert');
    await expect(alert).toContainText('無法載入綁定健康度');
    await expect(alert).toContainText('測試：綁定健康資料暫時無法載入');
    await expect(alert).toBeInViewport();
    await page.screenshot({ path: path.join(outDir, `binding-health-shell-error-${vp.width}.png`) });
    fail = false;
    await alert.getByRole('button', { name: '重試', exact: true }).focus();
    await page.keyboard.press('Enter');
    await expect(root.locator('.bhd-metric')).toHaveCount(4);
    await expect(root.getByRole('alert')).toHaveCount(0);
    // 重試 left the screen with the alert; keyboard focus is on 重新整理, not dropped.
    await expect(root.getByRole('button', { name: '重新整理', exact: true })).toBeFocused();
    expect([...new Set(reads)]).toEqual(['?campus_id=1']);
    expect(writes).toEqual([]);
    expect(await page.evaluate(() => document.querySelector('.main-content').scrollLeft)).toBe(0);
  });
}

test.describe('own salary after switching months twice', () => {
  for (const late of ['unsettled', 'PIN protected', 'unavailable', 'invalid JSON', 'success after lock', 'success after outage']) {
    test(`keeps the latest result when the first reply is ${late}`, async ({ page }) => {
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      await installApiMocks(page, 'normal', 'my-pay');
      await page.route('**/api/v1/me/week-hours', route => route.fulfill({ json: { hours: 6.5, lessons: 4 } }));
      const amount = (salary, locked = true) => ({ salary, locked, hours: 8, lessons: 1, sessions: [], rules: [] });
      let first;
      await page.route('**/api/v1/me/month-pay?*', route => {
        if (!first) {
          first = route;
          return;
        }
        const month = new URL(route.request().url()).searchParams.get('month');
        if (month === '2026-08') return route.fulfill({ json: amount(1800) });
        if (late === 'success after lock') return route.fulfill({ status: 423, json: {} });
        if (late === 'success after outage') return route.fulfill({ status: 503, json: {} });
        return route.fulfill({ json: amount(6400) });
      });
      await page.goto('/pilot-mount.html?page=my-pay&mode=normal&role=teacher');
      await expect.poll(() => Boolean(first)).toBe(true);
      const body = page.locator('body');
      await page.getByRole('button', { name: '上個月' }).click();
      await expect(body).toContainText('1,800');
      await page.getByRole('button', { name: '下個月' }).click();
      const expected = late === 'success after lock' ? '要先輸入 PIN'
        : late === 'success after outage' ? '薪水暫時讀不到' : '6,400';
      await expect(body).toContainText(expected);

      const finished = page.waitForEvent('requestfinished', req => req === first.request());
      if (late === 'unsettled' || late.startsWith('success')) await first.fulfill({ json: amount(5100, false) });
      else if (late === 'PIN protected') await first.fulfill({ status: 423, json: {} });
      else if (late === 'unavailable') await first.fulfill({ status: 503, json: {} });
      else await first.fulfill({ contentType: 'application/json', body: '{' });
      await finished;
      await page.waitForLoadState('networkidle');
      await expect(body).toContainText(expected, { timeout: 2000 });
      if (expected === '6,400') await expect(body).toContainText('主任已結算');
      else await expect(body).not.toContainText('NT$');
      await expect(body).not.toContainText('5,100');
    });
  }
});
