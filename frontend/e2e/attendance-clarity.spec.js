// @ts-check
import { readFile } from 'node:fs/promises';
import { test, expect } from '@playwright/test';
import { ymdInTaipei } from '../src/lib/sessionDates.js';
import { installVisualFonts } from './visual-fonts/install.js';
import { isFontCdn } from './fixtures/fontCdn.js';
import path from 'node:path';
import AxeBuilder from '@axe-core/playwright';

const outDir = process.env.UI_FOUNDATION_SHOT_DIR || '/tmp/alltrue-attendance-after-20260909';
const beforeOnly = process.env.UI_CAPTURE_BEFORE === '1';
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 900 },
  { name: '1440', width: 1440, height: 900 },
];

const longSession = {
  id: 9101,
  class_session_id: 9101,
  student_id: 3101,
  student_class_id: 4101,
  session_date: ymdInTaipei(),
  student_name: '測試學生超長姓名用於驗證出缺勤卡片折行與操作可達性',
  subject_name: '英文進階與閱讀理解課程',
  teacher_name: '測試老師超長顯示名稱',
  start_time: '10:00',
  end_time: '12:00',
  status: 'scheduled',
};

function sessionsFor(mode) {
  if (mode === 'empty' || mode === 'error' || mode === 'loading') return [];
  if (mode === 'long') return [longSession];
  if (mode === 'subject-review') return [{ ...longSession, subject_name: '物理', subject_review_required: true }];
  if (mode === 'dense') {
    return Array.from({ length: 5 }, (_, index) => ({
      ...longSession,
      id: 9200 + index,
      class_session_id: 9200 + index,
      student_name: `測試學生${index + 1}`,
      subject_name: index % 2 ? '數學' : '自然科',
      teacher_name: `測試老師${index + 1}`,
      start_time: `${String(9 + index).padStart(2, '0')}:00`,
      end_time: `${String(10 + index).padStart(2, '0')}:00`,
    }));
  }
  return [{ ...longSession, student_name: '測試學生甲', subject_name: '數學', teacher_name: '測試老師' }];
}

function attendancePage(data) {
  return { data, total: data.length, current_page: 1, last_page: 1 };
}

async function installAttendanceMocks(page, mode, poolMove = false) {
  const consoleErrors = [];
  const failedRequests = [];
  const mutations = [];
  page.on('console', (message) => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()} — ${request.failure()?.errorText || 'failed'}`));

  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname;
    const method = route.request().method();

    if (pathname.endsWith('/schedules/leave-cascade-preview') && route.request().postDataJSON()?.action === 'undo_leave') {
      return route.fulfill({ json: { action: 'undo_leave', available: true } });
    }
    if (method !== 'GET') {
      mutations.push({ path: pathname, method, body: route.request().postDataJSON() });
      if (pathname.endsWith('/attendance')) {
        const { ClassSessionID, Status, StudentID, StudentClassID, SessionDate, StartTime, EndTime, PersonType, PersonID } = route.request().postDataJSON();
        if (PersonType && PersonID) return route.fulfill({ status: 201, json: { PersonType, PersonID } });
        // AttendanceController::store requires a student and minute precision when no lesson exists.
        if (method === 'POST' && !ClassSessionID && (!StudentID || !StudentClassID || !SessionDate
          || ![StartTime, EndTime].every(t => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(t)))) {
          return route.fulfill({ status: 422, json: { message: '請核對學生及上課時間' } });
        }
        if (poolMove && !ClassSessionID) {
          const actual = { ClassSessionID: 952, StudentID, StudentClassID: 83, Status };
          const sign = Status === 'leave' ? { status_label: '請假', leave_session_date: SessionDate } : actual;
          return route.fulfill({ status: 201, json: { ...sign, pool_reassignment: {
            ...actual, from: StudentClassID, SessionDate, StartTime, EndTime,
          } } });
        }
        if (!ClassSessionID) return route.fulfill({ status: 201, json: { ClassSessionID: 952, StudentID, StudentClassID, Status } });
        return route.fulfill({ status: 201, json: { ClassSessionID, Status } });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }

    if (pathname.endsWith('/class-sessions')) {
      if (mode === 'loading') await new Promise(() => {});
      if (mode === 'error') {
        return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: '出缺勤資料暫時無法載入' }) });
      }
      const sessions = sessionsFor(mode).map(row => ({ ...row, session_date: url.searchParams.get('start') }));
      return route.fulfill({ json: attendancePage(sessions) });
    }

    if (pathname.endsWith('/attendance/ended-sessions')) return route.fulfill({ json: attendancePage([]) });
    if (pathname.endsWith('/attendance')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(attendancePage([])) });
    }
    if (pathname.includes('/teacher-attendance')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    }
    if (pathname.endsWith('/pending-swipes') || pathname.endsWith('/students') || pathname.includes('/student-classes') || pathname.includes('/teachers') || pathname.includes('/schedules')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  return { consoleErrors, failedRequests, mutations };
}

async function openAttendance(page, mode, viewport) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  const diagnostics = await installAttendanceMocks(page, mode);
  await page.goto(`/pilot-mount.html?page=attendance&mode=${mode}`);
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
  return diagnostics;
}

async function expectNoOverflow(page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

for (const [width, height] of [[390, 844], [402, 874], [1536, 784]]) {
  test(`shared subject conflict shows a review notice without attendance actions @${width}`, async ({ page }) => {
    const { mutations } = await openAttendance(page, 'subject-review', { width, height });
    const notice = page.locator('[data-test="subject-review"]');
    await expect(notice).toBeVisible();
    await expect(notice).toContainText('科目待核對');
    await expect(notice).toContainText('物理');
    await expect(notice.locator('button, input, select')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '開始點名', exact: true })).toHaveCount(0);
    await expectNoOverflow(page);
    expect(mutations).toHaveLength(0);
  });

  test(`marked attendance shows complete notes and distinct statuses @${width}`, async ({ page }) => {
    const note = '已與家長核對待審請假，待分校確認後通知授課老師。'.repeat(4);
    const diagnostics = await installAttendanceMocks(page, 'empty');
    await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: { data:
      ['attended', 'late', 'leave_requested', 'absent'].map((status, i) => ({
        ...longSession, id: i + 1, student_id: i + 1, student_name: '測試四字', status, note,
      })) } }));
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.setViewportSize({ width, height });
    await page.goto('/pilot-mount.html?page=attendance');
    const section = page.getByRole('region', { name: '今日已標記狀態堂次' });
    const rows = section.getByRole('listitem');
    await expect(rows).toHaveCount(4);
    // A shared fixture stylesheet once imported TrueFit's global A4 print
    // margins into attendance. Compare page rules, not just screen pixels.
    const pageRules = await page.evaluate(() => Array.from(document.styleSheets)
      .filter(sheet => !sheet.href || new URL(sheet.href).origin === location.origin)
      .flatMap(sheet => Array.from(sheet.cssRules, rule => rule.cssText))
      .filter(css => css.startsWith('@page')));
    expect(pageRules).toEqual([]);
    await expect(section.locator('[data-slot="status-badge"]')).toHaveText(['到班', '遲到', '請假(待審)', '缺席']);
    expect(await section.locator('[data-slot="status-badge"]').evaluateAll(nodes => nodes.map(node => node.dataset.tone))).toEqual(['success', 'warning', 'warning', 'danger']);
    await expect(rows.first()).not.toContainText(note);
    const comment = rows.last().getByText(note, { exact: true });
    await expect(comment).toBeVisible();
    expect(await comment.evaluate(el => el.scrollWidth <= el.clientWidth + 1 && el.scrollHeight <= el.clientHeight + 1)).toBe(true);
    expect(await rows.first().getByText('測試四字').evaluate(el => {
      const range = document.createRange(); range.selectNodeContents(el); return range.getClientRects().length;
    })).toBe(1);
    await expectNoOverflow(page);
    expect((await new AxeBuilder({ page }).include('[aria-labelledby="att-marked-title"]').analyze()).violations).toEqual([]);
    expect(diagnostics.mutations).toEqual([]);
  });
}

async function expectTouchTargets(page) {
  const targets = await page.locator('.att-page button:visible').evaluateAll((buttons) => buttons.map((button) => ({
    text: button.textContent?.trim(),
    className: button.className,
    height: Math.round(button.getBoundingClientRect().height),
  })));
  expect(targets.length).toBeGreaterThan(0);
  expect(Math.min(...targets.map((target) => target.height)), JSON.stringify(targets)).toBeGreaterThanOrEqual(44);
}

for (const [width, height] of [[390, 844], [402, 874]]) {
  test(`schedule discrepancy report returns to its trigger in portrait @${width}`, async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.setViewportSize({ width, height });
    await installAttendanceMocks(page, 'long');
    const existing = { id: 52, class_session_id: 9101, status: 'pending', notes: '測試'.repeat(50) };
    await page.route('**/schedule-discrepancies/my?**', route => route.fulfill({ json: { data: [existing] } }));
    let withdrawals = 0;
    await page.route('**/schedule-discrepancies/52/withdraw', route => {
      withdrawals++;
      return route.fulfill({ status: 409, json: { current_status: 'acknowledged' } });
    });
    await page.goto('/pilot-mount.html?page=attendance&mode=long');
    const pendingBadge = page.locator('.att-card [data-slot="status-badge"]').filter({ hasText: '待處理' });
    await expect(pendingBadge).toHaveAttribute('data-tone', 'warning');
    const missing = page.getByRole('button', { name: '點此回報' });
    await missing.click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toHaveAccessibleName('回報此課不在系統中');
    await dialog.evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
    const accessibility = await new AxeBuilder({ page }).include('[role="dialog"]').analyze();
    expect(accessibility.violations).toEqual([]);
    await dialog.getByLabel('學生姓名').fill('測試學生');
    await page.setViewportSize({ width, height: 440 });
    await expect(dialog.getByRole('button', { name: '取消' })).toBeInViewport({ ratio: 1 });
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(missing).toBeFocused();
    await page.setViewportSize({ width, height });
    let created;
    await page.route('**/api/v1/schedule-discrepancies', route => {
      created = route.request().postDataJSON();
      return route.fulfill({ json: { discrepancy: { id: 53 } } });
    });
    await missing.click();
    await dialog.getByLabel('科目').fill('自然');
    await dialog.getByLabel('學生姓名').fill('測試學生');
    await dialog.getByLabel('時段').fill('09:00–10:00');
    await dialog.getByRole('button', { name: '送出回報' }).click();
    await expect(missing).toBeFocused();
    expect(created).toMatchObject({ discrepancy_type: 'missing_session', subject: '自然', student_name: '測試學生' });
    const reported = page.getByRole('button', { name: '已回報', exact: true });
    await reported.click();
    const withdraw = dialog.getByRole('button', { name: '撤銷回報' });
    await withdraw.click();
    const confirm = page.getByRole('alertdialog');
    await confirm.getByRole('button', { name: '取消' }).click();
    await expect(withdraw).toBeFocused();
    expect(withdrawals).toBe(0);
    await withdraw.click();
    await confirm.getByRole('button', { name: '撤銷回報' }).click();
    await expect(dialog.getByRole('alert')).toHaveText('主任已確認，無法撤銷');
    expect(withdrawals).toBe(1);
    await dialog.getByRole('button', { name: '我知道了' }).click();
    await expect(reported).toBeFocused();
    await expectNoOverflow(page);
  });
}

for (const [width, height] of [[390, 844], [402, 874]]) {
  test(`monthly attendance close and reopen keep the selected campus and month @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await installAttendanceMocks(page, 'empty');
    let monthClose = null;
    let campus;
    const writes = [];
    await page.route('**/teacher-attendance/monthly?**', route => {
      campus = Number(new URL(route.request().url()).searchParams.get('campus_id'));
      return route.fulfill({ json: { teachers: [], month_close: monthClose } });
    });
    await page.route('**/teacher-attendance/month-close', route => {
      writes.push(route.request().postDataJSON());
      monthClose = { closed_by: '測試主任', closed_at: '2026-09-30 18:00' };
      return route.fulfill({ json: {} });
    });
    await page.route('**/teacher-attendance/month-reopen', route => {
      writes.push(route.request().postDataJSON());
      if (writes.length === 2) return route.fulfill({ status: 500, json: { message: '請重新送出' } });
      monthClose = null;
      return route.fulfill({ json: {} });
    });
    await page.goto('/pilot-mount.html?page=attendance');
    await page.getByRole('tab', { name: '老師打卡' }).click();
    await page.locator('summary').filter({ hasText: '查看月出勤表' }).click();
    const month = page.getByLabel('選擇月份');
    await month.fill('2026-09');
    const close = page.getByRole('button', { name: '確認本月出勤' });
    await close.click();
    const dialog = page.getByRole('alertdialog');
    await expect(dialog).toContainText('2026-09');
    await expect(dialog).toContainText('分校 ' + campus);
    await expect(dialog.getByRole('button', { name: '取消' })).toBeFocused();
    await dialog.evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
    const accessibility = await new AxeBuilder({ page }).include('[role="alertdialog"]').analyze();
    expect(accessibility.violations).toEqual([]);
    await dialog.getByRole('button', { name: '取消' }).click();
    await expect(close).toBeFocused();
    expect(writes).toEqual([]);
    await close.click();
    // A parent or another filter can change the reporting month while the dialog is open.
    await month.evaluate(input => {
      input.value = '2026-08';
      input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await expect(dialog).toHaveCount(0);
    expect(writes).toEqual([]);
    await month.fill('2026-09');
    await close.click();
    await dialog.getByRole('button', { name: '確認出勤' }).click();
    const reopen = page.getByRole('button', { name: '重新開啟', exact: true });
    await expect(reopen).toBeFocused();
    await reopen.click();
    const submit = dialog.getByRole('button', { name: '重新開啟' });
    await submit.click();
    const reason = dialog.getByRole('textbox', { name: '重新開啟原因（必填）' });
    await expect(reason).toBeFocused();
    await expect(dialog.getByRole('alert')).toContainText('至少 2 個字');
    await reason.fill('補登測試紀錄');
    await page.setViewportSize({ width, height: 440 });
    await submit.scrollIntoViewIfNeeded();
    await expect(submit).toBeInViewport({ ratio: 1 });
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
    await submit.click();
    await expect(dialog.getByRole('alert')).toHaveText('請重新送出');
    await expect(reason).toHaveValue('補登測試紀錄');
    await submit.click();
    await expect(close).toBeFocused();
    const target = { year_month: '2026-09', campus_id: campus };
    expect(campus).toBeGreaterThan(0);
    expect(writes).toEqual([target, { ...target, reason: '補登測試紀錄' }, { ...target, reason: '補登測試紀錄' }]);
  });
}

for (const [width, height] of [[390, 844], [402, 874]]) {
  test(`switching campus closes the old report and keeps the current lesson badge @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const diagnostics = await installAttendanceMocks(page, 'long');
    let finishFirstRead;
    const firstRead = new Promise(resolve => { finishFirstRead = resolve; });
    const campusOf = url => new URL(url).searchParams.get('branch_id');
    await page.route('**/schedule-discrepancies/my?**', async route => {
      if (campusOf(route.request().url()) === '1') {
        await firstRead;
        return route.fulfill({ json: { data: [] } });
      }
      return route.fulfill({ json: { data: [{ id: 53, class_session_id: longSession.id, status: 'resolved' }] } });
    });
    const reading = page.waitForRequest('**/schedule-discrepancies/my?**');
    await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
    expect(campusOf((await reading).url())).toBe('1');
    await page.getByRole('button', { name: '點此回報' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('學生姓名').fill('第一分校測試學生');
    await page.getByText('切換至分校二', { exact: true }).dispatchEvent('click');
    await expect(dialog).toHaveCount(0);
    const card = page.locator('.att-card').first();
    const badge = card.locator('[data-slot="status-badge"]');
    await expect(badge).toHaveText('已解決');
    await expect(badge).toHaveAttribute('data-tone', 'success');
    const finished = page.waitForEvent('requestfinished', req => req.url().includes('schedule-discrepancies/my?') && campusOf(req.url()) === '1');
    finishFirstRead();
    await finished;
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    await card.getByRole('button', { name: '已回報', exact: true }).click();
    await expect(dialog).toContainText('已解決');
    await page.keyboard.press('Escape');
    await expect(card.getByRole('button', { name: '已回報', exact: true })).toBeFocused();
    await expectNoOverflow(page);
    expect(diagnostics.mutations).toEqual([]);
  });
}

for (const operation of ['submit', 'withdraw']) {
  for (const returnFirst of [true, false]) {
    test(`late report ${operation} keeps campus ownership (return=${returnFirst})`, async ({ page }) => {
      await page.setViewportSize(returnFirst ? { width: 390, height: 844 } : { width: 402, height: 874 });
      await installAttendanceMocks(page, 'long');
      let active = operation === 'withdraw';
      const report = { id: 52, class_session_id: longSession.id, status: 'pending' };
      await page.route('**/schedule-discrepancies/my?**', route => {
        const campus = new URL(route.request().url()).searchParams.get('branch_id');
        return route.fulfill({ json: { data: campus === '1' && active ? [report] : [] } });
      });
      let release;
      const pending = new Promise(resolve => { release = resolve; });
      const url = operation === 'submit' ? '**/api/v1/schedule-discrepancies' : '**/schedule-discrepancies/52/withdraw';
      const writes = [];
      await page.route(url, async route => {
        writes.push(route.request().postDataJSON());
        await pending;
        active = operation === 'submit';
        return route.fulfill({ json: { discrepancy: { ...report, status: active ? 'pending' : 'withdrawn' } } });
      });
      await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
      const card = page.locator('.att-card').first();
      const dialog = page.getByRole('dialog');
      await card.getByRole('button', { name: active ? '已回報' : '回報出入', exact: true }).click();
      if (active) {
        await dialog.getByRole('button', { name: '撤銷回報' }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: '撤銷回報' }).click();
      } else {
        await dialog.getByText('學生未到場', { exact: true }).click();
        await dialog.getByRole('button', { name: '送出回報' }).click();
      }
      await expect.poll(() => writes.length).toBe(1);
      if (operation === 'submit') expect(writes[0]).toMatchObject({ branch_id: 1, class_session_id: longSession.id });
      await page.getByText('切換至分校二', { exact: true }).dispatchEvent('click');
      await expect(dialog).toHaveCount(0);
      if (returnFirst) {
        await page.getByRole('button', { name: '切換至分校一' }).click();
        await expect(card.getByRole('button', { name: active ? '已回報' : '回報出入', exact: true })).toBeDisabled();
      }
      // A different report draft must keep its text and focus when the earlier POST finishes.
      await page.getByRole('button', { name: '點此回報' }).click();
      const field = dialog.getByLabel('學生姓名');
      await field.fill('另一筆草稿');
      const finished = page.waitForResponse(url);
      release();
      await (await finished).finished();
      await expect(field).toBeFocused();
      await expect(field).toHaveValue('另一筆草稿');
      await page.keyboard.press('Escape');
      if (!returnFirst) await page.getByRole('button', { name: '切換至分校一' }).click();
      const current = card.getByRole('button', { name: active ? '已回報' : '回報出入', exact: true });
      await expect(current).toBeEnabled();
      await current.click();
      await expect(dialog.getByRole('button', { name: active ? '撤銷回報' : '送出回報' })).toBeVisible();
      expect(writes).toHaveLength(1);
    });
  }
}

test('returning to a campus refreshes its month after an earlier confirmation succeeds', async ({ page }) => {
  await installAttendanceMocks(page, 'empty');
  const reads = [];
  let closed = false;
  let finishWrite;
  const pending = new Promise(resolve => { finishWrite = resolve; });
  await page.route('**/teacher-attendance/monthly?**', route => {
    const campus = new URL(route.request().url()).searchParams.get('campus_id');
    reads.push(campus);
    const month_close = campus === '1' && closed ? { closed_by: '測試主任', closed_at: '2026-10-01 12:00' } : null;
    return route.fulfill({ json: { teachers: [], month_close } });
  });
  await page.route('**/teacher-attendance/month-close', async route => {
    expect(route.request().postDataJSON()).toMatchObject({ campus_id: 1, year_month: '2026-09' });
    await pending;
    closed = true;
    await route.fulfill({ json: {} });
  });
  await page.setViewportSize({ width: 402, height: 874 });
  await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
  await page.getByRole('tab', { name: '老師打卡' }).click();
  await page.locator('summary').filter({ hasText: '查看月出勤表' }).click();
  await page.getByLabel('選擇月份').fill('2026-09');
  const confirm = page.getByRole('button', { name: '確認本月出勤' });
  await confirm.click();
  const sent = page.waitForRequest('**/teacher-attendance/month-close');
  await page.getByRole('alertdialog').getByRole('button', { name: '確認出勤' }).click();
  await sent;
  // The parent can change the campus while a committed request is still pending.
  await page.getByText('切換至分校二', { exact: true }).dispatchEvent('click');
  await expect.poll(() => reads.at(-1)).toBe('2');
  await expect(confirm).toBeEnabled();
  await page.getByRole('button', { name: '切換至分校一' }).click();
  await expect.poll(() => reads.at(-1)).toBe('1');
  await expect(confirm).toBeDisabled();
  finishWrite();
  await expect(page.getByRole('button', { name: '重新開啟', exact: true })).toBeEnabled();
  await expect(confirm).toHaveCount(0);
});

test.describe('Attendance clarity — real Director workflow', () => {
  // The same approved pixels must render when the font CDN is slow or unavailable.
  test.beforeEach(installVisualFonts);

  // Each case mounts its own fixture. Retry a failed case without repeating the entire suite.
  test.skip(beforeOnly, 'Separate baseline capture below; assertions remain mandatory after the change.');

  for (const width of [375, 390, 1280]) {
    test('find today without hiding a selected lesson in a batch @' + width, async ({ page }) => {
      const { mutations, consoleErrors } = await openAttendance(page, 'dense', { width, height: 844 });
      const panel = page.locator('[data-guide="attendance-pending-list"]');
      const all = panel.getByRole('checkbox', { name: '全選', exact: true });
      await all.check();
      const toggle = panel.getByRole('button', { name: '找課', exact: true });
      const field = panel.getByRole('searchbox', { name: '搜尋今日課堂' });
      await toggle.click();
      await expect(field).toBeFocused();
      await field.fill('數學 １０～１１');
      await expect(panel.getByRole('checkbox', { name: /的點名堂次/ })).toHaveCount(1);
      await expect(panel.getByRole('button', { name: '全部到班（1）' })).toBeVisible();
      await expect(panel.getByText('待點名 1', { exact: true })).toBeVisible();
      if (width === 390 || width === 1280) {
        await panel.screenshot({ path: path.join(outDir, 'attendance-find-' + width + '.png') });
      }
      await expectNoOverflow(page);
      await field.fill('查無此人'.repeat(30));
      await expect(panel.getByText('今日清單查無符合的課')).toBeVisible();
      await expect(panel.getByRole('button', { name: '重新讀取課表' })).toBeVisible();
      await expect(page.getByRole('button', { name: /全部到班/ })).toHaveCount(0);
      await expectNoOverflow(page);
      await field.press('Escape');
      await expect(toggle).toBeFocused();
      await expect(field).toBeHidden();
      await expect(all).not.toBeChecked();
      await expect(panel.getByRole('checkbox', { name: /的點名堂次/ })).toHaveCount(5);
      await toggle.click();
      await expect(field).toHaveValue('');
      await field.fill('測試學生5');
      await expect(panel.getByRole('checkbox', { name: /的點名堂次/ })).toHaveCount(1);
      expect(mutations).toEqual([]);
      expect(consoleErrors).toEqual([]);
    });
  }

  for (const viewport of viewports) {
    test(`normal dense action queue @${viewport.name}`, async ({ page }) => {
      const diagnostics = await openAttendance(page, 'dense', viewport);
      await expect(page.getByRole('heading', { name: '出缺勤管理' })).toBeVisible();
      await expect(page.getByRole('heading', { name: '今日待點名堂次（5）', exact: true })).toBeVisible();
      await expect(page.getByRole('tab', { name: /學生點名/ })).toHaveAttribute('aria-selected', 'true');
      await expect(page.locator('.att-page .att-cards > .att-card:visible, .att-page .att-desktop-only tbody tr:visible')).toHaveCount(5);
      await expectTouchTargets(page);
      await expectNoOverflow(page);
      expect(diagnostics.consoleErrors).toEqual([]);
      expect(diagnostics.failedRequests).toEqual([]);
      if (viewport.name === '390' || viewport.name === '1440') {
        await page.locator('.att-page').screenshot({ path: path.join(outDir, `vue-attendance-normal-${viewport.name}.png`) });
      }
    });
  }

  for (const width of [390, 1280]) {
    test(`queue selection preserves mixed state and keyboard selection @${width}`, async ({ page }) => {
      const diagnostics = await openAttendance(page, 'dense', { width, height: 800 });
      const queue = page.getByRole('region', { name: '今日待點名堂次（5）' });
      const bar = queue.getByRole('toolbar', { name: '待點名堂次勾選' });
      const all = bar.getByRole('checkbox', { name: '全選' });
      const rows = queue.getByRole('checkbox', { name: /的點名堂次/ });
      await expect(rows).toHaveCount(5);
      await rows.first().check();
      await expect(all).toBeChecked({ indeterminate: true });
      await all.focus();
      await all.press('Space');
      await expect(all).toBeChecked();
      await expect(bar.getByRole('status')).toHaveText('已選 5 堂');
      const a11y = await new AxeBuilder({ page }).include('[data-slot="selection-bar"]').analyze();
      expect(a11y.violations).toEqual([]);
      await page.waitForLoadState('networkidle');
      await all.blur();
      await expect(bar).toHaveScreenshot(`attendance-selection-${width}.png`);
      await all.press('Space');
      await expect(all).not.toBeChecked();
      await expect(bar.getByRole('status')).toBeEmpty();
      expect(diagnostics.mutations).toEqual([]);
    });
  }

  for (const [width, height] of [[402, 874], [390, 844], [700, 800], [768, 1024]]) {
    test(`selected batch action stays in the portrait viewport while scrolling @${width}`, async ({ page }) => {
      await openAttendance(page, 'dense', { width, height });
      await page.getByRole('checkbox', { name: '全選', exact: true }).check();
      const group = page.getByRole('group', { name: '已選堂次操作' });
      await expect(group).toContainText('已選 5 堂');
      const action = group.getByRole('button');
      const position = () => action.boundingBox();
      const before = await position();
      await page.evaluate(() => window.scrollBy(0, 430));
      await expect.poll(() => page.evaluate(() => scrollY)).toBeGreaterThan(0);
      const after = await position();
      expect(Math.abs(after.y - before.y)).toBeLessThanOrEqual(1);
      expect(after.y).toBeGreaterThanOrEqual(0);
      expect(after.y + after.height).toBeLessThanOrEqual(height);
      await expectNoOverflow(page);
    });
  }

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`monthly teacher report keeps all eight daily fields in view @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const diagnostics = await installAttendanceMocks(page, 'empty');
      const day = { date: '2026-09-14', label: '09/14（一）', first_class: '09:00', sign_in: '09:05', sign_out: '17:15',
        status: 'late', late_minutes: 5, minutes: 490, run_school: true, note: '跨校未簽退' + '測試註記'.repeat(9) };
      const totals = { days_present: 1, minutes: 490, late_days: 1, missed_days: 0, anomaly_days: 0, corrected_days: 0 };
      const teachers = [
        { teacher_id: 1, teacher_name: 'InternationalTeacher'.repeat(4), totals, days: [day] },
        { teacher_id: 2, teacher_name: '林老師', totals: { ...totals, late_days: 0 }, days: [{ ...day, status: 'on_time', sign_in: '09:00' }] },
      ];
      let available = false;
      await page.route('**/api/v1/teacher-attendance/monthly?**', route => route.fulfill(available
        ? { json: { teachers, month_close: null } } : { status: 503, json: {} }));
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      await page.locator('summary').filter({ hasText: '查看月出勤表' }).click();
      const report = page.getByRole('region', { name: /月出勤表/ }).last();
      await expect(report.getByRole('alert')).toBeVisible();
      await expect(report.getByRole('button', { name: '確認本月出勤' })).toHaveCount(0);
      available = true;
      await report.getByRole('button', { name: '重新載入月出勤表' }).click();
      const table = report.getByRole('table', { name: /InternationalTeacher/ });
      const row = table.getByRole('row').filter({ hasText: day.label });
      await expect(row.getByRole('cell')).toHaveCount(8);
      await expect(row).toContainText('8.17');
      await expect(row).toContainText('17:15');
      for (const cell of await row.getByRole('cell').all()) {
        const box = await cell.boundingBox();
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
        expect(await cell.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      }
      await report.getByLabel('選擇老師').selectOption('2');
      await expect(report.getByRole('table', { name: /林老師/ })).toContainText('09:00');
      await report.getByLabel('只看異常').check();
      await expect(report.getByRole('status').filter({ hasText: '這個月沒有異常紀錄' })).toBeVisible();
      await page.evaluate(() => { window.print = () => {}; });
      await report.getByRole('button', { name: '列印' }).click();
      await page.emulateMedia({ media: 'print' });
      await expect(report.getByRole('table', { name: /林老師/ }).getByText('17:15')).toBeVisible();
      expect(await report.locator('tbody tr').evaluate(el => getComputedStyle(el).display)).toBe('table-row');
      expect(diagnostics.mutations).toEqual([]);
    });
  }

  test('teacher can read their own monthly report without month confirmation actions', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await installAttendanceMocks(page, 'empty');
    await page.route('**/api/v1/teacher-attendance/monthly?**', route => route.fulfill({ json: {
      month_close: null, teachers: [{ teacher_id: 13, teacher_name: '許老師', days: [{ date: '2026-09-14', label: '09/14（一）', sign_in: '09:00' }], totals: {
        days_present: 0, minutes: 0, late_days: 0, missed_days: 0, anomaly_days: 0, corrected_days: 0,
      } }],
    } }));
    await page.goto('/pilot-mount.html?page=teacher&role=teacher');
    await page.locator('summary').filter({ hasText: '我的本月打卡紀錄' }).click();
    const report = page.getByRole('region', { name: /許老師.*我的月出勤表/ });
    await expect(report.getByRole('table', { name: /許老師/ })).toBeVisible();
    await expect(report.getByRole('button', { name: '確認本月出勤' })).toHaveCount(0);
    await expect(report.getByLabel('選擇老師')).toHaveCount(0);
  });

  test('teacher asks for a punch correction on a 375px phone and director answers it (#6558)', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await installAttendanceMocks(page, 'empty');
    const swipe = { id: 31, campus_id: 1, sign_in: '09:30', sign_out: '12:00' };
    const day = { date: '2026-09-14', label: '09/14（一）', sign_in: '09:30', sign_out: '21:00', minutes: 270, status: 'admin' };
    await page.route('**/api/v1/teacher-attendance/monthly?**', route => route.fulfill({ json: {
      month_close: null, closed_campus_ids: [],
      correction_requests: [{ teacher_signin_id: 32, status: 'rejected', decision_note: '監視器看到的時間跟打卡一樣，請再確認。'.repeat(4) }],
      teachers: [{ teacher_id: 13, teacher_name: '許老師', days: [{ ...day, swipes: [swipe, { ...swipe, id: 32, sign_in: '19:00', sign_out: '21:00' }] }], totals: { days_present: 1, minutes: 270, late_days: 0, missed_days: 0, anomaly_days: 0, corrected_days: 0 } }],
    } }));
    const writes = [];
    await page.route('**/teacher-attendance/**', route => {
      if (route.request().method() !== 'POST') return route.fallback();
      writes.push([new URL(route.request().url()).pathname, route.request().postDataJSON()]);
      return route.fulfill({ json: { ok: true } });
    });
    await page.goto('/pilot-mount.html?page=teacher&role=teacher');
    await page.locator('summary').filter({ hasText: '我的本月打卡紀錄' }).click();
    const report = page.getByRole('region', { name: /許老師.*我的月出勤表/ });
    await expect(report.getByText('更正被退回 19:00', { exact: false })).toBeVisible();
    for (const ask of await report.getByRole('button', { name: /^申請更正/ }).all()) {
      expect((await ask.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    await expectNoOverflow(page);
    await report.getByRole('table').screenshot({ path: path.join(outDir, 'teacher-correction-row-375.png') });
    await report.getByRole('button', { name: '申請更正 09:30' }).click();
    const dialog = page.getByRole('dialog', { name: '申請更正' });
    await dialog.getByLabel('正確的上班時間').fill('09:00');
    await dialog.getByLabel('原因').fill('到了忘記按');
    expect((await new AxeBuilder({ page }).include('[role="dialog"]').analyze()).violations).toEqual([]);
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await dialog.screenshot({ path: path.join(outDir, 'teacher-correction-dialog-375.png') });
    await dialog.getByRole('button', { name: '送出申請' }).click();
    await expect(dialog).toBeHidden();
    await expect(report.getByText('更正申請中 09:30')).toBeVisible();

    const waiting = [5, 6].map(id => ({
      id, teacher_name: 'InternationalTeacher'.repeat(3), date: '2026-09-14', reason: '到了以後忘記按上班，十分鐘後才想起來。'.repeat(3),
      sign_in_dt: '2026-09-14 09:30:00', sign_out_dt: null, requested_signin_dt: '2026-09-14 09:00:00', requested_signout_dt: '2026-09-14 18:00:00',
    }));
    await page.route('**/teacher-attendance/correction-requests?**', route => route.fulfill({ json: { data: waiting.slice(writes.length - 1) } }));
    await page.goto('/pilot-mount.html?page=attendance');
    await page.getByRole('tab', { name: '老師打卡' }).click();
    const section = page.getByRole('region', { name: /老師的更正申請/ });
    await expect(section.getByRole('listitem')).toHaveCount(2);
    await expect(section).toContainText('上班 09:30 → 09:00');
    await expect(section).toContainText('下班 未打卡 → 18:00');
    await expectTouchTargets(page);
    await expectNoOverflow(page);
    await section.screenshot({ path: path.join(outDir, 'director-correction-list-375.png') });
    await section.getByRole('button', { name: '核准' }).first().click();
    await expect(section.getByRole('listitem')).toHaveCount(1);
    await section.getByRole('button', { name: '退回' }).click();
    const reject = page.getByRole('dialog', { name: '退回更正申請' });
    await reject.getByLabel('退回原因').fill('監視器看是九點半');
    await reject.getByRole('button', { name: '退回' }).click();
    await expect(section).toHaveCount(0);
    // The section goes away with its dialog: the page behind must stay usable.
    await page.getByRole('tab', { name: '學生點名' }).click();
    await expect(page.getByRole('tabpanel', { name: '學生點名' })).toBeVisible();
    expect(writes).toEqual([
      ['/api/v1/teacher-attendance/31/correction-request', { requested_signin_dt: '2026-09-14 09:00', requested_signout_dt: '2026-09-14 12:00', reason: '到了忘記按' }],
      ['/api/v1/teacher-attendance/correction-requests/5/decide', { campus_id: 1, decision: 'approve' }],
      ['/api/v1/teacher-attendance/correction-requests/6/decide', { campus_id: 1, decision: 'reject', note: '監視器看是九點半' }],
    ]);
  });

  test('manual entry can select the last search result below the queue card', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await installAttendanceMocks(page, 'empty');
    await page.route('**/api/v1/students?**', route => route.fulfill({ json: {
      data: Array.from({ length: 8 }, (_, i) => ({ id: i + 1, name: `測試學生${i + 1}` })),
    } }));
    await page.goto('/pilot-mount.html?page=attendance');
    await page.getByText('+ 手動登記', { exact: true }).click();
    await page.getByRole('tab', { name: '系統外人員' }).click();
    const input = page.locator('#att-man-student');
    await input.fill('測試學生');
    await page.getByText('測試學生8（學生）', { exact: true }).click();
    await expect(input).toHaveAttribute('placeholder', '測試學生8（學生）');
  });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`teacher punch history refreshes when a record moves between page reads @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const { mutations } = await installAttendanceMocks(page, 'empty');
      const records = Array.from({ length: 51 }, (_, i) => ({
        id: i + 1, teacher_name: '測試老師' + (i + 1), teacher_id: i + 1, sign_in_dt: '2026-09-14 09:00:00',
      }));
      let moved = false, release;
      const delayed = new Promise(resolve => { release = resolve; });
      await page.route('**/api/v1/teacher-attendance/unclosed?**', route => route.fulfill({ json: { data: moved ? [] : [records[0]] } }));
      await page.route('**/api/v1/teacher-attendance?**', async route => {
        const current = Number(new URL(route.request().url()).searchParams.get('page'));
        if (current === 2) {
          moved = true;
          await delayed;
        }
        const data = moved ? records.slice(1) : records;
        return route.fulfill({ json: { days: [], total: data.length, current_page: current,
          last_page: moved ? 1 : 2, data: data.slice((current - 1) * 50, current * 50),
        } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      await history.getByRole('button', { name: '載入更多打卡紀錄' }).click();
      const unclosed = page.getByRole('region', { name: /需要補卡的未簽退/ });
      await expect(history.getByRole('button', { name: '補卡' }).first()).toBeDisabled();
      await expect(unclosed.getByRole('button', { name: '補卡' })).toBeDisabled();
      await expect(page.getByRole('dialog')).toHaveCount(0);
      release();
      await expect(history.getByRole('status')).toHaveText('打卡紀錄已變更，請重新載入完整清單。');
      await expect(history.getByRole('button', { name: '補卡' }).first()).toBeDisabled();
      await expect(unclosed.getByRole('button', { name: '補卡' })).toBeDisabled();
      await history.getByRole('button', { name: '重新載入打卡紀錄' }).click();
      await expect(history.getByText('測試老師51', { exact: true })).toBeVisible();
      await expect(history.getByText('測試老師1', { exact: true })).toHaveCount(0);
      await expect(history.locator('tbody tr')).toHaveCount(50);
      expect(mutations).toEqual([]);
    });

    test(`teacher punch history rejects an overlapping page with an unchanged total @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const { mutations } = await installAttendanceMocks(page, 'empty');
      const rows = [1, 2].map(id => ({ id, teacher_id: id, teacher_name: '老師' + id, sign_in_dt: '2026-09-14 09:00:00' }));
      await page.route('**/api/v1/teacher-attendance?**', route => {
        const pageNumber = Number(new URL(route.request().url()).searchParams.get('page'));
        return route.fulfill({ json: { data: pageNumber === 1 ? rows : [rows[1]], days: [], current_page: pageNumber, last_page: 2, total: 3 } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      await history.getByRole('button', { name: '載入更多打卡紀錄' }).click();
      await expect(history.getByRole('button', { name: '重新載入打卡紀錄' })).toBeVisible();
      await expect(history.locator('tbody tr')).toHaveCount(2);
      await expect(history.getByRole('button', { name: '補卡' }).first()).toBeDisabled();
      expect(mutations).toEqual([]);
    });

    test(`teacher punch history loads later pages and ignores a previous date @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const { mutations } = await installAttendanceMocks(page, 'empty');
      const secondDate = '2026-09-08';
      const thirdDate = '2026-09-07';
      const firstRows = Array.from({ length: 50 }, (_, i) => ({
        id: i + 1, teacher_id: i + 1, teacher_name: '合成老師' + (i + 1), sign_in_dt: '2026-09-14 09:00:00',
      }));
      const last = { ...firstRows[0], id: 51, teacher_id: 51, teacher_name: '最後一位老師' };
      let attempts = 0, release;
      const delayed = new Promise(resolve => { release = resolve; });
      const stale = req => {
        const query = new URL(req.url()).searchParams;
        return query.get('page') === '2' && query.get('date') === secondDate;
      };
      await page.route('**/api/v1/teacher-attendance?**', async route => {
        const query = new URL(route.request().url()).searchParams;
        expect(query.get('campus_id')).toBe('1');
        const current = Number(query.get('page'));
        if (stale(route.request())) await delayed;
        else if (current === 2 && ++attempts === 1) return route.fulfill({ status: 503, json: {} });
        const empty = query.get('date') === thirdDate;
        return route.fulfill({ json: { current_page: current, last_page: empty ? 1 : 2,
          total: empty ? 0 : 51, data: empty ? [] : (current === 1 ? firstRows : [last]), days: [],
        } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      await expect(history.locator('summary')).toContainText('51 筆');
      const more = history.getByRole('button', { name: '載入更多打卡紀錄' });
      await more.click();
      await expect(history.getByRole('alert')).toContainText('無法載入');
      await expect(history.locator('tbody tr')).toHaveCount(50);
      const retry = history.getByRole('button', { name: '重新載入更多紀錄' });
      await retry.focus();
      await retry.press('Enter');
      const lastRow = history.getByRole('row').filter({ hasText: last.teacher_name });
      await expect(lastRow).toBeFocused();
      await expect(history.locator('tbody tr')).toHaveCount(51);
      await expect(more).toHaveCount(0);
      await history.getByLabel('查詢老師打卡日期').fill(secondDate);
      const started = page.waitForRequest(stale);
      await more.click();
      await started;
      await history.getByLabel('查詢老師打卡日期').fill(thirdDate);
      await expect(history.getByText('所選日期無老師打卡紀錄')).toBeVisible();
      const finished = page.waitForEvent('requestfinished', stale);
      release();
      await finished;
      await expect(history.locator('summary')).toContainText(thirdDate + ' · 0 筆');
      await expect(history.locator('tbody tr')).toHaveCount(0);
      expect(mutations).toEqual([]);
    });

    test(`correcting a later punch restores the loaded pages and the same record @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await installAttendanceMocks(page, 'empty');
      const reads = [], writes = [];
      await page.route('**/api/v1/teacher-attendance?**', route => {
        const current = Number(new URL(route.request().url()).searchParams.get('page'));
        reads.push(current);
        return route.fulfill({ json: { current_page: current, total: 3, last_page: 3, days: [], data: [{
          id: current, teacher_id: current, teacher_name: '合成老師' + current, sign_in_dt: '2026-09-14 09:00:00',
        }] } });
      });
      await page.route('**/api/v1/teacher-attendance/*/adjust', r => {
        writes.push(new URL(r.request().url()).pathname);
        return r.fulfill({ json: { success: true } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      const more = history.getByRole('button', { name: '載入更多打卡紀錄' });
      await more.click();
      const trigger = history.getByRole('row').filter({ hasText: '合成老師2' }).getByRole('button', { name: '補卡' });
      await trigger.click();
      const dialog = page.getByRole('dialog', { name: '補卡', exact: true });
      await dialog.getByLabel('補卡原因', { exact: false }).fill('更正簽到');
      await dialog.getByRole('button', { name: '確認補卡' }).click();
      await expect(dialog).toBeHidden();
      await expect(trigger).toBeFocused();
      await expect(trigger).toBeInViewport({ ratio: 1 });
      await expect(history.locator('tbody tr')).toHaveCount(2);
      await expect(more).toBeVisible();
      expect(writes).toEqual(['/api/v1/teacher-attendance/2/adjust']);
      expect(reads).toEqual([1, 2, 1, 2]);
    });

    test(`teacher daily summary shows the selected day's people and readable names @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installAttendanceMocks(page, 'empty');
      const name = 'AlexandraMontgomery'.repeat(4);
      await page.route('**/api/v1/teacher-attendance?**', route => {
        const date = new URL(route.request().url()).searchParams.get('date');
        const days = [
          { teacher_id: 21, teacher_name: name, sign_in: '09:00', status: 'admin' },
          { teacher_id: 22, teacher_name: '歐陽美玲', sign_in: '10:05', status: 'admin' },
          { teacher_id: 23, teacher_name: '甲老師', sign_in: null, status: 'missed' },
          { teacher_id: 24, teacher_name: '乙老師', sign_in: null, anomaly: true, note: '只刷一次 18:35', status: 'admin' },
        ];
        const data = [[21, '09:00'], [22, '10:05'], [21, '15:00'], [24, '18:35']].map(([teacher_id, time], i) => ({
          id: 90 + i, teacher_id, sign_in_dt: date + ' ' + time + ':00',
        }));
        return route.fulfill({ json: { days, data } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      await history.getByLabel('查詢老師打卡日期').fill('2026-09-08');
      const summary = page.locator('details').filter({ has: page.locator('summary').filter({ hasText: '查看2026-09-08打卡摘要' }) });
      await summary.locator('summary').click();
      await expect(summary.locator('summary')).toContainText('到班 3 · 行政出勤 3 · 缺卡 1');
      const list = summary.getByRole('list', { name: '行政出勤名單' });
      const row = list.getByRole('listitem').filter({ hasText: name });
      await expect(row).toContainText('09:00');
      await expect(list.getByRole('listitem').filter({ hasText: '乙老師' })).toContainText('只刷一次 18:35');
      expect(await row.evaluate(el => [...el.children].every(child => child.scrollWidth <= child.clientWidth + 1 && child.getBoundingClientRect().right <= innerWidth))).toBe(true);
      expect((await new AxeBuilder({ page }).include('details:has([aria-label="行政出勤名單"])').analyze()).violations).toEqual([]);
    });

    test(`manual registration clears the previous branch's student @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const { mutations } = await installAttendanceMocks(page, 'empty');
      await page.route('**/api/v1/students?**', route => {
        const branch = new URL(route.request().url()).searchParams.get('branch_id');
        const student = branch === '1' ? { id: 21, name: '甲生' } : { id: 22, name: '乙生' };
        return route.fulfill({ json: { data: [student] } });
      });
      await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
      const form = page.locator('[data-guide="attendance-manual"]');
      await form.locator('summary').click();
      await form.getByRole('tab', { name: '系統外人員' }).click();
      const input = form.locator('#att-man-student');
      await input.fill('甲生');
      await form.getByText('甲生（學生）', { exact: true }).click();
      await page.getByRole('button', { name: '切換至分校二' }).click();
      const submit = form.getByRole('button', { name: '登記', exact: true });
      await submit.click();
      await expect(form.getByRole('status')).toHaveText('請選擇人員');
      expect(mutations).toEqual([]);
      await input.fill('乙生');
      await form.getByText('乙生（學生）', { exact: true }).click();
      await submit.click();
      await expect(form.getByRole('status')).toContainText('已登記');
      expect(mutations).toHaveLength(1);
      expect(mutations[0].body.PersonID).toBe(22);
    });

    for (const moved of [false, true]) {
      test(`manual registration keeps the latest student's courses after retry (move ${moved}) @${width}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        const { mutations } = await installAttendanceMocks(page, 'empty', moved);
        await page.route('**/api/v1/students?**', route => route.fulfill({ json: { data: [
          { id: 21, name: '甲生' }, { id: 22, name: '乙生' },
        ] } }));
        let releaseFirst;
        const delayed = new Promise(resolve => { releaseFirst = resolve; });
        let attempts = 0;
        const firstCourse = req => new URL(req.url()).searchParams.get('student_id') === '21';
        await page.route('**/api/v1/student-classes?**', async route => {
          if (firstCourse(route.request())) {
            await delayed;
            return route.fulfill({ json: { data: [{ id: 81, subject_name: '甲數學' }] } });
          }
          if (++attempts === 1) return route.fulfill({ status: 503, json: {} });
          return route.fulfill({ json: { data: [{ id: 82, subject_name: '乙數學' }] } });
        });
        await page.goto('/pilot-mount.html?page=attendance');
        const form = page.locator('[data-guide="attendance-manual"]');
        await form.locator('summary').click();
        const choose = async name => {
          await form.locator('#att-dir-student').fill(name);
          await form.getByText(name + '（學生）', { exact: true }).click();
        };
        const started = page.waitForRequest(firstCourse);
        await choose('甲生');
        await started;
        await choose('乙生');
        await expect(form.getByRole('alert')).toContainText('無法載入');
        await form.getByRole('button', { name: '重新載入課程' }).click();
        const course = form.locator('#att-dir-course');
        await course.selectOption('82');
        const finished = page.waitForEvent('requestfinished', firstCourse);
        releaseFirst();
        await finished;
        await expect(course).toHaveValue('82');
        await expect(course.locator('option[value="81"]')).toHaveCount(0);
        await form.locator('#att-dir-date').fill('2026-09-14');
        await form.locator('#att-dir-start').fill('10:00');
        await form.locator('#att-dir-end').fill('11:00');
        const status = width === 390 ? 'leave' : 'present';
        await form.locator('#att-dir-status').selectOption(status);
        await form.getByRole('button', { name: '補建並點名' }).click();
        await expect(form.getByRole('status')).toContainText(moved ? '已依共用方案的實際授課科目完成點名' : '已補建堂次並完成點名');
        expect(mutations).toEqual([{ path: '/api/v1/attendance', method: 'POST', body: {
          StudentID: 22, StudentClassID: 82, SessionDate: '2026-09-14', StartTime: '10:00', EndTime: '11:00',
          Status: status, Memo: '', mark_mode: 'arrival',
        } }]);
      });
    }
  }

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`director can complete manual registration without rotating @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const diagnostics = await installAttendanceMocks(page, 'empty');
      await page.route('**/api/v1/students?**', r => r.fulfill({ json: { data: [{ id: 21, name: '陳希安' }] } }));
      const size = width < 768 ? 'large' : 'standard';
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), size);
      await page.goto('/pilot-mount.html?page=attendance');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const form = page.locator('[data-guide="attendance-manual"]');
      await form.locator('summary').click();
      const system = form.getByRole('tab', { name: '已排課程學生' });
      await form.getByRole('button', { name: '補建並點名' }).click();
      await expect(form.getByRole('status')).toHaveText('請選擇學生與課程');
      await system.focus();
      await system.press('End');
      const external = form.getByRole('tabpanel', { name: '系統外人員' });
      await expect(external).toBeVisible();
      await external.locator('#att-man-student').fill('陳希安');
      await external.getByText('陳希安（學生）', { exact: true }).click();
      await expect(external.locator('#att-man-student')).toHaveAttribute('placeholder', '陳希安（學生）');
      await expect(external.getByText('陳希安（學生）', { exact: true })).toHaveCount(0);
      await external.getByLabel('日期').fill('2026-09-14');
      await external.getByLabel('時間').fill('10:30');
      await external.getByLabel('備註').fill('合成驗收');
      await external.getByLabel('備註').blur();
      await expect(external.getByLabel('狀態').locator('option:checked')).toHaveText('到班');
      // Chromium can rasterize the native select's two glyphs differently between workers.
      await expect(form).toHaveScreenshot(`attendance-manual-${width}.png`, { animations: 'disabled', maxDiffPixels: 160 });
      for (const control of await form.locator('summary, button:visible, input:visible, select:visible').all()) {
        const box = await control.boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      }
      const a11y = await new AxeBuilder({ page }).include('[data-guide="attendance-manual"]').analyze();
      expect(a11y.violations).toEqual([]);
      expect(diagnostics.mutations).toEqual([]);
      await external.getByLabel('狀態').selectOption('late');
      await external.getByRole('button', { name: '登記', exact: true }).click();
      await expect(form.getByRole('status')).toContainText('已登記');
      expect(diagnostics.mutations).toEqual([{ path: '/api/v1/attendance', method: 'POST', body: {
        PersonType: 'student', PersonID: 21, SignInDT: '2026-09-14 10:30:00', Status: 'late', Memo: '合成驗收',
      } }]);
      await page.goto('/pilot-mount.html?page=attendance&role=teacher');
      await expect(page.getByRole('region', { name: '學生點名' })).toBeVisible();
      await expect(form).toHaveCount(0);
    });
  }

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`individual attendance actions remain reachable at large text @${width}`, async ({ page }) => {
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        document.documentElement.dataset.textSize = 'large';
      });
      const diagnostics = await openAttendance(page, 'normal', { width, height });
      const controls = page.getByRole('group', { name: '測試學生甲點名狀態' });
      await expect(controls).toBeVisible();
      const labels = ['到班', '遲到', '請假'];
      await expect(controls.getByRole('button')).toHaveText([...labels, '']);
      await expect(controls.getByText('缺席', { exact: true })).toHaveCount(0);
      await expect(controls.locator('[aria-pressed="true"]')).toHaveCount(0);
      await expect(controls).toHaveScreenshot(`attendance-status-${width}.png`, { animations: 'disabled', maxDiffPixels: 10 });
      for (const label of labels) {
        const button = controls.getByRole('button', { name: label, exact: true });
        await button.click();
        await expect(controls.locator('[aria-pressed="true"]')).toHaveText(label);
        const box = await button.boundingBox();
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      }
      await expect(page.getByRole('button', { name: '回報出入', exact: true })).toBeVisible();
      const more = controls.getByRole('button', { name: '更多點名狀態' });
      expect((await more.boundingBox()).width).toBeGreaterThanOrEqual(44);
      expect((await more.boundingBox()).height).toBeGreaterThanOrEqual(44);
      await more.press('Enter');
      const absent = page.getByRole('menuitem', { name: /缺席/ });
      await expect(absent).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(more).toBeFocused();
      await expect(controls.locator('[aria-pressed="true"]')).toHaveText('請假');
      await more.click();
      await absent.click();
      await expect(controls.locator('[aria-pressed="true"]')).toHaveText('缺席');
      await expect(page.getByRole('checkbox', { name: '全選', exact: true })).toBeDisabled();
      await controls.getByRole('button', { name: '到班', exact: true }).click();
      await expect(controls.locator('[aria-pressed="true"]')).toHaveText('到班');
      await expect(page.getByRole('checkbox', { name: '全選', exact: true })).toBeEnabled();
      await expect(page.getByRole('checkbox', { name: '全選', exact: true })).not.toBeChecked();
      const a11y = await new AxeBuilder({ page }).include('[role="group"][aria-label$="點名狀態"]').analyze();
      expect(a11y.violations).toEqual([]);
      expect(diagnostics.mutations).toEqual([]);
      await expectNoOverflow(page);
    });
  }

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`delete attendance dialog validates the reason and restores focus in portrait @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await installAttendanceMocks(page, 'empty');
      const writes = [];
      const record = { id: 42, person_name: 'LongStudentName'.repeat(8), Status: 'present', status_label: '到班', record_source: 'manual' };
      let finishRefresh;
      const refreshed = new Promise(resolve => { finishRefresh = resolve; });
      await page.route('**/api/v1/attendance?**', async route => {
        if (writes.length) await refreshed;
        return route.fulfill({ json: { data: writes.length ? [] : [record] } });
      });
      await page.route('**/api/v1/attendance/42', route => {
        writes.push([route.request().method(), route.request().postDataJSON()]);
        return route.fulfill({ json: {} });
      });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.goto('/pilot-mount.html?page=attendance&role=director');
      const trigger = page.getByRole('button', { name: '刪除此記錄' });
      await trigger.click();
      const dialog = page.getByRole('dialog', { name: '確認刪除出缺勤紀錄' });
      const reason = dialog.getByRole('textbox', { name: /刪除原因/ });
      const confirm = dialog.getByRole('button', { name: '確認刪除' });
      await expect(reason).toBeFocused();
      await expect(confirm).toBeDisabled();
      await reason.fill(' 誤 ');
      await expect(confirm).toBeDisabled();
      await dialog.getByRole('button', { name: '取消' }).click();
      await expect(trigger).toBeFocused();
      expect(writes).toEqual([]);
      await trigger.click();
      await expect(reason).toHaveValue('');
      await reason.fill('  誤刷  ');
      expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await confirm.click({ trial: true });
      const box = await confirm.boundingBox();
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(width);
      expect(box.height).toBeGreaterThanOrEqual(44);
      await confirm.click();
      await expect(dialog).toBeHidden();
      const statusFilter = page.getByRole('combobox', { name: '依出缺勤狀態篩選' });
      try {
        await expect(statusFilter).toBeFocused();
      } finally {
        finishRefresh();
      }
      await expect(trigger).toHaveCount(0);
      await expect(statusFilter).toBeFocused();
      expect(writes).toEqual([['DELETE', { void_reason: '誤刷' }]]);
    });

    test(`convert self-study in portrait keeps the current student's course and sends one confirmation @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installAttendanceMocks(page, 'empty');
      const records = ['甲同學', '乙同學'].map((person_name, i) => ({
        id: 41 + i, StudentID: 71 + i, person_name, Status: 'present', Memo: 'self_study',
      }));
      const writes = [];
      let finishFirst, signalFirst;
      const firstResponse = new Promise(resolve => { finishFirst = resolve; });
      const firstStarted = new Promise(resolve => { signalFirst = resolve; });
      await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: { data: writes.length ? [] : records } }));
      await page.route('**/api/v1/student-classes?student_id=*', async route => {
        if (route.request().url().endsWith('=71')) {
          signalFirst();
          await firstResponse;
          return route.fulfill({ json: { data: [{ ID: 1, subject_name: '甲的課程', remaining_sessions: 1 }] } });
        }
        return route.fulfill({ json: { data: [
          { ID: 8, subject_name: '已滿課程', remaining_sessions: 0 },
          { ID: 9, subject_name: 'InternationalMathematics'.repeat(5), remaining_sessions: 2 },
        ] } });
      });
      await page.route('**/api/v1/attendance/*/convert-to-attended', route => {
        writes.push([new URL(route.request().url()).pathname, route.request().method(), route.request().postDataJSON()]);
        return route.fulfill({ json: { remaining_sessions: 1 } });
      });
      await page.goto('/pilot-mount.html?page=attendance&role=director');
      const trigger = name => page.getByRole('row').filter({ hasText: name }).getByRole('button', { name: '轉換為到班' });
      const dialog = page.getByRole('dialog', { name: '將自修轉換為到班' });
      await trigger('甲同學').click();
      await firstStarted;
      await dialog.getByRole('button', { name: '取消' }).click();
      await expect(trigger('甲同學')).toBeFocused();
      expect(writes).toEqual([]);
      await trigger('乙同學').click();
      const course = dialog.getByRole('radio', { name: /InternationalMathematics/ });
      await expect(course).toBeVisible();
      const firstFinished = page.waitForEvent('requestfinished', req => req.url().endsWith('student_id=71'));
      finishFirst();
      await firstFinished;
      await expect(dialog.getByRole('radio', { name: /已滿課程/ })).toBeDisabled();
      const confirm = dialog.getByRole('button', { name: '確認轉換' });
      await expect(confirm).toBeDisabled();
      await course.check();
      await expect(dialog.getByText(/轉換後將自動扣除一堂/)).toBeVisible();
      expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await confirm.click();
      await expect(dialog).toBeHidden();
      expect(writes).toEqual([['/api/v1/attendance/42/convert-to-attended', 'POST', { student_class_id: 9 }]]);
      await expect(page.getByRole('combobox', { name: '依出缺勤狀態篩選' })).toBeFocused();
    });
  }

  for (const [width, height, role] of [[390, 844, 'teacher'], [402, 874, 'director'], [1280, 900, 'director']]) {
    test(`attendance history shows every field and permitted action in portrait @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      const diagnostics = await installAttendanceMocks(page, 'empty');
      const attendance = {
        id: 42, person_name: longSession.student_name, subject_name: 'InternationalMathematicsProgramme'.repeat(2), teacher_name: '林老師',
        campus_name: '測試分校', SignInDT: '2026-09-14 09:00:00', SignOutDT: '2026-09-14 10:00:00',
        Status: 'present', status_label: '到班', record_source: 'manual', recorded_by_name: '測試登記人',
      };
      await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: attendancePage([attendance]) }));
      const size = width < 768 ? 'large' : 'standard';
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), size);
      await page.goto(`/pilot-mount.html?page=attendance&role=${role}`);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const section = page.getByRole('region', { name: '出缺勤紀錄' });
      const row = section.getByRole('row').filter({ hasText: attendance.person_name });
      await expect(row.getByRole('cell')).toHaveCount(9);
      await row.scrollIntoViewIfNeeded();
      for (const cell of await row.getByRole('cell').all()) {
        const box = await cell.boundingBox();
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
        expect(await cell.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      }
      await expect(row.getByRole('button', { name: '刪除此記錄' })).toHaveCount(role === 'director' ? 1 : 0);
      await row.getByRole('button', { name: '修改' }).click();
      await row.getByLabel(`${attendance.person_name} 點名狀態`).selectOption('late');
      await row.getByRole('button', { name: '取消' }).click();
      await expect(row).toContainText('到班');
      const filter = section.getByLabel('依出缺勤狀態篩選');
      await filter.selectOption('absent');
      await expect(section.getByText('今日沒有符合篩選的紀錄')).toBeVisible();
      await expect(section).not.toContainText('尚無出缺勤');
      await filter.selectOption('');
      await expect(row).toBeVisible();
      const a11y = await new AxeBuilder({ page }).include('[data-guide="attendance-records"]').analyze();
      expect(a11y.violations).toEqual([]);
      await expectNoOverflow(page);
      expect(diagnostics.mutations).toEqual([]);
    });
  }

  for (const [width, height, role] of [[390, 844, 'teacher'], [402, 874, 'director']]) {
    test(`editing a past attendance status preserves the row through cancellation and retry @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.clock.install();
      await installAttendanceMocks(page, 'empty');
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const record = { id: 42, person_name: '測試學生', Status: 'present', status_label: '到班',
        SignInDT: '2026-09-14 09:00:00', ClassSessionID: 71, StudentClassID: 81, record_source: 'manual' };
      const writes = [];
      await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: { data: [record] } }));
      await page.route('**/api/v1/schedules/retro-leave', route => {
        writes.push(route.request().postDataJSON());
        if (writes.length === 1) return route.fulfill({ status: 503, json: { message: '服務暫停' } });
        Object.assign(record, { Status: 'leave', status_label: '請假' });
        return route.fulfill({ json: {} });
      });
      await page.goto(`/pilot-mount.html?page=attendance&role=${role}`);
      const section = page.getByRole('region', { name: '出缺勤紀錄' });
      const row = section.getByRole('row').filter({ hasText: record.person_name });
      const edit = row.getByRole('button', { name: '修改' });
      await edit.click();
      const select = row.getByRole('combobox');
      await expect(select).toBeFocused();
      await row.getByRole('button', { name: '取消' }).click();
      await expect(edit).toBeFocused();
      await edit.click();
      expect((await select.boundingBox()).height).toBeGreaterThanOrEqual(44);
      await select.selectOption('leave');
      const save = row.getByRole('button', { name: '儲存', exact: true });
      await save.click();
      const dialog = page.getByRole('alertdialog', { name: '將已到班紀錄改為補請假？' });
      await expect(dialog).toContainText('沖回堂數');
      await expect(dialog).toContainText('月結課程維持原日期區間');
      await expect(dialog.getByRole('button', { name: '取消' })).toBeFocused();
      await page.clock.fastForward(31000);
      await expect(dialog.getByRole('button', { name: '確認補請假' })).toBeInViewport({ ratio: 1 });
      await dialog.getByRole('button', { name: '取消' }).click();
      await expect(select).toHaveValue('leave');
      await expect(save).toBeFocused();
      expect(writes).toEqual([]);
      await save.click();
      await dialog.getByRole('button', { name: '確認補請假' }).click();
      await expect(row.getByRole('alert')).toContainText('請假失敗');
      await expect(select).toHaveValue('leave');
      await expect(save).toBeFocused();
      await save.click();
      await dialog.getByRole('button', { name: '確認補請假' }).click();
      await expect(role === 'teacher' ? row.getByText('取消請假請洽主任') : row.getByRole('button', { name: '取消請假' })).toBeFocused();
      await expect(row).toContainText('請假');
      const payload = { class_session_id: 71, student_course_id: 81, session_date: '2026-09-14', reason: '出缺勤頁補請假' };
      expect(writes).toEqual([payload, payload]);
      await expectNoOverflow(page);
    });
  }

  for (const width of [390, 402]) {
    test(`cancel a linked attendance leave from its record in portrait @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: width === 390 ? 844 : 874 });
      await installAttendanceMocks(page, 'empty');
      const record = { id: 42, person_name: '測試學生', Status: 'excused', status_label: '請假',
        SignInDT: '2026-09-14 09:00:00', ClassSessionID: 71, record_source: 'manual' };
      let active = true;
      const writes = [];
      await page.route('**/api/v1/attendance?**', route => route.fulfill(active ? { json: { data: [record] } } : { status: 500, json: {} }));
      await page.route('**/api/v1/schedules/undo-leave-by-session', route => {
        writes.push(route.request().postDataJSON());
        if (writes.length === 1) return route.fulfill({ status: 422, json: { message: '後續堂次已有上課紀錄' } });
        active = false;
        return route.fulfill({ json: { message: '已取消請假，請核對堂數。', warning: 'tail_missing', class_sessions: [{ id: 71, Status: 'scheduled' }] } });
      });
      await page.goto('/pilot-mount.html?page=attendance&role=director');
      const section = page.getByRole('region', { name: '出缺勤紀錄' });
      const undo = section.getByRole('button', { name: '取消請假' });
      await undo.click();
      const dialog = page.getByRole('alertdialog', { name: '取消這堂課的請假？' });
      await expect(dialog).toContainText(record.person_name);
      for (const [size, font] of [['standard', '17px'], ['medium', '18px'], ['large', '19px']]) {
        await page.locator('html').evaluate((root, size) => root.dataset.textSize = size, size);
        await expect(dialog.getByTestId('confirm-dialog-message')).toHaveCSS('font-size', font);
        await expect(dialog.getByRole('button', { name: '確認取消請假' })).toHaveCSS('font-size', font);
        expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      }
      await expect(dialog.getByRole('button', { name: '取消', exact: true })).toBeFocused();
      await dialog.getByRole('button', { name: '取消', exact: true }).click();
      await expect(undo).toBeFocused();
      expect(writes).toEqual([]);
      await undo.click();
      await dialog.getByRole('button', { name: '確認取消請假' }).click();
      await expect(section.getByRole('alert')).toContainText('後續堂次已有上課紀錄');
      await undo.click();
      await dialog.getByRole('button', { name: '確認取消請假' }).click();
      await expect(section.getByRole('status')).toContainText('請核對堂數');
      await expect(undo).toHaveCount(0);
      await expect(section.getByLabel('依出缺勤狀態篩選')).toBeFocused();
      expect(writes).toEqual([{ class_session_id: 71 }, { class_session_id: 71 }]);
      await expectNoOverflow(page);
    });
  }

  for (const width of [390, 1280]) {
    test(`leave undo reports the blocking lesson before confirmation @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 844 });
      const { mutations } = await installAttendanceMocks(page, 'empty');
      const record = { id: 42, ClassSessionID: 71, person_name: '測試學生', Status: 'leave', status_label: '請假' };
      const previews = [];
      await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: { data: [record] } }));
      await page.route('**/api/v1/schedules/leave-cascade-preview', route => {
        previews.push(route.request().postDataJSON());
        return route.fulfill({ status: 422, json: {
          code: 'undo_leave_blocked', message: '後續堂次 2026-12-22 16:00 已有點名紀錄，無法自動取消請假。請保留原紀錄，交由總部核對。',
        } });
      });
      await page.goto('/pilot-mount.html?page=attendance&role=director');
      const row = page.getByRole('row').filter({ hasText: record.person_name });
      const undo = row.getByRole('button', { name: '取消請假' });
      await expect(undo).toBeVisible();
      expect(previews).toEqual([]);
      await undo.click();
      await expect(row.getByRole('alert')).toContainText('2026-12-22 16:00');
      await expect(page.getByRole('alertdialog')).toHaveCount(0);
      await expect(row.getByRole('button', { name: '填寫核對需求' })).toBeVisible();
      expect(previews).toEqual([{ action: 'undo_leave', class_session_id: 71 }]);
      expect(mutations).toEqual([]);
      await expectNoOverflow(page);
    });
  }

  for (const failureFirst of [false, true]) {
    test(`parallel leave cancellations keep the failed row's error after refresh (failureFirst=${failureFirst})`, async ({ page }) => {
      await installAttendanceMocks(page, 'empty');
      const rows = ['甲生', '乙生'].map((name, i) => ({
        id: 41 + i, ClassSessionID: 71 + i, Status: 'leave', person_name: name, status_label: '請假',
      }));
      const pending = new Map();
      let removed = false;
      await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: { data: removed ? [{ ...rows[1], person_name: '乙生（更新）' }] : rows } }));
      await page.route('**/api/v1/schedules/undo-leave-by-session', route => {
        pending.set(route.request().postDataJSON().class_session_id, route);
      });
      await page.goto('/pilot-mount.html?page=attendance&role=director');
      const table = page.getByRole('table', { name: '出缺勤紀錄' });
      for (const row of rows) {
        await table.getByRole('row').filter({ hasText: row.person_name }).getByRole('button', { name: '取消請假' }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: '確認取消請假' }).click();
        await expect.poll(() => pending.has(row.ClassSessionID)).toBe(true);
      }
      const failed = table.getByRole('row').filter({ hasText: '乙生' });
      const rejectSecond = async () => {
        await pending.get(72).fulfill({ status: 422, json: { message: '後續堂次已上課' } });
        await expect(failed.getByRole('button')).toBeEnabled();
      };
      if (failureFirst) await rejectSecond();
      removed = true;
      const refreshed = page.waitForResponse(response => response.url().includes('/api/v1/attendance?'));
      await pending.get(71).fulfill({ json: { message: '第一筆已取消', class_sessions: [{ id: 71, Status: 'scheduled' }] } });
      await (await refreshed).finished();
      await expect(failed).toContainText('乙生（更新）');
      await expect(table.getByRole('row').filter({ hasText: '甲生' })).toHaveCount(0);
      if (!failureFirst) await rejectSecond();
      await expect(failed.getByRole('alert')).toContainText('後續堂次已上課');
      await expect(failed.getByRole('button', { name: '取消請假' })).toBeEnabled();
    });
  }

  test('keeps supplemental leave and all remaining lessons after a mark shifts a full page', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const { mutations } = await installAttendanceMocks(page, 'empty');
    const reads = [];
    let release;
    const waiting = new Promise(resolve => { release = resolve; });
    await page.route('**/api/v1/attendance?**', route => {
      const day = new URL(route.request().url()).searchParams.get('date');
      const rows = [
        { id: 42, ClassSessionID: 71, Status: 'present', person_name: '已到班學生' },
        { id: -72, ClassSessionID: 72, Status: 'leave', person_name: '已請假學生', retro_leave_without_sign_in: false },
      ];
      return route.fulfill({ json: {
        data: rows.map(r => ({ ...r, SignInDT: day + ' 08:00:00' })),
        per_page: 200, current_page: 1, last_page: 1, total: 1,
      } });
    });
    await page.route('**/api/v1/attendance/ended-sessions?**', async route => {
      const params = new URL(route.request().url()).searchParams;
      const current = Number(params.get('page'));
      reads.push(current);
      if (reads.length === 2) await waiting;
      const queue = Array.from({ length: 60 }, (_, i) => ({
        ...longSession, session_date: params.get('end_date'), id: i + 101, class_session_id: i + 101,
        student_name: '核對' + (i + 101), session_status: 'completed',
      })).slice(mutations.length);
      return route.fulfill({ json: {
        data: queue.slice((current - 1) * 50, current * 50), total: queue.length,
        per_page: 50, current_page: current, last_page: 2,
      } });
    });
    await page.goto('/pilot-mount.html?page=attendance&role=director');
    await expect(page.locator('summary').filter({ hasText: '今日點名摘要' })).toContainText('已點名 2');
    const section = page.getByRole('region', { name: /待補點名/ });
    const choices = section.locator('select');
    await expect(choices).toHaveCount(50);
    await choices.nth(1).selectOption('late');
    await choices.first().selectOption('absent');
    await section.getByRole('button', { name: '補登', exact: true }).first().click();
    await expect(choices).toHaveCount(49);
    const load = section.getByRole('button', { name: '載入更多' });
    await load.scrollIntoViewIfNeeded();
    const before = await page.evaluate(() => window.scrollY);
    try {
      await load.click();
      await expect(section.getByRole('button', { name: '載入中…' })).toBeDisabled();
      await expect(choices).toHaveCount(49);
      await expect(choices.first()).toHaveValue('late');
      await expect(section.getByRole('button', { name: '補登', exact: true }).first()).toBeDisabled();
      await expect(section).toContainText('已補登：核對101');
      expect(await page.evaluate(() => window.scrollY)).toBe(before);
    } finally { release(); }
    await expect(choices).toHaveCount(59);
    await expect(section).toContainText('已補登：核對101');
    expect(await page.evaluate(() => window.scrollY)).toBe(before);
    expect(await choices.evaluateAll(nodes => nodes.map(n => n.getAttribute('aria-label'))))
      .toEqual(Array.from({ length: 59 }, (_, i) => '核對' + (i + 102) + ' 補登點名狀態'));
    await expect(choices.first()).toHaveValue('late');
    await expect(choices.nth(49)).toHaveValue('');
    expect(reads).toEqual([1, 1, 2]);
    expect(mutations).toEqual([expect.objectContaining({
      path: '/api/v1/attendance', method: 'POST', body: expect.objectContaining({ ClassSessionID: 101, Status: 'absent' }),
    })]);
  });

  test('projected ordinary leave remains reversible beside an adjusted leave', async ({ page }) => {
    await installAttendanceMocks(page, 'empty');
    const rows = [false, true].map((adjusted, index) => ({
      id: -(71 + index), ClassSessionID: 71 + index, Status: 'leave',
      status_label: adjusted ? '補請假' : '請假', retro_leave_without_sign_in: adjusted,
      person_name: adjusted ? '補請假學生' : '普通請假學生',
    }));
    await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: { data: rows } }));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=attendance&role=director');
    const records = page.getByRole('table', { name: '出缺勤紀錄' });
    const adjusted = records.getByRole('row').filter({ hasText: '補請假學生' });
    await expect(adjusted).toContainText('原點名紀錄已作廢');
    await expect(adjusted.getByRole('button')).toHaveCount(0);
    await records.getByRole('row').filter({ hasText: '普通請假學生' }).getByRole('button', { name: '取消請假' }).click();
    await expect(page.getByRole('alertdialog')).toContainText('普通請假學生');
    await expectNoOverflow(page);
  });

  test('leave undo stays locked across campuses and discards a stale makeup reload', async ({ page }) => {
    await installAttendanceMocks(page, 'empty');
    const record = { id: 42, person_name: '測試請假', Status: 'leave', status_label: '請假', ClassSessionID: 71 };
    let releasePost, releaseRead, removed = false, writes = 0;
    const postGate = new Promise(resolve => { releasePost = resolve; });
    const readGate = new Promise(resolve => { releaseRead = resolve; });
    const campus = route => new URL(route.request().url()).searchParams.get('branch_id');
    await page.route('**/api/v1/attendance?**', route => route.fulfill({ json: { data: campus(route) === '1' && !removed ? [record] : [] } }));
    await page.route('**/api/v1/schedules/undo-leave-by-session', async route => {
      writes++;
      await postGate;
      removed = true;
      await route.fulfill({ json: { class_sessions: [{ id: 71, Status: 'scheduled' }] } });
    });
    await page.route('**/api/v1/attendance/ended-sessions?**', async route => {
      const branch = campus(route);
      if (branch === '1' && removed) await readGate;
      await route.fulfill({ json: attendancePage([{
        ...longSession, class_session_id: 75, session_date: new URL(route.request().url()).searchParams.get('end_date'),
        student_name: branch === '1' ? '甲校補登' : '乙校補登',
      }]) });
    });
    await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
    const undo = page.getByRole('button', { name: '取消請假', exact: true });
    await undo.click();
    await page.getByRole('alertdialog').getByRole('button', { name: '確認取消請假' }).click();
    await expect.poll(() => writes).toBe(1);
    const switchTo = name => page.getByRole('button', { name }).click();
    await switchTo('切換至分校二');
    await expect(undo).toHaveCount(0);
    await switchTo('切換至分校一');
    await expect(undo).toBeDisabled();
    const slow = page.waitForRequest(req => req.url().includes('/attendance/ended-sessions?') && new URL(req.url()).searchParams.get('branch_id') === '1');
    releasePost();
    await slow;
    await expect(undo).toHaveCount(0);
    await switchTo('切換至分校二');
    const makeup = page.getByRole('region', { name: /待補點名/ });
    await expect(makeup).toContainText('乙校補登');
    const finished = page.waitForResponse(res => res.url().includes('/attendance/ended-sessions?') && new URL(res.url()).searchParams.get('branch_id') === '1');
    releaseRead();
    await (await finished).finished();
    await expect(makeup).toContainText('乙校補登');
    await expect(makeup).not.toContainText('甲校補登');
    expect(writes).toBe(1);
  });

  test('a change of records date removes the old editor before the new query returns', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const diagnostics = await installAttendanceMocks(page, 'empty');
    let release;
    const held = new Promise(resolve => { release = resolve; });
    await page.route('**/api/v1/attendance?**', async route => {
      const next = new URL(route.request().url()).searchParams.get('date') === '2026-09-01';
      if (next) await held;
      await route.fulfill({ json: { data: [{ id: next ? 12 : 11, ClassSessionID: next ? 72 : 71,
        person_name: next ? '乙日學生' : '甲日學生', Status: 'present', status_label: '到班', record_source: 'manual' }] } });
    });
    await page.goto('/pilot-mount.html?page=attendance');
    const section = page.getByRole('region', { name: '出缺勤紀錄' });
    const first = section.getByRole('row').filter({ hasText: '甲日學生' });
    await first.getByRole('button', { name: '修改' }).click();
    await first.getByRole('combobox').selectOption('absent');
    await section.getByLabel('查詢出缺勤日期').fill('2026-09-01');
    try {
      await expect(first).toHaveCount(0);
      await expect(section.getByRole('button', { name: '儲存' })).toHaveCount(0);
    } finally { release(); }
    await expect(section).toContainText('乙日學生');
    expect(diagnostics.mutations).toEqual([]);
  });

  for (const [width, height, role] of [[390, 844, 'teacher'], [402, 874, 'director'], [1280, 900, 'director']]) {
    test(`ended sessions can be reviewed and marked in portrait @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const diagnostics = await installAttendanceMocks(page, 'empty');
      await page.clock.setFixedTime(new Date('2026-09-08T12:00:00+08:00'));
      const queried = [];
      await page.route('**/api/v1/attendance/ended-sessions?**', route => {
        const params = new URL(route.request().url()).searchParams;
        queried.push(params.get('start_date'));
        const current = Number(params.get('page'));
        return route.fulfill({ json: { data: [{
          ...longSession, class_session_id: 9000 + current, session_date: '2026-09-08', teacher_id: 201,
          subject_name: 'InternationalMathematicsProgramme'.repeat(2),
          session_status: current === 1 ? 'scheduled' : width === 402 ? 'attended' : 'completed',
        }], current_page: current, last_page: 2, total: 2 } });
      });
      const size = width < 768 ? 'large' : 'standard';
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), size);
      await page.goto(`/pilot-mount.html?page=attendance&role=${role}`);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const section = page.getByRole('region', { name: /待補點名/ });
      await section.getByLabel('起始日期').fill('2026-09-01');
      await section.getByRole('button', { name: '查詢' }).click();
      await expect.poll(() => queried.at(-1)).toBe('2026-09-01');
      await section.getByRole('button', { name: '載入更多' }).click();
      const rows = section.getByRole('row').filter({ hasText: longSession.student_name });
      await expect(rows).toHaveCount(2);
      await expect(rows.first()).not.toContainText('課程已上，缺點名紀錄');
      await expect(rows.nth(1).getByRole('combobox')).toHaveAccessibleDescription('課程已上，缺點名紀錄');
      await expect(rows.nth(1).getByRole('button', { name: '補登' })).toBeDisabled();
      const row = rows.first();
      await expect(row.getByRole('cell')).toHaveCount(7);
      for (const cell of await row.getByRole('cell').all()) {
        expect(await cell.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
        const box = await cell.boundingBox();
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      }
      const status = row.getByRole('combobox');
      await expect(status.locator('option:checked')).toHaveText('請選擇');
      // The placeholder, horizontal padding and native arrow must fit even with long names.
      expect(await status.evaluate(el => el.clientWidth / parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThanOrEqual(6);
      // Chromium can shift the three native select glyphs one pixel between renders.
      await expect(row).toHaveScreenshot(`attendance-makeup-${width}.png`, { animations: 'disabled', maxDiffPixels: 480 });
      await expect(status.locator('option[value="leave"]')).toHaveCount(1);
      await expect(rows.last().getByRole('combobox').locator('option[value="leave"]')).toHaveCount(0);
      const submit = row.getByRole('button', { name: '補登' });
      await expect(submit).toBeDisabled();
      const accessibility = await new AxeBuilder({ page }).include('[data-guide="attendance-makeup"]').analyze();
      expect(accessibility.violations).toEqual([]);
      await status.selectOption('late');
      await submit.click();
      await expect(rows).toHaveCount(1);
      expect(diagnostics.mutations).toHaveLength(1);
      expect(diagnostics.mutations[0]).toMatchObject({ method: 'POST', path: '/api/v1/attendance',
        body: { ClassSessionID: 9001, StudentID: longSession.student_id, StudentClassID: longSession.student_class_id, TeacherID: 201, Status: 'late' },
      });
      await expectNoOverflow(page);
    });
  }

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`unrecognized swipes keep masked identifiers and can be dismissed in portrait @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await installAttendanceMocks(page, 'empty');
      const size = width < 768 ? 'large' : 'standard';
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), size);
      const rawId = 'ABCDEF76';
      const swipes = [
        { id: 91, SwipeAt: '2026-09-14 09:00:00', RFID: rawId, Reason: 'unknown_rfid' },
        { id: 92, SwipeAt: '2026-09-14 10:00:00', RFID: '98765432', Reason: 'ambiguous_session' },
      ];
      const deletes = [];
      let reads = 0;
      await page.route(url => url.pathname === '/api/v1/pending-swipes', route => {
        reads++;
        return route.fulfill({ json: { data: swipes } });
      });
      await page.route('**/api/v1/pending-swipes/*', route => {
        deletes.push([route.request().method(), new URL(route.request().url()).pathname]);
        swipes.splice(1, 1);
        return route.fulfill({ json: {} });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      const section = page.getByRole('region', { name: '未識別刷卡紀錄' });
      await expect(section.getByText('AB****76')).toBeVisible();
      await expect(section).not.toContainText(rawId);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const row = section.getByRole('row').filter({ hasText: '多堂課衝突' });
      await expect(row.getByRole('cell')).toHaveCount(4);
      await expect(row).toContainText('98****32');
      const button = row.getByRole('button', { name: '忽略' });
      const bounds = await button.boundingBox();
      expect(bounds.height).toBeGreaterThanOrEqual(44);
      expect(bounds.x + bounds.width).toBeLessThanOrEqual(width + 1);
      for (const td of await row.getByRole('cell').all()) {
        expect(await td.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      }
      const a11y = await new AxeBuilder({ page }).include('[data-guide="attendance-pending-swipes"]').analyze();
      expect(a11y.violations).toEqual([]);
      await expect(section).toHaveScreenshot(`attendance-swipes-${width}.png`, {
        animations: 'disabled',
        // Two desktop header glyphs vary by seven edge pixels across Chromium runs.
        maxDiffPixels: width === 1280 ? 7 : 0,
      });
      await button.click();
      const dialog = page.getByRole('alertdialog', { name: '忽略這筆刷卡紀錄？' });
      await expect(dialog).toContainText('98****32');
      await expect(dialog).not.toContainText('98765432');
      const cancel = dialog.getByRole('button', { name: '取消' });
      await expect(cancel).toBeFocused();
      const dialogBounds = await dialog.boundingBox();
      expect(dialogBounds.x).toBeGreaterThanOrEqual(0);
      expect(dialogBounds.x + dialogBounds.width).toBeLessThanOrEqual(width + 1);
      expect((await cancel.boundingBox()).y).toBeGreaterThanOrEqual(0);
      await expect(cancel).toBeInViewport({ ratio: 1 });
      await cancel.click();
      await expect(button).toBeFocused();
      expect(deletes).toEqual([]);
      await button.click();
      await page.route('**/api/v1/pending-swipes/92', route => route.fulfill({ status: 503, json: {} }), { times: 1 });
      const confirm = dialog.getByRole('button', { name: '忽略紀錄' });
      await confirm.click();
      await expect(dialog.getByRole('alert')).toContainText('請再試一次');
      await confirm.click();
      await expect(row).toHaveCount(0);
      expect(deletes).toEqual([['DELETE', '/api/v1/pending-swipes/92']]);
      await expect(section.getByRole('button', { name: '忽略' })).toBeFocused();
      await expect(section.getByText('AB****76')).toBeVisible();
      const directorReads = reads;
      await page.goto('/pilot-mount.html?page=attendance&role=teacher');
      await expect(page.getByRole('region', { name: '學生點名' })).toBeVisible();
      await expect(section).toHaveCount(0);
      expect(reads).toBe(directorReads);
    });
  }

  test('switching campuses shows only that campus’s swipes and restores focus after the last dismissal', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await installAttendanceMocks(page, 'empty');
    const reads = [];
    const deletes = [];
    await page.route(url => url.pathname === '/api/v1/pending-swipes', route => {
      const campus = new URL(route.request().url()).searchParams.get('campus_id');
      reads.push(campus);
      const swipe = campus === '2'
        ? { id: 202, RFID: 'AB12', Reason: 'unknown_rfid' }
        : { id: 101, RFID: 'ABCDEF76', Reason: 'unknown_rfid' };
      return route.fulfill({ json: { data: deletes.includes(swipe.id) ? [] : [swipe] } });
    });
    await page.route('**/api/v1/pending-swipes/*', route => {
      deletes.push(Number(new URL(route.request().url()).pathname.split('/').pop()));
      return route.fulfill({ json: {} });
    });
    await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
    const section = page.getByRole('region', { name: '未識別刷卡紀錄' });
    await expect(section).toContainText('AB****76');
    await page.getByRole('button', { name: '切換至分校二' }).click();
    await expect(section.getByText('****', { exact: true })).toBeVisible();
    await expect(section).not.toContainText('AB12');
    await section.getByRole('button', { name: '忽略' }).click();
    const dialog = page.getByRole('alertdialog');
    await expect(dialog).not.toContainText('AB12');
    await dialog.getByRole('button', { name: '忽略紀錄' }).click();
    await expect(section).toHaveCount(0);
    await expect(page.getByRole('button', { name: '重新整理', exact: true })).toBeFocused();
    expect(deletes).toEqual([202]);
    expect(reads).toContain('1');
    expect(reads).toContain('2');
    expect(reads).not.toContain(null);
  });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`teacher attendance summary waits for a verified queue before offering evaluation @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const diagnostics = await installAttendanceMocks(page, 'empty');
      let response = 'error';
      let release;
      const held = new Promise(resolve => { release = resolve; });
      await page.route('**/api/v1/class-sessions?**', async route => {
        if (response === 'error') {
          await held;
          return route.fulfill({ status: 503, json: {} });
        }
        if (response === 'invalid') return route.fulfill({ json: {} });
        const data = response === 'incomplete' ? [{ status: 'scheduled' }] : sessionsFor(response);
        return route.fulfill({ json: attendancePage(data) });
      });
      await page.goto('/pilot-mount.html?page=attendance&role=teacher');
      const summary = page.getByRole('region', { name: '先完成今日點名' });
      const evaluate = summary.getByRole('button', { name: '填寫課堂評量' });
      const retry = summary.getByRole('button', { name: '重新載入待點名堂次' });
      await expect(summary.getByRole('status')).toContainText('正在整理');
      await expect(evaluate).toHaveCount(0);
      release();
      await expect(summary.getByRole('alert')).toContainText('HTTP 503');
      await expect(page.getByText('今日待點名堂次已全部完成')).toHaveCount(0);
      await expect(page.getByText('目前清單沒有今天待點名的課')).toHaveCount(0);
      response = 'invalid';
      await retry.click();
      await expect(summary.getByRole('alert')).toContainText('載入待點名堂次失敗，請重新整理');
      await expect(evaluate).toHaveCount(0);
      response = 'incomplete';
      await retry.click();
      await expect(summary.getByRole('alert')).toContainText('資料不完整');
      await expect(evaluate).toHaveCount(0);
      await expect(page.getByText('今日待點名堂次已全部完成')).toHaveCount(0);
      await expect(page.getByText('目前清單沒有今天待點名的課')).toHaveCount(0);
      response = 'dense';
      await retry.click();
      const start = summary.getByRole('button', { name: '開始點名' });
      await expect(start).toBeInViewport({ ratio: 1 });
      await start.click();
      await expect(page.locator('[data-guide="attendance-pending-list"]')).toBeFocused();
      response = 'empty';
      await page.getByRole('button', { name: '重新整理', exact: true }).click();
      await expect(evaluate).toBeVisible();
      expect(diagnostics.mutations).toEqual([]);
    });
  }

  for (const width of [360, 1280]) {
    test(`teacher punch history downloads a blank sheet without creating a punch at ${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 800 });
      const diagnostics = await installAttendanceMocks(page, 'empty');
      let state = 'error';
      await page.route('**/api/v1/teacher-attendance?**', route => {
        if (state === 'error') return route.fulfill({ status: 503, json: {} });
        const data = state === 'empty' ? [] : [{
          id: 42, teacher_id: 19, teacher_name: '測試老師', sign_in_dt: '2026-09-14 09:00:00', status: 'normal',
        }];
        return route.fulfill({ json: { data, total: data.length, days: [] } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      const sheet = history.getByRole('link', { name: /缺卡工時核對表/ });
      await expect(history.getByText('所選日期的打卡紀錄暫時無法載入。')).toBeVisible();
      await expect(sheet).toHaveCount(0);
      state = 'empty';
      await history.getByLabel('查詢老師打卡日期').fill('2026-09-13');
      await expect(history.getByText('所選日期無老師打卡紀錄')).toBeVisible();
      const exportMonth = history.getByLabel('選擇匯出月份');
      await exportMonth.fill('');
      await expect(sheet).toHaveCount(0);
      await exportMonth.fill('2028-02');
      await expect(sheet).toHaveAccessibleName('下載 2028-02 缺卡工時核對表');
      const pending = page.waitForEvent('download');
      await sheet.click();
      const download = await pending;
      expect(download.suggestedFilename()).toBe('缺卡工時核對表-2028-02.csv');
      const text = await readFile(await download.path(), 'utf8');
      expect(text).toContain('實際分校,實際上班時間,實際下班時間');
      expect(text).toContain('2028-02-29,二,,,,,,');
      expect(text).not.toContain('2028-03');
      expect(await history.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await expect(history.getByRole('button', { name: '補卡' })).toHaveCount(0);
      state = 'one';
      await history.getByLabel('查詢老師打卡日期').fill('2026-09-14');
      await expect(history.getByRole('button', { name: '補卡' })).toHaveCount(1);
      await expect(sheet).toBeVisible();
      const second = page.waitForEvent('download');
      await sheet.click();
      expect(await readFile(await (await second).path(), 'utf8')).toBe(text);
      expect(await history.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      expect(diagnostics.mutations).toEqual([]);
    });
  }

  test('ambiguous teacher punch opens history without choosing a record', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const diagnostics = await installAttendanceMocks(page, 'empty');
    const record = { teacher_id: 77, teacher_name: '測試老師', sign_in_dt: '2026-09-14 09:05:00' };
    await page.route('**/api/v1/teacher-attendance?**', route => route.fulfill({ json: {
      data: [{ ...record, id: 91 }, { ...record, id: 92, sign_in_dt: '2026-09-14 09:05:45' }],
      days: [{ ...record, status: 'late', late_minutes: 5, sign_in: '09:05' }], total: 2,
    } }));
    await page.goto('/pilot-mount.html?page=attendance');
    await page.getByRole('tab', { name: '老師打卡' }).click();
    const section = page.getByRole('region', { name: /課表異常待處理/ });
    await expect(section.getByRole('button', { name: '補卡' })).toHaveCount(0);
    await section.getByRole('button', { name: '查看紀錄' }).click();
    const history = page.locator('[data-guide="teacher-punch-history"]');
    await expect(history.locator('summary')).toBeFocused();
    await expect(history.getByRole('button', { name: '補卡' })).toHaveCount(2);
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(diagnostics.mutations).toEqual([]);
  });

  test('an automatically closed late punch without a daily sign-in opens the history in portrait', async ({ page }) => {
    await page.setViewportSize({ width: 402, height: 874 });
    const diagnostics = await installAttendanceMocks(page, 'empty');
    const record = { id: 91, teacher_id: 77, teacher_name: '測試老師', sign_in_dt: '2026-09-14 09:05:00',
      sign_out_dt: '2026-09-14 23:59:00', auto_closed: true };
    await page.route('**/api/v1/teacher-attendance?**', route => route.fulfill({ json: {
      data: [record], total: 1,
      days: [{ teacher_id: 77, teacher_name: '測試老師', status: 'late', late_minutes: 5, sign_in: null, anomaly: true }],
    } }));
    await page.goto('/pilot-mount.html?page=attendance');
    await page.getByRole('tab', { name: '老師打卡' }).click();
    const section = page.getByRole('region', { name: /課表異常待處理/ });
    await expect(section).toContainText('遲到 5 分');
    await expect(section.getByRole('button', { name: '補卡' })).toHaveCount(0);
    await section.getByRole('button', { name: '查看紀錄' }).click();
    const history = page.locator('[data-guide="teacher-punch-history"]');
    await expect(history.locator('summary')).toBeFocused();
    await expect(history.getByRole('row').filter({ hasText: '測試老師' }).getByRole('button', { name: '補卡' })).toBeVisible();
    expect(diagnostics.mutations).toEqual([]);
  });

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`teacher punch follow-up keeps its first action reachable and distinguishes a failed lookup @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: width === 390 ? 844 : 874 });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const diagnostics = await installAttendanceMocks(page, 'empty');
      const record = { id: 91, teacher_id: 77, teacher_name: 'InternationalTeacher'.repeat(4), sign_in_dt: '2026-09-14 09:05:00' };
      let available = false;
      await page.route('**/api/v1/teacher-attendance?**', route => route.fulfill(available
        ? { json: { data: [{ ...record, id: 92, sign_in_dt: '2026-09-14 14:00:00' }, record], days: [{ ...record, status: 'late', late_minutes: 5, first_class: '09:00', sign_in: '09:05' }] } }
        : { status: 503, json: {} }));
      await page.route('**/api/v1/teacher-attendance/unclosed?**', route => route.fulfill({ json: { data: [record] } }));
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const anomalies = page.getByRole('region', { name: /課表異常待處理/ });
      await expect(anomalies.getByRole('alert')).toBeVisible();
      await expect(anomalies.getByText('今日無課表異常')).toHaveCount(0);
      await expect(page.getByRole('region', { name: /需要補卡的未簽退/ }).getByRole('button', { name: '補卡' })).toBeVisible();
      available = true;
      await anomalies.getByRole('button', { name: '重新載入' }).click();
      const action = anomalies.getByRole('button', { name: '補卡' });
      await expect(action).toBeInViewport({ ratio: 1 });
      await expect(anomalies.getByText('遲到 5 分')).toBeVisible();
      expect((await action.boundingBox()).height).toBeGreaterThanOrEqual(44);
      expect(await anomalies.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await action.click();
      const dialog = page.getByRole('dialog', { name: '補卡', exact: true });
      await expect(dialog.getByLabel('新簽到時間', { exact: false })).toHaveValue('2026-09-14T09:05');
      expect(diagnostics.mutations).toEqual([]);
    });

    test(`teacher punch history supports portrait review and exports @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const size = width < 768 ? 'large' : 'standard';
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), size);
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      const diagnostics = await installAttendanceMocks(page, 'empty');
      const person = { id: 91, teacher_id: 21, teacher_name: '歐陽老師', sign_in_dt: '2026-09-14 09:00:00',
        sign_out_dt: null, status: 'late', latest_adjustment: { adjust_reason: '前台確認刷卡機離線，依簽到簿更正。' + 'TemporaryReaderOutage'.repeat(2) } };
      const dates = [];
      await page.route('**/api/v1/teacher-attendance?**', route => {
        dates.push(new URL(route.request().url()).searchParams.get('date'));
        return route.fulfill({ json: { data: [person, { ...person, id: 92, teacher_id: 22, teacher_name: '林老師', sign_out_dt: '2026-09-14 18:30:00', status: 'normal', latest_adjustment: null }], days: [] } });
      });
      const exports = [];
      await page.route('**/api/v1/teacher-attendance/export*', route => {
        exports.push(new URL(route.request().url()));
        return route.fulfill({ contentType: 'application/octet-stream', body: 'synthetic export' });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const details = page.locator('[data-guide="teacher-punch-history"]');
      await details.locator('summary').click();
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const row = details.getByRole('row').filter({ hasText: person.teacher_name });
      await expect(row.getByRole('cell')).toHaveCount(6);
      await expect(row).toContainText('未簽退');
      await expect(row).toContainText('已補卡');
      await expect(row).toContainText(person.latest_adjustment.adjust_reason);
      const signedOut = details.getByRole('row').filter({ hasText: '林老師' });
      for (const fact of [row.getByText(person.teacher_name, { exact: true }), row.getByText('09:00', { exact: true }), signedOut.getByText('18:30', { exact: true })]) {
        expect(await fact.evaluate(el => {
          const range = document.createRange();
          range.selectNodeContents(el);
          return range.getClientRects().length;
        })).toBe(1);
      }
      for (const cell of await row.getByRole('cell').all()) {
        expect(await cell.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
        const rect = await cell.boundingBox();
        expect(rect.x).toBeGreaterThanOrEqual(0);
        expect(rect.x + rect.width).toBeLessThanOrEqual(width + 1);
      }
      await details.getByLabel('查詢老師打卡日期').fill('2026-09-08');
      await expect.poll(() => dates.at(-1)).toBe('2026-09-08');
      await details.getByLabel('選擇匯出月份').fill('2026-08');
      for (const label of ['匯出 CSV', '匯出月報']) {
        const download = page.waitForEvent('download');
        await details.getByRole('button', { name: label }).click();
        expect((await download).suggestedFilename()).toMatch(/\.(csv|xlsx)$/);
      }
      expect(exports.map(url => url.pathname)).toEqual(['/api/v1/teacher-attendance/export', '/api/v1/teacher-attendance/export-monthly']);
      expect(exports[0].searchParams.get('date_from')).toBe('2026-09-08');
      expect(exports[0].searchParams.get('date_to')).toBe('2026-09-08');
      expect(exports[1].searchParams.get('year_month')).toBe('2026-08');
      for (const url of exports) expect(url.searchParams.get('campus_id')).toBe('1');
      const monthlyExport = details.getByRole('button', { name: '匯出月報' });
      await expect(monthlyExport).toBeEnabled();
      await expect(monthlyExport).toHaveCSS('opacity', '1');
      const a11y = await new AxeBuilder({ page }).include('[data-guide="teacher-punch-history"]').analyze();
      expect(a11y.violations).toEqual([]);
      await expect(row).toHaveScreenshot(`teacher-punch-history-${width}.png`, { animations: 'disabled', maxDiffPixels: 10 });
      await row.getByRole('button', { name: '補卡' }).click();
      const adjust = page.getByRole('dialog', { name: '補卡' });
      await expect(adjust).toContainText(person.teacher_name);
      await adjust.getByRole('button', { name: '取消' }).click();
      await expect(adjust).toHaveCount(0);
      expect(diagnostics.mutations).toEqual([]);
      await page.goto('/pilot-mount.html?page=attendance&role=teacher');
      await expect(page.getByRole('region', { name: '學生點名' })).toBeVisible();
      await expect(details).toHaveCount(0);
    });
  }

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`teacher punch correction can be cancelled, validated and retried @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installAttendanceMocks(page, 'empty');
      const record = { id: 91, teacher_name: '歐陽老師', sign_in_dt: '2026-09-14 09:00:00', status: 'late' };
      await page.route('**/api/v1/teacher-attendance?**', r => r.fulfill({ json: { data: [record], days: [] } }));
      const writes = [];
      let finishRetry;
      const held = new Promise(resolve => { finishRetry = resolve; });
      await page.route('**/api/v1/teacher-attendance/91/adjust', async r => {
        writes.push(r.request().postDataJSON());
        if (writes.length === 1) return r.fulfill({ status: 422, json: { message: '請核對補卡原因' } });
        await held;
        return r.fulfill({ json: { success: true } });
      });
      await page.goto('/pilot-mount.html?page=attendance');
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const history = page.locator('[data-guide="teacher-punch-history"]');
      await history.locator('summary').click();
      const open = history.getByRole('button', { name: '補卡' });
      await open.click();
      const dialog = page.getByRole('dialog', { name: '補卡', exact: true });
      const reason = dialog.getByLabel('補卡原因', { exact: false });
      const signin = dialog.getByLabel('新簽到時間', { exact: false });
      const signout = dialog.getByLabel('新簽退時間');
      const submit = dialog.getByRole('button', { name: '確認補卡' });
      await expect(signin).toHaveValue('2026-09-14T09:00');
      await reason.fill('暫存原因');
      await dialog.getByRole('button', { name: '取消' }).click();
      await page.getByRole('button', { name: '繼續編輯' }).click();
      await expect(reason).toHaveValue('暫存原因');
      await page.keyboard.press('Escape');
      await page.getByRole('button', { name: '放棄變更' }).click();
      await expect(dialog).toBeHidden();
      await open.click();
      await expect(reason).toBeEmpty();
      await signin.fill('');
      await submit.click();
      await expect(dialog.getByText('簽到時間必填')).toBeVisible();
      await expect(dialog.getByText('補卡原因必填')).toBeVisible();
      await signin.fill('2026-09-14T09:00');
      await signout.fill('2026-09-14T08:00');
      await reason.fill('依簽到簿更正');
      await submit.click();
      await expect(dialog.getByText('簽退時間必須晚於簽到時間')).toBeVisible();
      expect(writes).toEqual([]);
      await signout.fill('2026-09-14T18:30');
      await submit.click();
      await expect(dialog.getByText('請核對補卡原因')).toBeVisible();
      await expect(reason).toHaveValue('依簽到簿更正');
      const rect = await submit.boundingBox();
      expect(rect.height).toBeGreaterThanOrEqual(44);
      expect(rect.y + rect.height).toBeLessThanOrEqual(height);
      expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      const audit = await new AxeBuilder({ page }).include('[role="dialog"]').analyze();
      expect(audit.violations).toEqual([]);
      await submit.blur();
      await expect(dialog).toHaveScreenshot(`teacher-adjust-${width}.png`, {
        animations: 'disabled',
        // Desktop CI can paint one antialiasing pixel differently.
        maxDiffPixels: width === 1280 ? 1 : 0,
      });
      if (width < 768) {
        await page.setViewportSize({ width, height: 440 });
        await expect(submit).toBeInViewport({ ratio: 1 });
        await expect(dialog.getByRole('button', { name: '取消' })).toBeInViewport({ ratio: 1 });
      }
      await submit.click();
      await expect(dialog.getByRole('button', { name: '取消' })).toBeDisabled();
      await expect(dialog.getByRole('button', { name: /確認補卡中/ })).toBeDisabled();
      await dialog.locator('form').evaluate(form => form.requestSubmit());
      await page.keyboard.press('Escape');
      await expect(dialog).toBeVisible();
      finishRetry();
      await expect(dialog).toBeHidden();
      const payload = { new_signin_dt: '2026-09-14 09:00', new_signout_dt: '2026-09-14 18:30', adjust_reason: '依簽到簿更正' };
      expect(writes).toEqual([payload, payload]);
      await expect(open).toBeFocused();
    });
  }

  test('review a missing sign-in without acting on the old campus when the replacement fails', async ({ page }) => {
    await page.setViewportSize(viewports[0]);
    await page.clock.setFixedTime(new Date('2026-09-08T12:00:00+08:00'));
    const diagnostics = await installAttendanceMocks(page, 'empty');
    const day = '2026-09-08';
    const row = { ...longSession, status: 'completed', session_status: 'completed', session_date: day, student_name: '甲校待補登' };
    await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: attendancePage([row]) }));
    await page.route('**/api/v1/attendance/ended-sessions?**', route => {
      if (new URL(route.request().url()).searchParams.get('branch_id') === '2') {
        return route.fulfill({ status: 503, json: {} });
      }
      return route.fulfill({ json: attendancePage([row]) });
    });
    await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
    const panel = page.locator('[data-guide="attendance-makeup"]');
    const dayPanel = page.locator('[data-guide="attendance-pending-list"]');
    await expect(dayPanel).toContainText('今天還有待補點名的課');
    await expect(dayPanel).not.toContainText('全部完成');
    await dayPanel.getByRole('button', { name: '查看待補點名' }).click();
    await expect(panel).toBeFocused();
    await expect(panel.getByRole('combobox')).toHaveValue('');
    await panel.getByRole('combobox').selectOption('absent');
    await page.getByRole('button', { name: '切換至分校二' }).click();
    await expect(panel.getByRole('alert')).toBeVisible();
    await expect(panel).not.toContainText('甲校待補登');
    await expect(panel.getByRole('combobox')).toHaveCount(0);
    await expect(dayPanel).not.toContainText('全部完成');
    await expect(dayPanel.getByRole('button', { name: '前往評量審核' })).toHaveCount(0);
    await expectNoOverflow(page);
    expect(diagnostics.mutations).toEqual([]);
  });

  test('empty state exposes the next action', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'empty', viewports[0]);
    await expect(page.getByText('目前清單沒有今天待點名的課', { exact: true })).toBeVisible();
    await expect(page.getByText('今日待點名堂次已全部完成')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '前往評量審核' })).toBeVisible();
    await expectNoOverflow(page);
    expect(diagnostics.consoleErrors).toEqual([]);
    expect(diagnostics.failedRequests).toEqual([]);
  });

  test('loading state is announced', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'loading', viewports[1]);
    await expect(page.getByRole('status').filter({ hasText: '載入中…' }).first()).toBeVisible();
    await expectTouchTargets(page);
    await expectNoOverflow(page);
    expect(diagnostics.consoleErrors).toEqual([]);
    expect(diagnostics.failedRequests).toEqual([]);
  });

  // #6223 An unpaginated response is a failed verification, even if data is empty.
  test('incomplete makeup data is readable and can be checked again', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const diagnostics = await installAttendanceMocks(page, 'empty');
    let valid = false;
    let release;
    const retry = new Promise(resolve => { release = resolve; });
    await page.route('**/api/v1/attendance/ended-sessions?**', async route => {
      if (valid) await retry;
      return route.fulfill({ json: valid ? attendancePage([]) : { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=attendance');
    const region = page.getByRole('region', { name: /待補點名/ });
    const alert = region.getByRole('alert');
    await expect(alert).toContainText('資料不完整');
    await expect(alert).toBeVisible();
    await expect(region).not.toContainText('此期間沒有');
    for (const mode of ['light', 'dark']) {
      await page.locator('html').evaluate((root, value) => root.setAttribute('data-theme', value), mode);
      const scan = await new AxeBuilder({ page }).include('.att-msg.error').withRules(['color-contrast']).analyze();
      expect(scan.violations).toEqual([]);
      expect(scan.passes.some(item => item.id === 'color-contrast')).toBe(true);
    }
    valid = true;
    const query = region.getByRole('button', { name: '查詢', exact: true });
    await page.emulateMedia({ reducedMotion: 'no-preference' });
    await query.click();
    await expect(query).toBeDisabled();
    // A later axe scan misses the frame where a clickable button is still half transparent.
    const enabled = await query.evaluateHandle(async button => {
      await Promise.allSettled(button.getAnimations().map(animation => animation.finished));
      const state = {};
      const watcher = new MutationObserver(() => {
        if (!button.disabled) {
          state.opacity = getComputedStyle(button).opacity;
          watcher.disconnect();
        }
      });
      watcher.observe(button, { attributes: true, attributeFilter: ['disabled'] });
      return state;
    });
    release();
    await expect(query).toBeEnabled();
    expect(await enabled.jsonValue()).toEqual({ opacity: '1' });
    await expect(alert).toHaveCount(0);
    await expect(region).toContainText('此期間沒有');
    expect(diagnostics.mutations.filter(item => item.path.startsWith('/api/v1/attendance'))).toEqual([]);
    expect(diagnostics.failedRequests).toEqual([]);
  });

  test('error state keeps recovery visible', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'error', viewports[3]);
    await expect(page.getByRole('alert')).toContainText('載入待點名堂次失敗');
    await expect(page.getByRole('button', { name: '重新整理' })).toBeVisible();
    await expectTouchTargets(page);
    await expectNoOverflow(page);
    expect(diagnostics.consoleErrors.filter((message) => !message.includes('status of 503'))).toEqual([]);
    expect(diagnostics.consoleErrors.filter((message) => message.includes('status of 503'))).toHaveLength(1);
    expect(diagnostics.failedRequests).toEqual([]);
  });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`pending lesson header wraps long subjects and selects by name @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const diagnostics = await installAttendanceMocks(page, 'empty');
      const subject = 'InternationalMathematicsProgramme'.repeat(3);
      await page.route('**/api/v1/class-sessions?**', route => route.fulfill({
        json: { data: [{ ...longSession, subject_name: subject }] },
      }));
      await page.goto('/pilot-mount.html?page=attendance');
      const card = page.locator('.att-card').first();
      const header = card.locator('label').first();
      expect((await header.boundingBox()).height).toBeGreaterThanOrEqual(44);
      const course = header.getByText(subject, { exact: true });
      await expect(course).toBeVisible();
      expect(await course.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await header.getByText(longSession.student_name, { exact: true }).click();
      await expect(header.getByRole('checkbox')).toBeChecked();
      await expect(page.locator('.att-sticky-batch')).toContainText('已選 1 堂');
      await course.click();
      await expect(header.getByRole('checkbox')).not.toBeChecked();
      await expectNoOverflow(page);
      expect(diagnostics.mutations).toEqual([]);
    });
  }

  test('long Chinese content remains readable on mobile', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'long', viewports[0]);
    await expect(page.locator('.att-card-student').filter({ hasText: longSession.student_name })).toBeVisible();
    await expect(page.getByRole('button', { name: '確認' })).toBeVisible();
    await expectTouchTargets(page);
    await expectNoOverflow(page);
    expect(diagnostics.consoleErrors).toEqual([]);
    expect(diagnostics.failedRequests).toEqual([]);
  });

  for (const [width, height] of [[390, 844], [402, 874], [1280, 900]]) {
    test(`absence confirmation keeps the selected lesson and allows a retry @${width}`, async ({ page }) => {
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await openAttendance(page, 'long', { width, height });
      const error = '課程狀態已變更，請重新確認。' + 'AttendanceValidation'.repeat(5);
      const writes = [];
      let finishRetry;
      const waiting = new Promise(resolve => { finishRetry = resolve; });
      await page.route('**/api/v1/attendance', async route => {
        if (route.request().method() === 'GET') return route.fallback();
        writes.push(route.request().postDataJSON());
        if (writes.length === 1) return route.fulfill({ status: 422, json: { message: error } });
        await waiting;
        return route.fulfill({ json: {} });
      });
      await page.getByRole('button', { name: '更多點名狀態', exact: true }).click();
      await page.getByRole('menuitem', { name: /缺席/ }).click();
      await expect(page.locator('[data-slot=dropdown-menu-content]')).toHaveCount(0);
      await expect(page.getByRole('button', { name: '已選缺席，更多點名狀態' })).toHaveAttribute('aria-pressed', 'true');
      expect(writes).toEqual([]);
      const open = page.getByRole('button', { name: width < 768 ? '確認' : '點名', exact: true });
      await open.click();
      const dialog = page.getByRole('alertdialog', { name: '確認缺席' });
      await expect(dialog).toContainText(longSession.student_name);
      await expect(dialog).toContainText('缺席將不扣堂，也不順延課程。');
      await expect(dialog.getByRole('button', { name: '取消' })).toBeFocused();
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
      expect(writes).toEqual([]);
      await open.click();
      const submit = dialog.getByRole('button', { name: '確認送出' });
      await submit.click();
      await expect(dialog.getByRole('alert')).toHaveText(error);
      expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await expect(submit).toBeInViewport({ ratio: 1 });
      await expect(dialog.getByRole('button', { name: '取消' })).toBeInViewport({ ratio: 1 });
      const audit = await new AxeBuilder({ page }).include('[role="alertdialog"]').analyze();
      expect(audit.violations).toEqual([]);
      await submit.blur();
      await expect(page.locator('[data-slot="alert-dialog-overlay"]')).toBeVisible();
      await expect(dialog).toHaveScreenshot(`attendance-absence-confirm-${width}.png`, {
        stylePath: path.resolve('e2e/fixtures/ui-foundation/attendance-dialog-snapshot.css'),
        animations: 'disabled',
        // Chromium intermittently rasterizes one title-edge pixel differently at 1280px.
        maxDiffPixels: width === 1280 ? 1 : 0,
      });
      if (width < 768) {
        await page.setViewportSize({ width, height: 440 });
        await expect(submit).toBeInViewport({ ratio: 1 });
      }
      await submit.click();
      await expect(dialog.getByRole('button', { name: '送出中…' })).toBeDisabled();
      await expect(dialog.getByRole('button', { name: '取消' })).toBeDisabled();
      await page.keyboard.press('Escape');
      await expect(dialog).toBeVisible();
      await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: { data: [] } }));
      finishRetry();
      await expect(dialog).toBeHidden();
      await expect(page.locator('[data-guide="attendance-pending-list"]')).toBeFocused();
      const payload = { StudentID: 3101, StudentClassID: 4101, TeacherID: 9001, ClassSessionID: 9101, Status: 'absent', mark_mode: 'arrival' };
      expect(writes).toEqual([payload, payload]);
    });
  }

  test('leave confirmation keeps the renewal impact decision reachable on a phone', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'normal', { width: 390, height: 844 });
    const slot = { date: '2026-09-14', start: '09:00', end: '10:00' };
    const moved = { ...slot, date: '2026-09-21' };
    await page.route('**/leave-successor-shift/preview', route => route.fulfill({ json: {
      applicable: true, eligible: true, apply_enabled: true, preview_token: 'a'.repeat(64),
      leave_session: { id: 9101 }, blockers: [], old_end_date: slot.date, successor_end_date: moved.date,
      moves: [{ role: 'old_tail', session_id: null, from: null, to: slot }, { role: 'successor', session_id: 99, from: slot, to: moved }],
    } }));
    await page.getByRole('button', { name: '請假', exact: true }).click();
    const open = page.getByRole('button', { name: '確認', exact: true });
    const first = page.getByRole('alertdialog', { name: '確認請假' });
    const impact = page.getByRole('alertdialog', { name: '請假與續約順延影響' });
    await open.click();
    await first.getByRole('button', { name: '確認送出' }).click();
    await expect(impact).toContainText('2026-09-21');
    await impact.getByRole('button', { name: '取消' }).click();
    await expect(first).toBeHidden();
    expect(diagnostics.mutations).toEqual([]);
    const applied = [];
    await page.route('**/leave-successor-shift/apply', route => {
      applied.push(route.request().postDataJSON());
      return route.fulfill({ json: { applied: true } });
    });
    await open.click();
    await first.getByRole('button', { name: '確認送出' }).click();
    await impact.getByRole('button', { name: '確認請假與順延' }).click();
    await expect(first).toBeHidden();
    expect(applied).toEqual([{ class_session_id: 9101, preview_token: 'a'.repeat(64) }]);
    await expect(page.getByText('已請假並順延續約：測試學生甲')).toBeVisible();
    expect(diagnostics.mutations.filter(request => request.path !== '/api/v1/adoption/events')).toEqual([]);
  });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`teacher quick attendance can recover and submit in portrait @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        document.documentElement.dataset.textSize = 'large';
      });
      const { mutations } = await installAttendanceMocks(page, 'empty');
      let reads = 0;
      await page.route('**/api/v1/student-classes?**', route => {
        if (++reads === 1) return route.fulfill({ status: 503, json: {} });
        return route.fulfill({ json: { data: [{ ID: 18, StudentID: 25, student_name: '歐陽美玲', subject_name: '數學' }] } });
      });
      await page.goto('/pilot-mount.html?page=attendance&role=teacher');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
      const toggle = page.getByRole('button', { name: '補建並點名', exact: true }).first();
      const form = page.locator('#att-teacher-quick-entry');
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(form).toBeHidden();
      await toggle.click();
      await expect(form.getByRole('alert')).toContainText('課程載入失敗');
      const dateField = form.getByLabel(/上課日期/);
      const initialDate = await dateField.inputValue();
      await dateField.fill('2020-01-01');
      const { violations } = await new AxeBuilder({ page }).include('#att-teacher-quick-entry').analyze();
      expect(violations).toEqual([]);
      await dateField.fill(initialDate);
      const retry = form.getByRole('button', { name: '重新載入課程' });
      await retry.focus();
      await retry.press('Enter');
      const course = form.locator('#att-quick-course');
      await expect(course).toBeFocused();
      const start = form.getByLabel(/開始時間/);
      const end = form.getByLabel(/結束時間/);
      for (const field of [course, dateField, start, end, form.getByLabel(/點名狀態/)]) {
        const size = await field.evaluate(el => ({
          font: parseFloat(getComputedStyle(el).fontSize),
          height: el.getBoundingClientRect().height,
        }));
        expect(size.font, await field.getAttribute('id')).toBe(19);
        expect(size.height).toBeGreaterThanOrEqual(44);
      }
      expect((await start.boundingBox()).y).toBe((await end.boundingBox()).y);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      await course.fill('歐陽');
      await form.getByText('歐陽美玲・數學', { exact: true }).click();
      await form.getByLabel(/開始時間/).fill('10:00');
      await form.getByLabel(/結束時間/).fill('09:30');
      const submit = form.getByRole('button', { name: '補建並點名' });
      await submit.click();
      await expect(form.getByRole('alert')).toHaveText('結束時間須晚於開始時間');
      await page.setViewportSize({ width, height: 440 });
      await submit.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }));
      await expect(submit).toBeInViewport({ ratio: 1 });
      expect(await form.evaluate(el => el.clientHeight >= el.scrollHeight - 1 && el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await form.getByRole('button', { name: '取消' }).click();
      await expect(toggle).toBeFocused();
      await expect(form).toBeHidden();
      expect(mutations).toEqual([]);
      await toggle.click();
      await form.getByLabel(/結束時間/).fill('11:00');
      const date = await form.getByLabel(/上課日期/).inputValue();
      const status = width === 402 ? 'leave' : 'present';
      await form.locator('#att-quick-status').selectOption(status);
      let release;
      const held = new Promise(resolve => { release = resolve; });
      await page.route('**/api/v1/attendance', async route => {
        if (route.request().method() === 'POST') await held;
        return route.fallback();
      });
      const posting = page.waitForRequest(req => req.method() === 'POST' && new URL(req.url()).pathname === '/api/v1/attendance');
      await submit.click();
      await posting;
      await expect(toggle).toBeDisabled();
      await expect(course).toBeDisabled();
      await expect(dateField).toBeDisabled();
      await expect(form.getByRole('button', { name: '取消' })).toBeDisabled();
      await expect(form.getByRole('button', { name: '送出中…' })).toBeDisabled();
      release();
      await expect(form).toBeHidden();
      await expect(toggle).toBeFocused();
      expect(mutations).toEqual([{ path: '/api/v1/attendance', method: 'POST', body: {
        StudentID: 25, StudentClassID: 18, SessionDate: date, StartTime: '10:00', EndTime: '11:00',
        Status: status, mark_mode: 'arrival',
      } }]);
    });
  }

  test('mobile selection submits the same attendance identity and status once', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'normal', viewports[0]);
    const card = page.locator('.att-mobile-only .att-card').first();
    await expect(card).toBeVisible();
    await card.getByRole('button', { name: '遲到', exact: true }).click();
    await expect(card.getByRole('button', { name: '遲到', exact: true })).toHaveAttribute('aria-pressed', 'true');
    expect(diagnostics.mutations).toEqual([]);
    await card.getByRole('button', { name: '確認', exact: true }).click();
    await expect.poll(() => diagnostics.mutations.filter(m => m.path === '/api/v1/attendance')).toHaveLength(1);
    // The result survives the pending-list reload that follows every mark.
    await expect(page.getByText('已核課：測試學生甲', { exact: false })).toBeVisible();
    expect(diagnostics.mutations.find(m => m.path === '/api/v1/attendance')).toEqual({
      path: '/api/v1/attendance', method: 'POST',
      body: { StudentID: 3101, StudentClassID: 4101, TeacherID: 9001, ClassSessionID: 9101, Status: 'late', mark_mode: 'arrival' },
    });
  });

  test('batch result 批次完成 stays visible after the pending list reloads', async ({ page }) => {
    await openAttendance(page, 'dense', viewports[4]);
    await page.route('**/api/v1/attendance/batch-mark', (route) => route.fulfill({
      status: 200, contentType: 'application/json', body: JSON.stringify({ success_count: 5, fail_count: 0, results: [] }),
    }));
    await page.locator('.att-batch-bar input[type="checkbox"]').check();
    await page.locator('.att-batch-bar button').click();
    await expect(page.getByText('批次完成：5 成功')).toBeVisible();
    await expect(page.locator('.att-batch-bar button')).toBeVisible();
    await expect(page.getByText('批次完成：5 成功')).toBeVisible();
  });

  for (const width of [390, 402, 1280]) {
    test(`batch results show each student's outcome and complete notice @${width}`, async ({ page }) => {
      await openAttendance(page, 'dense', { width, height: width === 390 ? 844 : 874 });
      const notice = '共用方案堂數已用完，請先續課。';
      const reason = 'StudentAttendanceValidation'.repeat(6);
      await page.route('**/api/v1/attendance/batch-mark', route => route.fulfill({ json: {
        success_count: 1, fail_count: 1, results: [
          { class_session_id: 9200, success: true, data: { package_notice: notice } },
          { class_session_id: 9201, success: false, data: { message: reason } },
        ],
      } }));
      for (const name of ['測試學生1', '測試學生2']) {
        await page.getByRole('checkbox', { name: new RegExp(name) }).check();
      }
      const bar = page.locator(width < 768 ? '.att-sticky-batch' : '.att-batch-bar');
      await bar.getByRole('button', { name: /全部到班/ }).click();
      const results = page.getByRole('list', { name: '批次點名結果' });
      await expect(results.getByRole('listitem')).toHaveCount(2);
      for (const [name, label, message] of [['測試學生1', '已到班', notice], ['測試學生2', '點名失敗', reason]]) {
        const item = results.getByRole('listitem').filter({ hasText: name });
        await expect(item.getByText(label, { exact: true })).toBeVisible();
        await expect(item.getByText(message, { exact: true })).toBeVisible();
        expect(await item.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      }
      const audit = await new AxeBuilder({ page }).include('ul[aria-label="批次點名結果"]').analyze();
      expect(audit.violations).toEqual([]);
      await expect(results).toHaveScreenshot(`attendance-batch-results-${width}.png`, { animations: 'disabled' });
      await expectNoOverflow(page);
    });
  }

  test('batch retry submits only the remaining selected session', async ({ page }) => {
    await installAttendanceMocks(page, 'dense');
    const sessions = sessionsFor('dense').slice(0, 2);
    const batches = [];
    await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: {
      data: sessions.slice(batches.length),
    } }));
    await page.route('**/api/v1/attendance/batch-mark', route => {
      const items = route.request().postDataJSON().items;
      batches.push(items.map(item => item.ClassSessionID));
      return route.fulfill({ json: {
        success_count: 1, fail_count: items.length - 1,
        results: items.map((item, i) => ({ class_session_id: item.ClassSessionID, success: !i })),
      } });
    });
    await page.setViewportSize({ width: 402, height: 874 });
    await page.goto('/pilot-mount.html?page=attendance&role=director');
    await page.getByRole('checkbox', { name: '全選', exact: true }).check();
    const mobile = page.locator('.att-sticky-batch').getByRole('button');
    await mobile.click();
    await expect(mobile).toHaveText('未完成');
    await expect(page.locator('.att-sticky-batch')).toContainText('已選 1 堂');
    await mobile.click();
    await expect(mobile).toHaveCount(0);
    expect(batches).toEqual([[9200, 9201], [9201]]);
  });

  test('newly selected session keeps its action after an earlier batch completes', async ({ page }) => {
    await installAttendanceMocks(page, 'dense');
    const sessions = sessionsFor('dense').slice(0, 2);
    const batches = [];
    let release;
    const held = new Promise(resolve => { release = resolve; });
    await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: {
      data: batches.length ? sessions.slice(1) : sessions,
    } }));
    await page.route('**/api/v1/attendance/batch-mark', async route => {
      batches.push(route.request().postDataJSON().items.map(item => item.ClassSessionID));
      await held;
      await route.fulfill({ json: { success_count: 1, fail_count: 0, results: [] } });
    });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=attendance&role=director');
    const rows = page.getByRole('checkbox', { name: /的點名堂次/ });
    await rows.first().check();
    const mobile = page.locator('.att-sticky-batch').getByRole('button');
    await mobile.click();
    await expect(mobile).toBeDisabled();
    await rows.nth(1).check();
    release();
    await expect(rows).toHaveCount(1);
    await expect(mobile).toHaveText('全部到班');
    await expect(mobile).toBeFocused();
    expect(batches).toEqual([[9200]]);
  });

  for (const returnToFirst of [false, true]) {
    test(`late batch response preserves the current campus after switching (return=${returnToFirst})`, async ({ page }) => {
      await page.setViewportSize({ width: 390, height: 844 });
      await installAttendanceMocks(page, 'empty');
      let firstVisit = true;
      const posts = [];
      let release, started;
      const held = new Promise(resolve => { release = resolve; });
      const sent = new Promise(resolve => { started = resolve; });
      await page.route('**/api/v1/class-sessions?**', r => {
        const branch = new URL(r.request().url()).searchParams.get('branch_id');
        const id = branch === '2' ? 222 : firstVisit ? 111 : 333;
        return r.fulfill({ json: { data: [{ ...longSession, id, class_session_id: id, student_name: '合成學生' + id }] } });
      });
      await page.route('**/api/v1/attendance/batch-mark', async r => {
        const id = r.request().postDataJSON().items[0].ClassSessionID;
        posts.push(id);
        if (id === 111) { started(); await held; }
        return r.fulfill({ json: { success_count: 1, fail_count: 0, results: [{ class_session_id: id, success: true }] } });
      });
      await page.goto('/pilot-mount.html?page=attendance&mode=switch-branch');
      const row = page.locator('.att-card').first();
      const submit = page.locator('.att-sticky-batch button');
      await row.getByRole('checkbox').check();
      await submit.click();
      await sent;
      firstVisit = false;
      await page.getByRole('button', { name: '切換至分校二' }).click();
      await expect(row).toContainText('合成學生222');
      if (returnToFirst) await page.getByRole('button', { name: '切換至分校一' }).click();
      const current = returnToFirst ? 333 : 222;
      await expect(row).toContainText('合成學生' + current);
      await row.getByRole('checkbox').check();
      await submit.click();
      const results = page.getByRole('list', { name: '批次點名結果' });
      await expect(results).toContainText('合成學生' + current);
      const late = page.waitForResponse(r => r.url().endsWith('/batch-mark'));
      release();
      await (await late).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(results).toContainText('合成學生' + current);
      await expect(results).not.toContainText('合成學生111');
      expect(posts).toEqual([111, current]);
    });
  }

  test('#4488 mobile batch bar and sticky bar send one batch when both are tapped', async ({ page }) => {
    const diagnostics = await openAttendance(page, 'dense', viewports[0]);
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    const batches = [];
    await page.route('**/api/v1/attendance/batch-mark', async (route) => {
      batches.push(route.request().postDataJSON());
      await held;
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success_count: 5, fail_count: 0, results: [] }) });
    });
    const selectAll = page.locator('.att-batch-bar input[type="checkbox"]');
    await selectAll.check();
    await expect(page.locator('.att-batch-bar')).toContainText('已選 5 堂');
    const barButton = page.locator('.att-batch-bar button');
    const stickyButton = page.locator('.att-sticky-batch button');
    await barButton.click();
    await expect(barButton).toHaveAttribute('aria-busy', 'true');
    await expect(stickyButton).toBeDisabled();
    await expect(stickyButton).toHaveAttribute('aria-busy', 'true');
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect(stickyButton).toBeHidden();
    await page.setViewportSize({ width: 402, height: 874 });
    await expect(stickyButton).toBeVisible();
    // Deliver the competing click directly, even though the accessible control is disabled.
    await stickyButton.dispatchEvent('click');
    expect(batches).toHaveLength(1);
    expect(batches[0].items).toHaveLength(5);
    release();
    await expect(page.locator('.att-batch-bar button')).not.toHaveAttribute('aria-busy', 'true');
    expect(batches).toHaveLength(1);
    expect(diagnostics.consoleErrors).toEqual([]);
  });
});

test.describe('Attendance baseline capture', () => {
  test.skip(!beforeOnly, 'Opt-in screenshots of unchanged main only.');
  for (const viewport of [viewports[0], viewports[4]]) {
    test(`before @${viewport.name}`, async ({ page }, testInfo) => {
      const diagnostics = await openAttendance(page, 'dense', viewport);
      await expect(page.getByRole('heading', { name: '出缺勤管理' })).toBeVisible();
      const heights = await page.locator('.att-page button:visible').evaluateAll(buttons => buttons.map(b => ({ text: b.textContent.trim(), height: b.getBoundingClientRect().height })));
      await testInfo.attach('baseline-touch-heights', { body: JSON.stringify(heights), contentType: 'application/json' });
      await page.locator('.att-page').screenshot({ path: path.join(outDir, `vue-attendance-before-${viewport.name}.png`) });
      expect(diagnostics.mutations).toEqual([]);
    });
  }
});

for (const width of [390, 1440]) {
  test(`existing tutoring form copy @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height: 900 });
    await page.route('**/api/**', route => route.fulfill({ json: { data: [] } }));
    await page.goto('/pilot-mount.html?page=course-edit');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    const fees = page.locator('.form-section').filter({ hasText: '費用與繳費' });
    await expect(fees.locator('input[placeholder="1500"]')).toHaveValue('1500');
    if (!beforeOnly) {
      await expect(fees).toContainText('不是向學生收費');
      await expect(fees).toContainText('課務與核薪參考單價（元）');
      await expect(fees).toContainText('課程期間計算方式');
    }
    await fees.screenshot({ path: path.join(outDir, `course-edit-${beforeOnly ? 'before' : 'after'}-${width}.png`) });
    await page.goto('/pilot-mount.html?page=course-edit&mode=paid');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await expect(page.locator('.course-form-wrapper')).not.toContainText('不是向學生收費');
    await expect(page.locator('.course-form-wrapper')).toContainText('單堂費用（元）');
    await expect(page.locator('input[placeholder="1500"]')).toHaveValue('1500');
  });
}
