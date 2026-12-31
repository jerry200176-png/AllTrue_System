import { describe, it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import LineIntegration from '../../pages/LineIntegration.vue';

const net = vi.hoisted(() => vi.fn());
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: net }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: null } }) } } }));
const json = (body, ok = true) => ({ ok, json: async () => body });
let wrapper;
let save;
const open = async ({ ready = true, enabled = false, billing = false } = {}) => {
  save = vi.fn(body => json({ settings: { swipe: true, swipe_telegram: enabled, billing_telegram: billing, ...body.settings } }));
  net.mockImplementation(async (url, opts) => {
    if (opts.method === 'PUT') return save(JSON.parse(opts.body));
    const campus_id = Number(new URL(url, 'https://test.example').searchParams.get('branch_id'));
    return json(url.includes('notify-settings')
      ? { campus_id, telegram_ready: ready, settings: { swipe: true, swipe_telegram: campus_id === 7 && enabled, billing_telegram: campus_id === 7 && billing } }
      : { campus_id });
  });
  wrapper = mount(LineIntegration, { props: { branchId: 7 }, global: { stubs: { TelegramBindingReview: true } } });
  await flushPromises();
};
const toggle = () => wrapper.get('[data-testid="notify-swipe_telegram"]');
afterEach(() => { wrapper?.unmount(); net.mockReset(); });

describe('Telegram billing settings', () => {
  const bills = () => wrapper.get('[data-testid="notify-billing_telegram"]');
  it('only opts the current campus into manual Telegram receipts and slips', async () => {
    await open({ enabled: true });
    expect(bills().element.checked).toBe(false);
    expect(wrapper.text()).toContain('繳費單與收據');
    expect(wrapper.text()).toContain('不會自動');
    expect(save).not.toHaveBeenCalled();
    await bills().setValue(true);
    await flushPromises();
    expect(save.mock.calls).toEqual([[{ branch_id: 7, settings: { billing_telegram: true } }]]);
    expect(toggle().element.checked).toBe(true);
    expect(bills().element.checked).toBe(true);
    await wrapper.setProps({ branchId: 8 });
    await flushPromises();
    expect(bills().element.checked).toBe(false);
  });

  it('allows disabling, but prevents enabling before Telegram setup', async () => {
    await open({ ready: false, billing: true });
    await bills().setValue(false);
    await flushPromises();
    expect(save).toHaveBeenCalledWith({ branch_id: 7, settings: { billing_telegram: false } });
    expect(bills().element.disabled).toBe(true);
  });
});

describe('Telegram attendance settings', () => {
  it('saves just the active campus and leaves the LINE switch alone', async () => {
    await open();
    expect(toggle().element.checked).toBe(false);
    expect(wrapper.text()).toContain('已驗證');
    await toggle().setValue(true);
    await flushPromises();
    expect(save.mock.calls).toEqual([[{ branch_id: 7, settings: { swipe_telegram: true } }]]);
    expect(toggle().element.checked).toBe(true);
    expect(wrapper.get('[data-testid="notify-swipe"]').element.checked).toBe(true);
  });

  it('explains missing setup and still lets a previously enabled branch switch off', async () => {
    await open({ ready: false });
    expect(toggle().element.disabled).toBe(true);
    expect(wrapper.text()).toContain('請先');
    wrapper.unmount();
    await open({ ready: false, enabled: true });
    expect(toggle().element.disabled).toBe(false);
    await toggle().setValue(false);
    await flushPromises();
    expect(save).toHaveBeenCalledWith({ branch_id: 7, settings: { swipe_telegram: false } });
    expect(toggle().element.disabled).toBe(true);
  });

  it('rolls back a rejected save and ignores a late reply after a campus change', async () => {
    await open();
    save.mockReturnValueOnce(json({ message: '請先完成設定' }, false));
    await toggle().setValue(true);
    await flushPromises();
    expect(toggle().element.checked).toBe(false);
    expect(wrapper.text()).toContain('請先完成設定');
    let finish;
    save.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    await toggle().setValue(true);
    await flushPromises();
    expect(toggle().element.disabled).toBe(true);
    await wrapper.setProps({ branchId: 8 });
    finish(json({ settings: { swipe: false, swipe_telegram: true } }));
    await flushPromises();
    expect(toggle().element.checked).toBe(false);
    expect(wrapper.get('[data-testid="notify-swipe"]').element.checked).toBe(true);
    expect(save).toHaveBeenCalledTimes(2);
  });
});
