import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import axe from 'axe-core';

vi.mock('../../../lib/authedFetch', () => ({ authedFetch: vi.fn() }));
vi.mock('../../../lib/sessionDates', () => ({ ymdInTaipei: () => '2026-11-13' }));
import { authedFetch } from '../../../lib/authedFetch';
import StudentStudyWeek from '../StudentStudyWeek.vue';
import { Dialog } from '../../ui/dialog';

const json = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const task = (id, due_date, extra = {}) => ({ id, student_id: 1, plan_unit_id: null, title: `任務${id}`, kind: 'homework', due_date, minutes: null, note: null, done_at: null, ...extra });
const PLAN = {
  id: 5, title: '七年級數學', status: 'active', percent_done: 25, units_behind: 1,
  next_exam: { sequence: 2, label: '第二次段考', start_date: '2026-12-01', days_left: 18 },
  units: [
    { id: 11, sort_order: 1, title: '整數', planned_start: '2026-11-02', planned_end: '2026-11-08' },
    { id: 12, sort_order: 2, title: '分數', planned_start: '2026-11-09', planned_end: '2026-11-20' },
  ],
};
const TASKS = [task(1, '2026-11-09', { title: '預習第三章', kind: 'preview', minutes: 30 }), task(2, '2026-11-11', { title: '寫習作', plan_unit_id: 12 }), task(3, '2026-11-13', { title: '訂正小考', kind: 'correction', done_at: '2026-11-12 18:00:00' })];

let calls;
let routes;
let tasks;
const wrappers = [];
const stubs = { DialogContent: { template: '<section><slot /></section>' } };
const mountIt = async (props = {}) => {
  const w = mount(StudentStudyWeek, { props: { studentId: 1, ...props }, global: { stubs }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
};
const byId = (w, id) => w.find(`[data-testid="${id}"]`);
const button = (w, text) => w.findAll('button').find((b) => b.text() === text);

beforeEach(() => {
  calls = []; routes = {}; tasks = TASKS;
  authedFetch.mockReset();
  authedFetch.mockImplementation(async (url, init = {}) => {
    const method = init.method || 'GET';
    calls.push({ method, url, body: init.body ? JSON.parse(init.body) : null });
    const custom = Object.entries(routes).find(([k]) => `${method} ${url}`.includes(k));
    if (custom) return custom[1](url, init);
    if (url.includes('/learning-plans')) return json({ data: [PLAN] });
    if (method === 'GET') return json({ data: tasks });
    return json({ data: tasks[0] });
  });
});
afterEach(() => { wrappers.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = ''; });

describe('review from a specific plan unit', () => {
  const reviewTarget = { studentId: 1, campusId: 3, planId: 5, unitId: 12 };
  const current = {
    ...PLAN, student_id: 1, student_class_id: 7, campus_id: 3, plan_start: '2026-09-01', plan_end: '2026-12-30',
    units: PLAN.units.map(u => ({ ...u, title: '分數', plan_id: 5, completed_at: null })),
  };
  const planUrl = 'GET /api/v1/students/1/learning-plans';
  const taskUrl = 'GET /api/v1/students/1/study-tasks';
  beforeEach(() => { routes[planUrl] = () => json({ can_assign_study_task: true, data: [current] }); });

  it('identifies the student and the selected unit even when the plan repeats a title', async () => {
    const w = await mountIt({ reviewTarget, studentName: '林小明' });
    expect(w.text()).toContain('林小明 · 七年級數學 · 第 2 單元 分數');
    await byId(w, 'f-unit').setValue('11');
    expect(w.text()).toContain('林小明 · 七年級數學 · 第 1 單元 分數');
    expect(w.text()).not.toContain('第 2 單元 分數');
    await byId(w, 'f-unit').setValue('');
    expect(w.text()).not.toContain('林小明 · 七年級數學');
    expect(calls.filter(c => c.method !== 'GET')).toHaveLength(0);
  });

  const useDistinctTitles = () => {
    const units = PLAN.units.map(u => ({ ...u, plan_id: 5, completed_at: null }));
    routes[planUrl] = () => json({ can_assign_study_task: true, data: [{ ...current, units }] });
  };

  it('saves the selected unit with its own generated title after switching', async () => {
    useDistinctTitles();
    const w = await mountIt({ reviewTarget });
    await byId(w, 'f-unit').setValue('11');
    expect(byId(w, 'f-title').element.value).toBe('複習整數');
    routes['POST /api/v1/students/1/study-tasks'] = (_, init) => {
      const saved = task(8, '2026-11-13', JSON.parse(init.body));
      tasks = [...tasks, saved];
      return json({ data: saved }, 201);
    };
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(calls.find(c => c.method === 'POST').body).toMatchObject({ title: '複習整數', plan_unit_id: 11 });
    expect(byId(w, 'day-2026-11-13').text()).toContain('複習整數');
  });

  it('drops stale suggestions on detach but keeps teacher wording on reselection', async () => {
    useDistinctTitles();
    const w = await mountIt({ reviewTarget });
    await byId(w, 'f-unit').setValue('');
    expect(byId(w, 'f-title').element.value).toBe('');
    await byId(w, 'f-unit').setValue('11');
    expect(byId(w, 'f-title').element.value).toBe('複習整數');
    await byId(w, 'f-title').setValue('重做錯題');
    await byId(w, 'f-unit').setValue('12');
    expect(byId(w, 'f-title').element.value).toBe('重做錯題');
  });

  it('rechecks the selected review in the loaded week, without blocking another week or homework', async () => {
    useDistinctTitles();
    tasks = [...TASKS, task(9, '2026-11-14', { kind: 'review', plan_unit_id: 11 })];
    const w = await mountIt({ reviewTarget });
    await byId(w, 'f-unit').setValue('11');
    expect(byId(w, 'review-conflict').attributes('role')).toBe('status');
    expect(byId(w, 'review-conflict').text()).toMatch(/已安排.*11\/14/);
    expect(byId(w, 'f-save').element.disabled).toBe(true);
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(calls.every(c => c.method === 'GET')).toBe(true);
    await byId(w, 'f-kind').setValue('homework');
    expect(byId(w, 'f-save').element.disabled).toBe(false);
    await byId(w, 'f-kind').setValue('review');
    expect(byId(w, 'f-save').element.disabled).toBe(true);
    await byId(w, 'f-date').setValue('2026-11-20');
    expect(byId(w, 'f-save').element.disabled).toBe(false);
  });

  it('opens a review for the exact unit, lets the teacher edit it and checks the saved task', async () => {
    const w = await mountIt({ reviewTarget });
    expect(byId(w, 'f-kind').element.value).toBe('review');
    expect(byId(w, 'f-title').element.value).toBe('複習分數');
    expect(byId(w, 'f-date').element.value).toBe('2026-11-13');
    expect(byId(w, 'f-unit').element.value).toBe('12');
    expect(byId(w, 'f-unit').element.selectedOptions[0].textContent).toMatch(/第 2 單元.*分數/);
    expect(calls.filter(c => c.method !== 'GET')).toHaveLength(0);
    await byId(w, 'f-title').setValue('複習分數題組');
    routes['POST /api/v1/students/1/study-tasks'] = (_, init) => {
      const saved = task(4, '2026-11-13', JSON.parse(init.body));
      tasks = [...tasks, saved];
      return json({ data: saved }, 201);
    };
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
    expect(calls.find(c => c.method === 'POST').body).toMatchObject({ kind: 'review', plan_unit_id: 12 });
    expect(byId(w, 'f-title').exists()).toBe(false);
    expect(byId(w, 'day-2026-11-13').text()).toContain('複習分數題組');
  });

  it.each(['archived', 'campus', 'student', 'permission', 'missing', 'incomplete', 'earlier'])('does not create a duplicate or cross-scope review on %s', async cause => {
    const plan = { ...current };
    if (cause === 'archived') plan.status = 'archived';
    if (cause === 'campus') plan.campus_id = 8;
    if (cause === 'student') plan.student_id = 2;
    if (cause === 'missing') plan.units = plan.units.slice(0, 1);
    if (cause === 'incomplete') routes[taskUrl] = () => json({ has_more: true, data: TASKS });
    if (cause === 'earlier') tasks = [...TASKS, task(9, '2026-11-14', { kind: 'review', plan_unit_id: 12 })];
    routes[planUrl] = () => json({ can_assign_study_task: cause !== 'permission', data: [plan] });
    const w = await mountIt({ reviewTarget });
    expect(byId(w, 'f-title').exists()).toBe(false);
    expect(w.text()).toMatch(cause === 'earlier' ? /已安排.*11\/14/ : /只能查看|無法核對|請重新|不完整/);
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it('drops late plan reads after switching students', async () => {
    let answer;
    routes[planUrl] = () => new Promise(resolve => { answer = resolve; });
    const w = await mountIt({ reviewTarget });
    await w.setProps({ studentId: 2, reviewTarget: null });
    answer(json({ can_assign_study_task: true, data: [current] }));
    await flushPromises();
    expect(byId(w, 'f-title').exists()).toBe(false);
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it('separates a saved receipt from a delayed task list', async () => {
    routes['POST /api/v1/students/1/study-tasks'] = (_, init) => json({ data: task(40, '2026-11-13', JSON.parse(init.body)) }, 201);
    const w = await mountIt({ reviewTarget });
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(w.text()).toContain('已儲存');
    expect(w.text()).toContain('清單還沒顯示');
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
  });

  it('shows the chosen week for a review moved into next week', async () => {
    const w = await mountIt({ reviewTarget });
    await byId(w, 'f-date').setValue('2026-11-19');
    routes['POST /api/v1/students/1/study-tasks'] = (_, init) => {
      tasks = [task(40, '2026-11-19', JSON.parse(init.body))];
      return json({ data: tasks[0] }, 201);
    };
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(byId(w, 'day-2026-11-19').text()).toContain('複習分數');
    expect(calls.at(-1).url).toContain('from=2026-11-16');
    expect(w.text()).not.toContain('清單還沒顯示');
  });

  it('never follows a late submission into the next student', async () => {
    let answer;
    const w = await mountIt({ reviewTarget });
    routes['POST /api/v1/students/1/study-tasks'] = () => new Promise(resolve => { answer = resolve; });
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    tasks = [task(42, '2026-11-14', { student_id: 2, title: '另一位學生' })];
    await w.setProps({ studentId: 2, reviewTarget: null }); await flushPromises();
    const count = calls.length;
    answer(json({ data: task(43, '2026-11-13', { kind: 'review', plan_unit_id: 12, title: '複習分數' }) }, 201));
    await flushPromises();
    expect(calls).toHaveLength(count);
    expect(w.text()).toContain('另一位學生');
    expect(w.text()).not.toContain('已新增');
  });

  it('does not claim success or allow an immediate second write after a mismatched receipt', async () => {
    routes['POST /api/v1/students/1/study-tasks'] = () => json({ data: task(12, '2026-11-13', { student_id: 2 }) }, 201);
    const w = await mountIt({ reviewTarget });
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(w.text()).toContain('無法核對');
    expect(w.text()).not.toContain('已新增');
    expect(byId(w, 'f-save').exists() && !byId(w, 'f-save').element.disabled).toBe(false);
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
  });
});

describe('StudentStudyWeek (issue 5269 step 2)', () => {
  it('shows a loading state, then asks for Monday to Sunday and puts each task on its day', async () => {
    let release;
    routes['GET /api/v1/students/1/study-tasks'] = () => new Promise((r) => { release = () => r(json({ data: tasks })); });
    const w = await mountIt();
    expect(w.find('[data-slot="skeleton"]').exists()).toBe(true);
    release(); await flushPromises();
    expect(calls.find((c) => c.url.includes('study-tasks')).url).toContain('from=2026-11-09&to=2026-11-15');
    expect(byId(w, 'week-label').text()).toBe('11/09 – 11/15');
    expect(byId(w, 'day-2026-11-09').text()).toContain('預習第三章');
    expect(byId(w, 'day-2026-11-09').text()).toContain('預習');
    expect(byId(w, 'day-2026-11-09').text()).toContain('30 分鐘');
    expect(byId(w, 'day-2026-11-11').text()).toContain('寫習作');
    expect(byId(w, 'day-2026-11-11').text()).toContain('分數'); // the plan unit it belongs to
    expect(byId(w, 'day-2026-11-13').text()).toContain('今天');
    expect(byId(w, 'done-3').element.checked).toBe(true);
    expect(byId(w, 'done-1').element.checked).toBe(false);
    expect(w.text()).toContain('1/3');
  });

  it('shows the plan progress, next exam countdown and this week\'s units above the strip', async () => {
    const w = await mountIt();
    const plans = byId(w, 'week-plans').text();
    expect(plans).toContain('距離第二次段考還有 18 天');
    expect(plans).not.toContain('完成 25%'); // the percentage moved to the progress strip
    expect(byId(w, 'week-units').text()).toContain('分數（11/09–11/20）');
    expect(byId(w, 'week-units').text()).not.toContain('整數');
  });

  it('still works when the plan cannot be loaded', async () => {
    routes['GET /api/v1/students/1/learning-plans'] = () => json({ message: 'x' }, 500);
    const w = await mountIt();
    expect(w.text()).toContain('學習計畫暫時載入不了');
    expect(byId(w, 'day-2026-11-09').text()).toContain('預習第三章');
  });

  it('empty week: one sentence and one add action that opens the dialog on today', async () => {
    tasks = [];
    const w = await mountIt();
    expect(byId(w, 'week-empty').text()).toContain('這週還沒有安排');
    expect(byId(w, 'week-grid').exists()).toBe(false);
    await byId(w, 'empty-add').trigger('click');
    expect(byId(w, 'f-date').element.value).toBe('2026-11-13');
  });

  it('load error shows a retry that loads again', async () => {
    let fail = true;
    routes['GET /api/v1/students/1/study-tasks'] = () => (fail ? json({ message: 'boom' }, 500) : json({ data: tasks }));
    const w = await mountIt();
    expect(byId(w, 'load-error').text()).toContain('載入失敗');
    expect(byId(w, 'week-empty').exists()).toBe(false);
    fail = false;
    await button(w, '再試一次').trigger('click'); await flushPromises();
    expect(byId(w, 'load-error').exists()).toBe(false);
    expect(w.text()).toContain('預習第三章');
  });

  it('moves between weeks and back to this week', async () => {
    const w = await mountIt();
    expect(byId(w, 'week-today').element.disabled).toBe(true);
    await byId(w, 'week-next').trigger('click'); await flushPromises();
    expect(calls.filter((c) => c.url.includes('study-tasks')).at(-1).url).toContain('from=2026-11-16&to=2026-11-22');
    expect(byId(w, 'week-label').text()).toBe('11/16 – 11/22');
    expect(byId(w, 'week-today').element.disabled).toBe(false);
    await byId(w, 'week-prev').trigger('click'); await byId(w, 'week-prev').trigger('click'); await flushPromises();
    expect(byId(w, 'week-label').text()).toBe('11/02 – 11/08');
    await byId(w, 'week-today').trigger('click'); await flushPromises();
    expect(byId(w, 'week-label').text()).toBe('11/09 – 11/15');
  });

  it('drops the answer of a week the user already left', async () => {
    const answers = [];
    routes['GET /api/v1/students/1/study-tasks'] = (url) => new Promise((r) => { answers.push({ url, r }); });
    const w = await mountIt();
    await byId(w, 'week-next').trigger('click'); await flushPromises();
    expect(answers).toHaveLength(2);
    answers[1].r(json({ data: [task(9, '2026-11-17', { title: '下週的任務' })] })); await flushPromises();
    answers[0].r(json({ data: [task(8, '2026-11-10', { title: '上週的任務' })] })); await flushPromises(); // late answer for the old week
    expect(w.text()).toContain('下週的任務');
    expect(w.text()).not.toContain('上週的任務');
  });

  it('adds a task on the tapped day, sends only what the API accepts, then reloads the week', async () => {
    const w = await mountIt();
    await byId(w, 'add-2026-11-12').trigger('click');
    expect(byId(w, 'f-date').element.value).toBe('2026-11-12');
    await byId(w, 'f-title').setValue('  背單字  ');
    await byId(w, 'f-kind').setValue('review');
    await byId(w, 'f-minutes').setValue('25');
    await byId(w, 'f-note').setValue('第一到三課');
    await byId(w, 'f-unit').setValue('12');
    tasks = [...TASKS, task(7, '2026-11-12', { title: '背單字' })];
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    const post = calls.find((c) => c.method === 'POST');
    expect(post.url).toBe('/api/v1/students/1/study-tasks');
    expect(post.body).toEqual({ title: '背單字', kind: 'review', due_date: '2026-11-12', minutes: 25, note: '第一到三課', plan_unit_id: 12 });
    expect(byId(w, 'f-title').exists()).toBe(false);
    expect(byId(w, 'day-2026-11-12').text()).toContain('背單字');
  });

  it('a slow save cannot be dismissed by Esc or the close button, so its result never lands on another form', async () => {
    let release;
    routes['POST /api/v1/students/1/study-tasks'] = () => new Promise((r) => { release = () => r(json({ data: task(7, '2026-11-12', { title: '背單字' }) })); });
    const w = await mountIt();
    await byId(w, 'add-2026-11-12').trigger('click');
    await byId(w, 'f-title').setValue('背單字');
    await byId(w, 'f-save').trigger('click');
    await w.findComponent({ name: 'Dialog' }).vm.$emit('update:open', false);
    await w.vm.$nextTick();
    expect(byId(w, 'f-title').exists()).toBe(true); // still saving: the dialog stays
    release(); await flushPromises();
    expect(byId(w, 'f-title').exists()).toBe(false);
  });

  it('validates the form without calling the API', async () => {
    const w = await mountIt();
    await byId(w, 'add-2026-11-12').trigger('click');
    await byId(w, 'f-save').trigger('click');
    expect(byId(w, 'form-error').text()).toContain('任務名稱');
    await byId(w, 'f-title').setValue('x'); await byId(w, 'f-minutes').setValue('0');
    await byId(w, 'f-save').trigger('click');
    expect(byId(w, 'form-error').text()).toContain('1 到 1440');
    expect(calls.some((c) => c.method === 'POST')).toBe(false);
  });

  it('keeps what the user typed when saving fails', async () => {
    routes['POST /api/v1/students/1/study-tasks'] = () => json({ message: '伺服器忙碌' }, 500);
    const w = await mountIt();
    await byId(w, 'add-2026-11-12').trigger('click');
    await byId(w, 'f-title').setValue('背單字'); await byId(w, 'f-note').setValue('備註內容');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(byId(w, 'form-error').text()).toContain('伺服器忙碌');
    expect(byId(w, 'f-title').element.value).toBe('背單字');
    expect(byId(w, 'f-note').element.value).toBe('備註內容');
    expect(byId(w, 'f-save').element.disabled).toBe(false);
  });

  it('403 on write: says so clearly and removes the write controls', async () => {
    routes['POST /api/v1/students/1/study-tasks'] = () => json({ message: 'Forbidden' }, 403);
    const w = await mountIt();
    await byId(w, 'add-2026-11-12').trigger('click');
    await byId(w, 'f-title').setValue('背單字');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(byId(w, 'form-error').text()).toContain('只能查看讀書計畫');
    expect(byId(w, 'f-title').element.value).toBe('背單字');
    expect(byId(w, 'f-save').element.disabled).toBe(true);
    await button(w, '取消').trigger('click');
    expect(byId(w, 'read-only-note').exists()).toBe(true);
    expect(byId(w, 'add-2026-11-12').exists()).toBe(false);
    expect(byId(w, 'title-1').element.tagName).toBe('DIV'); // a name, not a button
    expect(byId(w, 'done-1').element.disabled).toBe(true);
  });

  it('edits a task and moves it to another day with a date change', async () => {
    const w = await mountIt();
    await byId(w, 'title-2').trigger('click');
    expect(byId(w, 'f-title').element.value).toBe('寫習作');
    expect(byId(w, 'f-unit').element.value).toBe('12');
    await byId(w, 'f-date').setValue('2026-11-14');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    const patch = calls.find((c) => c.method === 'PATCH');
    expect(patch.url).toBe('/api/v1/study-tasks/2');
    expect(patch.body).toMatchObject({ title: '寫習作', due_date: '2026-11-14', plan_unit_id: 12 });
  });

  it('says when a task was moved out of the shown week', async () => {
    const w = await mountIt();
    await byId(w, 'title-2').trigger('click');
    await byId(w, 'f-date').setValue('2026-11-20');
    tasks = TASKS.filter((t) => t.id !== 2);
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(byId(w, 'notice').text()).toContain('已移到 週五 11/20');
    expect(w.text()).not.toContain('寫習作');
  });

  it('ticks at once, then keeps the server\'s task; the checkbox is disabled while the request runs', async () => {
    let finish;
    routes['PATCH /api/v1/study-tasks/1'] = () => new Promise((r) => { finish = () => r(json({ data: task(1, '2026-11-09', { title: '預習第三章', done_at: '2026-11-13 09:00:00' }) })); });
    const w = await mountIt();
    await byId(w, 'done-1').setValue(true);
    expect(calls.find((c) => c.method === 'PATCH').body).toEqual({ done: true });
    expect(byId(w, 'done-1').element.checked).toBe(true);
    expect(byId(w, 'done-1').element.disabled).toBe(true);
    expect(byId(w, 'title-1').element.disabled).toBe(true);
    expect(w.text()).toContain('2/3');
    finish(); await flushPromises();
    expect(byId(w, 'done-1').element.disabled).toBe(false);
    expect(byId(w, 'done-1').element.checked).toBe(true);
  });

  it('rolls a failed tick back and says so', async () => {
    routes['PATCH /api/v1/study-tasks/1'] = () => json({ message: '網路不穩' }, 500);
    const w = await mountIt();
    await byId(w, 'done-1').setValue(true); await flushPromises();
    expect(byId(w, 'done-1').element.checked).toBe(false);
    expect(byId(w, 'action-error').text()).toContain('預習第三章');
    expect(byId(w, 'action-error').text()).toContain('已還原');
    expect(w.text()).toContain('1/3');
  });

  it('unticks a done task', async () => {
    const w = await mountIt();
    await byId(w, 'done-3').setValue(false);
    expect(calls.find((c) => c.method === 'PATCH').body).toEqual({ done: false });
  });

  it('403 on a tick rolls back and switches to read-only', async () => {
    routes['PATCH /api/v1/study-tasks/1'] = () => json({ message: 'Forbidden' }, 403);
    const w = await mountIt();
    await byId(w, 'done-1').setValue(true); await flushPromises();
    expect(byId(w, 'done-1').element.checked).toBe(false);
    expect(byId(w, 'action-error').text()).toContain('只能查看讀書計畫');
    expect(byId(w, 'read-only-note').exists()).toBe(true);
  });

  it('deletes only after the confirm dialog, and not when it is cancelled', async () => {
    const w = await mountIt();
    await byId(w, 'title-2').trigger('click');
    await byId(w, 'f-delete').trigger('click'); await flushPromises();
    expect(document.querySelector('[data-testid="confirm-dialog-message"]').textContent).toContain('寫習作');
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false);
    document.querySelector('[data-testid="confirm-dialog-cancel"]').click(); await flushPromises();
    expect(calls.some((c) => c.method === 'DELETE')).toBe(false);
    await byId(w, 'f-delete').trigger('click'); await flushPromises();
    tasks = TASKS.filter((t) => t.id !== 2);
    document.querySelector('[data-testid="confirm-dialog-confirm"]').click(); await flushPromises();
    expect(calls.find((c) => c.method === 'DELETE').url).toBe('/api/v1/study-tasks/2');
    expect(w.text()).not.toContain('寫習作');
    expect(byId(w, 'notice').text()).toBe('已刪除');
  });

  it('a load error shows no empty days', async () => {
    routes['GET /api/v1/students/1/study-tasks'] = () => json({ message: 'boom' }, 500);
    const w = await mountIt();
    expect(byId(w, 'week-grid').exists()).toBe(false);
    expect(w.text()).not.toContain('沒有安排');
  });

  it('404 on a tick, an edit and a delete says the task is gone and reloads the week', async () => {
    const gone = '這個任務已不存在，已重新整理';
    routes['PATCH /api/v1/study-tasks/1'] = () => json({ message: 'No query results for model' }, 404);
    routes['DELETE /api/v1/study-tasks/2'] = () => json({ message: 'No query results for model' }, 404);
    const w = await mountIt();
    let reads = calls.filter((c) => c.method === 'GET' && c.url.includes('study-tasks')).length;
    await byId(w, 'done-1').setValue(true); await flushPromises();
    expect(byId(w, 'action-error').text()).toBe(gone);
    expect(byId(w, 'done-1').element.checked).toBe(false);
    expect(calls.filter((c) => c.method === 'GET' && c.url.includes('study-tasks')).length).toBe(reads + 1);
    reads += 1;
    await byId(w, 'title-1').trigger('click');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(byId(w, 'action-error').text()).toBe(gone);
    expect(byId(w, 'f-title').exists()).toBe(false);
    expect(calls.filter((c) => c.method === 'GET' && c.url.includes('study-tasks')).length).toBe(reads + 1);
    await byId(w, 'title-2').trigger('click');
    await byId(w, 'f-delete').trigger('click'); await flushPromises();
    document.querySelector('[data-testid="confirm-dialog-confirm"]').click(); await flushPromises();
    expect(byId(w, 'action-error').text()).toBe(gone);
    expect(w.text()).not.toContain('No query results');
  });

  it('an older list answer does not undo a tick confirmed after that list request started', async () => {
    let releaseList;
    const w = await mountIt();
    // A save on task 2 starts a list refresh that we hold back.
    routes['PATCH /api/v1/study-tasks/2'] = () => json({ data: tasks[1] });
    routes['GET /api/v1/students/1/study-tasks'] = () => new Promise((r) => { releaseList = () => r(json({ data: TASKS })); }); // the OLD snapshot: task 1 not done
    await byId(w, 'title-2').trigger('click');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(releaseList).toBeTypeOf('function');
    // While it is pending, a tick on task 1 is confirmed by the server.
    routes['PATCH /api/v1/study-tasks/1'] = () => json({ data: task(1, '2026-11-09', { title: '預習第三章', kind: 'preview', minutes: 30, done_at: '2026-11-13 09:00:00' }) });
    await byId(w, 'done-1').setValue(true); await flushPromises();
    expect(byId(w, 'done-1').element.checked).toBe(true);
    releaseList(); await flushPromises();
    expect(byId(w, 'done-1').element.checked).toBe(true);
    calls.length = 0;
    await byId(w, 'done-1').setValue(false);
    expect(calls.find((c) => c.method === 'PATCH').body).toEqual({ done: false });
  });

  describe('speed tools (issue 5269 step 3)', () => {
    const MATES = [{ id: 7, name: '同學甲' }, { id: 8, name: '同學乙' }];
    beforeEach(() => { routes['GET /api/v1/students/1/study-classmates'] = () => json({ data: MATES, max_targets: 30 }); });
    const openPicker = async (w) => { await byId(w, 'title-1').trigger('click'); await byId(w, 'f-apply').trigger('click'); await flushPromises(); };

    it('copies last week for the shown week, says how many, and reloads the list', async () => {
      routes['POST /api/v1/students/1/study-tasks/copy-week'] = () => json({ data: [task(9, '2026-11-09'), task(10, '2026-11-10')], skipped: 1 });
      const w = await mountIt();
      calls.length = 0;
      await byId(w, 'copy-week').trigger('click'); await flushPromises();
      expect(calls[0]).toMatchObject({ method: 'POST', url: '/api/v1/students/1/study-tasks/copy-week', body: { week_start: '2026-11-09' } });
      expect(byId(w, 'notice').text()).toBe('已複製上週的 2 個任務，另有 1 個這週已經有了');
      expect(calls.some((c) => c.method === 'GET' && c.url.includes('study-tasks'))).toBe(true);
      expect(byId(w, 'copy-week').attributes('disabled')).toBeUndefined();
    });

    it('sends the shown week after paging, ignores a second click while running, and explains an all-duplicate answer', async () => {
      let release;
      routes['POST /api/v1/students/1/study-tasks/copy-week'] = () => new Promise((r) => { release = () => r(json({ data: [], skipped: 3 })); });
      const w = await mountIt();
      await byId(w, 'week-next').trigger('click'); await flushPromises();
      calls.length = 0;
      await byId(w, 'copy-week').trigger('click');
      expect(byId(w, 'copy-week').attributes('disabled')).toBeDefined();
      await byId(w, 'copy-week').trigger('click');
      expect(calls.filter((c) => c.method === 'POST')).toHaveLength(1);
      expect(calls[0].body).toEqual({ week_start: '2026-11-16' });
      release(); await flushPromises();
      expect(byId(w, 'notice').text()).toBe('上週的任務這週都已經有了，沒有新增');
    });

    it('shows an error and keeps the week when copying fails; a refusal turns the page read-only', async () => {
      routes['POST /api/v1/students/1/study-tasks/copy-week'] = () => json({ message: '伺服器忙線' }, 500);
      const w = await mountIt();
      await byId(w, 'copy-week').trigger('click'); await flushPromises();
      expect(byId(w, 'action-error').text()).toContain('沒有複製成功');
      expect(byId(w, 'day-2026-11-09').text()).toContain('預習第三章');
      routes['POST /api/v1/students/1/study-tasks/copy-week'] = () => json({}, 403);
      await byId(w, 'copy-week').trigger('click'); await flushPromises();
      expect(byId(w, 'read-only-note').exists()).toBe(true);
      expect(byId(w, 'copy-week').exists()).toBe(false);
    });

    it('applies one task to the ticked classmates and reports created, skipped and refused counts', async () => {
      routes['POST /api/v1/study-tasks/1/apply-to-students'] = () => json({ data: { results: [], created: 1, skipped: 1, refused: 0 } });
      const w = await mountIt();
      await openPicker(w);
      expect(calls.some((c) => c.url === '/api/v1/students/1/study-classmates')).toBe(true);
      expect(byId(w, 'apply-go').attributes('disabled')).toBeDefined(); // nothing ticked yet
      await byId(w, 'mate-7').setValue(true); await byId(w, 'mate-8').setValue(true);
      expect(byId(w, 'apply-go').text()).toBe('套用到 2 位');
      calls.length = 0;
      await byId(w, 'apply-go').trigger('click'); await flushPromises();
      expect(calls[0]).toMatchObject({ method: 'POST', url: '/api/v1/study-tasks/1/apply-to-students', body: { student_ids: [7, 8] } });
      expect(byId(w, 'notice').text()).toBe('已套用到 1 位，1 位本來就有這個任務');
      expect(w.findAllComponents(Dialog).map((d) => d.props('open'))).toEqual([false, false]); // the picker closed
    });

    it('keeps the ticked students and shows the error when applying fails, so one more click retries', async () => {
      routes['POST /api/v1/study-tasks/1/apply-to-students'] = () => json({ message: '連線失敗' }, 500);
      const w = await mountIt();
      await openPicker(w);
      await byId(w, 'mate-8').setValue(true);
      await byId(w, 'apply-go').trigger('click'); await flushPromises();
      expect(byId(w, 'apply-error').text()).toContain('沒有套用成功');
      expect(byId(w, 'mate-8').element.checked).toBe(true);
      expect(byId(w, 'mate-7').element.checked).toBe(false);
      routes['POST /api/v1/study-tasks/1/apply-to-students'] = () => json({ data: { results: [], created: 1, skipped: 0, refused: 0 } });
      await byId(w, 'apply-go').trigger('click'); await flushPromises();
      expect(byId(w, 'notice').text()).toBe('已套用到 1 位');
    });

    it('blocks 套用 while the edit form has unsaved changes, with a hint, and allows it again when they are undone', async () => {
      const w = await mountIt();
      await byId(w, 'title-1').trigger('click');
      expect(byId(w, 'f-apply').attributes('disabled')).toBeUndefined();
      expect(byId(w, 'apply-hint').exists()).toBe(false);
      await byId(w, 'f-title').setValue('改過的名稱');
      expect(byId(w, 'f-apply').attributes('disabled')).toBeDefined();
      expect(byId(w, 'apply-hint').text()).toContain('先按「儲存」');
      calls.length = 0;
      await byId(w, 'f-apply').trigger('click'); await flushPromises();
      expect(calls.some((c) => c.url.includes('study-classmates'))).toBe(false);
      expect(byId(w, 'f-title').element.value).toBe('改過的名稱'); // nothing was discarded
      await byId(w, 'f-title').setValue('預習第三章');
      expect(byId(w, 'f-apply').attributes('disabled')).toBeUndefined();
    });

    it('select-all ticks every classmate, and an empty class explains itself', async () => {
      const w = await mountIt();
      await openPicker(w);
      await byId(w, 'apply-all').setValue(true);
      expect(byId(w, 'apply-go').text()).toBe('套用到 2 位');
      await byId(w, 'apply-all').setValue(false);
      expect(byId(w, 'apply-go').text()).toBe('套用到 0 位');
      w.unmount();
      routes['GET /api/v1/students/1/study-classmates'] = () => json({ data: [], max_targets: 30 });
      const w2 = await mountIt();
      await openPicker(w2);
      expect(byId(w2, 'apply-empty').text()).toContain('沒有其他學生');
    });
  });

  describe('progress strip (step 3)', () => {
    const sign = (id, date, attendance, attended, session_status = 'completed') => ({ type: 'attendance', id, date, attendance, attended, session_status });
    const TIMELINE = [
      sign(1, '2026-11-03', '到班', true),
      sign(2, '2026-11-06', '遲到', true),
      sign(3, '2026-11-10', '缺席', false, 'absent'),
      sign(4, '2026-10-20', '缺席', false, 'absent'),
      sign(5, '2026-11-12', '到班', null, 'cancelled'),
    ];
    const fig = (w, key) => byId(w, `progress-${key}`);
    const sub = (w, key) => byId(w, `progress-${key}-sub`).text();

    it('keeps a partial result useful without labelling the week complete or later days empty', async () => {
      routes['GET /api/v1/students/1/study-tasks'] = (url) => json(url.includes('from=2026-11-16')
        ? { data: [], has_more: false }
        : { data: [task(1, '2026-11-09', { done_at: '2026-11-10T02:00:00.000000Z' })], has_more: true });
      const w = await mountIt({ timelineItems: TIMELINE });
      expect(byId(w, 'task-1').exists()).toBe(true);
      expect(fig(w, 'week').find('dd').text()).toBe('—');
      expect(sub(w, 'week')).toContain('只列出前 1 項');
      expect(w.text()).not.toMatch(/全部完成|沒有安排|（1\/1）/);
      expect(fig(w, 'plan').text()).toContain('25%');
      expect(fig(w, 'attendance').text()).toContain('67%');
      await byId(w, 'week-next').trigger('click'); await flushPromises();
      expect(sub(w, 'week')).toBe('這週還沒有安排任務');
      expect(w.text()).not.toContain('只列出');
    });

    it.each([
      ['no list', {}], ['shape', { data: {} }], ['invalid flag', { data: [], has_more: 0 }],
      ['missing rows', { data: [], has_more: true }], ['duplicate', { data: [TASKS[0], TASKS[0]] }],
      ['student', { data: [task(4, '2026-11-10', { student_id: 2 })] }],
      ['day', { data: [task(4, '2026-11-16')] }],
      ['completion', { data: [task(4, '2026-11-10', { done_at: 'not-a-date' })] }],
    ])('does not publish a count or an empty week on invalid %s', async (_, response) => {
      routes['GET /api/v1/students/1/study-tasks'] = () => json(response);
      const w = await mountIt();
      expect(sub(w, 'week')).toContain('載入失敗');
      expect(byId(w, 'week-grid').exists()).toBe(false);
      expect(byId(w, 'empty-add').exists()).toBe(false);
      delete routes['GET /api/v1/students/1/study-tasks'];
      await button(w, '再試一次').trigger('click'); await flushPromises();
      expect(fig(w, 'week').text()).toContain('1/3');
    });

    it('waits for the last tick to save before showing a completed week', async () => {
      tasks = [TASKS[0]];
      let resolve;
      routes['PATCH /api/v1/study-tasks/1'] = () => new Promise((r) => { resolve = r; });
      const w = await mountIt();
      await byId(w, 'done-1').setValue(true);
      expect(byId(w, 'done-1').element.checked).toBe(true);
      expect(w.text()).not.toMatch(/全部完成|（1\/1）/);
      expect(fig(w, 'week').attributes('aria-busy')).toBe('true');
      expect(fig(w, 'week').text()).toContain('確認中');
      resolve(json({ data: { ...tasks[0], done_at: '2026-11-13T11:30:00.000000Z' } }));
      await flushPromises();
      expect(sub(w, 'week')).toBe('全部完成');
      expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(1);
    });

    it.each([
      {}, { data: { ...TASKS[0], id: 9 } }, { data: TASKS[0] },
    ])('rechecks an unconfirmed tick without a second mutation', async (response) => {
      tasks = [TASKS[0]];
      routes['PATCH /api/v1/study-tasks/1'] = () => json(response);
      const w = await mountIt();
      await byId(w, 'done-1').setValue(true); await flushPromises();
      expect(byId(w, 'done-1').element.checked).toBe(false);
      expect(sub(w, 'week')).toBe('還剩 1 項');
      expect(calls.filter((c) => c.url.includes('study-tasks')).map((c) => c.method)).toEqual(['GET', 'PATCH', 'GET']);
      expect(byId(w, 'action-error').text()).toContain('確認');
    });

    it('does not publish a guessed outcome when both the tick and recheck fail', async () => {
      tasks = [TASKS[0]];
      const w = await mountIt();
      routes['PATCH /api/v1/study-tasks/1'] = () => json({}, 503);
      routes['GET /api/v1/students/1/study-tasks'] = () => json({}, 502);
      await byId(w, 'done-1').setValue(true); await flushPromises();
      expect(sub(w, 'week')).toContain('載入失敗');
      expect(w.text()).not.toMatch(/全部完成|（0\/1）|（1\/1）|沒有安排|已還原/);
      routes['GET /api/v1/students/1/study-tasks'] = () => json({ data: [{ ...tasks[0], done_at: '2026-11-13 09:12:31' }] });
      await button(w, '再試一次').trigger('click'); await flushPromises();
      expect(sub(w, 'week')).toBe('全部完成');
      expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(1);
    });

    it('keeps an acknowledged tick while rechecking another task that lost its reply', async () => {
      tasks = TASKS.slice(0, 2);
      const w = await mountIt();
      let retry;
      let confirm;
      const done = (task) => ({ ...task, done_at: '2026-11-13 18:30:00' });
      routes['PATCH /api/v1/study-tasks/1'] = () => new Promise((r) => { confirm = r; });
      routes['PATCH /api/v1/study-tasks/2'] = () => Promise.reject(new Error('斷線'));
      routes['GET /api/v1/students/1/study-tasks'] = () => new Promise((r) => { retry = r; });
      await byId(w, 'done-1').setValue(true);
      await byId(w, 'done-2').setValue(true); await flushPromises();
      confirm(json({ data: done(tasks[0]) })); await flushPromises();
      retry(json({ data: [tasks[0], done(tasks[1])] })); await flushPromises();
      expect(byId(w, 'done-1').element.checked).toBe(true);
      expect(byId(w, 'done-2').element.checked).toBe(true);
      expect(sub(w, 'week')).toBe('全部完成');
      expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(2);
      expect(byId(w, 'action-error').exists()).toBe(false);
    });

    it('does not infer that a task was deleted when it is outside the visible result', async () => {
      const w = await mountIt();
      routes['PATCH /api/v1/study-tasks/1'] = () => json({});
      routes['GET /api/v1/students/1/study-tasks'] = () => json({ data: TASKS.slice(1), has_more: true });
      await byId(w, 'done-1').setValue(true); await flushPromises();
      expect(byId(w, 'action-error').text()).toContain('無法確認');
      expect(w.text()).not.toContain('不存在');
    });

    it('does not apply a delayed refusal to another student or repeat the write', async () => {
      let reply;
      const w = await mountIt();
      routes['PATCH /api/v1/study-tasks/1'] = () => new Promise((r) => { reply = r; });
      await byId(w, 'done-1').setValue(true);
      tasks = [task(42, '2026-11-11', { title: '另一份功課', student_id: 2 })];
      await w.setProps({ studentId: 2 }); await flushPromises();
      reply(json({ message: 'Forbidden' }, 403)); await flushPromises();
      expect(w.text()).not.toContain('預習第三章');
      expect(byId(w, 'read-only-note').exists()).toBe(false);
      expect(byId(w, 'done-42').element.disabled).toBe(false);
      expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(1);
    });

    it('shows each measure from its own source', async () => {
      const w = await mountIt({ timelineItems: TIMELINE });
      expect(fig(w, 'plan').text()).toContain('25%'); // the plan API's percent_done
      expect(sub(w, 'plan')).toBe('落後 1 個單元');
      expect(fig(w, 'plan').find('dd').classes().join(' ')).toContain('warning'); // behind = warning, never red
      expect(fig(w, 'week').text()).toContain('1/3'); // done / total of the shown week
      expect(sub(w, 'week')).toBe('還剩 2 項');
      expect(fig(w, 'attendance').text()).toContain('67%'); // 2 of 3 sign-ins this month; October is not counted
      expect(sub(w, 'attendance')).toBe('到 2 堂，共 3 堂');
      const bar = byId(w, 'progress-week-bar'); // the shared Progress meter
      expect(bar.attributes('data-slot')).toBe('progress');
      expect(bar.attributes('aria-valuenow')).toBe('33');
      expect(bar.find('[data-slot="progress-indicator"]').element.style.transform).toContain('translateX(-67%)');
      expect(bar.attributes('aria-hidden')).toBe('true'); // the bar is decoration, the number is the text
      expect(fig(w, 'plan').find('dd').classes().join(' ')).not.toContain('danger');
    });

    it('a plan with nothing behind is neutral; a finished week turns success', async () => {
      routes['GET /api/v1/students/1/learning-plans'] = () => json({ data: [{ ...PLAN, units_behind: 0 }] });
      tasks = [task(1, '2026-11-09', { done_at: '2026-11-10 20:00:00' })];
      const w = await mountIt({ timelineItems: TIMELINE });
      expect(sub(w, 'plan')).toBe('沒有落後的單元');
      expect(fig(w, 'plan').find('dd').classes().join(' ')).not.toContain('warning');
      expect(sub(w, 'week')).toBe('全部完成');
      expect(fig(w, 'week').find('dd').classes().join(' ')).toContain('success');
    });

    it('shows 「—」 and the reason for every missing source, never 0%', async () => {
      routes['GET /api/v1/students/1/learning-plans'] = () => json({ data: [] });
      tasks = [];
      const w = await mountIt(); // no timeline either
      for (const key of ['plan', 'week', 'attendance']) expect(fig(w, key).find('dd').text()).toBe('—');
      expect(sub(w, 'plan')).toBe('還沒有學習計畫');
      expect(sub(w, 'week')).toBe('這週還沒有安排任務');
      expect(sub(w, 'attendance')).toBe('出席資料還沒載入');
      expect(byId(w, 'progress-plan-bar').exists()).toBe(false);
      expect(byId(w, 'study-progress').text()).not.toContain('0%');
    });

    it('explains a plan without units, a failed plan load, a failed week load, no sign-ins and a cut-off month', async () => {
      routes['GET /api/v1/students/1/learning-plans'] = () => json({ data: [{ ...PLAN, units: [], percent_done: 0 }] });
      routes['GET /api/v1/students/1/study-tasks'] = () => json({ message: 'boom' }, 500);
      let w = await mountIt({ timelineItems: [sign(9, '2026-10-01', '到班', true)] });
      expect(sub(w, 'plan')).toBe('學習計畫還沒排單元');
      expect(sub(w, 'week')).toBe('這週的任務載入失敗');
      expect(sub(w, 'attendance')).toBe('這個月還沒有點名紀錄');
      w.unmount();
      routes['GET /api/v1/students/1/learning-plans'] = () => json({ message: 'x' }, 500);
      w = await mountIt({ timelineItems: [sign(9, '2026-11-02', '到班', true)], cappedSources: ['attendance'] });
      expect(sub(w, 'plan')).toBe('學習計畫暫時載入不了');
      expect(sub(w, 'attendance')).toBe('本月紀錄太多，無法完整計算');
    });

    it('loading: figures show a placeholder and busy state, then the numbers', async () => {
      let release;
      routes['GET /api/v1/students/1/study-tasks'] = () => new Promise((r) => { release = () => r(json({ data: tasks })); });
      const w = await mountIt({ timelineItems: TIMELINE });
      expect(fig(w, 'week').attributes('aria-busy')).toBe('true');
      expect(fig(w, 'week').find('[data-slot="skeleton"]').exists()).toBe(true);
      expect(fig(w, 'plan').attributes('aria-busy')).toBeUndefined(); // the plan already answered
      release(); await flushPromises();
      expect(fig(w, 'week').attributes('aria-busy')).toBeUndefined();
      expect(fig(w, 'week').text()).toContain('1/3');
    });

    it('withholds the rate when a legacy sign-in would make the month incomplete', async () => {
      const legacy = { type: 'attendance', id: 6, date: '2026-11-11', attendance: '缺席' };
      const w = await mountIt({ timelineItems: [...TIMELINE, legacy] });
      expect(sub(w, 'attendance')).toBe('出席資料還沒載入');
      expect(fig(w, 'attendance').text()).not.toContain('%');
    });

    it('a teacher sees that the attendance figure is their own lessons only', async () => {
      const w = await mountIt({ timelineItems: TIMELINE, teacherScope: true });
      expect(sub(w, 'attendance')).toBe('到 2 堂，共 3 堂・我的課');
      w.unmount();
      expect(sub(await mountIt({ timelineItems: TIMELINE }), 'attendance')).toBe('到 2 堂，共 3 堂');
    });

    it('a tick that fails is rolled back in the tasks figure too', async () => {
      let release;
      routes['PATCH /api/v1/study-tasks/1'] = () => new Promise((r) => { release = () => r(json({ message: 'boom' }, 500)); });
      const w = await mountIt({ timelineItems: TIMELINE });
      expect(fig(w, 'week').text()).toContain('1/3');
      await byId(w, 'done-1').setValue(true); // optimistic: the figure moves at once
      expect(fig(w, 'week').text()).toContain('2/3');
      release(); await flushPromises();
      expect(byId(w, 'action-error').text()).toContain('已還原');
      expect(fig(w, 'week').text()).toContain('1/3'); // and back
      expect(byId(w, 'progress-week-bar').attributes('aria-valuenow')).toBe('33');
    });

    it('deleting a task updates the tasks figure (and an emptied week shows 「—」)', async () => {
      const w = await mountIt({ timelineItems: TIMELINE });
      await byId(w, 'title-1').trigger('click');
      await byId(w, 'f-delete').trigger('click'); await flushPromises();
      tasks = TASKS.filter((x) => x.id !== 1);
      document.querySelector('[data-testid="confirm-dialog-confirm"]').click(); await flushPromises();
      expect(fig(w, 'week').text()).toContain('1/2'); // task 3 is done, task 2 is not
      await byId(w, 'title-2').trigger('click');
      await byId(w, 'f-delete').trigger('click'); await flushPromises();
      tasks = tasks.filter((x) => x.id !== 2);
      document.querySelector('[data-testid="confirm-dialog-confirm"]').click(); await flushPromises();
      await byId(w, 'title-3').trigger('click');
      await byId(w, 'f-delete').trigger('click'); await flushPromises();
      tasks = [];
      document.querySelector('[data-testid="confirm-dialog-confirm"]').click(); await flushPromises();
      expect(fig(w, 'week').find('dd').text()).toBe('—');
      expect(sub(w, 'week')).toBe('這週還沒有安排任務');
    });

    it('changing week re-reads the tasks measure; ticking a task moves it at once', async () => {
      routes['GET /api/v1/students/1/study-tasks'] = (url) => json({ data: url.includes('from=2026-11-16') ? [task(7, '2026-11-17', { done_at: '2026-11-10 20:00:00' }), task(8, '2026-11-18', { done_at: '2026-11-10 20:00:00' })] : tasks });
      routes['PATCH /api/v1/study-tasks/1'] = () => json({ data: { ...tasks[0], done_at: '2026-11-13 09:00:00' } });
      const w = await mountIt({ timelineItems: TIMELINE });
      expect(fig(w, 'week').text()).toContain('1/3');
      await byId(w, 'done-1').setValue(true); await flushPromises();
      expect(fig(w, 'week').text()).toContain('2/3');
      await byId(w, 'week-next').trigger('click'); await flushPromises();
      expect(fig(w, 'week').text()).toContain('2/2');
      expect(sub(w, 'week')).toBe('全部完成');
      expect(fig(w, 'attendance').text()).toContain('67%'); // the month figure does not depend on the shown week
    });
  });

  it('is axe clean', async () => {
    const w = await mountIt({ timelineItems: [{ type: 'attendance', id: 1, date: '2026-11-03', attendance: '到班', attended: true, session_status: 'completed' }] });
    await byId(w, 'title-1').trigger('click');
    const { violations } = await axe.run(w.element, { rules: { 'color-contrast': { enabled: false } } });
    expect(violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.html).join(' | ')}`)).toEqual([]);
  });
});
