// @ts-check
// In-app #528 / #5145: real SmartCalendar, committed mock API and full projection.
// Synthetic loopback data only; no credentials, production requests or replica DOM.
import { test, expect } from '@playwright/test';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { previewResponse } from '../preview/previewApi.js';

test.use({ viewport: { width: 390, height: 844 }, timezoneId: 'Asia/Taipei', serviceWorkers: 'block' });

async function installCalendar(page, context, {
  today = '2026-11-09', lessonDate = today, legacyException = false, blockedDeleteId = null,
  originalSlotKnown = true, teacherIds = [5, 6], otherTeacherId = teacherIds[1], notesPilot = false, home = false,
} = {}) {
  await page.clock.install({ time: new Date(today + 'T11:00:00Z') });
  await context.route(url => !['127.0.0.1', 'localhost'].includes(url.hostname), route => route.abort());
  const teacherName = id => id === 9001 ? 'E2E Teacher' : 'Synthetic Teacher';
  const course = {
    id: 99, student_id: 1, student_name: 'Synthetic Move', teacher_id: teacherIds[0],
    teacher_name: teacherName(teacherIds[0]), subject: 'math', class_type: 'one_on_one',
    day_of_week: 1, start_time: '20:00', end_time: '22:00', duration_hours: 2,
    first_class_date: '2026-11-02', status: 'active', payment_type: 'monthly', weeks: [1, 2, 3, 4, 5],
  };
  const other = { ...course, id: 100, student_id: 2, student_name: 'Synthetic Other', teacher_id: otherTeacherId, teacher_name: teacherName(otherTeacherId), start_time: '17:00', end_time: '19:00' };
  let session = { id: 7001, student_class_id: 99, student_id: 1, student_name: 'Synthetic Move', teacher_id: course.teacher_id,
    session_date: lessonDate, start_time: '20:00', end_time: '22:00', status: 'scheduled' };
  const otherSession = { ...session, id: 7002, student_class_id: 100, student_id: 2, student_name: 'Synthetic Other', teacher_id: otherTeacherId, start_time: '17:00', end_time: '19:00' };
  const writes = [];
  const projections = [];
  const deletions = [];
  const sentences = [];
  let exceptions = [];
  if (legacyException) {
    const anchor = { id: 8002, student_course_id: 99, student_id: 1, teacher_id: 5,
      schedule_date: lessonDate, start_time: '20:00', end_time: '22:00', status: 'rescheduled', type: 'normal' };
    const unrelated = { ...anchor, id: 8001, schedule_date: '2026-11-07', start_time: '18:00' };
    const destination = { ...anchor, id: 8003, start_time: '19:30', end_time: '21:30', status: 'scheduled',
      ...(originalSlotKnown ? { original_schedule_date: lessonDate, original_start_time: '20:00' } : {}) };
    exceptions = [unrelated, anchor, destination];
  }
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const url = new URL(request.url());
    const json = body => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
    if (notesPilot && url.pathname === '/api/v1/schedule-chain') {
      return json({ enabled: url.searchParams.get('branch_id') === '1', notes_count: 1 });
    }
    if (notesPilot && url.pathname === '/api/v1/scheduling-notes') {
      expect(url.searchParams.get('branch_id')).toBe('1');
      return json({ data: [{ id: 7, student_id: 1, student_name: '測試甲', text: '週一不排課' }] });
    }
    if (notesPilot && request.method() === 'DELETE' && url.pathname === '/api/v1/scheduling-notes/7') {
      deletions.push(url.searchParams.get('branch_id'));
      return json({ removed: deletions.length > 1 });
    }
    if (home && url.pathname === '/api/v1/schedules/leave-cascade-preview') return json({ applicable: false }); // a read sent as POST
    if (home && url.pathname === '/api/v1/me') return json({ id: 9001, role: 'director', name: 'E2E Director', campuses: [1], must_change_password: false });
    if (home && url.pathname === '/api/v1/campuses') return json([{ id: 1, name: 'Synthetic Campus' }]);
    if (request.method() === 'POST' && url.pathname === '/api/v1/learning-records/reschedule-session') {
      const payload = request.postDataJSON();
      writes.push(payload);
      expect(payload).toMatchObject({ student_class_id: 99, old_date: session.session_date,
        old_start_time: session.start_time, ensure_schedule_exception: true });
      const anchor = { id: 8000 + writes.length * 2, student_course_id: 99, student_id: 1, teacher_id: course.teacher_id,
        schedule_date: session.session_date, start_time: session.start_time, status: 'rescheduled' };
      session = { ...session, session_date: payload.new_date, start_time: payload.start_time, end_time: payload.end_time };
      exceptions = [anchor, { ...anchor, id: anchor.id + 1, original_schedule_id: anchor.id,
        schedule_date: session.session_date, start_time: session.start_time, end_time: session.end_time, status: 'scheduled' }];
      return json({ committed: true, session_id: 7001 });
    }
    if (request.method() === 'DELETE' && url.pathname.startsWith('/api/v1/schedules/')) {
      const id = Number(url.pathname.split('/').at(-1));
      deletions.push(id);
      if (id === blockedDeleteId) {
        return route.fulfill({ status: 422, json: { message: '這筆排課已有核准評量，無法刪除。' } });
      }
      exceptions = exceptions.filter(row => row.id !== id);
      return json({ message: 'Deleted' });
    }
    if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method())) {
      // #6468: the assistant keeps the kind of sentence and how it ended; it changes no lesson.
      if (home && url.pathname.startsWith('/api/v1/assistant-sentences')) {
        sentences.push(request.postDataJSON());
        return json({ id: 1, saved: true });
      }
      // Telemetry has no business effect in this local fixture.
      if (url.pathname === '/api/v1/adoption/events') return route.fulfill({ status: 204, body: '' });
      throw new Error(`Unexpected synthetic write: ${request.method()} ${url.pathname}`);
    }
    const teacher = url.searchParams.get('teacher_id');
    if (url.pathname === '/api/v1/student-classes') {
      const data = teacher ? [course, other].filter(row => row.teacher_id === Number(teacher)) : [course, other];
      return json({ data, last_page: 1, total: data.length });
    }
    if (url.pathname === '/api/v1/schedules') return json({ data: exceptions });
    if (url.pathname === '/api/v1/class-sessions/projection') {
      const teacherView = new URL(page.url()).searchParams.get('role') === 'teacher';
      expect(teacher).toBe(teacherView ? '9001' : null);
      expect(url.searchParams.get('branch_id')).toBe(teacherView ? null : '1');
      const start = url.searchParams.get('start');
      const end = url.searchParams.get('end');
      const rows = (legacyException ? [otherSession] : [session, otherSession, ...(home ? [{ ...otherSession, id: 7003, session_date: '2026-11-16' }] : [])])
        .filter(row => row.session_date >= start && row.session_date <= end && (!teacher || row.teacher_id === Number(teacher)));
      projections.push(rows.map(row => ({ ...row })));
      return json({ api_kind: 'projection', completeness: 'full', data: rows,
        by_class: Object.fromEntries([99, 100].map(id => [id, rows.filter(row => row.student_class_id === id)])) });
    }
    if (url.pathname === '/api/v1/students') return json({ data: [{ id: 1, name: course.student_name }, { id: 2, name: other.student_name }] });
    if (url.pathname === '/api/v1/teachers') return json({ data: teacherIds.map(id => ({ id, name: teacherName(id), username: teacherName(id), branch_ids: [1] })) });
    if (url.pathname === '/api/v1/subjects') return json({ data: [{ value: 'math', label: 'Math' }] });
    if (url.pathname === '/api/v1/branches') return json([{ id: 1, name: 'Synthetic Campus' }]);
    return json({ data: [], total: 0, last_page: 1 });
  });
  if (home) { // the whole app, on the director's home page
    await page.goto('/pilot-mount.html?page=app');
    await dismissOverlays(page);
    return { writes, projections, deletions, sentences };
  }
  await page.goto('/pilot-mount.html?page=calendar&role=director');
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
  await page.getByRole('button', { name: '週檢視', exact: true }).click();
  const card = page.locator('.course-block').filter({ hasText: 'Synthetic Move' });
  if (lessonDate === today) {
    await expect(card).toHaveCount(1);
    await expect(card).toHaveAttribute('aria-label', legacyException ? /19:30/ : /20:00/);
  }
  return { card, writes, projections, deletions, sentences, get session() { return session; } };
}

test('6468: the director can verify an uncertain deletion without a repeat write', async ({ page, context }) => {
  const { writes, deletions } = await installCalendar(page, context, { notesPilot: true });
  await page.getByText('篩選與更多操作', { exact: true }).click();
  const trigger = page.getByTestId('scheduling-notes-trigger');
  await expect(trigger).toHaveText('排課筆記（1）');
  await trigger.click();
  const remove = page.getByRole('button', { name: '刪除筆記：測試甲 週一不排課' });
  await remove.click();
  await expect(page.getByRole('alert').filter({ hasText: '不確定' })).toBeVisible();
  await expect(remove).toBeDisabled();
  await expect(page.getByTestId('scheduling-note-item')).toHaveCount(1);
  expect(deletions).toEqual(['1']);
  await page.getByRole('alert').getByRole('button', { name: '重新整理' }).click();
  await expect(remove).toBeEnabled();
  expect(deletions).toHaveLength(1);
  await remove.click();
  await expect(page.getByTestId('scheduling-notes-empty')).toBeVisible();
  expect(deletions).toEqual(['1', '1']);
  expect(writes).toHaveLength(0);
  await page.keyboard.press('Escape');
  await expect(trigger).toHaveText('排課筆記');
});

test('6468: the real calendar drops notes when another tab switches the account', async ({ page, context }) => {
  const { deletions } = await installCalendar(page, context, { notesPilot: true });
  await page.getByText('篩選與更多操作', { exact: true }).click();
  await page.getByTestId('scheduling-notes-trigger').click();
  const remove = page.getByRole('button', { name: '刪除筆記：測試甲 週一不排課' });
  await expect(remove).toBeVisible();
  await page.evaluate(() => localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 9555, role: 'director' } })));
  await remove.click();
  await expect(page.getByTestId('scheduling-notes-list')).toHaveCount(0);
  expect(deletions).toHaveLength(0);
});

for (const width of [390, 1280]) {
  test(`6468: one sentence on the home page fills in the usual dialogs and saves only on confirm, at ${width}px`, async ({ page, context }, info) => {
    await page.setViewportSize({ width, height: 900 });
    const { writes, sentences } = await installCalendar(page, context, { notesPilot: true, home: true });
    const assistant = page.getByTestId('director-assistant');
    const box = assistant.getByRole('textbox', { name: '跟主任助理說要做什麼' });
    await expect(box).toBeVisible();
    for (const control of await assistant.locator('input, button').all()) {
      expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('home.png') });

    await box.fill('Synthetic Move 週二 請假');
    await box.press('Enter');
    await expect(assistant.getByRole('log')).toContainText('11/10（週二）找不到課');
    await expect(assistant.getByRole('button')).toHaveText(['送出', 'Synthetic Move 下週三 請假', '課表']);

    await box.fill('請假');
    await box.press('Enter');
    await expect(page.getByRole('heading', { name: '家長請假', exact: true })).toBeInViewport();

    await box.fill('Synthetic Move 週一 改 週五 18:00');
    await box.press('Enter');
    const move = page.getByRole('dialog', { name: '調課', exact: true });
    await expect(move.getByLabel('新日期')).toHaveValue('2026-11-13');
    await expect(move.getByLabel('新開始時間')).toHaveValue('18:00');
    await expect(move).toContainText('Synthetic Move');
    await page.screenshot({ path: info.outputPath('filled.png') });
    await move.getByRole('button', { name: '取消', exact: true }).click();
    await expect(move).toBeHidden();
    await expect.poll(() => sentences.map((x) => x.outcome ?? [x.understood, x.action])).toEqual([[true, null], [true, 'leave-list'], [true, 'reschedule'], 'cancelled']);

    // Back home and again: the kept-alive calendar goes to another week and opens that lesson.
    await page.goBack();
    await box.fill('Synthetic Other 下週一 17:00 請假');
    await box.press('Enter');
    const leave = page.getByRole('dialog').filter({ hasText: 'Synthetic Other' });
    await expect(leave).toContainText('請假');
    await expect(leave.locator('input[type="date"]')).toHaveValue('2026-11-16');
    expect(writes).toHaveLength(0);
    await leave.getByRole('button', { name: '取消', exact: true }).click();

    // Confirmed in the usual dialog: only then is the lesson moved, and the record says so.
    await page.goBack();
    await box.fill('Synthetic Move 週一 改 週五 18:00');
    await box.press('Enter');
    const saved = page.waitForEvent('dialog');
    const submit = move.getByRole('button', { name: '確認調課', exact: true }).click();
    await (await saved).accept();
    await submit;
    expect(writes).toHaveLength(1);
    expect(JSON.stringify(sentences)).not.toMatch(/Synthetic|週/); // the kind of sentence, never its words
    await expect.poll(() => sentences.slice(-2).map((x) => x.outcome ?? x.action)).toEqual(['reschedule', 'confirmed']);
  });
}

test('6468: a campus that is not a pilot has no assistant', async ({ page, context }) => {
  await installCalendar(page, context, { home: true });
  await expect(page.getByRole('heading', { name: '今天', exact: true })).toBeVisible();
  await expect(page.getByTestId('director-assistant')).toHaveCount(0);
});

// The preview's own demo data (frontend/preview/previewApi.js), in the real app: every sentence ends in a dialog, a page or an answer.
async function openDemoHome(page, context, today) {
  await page.clock.install({ time: new Date(today + 'T11:00:00+08:00') });
  await context.route(url => !['127.0.0.1', 'localhost'].includes(url.hostname), route => route.abort());
  let blocked = false;
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    if (blocked) return route.abort();
    const headers = { ...request.headers(), authorization: 'Bearer preview-director-token' };
    globalThis.location = new URL(page.url()); // the preview API reads which page is open
    const hit = await previewResponse(new URL(request.url()), new Request(request.url(), { method: request.method(), headers, body: request.postData() ?? undefined }));
    return route.fulfill({ status: hit?.status ?? 503, contentType: 'application/json', body: JSON.stringify(hit?.body ?? {}) });
  });
  await page.goto('/pilot-mount.html?page=app');
  await dismissOverlays(page);
  await expect(page.getByTestId('director-assistant')).toBeVisible();
  return { cutLine: () => { blocked = true; } };
}

// A Thursday, a Sunday and a Wednesday: the examples say 下週三, so they must work whatever today is.
for (const [today, wednesday] of [['2026-12-24', '2026-12-30'], ['2027-02-28', '2027-03-03'], ['2027-06-09', '2027-06-16']]) {
  test(`6468: each example works in the demo on ${today}`, async ({ page, context }, info) => {
    await openDemoHome(page, context, today);
    const assistant = page.getByTestId('director-assistant');
    const examples = await assistant.locator('button[type="button"]').allInnerTexts();
    expect(examples).toEqual(['王小明 下週三 請假', '王小明 下週三 換老師', '找下週能排的時段']);

    await assistant.getByRole('button', { name: examples[0] }).click();
    const leave = page.getByRole('dialog').filter({ hasText: '王小明' });
    await expect(leave).toContainText('請假');
    await expect(leave.locator('input[type="date"]')).toHaveValue(wednesday);

    await page.goto('/pilot-mount.html?page=app');
    await dismissOverlays(page);
    await assistant.getByRole('button', { name: examples[1] }).click();
    const substitute = page.getByRole('dialog', { name: '換代課老師' });
    await expect(substitute).toContainText(`${wednesday} 16:00~18:00`);
    await expect(substitute).toContainText('有空');
    await page.screenshot({ path: info.outputPath('substitute.png') });

    await page.goto('/pilot-mount.html?page=app');
    await dismissOverlays(page);
    await assistant.getByRole('button', { name: examples[2] }).click();
    const slots = assistant.getByRole('log').getByRole('button');
    await expect(slots).toHaveCount(5);
    await assistant.screenshot({ path: info.outputPath('slots.png') });
    const [, month, day] = /^(\d+)\/(\d+)/.exec(await slots.last().innerText());
    await slots.last().click();
    await expect(page.getByPlaceholder('輸入學生姓名搜尋')).toBeVisible();
    const chosen = `${today.slice(0, 4) * 1 + (Number(month) < Number(today.slice(5, 7)) ? 1 : 0)}-${month.padStart(2, '0')}-${day.padStart(2, '0')}`;
    await expect(page.locator('.universal-scheduler-modal .form-group').filter({ hasText: '開課日 *' }).locator('input[type="date"]')).toHaveValue(chosen); // the day that was tapped, not today
    await expect(page.getByText('通知對象目前不在這份課表')).toHaveCount(0);
    await page.screenshot({ path: info.outputPath('new-course.png') });

    await page.goto('/pilot-mount.html?page=app');
    await dismissOverlays(page);
    await assistant.getByRole('textbox').fill('下週 英文 找時段');
    await assistant.getByRole('textbox').press('Enter');
    await slots.first().click();
    await expect(page.getByPlaceholder('輸入學生姓名搜尋')).toBeVisible();
    await expect(page.locator('select').filter({ has: page.locator('option[value="English"]') }).first()).toHaveValue('English');

    await page.goto('/pilot-mount.html?page=app');
    await dismissOverlays(page);
    await assistant.getByRole('textbox').fill('王同學下週三晚上有沒有空');
    await assistant.getByRole('textbox').press('Enter');
    await slots.filter({ hasText: '測試老師' }).click();
    const extra = page.getByRole('dialog', { name: '加課' });
    await expect(extra).toContainText('王小明');
    await expect(extra.getByLabel('日期')).toHaveValue(wednesday);
    await expect(extra.getByLabel('開始時間')).toHaveValue('18:00');
    await expect(extra).toContainText('20:00'); // the length the free teacher was checked for
    await expect(extra.getByRole('button', { name: '確認加課' })).toBeEnabled();
    await page.screenshot({ path: info.outputPath('extra.png') });
  });
}

test('6468: a teacher away for a day opens the leave window filled in, and lists that day', async ({ page, context }, info) => {
  await openDemoHome(page, context, '2026-12-24');
  const box = page.getByTestId('director-assistant').getByRole('textbox');
  await box.fill('測試老師 下週三 不請假');
  await box.press('Enter');
  await expect(page.getByTestId('director-assistant').getByRole('log')).toContainText('看不懂「不」');
  await box.fill('測試老師 下週三 請假');
  await box.press('Enter');
  const leave = page.getByRole('dialog', { name: '老師請假批次代課' });
  await expect(leave.locator('select')).toHaveValue('3000');
  await expect(leave.locator('input[type="date"]').first()).toHaveValue('2026-12-30');
  await expect(leave.locator('input[type="date"]').last()).toHaveValue('2026-12-30');
  await page.screenshot({ path: info.outputPath('teacher-leave.png') });
  await leave.getByRole('button', { name: '查看受影響堂次' }).click();
  await expect(leave).toContainText('2026-12-30 · 16:00~18:00');
  await expect(leave).toContainText('王小明');
  await expect(page.getByText('通知對象目前不在這份課表')).toHaveCount(0);
  // On a landscape phone the footer used to be clipped by the outer modal.
  await page.setViewportSize({ width: 844, height: 390 });
  await leave.getByLabel('全部指派同一代課老師').selectOption('3001');
  await leave.getByRole('button', { name: '送出批次代課' }).click();
  const confirm = leave.getByRole('alertdialog');
  await expect(confirm.getByRole('button', { name: '再看看' })).toBeFocused();
  await expect(confirm).toContainText('測試老師');
  await page.keyboard.press('Escape');
  await expect(confirm).toHaveCount(0);
  await expect(leave.getByRole('button', { name: '送出批次代課' })).toBeFocused();
  await page.setViewportSize({ width: 320, height: 568 });
  await expect.poll(() => leave.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
  await leave.getByRole('button', { name: '返回' }).click();
  await expect(leave.getByLabel('請假老師')).toHaveValue('3000');
});

test('6468: several days of leave open one leave window per lesson, also in another week', async ({ page, context }, info) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openDemoHome(page, context, '2026-12-24');
  const assistant = page.getByTestId('director-assistant');
  await assistant.getByRole('textbox').fill('王小明 下週三到下下週三 請假');
  await assistant.getByRole('textbox').press('Enter');
  const lessons = assistant.getByRole('log').getByRole('button');
  await expect(lessons).toHaveText(['12/30（週三）16:00 數學', '1/6（週三）16:00 數學']);
  await assistant.screenshot({ path: info.outputPath('several-days.png') });
  for (const [turn, date] of ['2026-12-30', '2027-01-06'].entries()) {
    await lessons.nth(turn).click();
    const leave = page.getByRole('dialog').filter({ hasText: '王小明' });
    await expect(leave).toContainText('請假');
    await expect(leave).toContainText(date);
    await page.screenshot({ path: info.outputPath(`leave-${date}.png`) });
    await leave.getByRole('button', { name: '取消' }).click();
    await expect(leave).toHaveCount(0);
    await page.goBack();
    await expect(assistant).toBeVisible();
  }
});

test('6468: 「到了」 opens the roll call on that one lesson with the status chosen, and saves nothing by itself', async ({ page, context }, info) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const writes = [];
  page.on('request', (request) => { if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/attendance') writes.push(request.url()); });
  await openDemoHome(page, context, new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Taipei' }).format(new Date())); // the demo's roll call is today's
  const assistant = page.getByTestId('director-assistant');
  const say = async (text) => { await assistant.getByRole('textbox').fill(text); await assistant.getByRole('textbox').press('Enter'); };
  await say('測試學生乙 今天 還沒到');
  await expect(assistant.getByRole('log')).toContainText('看不懂「還」');
  await say('測試學生乙 今天 遲到');
  const list = page.locator('[data-guide="attendance-pending-list"]');
  await expect(list.getByRole('searchbox')).toHaveValue('測試學生乙 18:00');
  const card = list.locator('.att-card');
  await expect(card).toHaveCount(1);
  await expect(card).toContainText('測試學生乙');
  await expect(card.getByRole('button', { name: '遲到' })).toHaveAttribute('aria-pressed', 'true');
  await expect(card).toBeInViewport({ ratio: 0.9 });
  await page.screenshot({ path: info.outputPath('roll-call.png') });
  expect(writes).toEqual([]);
  // Opened again by hand, the page is the plain one.
  await page.goBack();
  await say('點名');
  await expect(list).toBeVisible();
  await expect(list.getByRole('searchbox')).toHaveCount(0);
});

test('6468: an unknown sentence, a wrong name, a cut line and a campus round trip all get an answer', async ({ page, context }) => {
  await page.setViewportSize({ width: 1528, height: 900 });
  const { cutLine } = await openDemoHome(page, context, '2026-12-24');
  const assistant = page.getByTestId('director-assistant');
  const box = assistant.getByRole('textbox');
  const answers = assistant.getByRole('log');
  const say = async (text) => { await box.fill(text); await box.press('Enter'); await expect(answers).toContainText(text); };

  await say('天氣真好');
  await expect(answers).toContainText('我會調課、請假');
  await say('王小明');
  await expect(answers).toContainText('王小明要做什麼？');

  // Another campus and back, on another page: this used to leave the box silent.
  await page.getByRole('button', { name: /學生/ }).first().click();
  await expect(assistant).toBeHidden();
  const campus = page.locator('select').filter({ hasText: '東湖分校' }).first();
  await campus.selectOption({ label: '東湖分校' });
  await campus.selectOption({ label: '內湖分校' });
  await page.goBack();
  await say('王曉明 下週三 請假');
  await answers.getByRole('button', { name: '王小明', exact: true }).click();
  await expect(page.getByRole('dialog').filter({ hasText: '王小明' })).toContainText('請假');

  await page.goto('/pilot-mount.html?page=app');
  await dismissOverlays(page);
  await expect(assistant).toBeVisible();
  cutLine();
  await say('王小明 下週三 請假');
  await expect(answers).toContainText('什麼都沒有改，請再試一次');
});

test('6698: a rejected time can be corrected, a lost receipt cannot be resent', async ({ page, context }) => {
  const { card, writes } = await installCalendar(page, context);
  const attempts = [];
  await page.route('**/api/v1/learning-records/reschedule-session', route => {
    attempts.push(route.request().postDataJSON().start_time);
    if (attempts.length === 1) return route.fulfill({ status: 409, json: { message: '時段已滿' } });
    return route.abort('connectionclosed');
  });
  await card.click();
  await page.getByRole('button', { name: '調課或換老師', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: '改這堂課' });
  const submit = dialog.getByRole('button', { name: '確認調課', exact: true });
  await dialog.getByLabel('新開始時間').selectOption('17:30');
  await submit.click();
  await expect(dialog).toContainText('時段已滿');
  await dialog.getByLabel('新開始時間').selectOption('18:00');
  await submit.click();
  await expect(dialog).toContainText('未能確認結果');
  await expect(submit).toBeDisabled();
  await dialog.press('Enter');
  expect(attempts).toEqual(['17:30', '18:00']);
  expect(writes).toEqual([]);
});

test('#6783: a director can stay on the calendar and keep the attempted change without another write', async ({ page, context }) => {
  const { card, writes } = await installCalendar(page, context);
  let calls = 0;
  await page.route('**/api/v1/teachers/availability?**', route => route.fulfill({ json: {
    date: '2026-11-09', teachers: [{ teacher_id: 6, busy_slots: [] }],
  } }));
  await page.route('**/api/v1/class-sessions/7001/substitute', route => {
    calls++;
    return route.fulfill({ status: 422, json: {
      code: 'lesson_subject_conflict', message: '同方案的物理在 2026-11-09 20:00 已有堂次。這次沒有換老師，請先核對原課。',
      existing_lesson: { course_id: 111, session_id: null },
    } });
  });
  await card.click();
  await page.getByRole('button', { name: '調課或換老師', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: '改這堂課' });
  await dialog.getByLabel(/不換老師/).uncheck();
  await dialog.getByTestId('lesson-teacher').selectOption('6');
  await dialog.getByLabel('原因（選填）').fill('先查這一堂');
  await dialog.getByRole('button', { name: '確認換老師' }).click();
  const prompt = page.getByRole('alertdialog');
  await expect(prompt.getByRole('button', { name: '查看這門課的堂次' })).toBeVisible();
  await prompt.getByRole('button', { name: '留在這裡' }).click();
  await expect(prompt).toBeHidden();
  await expect(dialog.getByLabel('原因（選填）')).toHaveValue('先查這一堂');
  await expect(dialog.getByTestId('lesson-teacher')).toHaveValue('6');
  expect(calls).toBe(1);
  expect(writes).toEqual([]);
});

for (const [move, legacy] of [[false, false], [true, false], [true, true]]) {
  test('6698: a substituted lesson uses one write with time change = ' + move + (legacy ? ' on the legacy server' : ''), async ({ page, context }) => {
    const { card, writes } = await installCalendar(page, context);
    const calls = [];
    const reads = [];
    const revision = legacy ? undefined : 'dc69303c-7813-44a0-9641-9f69e6f03f50';
    const undos = [];
    await page.route('**/api/v1/class-sessions/7001/substitute/undo', route => {
      undos.push(route.request().postDataJSON());
      if (!move) return route.fulfill({ status: 409, json: { message: '這堂課已有更新' } });
      return route.fulfill({ json: { class_session_id: 7001, substitution_revision: revision } });
    });
    let commit;
    const proceed = new Promise(resolve => { commit = resolve; });
    await page.route('**/api/v1/teachers/availability?**', route => {
      const q = new URL(route.request().url()).searchParams;
      reads.push(q.get('date'));
      expect(q.get('exclude_student_id')).toBe('1');
      expect(q.get('start_time')).toBe(move ? '17:30' : '20:00');
      expect(q.getAll('teacher_ids[]')).toEqual(['6']);
      return route.fulfill({ json: { date: q.get('date'), teachers: [{ teacher_id: 6, busy_slots: [] }] } });
    });
    await page.route('**/api/v1/class-sessions/*/substitute', async route => {
      const body = route.request().postDataJSON();
      calls.push([new URL(route.request().url()).pathname, body]);
      await proceed;
      return route.fulfill({ json: {
        class_session_id: 7001, substitute_teacher_id: 6, rescheduled: move, substitution_revision: revision, undo_window_seconds: 25,
        session_date: body.new_date || '2026-11-09',
        start_time: body.new_start_time || '20:00', end_time: body.new_end_time || '22:00',
      } });
    });
    await card.click();
    await page.getByRole('button', { name: '調課或換老師', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '改這堂課' });
    await expect(dialog.getByRole('button', { name: '選擇新時間或老師' })).toBeDisabled();
    await expect(dialog.getByLabel(/不換老師/)).toBeChecked();
    if (move) {
      await dialog.getByLabel('新日期').fill('2026-11-11');
      await dialog.getByLabel('新開始時間').selectOption('17:30');
    }
    expect(reads).toEqual([]);
    await dialog.getByLabel(/不換老師/).uncheck();
    await dialog.getByTestId('lesson-teacher').selectOption('6');
    await dialog.getByLabel('原因（選填）').fill('合成測試');
    await dialog.getByRole('button', { name: move ? '確認調課並換老師' : '確認換老師' }).click();
    await expect.poll(() => calls.length).toBe(1);
    await expect(dialog.getByTestId('lesson-teacher')).toBeDisabled();
    await dialog.press('Enter');
    commit();
    await expect(dialog).toBeHidden();
    expect(writes).toEqual([]);
    expect(calls).toEqual([['/api/v1/class-sessions/7001/substitute', {
      substitute_teacher_id: 6, reason: '合成測試',
      ...(move ? { new_date: '2026-11-11', new_start_time: '17:30', new_end_time: '19:30' } : {}),
    }]]);
    const toast = page.getByRole('status').filter({ hasText: '已指派' });
    if (legacy) {
      await expect(toast).toBeVisible();
      await expect(toast.getByRole('button', { name: '復原', exact: true })).toHaveCount(0);
      expect(undos).toEqual([]);
      return;
    }
    await toast.getByRole('button', { name: '復原', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: move ? '已復原' : '這堂課已有更新' })).toBeVisible();
    expect(undos).toEqual([{ substitution_revision: revision }]);
    expect(writes).toEqual([]);
  });
}

for (const [move, swap] of [[false, false], [true, false], [false, true], [true, true]]) {
  test(`6698: director and assigned teacher see the same lesson (move=${move}, swap=${swap})`, async ({ page, context }, info) => {
    // The teacher pilot signs in as 9001. A substitute receives this session, not its contract.
    const calendar = await installCalendar(page, context, { teacherIds: swap ? [5, 9001] : [9001, 6] });
    const { card, writes, projections, deletions } = calendar;
    const date = move ? '2026-11-11' : '2026-11-09';
    const start = move ? '17:30' : '20:00';
    const end = move ? '19:30' : '22:00';
    if (swap) {
      await page.route('**/api/v1/teachers/availability?**', route => route.fulfill({
        json: { date: new URL(route.request().url()).searchParams.get('date'), teachers: [{ teacher_id: 9001, busy_slots: [] }] },
      }));
      await page.route('**/api/v1/class-sessions/7001/substitute', route => {
        const body = route.request().postDataJSON();
        writes.push(body);
        const lesson = calendar.session;
        Object.assign(lesson, {
          teacher_id: body.substitute_teacher_id, teacher_name: 'E2E Teacher',
          contract_teacher_id: 5, substitute_teacher_id: body.substitute_teacher_id,
          session_date: body.new_date ?? lesson.session_date,
          start_time: body.new_start_time ?? lesson.start_time, end_time: body.new_end_time ?? lesson.end_time,
        });
        return route.fulfill({ json: { ...lesson, class_session_id: lesson.id, rescheduled: !!body.new_date } });
      });
    }
    await card.click();
    await page.getByRole('button', { name: '調課或換老師', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '改這堂課' });
    await expect(dialog.getByLabel(/不換老師/)).toBeChecked();
    if (move) {
      await dialog.getByLabel('新日期').fill(date);
      await dialog.getByLabel('新開始時間').selectOption(start);
    }
    if (swap) {
      await dialog.getByLabel(/不換老師/).uncheck();
      await dialog.getByTestId('lesson-teacher').selectOption('9001');
    }
    await page.screenshot({ path: info.outputPath('director-form.png') });
    if (!swap && !move) {
      await expect(dialog.getByRole('button', { name: '選擇新時間或老師' })).toBeDisabled();
      await dialog.press('Enter');
      await dialog.getByRole('button', { name: '取消', exact: true }).click();
    } else {
      const action = swap ? (move ? '確認調課並換老師' : '確認換老師') : '確認調課';
      await dialog.getByRole('button', { name: action, exact: true }).click();
    }
    await expect(dialog).toBeHidden();
    async function checkWeek(role) {
      await expect(card).toHaveCount(1);
      const teacher = role === 'director' ? ' E2E Teacher' : '';
      await expect(card).toHaveAttribute('aria-label', new RegExp(date + ' ' + start + teacher));
      await card.evaluate(element => element.scrollIntoView({ block: 'center', inline: 'nearest' }));
      await expect(card).toBeInViewport({ ratio: 1 });
      await page.screenshot({ path: info.outputPath(role + '-week.png'), fullPage: true });
    }
    await checkWeek('director');
    const reads = projections.length;
    await page.goto('/pilot-mount.html?page=calendar&role=teacher');
    await expect(page.getByRole('heading', { name: '我的課表' })).toBeVisible();
    await checkWeek('teacher');
    await card.click();
    const details = page.getByRole('dialog', { name: '單堂詳細資訊' });
    await expect(details.getByTestId('calendar-session-student')).toHaveText('Synthetic Move');
    await expect(details).toContainText(date);
    await expect(details).toContainText(start + ' ~ ' + end);
    await page.screenshot({ path: info.outputPath('teacher-detail.png') });
    expect(projections.length).toBeGreaterThan(reads);
    expect(projections.at(-1).find(row => row.id === 7001)).toMatchObject({
      teacher_id: 9001, session_date: date, start_time: start, end_time: end,
    });
    expect(writes).toHaveLength(move || swap ? 1 : 0);
    expect(deletions).toEqual([]);
  });
}

test.describe('Calendar reschedule controls in portrait', () => {
  test.use({ hasTouch: true, isMobile: true });

  for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
    test(`date, time and actions remain touchable at ${viewport.width}px`, async ({ page, context }) => {
      await page.setViewportSize(viewport);
      const { card, writes } = await installCalendar(page, context);
      await card.click();
      await page.getByRole('button', { name: '調課或換老師', exact: true }).click();

      const dialog = page.getByRole('dialog', { name: '改這堂課', exact: true });
      const date = dialog.getByLabel('新日期');
      const time = dialog.getByLabel('新開始時間');
      const cancel = dialog.getByRole('button', { name: '取消', exact: true });
      const submit = dialog.getByRole('button', { name: '確認調課', exact: true });
      await date.fill('2026-11-09');
      await time.selectOption('19:30');
      await expect(submit).toBeEnabled();
      for (const [label, control] of Object.entries({ 新日期: date, 新開始時間: time, 取消: cancel, 確認調課: submit })) {
        await expect(control).toBeInViewport({ ratio: 1 });
        await expect.poll(async () => (await control.boundingBox())?.height, {
          message: `${label} remains at least 44px after the dialog opens`,
        }).toBeGreaterThanOrEqual(44);
      }
      expect(await dialog.evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      await cancel.tap();
      await expect(dialog).toBeHidden();
      expect(writes).toHaveLength(0);
    });
  }
});

for (const width of [390, 820]) {
  test(`6468: a taken slot offers which other lesson to move, at ${width}px`, async ({ page, context }, info) => {
    await page.setViewportSize({ width, height: 900 });
    const { card, writes } = await installCalendar(page, context, { otherTeacherId: 5 });
    const sent = [];
    const slot = (start, end) => ({ date: '2026-11-09', start, end });
    const option = { key: 'swap', moves: [
      { session_id: 7001, requested: true, student_id: 1, student_name: 'Synthetic Move', subject: 'Math', from: slot('20:00', '22:00'), to: slot('17:00', '19:00') },
      { session_id: 7002, requested: false, student_id: 2, student_name: 'Synthetic Other', subject: 'Math', from: slot('17:00', '19:00'), to: slot('20:00', '22:00') },
    ] };
    let notes = [];
    await page.route(/\/api\/v1\/(schedule-chain|scheduling-notes)/, async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname.replace('/api/v1/', '');
      if (request.method() === 'GET') return route.fulfill({ json: { enabled: true } });
      sent.push([path, request.postDataJSON()]);
      expect(request.postDataJSON().branch_id).toBe(1);
      if (path === 'scheduling-notes') {
        notes = [{ id: 1, student_id: 2, student_name: 'Synthetic Other', text: '週一 20:00–22:00 不行' }];
        return route.fulfill({ status: 201, json: notes[0] });
      }
      if (path === 'schedule-chain/plan') return route.fulfill({ json: { options: notes.length ? [{ ...option, key: 'later', moves: [option.moves[0], { ...option.moves[1], to: slot('19:00', '21:00') }] }] : [option], notes, empty_reason: null, fits: false } });
      return route.fulfill({ json: { committed: true } });
    });
    await card.click();
    await page.getByRole('button', { name: '調課或換老師', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '改這堂課', exact: true });
    await expect(dialog.getByRole('button', { name: '幫我看怎麼挪' })).toHaveCount(0);
    await dialog.getByLabel('新開始時間').selectOption('17:00');
    await dialog.getByRole('button', { name: '幫我看怎麼挪' }).click();
    await expect(dialog.getByText('這樣排可以嗎？')).toBeVisible();
    await expect(dialog.getByRole('button', { name: '確認調課', exact: true })).toBeDisabled();
    await dialog.getByRole('button', { name: '就這樣排' }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: info.outputPath('plan.png') });
    await dialog.getByRole('button', { name: '不行', exact: true }).click();
    await page.screenshot({ path: info.outputPath('why.png') });
    await dialog.getByRole('button', { name: '記住：Synthetic Other 週一 20:00 不行' }).click();
    await expect(dialog.getByText('改到 11/9（一）19:00–21:00')).toBeVisible();
    await expect(dialog.getByText('Synthetic Other：週一 20:00–22:00 不行')).toBeVisible();
    expect(await dialog.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
    await page.screenshot({ path: info.outputPath('after-note.png') });
    await dialog.getByRole('button', { name: '就這樣排' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('.twu')).toContainText('兩堂都調好了');
    expect(sent.map(([path]) => path)).toEqual(['schedule-chain/plan', 'scheduling-notes', 'schedule-chain/plan', 'schedule-chain/apply']);
    expect(sent.at(-1)[1]).toMatchObject({ student_class_id: 99, new_date: '2026-11-09', start_time: '17:00', moves: [{ session_id: 7002 }] });
    expect(writes).toHaveLength(0);
  });
}

async function reschedule(page, card, date, start) {
  await card.click();
  await page.getByRole('button', { name: '調課或換老師', exact: true }).click();
  await page.locator('#cal-reschedule-date').fill(date);
  await page.locator('#cal-reschedule-start').selectOption(start);
  const completion = page.waitForEvent('dialog');
  const submit = page.getByRole('button', { name: '確認調課', exact: true }).click();
  const dialog = await completion;
  expect(dialog.type()).toBe('alert');
  expect(dialog.message()).toContain('已從');
  expect(dialog.message()).toContain(`改到 ${date}`);
  expect(dialog.message()).toContain(start);
  await dialog.accept();
  await submit;
  await expect(page.locator('#cal-reschedule-date')).toHaveCount(0);
}

for (const scenario of [
  { title: '拒絕刪除調課時保留紀錄與對話框', id: 8003, width: 390, deletions: [8003], message: '這筆排課已有核准評量，無法刪除。', staysOpen: true },
  { title: '原排課刪除失敗時說明部分結果', id: 8002, width: 402, deletions: [8003, 8002], message: '調課已刪除，原排課紀錄未能確認。這筆排課已有核准評量，無法刪除。', staysOpen: false },
  { title: '原時段不明時只刪除選定的紀錄', id: null, width: 390, deletions: [8003], message: '調課已刪除，原排課紀錄未能確認。請核對原時段。', staysOpen: false, originalSlotKnown: false },
]) {
  test(`6047: ${scenario.title}`, async ({ page, context }) => {
    await page.setViewportSize({ width: scenario.width, height: scenario.width === 390 ? 844 : 874 });
    const { card, deletions } = await installCalendar(page, context, {
      legacyException: true, blockedDeleteId: scenario.id, originalSlotKnown: scenario.originalSlotKnown,
    });
    await card.click();
    const remove = page.getByRole('button', { name: '刪除此調課', exact: true });
    await remove.click();
    const confirm = page.getByRole('alertdialog', { name: '刪除這筆調課？' });
    if (scenario.staysOpen) {
      await confirm.getByRole('button', { name: '取消', exact: true }).click();
      expect(deletions).toEqual([]);
      await remove.click();
    }
    await confirm.getByRole('button', { name: '刪除調課', exact: true }).click();
    if (scenario.staysOpen) {
      await expect(page.getByRole('alert').filter({ hasText: scenario.message })).toBeVisible();
      await expect(remove).toBeEnabled();
    } else {
      await expect(page.locator('[data-slot="app-toast"]')).toContainText(scenario.message);
      await expect(remove).toBeHidden();
    }
    expect(deletions).toEqual(scenario.deletions);
  });
}

test('6047: 已排入堂次的調課使用單堂取消', async ({ page, context }) => {
  const { card, deletions } = await installCalendar(page, context);
  await reschedule(page, card, '2026-11-09', '19:30');
  await card.click();
  await expect(page.getByRole('button', { name: '刪除此調課', exact: true })).toHaveCount(0);
  await expect(page.getByRole('button', { name: /取消本堂/ })).toBeVisible();
  expect(deletions).toHaveLength(0);
});

test('528: sequential earlier moves replace the old card after committed refresh', async ({ page, context }) => {
  const { card, writes, projections } = await installCalendar(page, context);
  for (const start of ['19:30', '18:00']) {
    const count = writes.length;
    await reschedule(page, card, '2026-11-09', start);
    expect(writes).toHaveLength(count + 1);
    await expect(card).toHaveCount(1);
    await expect(card).toHaveAttribute('aria-label', new RegExp(start));
    await expect(card).not.toHaveAttribute('aria-label', /20:00/);
  }
  expect(writes).toHaveLength(2);
  expect(projections.at(-1).find(row => row.id === 7001).start_time).toBe('18:00');
  await expect(page.locator('.course-block').filter({ hasText: 'Synthetic Other' })).toHaveCount(1);
});

test('528: a cross-week move keeps its identity when the destination week is shown', async ({ page, context }) => {
  const { card, writes, projections } = await installCalendar(page, context);
  await reschedule(page, card, '2026-11-16', '19:30');
  expect(projections.at(-1).find(row => row.id === 7001).session_date).toBe('2026-11-16');
  await expect(card).toHaveCount(0);
  await expect(page.locator('.course-block').filter({ hasText: 'Synthetic Other' })).toHaveCount(1);
  await page.getByRole('button', { name: '下一週', exact: true }).click();
  await expect(card).toHaveCount(1);
  await expect(card).toHaveAttribute('aria-label', /19:30/);
  expect(writes).toHaveLength(1);
});

test('597: selecting the sixth calendar week preserves the target date and its lessons', async ({ page, context }) => {
  const { card, writes } = await installCalendar(page, context, {
    today: '2026-11-23', lessonDate: '2026-11-30',
  });
  await page.getByRole('button', { name: '日檢視', exact: true }).click();
  const date = page.getByLabel('選擇日期', { exact: true });
  const activeDate = page.locator('.day-tab.active .day-tab-date');
  await expect(activeDate).toContainText('11/23');
  await date.fill('2026-11-30');
  await expect(activeDate).toContainText('11/30');
  await expect(card).toHaveCount(1);
  await expect(card).toHaveAttribute('aria-label', /20:00/);

  await date.fill('2026-11-29');
  await expect(activeDate).toContainText('11/29');
  await page.getByRole('button', { name: '後一天', exact: true }).click();
  await expect(activeDate).toContainText('11/30');
  await expect(card).toHaveCount(1);
  expect(writes).toHaveLength(0);
});

// Same student, cancelled old contract plus rescheduled renewal: no stale second card.
for (const width of [390, 1280]) {
  test.describe(`568 cancellation refresh at ${width}`, () => {
    test.use({ viewport: { width, height: 900 } });
test('568: cancelled old contract cannot survive a fresh read after renewal reschedule',async({page,context},info)=>{
  await page.clock.install({time:new Date('2026-11-17T09:00:00Z')});
  await context.route(url=>!['127.0.0.1','localhost'].includes(url.hostname),route=>route.abort());
  const oldCourse={id:99,student_id:1,student_name:'Synthetic Move',teacher_id:5,teacher_name:'Synthetic Teacher',
    subject:'english',class_type:'one_on_two',day_of_week:6,start_time:'10:00',end_time:'12:00',duration_hours:2,
    first_class_date:'2026-11-01',status:'active',payment_type:'session',schedule_mode:'count',
    sessions_purchased:4,sessions_used:3,remaining_sessions:1,weeks:[1,2,3,4,5]};
  const renewal={...oldCourse,id:100,first_class_date:'2026-12-05',sessions_used:0,remaining_sessions:4};
  let old={id:7001,student_class_id:99,student_id:1,teacher_id:5,session_date:'2026-11-21',start_time:'10:00',end_time:'12:00',status:'scheduled'};
  let moved={...old,id:7002,student_class_id:100,session_date:'2026-12-05'};
  const writes=[],projections=[];let exceptions=[];
  await page.route('**/api/v1/**',async route=>{
    const req=route.request(),url=new URL(req.url()),json=body=>route.fulfill({json:body});
    if(req.method()==='POST'&&url.pathname==='/api/v1/learning-records/reschedule-session'){
      const data=req.postDataJSON();writes.push(data);
      expect(data).toMatchObject({student_class_id:100,old_date:'2026-12-05',new_date:'2026-11-21',ensure_schedule_exception:true});
      // Represents the already-committed old-course cancellation, not a duplicate DB booking.
      old={...old,status:'cancelled'};oldCourse.sessions_used=4;oldCourse.remaining_sessions=0;
      moved={...moved,session_date:data.new_date,start_time:data.start_time,end_time:data.end_time};
      exceptions=[{id:8000,student_course_id:100,student_id:1,teacher_id:5,schedule_date:'2026-12-05',start_time:'10:00',status:'rescheduled'},
        {id:8001,original_schedule_id:8000,student_course_id:100,student_id:1,teacher_id:5,schedule_date:'2026-11-21',start_time:'10:00',end_time:'12:00',status:'scheduled'}];
      return json({committed:true,session_id:7002});
    }
    if(!['GET','HEAD','OPTIONS'].includes(req.method())){
      if(url.pathname==='/api/v1/adoption/events')return route.fulfill({status:204,body:''});
      throw Error(`Unexpected synthetic write ${req.method()} ${url.pathname}`);
    }
    if(url.pathname==='/api/v1/student-classes')return json({data:[oldCourse,renewal],last_page:1,total:2});
    if(url.pathname==='/api/v1/schedules')return json({data:exceptions});
    if(url.pathname==='/api/v1/class-sessions/projection'){
      const rows=[old,moved].filter(r=>r.session_date>=url.searchParams.get('start')&&r.session_date<=url.searchParams.get('end'));
      projections.push(structuredClone(rows));
      return json({api_kind:'projection',completeness:'full',data:rows,
        by_class:Object.fromEntries([99,100].map(id=>[id,rows.filter(r=>r.student_class_id===id)]))});
    }
    if(url.pathname==='/api/v1/students')return json({data:[{id:1,name:'Synthetic Move'}]});
    if(url.pathname==='/api/v1/teachers')return json({data:[{id:5,name:'Synthetic Teacher',username:'Synthetic Teacher',branch_ids:[1]}]});
    if(url.pathname==='/api/v1/subjects')return json({data:[{value:'english',label:'English'}]});
    if(url.pathname==='/api/v1/branches')return json([{id:1,name:'Synthetic Campus'}]);
    return json({data:[],total:0,last_page:1});
  });
  await page.goto('/pilot-mount.html?page=calendar&role=director');
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready','1');
  await page.getByRole('button',{name:'週檢視',exact:true}).click();
  const card=page.locator('.course-block').filter({hasText:'Synthetic Move'});
  await expect(card).toHaveCount(1);
  for(let i=0;i<2;i++)await page.getByRole('button',{name:'下一週',exact:true}).click();
  await expect(card).toHaveCount(1);await card.click();
  await page.getByRole('button',{name:'調課或換老師',exact:true}).click();
  await page.locator('#cal-reschedule-date').fill('2026-11-21');
  await page.locator('#cal-reschedule-start').selectOption('10:00');
  const completion=page.waitForEvent('dialog');
  const submit=page.getByRole('button',{name:'確認調課',exact:true}).click();
  const dialog=await completion;expect(dialog.message()).toContain('改到 2026-11-21');await dialog.accept();await submit;
  expect(writes).toHaveLength(1);
  expect(projections.at(-1).find(r=>r.id===7001).status).toBe('cancelled');
  for(let i=0;i<2;i++)await page.getByRole('button',{name:'上一週',exact:true}).click();
  await page.screenshot({path:info.outputPath('after-renewal-reschedule.png')});
  console.log('Fresh projection has cancelled old row; rendered matching cards:',await card.count());
  await expect(card).toHaveCount(1);
});

  });
}

test('6468: a separate week and weekday only opens that date across a year boundary', async ({ page, context }) => {
  await openDemoHome(page, context, '2026-12-24');
  const assistant = page.getByTestId('director-assistant');
  await assistant.getByRole('textbox').fill('下週的星期五 找時段');
  await assistant.getByRole('textbox').press('Enter');
  const slots = assistant.getByRole('log').getByRole('button');
  await expect(slots.first()).toBeVisible();
  for (const label of await slots.allInnerTexts()) expect(label).toMatch(/^0?1\/0?1(?:\D|$)/);
  await slots.first().click();
  await expect(page.locator('.universal-scheduler-modal .form-group').filter({ hasText: '開課日 *' }).locator('input[type="date"]')).toHaveValue('2027-01-01');
});
