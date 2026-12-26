import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import Button from '../SharedPoolRebalanceButton.vue';
import { confirmState, settleConfirm } from '../../../composables/useConfirmDialog';
import { invalidateRequestScope } from '../../../lib/requestScope';
import { rebalancePackage } from '../../../lib/coursePackagesApi';

vi.mock('../../../lib/coursePackagesApi', () => ({ rebalancePackage: vi.fn() }));

const preview = { dry_run: true, remaining_sessions: 12, planned_after: 12, subjects: [
  { subject: '數學', before: 6, after: 8 }, { subject: '英文', before: 6, after: 4 },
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
    expect(confirmState.value.confirmLabel).toBe('重排未來課程');
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
    await wrapper.get('button').trigger('click');
    settleConfirm(true);
    await flushPromises();
    expect(rebalancePackage.mock.calls).toEqual([[101, true], [101, false]]);
    expect(wrapper.emitted('done')).toHaveLength(1);
  });
  it('shows a shortfall when one subject has no available dates, before any write', async () => {
    await start({ ...preview, remaining_sessions: 8, planned_after: 3, shortfall_reason: '部分科目為手動排課。', subjects: [
      { subject: '數學', before: 0, after: 0 }, { subject: '英文', before: 8, after: 3 },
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
  it.each([{ dry_run: false }, { planned_after: null }, { subjects: [] }, { subjects: [{ subject: '數學', before: 5, after: -3 }] }])('rejects an invalid preview %j', async invalid => {
    await start({ ...preview, ...invalid });
    expect(wrapper.get('[role=alert]').text()).toContain('預覽資料不完整');
    expect(confirmState.value).toBeNull();
    expect(rebalancePackage.mock.calls).toEqual([[101, true]]);
  });
});
