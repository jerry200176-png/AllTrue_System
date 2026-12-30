// Founder D2 (#4121 review): a parent slip never carries an amount that is still 金額待確認.
// The API answers 422; every slip entry shows that reason instead of a slip.
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import { slipAvailability } from '../../lib/billingDocState.js';
import { billMenuGroups } from '../../lib/billRows.js';
import PaymentSlipModal from '../PaymentSlipModal.vue';
import { confirmState, settleConfirm } from '../../composables/useConfirmDialog';

vi.mock('modern-screenshot', () => ({ domToBlob: vi.fn(async () => new Blob(['test'])) }));

it('closes the outstanding send confirmation when its cached slip leaves the screen', async () => {
  const bill = { invoice_id: 12, student_name: '測試學生', status: 'unpaid', remaining: 3000, total_amount: 3000,
    parent_line_bound: 1, paid_amount: 0, items: [], send_snapshot: 'preview' };
  const request = vi.fn(async () => ({ ok: true, json: async () => bill }));
  vi.stubGlobal('fetch', request);
  try {
    const w = portalMount({
      components: { PaymentSlipModal },
      data: () => ({ active: true }),
      template: '<KeepAlive><PaymentSlipModal v-if="active" :show="true" :invoice-id="12" /></KeepAlive>',
    });
    await flushPromises();
    await w.get('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(confirmState.value?.title).toBe('傳給家長？');
    await w.setData({ active: false });
    await flushPromises();
    expect(confirmState.value).toBeNull();
    await w.setData({ active: true });
    await flushPromises();
    settleConfirm(true);
    await flushPromises();
    expect(request).toHaveBeenCalledTimes(2);
    expect(request.mock.calls.some(([, init]) => init?.method === 'POST')).toBe(false);
  } finally {
    settleConfirm(false);
    vi.unstubAllGlobals();
  }
});

const MSG = '金額需核對，不能產生繳費單';
const refused = () => ({ ok: false, status: 422, json: async () => ({ message: MSG }) });

describe('payment slip on 金額待確認 contracts', () => {
  beforeEach(() => {
    global.fetch = vi.fn();
  });

  it('the list slip rule and the bill ⋯ 傳繳費單 item refuse with the 金額待確認 reason', () => {
    const src = { id: 1, payable_status: 'invoiced', payment_status: 'pending_reconciliation', amount_pending_confirmation: true };
    expect(slipAvailability(src, true)).toEqual({ ok: false, reason: MSG });
    const slip = billMenuGroups({ class_id: 1, src, kind: 'owing' }, { canDocs: true })[0].items.find((i) => i.id === 'slip');
    expect(slip).toMatchObject({ disabled: true, reason: MSG });
  });

  it('course slip (course page, dashboard) shows the API 422 reason and renders no slip', async () => {
    global.fetch.mockResolvedValueOnce(refused());
    const w = portalMount(PaymentSlipModal, { props: { show: true, studentClassId: 9 } });
    await flushPromises();
    expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/alerts/tuition-slip/9');
    expect(w.find('.slip-error').text()).toContain(MSG);
    expect(w.text()).not.toContain('尚欠金額');
  });

  it('bill slip flagged amount_pending_confirmation renders no slip, no amount and no share actions', async () => {
    global.fetch.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({
      invoice_id: 1623, student_name: '王小明', status: 'unpaid', amount_pending_confirmation: true,
      total_amount: null, paid_amount: null, remaining: null, items: [{ description: '數學月結費用', amount: null }], sessions: [],
    }) });
    const w = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/invoices/1623/slip-data');
    expect(w.find('.slip-error').text()).toContain(MSG);
    expect(w.text()).not.toContain('應繳金額');
    expect(w.find('.slip-preview-wrap').exists()).toBe(false);
    expect(w.findAll('button').map((b) => b.text()).join(' ')).not.toMatch(/下載|分享|複製/);
    expect(w.find('.slip-actions').exists()).toBe(false);
  });

  it('a bill slip without the flag (e.g. a paid bill on the same course) still renders its amount', async () => {
    global.fetch.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({
      invoice_id: 1700, student_name: '王小明', status: 'unpaid', amount_pending_confirmation: false,
      total_amount: 1200, paid_amount: 0, remaining: 1200, items: [{ description: '數學', amount: 1200 }], sessions: [],
    }) });
    const w = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1700 } });
    await flushPromises();
    expect(w.find('.slip-error').exists()).toBe(false);
    expect(w.text()).toContain('NT$ 1,200');
  });
});
