// In-app #425: the slip can open over the student ledger, so it behaves like ReceiptModal as a nested dialog:
// it takes focus, Escape closes only the slip, and focus goes back to the opener.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import { nextTick } from 'vue';
import PaymentSlipModal from '../PaymentSlipModal.vue';

afterEach(() => { vi.unstubAllGlobals(); });

describe('PaymentSlipModal nested-dialog focus (in-app #425)', () => {
  it('focuses its panel, closes on Escape, and returns focus to the opener', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 422, json: async () => ({ message: '金額待確認，請先確認應收金額' }) })));
    const opener = document.createElement('button');
    document.body.appendChild(opener);
    opener.focus();
    const w = portalMount(PaymentSlipModal, { attachTo: document.body, props: { show: false, invoiceId: 3 } });
    await w.setProps({ show: true });
    await flushPromises();
    await nextTick();
    const panel = w.get('[data-testid="slip-modal-panel"]');
    expect(panel.attributes('role')).toBe('dialog');
    expect(panel.attributes('aria-labelledby')).toBeTruthy();
    expect(document.activeElement).toBe(panel.element);
    await panel.trigger('keydown', { key: 'Escape' });
    expect(w.emitted('close')).toHaveLength(1);
    await w.setProps({ show: false });
    await new Promise((r) => setTimeout(r, 50));
    expect(document.activeElement).toBe(opener);
  });
});

describe('PaymentSlipModal return focus', () => {
  it('uses return-focus-to when nothing but the page body had focus', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 422, json: async () => ({ message: 'x' }) })));
    const target = document.createElement('button');
    document.body.appendChild(target);
    (document.activeElement instanceof HTMLElement) && document.activeElement.blur();
    const w = portalMount(PaymentSlipModal, { props: { show: false, invoiceId: 3, returnFocusTo: target } });
    await w.setProps({ show: true });
    await flushPromises();
    await w.setProps({ show: false });
    await new Promise((r) => setTimeout(r, 50));
    expect(document.activeElement).toBe(target);
  });
});
