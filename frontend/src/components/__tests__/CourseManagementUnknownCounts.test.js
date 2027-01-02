import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { shallowMount, flushPromises } from '@vue/test-utils';
import CourseManagement from '../../pages/CourseManagement.vue';
import { updatePackage, getPackageSessionHistory } from '../../lib/coursePackagesApi';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'test-token' } } })) } } }));
vi.mock('../../lib/subjectsApi', () => ({ fetchSubjectOptions: vi.fn(async () => []) }));
vi.mock('../../lib/authedFetch', () => ({ getAccessToken: vi.fn(async () => 'test-token'), authedFetch: vi.fn(async () => ({ ok: true, json: async () => ({ data: [] }) })) }));
vi.mock('../../lib/coursePackagesApi', async (importOriginal) => ({ ...(await importOriginal()), getPackageSessionHistory: vi.fn(),
  updatePackage: vi.fn(async (_, body) => ({ replayed: false, change: { revision: 1, date: '2026-12-26', kind: 'set',
    amount: body.total_sessions - 16, remaining_before: 0, remaining_after: 0, total_before: 16, total_after: body.total_sessions } })) }));

const plan = (counts) => ({
  id: 7001, student_id: 7, student_name: '測試學生', status: 'active', subject: 'math', payment_type: 'session', ScheduleMode: 'count',
  PackageID: 9, sessions_purchased: 16, package_total_sessions: 16, ...counts,
});
let wrapper;
beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 503, json: async () => ({}) })));
  updatePackage.mockClear();
});
afterEach(() => { wrapper?.unmount(); vi.unstubAllGlobals(); });

async function open(course) {
  wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' }, global: { stubs: { SectionCard: false, CollapsibleGroup: false } } });
  await flushPromises();
  const state = wrapper.vm.$.setupState;
  state.courses = [course];
  state.expandedStudentGroups = new Set(['sid:7']);
  await flushPromises();
  return state;
}

describe('single contract used count on the course page', () => {
  it.each([
    ['missing', {}, '上課日期（已上 — / 購買 16 堂）'],
    ['null', { sessions_used: null }, '上課日期（已上 — / 購買 16 堂）'],
    ['a real 0', { sessions_used: 0 }, '上課日期（已上 0 / 購買 16 堂）'],
    ['12', { sessions_used: 12 }, '上課日期（已上 12 / 購買 16 堂）'],
  ])('expanded title when used is %s', async (_name, counts, title) => {
    const state = await open({ ...plan({}), PackageID: null, package_total_sessions: null, remaining_sessions: 4, ...counts });
    state.expandedDates = new Set([7001]);
    await flushPromises();
    expect(wrapper.get('.dates-panel-title').text()).toBe(title);
  });
});

// #6612: a count the server did not send is unknown, never 0.
describe('shared plan counts on the course page', () => {
  it.each([
    ['missing', {}, '—', false],
    ['null', { package_remaining_sessions: null, package_used_sessions: null }, '—', false],
    ['a real 0', { package_remaining_sessions: 0, package_used_sessions: 16 }, '剩 0 堂', true],
    ['overused', { package_remaining_sessions: 0, package_used_sessions: 18 }, '剩 0 堂', true],
  ])('shows remaining that is %s', async (_name, counts, label, low) => {
    await open(plan(counts));
    const cell = wrapper.get('[data-col="remaining"].cell-remaining');
    expect(cell.get('.remaining-value').text()).toBe(label);
    expect(cell.classes('low')).toBe(low);
  });

  it.each([
    ['missing', {}, 17, null, '已用堂數'],
    ['null', { package_used_sessions: null }, 17, null, '已用堂數'],
    ['a real 0', { package_used_sessions: 0 }, 17, 17, ''],
    ['18 of 16', { package_used_sessions: 18 }, 17, null, '18'],
    ['18 of 16, set to 18', { package_used_sessions: 18 }, 18, 18, ''],
  ])('sets the plan total only against a known used count: %s', async (_name, counts, value, sent, error) => {
    const course = plan(counts);
    const state = await open(course);
    getPackageSessionHistory.mockResolvedValue({ package_id: 9, member_id: course.id, student_id: 7, campus_id: 7,
      total_sessions: 16, remaining_sessions: Math.max(0, 16 - (counts.package_used_sessions ?? 0)), used_sessions: counts.package_used_sessions,
      changes: [], revision: 0, editable: true });
    state.openPurchaseModal(course);
    state.purchaseForm.package_op = 'set';
    state.purchaseForm.sessions = value;
    await flushPromises(); // editing the form clears the error on the next tick
    await state.submitPurchaseSessions();
    await flushPromises();
    if (sent == null) expect(updatePackage).not.toHaveBeenCalled();
    else expect(updatePackage).toHaveBeenCalledWith(9, { total_sessions: sent, session_change: expect.objectContaining({
      action: 'set', quantity: value, expected_total: 16, expected_used: counts.package_used_sessions, member_id: course.id, revision: 0,
    }) });
    if (error) expect(state.purchaseError || state.packageHistory.error).toContain(error);
  });
});
