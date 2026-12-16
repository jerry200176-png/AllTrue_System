import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ParentPortal from '../../../pages/ParentPortal.vue';
import { getParentDashboard, parentRequestLeave, parentSwitchStudent } from '../../../api';
import { trackedFetch } from '../../../lib/loadingBar';

vi.mock('../../../api', () => ({
  getParentDashboard: vi.fn(),
  getParentNotificationPreferences: async () => ({}),
  parentSwitchStudent: vi.fn(),
  parentRequestLeave: vi.fn(),
}));
vi.mock('../../../lib/loadingBar', async (original) => ({ ...await original(), trackedFetch: vi.fn() }));
vi.mock('../../../lib/adoptionTelemetry', () => ({ trackParentPortalEvent: vi.fn() }));

const first = { id: 1, name: '甲同學', campus_id: 9, campus_name: '新店' };
const other = { id: 2, name: '乙同學', campus_id: 16, campus_name: '木柵' };
const enrollments = [first, other].map(s => ({ student_id: s.id, campus_id: s.campus_id, campus_name: s.campus_name }));
const offer = { id: 7, session_id: 71, subject: '數學', campus_id: 9, campus_name: '新店',
  session_date: '2026-05-06', start_time: '14:00', end_time: '16:00' };
const dashboard = () => ({
  student: first, students: [first, other], enrollments,
  identity_group_id: 8, cross_campus_access: 'actions', pending_makeups: [offer],
});
const response = data => ({ ok: true, status: 200, json: async () => ({ data }) });
let view;
const load = async (initial = dashboard()) => {
  localStorage.setItem('parent_portal_token', 'example');
  getParentDashboard.mockResolvedValueOnce(initial);
  trackedFetch.mockResolvedValue(response({ case: { id: 7, status: 'parent_choosing' },
    slots: [{ id: 8, date: '2026-05-09', start_time: '18:00', end_time: '20:00' }] }));
  view = mount(ParentPortal, { global: { stubs: { ParentHome: true, SlidingIndicator: { template: '<div><slot /></div>' } } } });
  await flushPromises();
  await view.get('#parent-tab-schedule').trigger('click');
  await vi.waitFor(() => expect(view.find('#parent-panel-schedule').exists()).toBe(true), { timeout: 3000 });
  await flushPromises();
};
const picker = () => view.find('[data-testid="parent-makeup-picker-7"]');
const chooseCampus = async (campus) => {
  await view.get('#parent-campus-scope').setValue(String(campus));
  await flushPromises();
};
afterEach(() => {
  view?.unmount();
  vi.restoreAllMocks();
  vi.resetAllMocks();
  localStorage.removeItem('parent_portal_token');
});

describe('Finding a pending makeup across the parent portal (#6224)', () => {
  it('keeps a route back to all campuses when the scoped dashboard returns a single enrollment', async () => {
    await load();
    expect(picker().exists()).toBe(true);
    getParentDashboard.mockResolvedValueOnce({ ...dashboard(), enrollments: [enrollments[1]], pending_makeups: [] });
    await chooseCampus(16);
    expect(picker().exists()).toBe(false);
    expect(view.get('#parent-campus-scope').element.value).toBe('16');
    getParentDashboard.mockResolvedValueOnce(dashboard());
    await chooseCampus('all');
    expect(picker().exists()).toBe(true);
    expect(getParentDashboard.mock.calls.map(([, args]) => args.campusId)).toEqual([null, '16', null]);
    expect(trackedFetch).toHaveBeenCalledTimes(2);
  });

  it('never requests slot choices in a read-only group', async () => {
    await load({ ...dashboard(), cross_campus_access: 'readonly' });
    expect(picker().exists()).toBe(false);
    expect(trackedFetch).not.toHaveBeenCalled();
  });

  it('updates only the current scope, without duplicate reads or a pick, when the feed recovers', async () => {
    await load({ ...dashboard(), pending_makeups: null });
    expect(trackedFetch).not.toHaveBeenCalled();
    const retry = view.get('[data-testid="retry-makeups"]');
    const { promise, resolve } = Promise.withResolvers();
    getParentDashboard.mockReturnValueOnce(promise);
    await retry.trigger('click');
    expect(retry.element.disabled).toBe(true);
    resolve(dashboard());
    await flushPromises();
    expect(picker().exists()).toBe(true);
    expect(getParentDashboard).toHaveBeenCalledTimes(2);
    expect(trackedFetch).toHaveBeenCalledTimes(1);
  });

  it('never shows the last child’s pending class under a new login after a failed refresh', async () => {
    await load();
    parentSwitchStudent.mockResolvedValueOnce({ token: 'example-b' });
    const warning = vi.spyOn(console, 'warn').mockImplementation(() => {});
    getParentDashboard.mockRejectedValueOnce(new Error('synthetic outage'));
    await view.findAll('button').find(b => b.text() === '乙同學').trigger('click');
    await flushPromises();
    expect(picker().exists()).toBe(false);
    expect(warning).toHaveBeenCalledWith('Dashboard load failed:', expect.objectContaining({ message: 'synthetic outage' }));
    expect(view.text()).not.toContain('甲同學');
    expect(trackedFetch).toHaveBeenCalledTimes(1);
  });

  const lesson = { id: 72, Status: 'scheduled', Subject: '英文', SessionDate: '2036-10-08',
    StartTime: '16:00', EndTime: '17:00', is_past_or_started: false, is_late_leave: false };
  const button = text => view.findAll('button').find(b => b.text() === text);

  it('keeps the original lesson out of reach until the campus change settles', async () => {
    await load({ ...dashboard(), upcoming_sessions: [{ ...lesson }] });
    await button('請假').trigger('click');
    const { promise, resolve } = Promise.withResolvers();
    getParentDashboard.mockReturnValueOnce(promise);
    await chooseCampus(16);
    expect(button('送出請假')).toBeUndefined();
    expect(button('請假')).toBeUndefined();
    expect(picker().exists()).toBe(false);
    resolve({ ...dashboard(), enrollments: [enrollments[1]], pending_makeups: [] });
    await flushPromises();
    expect(parentRequestLeave).not.toHaveBeenCalled();
  });

  it.each(['resolved', 'rejected'])('discards the first child’s late leave result (%s)', async outcome => {
    await load({ ...dashboard(), upcoming_sessions: [{ ...lesson }] });
    const { promise, resolve, reject } = Promise.withResolvers();
    parentRequestLeave.mockReturnValueOnce(promise);
    await button('請假').trigger('click');
    await button('送出請假').trigger('click');
    expect(parentRequestLeave).toHaveBeenCalledExactlyOnceWith('example', lesson.id, { reason: '' });

    parentSwitchStudent.mockResolvedValueOnce({ token: 'example-b' });
    getParentDashboard.mockResolvedValueOnce({ ...dashboard(), student: other,
      upcoming_sessions: [{ ...lesson, id: 73 }], pending_makeups: [] });
    await button('乙同學').trigger('click');
    await flushPromises();
    await view.get('#parent-tab-schedule').trigger('click');
    await button('請假').trigger('click');
    if (outcome === 'resolved') resolve({ message: '甲同學請假成功' });
    else reject(new Error('甲同學請假失敗'));
    await flushPromises();
    expect(view.text()).not.toContain('甲同學請假');
    expect(button('送出請假')?.element.disabled).toBe(false);
    await view.get('#pp-leave-reason-73').setValue('乙同學原因');
    parentRequestLeave.mockResolvedValueOnce({ message: '乙同學請假成功' });
    await button('送出請假').trigger('click');
    await flushPromises();
    expect(parentRequestLeave).toHaveBeenCalledTimes(2);
    expect(parentRequestLeave).toHaveBeenLastCalledWith('example-b', 73, { reason: '乙同學原因' });
    expect(view.text()).toContain('乙同學請假成功');
  });

  it('does not let a child switch interrupt a campus switch', async () => {
    await load();
    const { promise, resolve } = Promise.withResolvers();
    getParentDashboard.mockReturnValueOnce(promise);
    await chooseCampus(16);
    expect(view.findAll('button').find(b => b.text() === '乙同學').element.disabled).toBe(true);
    resolve({ ...dashboard(), enrollments: [enrollments[1]], pending_makeups: [] });
    await flushPromises();
    expect(view.findAll('button').find(b => b.text() === '乙同學').element.disabled).toBe(false);
  });
});
