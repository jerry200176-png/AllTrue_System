import { portalMount } from './portalMount.js';
import { describe, it, expect, vi, beforeAll, afterAll } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import PaymentEntryModal from '../PaymentEntryModal.vue';
import TuitionCollectionPage from '../../pages/TuitionCollectionPage.vue';

// #3875: real modal/page + backend queue row → captured request bodies → backend/tests/Fixtures/collection_requests_3875.json
// (fails on drift; regenerate with `npx vitest run -u <this file>`), replayed by CollectionQueueRequestShapeTest.php.
const FIXTURE = '../../../../backend/tests/Fixtures/collection_requests_3875.json';
const TODAY = '2026-04-28';

const row = (over) => ({
  id: '{{course}}', student_name: '測試生', subject: '數學', schedule_mode: 'count', alert_type: 'unpaid',
  payment_status: 'unpaid', payable_status: 'invoiced', remaining_sessions: 5, ...over,
});

// Rows as GET /api/v1/alerts/tuition returns them for each scenario (fields the components read; PHP re-checks them).
const CASES = {
  item1_modal_owing_bill: { kind: 'modal', row: row({ charge: 8000, payable_amount: 3000, payable_outstanding: 3000, payable_invoice_id: '{{invoice:older}}' }) },
  item2_modal_typed_amount_on_zero_bill: { kind: 'modal', typed: 500, row: row({ charge: 6000, payable_amount: 0, payable_outstanding: 0, payable_invoice_id: '{{invoice:zero}}' }) },
  item2_modal_zero_amount_blocked: { kind: 'modal', row: row({ charge: 6000, payable_amount: 0, payable_outstanding: 0, payable_invoice_id: '{{invoice:zero}}' }) },
  item3_modal_stored_paid_owing: { kind: 'modal', row: row({ payment_status: 'partial', charge: 6000, payable_amount: 6000, payable_outstanding: 4000, payable_invoice_id: '{{invoice:paid}}' }) },
  item4_batch_newer_smaller_amount: { kind: 'batch', row: row({ charge: 1800, payable_amount: 800, payable_outstanding: 800, payable_invoice_id: '{{invoice:newer}}' }) },
};

const json = (status, body) => ({ ok: status < 300, status, json: () => Promise.resolve(body) });

async function captureModal({ row: r, typed }) {
  const sent = [];
  global.fetch = vi.fn((url, init = {}) => { sent.push(JSON.parse(init.body)); return Promise.resolve(json(200, { report_id: 1 })); });
  const wrapper = portalMount(PaymentEntryModal, { props: { show: false, row: r } });
  await wrapper.setProps({ show: true }); await nextTick();
  await wrapper.find('input[type="radio"][value="cash"]').setValue(true);
  if (typed !== undefined) await wrapper.find('input[type="number"]').setValue(typed);
  // This fixture checks the API contract after the current UI's explicit amount acknowledgement.
  if (wrapper.find('[data-testid="pe-amount-ack"]').exists()) {
    expect(sent).toEqual([]);
    await wrapper.get('[data-testid="pe-amount-ack"]').setValue(true);
  }
  await wrapper.find('form').trigger('submit');
  await flushPromises();
  const blocked = wrapper.find('.pe-error').exists() ? wrapper.find('.pe-error').text() : null;
  wrapper.unmount();
  return { endpoint: 'director-record', request: sent[0] ?? null, blocked_message: sent.length ? null : blocked };
}

async function captureBatch({ row: r }) {
  const sent = [];
  global.fetch = vi.fn((url, init = {}) => {
    const u = String(url);
    // the student list groups by student: give the synthetic queue row one (the fixture keeps the row as the backend sends it)
    if (u.includes('/api/v1/alerts/tuition')) return Promise.resolve(json(200, [{ ...r, student_id: 1 }]));
    if (u.includes('/director-record-batch')) { sent.push(JSON.parse(init.body)); return Promise.resolve(json(200, { message: 'ok', accepted: 1, results: [] })); }
    return Promise.resolve(json(200, []));
  });
  const wrapper = mount(TuitionCollectionPage, {
    props: { branchId: 1, initialTab: 'unpaid' },
    global: { stubs: { MonthlyBillingReview: true, MonthlyDraftsPanel: true, PaymentSlipModal: true, ReceiptModal: true, AccountingLedgerModal: true, DialogPortal: { template: '<div><slot /></div>' }, teleport: true } },
  });
  await flushPromises();
  // F-5: the batch starts from the student list; the 回報 fields live in the 送出前確認 dialog.
  await wrapper.find('[data-testid^="bill-pick-"]').trigger('click');
  await wrapper.find('[data-testid="bill-batch"]').trigger('click');
  await flushPromises();
  await wrapper.find('[data-testid="batch-report-fields"] select').setValue('cash');
  await wrapper.findAll('button').find((b) => b.text().includes('確認送出回報')).trigger('click');
  await flushPromises();
  wrapper.unmount();
  return { endpoint: 'director-record-batch', request: sent[0] ?? null, blocked_message: null };
}

beforeAll(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(`${TODAY}T10:00:00+08:00`));
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token' }));
  vi.spyOn(globalThis.crypto, 'randomUUID').mockReturnValue('00000000-0000-4000-8000-000000003875'); // a fixed request key keeps the fixture stable
});
afterAll(() => { vi.useRealTimers(); vi.restoreAllMocks(); });

describe('collection request fixture shared with the backend (#3875)', () => {
  it('captures what the real modal and page send for each synthetic queue row', async () => {
    const out = { _comment: 'GENERATED by frontend/src/components/__tests__/TuitionCollectionBatchInvoiceTarget.test.js — do not edit by hand (#3875).' };
    for (const [name, c] of Object.entries(CASES)) {
      out[name] = { kind: c.kind, row: c.row, typed_amount: c.typed ?? null, ...(c.kind === 'modal' ? await captureModal(c) : await captureBatch(c)) };
    }

    expect(out.item1_modal_owing_bill.request).toMatchObject({ amount: 3000, invoice_id: '{{invoice:older}}' });
    expect(out.item2_modal_zero_amount_blocked.request).toBeNull();
    expect(out.item4_batch_newer_smaller_amount.request.entries).toEqual([{ student_class_id: '{{course}}', amount: 800, invoice_id: '{{invoice:newer}}' }]);

    const text = `{\n${Object.entries(out).map(([k, v]) => `  ${JSON.stringify(k)}: ${JSON.stringify(v)}`).join(',\n')}\n}\n`;
    await expect(text).toMatchFileSnapshot(FIXTURE);
  });
});
