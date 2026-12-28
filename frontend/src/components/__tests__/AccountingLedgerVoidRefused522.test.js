// in-app #522: when the server refuses 撤銷收據 because the receipt sits on another bill/student, the card must
// stop offering the same dead-end button and say why and what to do instead.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import AccountingLedgerModal from '../AccountingLedgerModal.vue';

afterEach(() => vi.unstubAllGlobals());

// The reason is typed in the drawer now (no window.prompt): start the action, type, press the action button.
async function withReason(w, call, reason) {
  const done = call();
  await flushPromises();
  await w.get('[data-testid="ledger-reason-input"]').setValue(reason);
  await w.get('[data-testid="ledger-reason-submit"]').trigger('click');
  await done;
}

const REFUSAL = '這張收據綁在別位學生或別門課的帳單上，這裡不能撤銷。請聯絡總部對帳，確認收據該歸哪張帳單。';

function setup(putResponse) {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
  const ledger = {
    summary: {}, scope: { student_class_id: 1 }, student: { name: '合成學生' }, invoices: [], receipts: [],
    anomalies: [{ code: 'receipt_without_invoice', severity: 'warning', message: 'm', report_id: 9, invoice_id: null, student_class_id: 1, action: { type: 'void_report', report_id: 9 } }],
  };
  const fetchMock = vi.fn(async (url, opts = {}) => (opts.method === 'PUT' ? putResponse : { ok: true, status: 200, json: async () => ledger }));
  vi.stubGlobal('fetch', fetchMock);
  return { fetchMock, mountIt: () => mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } }) };
}

describe('學生帳務 · 撤銷收據被拒絕後', () => {
  it('replaces the void button with the reason and the next step', async () => {
    const { mountIt } = setup({ ok: false, status: 422, json: async () => ({ message: REFUSAL, code: 'void_invoice_mismatch', reason: 'invoice_other_owner' }) });
    const w = mountIt();
    await flushPromises();
    expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]').length).toBe(1); // offered before the first try
    await withReason(w, () => w.vm.voidReport(9), '收據開錯');
    await flushPromises();
    expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]').length).toBe(0); // no second dead-end click
    const refused = w.find('[data-testid="ledger-void-refused"]');
    expect(refused.exists()).toBe(true);
    expect(refused.text()).toContain('這裡不能撤銷');
    expect(refused.text()).toContain('聯絡總部');
    expect(w.find('[data-testid="ledger-action-error"]').text()).toContain('這裡不能撤銷');
  });

  it('keeps the button after a repairable 409 (retry can succeed after admin repair)', async () => {
    const { mountIt } = setup({ ok: false, status: 409, json: async () => ({ message: '這張帳單有舊的沖銷紀錄還沒對帳，請先找系統管理員處理', code: 'legacy_reversal_unreconciled' }) });
    const w = mountIt();
    await flushPromises();
    await withReason(w, () => w.vm.voidReport(9), '收據開錯');
    await flushPromises();
    expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]').length).toBe(1);
    expect(w.find('[data-testid="ledger-void-refused"]').exists()).toBe(false);
    expect(w.find('[data-testid="ledger-action-error"]').text()).toContain('系統管理員');
  });

  it('keeps the button after an unrelated failure (retry may work)', async () => {
    const { mountIt } = setup({ ok: false, status: 500, json: async () => ({ message: 'Server error' }) });
    const w = mountIt();
    await flushPromises();
    await withReason(w, () => w.vm.voidReport(9), '收據開錯');
    await flushPromises();
    expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]').length).toBe(1);
    expect(w.find('[data-testid="ledger-void-refused"]').exists()).toBe(false);
  });

  it('voiding an old month says it cannot be billed again; a bill without a month does not (#6124)', async () => {
    const w = setup({ ok: true, status: 200, json: async () => ({}) }).mountIt();
    await flushPromises();
    w.vm.voidInvoice({ id: 5, billing_period: '2020-01' }, 'direct');
    await flushPromises();
    expect(w.text()).toContain('舊月份作廢後不能自己重開');
    w.unmount();
    const other = setup({ ok: true, status: 200, json: async () => ({}) }).mountIt();
    await flushPromises();
    other.vm.voidInvoice({ id: 5, billing_period: null }, 'direct');
    await flushPromises();
    expect(other.text()).toContain('請輸入作廢原因');
    expect(other.text()).not.toContain('不能自己重開');
  });
});
