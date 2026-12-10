import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import PaymentEntryModal from '../PaymentEntryModal.vue';
import { FREE_GIFT_LABEL } from '../../lib/courseMoneyState.js';

const mockToken = 'test-token';

function ok(json) {
  return { ok: true, status: 200, json: () => Promise.resolve(json) };
}
function fail(status, message) {
  return { ok: false, status, json: () => Promise.resolve(message ? { message } : {}) };
}
async function tick() {
  await new Promise((r) => setTimeout(r, 10));
  await nextTick();
}

const row = { id: 5, student_name: '王小明', subject: '英文', charge: 3000, payable_status: 'invoiced', payable_amount: 3000, payable_outstanding: 3000 };
async function submitRow(over) { // open the modal on a queue row (overrides merged in) and submit it as shown
  global.fetch.mockResolvedValue(ok({ report_id: 1 }));
  const w = mount(PaymentEntryModal, { props: { show: false, row: { ...row, ...over } } });
  await w.setProps({ show: true }); await nextTick(); await w.find('form').trigger('submit'); await tick();
  return w;
}

beforeEach(() => {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: mockToken }));
  global.fetch = vi.fn();
});

describe('PaymentEntryModal — director-record submission contract', () => {
  it('emits confirmed with the API result on success (this is what report_id flows through)', async () => {
    global.fetch.mockResolvedValueOnce(ok({ message: '已送出待對帳', report_id: 42, payment_id: null, invoice_id: 2, status: 'pending' }));
    global.fetch.mockResolvedValueOnce(ok({ message: '已確認入帳', payment_id: 9, invoice_id: 2 }));
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row } });
    await wrapper.setProps({ show: true });
    await nextTick();

    await wrapper.find('form').trigger('submit');
    await tick();

    // #6124 item 2: the form posts its own record with the same 確認入帳 request the button sends.
    expect(global.fetch.mock.calls.map(([url, o]) => `${o.method} ${String(url).replace(/^.*\/api\/v1\//, '')}`)).toEqual(['POST payment-reports/director-record', 'PUT payment-reports/42/confirm']);
    expect(wrapper.emitted('confirmed')).toEqual([[{ message: '已確認入帳', report_id: 42, payment_id: 9, invoice_id: 2, status: 'confirmed' }]]);
  });

  it('a refused posting leaves the report pending and hands the reason to the owner', async () => {
    global.fetch.mockResolvedValueOnce(ok({ report_id: 42, invoice_id: 2, status: 'pending' }));
    global.fetch.mockResolvedValueOnce({ ok: false, status: 422, json: () => Promise.resolve({ message: '這張帳單已收齊' }) });
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row } });
    await wrapper.setProps({ show: true });
    await nextTick();

    await wrapper.find('form').trigger('submit');
    await tick();

    expect(wrapper.emitted('confirmed')).toEqual([[{ report_id: 42, invoice_id: 2, status: 'pending', confirm_error: '這張帳單已收齊' }]]);
  });

  it('pays the queue row\'s payable invoice (the bill whose outstanding prefilled the amount)', async () => {
    global.fetch.mockResolvedValue(ok({ report_id: 1 }));
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row: { ...row, payable_invoice_id: 77 } } });
    await wrapper.setProps({ show: true });
    await nextTick();
    await wrapper.find('form').trigger('submit');
    await tick();
    expect(JSON.parse(global.fetch.mock.calls[0][1].body).invoice_id).toBe(77);

  });

  // #3875 item 1: a covered payable bill (outstanding 0) on a charging course never becomes a silent NT$0 report.
  it('blocks a NT$0 report on a course that charges instead of dropping the invoice id', async () => {
    const covered = await submitRow({ payable_invoice_id: 78, payable_outstanding: 0 });
    expect(global.fetch).not.toHaveBeenCalled();
    expect(covered.text()).toContain('金額要大於 0');
    // Typing a real amount sends it against the displayed bill; the backend refuses a covered bill, it never re-targets.
    await covered.find('input[type="number"]').setValue(500);
    await covered.find('form').trigger('submit');
    await tick();
    expect(global.fetch).not.toHaveBeenCalled();
    await covered.get('[data-testid="pe-amount-ack"]').setValue(true);
    await covered.find('form').trigger('submit');
    await tick();
    expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({ student_class_id: 5, amount: 500, invoice_id: 78 });
  });

  it('sends the payable invoice, not the display invoice, when they differ (#3888 r4245816749)', async () => {
    await submitRow({ invoice_id: 90, payable_invoice_id: 91, payable_outstanding: 4000 });
    expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({ amount: 4000, invoice_id: 91 });
  });

  // #3991 (Founder 2026-10-13): a missing or 0 fee is never free by itself; NT$0 needs the explicit 免費／贈送 mark.
  it('blocks NT$0 on a no-fee course until it is marked free/gift', async () => {
    const w = await submitRow({ charge: 0, payable_amount: 0, payable_outstanding: 0 });
    expect(global.fetch).not.toHaveBeenCalled();
    expect(w.text()).toContain(FREE_GIFT_LABEL);
    await w.find('[data-testid="pe-free-gift"]').setValue(true);
    // Free/gift mode is a bill, not a payment: no 待核對入帳 step is promised.
    expect(w.find('[data-testid="pe-workflow-hint"]').text()).toContain(FREE_GIFT_LABEL);
    expect(w.find('button[type="submit"]').text()).toContain(FREE_GIFT_LABEL);
    await w.find('form').trigger('submit');
    await tick();
    expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({ amount: 0, free_gift: true });
  });

  it('never sends the free/gift mark with a positive amount', async () => {
    const w = await submitRow({ charge: 0, payable_amount: 0, payable_outstanding: 0 });
    await w.find('[data-testid="pe-free-gift"]').setValue(true);
    await w.find('input[type="number"]').setValue(500);
    await w.find('form').trigger('submit');
    await tick();
    expect(global.fetch).not.toHaveBeenCalled();
  });

  it('offers no free/gift mark on a course that charges', async () => {
    const w = mount(PaymentEntryModal, { props: { show: false, row } });
    await w.setProps({ show: true }); await nextTick();
    expect(w.find('[data-testid="pe-free-gift"]').exists()).toBe(false);
  });

  // ── Blocker 5 precondition: a failed payment API call must never emit
  // 'confirmed', so the parent never navigates to a receipt or treats it as success. ──
  it('does not emit confirmed when the API call fails (no navigation on payment failure)', async () => {
    global.fetch.mockResolvedValueOnce(fail(422, '此課程已標記為已繳費，請勿重複入帳'));
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row } });
    await wrapper.setProps({ show: true });
    await nextTick();

    await wrapper.find('form').trigger('submit');
    await tick();

    expect(wrapper.emitted('confirmed')).toBeUndefined();
    expect(wrapper.text()).toContain('此課程已標記為已繳費');
  });

  it('keeps duplicate reports in the form without notifying navigation consumers', async () => {
    global.fetch.mockResolvedValueOnce({
      ok: false,
      status: 422,
      json: () => Promise.resolve({ code: 'pending_report_exists', message: '此課程已有待對帳回報', report_id: 42 }),
    });
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row } });
    await wrapper.setProps({ show: true });
    await nextTick();

    expect(wrapper.text()).toContain('送出就算已收');
    expect(wrapper.text()).toContain('登記收款');
    await wrapper.find('form').trigger('submit');
    await tick();

    expect(wrapper.emitted('confirmed')).toBeUndefined();
    expect(wrapper.emitted('pending')).toBeUndefined();
    expect(wrapper.text()).toContain('請先「確認入帳」或「退回」');
  });

  it('does not emit confirmed on a network error either', async () => {
    global.fetch.mockRejectedValueOnce(new Error('network down'));
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row } });
    await wrapper.setProps({ show: true });
    await nextTick();

    await wrapper.find('form').trigger('submit');
    await tick();

    expect(wrapper.emitted('confirmed')).toBeUndefined();
    expect(wrapper.text()).toContain('network down');
  });

  // ── Blocker 6: repeated submit must not fire a second director-record call ──
  it('disables the submit button while a request is in flight, preventing a duplicate director-record call', async () => {
    let resolveFetch;
    global.fetch.mockImplementationOnce(() => new Promise((resolve) => { resolveFetch = resolve; }));
    const wrapper = mount(PaymentEntryModal, { props: { show: false, row } });
    await wrapper.setProps({ show: true });
    await nextTick();

    const button = wrapper.find('button[type="submit"]');
    expect(button.attributes('disabled')).toBeUndefined();

    await wrapper.find('form').trigger('submit');
    await nextTick();

    // Button must already be disabled before the in-flight request resolves —
    // this is what stops a second click from firing a second POST.
    expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();
    expect(global.fetch).toHaveBeenCalledTimes(1);

    resolveFetch(ok({ report_id: 1 }));
    await tick();

    expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    expect(global.fetch).toHaveBeenCalledTimes(1);
  });
});

describe('PaymentEntryModal — monthly month by month (in-app #432)', () => {
  it('an unbilled monthly row shows the month being collected and its amount', async () => {
    const w = mount(PaymentEntryModal, { props: { show: false, row: { ...row, payable_status: 'unbilled', payable_amount: null, billing_period: '2026-08', estimated_amount: 1650 } } });
    await w.setProps({ show: true }); await nextTick();
    expect(w.find('.pe-info').text()).toContain('期別2026-08');
    expect(w.find('.pe-info').text()).toContain('NT$ 1,650');
  });
});

describe('PaymentEntryModal — 補登收款 on a zero-fee course (in-app #511)', () => {
  it('explains the next step up front and on submit, with no hidden-box error and no request', async () => {
    const w = mount(PaymentEntryModal, { attachTo: document.body, props: { show: false, row: { ...row, charge: 0, current_contract_rate_positive: false, payable_status: 'unbilled', payable_amount: null, payable_outstanding: null }, mode: 'legacy-backfill' } });
    await w.setProps({ show: true });
    await nextTick();
    expect(w.find('[data-testid="pe-legacy-zero-hint"]').text()).toContain('無須繳費');
    await w.find('form').trigger('submit');
    await tick();
    expect(w.text()).toContain('不需要補登收款');
    expect(w.text()).not.toContain('請勾選');
    expect(w.text()).not.toContain('改成未繳」'); // that action is refused for a zero-fee course (legacy_flag_zero_fee)
    expect(global.fetch).not.toHaveBeenCalled();
    w.unmount();
  });
});

describe('PaymentEntryModal — 補登 with charge 0 but money owed (in-app #511)', () => {
  it.each([true, undefined, null, 'false'])('does not claim no obligation when the contract rate flag is %s (#4990)', async (ratePositive) => {
    const w = mount(PaymentEntryModal, { attachTo: document.body, props: {
      show: false, mode: 'legacy-backfill', row: {
        ...row, charge: 0, current_contract_rate_positive: ratePositive,
        payable_status: 'unbilled', payable_amount: null, payable_outstanding: null,
      },
    } });
    try {
      await w.setProps({ show: true });
      await nextTick();
      expect(w.find('[data-testid="pe-legacy-zero-hint"]').exists()).toBe(false);
      expect(global.fetch).not.toHaveBeenCalled();
    } finally { w.unmount(); }
  });

  it('keeps the normal 補登 path when an invoice is still outstanding', async () => {
    global.fetch.mockResolvedValueOnce(ok({ report_id: 3, status: 'confirmed' }));
    const w = mount(PaymentEntryModal, { attachTo: document.body, props: { show: false, row: { ...row, charge: 0, payable_status: 'invoiced', payable_amount: 1500, payable_outstanding: 1500 }, mode: 'legacy-backfill' } });
    await w.setProps({ show: true });
    await nextTick();
    expect(w.find('[data-testid="pe-legacy-zero-hint"]').exists()).toBe(false);
    await w.find('form').trigger('submit');
    await tick();
    expect(global.fetch).toHaveBeenCalledTimes(1);
    expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toMatchObject({ amount: 1500 });
    expect(w.emitted('confirmed')).toHaveLength(1);
    w.unmount();
  });
});

describe('PaymentEntryModal — side sheet placement (#4659 step 3)', () => {
  it('placement="right" renders the same form inside the AtDialog sheet and still submits', async () => {
    global.fetch.mockResolvedValueOnce(ok({ report_id: 9, status: 'pending' }));
    const w = mount(PaymentEntryModal, { attachTo: document.body, props: { show: false, row, placement: 'right', mode: 'legacy-backfill' } });
    await w.setProps({ show: true });
    await nextTick();
    expect(document.body.querySelector('.at-dialog-overlay--right .at-dialog__panel--sheet')).not.toBeNull();
    expect(document.body.querySelector('.modal-overlay')).toBeNull();
    expect(document.body.querySelector('.at-dialog__title').textContent).toBe('補登收款');
    document.body.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }));
    await tick();
    expect(w.emitted('confirmed')).toHaveLength(1);
    w.unmount();
  });

  it('Esc, 取消 and the backdrop do not close the form while a save is in flight', async () => {
    global.fetch.mockReturnValue(new Promise(() => {}));
    const w = mount(PaymentEntryModal, { attachTo: document.body, props: { show: false, row, placement: 'right' } });
    await w.setProps({ show: true });
    await nextTick();
    document.body.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }));
    await nextTick();
    const panel = document.body.querySelector('.at-dialog__panel');
    panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    document.body.querySelector('.at-dialog-overlay').click();
    expect(document.body.querySelector('.pe-actions .ghost').disabled).toBe(true);
    expect(w.emitted('close')).toBeUndefined();
    w.unmount();
  });

  it('shows the cycle range next to the billing period (in-app #514)', async () => {
    const w = mount(PaymentEntryModal, { props: { show: false, row: { ...row, billing_period: '2026-05', billing_period_start: '2026-04-29', billing_period_end: '2026-05-27' } } });
    await w.setProps({ show: true }); await nextTick();
    expect(w.text()).toContain('2026-05（2026/04/29–2026/05/27）');
    expect(w.text()).toContain('帳務期間2026/04/29–2026/05/27');
  });
});
