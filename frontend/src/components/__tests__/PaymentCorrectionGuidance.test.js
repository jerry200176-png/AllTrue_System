import { beforeEach, expect, it, vi } from 'vitest';
import {  flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import { nextTick } from 'vue';
import PaymentEntryModal from '../PaymentEntryModal.vue';
import AccountingLedgerModal from '../AccountingLedgerModal.vue';
import TuitionCollectionPage from '../../pages/TuitionCollectionPage.vue';

beforeEach(() => {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic-token' }));
  global.fetch = vi.fn();
});
async function attempt(code, amount, extra = {}) {
  global.fetch.mockResolvedValueOnce({ ok: false, status: 422, json: async () => ({ code, message: 'synthetic refusal', ...extra }) });
  const w = portalMount(PaymentEntryModal, { props: { show: false, row: {
    id: 901, student_name: 'Synthetic fixture', subject: 'Synthetic subject',
    charge: 8000, payable_status: 'invoiced', payable_amount: 8000, payable_outstanding: 8000, payable_invoice_id: 902, billing_period: '2026-03',
  } } });
  await w.setProps({ show: true });
  await w.find('input[type="number"]').setValue(amount);
  await w.find('form').trigger('submit');
  if (amount !== 8000) {
    expect(global.fetch).not.toHaveBeenCalled();
    await w.get('[data-testid="pe-amount-ack"]').setValue(true);
    await w.find('form').trigger('submit');
  }
  await new Promise((resolve) => setTimeout(resolve, 10));
  await nextTick();
  return w;
}
it('keeps intended receipt 8800 and requires checking the existing report before confirming', async () => {
  const w = await attempt('pending_report_exists', 8800, { report_id: 903 });
  expect(w.text()).toContain('請先「確認入帳」或「退回」');
  expect(w.find('.pe-error').attributes('role')).toBe('alert');
  expect(w.text()).not.toContain('請直接按');
  expect(w.find('input[type="number"]').element.value).toBe('8800');
  expect(w.emitted('confirmed')).toBeUndefined();
  expect(global.fetch).toHaveBeenCalledTimes(1);
});
it('preserves an over-limit receipt and directs reconciliation rather than changing the amount', async () => {
  const w = await attempt('amount_exceeds_outstanding', 8800, { expected_amount: 7600 });
  expect(w.text()).toContain('NT$7,600');
  expect(w.text()).toContain('不要為了送出而改小實收金額');
  expect(w.text()).toContain('帳單金額有誤');
  expect(w.find('input[type="number"]').element.value).toBe('8800');
  const body = JSON.parse(global.fetch.mock.calls[0][1].body);
  expect(body).toMatchObject({ amount: 8800, invoice_id: 902 });
  expect(body).not.toHaveProperty('billing_period');
  expect(w.emitted('confirmed')).toBeUndefined();
});
it('shows an authoritative zero balance without changing the entered receipt', async () => {
  const w = await attempt('amount_exceeds_outstanding', 8800, { expected_amount: 0 });
  expect(w.text()).toContain('NT$0');
  expect(w.find('input[type="number"]').element.value).toBe('8800');
});

it.each([
  ['monthly_amount_stale', 0],
  ['monthly_amount_stale', 2250],
  ['monthly_period_changed', 4200],
  ['monthly_period_changed', null],
])('refreshes the rejected monthly quote (%s, expected %s) without changing the receipt (#666)', async (code, expected) => {
  const refusal = { code, billing_period: '2026-04', ...(expected === null ? {} : { expected_amount: expected }),
    message: expected === 0 ? '2026 年 4 月沒有應收款。請核對這筆付款的月份。' : '請核對本期費用。' };
  global.fetch.mockResolvedValueOnce({ ok: false, status: 422, json: async () => refusal });
  const w = portalMount(PaymentEntryModal, { props: { show: false, nextOffer: true, row: {
    id: 901, student_name: 'Synthetic fixture', subject: 'Synthetic subject', charge: 4200,
    payable_status: 'unbilled', billing_period: '2026-03', estimated_amount: 4200,
  } } });
  try {
    await w.setProps({ show: true });
    const amount = w.get('input[type="number"]');
    const date = w.get('input[type="date"]');
    const saveNext = w.get('[data-testid="pe-save-next"]');
    await date.setValue('2026-04-04');
    await amount.setValue('4200');
    await w.get('form').trigger('submit');
    await flushPromises();

    await w.setProps({ row: { ...w.props('row'), subject: 'Refreshed same course' } });
    expect(w.get('.pe-info').text()).toContain('2026-04');
    expect(w.get('.pe-info').text()).not.toContain('2026-03');
    if (expected === null) {
      expect(w.get('.pe-info').text()).not.toContain('送出時應收');
    } else {
      expect(w.get('.pe-info').text()).toContain(`NT$ ${expected.toLocaleString('zh-TW')}`);
    }
    expect(amount.element.value).toBe('4200');
    expect(w.emitted('conflict')).toEqual([[refusal]]);
    expect(w.emitted('confirmed')).toBeUndefined();
    expect(global.fetch).toHaveBeenCalledTimes(1);
    const body = JSON.parse(global.fetch.mock.calls[0][1].body);
    expect(body).toMatchObject({ payment_date: '2026-04-04', amount: 4200, billing_period: '2026-03' });
    expect(body).not.toHaveProperty('invoice_id');

    if (expected === 0 || expected === null) {
      expect(w.get('button[type="submit"]').element.disabled).toBe(true);
      expect(saveNext.element.disabled).toBe(true);
      expect(w.find('[data-testid="pe-amount-ack"]').exists()).toBe(false);
      await w.get('form').trigger('submit');
      expect(global.fetch).toHaveBeenCalledTimes(1);
      await date.setValue('2026-03-31');
      expect(w.get('.pe-info').text()).toContain('2026-03');
      expect(w.find('.pe-error').exists()).toBe(false);
      expect(saveNext.element.disabled).toBe(false);
      expect(amount.element.value).toBe('4200');
    } else {
      if (expected !== 4200) {
        expect(saveNext.element.disabled).toBe(true);
        await w.get('form').trigger('submit');
        expect(global.fetch).toHaveBeenCalledTimes(1);
        await amount.setValue(String(expected));
      }
      expect(w.get('[data-testid="pe-amount-mismatch"]').text()).toContain('應收期別從 2026-03 更新為 2026-04');
      await saveNext.trigger('click');
      expect(global.fetch).toHaveBeenCalledTimes(1);
      await w.get('[data-testid="pe-amount-ack"]').setValue(true);
      global.fetch.mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ report_id: 902, status: 'pending' }) });
      await saveNext.trigger('click');
      await flushPromises();
      expect(JSON.parse(global.fetch.mock.calls[1][1].body)).toEqual({ ...body, amount: expected, billing_period: '2026-04' });
      expect(w.emitted('confirmed')).toEqual([[{ report_id: 902, status: 'pending', save_and_next: true }]]);
    }
  } finally { w.unmount(); }
});

// PR4217: real child + each navigation consumer.
it.each(['accounting ledger', 'ledger inside collection'])('keeps mismatched pending-report guidance and the entered amount in the %s', async (owner) => {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic-token', user: { role: 'director' } }));
  const row = { id: 901, student_id: 11, student_name: 'Synthetic fixture', subject: 'Synthetic subject',
    schedule_mode: 'count', payment_status: 'unpaid', alert_type: 'unpaid', charge: 8800, outstanding: 8800,
    paid_amount: 0, paid: false, stop: false, remaining_sessions: 8,
    payable_status: 'invoiced', payable_amount: 8800, payable_outstanding: 8800, payable_invoice_id: 902 };
  const payload = { summary: {}, student: { name: row.student_name }, scope: { student_class_id: 901 },
    courses: [row], receipts: [], anomalies: [], invoices: [{ id: 902, student_class_id: 901,
      total_amount: 8800, outstanding_amount: 8800, calculated_applied_amount: 0, status: 'unpaid', payments: [] }] };
  let refused = false;
  global.fetch = vi.fn(async (url) => {
    const path = String(url);
    if (path.includes('/payment-reports/director-record')) {
      refused = true;
      return { ok: false, status: 422, json: async () => ({ code: 'pending_report_exists', report_id: 903, reported_amount: 8000 }) };
    }
    const currentRow = refused ? { ...row, payment_status: 'pending_report', latest_payment_report_id: 903 } : row;
    const currentLedger = refused ? { ...payload, courses: [currentRow], receipts: [
      { report_id: 903, student_class_id: 901, status: 'pending', amount: 8000, payment_date: '2026-10-01' },
    ] } : payload;
    return { ok: true, status: 200, json: async () => path.includes('/accounting/ledger') ? currentLedger : path.includes('/alerts/tuition') ? [currentRow] : [] };
  });
  const stubs = { MonthlyBillingReview: true, MonthlyDraftsPanel: true, PaymentSlipModal: true, ReceiptModal: true,
    AccountingLedgerModal: owner === 'ledger inside collection' ? false : true };
  const w = owner === 'ledger inside collection'
    ? portalMount(TuitionCollectionPage, { props: { branchId: 1, initialTab: 'all' }, global: { renderStubDefaultSlot: true, stubs: { ...stubs, teleport: true } } })
    : portalMount(AccountingLedgerModal, { props: { show: true, studentClassId: 901, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
  try {
    await flushPromises();
    if (owner === 'ledger inside collection') {
      await w.find('[data-testid="bill-name-c901"]').trigger('click'); // F-5: the student list opens the drawer
      await flushPromises();
    }
    const frame = owner === 'ledger inside collection' ? w.findComponent(AccountingLedgerModal) : w;
    await frame.find('[data-testid="contract-record"]').trigger('click');
    const entryComponent = frame.findComponent(PaymentEntryModal);
    const entry = { props: (name) => entryComponent.props(name), find: (selector) => w.find(selector), text: () => w.text() }; // the form renders in a portal
    await entry.find('input[type="number"]').setValue(8800);
    await entry.find('form').trigger('submit');
    await flushPromises();
    expect(entry.props('show')).toBe(true);
    expect(entry.text()).toContain('請先「確認入帳」或「退回」');
    expect(entry.find('input[type="number"]').element.value).toBe('8800');
    expect(w.text()).not.toContain('請按確認入帳，不要重複送出');
    expect(global.fetch.mock.calls.filter(([url]) => String(url).includes('/director-record'))).toHaveLength(1);
    expect(global.fetch.mock.calls.some(([url]) => /payment-reports\/\d+\/confirm/.test(String(url)))).toBe(false);
    const readPath = '/accounting/ledger';
    expect(global.fetch.mock.calls.filter(([url]) => String(url).includes(readPath))).toHaveLength(2);
    await entry.find('button.ghost').trigger('click');
    await flushPromises();
    expect(frame.find('[data-testid="contract-confirm"]').exists()).toBe(true);
    if (owner === 'ledger inside collection') {
      expect(global.fetch.mock.calls.filter(([url]) => String(url).includes('/alerts/tuition'))).toHaveLength(2);
      await frame.find('button[aria-label="關閉學生帳務"]').trigger('click');
      await flushPromises();
      expect(w.find('[data-testid="bill-action-c901"]').text()).toBe('確認入帳');
    }
  } finally { w.unmount(); }
});
