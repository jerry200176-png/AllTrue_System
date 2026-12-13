import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AttendancePage from '../../pages/AttendancePage.vue';

const { session } = vi.hoisted(() => ({ session: vi.fn() }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: session } } }));
vi.mock('../../lib/adoptionTelemetry', () => ({ trackAdoptionEvent: vi.fn() }));

const day = '2026-06-20';
const lesson = {
  id: 31, class_session_id: 31, student_id: 7, student_class_id: 4, teacher_id: 9,
  session_date: day, student_name: '測試分校甲', subject_name: '數學', teacher_name: '測試',
  start_time: '08:00', end_time: '09:00', status: 'completed', session_status: 'completed',
};
const answer = (json, status = 200) => ({ json: async () => json, status, ok: status >= 200 && status < 300 });
const list = (data = []) => answer({ data, current_page: 1, last_page: 1, total: data.length });
const signedIn = { data: { session: { access_token: 'local-only' } } };
function deferred() {
  let release;
  const wait = new Promise(resolve => { release = resolve; });
  return { release, wait };
}

let view;
let writes;
let reads;
const makeup = () => view.get('[data-guide="attendance-makeup"]');
const pending = () => view.get('[data-guide="attendance-pending-list"]');
const action = (zone, text) => zone.findAll('button').find(button => button.text().trim() === text);
const next = () => pending().find('[data-test="attendance-next-action"]');
const complete = '目前清單沒有今天待點名的課';
const noRows = '此期間沒有尚未點名';
async function open({ ended = () => list(), today = () => list([lesson]), write, records = () => list(), role = 'director' } = {}) {
  writes = [];
  reads = [];
  vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
    const { pathname, searchParams } = new URL(url, 'https://example.invalid');
    if (options.method && options.method !== 'GET') {
      writes.push([pathname, JSON.parse(options.body)]);
      return write?.() ?? answer({});
    }
    if (pathname.endsWith('/attendance')) return records(searchParams);
    if (pathname.endsWith('/class-sessions')) return today();
    if (pathname.endsWith('/attendance/ended-sessions')) {
      reads.push(Object.fromEntries(searchParams));
      return ended(searchParams);
    }
    return list();
  }));
  view = mount(AttendancePage, {
    attachTo: document.body, props: { branchId: 1, userRole: role, userId: 8 },
    global: { stubs: { teleport: true, TeacherMonthlyAttendance: true, TeacherAdjustModal: true } },
  });
  await flushPromises();
}
beforeEach(() => {
  session.mockReset().mockResolvedValue(signedIn);
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(day + 'T09:00:00+08:00'));
});
afterEach(() => {
  view?.unmount();
  view = null;
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('#6223 — handoff from the director day to attendance', () => {
  it.each(['director', 'teacher'])('keeps an ended but unmarked lesson actionable for %s', async (role) => {
    await open({ role, ended: () => list([lesson]) });
    expect(view.text()).not.toContain('今日待點名堂次已全部完成');
    expect(makeup().text()).toContain(lesson.student_name);
    expect(view.text()).not.toContain(complete);
    expect(view.text()).not.toContain('今日沒有待點名堂次');
    expect(next().text()).toContain('今天還有待補點名的課');
    const jump = view.findAll('button').filter(button => button.text().trim() === '查看待補點名');
    expect(jump).toHaveLength(1);
    await jump[0].trigger('click');
    expect(document.activeElement).toBe(makeup().element);
    expect(makeup().get('select').element.value).toBe('');
    expect(action(makeup(), '補登').attributes('disabled')).toBeDefined();
    expect(writes).toEqual([]);
    expect(reads).toEqual([expect.objectContaining({ start_date: '2026-06-13', end_date: day })]);
  });

  it('keeps the original next step when only yesterday has a missing entry', async () => {
    await open({ ended: () => list([{ ...lesson, session_date: '2026-06-19' }]) });
    expect(next().text()).toContain(complete);
    expect(action(pending(), '前往評量審核')).toBeDefined();
    expect(makeup().text()).toContain(lesson.student_name);
  });

  it('waits for both sources before showing an empty day', async () => {
    const read = deferred();
    await open({ ended: () => read.wait });
    expect(view.text()).not.toContain(complete);
    read.release(list());
    await flushPromises();
    expect(makeup().text()).toContain(noRows);
    expect(next().text()).toContain(complete);
    expect(writes).toEqual([]);
  });

  it.each([
    ['failed', answer({}, 503)], ['malformed', answer({})],
    ['missing pagination', answer({ data: [] })],
    ['conflicting total', answer({ data: [], total: 1, last_page: 1 })],
    ['wrong date', list([{ ...lesson, session_date: '2026-05-31' }])],
    ['missing id', list([{ ...lesson, student_id: 0 }])],
    ['invalid day', list([{ ...lesson, session_date: '2026-06-1x' }])],
    ['invalid id', list([{ ...lesson, class_session_id: true }])],
    ['repeated', list([lesson, lesson])],
  ])('never turns a %s makeup list into success', async (_label, response) => {
    let retry = false;
    await open({ ended: () => retry ? list() : response });
    expect(makeup().text()).not.toContain(noRows);
    expect(view.text()).not.toContain(complete);
    expect(makeup().find('select').exists()).toBe(false);
    expect(makeup().find('[role="alert"]').exists()).toBe(true);
    retry = true;
    await action(makeup(), '查詢').trigger('click');
    await flushPromises();
    expect(next().text()).toContain(complete);
    expect(reads).toHaveLength(2);
    expect(writes).toEqual([]);
  });

  it.each([
    ['unknown', list([{ ...lesson, status: 'unknown' }])],
    ['missing start', list([{ ...lesson, start_time: '' }])],
    ['bad shape', answer({ data: [] })],
  ])('does not claim success for a %s day', async (_label, result) => {
    await open({ today: () => result });
    expect(pending().get('[role="alert"]').text()).toContain('資料不完整');
    expect(view.text()).not.toContain(complete);
    expect(writes).toEqual([]);
  });

  it('does not assume a first page with more lessons is the whole day', async () => {
    await open({ today: () => answer({ data: [lesson], total: 501, current_page: 1, last_page: 2 }) });
    expect(pending().text()).toContain('部分');
    expect(view.text()).not.toContain(complete);
  });

  it('discards the previous campus and choice even when the replacement fails', async () => {
    await open({ ended: q => q.get('branch_id') === '1' ? list([lesson]) : answer({}, 503) });
    await makeup().get('select').setValue('absent');
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(makeup().text()).not.toContain(lesson.student_name);
    expect(makeup().find('select').exists()).toBe(false);
    expect(view.text()).not.toContain(complete);
    await view.setProps({ branchId: 1 });
    await flushPromises();
    expect(makeup().get('select').element.value).toBe('');
    expect(writes).toEqual([]);
  });

  it('changing dates invalidates old choices and a delayed response cannot undo it', async () => {
    const read = deferred();
    let refresh = false;
    await open({ ended: () => refresh ? read.wait : list([lesson]) });
    await makeup().get('select').setValue('absent');
    refresh = true;
    await action(makeup(), '查詢').trigger('click');
    await flushPromises();
    await makeup().get('#att-makeup-end').setValue('2026-06-19');
    read.release(list([lesson]));
    await flushPromises();
    expect(makeup().text()).not.toContain(lesson.student_name);
    expect(makeup().text()).not.toContain(noRows);
    expect(makeup().text()).toContain('查詢');
    expect(view.text()).not.toContain(complete);
    expect(writes).toEqual([]);
  });

  it('does not submit after the scope changes while checking the session', async () => {
    await open({ ended: () => list([lesson]) });
    await makeup().get('select').setValue('absent');
    const login = deferred();
    session.mockReturnValueOnce(login.wait);
    await action(makeup(), '補登').trigger('click');
    await view.setProps({ branchId: 2 });
    login.release(signedIn);
    await flushPromises();
    expect(writes).toEqual([]);
  });

  it('keeps one explicit submission and does not carry a late receipt into another campus', async () => {
    const posted = deferred();
    await open({ ended: q => q.get('branch_id') === '1' ? list([lesson]) : list(), write: () => posted.wait });
    await makeup().get('select').setValue('absent');
    const submit = action(makeup(), '補登');
    await Promise.all([submit.trigger('click'), submit.trigger('click')]);
    await flushPromises();
    expect(writes).toEqual([['/api/v1/attendance', {
      StudentID: 7, StudentClassID: 4, TeacherID: 9, ClassSessionID: 31, Status: 'absent',
    }]]);
    await view.setProps({ branchId: 2 });
    await flushPromises();
    posted.release(answer({}));
    await flushPromises();
    expect(makeup().text()).not.toContain(lesson.student_name);
    expect(makeup().text()).not.toContain('已補登');
    expect(writes).toHaveLength(1);
  });

  it.each(['director', 'teacher'])('keeps unknown, filtered, and empty days distinct for %s', async role => {
    const records = () => view.get('[data-guide="attendance-records"]');
    const query = () => records().get('[aria-label="查詢出缺勤日期"]');
    const loading = deferred();
    const dates = [];
    await open({ role, records: q => {
      dates.push(q.get('date'));
      return dates.length === 1 ? list() : loading.wait;
    } });
    expect(records().text()).toContain('今日尚無出缺勤紀錄');
    expect(records().text()).toContain('上次更新');
    await query().setValue('2026-06-18');
    await flushPromises();
    expect(records().text()).toContain('讀取中');
    expect(records().text()).not.toMatch(/上次更新|尚無出缺勤/);
    loading.release(list());
    await flushPromises();
    expect(records().text()).toContain('2026-06-18尚無出缺勤紀錄');
    if (role === 'director') expect(action(records(), '今天').attributes('aria-pressed')).toBe('false');
    const name = records().get('[aria-label="搜尋學生姓名"]');
    await name.setValue('診斷範例');
    expect(records().text()).toContain('沒有符合篩選的紀錄');
    expect(records().text()).not.toContain('尚無出缺勤');
    await name.setValue('');
    expect(records().text()).toContain('2026-06-18尚無出缺勤紀錄');
    await query().setValue('');
    await flushPromises();
    expect(records().text()).toContain('請選擇日期');
    expect(records().text()).not.toMatch(/上次更新|尚無出缺勤/);
    await query().setValue('2026-06-21');
    await flushPromises();
    expect(records().text()).toContain('請選擇今天或更早的日期');
    expect(dates).toEqual([day, '2026-06-18']);
    expect(writes).toEqual([]);
  });

  it('does not advance the success time when a refresh fails', async () => {
    let n = 0;
    await open({ records: () => ++n === 1 ? list() : answer({}, 503) });
    const records = () => view.get('[data-guide="attendance-records"]');
    expect(records().text()).toContain('上次更新');
    await action(view, '重新整理').trigger('click');
    await flushPromises();
    expect(records().text()).toContain('無法完整顯示');
    expect(records().text()).not.toMatch(/上次更新|尚無出缺勤/);
    expect(view.text()).toContain('載入出缺勤記錄失敗');
    expect(writes).toEqual([]);
  });

  it('keeps the record summary in the selected period, distinct from the day queue', async () => {
    const records = () => view.get('[data-guide="attendance-records"]');
    const summary = () => view.get('details:has([aria-label$="出缺勤摘要"])');
    await open({ records: q => list((q.has('start_date') ? [4, 5, 6] : [4]).map(id => ({
      id, ClassSessionID: id, Status: 'present', SignInDT: day + ' 08:00:00', person_name: '測試',
    }))) });
    expect(summary().text()).toContain('查看今日點名摘要');
    expect(summary().text()).toContain('已點名 1');
    await action(records(), '最近 7 天').trigger('click');
    await flushPromises();
    expect(summary().text()).toContain('查看最近 7 天點名摘要');
    expect(summary().text()).toContain('已點名 3');
    expect(summary().text()).not.toMatch(/今日|待處理/);
    expect(reads).toHaveLength(1);
    expect(writes).toEqual([]);
  });

  it.each([['bad data', answer({})], ['truncated', answer({ data: [], total: 5 })], ['failed', answer({}, 503)]])(
    'never presents a zero for %s records', async (_label, reply) => {
      await open({ records: () => reply });
      const summary = view.findAll('summary').find(el => el.text().includes('點名摘要'));
      expect(summary.text()).toContain('無法完整顯示');
      expect(summary.text()).not.toContain('已點名 0');
      const records = view.get('[data-guide="attendance-records"]');
      expect(records.text()).toContain('無法完整顯示');
      expect(records.text()).not.toMatch(/上次更新|尚無出缺勤/);
      expect(next().text()).toContain(complete);
    });

  it.each([['teacher', 8], ['director', 9]])('invalidates the old reader and a delayed lookup for %s / %i', async (userRole, userId) => {
    const old = deferred();
    let n = 0;
    await open({ ended: () => ++n === 1 ? old.wait : list() });
    await view.setProps({ userId, userRole });
    await flushPromises();
    old.release(list([lesson]));
    await flushPromises();
    expect(makeup().text()).not.toContain(lesson.student_name);
    expect(makeup().text()).toContain(noRows);
    expect(reads).toHaveLength(2);
    expect(writes).toEqual([]);
  });

  it('cancels a pending submit on unmount before the request leaves the page', async () => {
    await open({ ended: () => list([lesson]) });
    await makeup().get('select').setValue('absent');
    const login = deferred();
    session.mockReturnValueOnce(login.wait);
    await action(makeup(), '補登').trigger('click');
    view.unmount();
    view = null;
    login.release(signedIn);
    await flushPromises();
    expect(writes).toEqual([]);
  });

  it.each([
    ['timeout', () => Promise.reject(new Error('offline'))],
    ['unrelated receipt', () => answer({ ClassSessionID: 59, Status: 'absent' }, 201)],
    ['malformed receipt', () => answer({ ClassSessionID: [31], Status: 'absent' }, 201)],
    ['status differs', () => answer({ ClassSessionID: 31, Status: 'present' }, 201)],
    ['server error', () => answer({}, 503)],
    ['missing receipt', () => answer({})],
  ])('requires a deliberate check after a %s, without repeating the mark', async (_label, write) => {
    await open({ ended: () => writes.length ? list() : list([lesson]), write });
    await makeup().get('select').setValue('absent');
    await action(makeup(), '補登').trigger('click');
    await flushPromises();
    expect(makeup().text()).toContain('補登結果尚未確認');
    expect(makeup().text()).not.toContain('已補登');
    expect(makeup().text()).not.toContain(noRows);
    expect(view.text()).not.toContain(complete);
    expect(action(makeup(), '補登')).toBeUndefined();
    expect(reads).toHaveLength(1);
    await action(makeup(), '查詢').trigger('click');
    await flushPromises();
    expect(reads).toHaveLength(2);
    expect(next().text()).toContain(complete);
    expect(writes).toHaveLength(1);
  });

  it.each([31, '31'])('accepts a matching receipt (%j) once without an extra lookup', async (id) => {
    await open({ ended: () => list([lesson]), write: () => answer({ ClassSessionID: id, Status: 'absent' }, 201) });
    await makeup().get('select').setValue('absent');
    await action(makeup(), '補登').trigger('click');
    await flushPromises();
    expect(makeup().text()).toContain('已補登');
    expect(next().text()).toContain(complete);
    expect(reads).toHaveLength(1);
    expect(writes).toHaveLength(1);
  });

  const scheduled = { ...lesson, status: 'scheduled', session_status: 'scheduled' };
  it.each(['wrong day', 'returned after midnight'])('discards a pending list for a different Taipei date (%s)', async reason => {
    const result = deferred();
    await open({ today: () => result.wait });
    if (reason === 'returned after midnight') vi.setSystemTime(new Date('2026-06-21T00:00:00+08:00'));
    result.release(list([{ ...scheduled, session_date: reason === 'wrong day' ? '2026-06-19' : day }]));
    await flushPromises();
    expect(pending().text()).toContain('日期');
    expect(pending().text()).not.toContain(lesson.student_name);
    expect(next().exists()).toBe(false);
    expect(action(pending(), '點名')).toBeUndefined();
    expect(writes).toEqual([]);
  });

  async function twoLists(write) {
    await open({
      today: () => list(writes.length ? [] : [scheduled]),
      ended: () => list([scheduled]), write,
    });
    await makeup().get('select').setValue('absent');
    await pending().get('input[type="checkbox"]').setValue(true);
    return { single: action(pending(), '點名'), batch: action(pending(), '全部到班（1）'), late: action(makeup(), '補登') };
  }

  it('does not let either arrival control re-submit a lesson already being marked in the other list', async () => {
    const posted = deferred();
    const { single, late, batch } = await twoLists(() => posted.wait);
    await late.trigger('click');
    await flushPromises();
    expect(single.attributes('disabled')).toBeDefined();
    expect(batch.attributes('aria-disabled')).toBe('true');
    await single.trigger('click');
    await batch.trigger('click');
    await flushPromises();
    expect(writes).toHaveLength(1);
    posted.release(answer({ ClassSessionID: 31, Status: 'absent' }, 201));
    await flushPromises();
    expect(makeup().text()).toContain('已補登');
    expect(pending().text()).not.toContain(lesson.student_name);
    expect(next().text()).toContain(complete);
    expect(writes).toHaveLength(1);
  });

  it.each(['single', 'batch'])('locks both lists for %s arrival and removes only the matching confirmed item', async mode => {
    const posted = deferred();
    const controls = await twoLists(() => posted.wait);
    await controls[mode].trigger('click');
    await flushPromises();
    expect(controls.late.attributes('disabled')).toBeDefined();
    await controls.late.trigger('click');
    await flushPromises();
    expect(writes).toHaveLength(1);
    posted.release(answer(mode === 'batch'
      ? { results: [{ success: true, class_session_id: 31 }], success_count: 1, fail_count: 0 }
      : { ClassSessionID: 31, Status: 'present' }, 201));
    await flushPromises();
    expect(makeup().text()).not.toContain(lesson.student_name);
    expect(makeup().text()).toContain(noRows);
    expect(writes).toHaveLength(1);
  });

  it('invalidates an arrival in progress before dispatch on campus change', async () => {
    const { single } = await twoLists();
    const login = deferred();
    session.mockReturnValueOnce(login.wait);
    await single.trigger('click');
    await view.setProps({ branchId: 2 });
    login.release(signedIn);
    await flushPromises();
    expect(writes).toEqual([]);
  });

  it('never unlocks an action for an unrecognized session', async () => {
    await open({ ended: () => list([{ ...lesson, session_status: 'other' }]) });
    expect(makeup().find('select').exists()).toBe(false);
    expect(makeup().find('[role="alert"]').exists()).toBe(true);
    expect(writes).toEqual([]);
  });

  it('does not skip the remainder or show success if the next page no longer matches', async () => {
    const prior = { ...lesson, session_date: '2026-06-19' };
    const ended = q => answer({ data: [prior], total: 2, last_page: 2, current_page: Number(q.get('page')) });
    await open({ ended });
    expect(next().text()).toContain('尚未載完');
    await action(makeup(), '載入更多').trigger('click');
    await flushPromises();
    expect(makeup().find('[role="alert"]').exists()).toBe(true);
    expect(makeup().find('select').exists()).toBe(false);
    expect(next().text()).not.toContain(complete);
    expect(writes).toEqual([]);
  });
});
