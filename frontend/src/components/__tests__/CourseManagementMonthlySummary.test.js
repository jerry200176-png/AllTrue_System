import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { shallowMount, flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import CourseManagement from '../../pages/CourseManagement.vue';

const fixture = vi.hoisted(() => ({ courses: [], courseManager: false }));
vi.mock('../../lib/perfFlags.js', async (importOriginal) => {
  const { default: flags } = await importOriginal();
  return { default: { ...flags, get COURSE_MANAGER_V1() { return fixture.courseManager; } } };
});

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'test-token' } } })) } } }));
vi.mock('../../lib/subjectsApi', () => ({ fetchSubjectOptions: vi.fn(async () => []) }));
vi.mock('../../lib/authedFetch', () => ({ getAccessToken: vi.fn(async () => 'test-token'), authedFetch: vi.fn(async (url) => ({ ok: true, json: async () => ({ data: String(url).startsWith('/api/v1/student-classes?') ? fixture.courses : [] }) })) }));

const row = (id, status, date = '2026-09-01') => ({ id, student_class_id: 700001, session_date: date, start_time: '10:00', end_time: '11:00', status });
const response = (n, last, total, data) => ({ ok: true, status: 200, json: async () => ({ materialized: { data, current_page: n, last_page: last, total } }) });
let wrapper;
let fetcher;
beforeEach(() => {
  fixture.courses = [];
  fixture.courseManager = false;
  fetcher = vi.fn(async () => ({ ok: false, status: 503, json: async () => ({}) }));
  vi.stubGlobal('fetch', fetcher);
});
afterEach(() => { wrapper?.unmount(); vi.unstubAllGlobals(); });
async function openMonthly() {
  wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' }, global: { stubs: { SectionCard: false, CollapsibleGroup: false, StatusBadge: false } } });
  await flushPromises();
  const state = wrapper.vm.$.setupState;
  state.courses = [{ id: 700001, student_id: 700001, student_name: '測試學生', status: 'active', subject: 'math', ScheduleMode: 'date', payment_type: 'monthly', SessionCount: 4, sessions_purchased: 4, sessions_used: 2, remaining_sessions: 0 }];
  state.expandedStudentGroups = new Set(['sid:700001']);
  state.expandedDates = new Set([700001]);
  await nextTick();
  return state;
}
describe('monthly attendance on the real course page', () => {
  it('shows loading until both pages succeed and then counts actual attendance', async () => {
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    fetcher.mockImplementation(async (url) => {
      if (!String(url).startsWith('/api/v1/class-sessions?')) return { ok: false, status: 404, json: async () => ({}) };
      const n = Number(new URL(url, 'http://test.invalid').searchParams.get('page'));
      return n === 1 ? pending : response(2, 2, 4, [row(3, 'scheduled'), row(4, 'scheduled')]);
    });
    await openMonthly();
    expect(wrapper.find('.dates-panel-title').text()).toContain('出席載入中');
    finish(response(1, 2, 4, [row(1, 'attended'), row(2, 'attended')]));
    await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 2 堂）');
  });
  it('refreshes after local session rows change and labels a failed refresh as stale', async () => {
    let calls = 0;
    fetcher.mockImplementation(async (url) => {
      if (!String(url).startsWith('/api/v1/class-sessions?')) return { ok: false, status: 404, json: async () => ({}) };
      calls++;
      if (calls === 1) return response(1, 1, 2, [row(1, 'attended'), row(2, 'attended')]);
      if (calls === 2) return response(1, 1, 3, [row(1, 'attended'), row(2, 'attended'), row(3, 'completed')]);
      return { ok: false, status: 503 };
    });
    const state = await openMonthly(); await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 2 堂）');
    state.updateLocalSessionRow(700001, { id: 3, date: '2026-09-03', startTime: '10:00', endTime: '11:00', status: 'completed' }); await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 3 堂）');
    state.updateLocalSessionRow(700001, { id: 3, date: '2026-09-03', startTime: '10:00', endTime: '11:00', status: 'cancelled' }); await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toContain('更新失敗（上次已上 3 堂）');
  });
  it('loads a real historical card and refreshes when the user expands its dates', async () => {
    fixture.courses = [{ id: 700001, student_id: 700001, student_name: '測試學生', status: 'inactive', history_reason: 'completed', subject: 'math', ScheduleMode: 'date', payment_type: 'monthly', SessionCount: 4, sessions_purchased: 4, remaining_sessions: 0 }];
    const scopedCalls = [];
    fetcher.mockImplementation(async (url) => {
      const u = new URL(String(url), 'http://test.invalid');
      if (u.pathname === '/api/v1/class-sessions') {
        scopedCalls.push({ page: u.searchParams.get('page'), start: u.searchParams.get('start') });
        const rows = u.searchParams.has('start') ? [row(1, 'attended'), row(2, 'attended')] : [row(1, 'attended'), row(2, 'attended'), row(3, 'completed')];
        return response(1, 1, rows.length, rows);
      }
      return { ok: true, status: 200, json: async () => ({}) };
    });
    wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' }, global: { stubs: { SectionCard: false, CollapsibleGroup: false, StatusBadge: false } } });
    await flushPromises();
    await wrapper.get('.history-section__toggle').trigger('click');
    await wrapper.get('.history-course-card .btn-toggle').trigger('click');
    await flushPromises();
    expect(wrapper.get('.history-course-card .dates-panel-title').text()).toBe('上課日期（已上 3 堂）');
    expect(scopedCalls.some(call => !!call.start)).toBe(true);
    expect(scopedCalls.some(call => !call.start && call.page === '1')).toBe(true);
    expect(scopedCalls.filter(call => !call.start && call.page === '1').length).toBeLessThanOrEqual(2);
  });
  it('keeps the newest response when an older course refresh finishes late', async () => {
    let finishFirst, calls = 0;
    const first = new Promise(resolve => { finishFirst = resolve; });
    fetcher.mockImplementation(async (url) => {
      if (!String(url).startsWith('/api/v1/class-sessions?')) return { ok: false, status: 404, json: async () => ({}) };
      calls++;
      return calls === 1 ? first : response(1, 1, 1, [row(3, 'attended')]);
    });
    const state = await openMonthly();
    state.sessionsByCourse = { 700001: [] }; await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 1 堂）');
    finishFirst(response(1, 1, 2, [row(1, 'attended'), row(2, 'attended')]));
    await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 1 堂）');
  });
  it('uses the same complete read for the monthly cancellation suffix', async () => {
    fetcher.mockImplementation(async (url) => String(url).startsWith('/api/v1/class-sessions?')
      ? response(1, 1, 2, [row(1, 'attended'), row(2, 'cancelled')])
      : { ok: false, status: 404, json: async () => ({}) });
    await openMonthly(); await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 1 堂，1 堂已取消）');
  });
  it('does not show a previous branch response after switching branches', async () => {
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    fetcher.mockImplementation(async (url) => String(url).startsWith('/api/v1/class-sessions?')
      ? pending : { ok: false, status: 404, json: async () => ({}) });
    await openMonthly();
    await wrapper.setProps({ branchId: 8 }); await flushPromises();
    finish(response(1, 1, 1, [row(1, 'attended')])); await flushPromises();
    expect(wrapper.find('.dates-panel-title').exists()).toBe(false);
  });
  it('ignores an older monthly read when the course changes to count mode', async () => {
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    fetcher.mockImplementation(async (url) => String(url).startsWith('/api/v1/class-sessions?')
      ? pending : { ok: false, status: 404, json: async () => ({}) });
    const state = await openMonthly();
    state.courses = [{ ...state.courses[0], ScheduleMode: 'count', payment_type: 'session', remaining_sessions: 2 }];
    await nextTick();
    expect(wrapper.find('.dates-panel-title').text()).toContain('2 / 購買 4 堂');
    finish(response(1, 1, 1, [row(1, 'attended')]));
    await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toContain('2 / 購買 4 堂');
    expect(wrapper.find('.dates-panel-title').text()).not.toContain('已上 1 堂');
  });
  it.each([{ countId: 1, packageId: 2 }, { countId: 2, packageId: 1 }])(
    'keeps count and shared-package summaries on their existing paths (count=$countId, package=$packageId)', async ({ countId, packageId }) => {
    wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' }, global: { stubs: { SectionCard: false, CollapsibleGroup: false, StatusBadge: false } } });
    await flushPromises();
    const state = wrapper.vm.$.setupState;
    const countContract = { id: countId, student_id: 7, student_name: '測試學生', status: 'active', subject: 'math', payment_type: 'session', ScheduleMode: 'count', SessionCount: 8, sessions_purchased: 8, remaining_sessions: 6, sessions_used: 2 };
    const packageContract = { id: packageId, student_id: 7, student_name: '測試學生', teacher_name: `共用方案合約${packageId}`, status: 'inactive', history_reason: 'completed', subject: 'math', payment_type: 'session', PackageID: 9, package_total_sessions: 12, package_remaining_sessions: 8, package_used_sessions: 4 };
    state.courses = [countContract, packageContract];
    state.expandedStudentGroups = new Set(['sid:7']);
    state.expandedDates = new Set([countContract.id, packageContract.id]); await flushPromises();
    await wrapper.get('.history-section__toggle').trigger('click');
    const countDetails = wrapper.findAll('.dates-row').find(node => node.element.previousElementSibling
      ?.querySelector(`[data-course-id="${countContract.id}"]`));
    const packageCard = wrapper.findAll('.history-course-card').find(node => node.text().includes(packageContract.teacher_name));
    expect(countDetails).toBeTruthy();
    expect(packageCard).toBeTruthy();
    expect(countDetails.get('.dates-panel-title').text()).toContain('2 / 購買 8 堂');
    expect(packageCard.get('.dates-panel-title').text()).toBe('上課日期（本科已上 0 堂｜方案共用 12 堂（已用 4 / 剩 8））');
    expect(fetcher.mock.calls.filter(([url]) => String(url).startsWith('/api/v1/class-sessions?'))).toHaveLength(0);
  });
  it('shows unavailable instead of a false zero on read failure and permits retry', async () => {
    await openMonthly();
    await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toContain('出席資料無法載入');
    expect(wrapper.find('.dates-panel-title').text()).not.toContain('已上 0 堂');
    fetcher.mockResolvedValue(response(1, 1, 0, []));
    await wrapper.get('.dates-panel-heading button').trigger('click');
    await flushPromises();
    expect(wrapper.find('.dates-panel-title').text()).toBe('上課日期（已上 0 堂）');
  });
});

const monthlyContract = (extra = {}) => ({
  id: 700001, student_id: 700001, student_name: '測試學生', teacher_name: '測試老師', status: 'active',
  subject: 'math', ScheduleMode: 'date', payment_type: 'monthly', SessionCount: 9, sessions_purchased: 9,
  remaining_sessions: 0, ...extra,
});
const monthReview = {
  calendar_month: '2026-09', completed_sessions: 2, estimated_charge: 0,
  sessions: [1, 2].map(session_id => ({ session_id, date: '2026-09-01' })),
};
const isSummary = url => {
  const u = new URL(String(url), 'http://test.invalid');
  return u.pathname === '/api/v1/class-sessions' && u.searchParams.has('student_class_id') && u.searchParams.has('page');
};
async function mountManager(extra = {}) {
  fixture.courseManager = true;
  fixture.courses = [monthlyContract(extra)];
  wrapper = shallowMount(CourseManagement, {
    attachTo: document.body,
    props: { branchId: 7, userRole: 'director' },
    global: { stubs: { SectionCard: false, CollapsibleGroup: false, StatusBadge: false, CourseManager: false, Button: false, Primitive: false, BlurFade: false } },
  });
  await flushPromises();
}
async function enterManager() {
  await wrapper.get('[data-testid="course-manager-open"]').trigger('click');
  await flushPromises();
}
const listValue = () => wrapper.get('.remaining-value').text();
const panel = () => wrapper.get('[data-testid="course-manager"]');
const summary = () => panel().get('[aria-label="營運狀態"]').text();
const billing = () => panel().findAll('dt').find(dt => dt.text() === '堂次').element.nextElementSibling.textContent;
const retryButton = () => panel().findAll('button').find(btn => btn.text() === '重新載入出席');

describe('monthly attendance with 管理課程 enabled', () => {
  it('loads each page once on open, preserving dates and projections while counting only held sessions', async () => {
    const calls = [];
    fetcher.mockImplementation(async (url) => {
      const u = new URL(String(url), 'http://test.invalid');
      if (!u.searchParams.has('student_class_id')) return response(1, 1, 0, []);
      const page = Number(u.searchParams.get('page') || 1);
      calls.push(page);
      if (page === 2) return response(2, 2, 3, [
        { ...row(2, 'late'), start_time: '14:00', end_time: '15:00' },
        row(3, 'cancelled', '2026-09-08'),
      ]);
      const first = await response(1, 2, 3, [row(1, 'attended')]).json();
      const projected = { by_class: { 700001: [{ date: '2026-09-15', start_time: '08:00', kind: 'projected' }] } };
      return { ok: true, status: 200, json: async () => ({ ...first, projected }) };
    });
    await mountManager();
    expect(calls).toEqual([]);
    await enterManager();
    expect(calls).toEqual([1, 2]);
    expect(summary()).toContain('已上 2 堂，1 堂已取消');
    const state = wrapper.vm.$.setupState;
    expect(state.sessionsByCourse['700001'].map(r => r.id).filter(Boolean)).toEqual([1, 2, 3]);
    expect(state.sessionsByCourse['700001'].some(r => r.date === '2026-09-15' && r.isProjected)).toBe(true);
    expect(state.completedSessionDatesByCourse['700001']).toEqual(['2026-09-01']);
  });
  it('does not put a late date page in the new branch cache', async () => {
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    fetcher.mockImplementation(async (url) => String(url).includes('student_class_id=') ? pending : response(1, 1, 0, []));
    await mountManager();
    await enterManager();
    expect(summary()).toContain('出席載入中');
    fixture.courses = [];
    await wrapper.setProps({ branchId: 8 });
    await flushPromises();
    finish(response(1, 1, 1, [row(21, 'attended')]));
    await flushPromises();
    const state = wrapper.vm.$.setupState;
    expect(state.sessionsByCourse['700001']).toBeUndefined();
    expect(state.completedSessionDatesByCourse['700001']).toBeUndefined();
    expect(wrapper.find('[data-testid="course-manager"]').exists()).toBe(false);
  });
  it('shows the all-month review without per-course requests and keeps the last verified number on failure', async () => {
    await mountManager({ monthly_payment: { session_review: [monthReview] } });
    expect(listValue()).toBe('已上 2 堂');
    expect(fetcher.mock.calls.some(([url]) => isSummary(url))).toBe(false);
    await enterManager();
    expect(summary()).toContain('更新失敗（上次已上 2 堂）');
    expect(retryButton()).toBeTruthy();
    expect(listValue()).not.toBe('已上 2 堂');
  });
  it('keeps unread attendance unknown in both tabs and restores confirmed zero on retry', async () => {
    await mountManager();
    expect(listValue()).toBe('出席待確認');
    await enterManager();
    expect(summary()).toContain('出席資料無法載入');
    expect(panel().text()).not.toContain('已上 0 堂');
    await panel().get('#cm-tab-billing').trigger('click');
    expect(billing()).toContain('出席資料無法載入');
    fetcher.mockResolvedValue(response(1, 1, 0, []));
    await retryButton().trigger('click');
    await flushPromises();
    expect(billing()).toContain('已上 0 堂');
    expect(document.activeElement).toBe(panel().get('[aria-live="polite"][tabindex="-1"]').element);
    expect(retryButton()).toBeUndefined();
    expect(listValue()).toBe('已上 0 堂');
    await panel().get('#cm-tab-overview').trigger('click');
    expect(summary()).toContain('已上 0 堂');
  });
  it('never publishes a partial count and refreshes when course rows change', async () => {
    let finish;
    const pageTwo = new Promise(resolve => { finish = resolve; });
    fetcher.mockImplementation(async (url) => {
      if (!isSummary(url)) return { ok: false, status: 503 };
      return new URL(String(url), 'http://test.invalid').searchParams.get('page') === '1'
        ? response(1, 2, 3, [row(1, 'attended')]) : pageTwo;
    });
    await mountManager();
    await enterManager();
    expect(summary()).toContain('出席載入中');
    expect(listValue()).not.toContain('已上');
    finish({ ok: false, status: 503 });
    await flushPromises();
    expect(summary()).toContain('出席資料無法載入');
    expect(listValue()).not.toContain('已上');
    fetcher.mockImplementation(async (url) => new URL(String(url), 'http://test.invalid').searchParams.get('page') === '1'
      ? response(1, 2, 3, [row(1, 'attended')]) : response(2, 2, 3, [row(2, 'late'), row(3, 'cancelled')]));
    await retryButton().trigger('click');
    await flushPromises();
    expect(summary()).toContain('已上 2 堂');
    expect(listValue()).toBe('已上 2 堂');
    fetcher.mockResolvedValue({ ok: false, status: 503 });
    wrapper.vm.$.setupState.updateLocalSessionRow(700001, { id: 3, date: '2026-09-03', status: 'completed' });
    await flushPromises();
    expect(summary()).toContain('更新失敗（上次已上 2 堂）');
    await panel().get('#cm-tab-billing').trigger('click');
    expect(billing()).toContain('更新失敗（上次已上 2 堂）');
  });
  it('uses the same evidence on closed courses and never leaves a cancelled read loading', async () => {
    fetcher.mockImplementation(async (url) => isSummary(url) ? new Promise(() => {}) : response(1, 1, 0, []));
    await mountManager({ status: 'inactive', history_reason: 'completed', monthly_payment: { session_review: [monthReview] } });
    await wrapper.get('.history-section__toggle').trigger('click');
    const card = () => wrapper.get('.history-course-card');
    expect(card().text()).toContain('已上 2 堂');
    await card().get('.btn-toggle').trigger('click');
    await flushPromises();
    expect(card().get('.dates-panel-title').text()).toContain('更新中');
    await card().get('.btn-toggle').trigger('click');
    await flushPromises();
    expect(card().text()).not.toContain('更新中');
    expect(card().text()).toContain('已上 2 堂');
  });
});
