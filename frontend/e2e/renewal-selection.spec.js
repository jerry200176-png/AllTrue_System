import { test, expect } from '@playwright/test';
import { dismissOverlays } from './fixtures/dismissOverlays.js';

const director = { id: 9001, role: 'director', name: '合成主任', campuses: [1], must_change_password: false };
const slots = [{ day: 2, start_time: '16:15', duration_minutes: 60 }];
const courses = [1, 2, 3].map(i => ({
  id: 40 + i, student_id: 90 + i, student_name: '合成續課學生' + i, subject: i === 2 ? 'Science' : 'Math', subject_name: ['作文', '自然', '數學'][i - 1],
  student: { CampusID: 1 }, branch_id: 1, class_type: 'one_on_one', schedule_mode: 'count', ScheduleMode: 'count',
  payment_type: 'session', payment_status: 'renew_needed', payable_outstanding: 0, status: 'active',
  sessions_purchased: 8, sessions_used: 9 - i, remaining_sessions: i - 1, rate_per_30min: 1000, rate_unit: 'session',
  teacher_id: 35, teacher_name: '原老師', scheduling_policy: 'auto_recurrence', day_time_slots: slots,
}));

async function begin(page, baseURL, lost) {
  // This scenario mounts the local Vite fixture and supplies synthetic API responses.
  expect(new URL(baseURL).origin).toBe('http://127.0.0.1:5177');
  const confirms = [], previews = [], unexpected = [];
  await page.addInitScript(user => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'local-e2e-only', user }));
    localStorage.setItem('app_branch', '1');
    localStorage.setItem('alltrue_text_size', 'large');
    Object.defineProperty(navigator, 'standalone', { value: true });
  }, director);
  await page.route('**/*', route => {
    const req = route.request();
    const { origin, pathname: path, searchParams } = new URL(req.url());
    if (origin !== new URL(baseURL).origin) return route.abort();
    if (!path.startsWith('/api/')) return route.continue();
    const json = data => route.fulfill({ json: data });
    if (path === '/api/v1/me') return json(director);
    if (path.endsWith('/branches') || path.endsWith('/campuses')) return json([{ id: 1, name: '合成分校', code: 'test' }]);
    if (path.endsWith('/pin/status')) return json({ verified: true, pin_set: true });
    if (path.endsWith('/alerts/tuition')) return json(courses);
    if (path.endsWith('/students')) return json({ data: [], total: 0 });
    if (path.endsWith('/teachers')) return json([{ id: 50, name: '新老師' }]);
    if (path.endsWith('/student-classes') && req.method() === 'GET') {
      const found = courses.find(c => c.id === Number(searchParams.get('course_id')));
      return json({ data: found ? [{ ...found, payment_status: 'paid',
        is_active_course: found.id !== 41, history_reason: found.id === 41 ? 'completed' : null }] : [], last_page: 1 });
    }
    const c = courses.find(x => path.includes('/student-classes/' + x.id + '/'));
    const dates = { first_session_date: '2027-01-05', last_session_date: '2027-02-23', created_sessions: 8 };
    if (c && path.endsWith('/renewal-preview')) {
      const payload = req.postDataJSON();
      previews.push([c.id, payload]);
      const blockers = c.id === 43 ? [{ message: '時段衝突，請重新選擇' }]
        : lost && confirms.length ? [{ code: 'possible_duplicate_batch', duplicate_course_id: 81 }] : [];
      return json({ preview_id: 'p' + c.id, state_hash: 'h' + c.id, mode: 'purchase_batch', severity: 'ok',
        source_course: { id: c.id, student_id: c.student_id, billing_campus_id: 1, schedule_mode: 'count' },
        proposed_course: { teacher_id: payload.teacher_id, sessions: 8, charge: 8000 }, billing: { amount_due: 8000 },
        schedule: { ...dates, day_time_slots: payload.day_time_slots || slots }, blockers });
    }
    if (c && path.endsWith('/renewal-confirm')) {
      const body = req.postDataJSON();
      confirms.push([c.id, body]);
      if (lost) return route.abort('failed');
      return json({ receipt_id: 'r' + c.id, preview_id: body.preview_id, mode: 'purchase_batch', source_course: { id: c.id },
        new_course: { ...dates, id: c.id + 40, teacher_id: body.payload.teacher_id, session_count: 8, paid: 0, charge: 8000 } });
    }
    if (req.method() !== 'GET' && !path.endsWith('/adoption/events')) unexpected.push(path);
    return json({ data: [], last_page: 1, total: 0 });
  });
  await page.goto('/app-pilot-mount.html?app_page=tuition-collect&branch_id=1');
  await dismissOverlays(page);
  await page.getByTestId('bill-filter-renew').click();
  await page.getByTestId('bill-select-all').click();
  const start = page.getByTestId('bill-review-renewals');
  await expect(start).toHaveText('逐門續課 3 門');
  await start.click();
  return { confirms, previews, unexpected };
}

for (const width of [390, 1280]) {
  test('逐門續課校驗舊老師、換老師及衝突 @' + width, async ({ page, baseURL }) => {
    await page.setViewportSize({ width, height: 844 });
    const { confirms, previews, unexpected } = await begin(page, baseURL, false);
    const form = page.getByRole('dialog').filter({ hasText: '預覽續課' });
    for (const i of [1, 2, 3]) {
      await expect(form).toContainText('第 ' + i + '/3 門');
      await expect(form).toContainText('合成續課學生' + i);
      expect(await form.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      const teacher = form.getByLabel('新批次老師', { exact: true });
      await expect(teacher).toHaveValue('');
      if (i === 2) {
        await teacher.selectOption('50');
        await form.getByLabel('開始時間', { exact: true }).first().fill('15:30');
      }
      await form.getByLabel('新批次開始日期', { exact: true }).fill('2027-01-05');
      await form.getByRole('button', { name: '預覽續課' }).click();
      if (i === 3) {
        await expect(form).toContainText('時段衝突');
        await form.getByRole('button', { name: '略過' }).click();
        break;
      }
      const review = page.getByRole('alertdialog');
      await expect(review).toContainText('合成續課學生' + i);
      await expect(review).toContainText(courses[i - 1].subject_name);
      await expect(review).toContainText(i === 2 ? '15:30' : '16:15');
      await expect(review).toContainText('8,000');
      expect(confirms).toHaveLength(i - 1);
      await review.getByTestId('confirm-dialog-confirm').click();
    }
    await expect(page.getByText('已建立 2 門，略過 1 門')).toBeVisible();
    expect(previews.map(([id, p]) => [id, p.teacher_id])).toEqual([[41, 35], [42, 50], [43, 35]]);
    expect(confirms.map(([id, b]) => [id, b.payload.teacher_id, b.state_hash])).toEqual([[41, 35, 'h41'], [42, 50, 'h42']]);
    expect(unexpected).toEqual([]);
  });
}

test('確認回覆中斷時只可查詢，不重送', async ({ page, baseURL }) => {
  await page.setViewportSize({ width: 320, height: 720 });
  const { confirms, previews, unexpected } = await begin(page, baseURL, true);
  await page.getByRole('button', { name: '預覽續課' }).click();
  await page.getByTestId('confirm-dialog-confirm').click();
  await expect(page.getByRole('button', { name: '預覽續課' })).toHaveCount(0);
  await page.getByRole('button', { name: '查詢結果' }).click();
  await expect(page.getByRole('alert')).toContainText('#81');
  await page.getByRole('button', { name: '結束', exact: true }).click();
  await expect(page.getByText('已建立 0 門，略過 2 門，待核對 1 門')).toBeVisible();
  expect(confirms).toHaveLength(1);
  expect(previews).toHaveLength(2);
  expect(unexpected).toEqual([]);
});
