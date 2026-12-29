// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

import { LEGACY_FLAG_UNVERIFIED_HELP, REPORT_STATUS_LABELS, REVIEW_REQUIRED_LABEL, REVIEW_REQUIRED_SHORT_LABEL, TUITION_STATUS_CONFIG } from '../src/lib/courseMoneyState.js';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { expectCoursePaymentEntryOpensLedgerInPlace, recordCourseLists } from './fixtures/coursePaymentEntry.js';

for (const [width, height] of [[390, 844], [402, 874]]) {
  for (const size of ['standard', 'medium', 'large']) {
    test(`in-app642: edit a renewal time in portrait @${width} ${size}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(size => {
        localStorage.setItem('alltrue_text_size', size);
        Object.defineProperty(navigator, 'standalone', { value: true });
      }, size);
      const { target } = await installCourseLinkMocks(page);
      Object.assign(target, { Rate: 1000, rate_unit: 'session', SessionCount: 8, UsedSessions: 7, RemainingSessions: 1,
        sessions_purchased: 8, sessions_used: 7, day_time_slots: [{ day: 2, start_time: '17:00', duration_hours: 0.8, duration_minutes: 45 }] });
      const writes = [];
      let releaseConflict;
      const firstResponse = new Promise(resolve => { releaseConflict = resolve; });
      const period = { created_sessions: 8, first_session_date: '2027-01-05', last_session_date: '2027-02-23' };
      const teacher_id = Number(target.teacher_id || target.TeacherID || 0);
      await page.route('**/student-classes/7101/renewal-preview', route => route.fulfill({ json: {
        mode: 'purchase_batch', severity: 'ok', preview_id: 'p-7101', state_hash: 's-7101', source_course: { id: 7101 },
        schedule: { ...period, day_time_slots: route.request().postDataJSON().day_time_slots },
        proposed_course: { sessions: 8, teacher_id, charge: 8000 }, billing: { amount_due: 8000 },
      } }));
      await page.route('**/student-classes/7101/renewal-confirm', async route => {
        const { payload, preview_id, state_hash } = route.request().postDataJSON();
        expect([preview_id, state_hash]).toEqual(['p-7101', 's-7101']);
        writes.push(payload);
        if (writes.length === 1) {
          await firstResponse;
          return route.fulfill({ status: 409, json: { message: '老師在這個時段已有其他課程' } });
        }
        return route.fulfill({ status: 201, json: { preview_id, mode: 'purchase_batch', receipt_id: 'receipt',
          new_course: { ...period, id: 7102, session_count: 8, charge: 8000, paid: 0, teacher_id } } });
      });
      await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const group = page.locator('.student-group-card').filter({ hasText: target.student_name });
      const toggle = group.locator('.student-group-toggle');
      if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
      const primary = group.getByTestId('course-row-primary');
      await expect(primary).toBeVisible();
      if ((await primary.textContent()).trim() === '續課') await primary.click();
      else {
        await group.getByRole('button', { name: /更多課程操作/ }).click();
        await page.getByRole('menuitem', { name: /^續課/ }).click();
      }
      const dialog = page.getByRole('dialog', { name: '續課' });
      await expect(dialog.getByLabel('續課堂數')).toHaveValue('8');
      await expect(dialog.getByLabel('新批次開始日期')).toBeVisible();
      const time = dialog.getByLabel('開始時間', { exact: true });
      const bodyPixels = { standard: 17, medium: 18, large: 19 }[size];
      for (const control of [time, dialog.getByLabel('新批次老師'), dialog.getByRole('combobox', { name: '星期', exact: true }), dialog.getByLabel('課長（分鐘）'), dialog.locator('legend')]) {
        await expect(control).toHaveCSS('font-size', bodyPixels + 'px');
      }
      await expect(dialog.locator('label[for="purchase-sheet-start"]')).toHaveCSS('font-size', (bodyPixels - 2) + 'px');
      await expect(time).toHaveValue('17:00');
      await time.fill('15:30');
      await expect(dialog.getByLabel('課長（分鐘）')).toHaveValue('45');
      await expect(dialog.getByRole('button', { name: '還原原課程時段' })).toBeVisible();
      expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await dialog.getByRole('button', { name: '新增時段' }).click();
      const remove = dialog.getByRole('button', { name: '移除第 2 個時段' });
      await expect(remove).toBeVisible();
      const undersized = await dialog.locator('button:visible, input:visible, select:visible').evaluateAll(controls =>
        controls.filter(control => {
          const { width, height } = control.getBoundingClientRect();
          return width < 44 || height < 44;
        }).map(control => control.getAttribute('aria-label') || control.textContent.trim() || control.type));
      expect(undersized).toEqual([]);
      const confirm = dialog.getByRole('button', { name: '確認續課' });
      const error = dialog.getByRole('alert');
      await confirm.click();
      await expect(error).toContainText('請選擇每個時段');
      await expect(error).toBeFocused();
      expect(writes).toHaveLength(0);
      await remove.click();
      await expect(error).toHaveCount(0);
      await dialog.getByRole('button', { name: '還原原課程時段' }).click();
      await expect(time).toHaveValue('17:00');
      await time.fill('15:30');
      if (width === 390 && size === 'large') {
        const accessibility = await new AxeBuilder({ page }).include('.purchase-sessions-panel').analyze();
        expect(accessibility.violations).toEqual([]);
      }
      await confirm.click();
      await page.getByTestId('confirm-dialog-confirm').click();
      await expect.poll(() => writes.length).toBe(1);
      for (const label of ['續課堂數', '新批次開始日期', '新批次單堂費用', '開始時間', '課長（分鐘）']) {
        await expect(dialog.getByLabel(label, { exact: true })).toBeDisabled();
      }
      releaseConflict();
      await expect(error.getByText('老師在這個時段已有其他課程', { exact: true })).toHaveCSS('font-size', bodyPixels + 'px');
      await expect(error).toBeFocused();
      await expect(error).toBeInViewport();
      await expect(time).toHaveValue('15:30');
      await time.fill('16:15');
      await expect(error).toHaveCount(0);
      await confirm.click();
      await page.getByTestId('confirm-dialog-confirm').click();
      await expect(dialog).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
      expect(writes).toHaveLength(2);
      expect(writes[1].day_time_slots).toEqual([{ day: 2, start_time: '16:15', duration_minutes: 45 }]);
      expect(writes[0].day_time_slots).toEqual([{ day: 2, start_time: '15:30', duration_minutes: 45 }]);
    });
  }
}

test('617 paginates by student and keeps the student’s matching courses together', async ({ page }) => {
  const { writes } = await installCourseLinkMocks(page);
  const firstPage = Array.from({ length: 50 }, (_, i) => course(8000 + i, 9000 + i, `測試學生${i}`, 'unpaid'));
  firstPage.push({ ...firstPage[0], id: 7000, subject: '英文' });
  const amended = { ...firstPage[0], status: 'inactive', is_active_course: false,
    closed_reason: 'contract_amended', UsedSessions: 8, RemainingSessions: 0 };
  firstPage.push({ ...amended, id: 7001, subject: '國文', payment_status: 'paid', history_reason: 'contract_amended' });
  firstPage.push({ ...amended, id: 7002, subject: '自然' });
  const revertPreviews = [];
  await page.route('**/api/v1/student-classes/7001/contract-amendment/revert/preview', route => {
    revertPreviews.push(route.request().method());
    return route.fulfill({ json: { student_class_id: 7001, current_session_count: 8, restored_session_count: 10,
      current_remaining_sessions: 0, restored_remaining_sessions: 2, restorable_sessions_count: 2,
      restorable_schedules_count: 0, unscheduled_remaining_sessions: 0, financial_mutation: 'none' } });
  });
  const seen = [];
  await page.route('**/api/v1/student-classes?**', route => {
    const params = new URL(route.request().url()).searchParams;
    const number = Number(params.get('page'));
    seen.push([number, params.get('page_by')]);
    return route.fulfill({ json: { data: number === 1 ? firstPage : [course(6000, 9100, '末頁學生', 'unpaid')],
      page_by: 'student', total: 51, current_page: number, last_page: 2, per_page: 50 } });
  });
  await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
  const group = page.locator('.student-group-card').filter({ has: page.getByText('測試學生0', { exact: true }) });
  await expect(group).toContainText('2 筆進行中');
  await expect(group.locator('[data-contract-id="7002"]')).toBeVisible();
  await group.getByRole('button', { name: /歷史課程 1 筆/ }).click();
  const historyCourse = group.locator('.history-course-card[data-contract-id="7001"]');
  await historyCourse.getByRole('button', { name: /更多/ }).click();
  await historyCourse.getByRole('menuitem', { name: '撤銷調整' }).click();
  const revert = page.getByRole('dialog', { name: '撤銷調整' });
  await expect(revert.getByRole('status')).toContainText('剩餘堂數 0 → 2');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
  const confirmRevert = revert.getByRole('button', { name: '確認撤銷調整' });
  await expect(confirmRevert).toBeDisabled();
  await revert.getByLabel('撤銷原因（必填）').fill('測試取消');
  await expect(confirmRevert).toBeEnabled();
  await revert.getByRole('button', { name: '取消', exact: true }).click();
  await expect(revert).toBeHidden();
  expect(revertPreviews).toEqual(['POST']);
  await historyCourse.getByRole('button', { name: /更多/ }).click();
  await historyCourse.getByRole('menuitem', { name: '恢復課程' }).click();
  const restore = page.getByRole('dialog', { name: '恢復課程？' });
  await expect(restore).toBeVisible();
  await expect(restore.getByRole('button', { name: '恢復課程', exact: true })).toBeEnabled();
  await restore.getByRole('button', { name: '取消', exact: true }).click();
  await expect(restore).toBeHidden();
  await expect(historyCourse).toBeVisible();
  expect(writes).toEqual([]);
  await expect(page.locator('.pagination-info')).toContainText('第 1–50 位學生，共 51 位學生');
  await page.getByRole('button', { name: /下一頁/ }).click();
  await expect(page.locator('.student-group-card')).toHaveCount(1);
  await expect(page.locator('.student-group-card')).toContainText('末頁學生');
  await expect(page.locator('.pagination-info')).toContainText('第 51–51 位學生，共 51 位學生');
  expect(seen).toContainEqual([1, 'student']);
  expect(seen).toContainEqual([2, 'student']);
});

for (const [width, height] of [[390, 844], [402, 874]]) {
  test(`course edit hands focus to billing correction in portrait @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    const { target, writes } = await installCourseLinkMocks(page);
    Object.assign(target, { data_source: 'laravel', payment_status: 'unpaid', paid_amount: 0, has_valid_payment: false });
    await page.route('**/api/v1/student-classes/7101/editability', (route) => route.fulfill({ json: {
      reasons: [{ code: 'unpaid', message: '堂數需要透過帳務更正', next_step: 'billing_correction' }],
      locked_fields: ['sessions_purchased'],
    } }));
    await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
    const group = page.locator('.student-group-card').filter({ hasText: target.student_name });
    const toggle = group.locator('.student-group-toggle');
    if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
    const trigger = group.locator('.action-menu-trigger');
    await trigger.click();
    await page.getByRole('menuitem', { name: '編輯', exact: true }).click();
    await trigger.evaluate((element) => {
      const focus = element.focus.bind(element);
      element.focus = (...args) => {
        element.setAttribute('data-focus-requested', 'true');
        focus(...args);
      };
    });

    const editor = page.getByTestId('course-edit-dialog');
    await editor.getByRole('button', { name: '更正未付款堂數' }).click();
    const correction = page.getByTestId('billing-correction-dialog');
    await expect(correction).toBeVisible();
    await expect(editor).toHaveCount(0);
    await expect.poll(() => correction.evaluate((element) => element.contains(document.activeElement))).toBe(true);
    await expect(trigger).not.toHaveAttribute('data-focus-requested', 'true');
    expect(writes).toEqual([]);
  });
}

for (const width of [375, 1280]) {
  test(`in-app577: different receipt amount needs acknowledgement and edits reset it @${width}`, async ({ page }, info) => {
    const writes = [], errors = [];
    page.setDefaultTimeout(15_000);
    await page.setViewportSize({ width, height: 950 });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname) ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', route => {
      if (route.request().method() !== 'GET') writes.push(route.request().postDataJSON());
      return route.fulfill({ json: { data: [] } });
    });
    await page.route('**/api/v1/students**', route => route.fulfill({ json: [{ id: 55, name: '合成收款學生', status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', route => route.fulfill({ json: [{ id: 1, student_id: 55, student_name: '合成收款學生', subject: '英文',
      schedule_mode: 'count', payment_status: 'unpaid', payable_status: 'invoiced', payable_invoice_id: 8,
      payable_amount: 3000, payable_outstanding: 3000, remaining_sessions: 4 }] }));
    await page.route('**/api/v1/accounting/ledger?**', route => route.fulfill({ json: {
      student: { id: 55, name: '合成收款學生' }, scope: { student_class_id: 1 }, summary: {}, receipts: [], anomalies: [],
      courses: [{ id: 1, subject: '英文', schedule_mode: 'count', charge: 3000, paid: false }],
      invoices: [{ id: 8, student_class_id: 1, status: 'unpaid', total_amount: 3000, outstanding_amount: 3000, payments: [] }],
    } }));
    await page.route('**/api/v1/payment-reports/director-record', route => {
      writes.push(route.request().postDataJSON());
      return route.fulfill({ json: { report_id: 7, status: 'pending' } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('bill-action-c1').click();
    const sheet = page.getByRole('dialog', { name: '登記收款', exact: true });
    const entered = sheet.locator('input[type="number"]');
    await entered.fill('2000');
    await sheet.locator('button[type="submit"]').click();
    const warning = sheet.getByTestId('pe-amount-mismatch');
    await expect(warning).toContainText('NT$ 2,000'); await expect(warning).toContainText('NT$ 3,000');
    await expect(warning).toContainText('剩餘金額仍會列為未繳');
    expect(writes).toEqual([]);
    const acknowledgement = sheet.getByRole('checkbox', { name: '我已核對本次登記金額', exact: true });
    expect((await acknowledgement.locator('..').boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await warning.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await sheet.screenshot({ path: info.outputPath(`amount-confirm-${width}.png`) });
    await acknowledgement.check(); await entered.fill('2500');
    await expect(acknowledgement).not.toBeChecked(); await sheet.locator('button[type="submit"]').click();
    expect(writes).toEqual([]);
    await acknowledgement.check(); await sheet.locator('button[type="submit"]').click();
    await expect.poll(() => writes.length).toBe(1);
    expect(writes[0]).toMatchObject({ student_class_id: 1, invoice_id: 8, amount: 2500 });
    expect(errors).toEqual([]);
  });
}

async function installCourseLinkMocks(page, { unavailable = false, beforeCourseListReply = async () => {}, roomCampus = 1, olderTarget = false, monthlyHistory = false } = {}) {
  const target = { ...course(7101, 7201, '合成連結目標', 'paid'), payment_type: 'session', StartDate: '2026-10-03',
    branch_id: roomCampus, student: { id: 7201, CampusID: 1, name: '合成連結目標' } };
  const other = { ...course(7102, 7202, '合成不同學生', 'unpaid'), payment_type: 'session' };
  if (monthlyHistory) Object.assign(target, { payment_type: 'monthly', schedule_mode: 'date',
    StartDate: '2026-10-28', start_date: '2026-10-28', end_date: '2026-11-30',
    SessionCount: 4, RemainingSessions: 0, duration_hours: 2 });
  const cancelled = { id: 7901, student_class_id: 7101, session_date: '2026-11-12',
    start_time: '17:00', end_time: '19:00', status: 'cancelled' };
  const writes = [];
  const courseQueries = [];
  await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname) ? route.fallback() : route.abort());
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const url = new URL(request.url());
    const path = url.pathname;
    if (request.method() !== 'GET') {
      if (monthlyHistory && path === '/api/v1/student-classes/7101/manual-sessions/check' && request.method() === 'POST') {
        const past = request.postDataJSON().session_date < '2026-11-18';
        return route.fulfill({ status: past ? 422 : 200, json: { can_add: !past,
          error_code: past ? 'past_session' : null, message: past ? '只能新增尚未結束的日期與時間' : '可建立下一堂',
          start_time: '17:00', end_time: '19:00', duration_minutes: 120 } });
      }
      if (monthlyHistory && path === '/api/v1/student-classes/session-dates') return route.fulfill({ json: { 7101: { materialized: [cancelled], projected: [] } } });
      if (request.method() === 'POST' && READ_ONLY_POSTS.has(path)) return route.fulfill({ json: { data: [] } });
      writes.push(`${request.method()} ${path}`);
      return route.fulfill({ status: 500, json: { message: 'unexpected write' } });
    }
    if (path.endsWith('/me')) return route.fulfill({ json: { id: 9001, role: 'director', name: 'E2E Director', campuses: [1], must_change_password: false, capabilities: [] } });
    if (path.endsWith('/branches') || path.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
    if (monthlyHistory && path === '/api/v1/class-sessions') return route.fulfill({ json: { data: [cancelled], total: 1, current_page: 1, last_page: 1 } });
    if (monthlyHistory && path === '/api/v1/class-sessions/7901/recovery') return route.fulfill({ json: { available: true, audit_id: 99, previous_status: 'scheduled' } });
    if (path === '/api/v1/student-classes') {
      courseQueries.push(Object.fromEntries(url.searchParams));
      await beforeCourseListReply(url);
      const rows = unavailable ? [] : olderTarget
        ? url.searchParams.get('course_id') === '7101' ? [target] : Array.from({ length: 50 }, (_, i) => ({ ...target, id: 8000 + i }))
        : [other, target];
      return route.fulfill({ json: { data: rows, total: olderTarget && !url.searchParams.has('course_id') ? 51 : rows.length,
        current_page: 1, last_page: olderTarget && !url.searchParams.has('course_id') ? 2 : 1 } });
    }
    if (path === '/api/v1/students') return route.fulfill({ json: { data: [{ id: 7201, name: target.student_name }, { id: 7202, name: other.student_name }] } });
    return route.fulfill({ json: { data: [], total: 0, unread_count: 0 } });
  });
  return { target, writes, courseQueries };
}

for (const width of [375, 1280]) {
  test(`monthly booking returns to the same course cancelled history without writes @${width} (#5491)`, async ({ page }, testInfo) => {
    await page.clock.install({ time: new Date('2026-11-18T09:00:00+08:00') });
    const { target, writes } = await installCourseLinkMocks(page, { monthlyHistory: true });
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101');
    const manager = page.getByTestId('course-manager');
    await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
    await manager.getByTestId('course-manager-schedule-cta').click();
    const booking = page.getByRole('dialog', { name: '排課', exact: true });
    await expect(booking).toBeVisible();
    await expect(booking.locator('input[type="date"]')).toHaveAttribute('min', '2026-11-18');
    await booking.locator('input[type="date"]').fill('2026-11-12');
    await booking.locator('input[type="date"]').dispatchEvent('change');
    await expect(booking.getByText('只能新增尚未結束的日期與時間', { exact: true })).toBeVisible();
    await expect(booking.getByRole('button', { name: '建立這一堂', exact: true })).toBeDisabled();
    const guidancePath = testInfo.outputPath('monthly-history-guidance.png');
    await booking.screenshot({ path: guidancePath });
    await testInfo.attach('monthly-history-guidance', { path: guidancePath, contentType: 'image/png' });
    const history = booking.getByTestId('manual-session-history');
    expect((await history.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await history.click();
    await expect(booking).toHaveCount(0);
    await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
    await expect(manager.getByRole('tab', { name: '堂次', exact: true })).toHaveAttribute('aria-selected', 'true');
    const cancelledList = manager.getByTestId('course-manager-cancelled-list');
    await expect(cancelledList).toContainText('11/12');
    await expect(cancelledList).toContainText('17:00');
    await cancelledList.getByRole('button', { name: '復原', exact: true }).click();
    await expect(page.getByRole('dialog', { name: '復原已取消的課', exact: true })).toBeVisible();
    await expect(page.getByTestId('restore-submit')).toBeEnabled();
    const recoveryPath = testInfo.outputPath('existing-lesson-recovery.png');
    await page.screenshot({ path: recoveryPath });
    await testInfo.attach('existing-lesson-recovery', { path: recoveryPath, contentType: 'image/png' });
    expect(writes).toEqual([]);
  });
}

for (const width of [390, 1440]) {
  test(`shareable course link opens the exact course, copies safely and survives reload @${width}`, async ({ page, context }, testInfo) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: new URL(testInfo.project.use.baseURL).origin });
    const { target, writes } = await installCourseLinkMocks(page, { roomCampus: width === 390 ? null : 2 });
    await page.setViewportSize({ width, height: 900 });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101&unrelated=discard#private-fragment');
    const manager = page.getByTestId('course-manager');
    await expect(manager).toBeVisible();
    await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
    await expect(manager.getByRole('tab', { name: '堂次', exact: true })).toHaveAttribute('aria-selected', 'true');
    const copy = manager.getByTestId('copy-course-link');
    await expect(copy).toBeVisible();
    expect((await copy.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await copy.click();
    await expect(copy).toContainText('已複製');
    const link = await page.evaluate(() => navigator.clipboard.readText());
    const parsed = new URL(link);
    expect(Object.fromEntries(parsed.searchParams)).toEqual({ app_page: 'course-mgmt', branch_id: '1', student_id: '7201', course_id: '7101' });
    expect(parsed.hash).toBe('');
    expect(link).not.toContain(target.student_name);
    await page.goto(link);
    await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
    await page.reload();
    await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
    await expect(page).toHaveURL(/branch_id=1.*student_id=7201.*course_id=7101/);
    // If the clipboard is unavailable, retain a selectable URL instead of claiming it copied.
    await page.evaluate(() => { navigator.clipboard.writeText = async () => { throw new Error('synthetic clipboard denied'); }; });
    await manager.getByTestId('copy-course-link').click();
    await expect(manager.getByRole('textbox', { name: '課程連結', exact: true })).toHaveValue(link);
    await expect(manager.getByRole('alert')).toContainText('未能複製');
    expect(writes).toEqual([]);
    expect(errors).toEqual([]);
  });
}

for (const scenario of ['wrong-student', 'unavailable-course', 'outside-campus']) {
  test(`shareable course link does not fall back to another course: ${scenario}`, async ({ page }) => {
    const unavailable = scenario !== 'wrong-student';
    const { writes, courseQueries } = await installCourseLinkMocks(page, { unavailable });
    const branch = scenario === 'outside-campus' ? 2 : 1;
    const student = scenario === 'wrong-student' ? 7202 : 7201;
    await page.goto(`/app-pilot-mount.html?app_page=course-mgmt&branch_id=${branch}&student_id=${student}&course_id=7101`);
    await expect(page.getByTestId('course-link-unavailable')).toContainText('無法定位指定課程');
    await expect(page.getByTestId('course-manager')).toHaveCount(0);
    expect(courseQueries.length).toBeGreaterThan(0);
    if (scenario === 'outside-campus') expect(courseQueries.every(query => String(query.campus_id ?? query.branch_id) === '1')).toBe(true);
    expect(writes).toEqual([]);
  });
}

test('shareable course link targets an older course without scanning student pages', async ({ page }) => {
  const { target, writes, courseQueries } = await installCourseLinkMocks(page, { olderTarget: true, roomCampus: null });
  await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101');
  await expect(page.getByTestId('course-manager').getByRole('heading', { level: 2 })).toContainText(target.student_name);
  expect(courseQueries.some(query => query.course_id === '7101' && query.student_id === '7201' && query.campus_id === '1')).toBe(true);
  expect(courseQueries.every(query => query.page === '1')).toBe(true);
  expect(writes).toEqual([]);
});

for (const mismatch of ['student', 'course']) {
  test(`shareable course link clears an already open course on a new invalid ${mismatch} intent`, async ({ page }) => {
    const { target, writes } = await installCourseLinkMocks(page);
    await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101');
    await expect(page.getByTestId('course-manager').getByRole('heading', { level: 2 })).toContainText(target.student_name);
    await page.evaluate(mismatch => {
      history.pushState({}, '', `?app_page=course-mgmt&branch_id=1&student_id=${mismatch === 'student' ? 7202 : 7201}&course_id=${mismatch === 'course' ? 7999 : 7101}`);
      window.dispatchEvent(new PopStateEvent('popstate'));
    }, mismatch);
    await expect(page.getByTestId('course-link-unavailable')).toContainText('無法定位指定課程');
    await expect(page.getByTestId('course-manager')).toHaveCount(0);
    expect(writes).toEqual([]);
  });
}

test('shareable course link invalidates old controls while loading and ignores a late previous response', async ({ page }) => {
  let releaseB;
  let requestedB = false;
  const heldB = new Promise(resolve => { releaseB = resolve; });
  const { target, writes } = await installCourseLinkMocks(page, {
    beforeCourseListReply: async url => {
      if (url.searchParams.get('student_id') === '7202') { requestedB = true; await heldB; }
    },
  });
  const a = '?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101';
  const b = '?app_page=course-mgmt&branch_id=1&student_id=7202&course_id=7102';
  const navigate = search => page.evaluate(search => { history.pushState({}, '', search); window.dispatchEvent(new PopStateEvent('popstate')); }, search);
  await page.goto(`/app-pilot-mount.html${a}`);
  const manager = page.getByTestId('course-manager');
  await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
  await navigate(b);
  await expect.poll(() => requestedB).toBe(true);
  await expect(manager).toHaveCount(0);
  await expect(page.locator('[data-contract-id="7101"]')).toHaveCount(0);
  await navigate(a);
  await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
  const late = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/student-classes'
    && new URL(response.url()).searchParams.get('student_id') === '7202');
  releaseB();
  await late;
  await expect(manager.getByRole('heading', { level: 2 })).toContainText(target.student_name);
  await expect(page.getByTestId('course-link-unavailable')).toHaveCount(0);
  expect(writes).toEqual([]);
});

/**
 * #4130 follow-up regression: the production acceptance checks the 課程查找 payment
 * entry through the shared expectCoursePaymentEntryOpensLedgerInPlace fixture. Run
 * the same fixture against the real App shell (mocked API) for every payment state,
 * so a label or behaviour change fails here instead of on the production gate.
 *
 * Each case lists the target course next to another student's course with a
 * different action, and the ledger mock answers only for the requested
 * student_class_id, so opening the wrong row's billing fails.
 */
// #4186: each state also pins the badge text the row must show (labels from courseMoneyState.js).
const STATES = [
  { paymentStatus: 'unpaid', actionLabel: '登記收款', badge: TUITION_STATUS_CONFIG.unpaid.label },
  { paymentStatus: 'partial', actionLabel: '登記收款', badge: TUITION_STATUS_CONFIG.partial.label },
  { paymentStatus: 'pending_report', actionLabel: `查看「${REPORT_STATUS_LABELS.pending}」`, badge: TUITION_STATUS_CONFIG.pending_report.label },
  { paymentStatus: 'paid', actionLabel: '在這裡看帳務', badge: TUITION_STATUS_CONFIG.paid.label },
  // #4174: paid by the legacy flag alone (no payment record) reads 需核對, never 已收. The course page keeps the full wording (#4900 shortens only payment pages).
  { paymentStatus: 'paid', legacyFlagOnly: true, actionLabel: '補登收款', badge: LEGACY_FLAG_UNVERIFIED_HELP },
];

/**
 * Non-GET endpoints the App shell sends that change no course or billing state:
 * - session-dates: read-only query sent as POST (classSessionsApi.js) to carry the course list in the body.
 * - adoption/events: fire-and-forget usage telemetry (adoptionTelemetry.js).
 * Any other non-GET request fails the test.
 */
const READ_ONLY_POSTS = new Set(['/api/v1/student-classes/session-dates', '/api/v1/adoption/events']);

// #5410: a paused course with teaching history must not require a temporary resume to close.
for (const width of [390, 1440]) {
  for (const { cancelClose, closedReason, paymentHistory = false } of [
    { cancelClose: true, closedReason: null, paymentHistory: true },
    { cancelClose: true, closedReason: null }, { cancelClose: false, closedReason: null },
    ...['refunded', 'usage_settled', 'unknown_future_closure'].map(closedReason => ({ cancelClose: true, closedReason })),
  ]) {
    const scenario = paymentHistory ? 'payment-protected deletion offers the ledger and the in-place close'
      : `history-protected deletion offers the existing paused-course close, cancel=${cancelClose}, closed=${closedReason}`;
    test(`${scenario} @${width}`, async ({ page }, testInfo) => {
      await page.setViewportSize({ width, height: 900 });
      const target = { ...course(7101, 7201, '合成結案學生', 'unpaid'), status: 'inactive', stop: 1,
        payment_type: 'session',
        closed_reason: closedReason, sessions_purchased: 8, sessions_used: 5, remaining_sessions: 3,
        UsedSessions: 5, RemainingSessions: 3 };
      const writes = [];
      const ledgerReads = [];
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== new URL(testInfo.project.use.baseURL).origin) return route.abort();
        if (!url.pathname.startsWith('/api/')) return route.continue();
        const path = url.pathname;
        if (request.method() === 'POST' && READ_ONLY_POSTS.has(path)) return route.fulfill({ json: { data: [] } });
        if (request.method() !== 'GET') {
          writes.push({ method: request.method(), path, body: request.postDataJSON() });
          if (request.method() === 'DELETE' && path === '/api/v1/student-classes/7101') {
            if (paymentHistory) return route.fulfill({ status: 422, json: {
              code: 'course_has_payment_history', message: '這門課有收款或繳費回報，不能直接刪除。請先查看帳務與紀錄，確認款項和舊課狀態。',
            } });
            return route.fulfill({ status: 422, json: { code: 'course_has_history', reasons: ['sign_in', 'held_session'],
              message: '這門課已有點名、上課或請假紀錄，不能刪除；尚未收款的費用不會自動免除。' } });
          }
          if (request.method() === 'POST' && path === '/api/v1/student-classes/7101/pause') {
            target.closed_reason = 'settled_pending';
            return route.fulfill({ json: { pending_reconciliation: true } });
          }
          return route.fulfill({ status: 500, json: { message: 'unexpected write' } });
        }
        if (path === '/api/v1/accounting/ledger') {
          ledgerReads.push(url.searchParams.get('student_class_id'));
          return route.fulfill({ json: {
            student: { id: target.student_id, name: target.student_name },
            scope: { student_class_id: target.id },
            courses: [], invoices: [], payments: [], reports: [], receipts: [], anomalies: [],
          } });
        }
        if (path === '/api/v1/student-classes') return route.fulfill({ json: { data: [target], total: 1, current_page: 1, last_page: 1 } });
        if (path === '/api/v1/students') return route.fulfill({ json: { data: [{ id: 7201, name: '合成結案學生' }] } });
        return route.fulfill({ json: { data: [], total: 0 } });
      });
      await page.goto('/pilot-mount.html?page=course');
      const row = page.locator('[data-contract-id="7101"]');
      await expect(row).toBeVisible();
      await row.locator('.action-menu-trigger').click();
      if (closedReason) {
        await expect(page.getByRole('menuitem', { name: '結束課程（不再續課）…', exact: true })).toHaveCount(0);
        expect(writes).toEqual([]);
        expect(errors).toEqual([]);
        return;
      }
      // The normal menu also exposes close while merely paused.
      await expect(page.getByRole('menuitem', { name: '結束課程（不再續課）…', exact: true })).toBeVisible();
      await page.getByRole('menuitem', { name: '刪除課程…', exact: true }).click();
      const deletion = page.getByTestId('delete-course-dialog');
      await deletion.getByRole('button', { name: '刪除課程', exact: true }).click();
      if (paymentHistory) {
        await expect(deletion.getByRole('alert')).toContainText('收款或繳費回報');
        await expect(deletion).not.toContainText('刪除後無法復原');
        await expect(deletion.getByRole('button', { name: '刪除課程', exact: true })).toHaveCount(0);
        // in-app #684: a payment-protected course can still be ended in place; the ledger stays one click away.
        await expect(deletion.getByRole('button', { name: '結束課程（保留紀錄）', exact: true })).toBeVisible();
        await expect(deletion).toContainText('若已轉約');
        await deletion.getByRole('button', { name: '查看帳務與紀錄', exact: true }).click();
        await expect.poll(() => ledgerReads).toEqual(['7101']);
        await expect(deletion).toHaveCount(0);
        await expect(page.locator('#ledger-modal-title')).toHaveText(`${target.student_name}的帳務`);
        expect(writes).toHaveLength(1);
        expect(writes[0]).toMatchObject({ method: 'DELETE', path: '/api/v1/student-classes/7101' });
        expect(errors).toEqual([]);
        return;
      }
      await expect(page.getByTestId('delete-course-refusal')).toContainText('點名');
      await expect(deletion).toContainText('尚未收款的費用不會自動免除');
      await expect(deletion.getByRole('button', { name: '刪除課程', exact: true })).toHaveCount(0);
      await deletion.getByRole('button', { name: '結束課程（保留紀錄）', exact: true }).click();
      const confirmation = page.getByRole('alertdialog', { name: '結束數學？', exact: true });
      await expect(confirmation).toContainText('放棄這 3 堂剩餘額度');
      await expect(confirmation).toContainText('不會視為已收');
      await expect(confirmation).toContainText('已繳費與已上課紀錄仍會保留');
      await confirmation.getByRole('button', { name: cancelClose ? '取消' : '結束課程', exact: true }).click();
      if (!cancelClose) {
        await expect.poll(() => writes.length).toBe(2);
        expect(writes[1]).toEqual({ method: 'POST', path: '/api/v1/student-classes/7101/pause',
          body: { action: 'pause', reason: 'settled', forfeit_remaining: true } });
      }
      expect(writes).toHaveLength(cancelClose ? 1 : 2);
      expect(writes[0]).toMatchObject({ method: 'DELETE', path: '/api/v1/student-classes/7101' });
      expect(writes.some(write => /resume|waive|payment|correction/.test(write.path) || write.body?.action === 'resume')).toBe(false);
      expect(target.UsedSessions).toBe(5);
      expect(target.charge).toBe(4000);
      expect(errors).toEqual([]);
    });
  }
}

function course(id, studentId, studentName, paymentStatus, legacyFlagOnly = false) {
  return {
    legacy_paid_flag_only: legacyFlagOnly,
    id, student_id: studentId, student_name: studentName, teacher_name: '合成老師', TeacherID: 7301,
    subject: '數學', subject_name: '數學', class_type: 'one_on_one', payment_type: 'count', schedule_mode: 'count',
    SessionCount: 8, UsedSessions: 2, RemainingSessions: 6, payment_status: paymentStatus, charge: 4000,
    paid_amount: paymentStatus === 'paid' && !legacyFlagOnly ? 4000 : 0, has_valid_payment: paymentStatus === 'paid' && !legacyFlagOnly,
    latest_payment_report_id: paymentStatus === 'pending_report' ? 7401 : null,
    days_of_week: [2], start_time: '17:00', end_time: '18:00', status: 'active', branch_id: 1,
    history_reason: null, is_active_course: true,
  };
}

for (const { paymentStatus, legacyFlagOnly = false, actionLabel, badge } of STATES) {
  test(`director 課程查找 ${paymentStatus}${legacyFlagOnly ? ' (legacy flag only)' : ''}: payment badge reads ${badge} and ${actionLabel} opens that course's billing in place`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort('blockedbyclient'));
    const target = course(7101, 7201, '合成目標學生', paymentStatus, legacyFlagOnly);
    const other = course(7102, 7202, '合成其他學生', paymentStatus === 'paid' ? 'unpaid' : 'paid');
    const ledgerIds = [];
    /** @type {string[]} */
    const writes = [];
    await page.route('**/api/v1/**', async (route) => {
      const url = new URL(route.request().url());
      const p = url.pathname;
      const method = route.request().method();
      if (method !== 'GET') {
        if (method === 'POST' && READ_ONLY_POSTS.has(p)) {
          await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
          return;
        }
        // The payment entry must stay read-only: record any other write and fail it
        // so the assertion below (not a silent 200) decides the test.
        writes.push(`${method} ${p}`);
        await route.fulfill({ status: 500, json: { message: `unexpected ${method} in read-only payment entry test` } });
        return;
      }
      if (p.endsWith('/me')) {
        await route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
        return;
      }
      if (p.endsWith('/branches') || p.endsWith('/campuses')) {
        await route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
        return;
      }
      if (p.includes('/notifications')) {
        await route.fulfill({ json: { data: [], unread_count: 0 } });
        return;
      }
      if (p === '/api/v1/student-classes') {
        await route.fulfill({ json: { data: [other, target], current_page: 1, last_page: 1, total: 2 } });
        return;
      }
      if (p === '/api/v1/accounting/ledger') {
        const requested = Number(url.searchParams.get('student_class_id'));
        ledgerIds.push(requested);
        const match = [target, other].find((candidate) => candidate.id === requested);
        if (!match) {
          await route.fulfill({ status: 404, json: { message: 'not found' } });
          return;
        }
        // An unpaid/legacy course carries its ledger card and open bill so the side sheet can open (same guards as the real ledger).
        const entry = ['登記收款', '補登收款'].includes(actionLabel) && match === target;
        const open = [{ id: 9001, student_class_id: match.id, status: 'unpaid', outstanding_amount: 4000, total_amount: 4000, due_date: '2026-10-01', payments: [] }];
        await route.fulfill({ json: {
          student: { id: match.student_id, name: match.student_name },
          scope: { student_class_id: match.id },
          courses: entry ? [{ id: match.id, subject: match.subject, schedule_mode: 'count', charge: 4000, paid: legacyFlagOnly, stop: false, package_id: null, payment_status: match.payment_status }] : [],
          invoices: entry && !legacyFlagOnly ? open : [], payments: [], reports: [], receipts: [], anomalies: [],
        } });
        return;
      }
      await route.fulfill({ json: { data: [] } });
    });

    const courses = recordCourseLists(page);
    await page.goto('/pilot-mount.html?page=app');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    await page.locator('nav.sidebar-nav').getByRole('button', { name: '課程查找' }).click();
    const heading = page.getByRole('heading', { name: '課程查找', exact: true, includeHidden: true }).first();
    await expect(heading).toBeVisible({ timeout: 15_000 });

    // In-app #532: the payment badge stays inside its own column, so the row's buttons never cover its text.
    const badgeCell = page.locator(`.payment-status-and-action[data-course-id="${target.id}"] .payment-status-badge`);
    await expect(badgeCell).toBeVisible({ timeout: 15_000 });
    const badgeBox = await badgeCell.boundingBox();
    const actionsBox = await page.locator(`.course-row:has(.payment-status-and-action[data-course-id="${target.id}"]) [data-testid="course-row-actions"]`).boundingBox();
    expect(badgeBox.x + badgeBox.width, 'payment badge must end before the row actions start').toBeLessThanOrEqual(actionsBox.x + 1);

    await expectCoursePaymentEntryOpensLedgerInPlace(page, { pageHeading: heading, courses, actionLabel });
    await expect(page.locator(`.payment-status-and-action[data-course-id="${target.id}"] .payment-status-badge`)).toHaveText(badge);
    expect(ledgerIds).toEqual([target.id]);
    if (['登記收款', '補登收款'].includes(actionLabel)) {
      // Side sheet: the form shows this student's course and the bill amount; the list is still on screen behind it.
      const sheet = page.locator('[data-testid="payment-entry"]');
      await expect(sheet).toContainText(target.student_name);
      if (!legacyFlagOnly) await expect(sheet).toContainText('4,000');
      await expect(page.locator(`.payment-status-and-action[data-course-id="${target.id}"]`)).toBeVisible();
    } else {
      await expect(page.locator('#ledger-modal-title')).toHaveText(`${target.student_name}的帳務`);
    }
    expect(writes, 'payment entry must not issue any non-GET API request').toEqual([]);
  });
}

// In-app #538 / #539: layout of the 課程查找 header help and the review-required payment chip at phone, tablet and desktop widths.
// The page is opened at desktop width (the sidebar is reliable there) and then resized, so only CSS decides the layout.
for (const width of [375, 768, 1280]) {
  test(`課程查找 at ${width}px: opened help spans the header, no orphan summary card, review badge stays on one line`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort('blockedbyclient'));
    const review = course(7301, 7401, '合成核對學生', 'review_required');
    const paid = course(7302, 7402, '合成已收學生', 'paid');
    await page.route('**/api/v1/**', async (route) => {
      const p = new URL(route.request().url()).pathname;
      if (route.request().method() !== 'GET') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
        return;
      }
      if (p.endsWith('/me')) {
        await route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      } else if (p.endsWith('/branches') || p.endsWith('/campuses')) {
        await route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      } else if (p.includes('/notifications')) {
        await route.fulfill({ json: { data: [], unread_count: 0 } });
      } else if (p === '/api/v1/student-classes') {
        await route.fulfill({ json: { data: [review, paid], current_page: 1, last_page: 1, total: 2 } });
      } else {
        await route.fulfill({ json: { data: [] } });
      }
    });
    await page.goto('/pilot-mount.html?page=app');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await dismissOverlays(page);
    await page.locator('nav.sidebar-nav').getByRole('button', { name: '課程查找' }).click();
    const badge = page.locator(`.payment-status-and-action[data-course-id="${review.id}"] .payment-status-badge`);
    const paidBadge = page.locator(`.payment-status-and-action[data-course-id="${paid.id}"] .payment-status-badge`);
    await expect(badge).toBeVisible({ timeout: 15_000 });
    await page.setViewportSize({ width, height: 900 });

    // #539: short chip on one line (same height as the 已收 chip); the sentence stays as title and accessible name.
    await expect(badge).toHaveText(REVIEW_REQUIRED_SHORT_LABEL);
    await expect(badge).toHaveAttribute('aria-label', REVIEW_REQUIRED_LABEL);
    await expect(badge).toHaveAttribute('title', new RegExp(REVIEW_REQUIRED_LABEL));
    const [badgeBox, paidBox] = [await badge.boundingBox(), await paidBadge.boundingBox()];
    expect(Math.abs(badgeBox.height - paidBox.height), 'review chip is one line like the 已收 chip').toBeLessThanOrEqual(2);

    // #538: the opened help is as wide as the header content and no summary row holds a single card.
    const header = page.locator('[data-guide="course-mgmt-header"]');
    await page.locator('[data-testid="course-help"] > summary').click();
    const help = page.locator('[data-testid="course-help"]');
    await expect(help).toHaveAttribute('open', '');
    const [headerBox, helpBox] = [await header.boundingBox(), await help.boundingBox()];
    const pad = await header.evaluate((el) => { const cs = getComputedStyle(el); return parseFloat(cs.paddingLeft) + parseFloat(cs.paddingRight); });
    expect(Math.abs(helpBox.width - (headerBox.width - pad)), 'help spans the header content width').toBeLessThanOrEqual(2);
    // A row holding one card is an orphan unless that card spans the whole grid width (the intended 2 + 2 + 1 on phones).
    const rows = await page.locator('[data-testid="course-lens-summary"] > *').evaluateAll((cards) => {
      const gridWidth = cards[0].parentElement.getBoundingClientRect().width;
      const byTop = new Map();
      for (const c of cards) {
        const r = c.getBoundingClientRect();
        const row = byTop.get(Math.round(r.top)) || { count: 0, full: false };
        row.count += 1;
        row.full = r.width >= gridWidth - 2;
        byTop.set(Math.round(r.top), row);
      }
      return [...byTop.values()];
    });
    expect(rows.length, 'summary cards rendered').toBeGreaterThan(0);
    expect(rows.filter((row) => row.count === 1 && !row.full), 'single-card rows that do not span the grid').toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'no horizontal page scroll').toBe(true);
  });
}

// In-app #548: the printed warning and all dates remain reachable on a phone.
for (const [recordCount, lastStatus] of [[12, 'scheduled'], [9, 'leave_adjusted']]) {
for (const width of [375, 1280]) {
  test(`繳費通知 ${recordCount} 筆紀錄、提示與日期可讀 at ${width}px`, async ({ page }, testInfo) => {
    await page.setViewportSize({ width, height: 900 });
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.continue() : route.abort());
    await page.route('**/api/v1/**', (route) => {
      expect(route.request().method()).toBe('GET');
      expect(new URL(route.request().url()).pathname).toBe('/api/v1/alerts/tuition-slip/9');
      return route.fulfill({ json: {
        student_class_id: 9, student_name: '隔離測試學生', subject: '英文', schedule_mode: 'count',
        sessions_purchased: 8, remaining_sessions: 4, estimated_amount: 8000,
        deduction_basis: 'fixed_session', scheduling_policy: 'auto_recurrence', package_id: null,
        sessions: Array.from({ length: recordCount }, (_, i) => ({ class_session_id: i + 1,
          date: `2026-11-${String(i + 1).padStart(2, '0')}`, status: i < 4 ? 'attended' : (i === recordCount - 1 ? lastStatus : 'scheduled'),
          start_time: '13:00', end_time: '15:00' })),
      } });
    });
    await page.goto('/payment-slip-pilot-mount.html');
    await page.getByRole('button', { name: '預覽繳費通知' }).click();
    if (recordCount === 12) {
      await expect(page.getByTestId('slip-planning-notice')).toContainText('已超出購買堂數 4 堂');
    } else {
      await expect(page.getByTestId('slip-planning-notice')).toHaveCount(0);
      await expect(page.locator('.slip-status').last()).toHaveText('補請假');
    }
    await expect(page.locator('.slip-section-title')).toContainText(`共 ${recordCount} 筆`);
    await expect(page.locator('.slip-section-title')).toContainText('已上 4 堂');
    await expect(page.locator('.slip-session-list li')).toHaveCount(recordCount);
    const wrap = page.locator('.slip-preview-wrap');
    const left = await wrap.evaluate(el => el.getBoundingClientRect().left);
    const paper = await page.locator('article.slip').boundingBox();
    expect(paper.x).toBeGreaterThanOrEqual(left);
    expect(paper.width).toBe(580);
    await page.screenshot({ path: testInfo.outputPath('slip-left.png') });
    if (width === 375) {
      expect(await wrap.evaluate(el => el.scrollWidth > el.clientWidth)).toBe(true);
      await wrap.evaluate(el => { el.scrollLeft = el.scrollWidth; });
      const after = await page.locator('article.slip').boundingBox();
      expect(after.x).toBeLessThan(paper.x);
      const status = await page.locator('.slip-status').last().boundingBox();
      expect(status.x).toBeGreaterThanOrEqual(left);
      expect(status.x + status.width).toBeLessThanOrEqual(left + await wrap.evaluate(el => el.clientWidth) + 1);
    }
    await page.screenshot({ path: testInfo.outputPath('slip-status.png') });
    await page.getByTestId('slip-modal-panel').focus();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
  });
}
}

for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
  test(`in-app 645 shows a shared monthly bill once without hiding another pending course @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const { writes } = await installCourseLinkMocks(page);
    const monthly = (id, subject, charge) => ({
      ...course(id, 7201, '合成帳務學生', 'unpaid'),
      subject, subject_name: subject, Charge: charge, payment_type: 'monthly', ScheduleMode: 'date',
      StartDate: '2026-11-01', EndDate: '2026-11-30',
      monthly_payment: { billing_period: '2026-11', payment_status: 'unpaid' },
    });
    const data = [monthly(7101, '數學', 4800), monthly(7102, '英文', 0), monthly(7103, '國文', 0),
      monthly(7104, '自然', 0), monthly(7105, '美術', 0)];
    const invoice = { id: 8001, student_class_id: 7101, billing_period: '2026-11', status: 'unpaid',
      total_amount: 4800, outstanding_amount: 4800, covered_student_class_ids: [7101, 7102] };
    const previousInvoice = { id: 8002, student_class_id: 7102, billing_period: '2026-10', status: 'paid',
      total_amount: 1800, paid_amount: 1800, outstanding_amount: '0.00' };
    const estimate = { id: 8003, student_class_id: 7104, billing_period: '2026-11', status: 'estimate',
      total_amount: 3200, outstanding_amount: 0, covered_student_class_ids: [7104, 7105] };
    await page.route('**/api/v1/**', route => {
      const { pathname } = new URL(route.request().url());
      if (route.request().method() !== 'GET') return route.fallback();
      if (pathname === '/api/v1/student-classes') return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
      if (pathname === '/api/v1/accounting/ledger') return route.fulfill({ json: { invoices: [invoice, estimate] } });
      if (pathname.endsWith('/invoices')) {
        if (pathname.includes('/7101/')) return route.fulfill({ json: { invoices: [invoice] } });
        if (pathname.includes('/7102/')) return route.fulfill({ json: { invoices: [previousInvoice] } });
        if (pathname.includes('/7104/')) return route.fulfill({ json: { invoices: [estimate] } });
        return route.fulfill({ json: { invoices: [] } });
      }
      return route.fallback();
    });
    await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1');
    await page.getByRole('tab', { name: '帳務資料', exact: true }).first().click();
    const rows = page.locator('.student-billing-table tbody tr');
    await expect(rows).toHaveCount(5);
    const rowFor = (code) => rows.filter({ has: page.getByText(`課程 ${code}`, { exact: true }) });
    const anchor = rowFor('007101');
    const covered = rowFor('007102');
    const separate = rowFor('007103');
    const estimateAnchor = rowFor('007104');
    const estimateCovered = rowFor('007105');
    await expect(estimateAnchor.getByTestId('billing-amount')).toHaveText('預估學費 $3,200');
    await expect(estimateCovered.getByTestId('billing-amount')).toHaveText('已併入共用預估學費');
    await expect(estimateCovered.getByTestId('billing-package-follower')).toContainText('查看預估學費');
    for (const estimateRow of [estimateAnchor, estimateCovered]) {
      await expect(estimateRow.getByRole('button', { name: '登記收款', exact: true })).toHaveCount(0);
      await expect(estimateRow.getByTestId('billing-payment-slip-action')).toHaveCount(0);
      await expect(estimateRow.locator('.action-menu-trigger')).toHaveCount(0);
    }
    await expect(anchor.getByTestId('billing-amount')).toHaveText('應繳 $4,800');
    await expect(covered.getByTestId('billing-amount')).toHaveText('已併入共用帳單');
    await expect(covered.getByTestId('billing-package-follower')).toContainText('數學');
    await expect(covered.getByRole('button', { name: '登記收款', exact: true })).toHaveCount(0);
    await expect(covered.getByTestId('billing-payment-slip-action')).toHaveCount(0);
    await expect(covered.locator('.action-menu-trigger')).toHaveCount(0);
    await expect(separate.getByTestId('billing-amount').first()).toHaveText('應繳：待開單');
    for (const payableRow of [anchor, separate]) {
      const payment = payableRow.getByRole('button', { name: '登記收款', exact: true });
      await expect(payment).toBeVisible();
      const target = await payment.evaluate((element) => element.getBoundingClientRect().toJSON());
      expect(target.left).toBeGreaterThanOrEqual(0);
      expect(target.right).toBeLessThanOrEqual(width);
      expect(target.width).toBeGreaterThanOrEqual(44);
      expect(target.height).toBeGreaterThanOrEqual(44);
    }
    expect(await rows.evaluateAll((elements) => elements.map((element) => element.scrollWidth - element.clientWidth)))
      .toEqual([0, 0, 0, 0, 0]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    expect(writes).toEqual([]);
  });
}

test('616 ledger opens in front of the course and returns to its billing tab', async ({ page }) => {
  const { writes } = await installCourseLinkMocks(page);
  await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101');
  const manager = page.getByTestId('course-manager');
  const tab = manager.getByRole('tab', { name: '帳務', exact: true });
  await tab.click();
  const opener = manager.getByTestId('course-manager-invoice');
  await opener.click();
  await expect(manager).toBeHidden();
  const close = page.getByRole('button', { name: '關閉學生帳務' });
  await close.click();
  await expect(tab).toHaveAttribute('aria-selected', 'true');
  await expect(opener).toBeFocused();
  expect(writes).toEqual([]);
});

test('615 course settings keep the original editor locked until its save returns', async ({ page }) => {
  const { target } = await installCourseLinkMocks(page);
  target.teacher_id = target.TeacherID;
  let release;
  const delayed = new Promise(resolve => { release = resolve; });
  await page.route('**/api/v1/student-classes/7101', async route => {
    if (route.request().method() !== 'PUT') return route.fallback();
    await delayed;
    await route.fulfill({ json: { id: 7101, Charge: 4200 } });
  });
  await page.goto('/app-pilot-mount.html?app_page=course-mgmt&branch_id=1&student_id=7201&course_id=7101');
  const manager = page.getByTestId('course-manager');
  await manager.getByRole('tab', { name: '設定' }).click();
  const memo = manager.locator('textarea').first();
  await memo.fill('尚未儲存的課程備註');
  await expect(manager.getByText(/修改尚未儲存/)).toBeVisible();
  const saving = page.waitForRequest(req => req.method() === 'PUT' && req.url().endsWith('/student-classes/7101'));
  await manager.getByRole('button', { name: '儲存課程設定' }).click();
  await saving;
  try {
    await expect(manager).toHaveAttribute('inert', '');
    await page.keyboard.press('Escape');
    await expect(manager).toBeVisible();
    await expect(memo).toHaveValue('尚未儲存的課程備註');
  } finally {
    release();
  }
  await expect(manager).not.toHaveAttribute('inert', '');
  await expect(manager.getByText(/修改尚未儲存/)).toHaveCount(0);
});
