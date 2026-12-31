import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import CourseManagement from '../../pages/CourseManagement.vue';
import ManualSessionModal from '../course-management/ManualSessionModal.vue';
import { authedFetch, getAccessToken } from '../../lib/authedFetch';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'test-token' } } })) } } }));
vi.mock('../../lib/subjectsApi', () => ({ fetchSubjectOptions: vi.fn(async () => []) }));
vi.mock('../../lib/authedFetch', () => ({ getAccessToken: vi.fn(), authedFetch: vi.fn() }));

const reply = (body, ok = true) => ({ ok, status: ok ? 200 : 409, json: async () => body });
const course = (id) => ({ id, student_id: 7, start_time: '16:00', payment_type: 'session' });
const A = [{ date: '2030-05-01', ids: [101] }];
const B = [{ date: '2030-06-01', ids: [202] }];
const deferred = () => { let resolve; const promise = new Promise((r) => { resolve = r; }); return { promise, resolve }; };
const posts = () => authedFetch.mock.calls.filter(([url]) => url.endsWith('/manual-sessions'));

let wrapper;
let state;
let createReply;
beforeEach(async () => {
  vi.stubGlobal('alert', vi.fn());
  vi.stubGlobal('fetch', vi.fn(async () => reply({}, false)));
  getAccessToken.mockReset().mockResolvedValue('test-token');
  createReply = async () => reply({ created: true });
  authedFetch.mockReset().mockImplementation(async (url) => {
    if (url.endsWith('/manual-sessions/check')) return reply({ can_add: true, gives_up_slots: url.includes('/9001/') ? A : B });
    if (url.endsWith('/manual-sessions')) return createReply();
    return reply({ data: [] });
  });
  wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' } });
  await flushPromises();
  state = wrapper.vm.$.setupState;
  state.openManualSessionModal(course(9001), { date: '2030-01-02' });
  await flushPromises();
  expect(state.manualSessionCheck.gives_up_slots).toEqual(A);
});
afterEach(() => { wrapper.unmount(); vi.unstubAllGlobals(); });

const switchToB = async () => {
  state.closeManualSessionModal();
  state.openManualSessionModal(course(9002), { date: '2030-01-03' });
  await flushPromises();
  expect(state.manualSessionCheck.gives_up_slots).toEqual(B);
};

describe('hand-booked lesson: submit is bound to the preview on screen at the click (#693)', () => {
  it('sends the confirmed preview once and closes its own window', async () => {
    await Promise.all([state.submitManualSession(), state.submitManualSession()]);
    expect(posts()).toHaveLength(1);
    expect(JSON.parse(posts()[0][1].body)).toEqual({ session_date: '2030-01-02', start_time: '16:00', expected_gives_up: A });
    expect(state.showManualSessionModal).toBe(false);
  });

  it('writes nothing when another preview replaced it while the token was loading', async () => {
    const token = deferred();
    getAccessToken.mockReturnValueOnce(token.promise);
    const submit = state.submitManualSession();
    await switchToB();
    token.resolve('test-token');
    await submit;
    expect(posts()).toHaveLength(0);
    expect(alert).toHaveBeenCalledWith(expect.stringContaining('沒有建立'));
    expect(state.showManualSessionModal).toBe(true);
    expect(state.manualSessionCheck.gives_up_slots).toEqual(B);
  });

  it.each([
    ['created', { created: true }, true, '已建立'],
    ['refused', { can_add: false, message: '換課名單已變動' }, false, '換課名單已變動'],
  ])('a late %s reply is reported without touching the newer window', async (_, body, ok, text) => {
    const late = deferred();
    createReply = () => late.promise;
    const submit = state.submitManualSession();
    await flushPromises();
    expect(posts()).toHaveLength(1);
    await switchToB();
    late.resolve(reply(body, ok));
    await submit;
    expect(alert).toHaveBeenCalledWith(expect.stringContaining(text));
    expect(state.showManualSessionModal).toBe(true);
    expect(state.manualSessionCheck.gives_up_slots).toEqual(B);
  });

  it('does not close from the backdrop while the lesson is being created', async () => {
    const modal = mount(ManualSessionModal, { props: { show: true, today: '2030-01-01', submitting: true,
      form: { session_date: '2030-01-02', start_time: '16:00' }, result: { can_add: true } } });
    await modal.get('.modal-overlay').trigger('click');
    expect(modal.emitted('close')).toBeUndefined();
    await modal.setProps({ submitting: false });
    await modal.get('.modal-overlay').trigger('click');
    expect(modal.emitted('close')).toHaveLength(1);
    modal.unmount();
  });
});

describe('寒假加課 hands over an approved date', () => {
  const slot = { date: '2030-01-22', startTime: '14:00', endTime: '15:30' };
  const handOver = async (over = {}, initialCourseIntent = 'quick-add') => {
    wrapper.unmount();
    authedFetch.mockImplementation(async (url) => (url.includes('/check') ? reply({ can_add: true, is_ended: false, conflict_type: 'none' })
      : reply({ data: url.includes('/student-classes') ? [{ ...course(9001), status: 'active', ScheduleMode: 'count', ...over }] : [], last_page: 1 })));
    wrapper = shallowMount(CourseManagement, { props: {
      branchId: 7, userRole: 'director', initialStudentId: 7, initialCourseId: 9001, initialCourseIntent, initialLessonSlot: slot,
    } });
    await flushPromises();
    state = wrapper.vm.$.setupState;
  };

  it('opens 補課, which may move the last planned lesson, on that date, time and length', async () => {
    await handOver();
    expect(state.showQuickAddSessionModal).toBe(true);
    expect(state.showManualSessionModal).toBe(false);
    expect(state.quickAddSessionForm).toMatchObject({ session_date: '2030-01-22', start_time: '14:00', duration_minutes: 90, auto_approve: false });
    const reads = () => authedFetch.mock.calls.filter(([url]) => url.includes('/student-classes?')).length;
    const before = reads();
    state.closeQuickAddSessionModal(); // the list held that student alone
    await flushPromises();
    expect(reads()).toBe(before + 1);
    expect(posts()).toEqual([]);
  });

  it.each([['session', 'count'], ['monthly', 'date']])('opens 排課 when the server says so (%s course)', async (payment_type, ScheduleMode) => {
    await handOver({ payment_type, ScheduleMode }, 'manual-session');
    expect(state.showQuickAddSessionModal).toBe(false);
    expect(state.showManualSessionModal).toBe(true);
    expect(state.manualSessionForm).toEqual({ session_date: '2030-01-22', start_time: '14:00' });
  });
});
