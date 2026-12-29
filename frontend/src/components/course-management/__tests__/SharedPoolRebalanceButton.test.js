import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { confirmState, settleConfirm } from '../../../composables/useConfirmDialog.js';
import { invalidateRequestScope } from '../../../lib/requestScope.js';
import { trackedFetch } from '../../../lib/loadingBar.js';
import SharedPoolRebalanceButton from '../SharedPoolRebalanceButton.vue';

vi.mock('../../../lib/loadingBar.js', () => ({ trackedFetch: vi.fn() }));
const preview = {
  dry_run: true, remaining_sessions: 8, planned_after: 6, preview_token: 'synthetic-confirmation', today: '2027-01-04', past_unrecorded_sessions: 0,
  shortfall_reason: '另有 2 堂不補課。', subjects: [{ subject: '數學', before: 0, after: 4, removed: [],
      added: [6, 8, 10, 12].map(d => '2027-01-' + String(d).padStart(2, '0') + ' 15:00–16:00') },
    { subject: '英文', before: 8, after: 2, added: [],
      removed: [6, 8, 10, 12, 14, 16].map(d => '2027-01-' + String(d).padStart(2, '0') + ' 17:00–18:00') }],
};
const saved = { ...preview, dry_run: false };
const reply = (json, status = 200) => ({ ok: status === 200, status, json: async () => json });
let wrapper;
const click = () => wrapper.get('button').trigger('click');
const fire = async () => { await click(); await flushPromises(); };
const confirm = async () => { settleConfirm(true); await flushPromises(); };
const delay = () => {
  let send;
  trackedFetch.mockReturnValueOnce(new Promise(resolve => { send = resolve; }));
  return send;
};

beforeEach(() => {
  trackedFetch.mockReset();
  wrapper = mount(SharedPoolRebalanceButton, { props: { packageId: 41, branchId: 3 } });
});
afterEach(() => {
  settleConfirm(false);
  if (wrapper.exists()) wrapper.unmount();
});

describe('預覽各科排課', () => {
  it('states the actual shortfall and submits the matching preview only once', async () => {
    trackedFetch.mockResolvedValueOnce(reply(preview)).mockResolvedValueOnce(reply(saved));
    await Promise.all([click(), click()]);
    await flushPromises();
    expect(trackedFetch).toHaveBeenCalledTimes(1);
    expect(confirmState.value.message).toContain('重排後預計上課 6 堂');
    expect(confirmState.value.message).toContain(preview.shortfall_reason);
    expect(confirmState.value.message).toContain('數學　0 → 4 堂');
    await confirm();
    expect(trackedFetch).toHaveBeenCalledTimes(2);
    const [url, params] = trackedFetch.mock.calls[1];
    expect(url).toMatch(/\/41\/rebalance$/);
    expect(JSON.parse(params.body)).toEqual({ dry_run: false, preview_token: preview.preview_token });
    expect(wrapper.emitted('done')).toHaveLength(1);
  });

  it.each([{ packageId: 42 }, { branchId: 8 }])('cancels a stale dialog on %o', async props => {
    trackedFetch.mockResolvedValueOnce(reply(preview));
    await fire();
    expect(confirmState.value).toBeTruthy();
    await wrapper.setProps(props);
    await wrapper.setProps({ packageId: 41, branchId: 3 });
    expect(confirmState.value).toBeNull();
    await confirm();
    expect(trackedFetch).toHaveBeenCalledTimes(1);
  });

  it('discards a late response after leaving the page', async () => {
    const resolve = delay();
    await fire();
    wrapper.unmount();
    resolve(reply(preview));
    await flushPromises();
    expect(confirmState.value).toBeNull();
  });

  it('does not submit a decision made for another account', async () => {
    trackedFetch.mockResolvedValueOnce(reply(preview));
    await fire();
    invalidateRequestScope();
    await confirm();
    expect(trackedFetch).toHaveBeenCalledTimes(1);
  });

  it.each([{}, { ...preview, preview_token: null }, { ...preview, dry_run: false }])('does not offer an invalid preview', async data => {
    trackedFetch.mockResolvedValueOnce(reply(data));
    await fire();
    expect(confirmState.value).toBeNull();
    expect(wrapper.get('[role=alert]').text()).toContain('預覽');
  });

  it('does not submit on cancel and a stale confirmation starts with a new preview', async () => {
    trackedFetch.mockResolvedValueOnce(reply(preview)).mockResolvedValueOnce(reply(preview))
      .mockResolvedValueOnce(reply({ message: '課表或堂數已變動，請重新預覽。', code: 'pool_changed' }, 409))
      .mockResolvedValueOnce(reply(preview));
    await fire();
    settleConfirm(false);
    await flushPromises();
    expect(trackedFetch).toHaveBeenCalledTimes(1);
    await fire();
    await confirm();
    expect(wrapper.get('[role=alert]').text()).toContain('重新預覽');
    expect(wrapper.emitted('done')).toBeFalsy();
    await fire();
    expect(JSON.parse(trackedFetch.mock.calls[3][1].body)).toEqual({ dry_run: true });
  });

  it.each([{}, { ...saved, subjects: saved.subjects.slice(1) }, null])('does not repeat an unconfirmed write', async data => {
    trackedFetch.mockResolvedValueOnce(reply(preview));
    if (data) trackedFetch.mockResolvedValueOnce(reply(data));
    else trackedFetch.mockRejectedValueOnce(new Error('Lost response'));
    await fire();
    await confirm();
    expect(wrapper.emitted('done')).toBeFalsy();
    expect(wrapper.get('[role=alert]').text()).toContain('確認課表');
    expect(wrapper.get('button').element.disabled).toBe(true);
    await fire();
    expect(trackedFetch).toHaveBeenCalledTimes(2);
  });
});
