import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import Button from '../SharedPoolRebalanceButton.vue';
import { confirmState, settleConfirm } from '../../../composables/useConfirmDialog';
import { invalidateRequestScope } from '../../../lib/requestScope';
import { rebalancePackage } from '../../../lib/coursePackagesApi';

vi.mock('../../../lib/coursePackagesApi', () => ({ rebalancePackage: vi.fn() }));

const preview = { dry_run: true, today: '2027-01-04', preview_token: 'version-1', past_unrecorded_sessions: 1, remaining_sessions: 12, planned_after: 12, subjects: [
  { subject: '數學', before: 6, after: 8, added: ['2027-01-04 10:00–11:00', '2027-01-06 10:00–11:00'], removed: [] },
  { subject: '英文', before: 6, after: 4, added: [], removed: ['2027-02-02 10:00–11:00', '2027-02-09 10:00–11:00'] },
] };
let wrapper;
async function start(data = preview) {
  rebalancePackage.mockResolvedValueOnce(data);
  wrapper = mount(Button, { props: { packageId: 101 } });
  await wrapper.get('button').trigger('click');
  await flushPromises();
}
afterEach(() => { wrapper?.unmount(); settleConfirm(false); vi.resetAllMocks(); });

describe('多科按時段排課 #6671', () => {
  it('shows each subject before and after, submitting only after an explicit confirmation', async () => {
    await start();
    expect(confirmState.value.message).toContain('數學　6 → 8 堂');
    expect(confirmState.value.message).toContain('英文　6 → 4 堂');
    expect(confirmState.value.message).toContain('今天新增數學 10:00–11:00');
    expect(confirmState.value.message).toContain('新增 2027-01-06 10:00–11:00');
    expect(confirmState.value.message).toContain('移除 2027-02-02 10:00–11:00');
    expect(confirmState.value.message).toContain('過去有 1 堂待核對');
    rebalancePackage.mockResolvedValueOnce({ ...preview, dry_run: false });
    expect(confirmState.value.confirmLabel).toBe('重排未來課程');
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
    await wrapper.get('button').trigger('click');
    settleConfirm(true);
    await flushPromises();
    expect(rebalancePackage.mock.calls).toEqual([[101, true], [101, false, 'version-1']]);
    expect(wrapper.emitted('done')).toHaveLength(1);
  });
  it('shows a shortfall when one subject has no available dates, before any write', async () => {
    await start({ ...preview, remaining_sessions: 8, planned_after: 3, shortfall_reason: '部分科目為手動排課。', subjects: [
      { subject: '數學', before: 0, after: 0, added: [], removed: [] },
      { subject: '英文', before: 8, after: 3, added: [], removed: [10, 11, 12, 13, 14].map(n => '2027-01-' + n + ' 10:00–11:00') },
    ] });
    expect(confirmState.value.message).toContain('方案剩餘 8 堂，重排後預計上課 3 堂。');
    expect(confirmState.value.message).toContain('尚有堂數未排入。部分科目為手動排課。');
    expect(confirmState.value.message).toContain('數學　0 → 0 堂');
    settleConfirm(false);
    await flushPromises();
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
  });
  it.each(['cancel', 'package', 'campus', 'unmount'])('never writes after %s', async kind => {
    await start();
    if (kind === 'package') await wrapper.setProps({ packageId: 102 });
    if (kind === 'campus') invalidateRequestScope();
    if (kind === 'unmount') wrapper.unmount();
    settleConfirm(kind !== 'cancel');
    await flushPromises();
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
    expect(wrapper.emitted('done')).toBeUndefined();
  });
  it('drops a late preview even when the package switches away and back', async () => {
    let finish;
    await start(new Promise(resolve => { finish = resolve; }));
    await wrapper.setProps({ packageId: 102 });
    await wrapper.setProps({ packageId: 101 });
    finish(preview);
    await flushPromises();
    expect(confirmState.value).toBeNull();
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
  });
  it.each([{ dry_run: true }, { past_unrecorded_sessions: 0 }, { subjects: [] },
    { remaining_sessions: '12' }, { today: '2027-01-05' }, { planned_after: 13 }])('refuses a mismatched receipt %j', async mismatch => {
    await start();
    rebalancePackage.mockResolvedValueOnce({ ...preview, dry_run: false, ...mismatch });
    settleConfirm(true);
    await flushPromises();
    expect(wrapper.get('[role=alert]').text()).toContain('先不要再次送出');
    expect(rebalancePackage).toHaveBeenCalledTimes(2);
    expect(wrapper.emitted('done')).toBeUndefined();
  });

  it('stops on a changed timetable without an automatic retry', async () => {
    await start();
    rebalancePackage.mockRejectedValueOnce(Object.assign(new Error('課表已變動，請重新預覽。'), { status: 409 }));
    settleConfirm(true);
    await flushPromises();
    expect(wrapper.get('[role=alert]').text()).toContain('重新預覽');
    expect(rebalancePackage).toHaveBeenCalledTimes(2);
    expect(wrapper.emitted('done')).toBeUndefined();
  });

  it.each([{ preview_token: '' }, { today: 'unknown' }, { past_unrecorded_sessions: -1 },
    { subjects: [{ ...preview.subjects[0], added: [] }] }, { subjects: [{ ...preview.subjects[0], added: ['x', 'y'] }] },
    { dry_run: false }, { planned_after: null }, { subjects: [] }, { subjects: [{ subject: '數學', before: 5, after: -3 }] }])('rejects an invalid preview %j', async invalid => {
    await start({ ...preview, ...invalid });
    expect(wrapper.get('[role=alert]').text()).toContain('預覽資料不完整');
    expect(confirmState.value).toBeNull();
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
  });
});
