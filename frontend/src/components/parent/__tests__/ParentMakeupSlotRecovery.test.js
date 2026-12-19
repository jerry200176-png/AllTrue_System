import { afterEach, describe, expect, it, vi } from 'vitest';
import fc from 'fast-check';
import { flushPromises, mount } from '@vue/test-utils';
import ParentMakeupSlotPicker from '../ParentMakeupSlotPicker.vue';
import { trackedFetch as request } from '../../../lib/loadingBar';

vi.mock('../../../lib/loadingBar', () => ({ trackedFetch: vi.fn() }));

const slot = (id) => ({ id, date: '2026-12-28', start_time: '14:00', end_time: '16:00' });
const offer = (id = 42, slots = [slot(81), slot(82)]) => ({ case: { id, status: 'parent_choosing' }, slots });
const confirmed = (id = 42) => ({ case: { id, status: 'confirmed' } });
const reply = (data, status = 200) => ({ ok: status === 200, status, json: async () => ({ data }) });
const delayed = () => {
  const { promise, resolve } = Promise.withResolvers();
  return { response: { ok: true, status: 200, json: () => promise }, resolve };
};

let view;
const show = async (...reads) => {
  reads.forEach(r => request.mockResolvedValueOnce(r));
  view = mount(ParentMakeupSlotPicker, { props: { leaveCaseId: '42', token: 'example-parent' } });
  await flushPromises();
};
const item = (id) => view.find(`[data-testid="${id}"]`);
const writes = () => request.mock.calls.filter(([, init]) => init.method === 'POST');
const click = async (id) => {
  await item(id).trigger('click');
  await flushPromises();
};
const choose = () => click('makeup-slot-btn-81');
const retry = () => click('makeup-picker-retry');

afterEach(() => {
  view?.unmount();
  request.mockReset();
  vi.useRealTimers();
});

describe('Parent makeup slot reads and booking acknowledgements (#6224)', () => {
  it.each([reply(null, 503), reply({}), reply(offer(43)), reply(offer(42, [null])),
    reply(offer(42, [{ ...slot(81), date: '2026-02-30' }])),
    reply(offer(42, [{ ...slot(81), date: ['2026-12-28'] }])),
    reply(offer(42, [{ ...slot(81), start_time: ['12:00'] }])),
    reply(offer(42, [slot(81), slot(81)])), reply(offer(42, [{ ...slot(81), start_time: '17:00' }]))])(
    'distinguishes a failed or inconsistent reply from a successful empty list', async (bad) => {
      await show(bad, reply(offer(42, [])));
      expect(item('makeup-picker-error').exists()).toBe(true);
      expect(item('makeup-picker-empty').exists()).toBe(false);
      expect(item('makeup-slot-btn-81').exists()).toBe(false);
      await retry();
      expect(item('makeup-picker-empty').exists()).toBe(true);
      expect(item('makeup-picker-error').exists()).toBe(false);
      expect(writes()).toHaveLength(0);
    });

  it('requires one matching confirmed response for one selection', async () => {
    await fc.assert(fc.asyncProperty(
      fc.constantFrom(200, 200, 409, 503), fc.constantFrom(42, 42, 43, '42', null),
      fc.constantFrom('parent_choosing', 'confirmed', 'escalated', null),
      async (status, id, result) => {
        request.mockReset();
        await show(reply(offer()), reply({ case: { id, status: result } }, status), reply(offer(42, [])));
        await choose();
        const confirmedHere = status === 200 && id === 42 && result === 'confirmed';
        expect(view.emitted('picked')?.length ?? 0).toBe(confirmedHere ? 1 : 0);
        expect(writes()).toHaveLength(1);
        expect(item('makeup-slot-btn-81').exists()).toBe(false);
        view.unmount();
        view = null;
      },
    ), { seed: 622402, numRuns: 48, examples: [[200, 42, 'confirmed'], [503, 42, 'confirmed']] });
  });

  it('offers an explicit retry after a timeout, and stops reading when closed', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    request.mockImplementation((_, { signal }) => new Promise((resolve, reject) => {
      signal?.addEventListener('abort', () => reject(new Error('timeout')));
    }));
    await show();
    await vi.advanceTimersByTimeAsync(20_000);
    await flushPromises();
    expect(item('makeup-picker-retry').exists()).toBe(true);
    expect(request).toHaveBeenCalledTimes(1);
    await retry();
    const { signal } = request.mock.calls[1][1];
    view.unmount();
    view = null;
    expect(signal.aborted).toBe(true);
    expect(writes()).toHaveLength(0);
  });

  it.each([reply({}), reply(confirmed(43)), reply(offer()), reply(null, 503)])(
    'does not announce a booking or offer a second write before checking an uncertain result', async (ack) => {
      await show(reply(offer()), ack, reply({ ...confirmed(), slots: [] }));
      await choose();
      expect(view.emitted('picked')).toBeUndefined();
      expect(item('makeup-slot-btn-82').exists()).toBe(false);
      expect(request).toHaveBeenCalledTimes(2);
      await retry();
      expect(view.text()).toContain('已完成');
      expect(item('makeup-picker-empty').exists()).toBe(false);
      expect(view.emitted('picked')).toBeUndefined();
      expect(writes()).toHaveLength(1);
    });

  it('finishes a timed-out booking in an uncertain state without submitting a second time', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await show(reply(offer()));
    request.mockImplementationOnce((_, { signal }) => new Promise((resolve, reject) => {
      signal.addEventListener('abort', () => reject(new Error('timeout')));
    })).mockResolvedValueOnce(reply({ ...confirmed(), slots: [] }));
    await choose();
    await vi.advanceTimersByTimeAsync(20_000);
    await flushPromises();
    expect(item('makeup-slot-btn-81').exists()).toBe(false);
    expect(view.emitted('picked')).toBeUndefined();
    await retry();
    expect(view.text()).toContain('已完成');
    expect(writes()).toHaveLength(1);
  });

  it('offers only remaining choices following a race and leaves a generic explanation after escalation', async () => {
    await show(reply(offer()), reply(null, 409), reply(offer(42, [slot(82)])), reply(null, 409),
      reply({ case: { id: 42, status: 'escalated' }, slots: [] }));
    await choose();
    expect(item('makeup-slot-btn-81').exists()).toBe(false);
    expect(item('makeup-picker-error').text()).toContain('不可預約');
    await click('makeup-slot-btn-82');
    expect(item('makeup-slot-btn-82').exists()).toBe(false);
    expect(item('makeup-picker-notice').text()).toContain('聯絡分校');
    expect(writes()).toHaveLength(2);
    expect(view.emitted('picked')).toBeUndefined();
  });

  it('re-reads an uncertain pick and reuses its key only on a new click', async () => {
    await show(reply(offer()));
    request.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce(reply(offer()))
      .mockResolvedValueOnce(reply(confirmed()));
    await choose();
    await retry();
    expect(writes()).toHaveLength(1);
    await choose();
    expect(writes()).toHaveLength(2);
    expect(writes()[0][1].body).toEqual(writes()[1][1].body);
    expect(view.emitted('picked')).toHaveLength(1);
  });

  it('clears stale choices if the refresh following a conflict also fails', async () => {
    await show(reply(offer()), reply(null, 409), reply(null, 503), reply(offer(42, [slot(82)])));
    await choose();
    expect(item('makeup-slot-btn-81').exists()).toBe(false);
    await retry();
    expect(item('makeup-slot-btn-82').exists()).toBe(true);
    expect(item('makeup-slot-btn-81').exists()).toBe(false);
    expect(writes()).toHaveLength(1);
  });

  it('does not submit twice or re-enable the slots while the outer schedule refreshes', async () => {
    const hold = delayed();
    await show(reply(offer()), hold.response);
    await choose();
    await click('makeup-slot-btn-82');
    expect(writes()).toHaveLength(1);
    hold.resolve({ data: confirmed() });
    await flushPromises();
    expect(view.emitted('picked')).toEqual([[{ leaveCaseId: '42', slot: slot(81) }]]);
    expect(item('makeup-picker-notice').text()).toContain('12/28 14:00–16:00');
    expect(item('makeup-picker-notice').text()).not.toContain('已完成');
    expect(item('makeup-slot-btn-82').exists()).toBe(false);
    expect(item('makeup-picker-empty').exists()).toBe(false);
  });

  it('ignores a late read after returning to the first case', async () => {
    const hold = delayed();
    await show(hold.response, reply(offer(43)), reply(offer(42, [slot(84)])));
    await view.setProps({ leaveCaseId: 43 });
    await view.setProps({ leaveCaseId: 42 });
    await flushPromises();
    hold.resolve({ data: offer() });
    await flushPromises();
    expect(item('makeup-slot-btn-81').exists()).toBe(false);
    expect(item('makeup-slot-btn-84').exists()).toBe(true);
    expect(request).toHaveBeenCalledTimes(3);
  });

  it.each([{ leaveCaseId: 43 }, { token: 'example-second' }])(
    'drops a booking callback when the child or case has changed', async (props) => {
      const hold = delayed();
      await show(reply(offer()), hold.response, reply(offer(props.leaveCaseId || 42, [slot(84)])));
      await choose();
      await view.setProps(props);
      await flushPromises();
      hold.resolve({ data: confirmed() });
      await flushPromises();
      expect(view.emitted('picked')).toBeUndefined();
      expect(item('makeup-slot-btn-84').exists()).toBe(true);
      expect(writes()).toHaveLength(1);
    });

  it.each([401, 403, 404])('removes stale choices after a terminal response (%s)', async (status) => {
    const expired = vi.fn();
    window.addEventListener('parent-login-expired', expired);
    await show(reply(offer()), reply(null, status));
    await choose();
    window.removeEventListener('parent-login-expired', expired);
    // Only a refused login ends the session; the portal then returns to sign-in (#4986).
    expect(expired.mock.calls.map(([e]) => e.detail)).toEqual(status === 401 ? ['example-parent'] : []);
    expect(view.emitted('picked')).toBeUndefined();
    expect(item('makeup-slot-btn-82').exists()).toBe(false);
    expect(item('makeup-picker-error').exists()).toBe(true);
    expect(item('makeup-picker-retry').exists()).toBe(false);
    expect(request).toHaveBeenCalledTimes(2);
  });
});
