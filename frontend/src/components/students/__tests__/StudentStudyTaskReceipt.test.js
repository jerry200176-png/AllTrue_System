import { beforeEach, describe, expect, it } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { byId, json, mockStudyWeek, mountIt, task, TASKS } from './studyWeekFixture';

let calls;
let routes;
let tasks;
beforeEach(() => {
  tasks = TASKS;
  ({ calls, routes } = mockStudyWeek(() => tasks));
});

describe('single study task receipt and the week shown to the teacher (#5269)', () => {
  const post = 'POST /api/v1/students/1/study-tasks';
  const list = 'GET /api/v1/students/1/study-tasks';
  const patch = 'PATCH /api/v1/study-tasks/2';
  const row = task(77, '2026-11-12', { title: '讀課文' });
  const writes = () => calls.filter(c => c.method !== 'GET');
  async function add(w, date = row.due_date) {
    await byId(w, 'add-2026-11-12').trigger('click');
    await byId(w, 'f-title').setValue(row.title);
    await byId(w, 'f-date').setValue(date);
    await byId(w, 'f-save').trigger('click');
    await flushPromises();
  }

  it.each([
    ['no id', { id: null }], ['student', { student_id: 2 }], ['old id', { id: 2 }],
    ['day', { due_date: '2026-11-13' }], ['unit', { plan_unit_id: 12 }],
    ['minutes', { minutes: 7 }], ['title', { title: '另一人的資料' }], ['note', { note: '另一人的資料' }],
    ['kind', { kind: 'preview' }], ['done', { done_at: '2026-11-13 11:00:00' }],
  ])('does not announce a create from an unverified %s or let the next click write again', async (_, delta) => {
    routes[post] = () => json({ data: { ...row, ...delta } }, 201);
    const w = await mountIt();
    await add(w);
    expect(w.text()).not.toContain('已新增');
    expect(w.text()).not.toContain('另一人的資料');
    expect(w.text()).toContain('無法核對');
    expect(byId(w, 'f-title').element.value).toBe(row.title);
    expect(byId(w, 'f-save').exists()).toBe(false);
    expect(calls.at(-1).method).toBe('GET');
    await byId(w, 'f-resume').trigger('click');
    expect(writes()).toHaveLength(1);
    expect(byId(w, 'f-title').element.value).toBe(row.title);
  });

  it('shows the date actually chosen for a new task, including a different week', async () => {
    const next = { ...row, due_date: '2026-11-20' };
    routes[post] = () => { tasks = [next]; return json({ data: next }, 201); };
    const w = await mountIt();
    await add(w, next.due_date);
    expect(byId(w, 'day-2026-11-20').text()).toContain(row.title);
    expect(byId(w, 'notice').text()).toContain('已新增');
    expect(calls.at(-1).url).toContain('from=2026-11-16&to=2026-11-22');
    expect(writes()).toHaveLength(1);
  });

  it('a 200 with no task and a partial or failed list never enables a blind retry', async () => {
    const w = await mountIt();
    routes[post] = () => json({});
    routes[list] = () => json({ data: TASKS, has_more: true });
    await add(w);
    expect(w.text()).not.toContain('已新增');
    expect(byId(w, 'f-save').exists()).toBe(false);
    routes[list] = () => json({}, 500);
    await byId(w, 'f-recheck').trigger('click'); await flushPromises();
    expect(byId(w, 'f-recheck').exists()).toBe(true);
    routes[list] = () => json({ data: [...TASKS, row] });
    await byId(w, 'f-recheck').trigger('click'); await flushPromises();
    expect(w.text()).toContain('清單已有相同內容');
    expect(w.text()).not.toContain('已新增');
    expect(byId(w, 'f-title').exists()).toBe(false);
    expect(writes()).toHaveLength(1);
  });

  it('checks the destination after a lost response without assuming who added a matching task', async () => {
    const w = await mountIt();
    routes[post] = () => { tasks = [{ ...row, due_date: '2026-11-20' }]; throw new TypeError('offline'); };
    await add(w, '2026-11-20');
    expect(w.text()).toContain('清單已有相同內容');
    expect(calls.at(-1).url).toContain('from=2026-11-16');
    expect(writes()).toHaveLength(1);
    expect(w.text()).not.toContain('已新增');
  });

  it('does not replace an edited row with a receipt for another id', async () => {
    const w = await mountIt();
    routes[patch] = () => json({ data: { ...tasks[1], id: 91, title: '新名稱' } });
    await byId(w, 'title-2').trigger('click');
    await byId(w, 'f-title').setValue('新名稱');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(w.text()).not.toContain('已儲存');
    expect(byId(w, 'title-2').text()).toContain('寫習作');
    expect(byId(w, 'f-title').element.value).toBe('新名稱');
    expect(byId(w, 'f-delete').exists()).toBe(false);
    expect(byId(w, 'f-apply').exists()).toBe(false);
    expect(writes()).toHaveLength(1);
  });

  it('compares a confirmed edit with the actual list, not its own cached edit', async () => {
    const w = await mountIt();
    routes[patch] = () => json({ data: { ...tasks[1], title: '新名稱' } });
    await byId(w, 'title-2').trigger('click');
    await byId(w, 'f-title').setValue('新名稱');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(w.text()).toContain('清單還沒顯示');
    expect(writes()).toHaveLength(1);
  });

  it('keeps an explicit zero, including when editing a completed task', async () => {
    const w = await mountIt();
    routes['PATCH /api/v1/study-tasks/3'] = (_, init) => {
      const edited = { ...TASKS[2], ...JSON.parse(init.body) };
      tasks = [TASKS[0], TASKS[1], edited];
      return json({ data: edited });
    };
    await byId(w, 'title-3').trigger('click');
    await byId(w, 'f-note').setValue(' 0 ');
    await byId(w, 'f-save').trigger('click'); await flushPromises();
    expect(writes()[0].body.note).toBe('0');
    expect(byId(w, 'notice').text()).toBe('已儲存');
    expect(byId(w, 'done-3').element.checked).toBe(true);
    expect(byId(w, 'title-3').findAll('span').map(item => item.text())).toContain('0');
  });

  it('rechecks a timeout and keeps incomplete drafts rather than saving twice', async () => {
    routes[post] = () => json({}, 408);
    const w = await mountIt();
    await add(w);
    expect(byId(w, 'f-resume').exists()).toBe(true);
    expect(byId(w, 'f-save').exists()).toBe(false);
    expect(writes()).toHaveLength(1);
  });

  it.each([403, 422, 429])('preserves a definitive HTTP %i without a success message or another request', async status => {
    routes[post] = () => json(null, status);
    const w = await mountIt();
    await add(w);
    expect(calls.at(-1).method).toBe('POST');
    expect(byId(w, 'f-title').element.value).toBe(row.title);
    expect(byId(w, 'form-error').text()).toContain(status === 403 ? '只能查看讀書計畫' : 'HTTP ' + status);
    expect(byId(w, 'f-save').element.disabled).toBe(status === 403);
    expect(writes()).toHaveLength(1);
  });

  it('clears an uncertain operation when another student is opened while checking', async () => {
    const w = await mountIt();
    let respond;
    routes[post] = () => json({});
    routes[list] = () => new Promise(resolve => { respond = resolve; });
    await add(w);
    expect(byId(w, 'f-title').exists()).toBe(true);
    tasks = [task(11, '2026-11-13', { student_id: 2, title: '第二位學生' })];
    await w.setProps({ studentId: 2 }); await flushPromises();
    respond(json({ data: [row] })); await flushPromises();
    expect(w.text()).toContain('第二位學生');
    expect(w.text()).not.toContain(row.title);
    expect(w.text()).not.toMatch(/已新增|無法核對|清單已有相同內容/);
    expect(writes()).toHaveLength(1);
  });
});
