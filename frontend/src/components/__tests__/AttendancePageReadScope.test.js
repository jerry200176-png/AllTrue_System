import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { findAttendanceLessons } from '../../lib/findAttendanceLessons';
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

  const attendance = { id: 71, ClassSessionID: 45, Status: 'present', SignInDT: day + ' 08:00:00' };
  const leave = { ...attendance, id: -46, ClassSessionID: 46, Status: 'leave', retro_leave_without_sign_in: false };
  const recordList = (data, total) => answer({ data, current_page: 1, last_page: 1, per_page: 200, total });
  it.each([
    ['leave without sign-in', [leave], 0],
    ['mixed', [attendance, leave, { ...leave, id: '-47', ClassSessionID: '47', retro_leave_without_sign_in: true }], 1],
    ['leave with sign-in', [attendance, { ...leave, id: 72 }], 2],
  ])('shows a full daily summary including %s', async (_label, rows, total) => {
    await open({ records: () => recordList(rows, total) });
    const summary = view.get('details:has([aria-label$="出缺勤摘要"])');
    expect(summary.text()).toContain('已點名 ' + rows.length);
    expect(view.get('[data-guide="attendance-records"]').text()).toContain('上次更新');
    expect(writes).toEqual([]);
  });

  it.each([
    ['missing ordinary record', [leave], 1],
    ['wrong lesson', [{ ...leave, ClassSessionID: 44 }], 0],
    ['wrong status', [{ ...leave, Status: 'late' }], 0],
    ['wrong day', [{ ...leave, SignInDT: '2026-06-19 08:00:00' }], 0],
    ['duplicate leave', [leave, leave], 0],
    ['also signed in', [attendance, { ...leave, id: -45, ClassSessionID: 45 }], 1],
    ['positive id not counted', [{ ...leave, id: 72 }], 0],
  ])('keeps the summary incomplete for a mismatched supplement (%s)', async (_label, rows, total) => {
    await open({ records: () => recordList(rows, total) });
    expect(view.find('[aria-label$="出缺勤摘要"]').exists()).toBe(false);
    expect(view.get('[data-guide="attendance-records"]').text()).not.toContain('上次更新');
  });

  it('never discounts a leave supplement from the weekly total', async () => {
    await open({ records: q => q.has('date') ? list() : recordList([leave], 0) });
    await action(view.get('[data-guide="attendance-records"]'), '最近 7 天').trigger('click');
    await flushPromises();
    expect(view.find('[aria-label$="出缺勤摘要"]').exists()).toBe(false);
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

  it.each(['attended', 'completed'])('holds an already taught %s lesson that still lacks a mark', async state => {
    const held = { ...lesson, status: state, session_status: state, subject_review_required: true };
    await open({ role: 'teacher', ended: () => list([held]) });
    expect(makeup().text()).toContain('課程已上，缺點名紀錄');
    expect(makeup().text()).toContain('科目待核對');
    expect(makeup().find('select').exists()).toBe(false);
    expect(action(makeup(), '補登')).toBeUndefined();
    expect(writes).toEqual([]);
  });

  it.each(['director', 'teacher'])('keeps a conflicting subject out of single, deferred and batch marks for %s', async role => {
    const hold = { ...scheduled, subject_review_required: true };
    const ok = { ...scheduled, id: 49, class_session_id: 49, student_id: 27, student_name: '另一堂' };
    await open({ role, today: () => list([hold, ok]), ended: () => list([hold]) });
    expect(pending().text()).toContain('科目待核對');
    expect(pending().get('[data-test="subject-review"]').text()).toContain(hold.student_name);
    expect(pending().get('[data-test="subject-review"]').find('button').exists()).toBe(false);
    expect(makeup().text()).toContain('科目待核對');
    expect(makeup().find('select').exists()).toBe(false);
    expect(action(makeup(), '補登')).toBeUndefined();
    await pending().get('input[type="checkbox"]').setValue(true);
    expect(action(pending(), '全部到班（1）')).toBeDefined();
    expect(action(pending(), '全部到班（2）')).toBeUndefined();
    expect(writes).toHaveLength(0);
  });

  it('does not tell a teacher the day is done with a subject waiting for review', async () => {
    await open({ role: 'teacher', today: () => list([{ ...scheduled, subject_review_required: true }]) });
    expect(view.text()).not.toContain(complete);
    expect(view.text()).not.toContain('今日沒有待點名堂次');
    expect(pending().text()).toContain('科目待核對');
    expect(pending().find('input[type="checkbox"]').exists()).toBe(false);
    expect(action(pending(), '點名')).toBeUndefined();
    expect(writes).toHaveLength(0);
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

  function queueOf(length) {
    return Array.from({ length }, (_, i) => ({
      ...lesson, id: 31 + i, class_session_id: 31 + i, student_name: '待核對' + (31 + i),
    }));
  }
  function queuePage(q, queue, per = 50) {
    const page = Number(q.get('page'));
    return answer({
      data: queue.slice((page - 1) * per, page * per),
      current_page: page, total: queue.length, per_page: per, last_page: Math.max(1, Math.ceil(queue.length / per)),
    });
  }
  async function loadMore() {
    await action(makeup(), '載入更多').trigger('click');
    await flushPromises();
  }
  async function markFirst() {
    await makeup().get('select').setValue('absent');
    await action(makeup(), '補登').trigger('click');
    await flushPromises();
  }
  const receipt = () => answer({ ClassSessionID: 31, Status: 'absent' }, 201);
  const choices = () => makeup().findAll('select');
  const labels = () => choices().map(s => s.attributes('aria-label').split(' ')[0]);
  it('keeps a verified arrival out of a makeup list still loading on first open', async () => {
    const delayed = deferred();
    await open({
      today: () => list(writes.length ? [] : [scheduled]),
      ended: () => reads.length === 1 ? delayed.wait : list(),
      write: () => answer({ ClassSessionID: 31, Status: 'present' }, 201),
    });
    await action(pending(), '點名').trigger('click');
    await flushPromises();
    delayed.release(list([scheduled]));
    await flushPromises();
    expect(makeup().find('select').exists()).toBe(false);
    expect(next().text()).toContain(complete);
    expect(reads).toHaveLength(2);
    expect(writes).toHaveLength(1);
  });

  it('never restores a marked lesson from the delayed initial day queue', async () => {
    const delayed = deferred();
    await open({
      today: () => writes.length ? list() : delayed.wait,
      ended: () => list([scheduled]), write: receipt,
    });
    await markFirst();
    delayed.release(list([scheduled]));
    await flushPromises();
    expect(action(pending(), '點名')).toBeUndefined();
    expect(next().text()).toContain(complete);
    expect(writes).toHaveLength(1);
  });

  it.each(['single', 'batch'])('refills a shifted page after %s check-in from today', async mode => {
    const queue = [scheduled, ...queueOf(5).slice(1)];
    await open({
      today: () => list(writes.length ? [] : [scheduled]),
      ended: q => queuePage(q, queue.slice(writes.length), 3),
      write: () => answer(mode === 'batch'
        ? { results: [{ success: true, class_session_id: 31 }], success_count: 1, fail_count: 0 }
        : { ClassSessionID: 31, Status: 'present' }, 201),
    });
    await choices()[2].setValue('late');
    if (mode === 'batch') await pending().get('input[type="checkbox"]').setValue(true);
    await action(pending(), mode === 'batch' ? '全部到班（1）' : '點名').trigger('click');
    await flushPromises();
    await loadMore();
    expect(labels()).toEqual(queue.slice(1).map(row => row.student_name));
    expect(choices()[1].element.value).toBe('late');
    expect(reads.map(r => r.page)).toEqual(['1', '1', '2']);
    expect(writes).toHaveLength(1);
  });

  it('loads all 59 remaining lessons after marking one of 60 without losing another choice', async () => {
    const queue = queueOf(60);
    await open({ ended: q => queuePage(q, queue.slice(writes.length)), write: receipt });
    await choices()[1].setValue('late');
    await markFirst();
    expect(reads).toHaveLength(1);
    await loadMore();
    expect(labels()).toEqual(queue.slice(1).map(row => row.student_name));
    expect(choices()[0].element.value).toBe('late');
    expect(choices()[49].element.value).toBe('');
    expect(action(makeup(), '載入更多')).toBeUndefined();
    expect(reads.map(r => r.page)).toEqual(['1', '1', '2']);
    expect(writes).toHaveLength(1);
    expect(makeup().text()).toContain('已補登');
    await action(makeup(), '查詢').trigger('click');
    await flushPromises();
    expect(makeup().text()).not.toContain('已補登');
    expect(writes).toHaveLength(1);
  });

  it('repairs only the last shifted page and retains selections on both previously loaded pages', async () => {
    const queue = queueOf(9);
    await open({ ended: q => queuePage(q, queue.slice(writes.length), 3), write: receipt });
    await loadMore();
    await choices()[2].setValue('present');
    await choices()[5].setValue('late');
    await markFirst();
    await loadMore();
    expect(labels()).toEqual(queue.slice(1).map(row => row.student_name));
    expect(choices()[1].element.value).toBe('present');
    expect(choices()[4].element.value).toBe('late');
    expect(reads.map(r => r.page)).toEqual(['1', '2', '2', '3']);
    expect(writes).toHaveLength(1);
  });

  it('keeps the same list and selection visible during a slow page append', async () => {
    const queue = queueOf(5);
    const delayed = deferred();
    await open({ ended: q => reads.length === 2 ? delayed.wait : queuePage(q, queue, 3) });
    const retained = choices()[1].element;
    await choices()[1].setValue('late');
    const summary = next().text();
    await loadMore();
    expect(next().text()).toBe(summary);
    expect(choices()).toHaveLength(3);
    expect(choices()[1].element).toBe(retained);
    expect(choices()[1].element.value).toBe('late');
    expect(action(makeup(), '載入中…').attributes('disabled')).toBeDefined();
    expect(makeup().findAll('tbody button')[1].attributes('disabled')).toBeDefined();
    delayed.release(queuePage(new URLSearchParams({ page: '2' }), queue, 3));
    await flushPromises();
    expect(choices()).toHaveLength(5);
    expect(choices()[1].element).toBe(retained);
    expect(choices()[1].element.value).toBe('late');
    expect(makeup().findAll('tbody button')[1].attributes('disabled')).toBeUndefined();
    expect(writes).toEqual([]);
  });

  it('discards a page requested before the mark was confirmed', async () => {
    const queue = queueOf(5);
    const delayed = deferred();
    const post = deferred();
    await open({ ended: q => reads.length === 2 ? delayed.wait : queuePage(q, queue.slice(writes.length), 3), write: () => post.wait });
    await markFirst();
    await loadMore();
    post.release(receipt());
    await flushPromises();
    delayed.release(queuePage(new URLSearchParams({ page: '2' }), queue, 3));
    await flushPromises();
    expect(labels()).toEqual(['待核對32', '待核對33']);
    await loadMore();
    expect(labels()).toEqual(queue.slice(1).map(row => row.student_name));
    expect(writes).toHaveLength(1);
  });

  it('never transfers a selection if the same lesson now belongs to someone else', async () => {
    const queue = queueOf(4);
    await open({ ended: q => queuePage(q, queue.slice(writes.length), 3), write: receipt });
    await choices()[1].setValue('late');
    await markFirst();
    queue[1].student_id++;
    await loadMore();
    expect(makeup().find('[role="alert"]').exists()).toBe(true);
    expect(choices()).toHaveLength(0);
    expect(writes).toHaveLength(1);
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

describe('today lesson finder #6671', () => {
  const at = { ...lesson, status: 'scheduled', session_status: 'scheduled', start_time: '17:00', end_time: '19:00' };
  const listToday = () => list([
    at,
    { ...at, class_session_id: 32, id: 32, student_id: 8, student_name: '另一位', subject_name: '英文' },
    { ...at, class_session_id: 33, id: 33, student_id: 9, student_name: '待確認', subject_review_required: true },
    { ...at, class_session_id: 34, id: 34, student_id: 10, student_name: '已到教室', status: 'attended', session_status: 'attended' },
  ]);
  const input = () => pending().get('[aria-label="搜尋今日課堂"]');
  const find = async query => {
    await action(pending(), '找課').trigger('click');
    await input().setValue(query);
    await flushPromises();
  };
  it.each(['teacher', 'director'])('separates held, marked and pending without transmitting the search (%s)', async role => {
    await open({ role, today: listToday });
    const calls = fetch.mock.calls.length;
    await find('數學 １７～１９');
    expect(pending().text()).toContain('待點名 1');
    expect(pending().text()).toContain('待核對 1');
    expect(pending().text()).toContain('已標記 1');
    expect(pending().text()).not.toContain('另一位');
    await input().setValue('待確認');
    expect(pending().get('[data-test="subject-review"]').text()).toContain('待確認');
    expect(pending().find('input[type="checkbox"]').exists()).toBe(false);
    await input().setValue('已到教室');
    expect(pending().text()).toContain('已標記 1');
    expect(pending().text()).not.toContain('科目待核對');
    await input().setValue('沒有這堂');
    expect(pending().text()).toContain('今日清單查無符合的課');
    expect(pending().text()).not.toContain(complete);
    expect(pending().find('input[type="checkbox"]').exists()).toBe(false);
    expect(fetch.mock.calls).toHaveLength(calls);
    expect(writes).toEqual([]);
  });
  it('drops hidden selections and limits batch marking to the matching pending row', async () => {
    await open({ today: listToday, write: () => answer({ success: true, results: [] }) });
    await pending().get('input[type="checkbox"]').setValue(true);
    expect(action(pending(), '全部到班（2）')).toBeDefined();
    await find('測試分校甲 17:00–19:00');
    expect(action(pending(), '全部到班（1）')).toBeDefined();
    await input().setValue('');
    expect(action(pending(), '全部到班（2）')).toBeUndefined();
    await action(pending(), '全部到班（1）').trigger('click');
    await flushPromises();
    expect(writes).toHaveLength(1);
    expect(writes[0][1].items.map(i => i.ClassSessionID)).toEqual([31]);
  });
  it.each(['遲到', '請假'])('excludes %s from both previous and fresh 全部到班 selections', async label => {
    await open({ today: listToday });
    const all = pending().get('input[type="checkbox"]');
    await all.setValue(true);
    await action(pending(), label).trigger('click');
    await flushPromises();
    expect(pending().get('tbody input[type="checkbox"]').element.disabled).toBe(true);
    expect(action(pending(), '全部到班（1）')).toBeDefined();
    await all.setValue(false);
    await all.setValue(true);
    await action(pending(), '全部到班（1）').trigger('click');
    await flushPromises();
    expect(writes).toHaveLength(1);
    expect(writes[0][1].items.map(i => i.ClassSessionID)).toEqual([32]);
  });
  it('uses a fresh selection when an attendance id reappears under a new scope', async () => {
    await open({ today: listToday });
    await action(pending(), '請假').trigger('click');
    expect(pending().find('[aria-pressed="true"]').text()).toBe('請假');
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(pending().find('[aria-pressed="true"]').exists()).toBe(false);
    expect(pending().get('tbody input[type="checkbox"]').element.disabled).toBe(false);
    expect(writes).toEqual([]);
  });
  it('clears private search on branch change and restores focus on Escape', async () => {
    await open({ today: listToday });
    await find('測試分校甲');
    expect(document.activeElement).toBe(input().element);
    await input().trigger('keydown', { key: 'Escape' });
    await flushPromises();
    expect(document.activeElement).toBe(action(pending(), '找課').element);
    await find('另一位');
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(pending().find('[aria-label="搜尋今日課堂"]').exists()).toBe(false);
    expect(action(pending(), '找課').attributes('aria-expanded')).toBe('false');
    await action(pending(), '找課').trigger('click');
    expect(input().element.value).toBe('');
    expect(writes).toEqual([]);
  });
  it('never presents an incomplete response as no results', async () => {
    await open({ today: () => answer({ data: [at], total: 501, current_page: 1, last_page: 2 }) });
    await find('找不到的課');
    expect(pending().text()).not.toContain('今日清單查無符合的課');
    expect(pending().text()).toContain('部分待點名資料不完整');
  });
});

describe('findAttendanceLessons', () => {
  const first = { start_time: '09:00:00', end_time: '11:30:00', student_name: '測試甲', teacher_name: '陳老師', subject_name: '數學', note: '不可搜尋的備註' };
  const second = { ...first, student_name: '測試乙', subject_name: '英文', end_time: '11:00' };
  const rows = [first, second];
  it.each(['9 ~ 11:30', '９：００～１１：３０', '09:00 至 11:30', '9—11:30'])('matches the full interval %s', text => {
    expect(findAttendanceLessons(rows, text)).toEqual([first]);
  });
  it('keeps both students at a shared start and intersects additional terms', () => {
    expect(findAttendanceLessons(rows, '９')).toEqual(rows);
    expect(findAttendanceLessons(rows, '陳 數學 9')).toEqual([first]);
    expect(findAttendanceLessons(rows, '乙 9–11')).toEqual([second]);
    expect(findAttendanceLessons(rows, '甲 英文')).toEqual([]);
  });
  it('does not infer matches from ids, end time, free text or absent fields', () => {
    expect(findAttendanceLessons(rows, '備註')).toEqual([]);
    expect(findAttendanceLessons(rows, '11:30')).toEqual([]);
    expect(findAttendanceLessons([{ id: 9 }], '9')).toEqual([]);
    expect(findAttendanceLessons(rows, ' 　')).toBe(rows);
  });
});
