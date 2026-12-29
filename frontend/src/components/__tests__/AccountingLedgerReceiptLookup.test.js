import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AccountingLedgerModal from '../AccountingLedgerModal.vue';

const Receipt = { props: ['show', 'reportId'], emits: ['close'], template: '<div v-if="show" data-testid="lookup-receipt">{{ reportId }}<button @click="$emit(\'close\')">關閉收據</button></div>' };
const payment = (id, reportId, status = 'confirmed', extra = {}) => ({ id, report_id: reportId, report_status: status, receipt_no: `R-${reportId}`, amount: 500, applied_amount: 500, application_status: 'applied', method: 'cash', paid_at: '2026-11-01', ...extra });
const invoice = (id, payments) => ({ id, invoice_no: `I-${id}`, student_class_id: 42, status: 'paid', total_amount: 1000, calculated_applied_amount: 1000, outstanding_amount: 0, payments });
const data = () => ({ student: { id: 5, name: '合成學生' }, scope: { student_class_id: 42 }, summary: {}, courses: [], anomalies: [], invoices: [invoice(501, [payment(71, 801), payment(72, 802)]), invoice(502, [payment(73, 803, 'pending'), payment(74, 804, 'voided', { is_void: true }), payment(75, null)])], receipts: [] });

async function open({ role = 'director', payload = data(), action = 'documents', realContracts = false } = {}) {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic', user: { role } }));
  const fetchMock = vi.fn(async (url) => ({ ok: true, status: 200, json: async () => String(url).startsWith('/api/v1/accounting/ledger') ? payload : { data: [] } }));
  vi.stubGlobal('fetch', fetchMock);
  const wrapper = mount(AccountingLedgerModal, { attachTo: document.body, props: { show: true, studentClassId: 42, branchId: 7, initialAction: action }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true, BillingNotesPanel: true, ReceiptModal: Receipt, ContractCard: !realContracts } } });
  await flushPromises();
  return { wrapper, fetchMock };
}

afterEach(() => { vi.unstubAllGlobals(); localStorage.clear(); document.body.innerHTML = ''; });

describe('#4148 bill-linked receipt lookup', () => {
  it('keeps unpaid bills compact until their dates or notes are requested (#572)', async () => {
    const payload = data();
    payload.invoices = [501, 502, 503].map(id => ({ ...invoice(id, []), status: 'unpaid', outstanding_amount: 1000, calculated_applied_amount: 0 }));
    const { wrapper: w, fetchMock } = await open({ payload });
    try {
      expect(w.findAll('[data-testid^="ledger-invoice-toggle-"]')).toHaveLength(3);
      expect(w.findAll('.ledger-detail-row')).toHaveLength(0);
      expect(w.find('[data-testid="ledger-fold-receipts"]').exists()).toBe(false);
      const toggle = w.get('[data-testid="ledger-invoice-toggle-502"]');
      await toggle.trigger('click');
      await flushPromises();
      expect(w.findAll('.ledger-detail-row')).toHaveLength(1);
      expect(w.get('[data-testid="ledger-invoice-payments-502"]').text()).toContain('尚無收款紀錄');
      await toggle.trigger('click');
      expect(w.findAll('.ledger-detail-row')).toHaveLength(0);
      expect(fetchMock.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
    } finally { w.unmount(); }
  });

  it('never offers empty disclosures, and focuses the existing receipts without a bill (#572)', async () => {
    const payload = { ...data(), invoices: [] };
    const blank = await open({ payload });
    try {
      expect(blank.wrapper.find('button[data-testid^="ledger-fold-"]').exists()).toBe(false);
      expect(blank.wrapper.text()).toContain('還沒開帳單，也沒收款');
    } finally { blank.wrapper.unmount(); }
    payload.receipts = [{ report_id: 800, student_class_id: 42, status: 'confirmed', amount: 1000 }];
    const { wrapper: w } = await open({ payload });
    try {
      expect(w.find('button[data-testid="ledger-fold-invoices"]').exists()).toBe(false);
      expect(document.activeElement).toBe(w.get('[data-testid="ledger-fold-receipts"]').element);
      await w.get('[data-testid="ledger-receipt-view-800"]').trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('800');
    } finally { w.unmount(); }
  });
  it('keeps the other-records control available when there are only voided receipts (#572)', async () => {
    const payload = { ...data(), invoices: [], receipts: [{ report_id: 811, student_class_id: 42, status: 'voided', amount: 1000 }] };
    const { wrapper: w } = await open({ payload });
    try {
      const fold = w.get('[data-testid="ledger-fold-receipts"]');
      const region = w.get('#' + fold.attributes('aria-controls'));
      const toggle = region.get('[data-testid="ledger-other-receipts-toggle"]');
      expect(region.findAll('.ledger-receipt')).toHaveLength(0);
      await toggle.trigger('click');
      expect(region.findAll('.ledger-receipt')).toHaveLength(1);
      expect(region.find('[data-testid="ledger-receipt-view-811"]').exists()).toBe(false);
    } finally { w.unmount(); }
  });

  it('uses the selected package when only another subject has a receipt, never an unrelated course (#572)', async () => {
    const payload = { ...data(), invoices: [], courses: [{ id: 42, package_id: 8 }, { id: 43, package_id: 8 }] };
    payload.receipts = [{ report_id: 810, student_class_id: 43, status: 'confirmed', amount: 1000 }];
    const { wrapper: w } = await open({ payload });
    try {
      expect(w.find('[data-testid="ledger-target-empty"]').exists()).toBe(false);
      expect(document.activeElement).toBe(w.get('[data-testid="ledger-fold-receipts"]').element);
    } finally { w.unmount(); }
    payload.receipts[0].student_class_id = 44;
    const foreign = await open({ payload });
    try {
      expect(foreign.wrapper.get('[data-testid="ledger-target-empty"]').text()).toContain('這門課沒有帳單和收款');
      expect(foreign.wrapper.get('[data-testid="ledger-foreign-receipts"]').text()).toContain('其他課程');
      expect(document.activeElement).not.toBe(foreign.wrapper.get('[data-testid="ledger-fold-receipts"]').element);
    } finally { foreign.wrapper.unmount(); }
  });

  it('shows both equal-amount payments of their own invoice, opening the exact server-linked report without coverage or business writes', async () => {
    const payload = data();
    payload.invoices[0].outstanding_amount = 1000;
    payload.invoices[0].total_amount = 2000;
    const { wrapper: w, fetchMock } = await open({ payload });
    try {
      expect(w.get('[data-testid="ledger-fold-invoices"]').attributes('aria-expanded')).toBe('true');
      const first = w.get('[data-testid="ledger-invoice-payments-501"]');
      expect(first.findAll('[data-testid^="ledger-payment-receipt-"]').map((b) => b.attributes('data-testid'))).toEqual(['ledger-payment-receipt-71', 'ledger-payment-receipt-72']);
      expect(w.get('[data-testid="ledger-invoice-payments-502"]').findAll('[data-testid^="ledger-payment-receipt-"]')).toHaveLength(0);
      await first.get('[data-testid="ledger-payment-receipt-72"]').trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('802');
      await w.get('[data-testid="lookup-receipt"] button').trigger('click');
      expect(w.find('[data-testid="lookup-receipt"]').exists()).toBe(false);
      expect(first.isVisible()).toBe(true);
      expect(fetchMock.mock.calls.filter(([u]) => String(u).startsWith('/api/v1/accounting/ledger?'))).toHaveLength(1);
      expect(fetchMock.mock.calls.filter(([u]) => /\/api\/v1\/invoices\//.test(String(u)))).toEqual([]);
      expect(fetchMock.mock.calls.every(([, o]) => !o?.method || o.method === 'GET')).toBe(true);
    } finally { w.unmount(); }
  });

  it('keeps exact receipt actions while avoiding repeated facts only beside the expanded matching invoice', async () => {
    const payload = data();
    payload.can_reassign_receipt = true;
    payload.invoices[1].payments.push(payload.invoices[0].payments.pop());
    payload.receipts = [
      { report_id: 801, invoice_id: 501, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed', note: '核對備註' },
      { report_id: 802, invoice_id: 502, payment_id: 72, student_class_id: 42, amount: 500, payment_date: '2026-11-03', payment_method: 'cash', status: 'confirmed' },
    ];
    const { wrapper: w, fetchMock } = await open({ payload });
    try {
      expect(w.get('[data-testid="ledger-fold-receipts"]').attributes('aria-expanded')).toBe('true');
      const first = w.get('[data-testid="ledger-receipt-view-801"]');
      const second = w.get('[data-testid="ledger-receipt-view-802"]');
      const repeated = () => w.find('[data-testid="ledger-receipt-repeated-801"]');
      expect(repeated().exists()).toBe(true);
      await repeated().trigger('click');
      expect(document.activeElement).toBe(w.get('[data-testid="ledger-invoice-toggle-501"]').element);
      expect(first.element.closest('.ledger-receipt').textContent).not.toContain('NT$ 500');
      expect(first.element.closest('.ledger-receipt').textContent).toContain('核對備註');
      expect(second.element.closest('.ledger-receipt').textContent).toContain('2026/11/03');
      expect(w.find('[data-testid="ledger-receipt-repeated-802"]').exists()).toBe(false);
      expect(w.get('[data-testid="ledger-receipt-move-801"]').isVisible()).toBe(true);
      await first.trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('801');
      await w.get('[data-testid="lookup-receipt"] button').trigger('click');

      await w.get('[data-testid="ledger-fold-invoices"]').trigger('click');
      expect(repeated().exists()).toBe(false);
      expect(first.element.closest('.ledger-receipt').textContent).toContain('NT$ 500');
      expect(fetchMock.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
    } finally { w.unmount(); }
  });

  it('keeps the details distinguishing two receipts paid against the same expanded invoice', async () => {
    const payload = data();
    payload.invoices[0].payments[1] = payment(72, 802, 'confirmed', { amount: 900, method: 'transfer', paid_at: '2026-11-03' });
    payload.receipts = [
      { report_id: 801, invoice_id: 501, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed' },
      { report_id: 802, invoice_id: 501, payment_id: 72, student_class_id: 42, amount: 900, payment_date: '2026-11-03', payment_method: 'transfer', status: 'confirmed' },
    ];
    const { wrapper: w } = await open({ payload });
    try {
      expect(w.findAll('[data-testid^="ledger-receipt-repeated-"]')).toHaveLength(0);
      const first = w.get('[data-testid="ledger-receipt-view-801"]');
      const second = w.get('[data-testid="ledger-receipt-view-802"]');
      expect(first.element.closest('.ledger-receipt').textContent).toMatch(/NT\$ 500.*2026\/11\/01.*現金/);
      expect(second.element.closest('.ledger-receipt').textContent).toMatch(/NT\$ 900.*2026\/11\/03.*匯款/);
      await second.trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('802');
    } finally { w.unmount(); }
  });

  it('keeps the full row when a hidden receipt also claims the same payment', async () => {
    const payload = data();
    payload.receipts = [
      { report_id: 801, invoice_id: 501, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed' },
      { report_id: 805, invoice_id: 502, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'voided' },
    ];
    const { wrapper: w } = await open({ payload });
    try {
      expect(w.find('[data-testid="ledger-receipt-view-805"]').exists()).toBe(false);
      expect(w.find('[data-testid="ledger-receipt-repeated-801"]').exists()).toBe(false);
      expect(w.get('[data-testid="ledger-receipt-view-801"]').element.closest('.ledger-receipt').textContent).toContain('NT$ 500');
    } finally { w.unmount(); }
  });

  it('distinguishes compact receipts from separate invoices of the same course', async () => {
    const payload = data();
    payload.invoices[1].payments.push(payload.invoices[0].payments.pop());
    payload.receipts = [
      { report_id: 801, invoice_id: 501, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed' },
      { report_id: 802, invoice_id: 502, payment_id: 72, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed' },
    ];
    const { wrapper: w } = await open({ payload });
    try {
      for (const [reportId, invoiceId] of [[801, 501], [802, 502]]) {
        const compact = w.get(`[data-testid="ledger-receipt-repeated-${reportId}"]`);
        expect(compact.text()).toContain(`R-${reportId}`);
        expect(compact.attributes('aria-label')).toBeUndefined();
        await compact.trigger('click');
        expect(document.activeElement).toBe(w.get(`[data-testid="ledger-invoice-toggle-${invoiceId}"]`).element);
      }
    } finally { w.unmount(); }
  });

  it.each(['', 'R-803'])('retains full details if the visible receipt number is missing or duplicated (%s)', async (receiptNo) => {
    const payload = data();
    payload.invoices[0].payments[0].receipt_no = receiptNo;
    payload.receipts = [{ report_id: 801, invoice_id: 501, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed' }];
    const { wrapper: w } = await open({ payload });
    try {
      expect(w.find('[data-testid="ledger-receipt-repeated-801"]').exists()).toBe(false);
      expect(w.get('[data-testid="ledger-receipt-view-801"]').element.closest('.ledger-receipt').textContent).toContain('NT$ 500');
    } finally { w.unmount(); }
  });

  it('keeps the full row if a second invoice references the same report', async () => {
    const payload = data();
    payload.invoices[1].payments.push(payment(76, 801));
    payload.receipts = [
      { report_id: 801, invoice_id: 501, payment_id: 71, student_class_id: 42, amount: 500, payment_date: '2026-11-01', payment_method: 'cash', status: 'confirmed' },
    ];
    const { wrapper: w } = await open({ payload });
    try {
      expect(w.get('[data-testid="ledger-receipt-view-801"]').element.closest('.ledger-receipt').textContent).toContain('NT$ 500');
      expect(w.find('[data-testid="ledger-receipt-repeated-801"]').exists()).toBe(false);
    } finally { w.unmount(); }
  });

  it('explains pending, voided and unlinked payments instead of fabricating a receipt', async () => {
    const { wrapper: w } = await open();
    try {
      const text = w.get('[data-testid="ledger-invoice-payments-502"]').text();
      expect(text).toContain('待確認入帳，尚無收據');
      expect(text).toContain('已撤銷，不提供有效收據');
      expect(text).toContain('未連結收據');
    } finally { w.unmount(); }
  });

  it('retains the director receipt capability check', async () => {
    const { wrapper: w } = await open({ role: 'teacher' });
    try { expect(w.findAll('[data-testid^="ledger-payment-receipt-"]')).toHaveLength(0); }
    finally { w.unmount(); }
  });

  it('starts with the opened contract and combined invoice, retaining other bills and the ordinary server order', async () => {
    const payload = data();
    payload.invoices.unshift({ ...invoice(503, []), student_class_id: 77 });
    payload.invoices.push({ ...invoice(504, []), student_class_id: 11, covered_student_class_ids: [11, 42] });
    for (const [action, expected] of [['documents', [501, 502, 504, 503]], [null, [503, 501, 502, 504]]]) {
      const { wrapper: w } = await open({ payload, action });
      try {
        expect(w.findAll('[data-testid^="ledger-invoice-"]').filter((r) => /^ledger-invoice-\d+$/.test(r.attributes('data-testid'))).map((r) => Number(r.attributes('data-testid').split('-').at(-1)))).toEqual(expected);
        expect(w.findAll('[data-testid="ledger-other-course"]')).toHaveLength(1);
      } finally { w.unmount(); }
    }
  });

  it('closes the previous receipt when campus changes and a new scope is refused', async () => {
    const { wrapper: w, fetchMock } = await open();
    try {
      await w.get('[data-testid="ledger-payment-receipt-71"]').trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('801');
      fetchMock.mockImplementation(async () => ({ ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) }));
      await w.setProps({ branchId: 8 }); await flushPromises();
      expect(w.find('[data-testid="lookup-receipt"]').exists()).toBe(false);
      expect(w.find('[data-testid="ledger-payment-receipt-71"]').exists()).toBe(false);
      const last = fetchMock.mock.calls.filter(([u]) => String(u).startsWith('/api/v1/accounting/ledger?')).at(-1)[0];
      expect(new URL(last, 'https://synthetic.test').searchParams.get('branch_id')).toBe('8');
    } finally { w.unmount(); }
  });

  it('keeps confirmed unbilled legacy receipts in the same document lookup', async () => {
    const payload = data();
    payload.receipts = [{ report_id: 900, invoice_id: null, student_class_id: null, amount: 200, status: 'confirmed', payment_method: 'cash' }];
    const { wrapper: w } = await open({ payload });
    try {
      await w.get('[data-testid="ledger-receipt-view-900"]').trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('900');
    } finally { w.unmount(); }
  });
});

describe('contract invoice shortcut', () => {
  function withContract(invoices) {
    return {
      ...data(),
      courses: [{ id: 42, subject: '數學', schedule_mode: 'count', paid: true }],
      invoices,
    };
  }

  async function openContractMenu(wrapper) {
    const trigger = wrapper.get('[data-testid="contract-card-42"] button[aria-haspopup="menu"]');
    await trigger.trigger('keydown', { key: 'ArrowDown' });
    await flushPromises();
    return document.querySelector('[role="menu"] [data-action="invoice-documents"]');
  }

  it('reopens the invoice fold and focuses the uniquely linked combined bill without opening a receipt or writing data', async () => {
    const related = { ...invoice(501, [payment(71, 801), payment(72, 802)]), student_class_id: 11, covered_student_class_ids: [11, 42] };
    const unrelated = { ...invoice(502, [payment(73, 803)]), student_class_id: 77 };
    const { wrapper: w, fetchMock } = await open({ payload: withContract([unrelated, related]), action: null, realContracts: true });
    try {
      await w.get('[data-testid="ledger-fold-invoices"]').trigger('click');
      const item = await openContractMenu(w);
      expect(item).not.toBeNull();
      expect(item?.textContent).toContain('查看帳單與收據');
      item.click();
      await flushPromises();
      const rowToggle = w.get('[data-testid="ledger-invoice-toggle-501"]');
      expect(rowToggle.attributes('aria-expanded')).toBe('true');
      expect(document.activeElement).toBe(rowToggle.element);
      expect(w.get('[data-testid="ledger-invoice-toggle-502"]').attributes('aria-expanded')).toBe('false');
      expect(w.find('[data-testid="lookup-receipt"]').exists()).toBe(false);
      await w.get('[data-testid="ledger-payment-receipt-72"]').trigger('click');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('802');
      expect(fetchMock.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
    } finally { w.unmount(); }
  });

  it('opens the receipt at once when the linked bill has exactly one (in-app #618)', async () => {
    const { wrapper: w, fetchMock } = await open({ payload: withContract([{ ...invoice(501, [payment(71, 801)]), student_class_id: 42 }]), action: null, realContracts: true });
    try {
      (await openContractMenu(w)).click();
      await flushPromises();
      expect(w.get('[data-testid="ledger-invoice-toggle-501"]').attributes('aria-expanded')).toBe('true');
      expect(w.get('[data-testid="lookup-receipt"]').text()).toContain('801');
      expect(fetchMock.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
    } finally { w.unmount(); }
  });

  it.each([
    ['director', [], 'no bill'],
    ['director', [invoice(501, []), invoice(502, [])], 'more than one bill'],
    ['teacher', [invoice(501, [])], 'without document permission'],
  ])('keeps the general documents entry whenever direct lookup is unavailable (%s, %s, %s)', async (role, invoices) => {
    const { wrapper: w } = await open({ role, payload: withContract(invoices), action: null, realContracts: true });
    try {
      expect(await openContractMenu(w)).toBeNull();
      expect(w.get('[data-testid="ledger-fold-invoices"]').exists()).toBe(true);
    } finally { w.unmount(); }
  });
});
