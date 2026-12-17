import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ParentScheduleTab from '../ParentScheduleTab.vue';
import { trackedFetch as read } from '../../../lib/loadingBar';

vi.mock('../../../lib/loadingBar', () => ({ trackedFetch: vi.fn() }));

const makeOffer = (id) => ({
  id, session_id: id + 40, campus_name: '木柵分校', campus_id: 16, subject: '數學',
  session_date: '2026-05-06', start_time: '18:30', end_time: '20:30',
});
const recent = {
  id: 91, SessionDate: '2026-05-06', StartTime: '18:30', EndTime: '20:30',
  Status: 'leave_requested', Subject: '數學', campus_name: '木柵分校',
  LeaveWorkflowId: 51, LeaveWorkflowStatus: 'parent_choosing',
};
const slot = { id: 7, date: '2026-05-08', start_time: '18:30', end_time: '20:30' };
let view;
async function show(props = {}) {
  read.mockImplementation(async (url) => {
    const id = Number(url.split('/').at(-2));
    const data = url.endsWith('/slots')
      ? { case: { id, status: 'parent_choosing' }, slots: [slot] }
      : { case: { id, status: 'confirmed' } };
    return { ok: true, status: 200, json: async () => ({ data }) };
  });
  view = mount(ParentScheduleTab, {
    props: { token: 'example-parent', canRequestLeave: () => false, ...props },
  });
  await flushPromises();
}
afterEach(() => {
  view.unmount();
  read.mockReset();
});

describe('Makeup choices are independent of the upcoming schedule (#6224)', () => {
  it('keeps one pending offer actionable with no recent lessons or course counters', async () => {
    await show({ pendingMakeups: [makeOffer(51)] });
    const card = view.get('[data-testid="pending-makeups"]');
    expect(card.text()).toContain('木柵分校');
    expect(card.text()).toContain('數學');
    expect(card.text()).toContain('5/6');
    expect(card.text()).toContain('18:30');
    expect(view.text()).toContain('近期無安排課程');
    await card.get('[data-testid="makeup-slot-btn-7"]').trigger('click');
    await flushPromises();
    expect(view.emitted('makeup-picked')).toEqual([[{ leaveCaseId: 51, slot }]]);
    expect(read).toHaveBeenCalledTimes(2);
  });

  it('does not create a duplicate picker or fallback to an outdated status when the feed clears', async () => {
    await show({ pendingMakeups: [makeOffer(51)], upcomingSessions: [recent] });
    expect(view.findAll('[data-testid="parent-makeup-picker-51"]')).toHaveLength(1);
    expect(read).toHaveBeenCalledTimes(1);
    await view.setProps({ pendingMakeups: [], leaveSuccess: '補課已預約' });
    expect(view.find('[data-testid="parent-makeup-picker-51"]').exists()).toBe(false);
    await view.setProps({ upcomingSessions: [] });
    expect(view.get('[role="status"]').text()).toContain('補課已預約');
    expect(read).toHaveBeenCalledTimes(1);
  });

  it('shows the pending action on the matching recent row and acknowledges a completed booking once', async () => {
    await show({ pendingMakeups: [makeOffer(51)], upcomingSessions: [recent] });
    expect(view.text()).not.toContain('請假確認中');
    expect(view.text()).toContain('待選補課');
    await view.setProps({
      pendingMakeups: [], leaveSuccess: '已完成補課時段預約。',
      upcomingSessions: [{ ...recent, LeaveWorkflowStatus: 'confirmed' }],
    });
    expect(view.findAll('[role="status"]').filter(x => x.text().includes('已完成補課時段預約。'))).toHaveLength(1);
    expect(view.text()).not.toContain('請假確認中');
    expect(view.find('[data-testid="parent-makeup-picker-51"]').exists()).toBe(false);
  });

  it('loads later offers on demand and clears expanded cases on a change of child', async () => {
    await show({ pendingMakeups: [makeOffer(51), makeOffer(52), makeOffer(53)] });
    expect(read.mock.calls.map(([url]) => url)).toEqual(['/api/v1/parent/leave-cases/51/slots']);
    await view.get('[data-testid="show-makeup-53"]').trigger('click');
    await flushPromises();
    expect(read.mock.calls[1][0]).toBe('/api/v1/parent/leave-cases/53/slots');
    await view.setProps({ token: 'other-parent', pendingMakeups: [makeOffer(54), makeOffer(53)] });
    await flushPromises();
    expect(view.find('[data-testid="parent-makeup-picker-53"]').exists()).toBe(false);
    expect(read).toHaveBeenCalledTimes(3);
  });

  it('uses the original in-schedule case only when talking to an older service', async () => {
    await show({ upcomingSessions: [recent] });
    expect(view.get('[data-testid="makeup-slot-btn-7"]').text()).toContain('5/8');
    expect(read).toHaveBeenCalledTimes(1);
  });

  it.each([[null], [[null]], [[makeOffer(51), makeOffer(51)]],
    [[{ ...makeOffer(51), session_date: 'bad' }]], [[{ ...makeOffer(51), start_time: '99:00' }]]])(
    'offers recovery without fetching stale choices for an unavailable or inconsistent feed', async (value) => {
      await show({ pendingMakeups: value, upcomingSessions: [recent] });
      await view.get('[data-testid="retry-makeups"]').trigger('click');
      expect(view.emitted('refresh-makeups')).toHaveLength(1);
      expect(read).not.toHaveBeenCalled();
    });

  it('does not fetch or offer a slot in a read-only dashboard', async () => {
    await show({ token: '', pendingMakeups: [makeOffer(51)], upcomingSessions: [recent] });
    expect(view.find('[data-testid="pending-makeups"]').exists()).toBe(false);
    expect(read).not.toHaveBeenCalled();
  });
});
