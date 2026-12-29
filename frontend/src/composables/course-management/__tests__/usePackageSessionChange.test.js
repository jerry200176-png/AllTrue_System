import { effectScope, ref } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PackageRenewalHistory from '../../../components/course-management/PackageRenewalHistory.vue';
import { getPackageSessionHistory, updatePackage } from '../../../lib/coursePackagesApi.js';
import { invalidateRequestScope } from '../../../lib/requestScope.js';
import { usePackageSessionChange } from '../usePackageSessionChange.js';

vi.mock('../../../lib/coursePackagesApi.js', () => ({ getPackageSessionHistory: vi.fn(), updatePackage: vi.fn() }));
const first = { date: '2026-12-23', revision: 31, amount: 4, kind: 'renew', total_before: 6, total_after: 10, remaining_before: 1, remaining_after: 5 };
const view = { student_id: 4, member_id: 6, package_id: 8, campus_id: 1, total_sessions: 10, remaining_sessions: 3,
  used_sessions: 7, changes: [first], revision: 31, editable: true };
const change = { date: '2026-12-26', revision: 41, amount: 8, kind: 'renew', total_before: 10, total_after: 18, remaining_before: 3, remaining_after: 11 };
const owns = () => true;
const course = { id: 6, student_id: 4, PackageID: 8, package_total_sessions: 80 };
let scope, current, campus;
beforeEach(() => {
  scope = effectScope();
  current = ref(course);
  campus = ref(1);
  getPackageSessionHistory.mockReset().mockResolvedValue(view);
  updatePackage.mockReset().mockResolvedValue({ replayed: false, change });
});
afterEach(() => { vi.useRealTimers(); scope.stop(); localStorage.removeItem('alltrue_session'); });
async function start() {
  const model = scope.run(() => usePackageSessionChange(() => current.value, () => campus.value, () => 'director'));
  await flushPromises();
  return model;
}

describe('shared plan receipts', () => {
  it('reads only when open and uses fresh counts, independent of the list cache', async () => {
    current.value = null;
    const model = await start();
    current.value = { id: 6 };
    expect(getPackageSessionHistory).not.toHaveBeenCalled();
    current.value = course;
    await flushPromises();
    expect(getPackageSessionHistory).toHaveBeenCalledWith(8, 6);
    const result = await model.submit('add', 8, owns);
    expect(updatePackage).toHaveBeenCalledWith(8, { total_sessions: 18, session_change: {
      action: 'renew', expected_total: 10, expected_used: 7, quantity: 8, revision: 31,
      member_id: 6, student_id: 4, campus_id: 1, request_id: expect.stringMatching(/^[a-f0-9-]{36}$/),
    } });
    expect(result.description).toContain('原餘 3 堂，本期新增 8 堂，當時可用 11 堂');
    await expect(model.submit('add', 8, owns)).rejects.toThrow();
    expect(updatePackage).toHaveBeenCalledTimes(1);
  });

  it('preserves the key after an uncertain result, blocks a different operation, explains replay', async () => {
    updatePackage.mockRejectedValueOnce(new Error('timeout')).mockResolvedValueOnce({ change, replayed: true });
    const model = await start();
    await expect(model.submit('add', 8, owns)).rejects.toThrow('原樣重送');
    await expect(model.submit('add', 3, owns)).rejects.toThrow('重新核對');
    expect((await model.submit('add', 8, owns)).title).toContain('未重複加堂');
    expect(updatePackage.mock.calls[0]).toEqual(updatePackage.mock.calls[1]);
  });

  it('#6672 shows the known ledger conflict without enabling a stale adjustment', async () => {
    const message = '方案扣堂歸屬不一致，請先核對';
    const conflict = Object.assign(new Error(message), { status: 409 });
    getPackageSessionHistory.mockRejectedValueOnce(conflict);
    const model = await start();
    expect(model.history.value).toMatchObject({ error: message, data: null });
    await expect(model.submit('add', 1, owns)).rejects.toThrow(message);
    expect(updatePackage).not.toHaveBeenCalled();

    await model.reload();
    updatePackage.mockRejectedValueOnce(conflict);
    await expect(model.submit('add', 1, owns)).rejects.toThrow(message);
    expect(model.history.value).toMatchObject({ error: message, data: null });
    expect(updatePackage).toHaveBeenCalledOnce();
  });

  it.each([403, 409, 500])('#6672 keeps unrecognized server details private on a %i read', async status => {
    getPackageSessionHistory.mockRejectedValueOnce(Object.assign(new Error('internal details'), { status }));
    const model = await start();
    expect(model.history.value).toMatchObject({ error: '暫時無法核對各期堂數', data: null });
  });

  it('requires a fresh review after a conflict and never resubmits automatically', async () => {
    const model = await start();
    updatePackage.mockRejectedValueOnce(Object.assign(new Error('conflict'), { status: 409 }));
    await expect(model.submit('add', 8, owns)).rejects.toThrow('重新核對');
    await expect(model.submit('add', 8, owns)).rejects.toThrow();
    expect(model.history.value.data).toBeNull();
    await model.reload();
    expect(updatePackage).toHaveBeenCalledTimes(1);
  });

  it.each([{ member_id: 3 }, { package_id: 9 }, { campus_id: 2 }, { student_id: 12 }, { used_sessions: null },
    { changes: [] }, { total_sessions: null }, { remaining_sessions: null }, { remaining_sessions: 8 }, { editable: false }])('rejects unsafe or incomplete reads %j', async patch => {
    getPackageSessionHistory.mockResolvedValueOnce({ ...view, ...patch });
    await expect((await start()).submit('add', 1, owns)).rejects.toThrow();
    expect(updatePackage).not.toHaveBeenCalled();
  });

  it('does not post a renewal that still leaves the plan below its used count', async () => {
    getPackageSessionHistory.mockResolvedValueOnce({ ...view, used_sessions: 13, remaining_sessions: 0 });
    await expect((await start()).submit('add', 2, owns)).rejects.toThrow('總堂數不可小於');
    expect(updatePackage).not.toHaveBeenCalled();
  });

  it('discards an old reply even on an A → B → A return', async () => {
    let finish;
    getPackageSessionHistory.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const model = await start();
    campus.value = 2;
    campus.value = 1;
    await flushPromises();
    finish({ ...view, total_sessions: 80 });
    await flushPromises();
    expect(model.history.value.data.total_sessions).toBe(10);
  });

  it('refuses an account switch and blocks a late success after invalidation', async () => {
    const model = await start();
    const pending = model.submit('add', 8, owns);
    invalidateRequestScope();
    expect(await pending).toBeNull();
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 8, role: 'director' } }));
    await model.reload();
    await expect(model.submit('add', 8, owns)).rejects.toThrow();
    expect(updatePackage).toHaveBeenCalledTimes(1);
  });

  it('shows distinct renewals and corrections, including a real zero, without inventing old periods', async () => {
    vi.useFakeTimers();
    getPackageSessionHistory.mockResolvedValueOnce({ ...view, forecast: { action: 'set', quantity: 7, total: 7, remaining: 0 } });
    const correction = { ...change, kind: 'set', amount: -3, remaining_after: 0, total_after: 7 };
    const wrapper = mount(PackageRenewalHistory, { props: { state: { data: { ...view, changes: [correction, first] } }, value: 7, correcting: true } });
    expect(wrapper.text()).toContain('目前共用總堂數 10 堂')
    await vi.advanceTimersByTimeAsync(251);
    expect(getPackageSessionHistory).toHaveBeenCalledWith(8, 6, { action: 'set', quantity: 7 }, expect.any(AbortSignal));
    expect(wrapper.text()).toContain('預計可用 0 堂');
    expect(wrapper.get('li').text()).toContain('總堂數調整 10 → 7 堂');
    expect(wrapper.text()).toContain('2026-12-23 · 續課 +4 堂');
    expect(wrapper.text()).toContain('分期紀錄前合計 6 堂');
    await wrapper.setProps({ state: { data: { ...view, changes: [] } }, readonly: true });
    expect(wrapper.text()).toContain('尚無分期紀錄');
    expect(wrapper.text()).not.toContain('預計可用');
    expect(wrapper.findAll('li')).toHaveLength(0);
    wrapper.unmount();
  });

  it('shows only the current server balance and discards stale replies on value or revision changes', async () => {
    vi.useFakeTimers();
    let finish;
    getPackageSessionHistory.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const wrapper = mount(PackageRenewalHistory, { props: { state: { data: view }, value: 7 } });
    await vi.advanceTimersByTimeAsync(251);
    await wrapper.setProps({ value: 8 });
    const forecast = { ...view, forecast: { action: 'renew', quantity: 8, total: 18, remaining: 11 } };
    getPackageSessionHistory.mockResolvedValueOnce(forecast);
    await vi.advanceTimersByTimeAsync(251);
    finish({ ...view, forecast: { action: 'renew', quantity: 7, total: 17, remaining: 10 } });
    await flushPromises();
    expect(wrapper.text()).toContain('預計可用 11 堂');
    await wrapper.setProps({ value: 9 });
    expect(wrapper.text()).not.toContain('預計可用');
    getPackageSessionHistory.mockResolvedValueOnce({ ...forecast, revision: 39, forecast: { action: 'renew', quantity: 9, total: 19, remaining: 12 } });
    await vi.advanceTimersByTimeAsync(251);
    expect(wrapper.text()).not.toContain('預計可用');
    wrapper.unmount();
  });
});
