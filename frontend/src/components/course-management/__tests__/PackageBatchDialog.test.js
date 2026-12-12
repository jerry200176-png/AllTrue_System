import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PackageBatchDialog from '../PackageBatchDialog.vue';
import ManualSessionModal from '../ManualSessionModal.vue';
import { bookPackageDates, checkPackageDates, getPackage } from '../../../lib/coursePackagesApi.js';

vi.mock('../../../lib/coursePackagesApi.js', () => ({
  bookPackageDates: vi.fn(), checkPackageDates: vi.fn(), getPackage: vi.fn(),
}));
const digest = 'c'.repeat(64);
const success = (n) => ({ can_book: true, slot_count: n, teacher_ids: { 11: 2, 12: 3 }, preview_digest: digest, end_times: Array(n).fill('18:00'), available_sessions: 8 - n });
const plan = () => ({ id: 22, name: '測試方案', class_type: 'one_on_one', manual_batch_limit: 52, remaining_sessions: 9,
  future_planned_sessions: 1, manual_available_sessions: 8, members: ['英文', '數學'].map((subject, i) => ({ subject, teacher_id: 2 + i, scheduling_policy: 'manual_occurrence',
    student_class_id: 11 + i, start_date: '2026-08-01', start_time: '16:00' })) });
let wrapper;
function open(extra = {}) {
  wrapper = mount(PackageBatchDialog, {
    props: { courseId: 12, plan: { ...plan(), ...extra }, firstDate: '2026-08-21' },
    global: { stubs: { FormDialog: { template: '<div><slot/></div>' } } },
  });
  return wrapper.vm;
}
beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date(2026, 7, 20, 12));
  vi.resetAllMocks();
});
afterEach(() => { wrapper?.unmount(); wrapper = null; vi.useRealTimers(); });
const tick = () => vi.advanceTimersByTimeAsync(250);

describe('existing shared plan calendar', () => {
  it('opens only for a current active manual member, even if a previous course finishes loading later', async () => {
    const course = { id: 11, PackageID: 22, Stop: '0', scheduling_policy: 'manual_occurrence' };
    let finish;
    getPackage.mockReturnValueOnce(new Promise(resolve => { finish = resolve; })).mockResolvedValue(plan());
    wrapper = mount(ManualSessionModal, { props: { course, show: true, today: '2026-08-20', form: {} } });
    expect(getPackage).toHaveBeenCalledWith(22);
    await wrapper.setProps({ course: { ...course, id: 13, PackageID: 23 } });
    finish(plan());
    await flushPromises();
    expect(wrapper.text()).not.toContain('批次排課');
    await wrapper.setProps({ course });
    await flushPromises();
    expect(wrapper.text()).toContain('批次排課');
    await wrapper.setProps({ isMonthly: true });
    expect(wrapper.text()).not.toContain('批次排課');
    expect(getPackage).toHaveBeenCalledTimes(3);
  });

  it('uses the effective limit and requires a fresh check showing the reassigned teacher', async () => {
    const vm = open({ manual_available_sessions: 2 });
    const next = plan();
    Object.assign(next.members[1], { teacher_id: 4, teacher_name: '新老師' });
    getPackage.mockResolvedValue(next);
    checkPackageDates.mockResolvedValue({ ...success(2), teacher_ids: { 11: 2, 12: 4 } });
    vm.fill();
    await tick();
    expect(vm.slots).toHaveLength(2);
    expect(vm.canSave).toBe(false);
    expect(wrapper.text()).toContain('新老師');
    vm.reload++;
    await tick();
    expect(vm.canSave).toBe(true);
    expect(vm.slots).toHaveLength(2);
  });

  it('waits for the newest preview, ignoring stale replies after changing one subject', async () => {
    let finish;
    checkPackageDates.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }))
      .mockResolvedValueOnce({ can_book: false, conflicts: [{ index: 3, date: '2026-09-11', message: '衝堂' }] });
    const vm = open();
    vm.fill();
    await tick();
    expect(vm.slots.map(s => s.student_class_id)).toEqual([12, 11, 12, 11, 12, 11, 12, 11]);
    vm.switchSubject(vm.rows[3], 0);
    await tick();
    expect(checkPackageDates.mock.calls[0][2].aborted).toBe(true);
    finish(success(8));
    await flushPromises();
    expect(vm.errors.get(3)).toBe('衝堂');
    await vm.book();
    expect(bookPackageDates).not.toHaveBeenCalled();
  });

  it('rejects incomplete success payloads and allows a new check without losing a biweekly draft', async () => {
    const vm = open();
    checkPackageDates.mockResolvedValueOnce(success(1)).mockResolvedValueOnce(success(2));
    Object.assign(vm.quick, { count: 2, pattern: 'biweekly' });
    vm.fill();
    await tick();
    expect(vm.slots.map(s => s.date)).toEqual(['2026-08-21', '2026-09-04']);
    expect(vm.canSave).toBe(false);
    vm.reload++;
    await tick();
    expect(vm.canSave).toBe(true);
  });

  it('does not double book and keeps the draft through a commit-time conflict and receipt retry', async () => {
    const vm = open();
    checkPackageDates.mockResolvedValue(success(8));
    bookPackageDates.mockResolvedValueOnce({ can_book: false, conflicts: [], message: '請重新核對。' })
      .mockRejectedValueOnce(new Error('lost response')).mockResolvedValueOnce({ can_book: true, replayed: true, created_count: 0 });
    vm.fill();
    await tick();
    await Promise.all([vm.book(), vm.book()]);
    expect(vm.canSave).toBe(false);
    expect(bookPackageDates).toHaveBeenCalledTimes(1);
    expect(vm.slots).toHaveLength(8);
    vm.reload++;
    await tick();
    await vm.book();
    expect(wrapper.emitted('booked')).toBeUndefined();
    await vm.book();
    expect(bookPackageDates.mock.calls[2]).toEqual(bookPackageDates.mock.calls[1]);
    expect(wrapper.emitted('booked')).toEqual([[{ count: 8, replayed: true }]]);
  });

  it('can join a sibling on a full group plan without consuming another credit', async () => {
    const vm = open({ class_type: 'one_on_two', manual_available_sessions: 0,
      manual_group_slots: [{ session_id: 121, date: '2026-08-22', start_time: '16:00', student_class_id: 11 }] });
    checkPackageDates.mockResolvedValue({ ...success(1), teacher_ids: { 12: 3 }, available_sessions: 0 });
    expect(wrapper.text()).toContain('加入已排時段');
    vm.fill();
    await tick();
    expect(vm.slots).toEqual([{ date: '2026-08-22', student_class_id: 12, start_time: '16:00', join_session_id: 121 }]);
    expect(vm.canSave).toBe(true);
  });

  it('pins a selected sibling through rechecks and releases it only after removing the row', async () => {
    const vm = open({ class_type: 'one_on_two', manual_available_sessions: 0,
      manual_group_slots: [{ session_id: 122, date: '2026-08-22', start_time: '16:00', student_class_id: 11 }] });
    const conflict = { can_book: false, conflicts: [{ index: 0, date: '2026-08-22', code: 'join_changed', message: '原課已變動' }] };
    checkPackageDates.mockResolvedValueOnce(success(1)).mockResolvedValue(conflict);
    bookPackageDates.mockResolvedValue(conflict);
    vm.chooseShared({ value: '0' });
    await tick();
    await vm.book();
    expect(bookPackageDates.mock.calls[0][1][0].join_session_id).toBe(122);
    vm.reload++;
    await tick();
    expect(checkPackageDates.mock.calls.at(-1)[1][0].join_session_id).toBe(122);
    expect(vm.canSave).toBe(false);
    vm.subjects[0].start_time = '17:00';
    expect(vm.slots[0].join_session_id).toBe(122);
    vm.remove(vm.rows[0]);
    vm.fill();
    expect(vm.slots[0]).not.toHaveProperty('join_session_id');
  });

  it('counts simultaneous group subjects once and cancels pending checks when closed', async () => {
    const vm = open({ class_type: 'one_on_two' });
    checkPackageDates.mockResolvedValue({ ...success(2), slot_count: 1 });
    vm.subjects.forEach(s => { s.planned_dates = ['2026-08-24']; });
    await tick();
    expect(vm.count).toBe(1);
    expect(vm.canSave).toBe(true);
    vm.remove(vm.rows[0]);
    expect(vm.canSave).toBe(false);
    wrapper.unmount();
    wrapper = null;
    await tick();
    expect(checkPackageDates).toHaveBeenCalledTimes(1);
  });
});
