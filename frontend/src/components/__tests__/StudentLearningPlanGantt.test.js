import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import axe from 'axe-core';

vi.mock('../../lib/authedFetch', () => ({ authedFetch: vi.fn() }));
vi.mock('../../lib/sessionDates', () => ({ ymdInTaipei: () => '2026-11-13' }));
import { authedFetch } from '../../lib/authedFetch';
import Gantt from '../students/StudentLearningPlanGantt.vue';

const json = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const unit = (id, title, s, e, extra = {}) => ({ id, plan_id: 5, sort_order: id, title, planned_start: s, planned_end: e, dates_manual: false, completed_at: null, exam_sequence: null, ...extra });
const PLAN = {
  id: 5, student_class_id: 7, title: '七年級數學', status: 'active', plan_start: '2026-10-01', plan_end: '2026-12-10',
  percent_done: 25, units_behind: 1, next_exam: { sequence: 2, label: '第二次段考', start_date: '2026-12-01', days_left: 18 },
  units: [
    unit(1, '整數', '2026-10-01', '2026-10-14', { completed_at: '2026-10-12 10:00:00' }),
    unit(2, '分數', '2026-10-15', '2026-11-05'),
    unit(3, '代數', '2026-11-10', '2026-11-20', { dates_manual: true }),
    unit(4, '方程式', '2026-11-21', '2026-12-10'),
  ],
};
const COURSE = { id: 7, student: { id: 1, CampusID: 3 }, subject: 'Math', subject_name: '數學', teacher_name: '王老師' };
let plans, routes, calls;
const wrappers = [];
const mountGantt = (props = {}, stubDialogs = true) => {
  const w = mount(Gantt, {
    props: { studentId: 1, branchId: 3, studentGrade: 'J1', ...props },
    global: { stubs: stubDialogs ? { DialogContent: { template: '<section><slot /></section>' } } : {} },
  });
  wrappers.push(w);
  return w;
};
const button = (w, text) => w.findAll('button').find((b) => b.text() === text);
beforeEach(() => {
  plans = [PLAN]; calls = []; routes = {};
  authedFetch.mockReset();
  authedFetch.mockImplementation(async (url, init = {}) => {
    const method = init.method || 'GET';
    calls.push({ method, url, body: init.body ? JSON.parse(init.body) : null });
    const custom = Object.entries(routes).find(([k]) => `${method} ${url}`.includes(k));
    if (custom) return custom[1](url, init);
    if (url.includes('/student-classes')) return json({ data: [COURSE] });
    if (url.includes('/curriculum-templates')) return json({ data: [{ id: 9, title: '七上數學', units_count: 12 }] });
    if (method === 'GET' && url.includes('/learning-plans')) return json({ data: plans });
    return json({ data: PLAN });
  });
});
afterEach(() => { wrappers.splice(0).forEach((w) => w.unmount()); });

describe('student learning plan Gantt (#4970 step 4b)', () => {
  it('passes only the selected unit and scope to the review editor without writing progress', async () => {
    routes['GET /api/v1/students/1/learning-plans'] = () => json({ data: [{ ...PLAN, student_id: 1, campus_id: 3 }], can_assign_study_task: true });
    const w = mountGantt(); await flushPromises();
    await w.get('[aria-label="安排第 2 單元 分數 的複習"]').trigger('click');
    expect(w.emitted('review')).toEqual([[{ studentId: 1, campusId: 3, planId: 5, unitId: 2 }]]);
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it.each([[false, 'active'], [undefined, 'active'], [true, 'draft']])('does not offer review for permission %s on %s', async (allowed, status) => {
    routes['GET /api/v1/students/1/learning-plans'] = () => json({ data: [{ ...PLAN, student_id: 1, campus_id: 3, status }], can_assign_study_task: allowed });
    const w = mountGantt(); await flushPromises();
    expect(w.text()).toContain('分數');
    expect(w.text()).not.toContain('安排複習');
  });

  it('asks for nothing when the parent clears the student on close (in-app #665: no /students/null request)', async () => {
    const w = mountGantt();
    await flushPromises();
    const before = calls.length;
    await w.setProps({ studentId: null });
    await flushPromises();
    expect(calls.length).toBe(before);
    expect(calls.some((c) => c.url.includes('null'))).toBe(false);
  });

  async function openEmptyLibrary(props = { canManageTemplates: true }, capability = true, data = []) {
    plans = [];
    routes['GET /api/v1/curriculum-templates'] = () => json({ data, can_create_with_units: capability });
    const w = mountGantt(props); await flushPromises();
    await button(w, '套用教材範本').trigger('click'); await flushPromises();
    return w;
  }

  it.each([null, {}, { id: 1, CampusID: 4 }, { id: 2, CampusID: 3 }, { id: true, CampusID: 3 }])(
    'cannot publish from an empty plan with unverified student ownership (%j)', async student => {
      routes['GET /api/v1/student-classes'] = () => json({ data: [{ ...COURSE, student, branch_id: 3 }] });
      const w = await openEmptyLibrary();
      if (student) {
        expect(w.text()).toContain('無法核對學生所屬分校');
        expect(calls.some(c => c.url.includes('/curriculum-templates'))).toBe(false);
      }
      expect(button(w, '建立教材範本')).toBeUndefined();
      expect(button(w, '套用')).toBeUndefined();
      expect(calls.every(c => c.method === 'GET')).toBe(true);
    },
  );

  it('publishes at the student campus even when the course uses a shared room elsewhere', async () => {
    routes['GET /api/v1/student-classes'] = () => json({ data: [{ ...COURSE, student_id: 1, branch_id: 4 }] });
    routes['POST /api/v1/curriculum-templates/outline'] = (_, init) => json({ data: { ...JSON.parse(init.body), id: 49 } });
    const w = await openEmptyLibrary({ canManageTemplates: true, branchId: '3' });
    await prepareFirstBook(w);
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    const writes = calls.filter(c => c.method !== 'GET');
    expect(writes).toHaveLength(1);
    expect(writes[0].body.campus_id).toBe(3);
    expect(writes[0].body).not.toHaveProperty('student');
    expect(writes[0].body).not.toHaveProperty('student_id');
  });

  async function prepareFirstBook(w) {
    await button(w, '建立教材範本').trigger('click'); await flushPromises();
    expect(w.text()).toContain('本分校');
    await w.get('select[aria-label="從出版社目錄帶入"]').setValue('Math-J1-1-翰林');
    await button(w, '帶入').trigger('click');
    await w.get('input[aria-label="單元 1 名稱"]').setValue('先複習正負數');
  }

  it.each(['作文', '', null])('never treats the fallback Math key for %s as verified or preselects another subject', async name => {
    routes['GET /api/v1/student-classes'] = () => json({ data: [{ ...COURSE, subject_name: name }] });
    const w = await openEmptyLibrary({ canManageTemplates: true }, true, [{ id: 9, title: '七上數學', units_count: 8 }]);
    expect(w.text()).toContain(name || '科目待確認');
    expect(calls.filter(c => c.url.includes('/curriculum-templates')).every(c => !c.url.includes('subject=Math'))).toBe(true);
    expect(w.get('select option[value="9"]').element.selected).toBe(false);
    await button(w, '建立教材範本').trigger('click'); await flushPromises();
    const select = w.get('.ctp-editor select[aria-label="科目"]');
    expect(select.element.value).toBe('');
    expect(w.find('select[aria-label="從出版社目錄帶入"]').exists()).toBe(false);
    await w.get('.ctp-editor input').setValue('第一冊');
    await button(w, '加單元').trigger('click');
    await w.get('input[aria-label="單元 1 名稱"]').setValue('第一單元');
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    expect(calls.filter(c => c.method !== 'GET')).toHaveLength(0);
    await select.setValue(name || 'Chinese');
    routes['POST /api/v1/curriculum-templates/outline'] = (url, init) => json({ data: { id: 58, ...JSON.parse(init.body) } });
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    expect(calls.filter(c => c.method === 'POST').map(c => c.body.subject)).toEqual([name || 'Chinese']);
  });

  it.each([['國語', 'Chinese'], ['理化', 'Science'], ['自然', 'Science'], ['地科', 'Science'], ['English', 'English']])(
    'filters with the known course subject %s despite the compatibility key', async (name, key) => {
      routes['GET /api/v1/student-classes'] = () => json({ data: [{ ...COURSE, subject_name: name }] });
      const w = await openEmptyLibrary();
      expect(calls.find(c => c.url.includes('/curriculum-templates')).url).toContain('subject=' + key);
      await button(w, '建立教材範本').trigger('click'); await flushPromises();
      expect(w.find('.ctp-editor select[aria-label="科目"]').exists()).toBe(false);
    },
  );

  it('never retries a combined create as metadata if the server rolls back after loading', async () => {
    const w = await openEmptyLibrary();
    await prepareFirstBook(w);
    routes['POST /api/v1/curriculum-templates/outline'] = () => json({ message: 'Not Found' }, 404);
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    expect(calls.filter(c => c.method !== 'GET').map(c => c.url)).toEqual(['/api/v1/curriculum-templates/outline']);
    expect(button(w, '儲存並啟用範本')).toBeUndefined();
    expect(button(w, '重新載入範本')).toBeDefined();
    expect(w.text()).toContain('服務版本已變更');
    await button(w, '重新載入範本').trigger('click'); await flushPromises();
    expect(calls.filter(c => c.method !== 'GET')).toHaveLength(1);
  });

  it('previews the publisher units, saves once for this campus and requires a separate student action', async () => {
    routes['POST /api/v1/curriculum-templates/outline'] = (url, init) => json({ data: { id: 55, ...JSON.parse(init.body) } });
    const w = await openEmptyLibrary();
    expect(button(w, '套用')).toBeUndefined();
    await prepareFirstBook(w);
    const writes = () => calls.filter(c => c.method !== 'GET');
    expect(writes()).toHaveLength(0);
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    expect(writes()).toHaveLength(1);
    expect(writes()[0].body).toMatchObject({ campus_id: 3, subject: 'Math', grade: 'J1', status: 'active', publisher: '翰林' });
    expect(writes()[0].body.units).toHaveLength(11);
    expect(writes()[0].body.units[0].title).toBe('先複習正負數');
    expect(w.text()).toContain('七年級上學期數學（翰林）（11 個單元）');
    plans = [PLAN];
    await button(w, '套用').trigger('click'); await flushPromises();
    expect(writes()).toHaveLength(2);
    expect(writes()[1]).toMatchObject({ url: '/api/v1/students/1/learning-plans', body: { student_class_id: 7, template_id: 55 } });
    expect(w.findAll('[data-testid="gantt-bar"]')).toHaveLength(4);
  });

  it.each([[false, true], [true, false], [true, null]])('requires the director role (%s) and campus capability (%s)', async (canManageTemplates, capability) => {
    const w = await openEmptyLibrary({ canManageTemplates }, capability);
    expect(button(w, '建立教材範本')).toBeUndefined();
    expect(button(w, '套用')).toBeUndefined();
    expect(w.text()).toContain('教材範本庫');
    expect(w.text()).not.toContain('計畫開始日');
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it('excludes empty active shells and keeps cancellation read-only', async () => {
    const w = await openEmptyLibrary({ canManageTemplates: true }, true, [{ id: 90, title: '沒有單元', units_count: 0 }]);
    expect(button(w, '套用')).toBeUndefined();
    await prepareFirstBook(w);
    await w.get('.ctp-editor').findAll('button').find(b => b.text() === '取消').trigger('click');
    expect(button(w, '建立教材範本')).toBeDefined();
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it('requires one unit, ignores repeated clicks and never attaches an old campus save to a new student', async () => {
    let release;
    routes['POST /api/v1/curriculum-templates/outline'] = (url, init) => new Promise(resolve => {
      release = () => resolve(json({ data: { id: 72, ...JSON.parse(init.body) } }));
    });
    const w = await openEmptyLibrary();
    await button(w, '建立教材範本').trigger('click'); await flushPromises();
    await w.get('.ctp-editor input').setValue('第一期');
    await button(w, '儲存並啟用範本').trigger('click');
    expect(w.text()).toContain('至少一個單元');
    expect(calls.every(c => c.method === 'GET')).toBe(true);
    await button(w, '加單元').trigger('click');
    await w.get('input[aria-label="單元 1 名稱"]').setValue('比例');
    const go = button(w, '儲存並啟用範本');
    await Promise.all([go.trigger('click'), go.trigger('click')]);
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
    await w.setProps({ studentId: 2, branchId: 4 }); await flushPromises();
    release(); await flushPromises();
    expect(w.text()).not.toContain('第一期');
    expect(button(w, '套用')).toBeUndefined();
    expect(w.emitted('saving').at(-1)).toEqual([false]);
  });

  it.each(['408', 'offline', 'body stalled', 'session stalled'])('rechecks the library even on cancel after a template receipt is uncertain (%s)', async (failure) => {
    const w = await openEmptyLibrary();
    await prepareFirstBook(w);
    let signal;
    const stuck = new Promise(() => {});
    routes['POST /api/v1/curriculum-templates/outline'] = (_, init) => {
      signal = init.signal;
      if (failure === '408') return json({ message: 'timeout' }, 408);
      if (failure === 'offline') throw new Error('offline');
      return failure === 'body stalled' ? { ok: true, status: 201, json: () => stuck } : stuck;
    };
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    try {
      await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
      if (failure.endsWith('stalled')) {
        await vi.advanceTimersByTimeAsync(30_000); await flushPromises();
        expect(signal?.aborted).toBe(true);
      }
      expect(w.emitted('saving').at(-1)).toEqual([false]);
      expect(button(w, '儲存並啟用範本')).toBeUndefined();
      expect(w.text()).toContain('重新載入範本');
      routes['GET /api/v1/curriculum-templates'] = () => json({
        can_create_with_units: true, data: [{ id: 58, title: '已存下的教材', units_count: 11 }],
      });
      await button(w, '取消').trigger('click'); await flushPromises();
      expect(w.text()).toContain('已存下的教材');
      expect(button(w, '建立教材範本')).toBeUndefined();
      expect(calls.filter(c => c.method !== 'GET')).toHaveLength(1);
    } finally { vi.useRealTimers(); }
  });

  it('requires a complete same-campus receipt and reloads the list before a retry after an ambiguous response', async () => {
    const w = await openEmptyLibrary();
    routes['POST /api/v1/curriculum-templates/outline'] = (url, init) => json({ data: { ...JSON.parse(init.body), id: 66, campus_id: 9 } });
    await prepareFirstBook(w);
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    expect(button(w, '套用')).toBeUndefined();
    expect(w.text()).toContain('重新載入範本');
    expect(button(w, '儲存並啟用範本')).toBeUndefined();
    await button(w, '重新載入範本').trigger('click'); await flushPromises();
    expect(button(w, '建立教材範本')).toBeDefined();
    expect(calls.filter(c => c.method !== 'GET')).toHaveLength(1);
  });

  it.each([
    { id: 18, title: 'broken' }, { id: 19, campus_id: 4, title: 'foreign', units_count: 9 },
    { id: 22, status: 'archived', title: 'inactive', units_count: 2 },
  ])('does not mistake an incomplete or stale library for an empty one', async row => {
    const w = await openEmptyLibrary({ canManageTemplates: true }, true, [row]);
    expect(w.text()).toContain('範本資料不完整');
    expect(w.text()).not.toContain(row.title);
    expect(button(w, '建立教材範本')).toBeUndefined();
    expect(button(w, '套用')).toBeUndefined();
  });

  it('keeps missing grade explicit, accepts a manual template and retains edits on validation errors', async () => {
    const w = await openEmptyLibrary({ canManageTemplates: true, studentGrade: '' });
    await button(w, '建立教材範本').trigger('click'); await flushPromises();
    const grade = w.get('.ctp-editor select');
    expect(grade.element.value).toBe('');
    await button(w, '儲存並啟用範本').trigger('click');
    expect(w.text()).toContain('請選擇科目與年級');
    await grade.setValue('J1');
    await w.get('.ctp-editor input').setValue('本校進度');
    await button(w, '加單元').trigger('click');
    await w.get('input[aria-label="單元 1 名稱"]').setValue('計算');
    routes['POST /api/v1/curriculum-templates/outline'] = () => json({ message: '請確認教材內容' }, 422);
    await button(w, '儲存並啟用範本').trigger('click'); await flushPromises();
    expect(w.text()).toContain('請確認教材內容');
    expect(w.get('input[aria-label="單元 1 名稱"]').element.value).toBe('計算');
    expect(button(w, '儲存並啟用範本')).toBeDefined();
    await w.setProps({ canManageTemplates: false });
    expect(w.find('.ctp-editor').exists()).toBe(false);
    expect(calls.filter(c => c.method === 'POST')).toHaveLength(1);
  });

  it('empty state -> apply a template filtered by subject and grade -> chart appears', async () => {
    plans = [];
    const w = mountGantt(); await flushPromises();
    expect(w.text()).toContain('這門課還沒有學習計畫');
    await button(w, '套用教材範本').trigger('click'); await flushPromises();
    expect(calls.find((c) => c.url.includes('/curriculum-templates')).url).toMatch(/campus_id=3.*status=active.*subject=Math.*grade=J1/);
    expect(w.text()).toContain('七上數學（12 個單元）');
    plans = [PLAN];
    await button(w, '套用').trigger('click'); await flushPromises();
    const post = calls.find((c) => c.method === 'POST');
    expect(post.url).toBe('/api/v1/students/1/learning-plans');
    expect(post.body).toEqual({ student_class_id: 7, template_id: 9, plan_start: '2026-11-13' });
    expect(w.findAll('[data-testid="gantt-bar"]')).toHaveLength(4);
    expect(w.text()).not.toContain('這門課還沒有學習計畫');
  });

  it('shows done, behind, in-progress and upcoming as text + icon, marks manual units, today and the next exam', async () => {
    const w = mountGantt(); await flushPromises();
    expect(w.findAll('[data-testid="gantt-bar"]').map((b) => b.attributes('data-state'))).toEqual(['done', 'behind', 'in_progress', 'upcoming']);
    const rows = w.findAll('[data-testid="gantt-row"]').map((r) => r.text());
    expect(rows[0]).toContain('已完成'); expect(rows[1]).toContain('落後'); expect(rows[2]).toContain('手動');
    expect(w.text()).toContain('第 2 單元 分數：10/15–11/05，落後');
    expect(w.get('[data-testid="plan-summary"]').text()).toContain('完成 25%');
    expect(w.get('[data-testid="plan-summary"]').text()).toContain('落後 1 個單元');
    expect(w.get('[data-testid="plan-summary"]').text()).toContain('距離第二次段考還有 18 天');
    expect(w.find('[data-testid="today-line"]').exists()).toBe(true);
    expect(w.findAll('[data-testid="exam-marker"]')).toHaveLength(1);
    expect(w.findAll('[data-testid="unit-item"]')).toHaveLength(4);
  });

  it('says which lesson finished a unit only when it was ticked from a lesson evaluation', async () => {
    plans = [{ ...PLAN, units: PLAN.units.map((u) => (u.id === 1 ? { ...u, completed_on: '2026-11-09', completed_session_id: 31 } : u.id === 2 ? { ...u, completed_at: '2026-11-10 08:00:00', completed_on: '2026-11-10' } : u)) }];
    const w = mountGantt(); await flushPromises();
    const items = w.findAll('[data-testid="unit-item"]').map((i) => i.text());
    expect(items[0]).toContain('於 11/09 的課完成');
    expect(items[1]).not.toContain('的課完成');
  });

  it('draws overlapping manual and automatic units on their own rows', async () => {
    plans = [{ ...PLAN, units: [unit(1, 'A', '2026-11-01', '2026-11-20'), unit(2, 'B', '2026-11-05', '2026-11-25', { dates_manual: true })] }];
    const w = mountGantt(); await flushPromises();
    expect(w.findAll('[data-testid="gantt-row"]')).toHaveLength(2);
    expect(w.findAll('[data-testid="gantt-bar"]')).toHaveLength(2);
  });

  it('ticks a unit done and reloads the plan', async () => {
    const w = mountGantt(); await flushPromises();
    await w.findAll('[data-testid="unit-item"] input[type="checkbox"]')[1].setValue(true); await flushPromises();
    const patch = calls.find((c) => c.method === 'PATCH');
    expect(patch.url).toBe('/api/v1/learning-plans/5/units/2');
    expect(patch.body).toEqual({ completed: true });
    expect(calls.filter((c) => c.method === 'GET' && c.url.includes('/learning-plans')).length).toBe(2);
    expect(w.emitted('changed')).toHaveLength(1); // the profile overview re-reads its taught units (#6094)
  });

  it('hides write controls after the first 403 and stays readable', async () => {
    routes['PATCH '] = () => json({ message: 'Forbidden' }, 403);
    const w = mountGantt(); await flushPromises();
    await w.findAll('[data-testid="unit-item"] input[type="checkbox"]')[1].setValue(true); await flushPromises();
    expect(w.text()).toContain('你不是這門課的授課老師');
    expect(w.findAll('input[type="checkbox"]')).toHaveLength(0);
    expect(w.emitted('changed')).toBeUndefined();
    expect(button(w, '調整計畫期間')).toBeUndefined();
    expect(w.findAll('[data-testid="gantt-bar"]')).toHaveLength(4);
  });

  it('shows the server 422 message as is when changing the plan range', async () => {
    const msg = '有 1 個手動排好日期的單元會落在新的計畫期間外，請先調整這些單元的日期';
    routes['PATCH '] = () => json({ message: msg }, 422);
    const w = mountGantt(); await flushPromises();
    await button(w, '調整計畫期間').trigger('click');
    await w.findAll('input[type="date"]')[1].setValue('2026-11-01');
    // DialogContent is stubbed, so every dialog body is mounted: the range dialog is the last one.
    await w.findAll('button').filter((b) => b.text() === '儲存').at(-1).trigger('click'); await flushPromises();
    expect(w.get('[role="alert"]').text()).toBe(msg);
    expect(calls.find((c) => c.method === 'PATCH').body).toEqual({ plan_start: '2026-10-01', plan_end: '2026-11-01' });
  });

  it('edits unit dates and restores automatic scheduling', async () => {
    const w = mountGantt(); await flushPromises();
    await w.findAll('[data-testid="unit-item"] button').find((b) => b.text() === '調整日期').trigger('click');
    expect(button(w, '恢復自動排程')).toBeUndefined(); // unit 1 is automatic
    await w.findAll('[data-testid="unit-item"]')[2].findAll('button').find((b) => b.text() === '調整日期').trigger('click');
    await button(w, '恢復自動排程').trigger('click'); await flushPromises();
    expect(calls.find((c) => c.method === 'PATCH').body).toEqual({ dates_manual: false });
  });

  it('archives only after confirmation', async () => {
    const w = mountGantt(); await flushPromises();
    await button(w, '封存計畫').trigger('click'); await flushPromises();
    expect(calls.some((c) => c.method === 'PATCH')).toBe(false);
    document.querySelector('[data-testid="confirm-dialog-confirm"]').click(); await flushPromises();
    expect(calls.find((c) => c.method === 'PATCH').body).toEqual({ status: 'archived' });
  });

  it('discards a stale response when the student changes', async () => {
    let release;
    routes['GET /api/v1/students/1/learning-plans'] = () => new Promise((r) => { release = () => r(json({ data: [PLAN] })); });
    const w = mountGantt(); await flushPromises();
    routes['GET /api/v1/students/2/learning-plans'] = () => json({ data: [] });
    await w.setProps({ studentId: 2 }); await flushPromises();
    expect(w.text()).toContain('這門課還沒有學習計畫');
    release(); await flushPromises();
    expect(w.text()).toContain('這門課還沒有學習計畫');
    expect(w.findAll('[data-testid="gantt-bar"]')).toHaveLength(0);
  });

  it.each([
    ['no list', {}], ['not a list', { data: {} }], ['missing units', { data: [{ ...PLAN, units: null }] }],
    ['unverified progress', { data: [{ ...PLAN, percent_done: null }] }],
    ['invalid unit', { data: [{ ...PLAN, units: [null] }] }],
    ['other student', { data: [{ ...PLAN, student_id: 2 }] }],
    ['two open plans for one course', { data: [PLAN, { ...PLAN, id: 6 }] }],
  ])('never offers to create a replacement for a bad read (%s)', async (_, response) => {
    routes['GET /api/v1/students/1/learning-plans'] = () => json(response);
    const w = mountGantt(); await flushPromises();
    expect(w.find('[role="alert"]').exists()).toBe(true);
    expect(button(w, '套用教材範本')).toBeUndefined();
    expect(w.text()).not.toContain('這位學生目前沒有');
    delete routes['GET /api/v1/students/1/learning-plans'];
    await button(w, '重新載入').trigger('click'); await flushPromises();
    expect(w.findAll('[data-testid="gantt-bar"]')).toHaveLength(4);
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it.each([{}, { data: [], total: 1 }, { data: [{ ...COURSE, student_id: 2 }] }])('distinguishes incomplete courses from an empty student (%j)', async response => {
    routes['GET /api/v1/student-classes'] = () => json(response);
    plans = [];
    const w = mountGantt(); await flushPromises();
    expect(w.find('[role="alert"]').exists()).toBe(true);
    expect(w.text()).not.toContain('目前沒有進行中的課程');
    expect(button(w, '套用教材範本')).toBeUndefined();
  });

  it('keeps a genuinely empty course list separate from a failed read', async () => {
    routes['GET /api/v1/student-classes'] = () => json({ data: [], total: 0 });
    plans = [];
    const w = mountGantt(); await flushPromises();
    expect(w.text()).toContain('目前沒有進行中的課程');
    expect(w.find('[role="alert"]').exists()).toBe(false);
  });

  it('does not restore a late plan after the student is cleared', async () => {
    let release;
    routes['GET /api/v1/students/1/learning-plans'] = () => new Promise(resolve => { release = resolve; });
    const w = mountGantt(); await flushPromises();
    await w.setProps({ studentId: null }); release(json({ data: [PLAN] })); await flushPromises();
    expect(w.text()).not.toContain(PLAN.title);
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
    expect(calls).toHaveLength(2);
  });

  it.each([['調整日期', { studentId: 2 }], ['調整計畫期間', { branchId: 4 }]])('discards the old %s draft when the context changes', async (label, change) => {
    const w = mountGantt(); await flushPromises();
    await button(w, label).trigger('click');
    expect(w.findAll('input[type="date"]')).toHaveLength(2);
    plans = [];
    await w.setProps(change); await flushPromises();
    expect(w.findAll('input[type="date"]')).toHaveLength(0);
    expect(w.text()).not.toContain(PLAN.title);
    expect(button(w, '套用教材範本')).toBeDefined();
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it('closes a pending archive confirmation on a student switch', async () => {
    const w = mountGantt({}, false); await flushPromises();
    await button(w, '封存計畫').trigger('click'); await flushPromises();
    const confirm = document.querySelector('[data-testid="confirm-dialog-confirm"]');
    expect(confirm).not.toBeNull();
    await w.setProps({ studentId: 2 }); await flushPromises();
    expect(w.getComponent({ name: 'ConfirmDialog' }).props('open')).toBe(false);
    confirm.click(); await flushPromises();
    await vi.waitFor(() => expect(document.querySelector('[data-testid="confirm-dialog-confirm"]')).toBeNull());
    expect(calls.every(c => c.method === 'GET')).toBe(true);
  });

  it('never starts the fallback template lookup for a previous student', async () => {
    let release;
    plans = [];
    routes['GET /api/v1/curriculum-templates'] = () => new Promise(resolve => { release = resolve; });
    const w = mountGantt(); await flushPromises();
    await button(w, '套用教材範本').trigger('click');
    await w.setProps({ studentId: 2, branchId: 4 });
    release(json({ data: [] })); await flushPromises();
    expect(calls.filter(c => c.url.includes('curriculum-templates'))).toHaveLength(1);
    expect(w.find('input[type="date"]').exists()).toBe(false);
  });

  it('requires an explicit selection when only unrelated templates are available', async () => {
    plans = [];
    routes['GET /api/v1/curriculum-templates'] = url => json({ data: url.includes('subject=') ? [] : [{ id: 8, title: '高三英文', units_count: 4 }] });
    const w = mountGantt(); await flushPromises();
    await button(w, '套用教材範本').trigger('click'); await flushPromises();
    expect(w.get('select').element.value).toBe('');
    expect(button(w, '套用').element.disabled).toBe(true);
    expect(calls.every(c => c.method === 'GET')).toBe(true);
    await w.get('select').setValue('8');
    expect(button(w, '套用').element.disabled).toBe(false);
  });

  it.each([403, 200])('ignores a late %i after switching A to B and back to A', async status => {
    let release;
    routes['PATCH '] = () => new Promise(resolve => { release = resolve; });
    const w = mountGantt(); await flushPromises();
    await w.findAll('input[type="checkbox"]')[1].setValue(true);
    await w.setProps({ studentId: 2 }); await flushPromises();
    await w.setProps({ studentId: 1 }); await flushPromises();
    expect(button(w, '調整日期').element.disabled).toBe(false);
    await button(w, '調整日期').trigger('click');
    release(json({ data: PLAN }, status)); await flushPromises();
    expect(w.findAll('input[type="date"]')).toHaveLength(2);
    expect(w.findAll('input[type="checkbox"]')).toHaveLength(4);
    expect(w.emitted('changed')).toBeUndefined();
    expect(w.find('[role="alert"]').exists()).toBe(false);
    expect(calls.filter(c => c.method === 'GET')).toHaveLength(6);
  });

  it.each([
    ['network', () => Promise.reject(new Error('offline'))], ['server', () => json({}, 503)],
    ['missing receipt', () => json({})], ['wrong plan', () => json({ data: { ...PLAN, id: 23 } })],
  ])('checks a possibly committed write exactly once (%s) without reverting a confirmed checkbox', async (_, reply) => {
    routes['PATCH '] = () => {
      plans = [{ ...PLAN, percent_done: 50, units_behind: 0, units: PLAN.units.map(u => u.id === 2 ? { ...u, completed_at: '2026-11-13' } : u) }];
      return reply();
    };
    const w = mountGantt(); await flushPromises();
    await w.findAll('input[type="checkbox"]')[1].setValue(true); await flushPromises();
    expect(calls.filter(c => c.method === 'PATCH')).toHaveLength(1);
    expect(calls.filter(c => c.method === 'GET' && c.url.endsWith('/learning-plans'))).toHaveLength(2);
    expect(w.findAll('input[type="checkbox"]')[1].element.checked).toBe(true);
    expect(w.get('[data-testid="plan-summary"]').text()).toContain('完成 50%');
    expect(w.text()).toContain('確認');
  });

  it('never exposes outdated controls if the read after a save fails', async () => {
    const w = mountGantt(); await flushPromises();
    routes['GET /api/v1/students/1/learning-plans'] = () => json({}, 500);
    await w.findAll('input[type="checkbox"]')[1].setValue(true); await flushPromises();
    expect(button(w, '重新載入')).toBeDefined();
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
    expect(button(w, '調整日期')).toBeUndefined();
    delete routes['GET /api/v1/students/1/learning-plans'];
    await button(w, '重新載入').trigger('click'); await flushPromises();
    expect(calls.filter(c => c.method === 'PATCH')).toHaveLength(1);
    expect(w.findAll('input[type="checkbox"]')).toHaveLength(4);
  });

  it('shows the read-back mismatch at the exact unit instead of leaving it checked', async () => {
    const w = mountGantt(); await flushPromises();
    const row = w.findAll('[data-testid="unit-item"]')[1];
    await row.get('input[type="checkbox"]').setValue(true); await flushPromises();
    expect(row.get('input[type="checkbox"]').element.checked).toBe(false);
    expect(row.get('[role="alert"]').text()).toContain('不同');
    expect(w.findAll('[role="alert"]')).toHaveLength(1);
    expect(calls.filter(c => c.method === 'PATCH')).toHaveLength(1);
  });

  it('does not lead the teacher to the wrong unit when the count and dates disagree', async () => {
    plans = [{ ...PLAN, units_behind: 2 }];
    const w = mountGantt(); await flushPromises();
    expect(w.get('[data-testid="plan-summary"]').find('button').exists()).toBe(false);
    expect(w.get('[data-testid="plan-summary"]').text()).toContain('落後進度待核對');
    expect(w.findAll('[data-testid="unit-item"]')).toHaveLength(4);
  });

  it('keeps a malformed template read distinct from a verified empty template list', async () => {
    plans = [];
    routes['GET /api/v1/curriculum-templates'] = () => json({});
    const w = mountGantt(); await flushPromises();
    await button(w, '套用教材範本').trigger('click'); await flushPromises();
    expect(w.text()).toContain('範本資料不完整');
    expect(w.text()).not.toContain('目前沒有可套用的教材範本');
    expect(button(w, '套用')).toBeUndefined();
    expect(button(w, '建立教材範本')).toBeUndefined();
    expect(calls.filter(c => c.url.includes('curriculum-templates'))).toHaveLength(1);
  });

  it('accepts a class in a shared classroom but rejects a plan for a different school', async () => {
    routes['GET /api/v1/student-classes'] = () => json({ data: [{ ...COURSE, branch_id: 4, student_id: 1 }] });
    plans = [{ ...PLAN, campus_id: 3, student_id: 1 }];
    const w = mountGantt(); await flushPromises();
    expect(w.findAll('[data-testid="unit-item"]')).toHaveLength(4);
    await w.setProps({ branchId: 4 }); await flushPromises();
    expect(w.find('[role="alert"]').exists()).toBe(true);
    expect(w.text()).not.toContain(PLAN.title);
    expect(button(w, '套用教材範本')).toBeUndefined();
  });

  it('sends one request for overlapping clicks and leaves a later server rejection readable', async () => {
    let settle;
    routes['PATCH '] = () => new Promise(resolve => { settle = resolve; });
    const w = mountGantt(); await flushPromises();
    const row = w.findAll('[data-testid="unit-item"]')[1];
    const input = row.get('input[type="checkbox"]');
    input.element.checked = true;
    input.element.dispatchEvent(new Event('change'));
    input.element.dispatchEvent(new Event('change'));
    await flushPromises();
    expect(calls.filter(c => c.method === 'PATCH')).toHaveLength(1);
    settle(json({ message: '這份計畫已封存' }, 422)); await flushPromises();
    expect(input.element.checked).toBe(false);
    expect(row.get('[role="alert"]').text()).toBe('這份計畫已封存');
    expect(calls.filter(c => c.method === 'GET')).toHaveLength(2);
  });

  it.each([true, false])('holds the confirmed value while verifying a requested change to %s', async checked => {
    let finish;
    routes['PATCH '] = () => new Promise(resolve => { finish = resolve; });
    const w = mountGantt(); await flushPromises();
    const row = w.findAll('[data-testid="unit-item"]')[checked ? 1 : 0];
    const box = row.get('input[type="checkbox"]');
    await box.setValue(checked); await flushPromises();
    expect(box.element.checked).toBe(!checked);
    expect(row.get('[role="status"]').text()).toContain('核對中');
    expect(w.get('[aria-label="學習計畫"]').attributes('aria-busy')).toBe('true');
    expect(w.findAll('[data-testid="unit-item"] [role="status"]')).toHaveLength(1);
    expect(calls.filter(c => c.method === 'PATCH').map(c => c.body)).toEqual([{ completed: checked }]);
    finish(json({ data: PLAN })); await flushPromises();
    expect(box.element.checked).toBe(!checked);
    expect(row.find('[role="status"]').exists()).toBe(false);
    expect(w.get('[aria-label="學習計畫"]').attributes('aria-busy')).toBeUndefined();
    expect(row.get('[role="alert"]').text()).toContain('不同');
  });

  it('stops a stalled read and offers the existing retry without treating it as empty', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    try {
      let signal;
      routes['GET /api/v1/students/1/learning-plans'] = (_, init) => {
        signal = init.signal;
        return new Promise(() => {});
      };
      const w = mountGantt(); await flushPromises();
      await vi.advanceTimersByTimeAsync(15_000); await flushPromises();
      expect(w.get('[role="alert"]').text()).toContain('逾時');
      expect(signal.aborted).toBe(true);
      expect(button(w, '套用教材範本')).toBeUndefined();
      delete routes['GET /api/v1/students/1/learning-plans'];
      await button(w, '重新載入').trigger('click'); await flushPromises();
      expect(w.findAll('input[type="checkbox"]')).toHaveLength(4);
      expect(w.find('[role="alert"]').exists()).toBe(false);
    } finally { vi.useRealTimers(); }
  });

  it('verifies a timed out receipt by reading once even when the response body is stuck', async () => {
    const w = mountGantt(); await flushPromises();
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    try {
      let release;
      routes['PATCH '] = () => ({
        ok: true, status: 200, json: () => new Promise(resolve => { release = resolve; }),
      });
      await w.findAll('input[type="checkbox"]')[1].setValue(true); await flushPromises();
      await vi.advanceTimersByTimeAsync(29_999);
      expect(w.emitted('saving')).toEqual([[true]]);
      await vi.advanceTimersByTimeAsync(1); await flushPromises();
      expect(w.emitted('saving')).toEqual([[true], [false]]);
      expect(w.get('[role="alert"]').text()).toContain('未能確認');
      expect(w.findAll('input[type="checkbox"]')[1].element.checked).toBe(false);
      release({ data: PLAN }); await flushPromises();
      expect(w.get('[role="alert"]').text()).toContain('未能確認');
      expect(calls.filter(c => c.method === 'PATCH')).toHaveLength(1);
      expect(calls.filter(c => c.method === 'GET' && c.url.endsWith('/learning-plans'))).toHaveLength(2);
    } finally { vi.useRealTimers(); }
  });

  it('shows latest subject exam score, delta, and needs_check badge when present and hides it when absent (#6225)', async () => {
    plans = [{
      ...PLAN,
      latest_exam_score: { round_title: '第二次段考', exam_date: '2026-11-10', score: 68, max_score: 100, is_absent: false, needs_check: true, delta: -12 },
    }];
    const w = mountGantt(); await flushPromises();
    expect(w.get('[data-testid="latest-exam-score"]').text()).toBe('最近段考：第二次段考 68 分（較上次 -12）・待核對');

    plans = [{
      ...PLAN,
      latest_exam_score: { round_title: '第三次段考', exam_date: '2026-11-12', score: null, max_score: 100, is_absent: true, needs_check: false, delta: null },
    }];
    await w.setProps({ studentId: 2 }); await flushPromises();
    expect(w.get('[data-testid="latest-exam-score"]').text()).toBe('最近段考：第三次段考 缺考');

    plans = [{ ...PLAN, latest_exam_score: null }];
    await w.setProps({ studentId: 3 }); await flushPromises();
    expect(w.find('[data-testid="latest-exam-score"]').exists()).toBe(false);
  });

  it('shows exam-countdown review date, shortfall badge, and recalculates by schedule (#6469)', async () => {
    const sessionPlan = {
      ...PLAN,
      schedule_summary: {
        mode: 'sessions',
        total_shortfall_sessions: 2,
        segments: [
          {
            exam_sequence: 2,
            exam_label: '第二次段考',
            exam_date: '2026-12-01',
            review_reserved: true,
            review_date: '2026-11-28',
            shortfall_sessions: 2,
            overflow_units: ['代數', '方程式'],
          },
        ],
      },
    };
    plans = [sessionPlan];
    routes['POST /api/v1/learning-plans/5/recalculate'] = () => json({ data: sessionPlan });
    const w = mountGantt(); await flushPromises();

    expect(w.get('[data-testid="plan-review-date"]').text()).toBe('第二次段考考前複習 11/28');
    expect(w.get('[data-testid="plan-shortfall"]').text()).toBe('缺 2 堂（代數、方程式）');
    const btn = w.get('[data-testid="recalculate-plan-btn"]');
    expect(btn.text()).toBe('依課表重算');

    await btn.trigger('click'); await flushPromises();
    expect(calls.filter((c) => c.method === 'POST')).toEqual([
      { method: 'POST', url: '/api/v1/learning-plans/5/recalculate', body: {} },
    ]);
    expect(calls.filter((c) => c.method === 'GET' && c.url.endsWith('/learning-plans'))).toHaveLength(2);

    document.body.appendChild(w.element);
    const axeRes = await axe.run(w.element, { rules: { 'color-contrast': { enabled: false } } });
    expect(axeRes.violations).toEqual([]);
    w.element.remove();

    plans = [{ ...PLAN, schedule_summary: { mode: 'calendar', total_shortfall_sessions: 0, segments: [] } }];
    await w.setProps({ studentId: 2 }); await flushPromises();
    expect(w.find('[data-testid="plan-review-date"]').exists()).toBe(false);
    expect(w.find('[data-testid="plan-shortfall"]').exists()).toBe(false);
    expect(w.find('[data-testid="recalculate-plan-btn"]').exists()).toBe(false);

    plans = [sessionPlan];
    routes['POST /api/v1/learning-plans/5/recalculate'] = () => json({ message: 'Forbidden' }, 403);
    await w.setProps({ studentId: 3 }); await flushPromises();
    await w.get('[data-testid="recalculate-plan-btn"]').trigger('click'); await flushPromises();
    expect(w.find('[data-testid="recalculate-plan-btn"]').exists()).toBe(false);
  });

  it.each([
    ['normal', [], false, 0, '2026-11-28'],
    ['one lesson cancelled', [4], false, 1, null],
    ['both lessons cancelled', [3, 4], true, 2, null],
  ])('marks only the units without a lesson as estimates: %s (#6469)', async (_name, ids, fallback, shortfall, reviewDate) => {
    const units = PLAN.units.map((x) => ({ ...x, dates_manual: false }));
    plans = [{ ...PLAN, units, schedule_summary: { mode: 'sessions', total_shortfall_sessions: shortfall, segments: [{
      exam_label: '第二次段考', review_reserved: !!reviewDate, review_date: reviewDate, shortfall_sessions: shortfall,
      used_calendar_fallback: fallback, overflow_unit_ids: ids, overflow_units: units.filter((x) => ids.includes(x.id)).map((x) => x.title),
    }] } }];
    const w = mountGantt(); await flushPromises();
    const bars = w.findAll('[data-testid="gantt-bar"]');
    const rows = w.findAll('[data-testid="gantt-row"]');
    const items = w.findAll('[data-testid="unit-item"]');
    units.forEach((x, i) => {
      const estimated = ids.includes(x.id);
      expect(bars[i].attributes('data-state') === 'unplaced').toBe(estimated);
      for (const el of [rows[i], items[i]]) {
        expect(el.text().includes('未排到堂')).toBe(estimated);
        expect(el.text().includes('暫估日期')).toBe(estimated);
      }
    });
    expect(w.find('[data-testid="plan-review-date"]').exists()).toBe(!!reviewDate);
    expect(w.find('[data-testid="plan-shortfall"]').exists()).toBe(shortfall > 0);
  });

  it('has no axe violations (colour contrast is checked in the browser)', async () => {
    const w = mountGantt(); await flushPromises();
    document.body.appendChild(w.element);
    const res = await axe.run(w.element, { rules: { 'color-contrast': { enabled: false } } });
    expect(res.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.html.slice(0, 80)).join(' | ')}`)).toEqual([]);
    w.element.remove();
  });
});
