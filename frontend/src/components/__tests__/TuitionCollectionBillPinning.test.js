// Billing v3: a row's button opens THAT contract, never the student's first owing one.
import { describe, it, expect, vi, beforeAll, afterAll } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { toastState } from '../../composables/useToast.js';
import TuitionCollectionPage from '../../pages/TuitionCollectionPage.vue';

const row = (o) => ({ student_id: 1, student_name: '測試生', schedule_mode: 'count', remaining_sessions: 4, payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 1000, payable_amount: 1000, ...o });
const ROWS = [row({ id: 10, subject: '數學' }), row({ id: 11, subject: '英文' })];
const json = (body) => ({ ok: true, status: 200, json: () => Promise.resolve(body) });

beforeAll(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-11-05T10:00:00+08:00'));
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token', user: { role: 'director' } }));
});
afterAll(() => vi.useRealTimers());

describe('帳單 rows open the clicked contract', () => {
  it('the 2nd contract 登記收款 opens contract 11 with the record action', async () => {
    global.fetch = vi.fn((url) => Promise.resolve(json(String(url).includes('/api/v1/alerts/tuition') ? ROWS : [])));
    const w = mount(TuitionCollectionPage, {
      props: { branchId: 1 },
      global: { stubs: { MonthlyBillingReview: true, MonthlyDraftsPanel: true, PaymentSlipModal: true, ReceiptModal: true, AccountingLedgerModal: true, teleport: true } },
    });
    await flushPromises();
    await w.get('[data-testid="bill-action-c11"]').trigger('click');
    const ledger = w.findComponent({ name: 'AccountingLedgerModal' });
    expect(ledger.props('show')).toBe(true);
    expect(ledger.props('studentClassId')).toBe(11);
    expect(ledger.props('initialAction')).toBe('record');
    expect(ledger.props('sheetEntry')).toBe(true); // the right-side sheet, for that contract only
    w.unmount();
  });

  const pageWith = async (rows, ledger = {}) => {
    global.fetch = vi.fn((url) => {
      const u = String(url);
      return Promise.resolve(json(u.includes('/api/v1/alerts/tuition') ? rows : u.includes('/accounting/ledger') ? ledger : []));
    });
    const w = mount(TuitionCollectionPage, {
      props: { branchId: 1 },
      global: { stubs: { MonthlyBillingReview: true, MonthlyDraftsPanel: true, PaymentSlipModal: true, ReceiptModal: true, AccountingLedgerModal: true, teleport: true } },
    });
    await flushPromises();
    return w;
  };
  const PENDING = [row({ id: 12, subject: '國文', payment_status: 'pending_report', latest_payment_report_id: 90 })];
  const LEDGER = { courses: [{ id: 12 }], invoices: [], receipts: [{ report_id: 90, student_class_id: 12, status: 'pending', amount: 1000, payment_date: '2026-11-03', payment_method: 'cash' }] };

  it('in-app534: renewal goes to the clicked contract through the existing commercial handoff, without a write', async () => {
    const w = await pageWith([
      row({ id: 30, student_id: 7, subject: '數學', payment_status: 'renew_needed', payable_outstanding: 0 }),
      row({ id: 31, student_id: 8, subject: '英文', payment_status: 'renew_needed', payable_outstanding: 0 }),
    ]);
    const callsBefore = global.fetch.mock.calls.length;
    await w.get('[data-testid="bill-action-c31"]').trigger('click');
    expect(w.emitted('navigate')).toEqual([[{ target: 'students', studentId: 8, courseId: 31, intent: 'purchase' }]]);
    expect(w.findComponent({ name: 'AccountingLedgerModal' }).props('show')).toBe(false);
    expect(global.fetch.mock.calls.length).toBe(callsBefore);
    w.unmount();
  });

  it('in-app534: an unauthorized role cannot force a renewal navigation event', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token', user: { role: 'teacher' } }));
    const w = await pageWith([row({ id: 31, student_id: 8, payment_status: 'renew_needed', payable_outstanding: 0 })]);
    try {
      expect(w.get('[data-testid="bill-action-c31"]').text()).toBe('看帳務');
      w.findComponent({ name: 'BillList' }).vm.$emit('action', { class_id: 31, student_id: 8, src: { id: 31, student_id: 8 } }, 'renew');
      expect(w.emitted('navigate')).toBeUndefined();
    } finally {
      w.unmount();
      localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token', user: { role: 'director' } }));
    }
  });

  it('確認入帳 on a row and 退回 in its menu both open the student ledger on that contract (#6124: no quick view)', async () => {
    const w = await pageWith(PENDING, LEDGER);
    const ledger = () => w.findComponent({ name: 'AccountingLedgerModal' });
    await w.get('[data-testid="bill-action-c12"]').trigger('click');
    await flushPromises();
    expect(ledger().props('show')).toBe(true);
    expect(ledger().props('studentClassId')).toBe(12);
    ledger().vm.$emit('close');
    await flushPromises();
    w.get('[data-testid="bill-row-c12"]').findComponent({ name: 'ActionMenu' }).vm.$emit('select', 'reject');
    await flushPromises();
    expect(ledger().props('show')).toBe(true);
    expect(ledger().props('studentClassId')).toBe(12);
    w.unmount();
  });

  it('save-and-next walks the owing rows in list order and filter, and the last one closes the sheet with a toast', async () => {
    const rows = [
      row({ id: 10, subject: '數學', remaining_sessions: 4 }),
      row({ id: 11, subject: '英文', remaining_sessions: 1 }),
      row({ id: 12, student_id: 2, student_name: '另一位', subject: '國文', remaining_sessions: 2 }),
      row({ id: 13, subject: '自然', remaining_sessions: 3, payment_status: 'amount_review', amount_pending_confirmation: true }),
    ];
    const w = await pageWith(rows);
    const ledger = () => w.findComponent({ name: 'AccountingLedgerModal' });
    const visibleRows = () => w.findAll('[data-testid^="bill-row-c"]').map((row) => row.attributes('data-testid'));
    await w.get('[data-testid="bill-sort"]').setValue('remaining');
    expect(visibleRows()).toEqual(['bill-row-c11', 'bill-row-c12', 'bill-row-c13', 'bill-row-c10']);
    await w.get('[data-testid="bill-search"]').setValue('測試');
    expect(visibleRows()).toEqual(['bill-row-c11', 'bill-row-c13', 'bill-row-c10']);
    // The page rechecks owing status on save, so also verify the list's original queue.
    expect(w.getComponent({ name: 'BillList' }).vm.owingQueue(null)).toEqual([11, 10]);
    await w.get('[data-testid="bill-action-c11"]').trigger('click');
    expect(ledger().props('studentClassId')).toBe(11);
    ledger().vm.$emit('save-next');
    await flushPromises();
    expect(ledger().props('studentClassId')).toBe(10); // 12 is hidden by search and 13 is not owing
    ledger().vm.$emit('save-next');
    await flushPromises();
    expect(ledger().props('show')).toBe(false);
    expect(toastState.toasts.at(-1).title).toBe('已經是最後一筆未繳了');
    w.unmount();
  });

  it('save-and-next from a row outside the remembered 未繳 list does not jump to the top (#4923)', async () => {
    const w = await pageWith([
      row({ id: 10, subject: '數學' }),
      row({ id: 11, subject: '英文' }),
      row({ id: 13, subject: '自然', payment_status: 'amount_review', amount_pending_confirmation: true }),
    ]);
    const ledger = () => w.findComponent({ name: 'AccountingLedgerModal' });
    w.getComponent({ name: 'BillList' }).vm.$emit('action', { class_id: 13, student_id: 1, src: { id: 13, student_id: 1 } }, 'record');
    await flushPromises();
    expect(ledger().props('studentClassId')).toBe(13);
    ledger().vm.$emit('save-next');
    await flushPromises();
    expect(ledger().props('show')).toBe(false);
    expect(toastState.toasts.at(-1).title).toBe('已經是最後一筆未繳了');
    w.unmount();
  });

  it('核對 on a 需核對 row opens the student drawer on that contract', async () => {
    const w = await pageWith([row({ id: 13, subject: '自然', payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 500 })]);
    await w.get('[data-testid="bill-action-c13"]').trigger('click');
    expect(w.findComponent({ name: 'AccountingLedgerModal' }).props('studentClassId')).toBe(13);
    expect(w.findComponent({ name: 'AccountingLedgerModal' }).props('sheetEntry')).toBe(false);
    w.unmount();
  });
});
