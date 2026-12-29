// 帳務重整 §3: a 要先處理 step that needs HQ has its own button; the copy never says just 「請聯絡總部」.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import AccountingLedgerModal from '../AccountingLedgerModal.vue';

afterEach(() => vi.unstubAllGlobals());

describe('學生帳務 · 要總部處理的項目', () => {
  it('shows repeated package-close guidance once while each course retains its own referral', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const shared = { subject: '合成數學', package_id: 81, start_date: '2026-11-01' };
    const ledger = {
      summary: {}, scope: { student_class_id: 91 }, student: { id: 55, name: '合成學生', campus_id: 1 },
      courses: [{ ...shared, id: 91 }, { ...shared, id: 92 }, { ...shared, id: 93, package_id: 82 }],
      invoices: [], receipts: [], anomalies: [],
    };
    const fetchMock = vi.fn(async () => ({ ok: true, status: 200, json: async () => ledger }));
    vi.stubGlobal('fetch', fetchMock);
    const wrapper = mount(AccountingLedgerModal, {
      props: {
        show: true, studentClassId: 91, branchId: 1, canReportPackageClose: true,
        rowActions: { 93: { settleBlockedReason: '這個方案有另一項核對條件。' } },
      },
      global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } },
    });
    try {
      await flushPromises();
      expect(wrapper.findAll('[data-testid="ledger-shared-package-close"]')).toHaveLength(1);
      const notice = wrapper.get('[data-testid="ledger-shared-package-close"]');
      expect(notice.text()).toContain('共用方案須整包核對');
      const course = (id) => wrapper.get(`[data-testid="contract-card-${id}"]`);
      for (const id of [91, 92]) {
        expect(course(id).find('[data-testid="contract-package-close"]').exists()).toBe(false);
        const packageLabels = course(id).findAll('[data-testid="contract-pill"], [data-testid="contract-shared-close-marker"]');
        expect(packageLabels.filter((label) => label.text() === '共用方案')).toHaveLength(1);
        expect(course(id).get('[data-testid="contract-toggle"]').attributes('aria-describedby')).toBe(notice.attributes('id'));
        expect(course(id).get('[data-testid="contract-package-close-review"]').attributes('aria-describedby'))
          .toBe(notice.attributes('id'));
      }
      expect(course(93).get('[data-testid="contract-package-close"]').text()).toBe('這個方案有另一項核對條件。');
      await course(92).get('[data-testid="contract-package-close-review"]').trigger('click');
      expect(wrapper.emitted('report-package-close')).toEqual([[{ branchId: 1, studentId: 55, courseId: 92, packageId: 81 }]]);
      expect(fetchMock.mock.calls.every(([, opts]) => !opts?.method || opts.method === 'GET')).toBe(true);
    } finally { wrapper.unmount(); }
  });

  it('historical bills stay readable and cannot offer correction, withdrawal, overpay or zero-bill writes', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const base = { historical_course_missing: true, student_class_id: 7, can_direct_void: true, can_exception_void: true, can_correct: true };
    const ledger = { summary: { overpaid_total: 600 }, scope: { student_class_id: 1 }, student: { id: 55, name: '合成學生' }, courses: [], receipts: [], anomalies: [],
      invoices: [{ ...base, id: 8, status: 'paid', total_amount: 4400, calculated_applied_amount: 4400, outstanding_amount: 0,
        payments: [{ id: 2, amount: 5000, unapplied_amount: 600, application_status: 'overpayment_pending_review', report_id: 9 }], reports: [] },
      { ...base, id: 10, status: 'paid', total_amount: 0, paid_amount: 0, calculated_applied_amount: 0, outstanding_amount: 0, payments: [], reports: [{ report_id: 10, status: 'confirmed' }] }] };
    const fetchMock = vi.fn(async () => ({ ok: true, status: 200, json: async () => ledger }));
    vi.stubGlobal('fetch', fetchMock);
    const sent = [];
    const onReport = (e) => sent.push(e.detail);
    window.addEventListener('alltrue-open-bug-report', onReport);
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    try {
      await flushPromises();
      expect(w.get('[data-testid="ledger-historical-8"]').text()).toContain('原課程已移除');
      expect(w.text()).toContain('4,400');
      expect(w.text()).toContain('多收');
      expect(w.text()).not.toContain('沒有對應的收款');
      expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]')).toHaveLength(0);
      expect(w.findAll('button.ledger-action--warning')).toHaveLength(0);
      expect(w.find('[data-testid="ledger-correct-8"]').exists()).toBe(false);
      expect(w.find('[data-testid="ledger-correct-10"]').exists()).toBe(false);
      expect(w.text()).not.toContain('按「撤銷');
      expect(w.findAll('[data-testid="ledger-exception-report"]')).toHaveLength(2);
      await w.findAll('[data-testid="ledger-exception-report"]')[1].trigger('click');
      expect(sent).toHaveLength(1);
      expect(sent[0].relatedReference).toContain('帳單ID 10');
      expect(sent[0].relatedReference).toContain('課程ID 7');
      expect(sent[0].relatedReference).toContain('收據ID 10');
      expect(sent[0].description).toContain('0 元帳單需核對');
      expect(sent[0].description).not.toContain('undefined');
      expect(sent[0].description).not.toContain('沒有可撤銷的收款');
      expect(fetchMock.mock.calls.every(([, opts]) => !opts?.method || opts.method === 'GET')).toBe(true);
    } finally { window.removeEventListener('alltrue-open-bug-report', onReport); w.unmount(); }
  });

  it.each([false, true])('historical invoice/report links veto generic void anomalies (payment link=%s)', async (paymentLink) => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const ledger = { summary: {}, scope: { student_class_id: 1 }, student: { id: 55, name: '合成學生' }, courses: [], receipts: [],
      invoices: [{ id: 8, student_class_id: 7, historical_course_missing: true, status: 'paid', total_amount: 4400, payments: paymentLink ? [{ report_id: 9, amount: 4400 }] : [] }],
      anomalies: ['receipt_without_payment', 'confirmed_receipt_without_payment'].map(code => ({ code, message: '已確認收據缺少收款紀錄。',
        invoice_id: paymentLink ? 999 : 8, student_class_id: 1, report_id: 9, action: { type: 'void_report', report_id: 9 } })) };
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, json: async () => ledger })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    try {
      await flushPromises();
      expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]')).toHaveLength(0);
      expect(w.findAll('[data-testid="ledger-exception-report"]')).toHaveLength(1);
      expect(w.text()).not.toContain('按「撤銷收據」');
      expect(w.text()).not.toContain('相關收據可撤銷');
    } finally { w.unmount(); }
  });

  it.each(['manual_only', 'manual_first', 'manual_last'])('in-app #576: %s keeps one HQ action and no impossible withdrawal', async (order) => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const manual = { code: 'receipt_without_invoice', severity: 'warning', message: '原課程不在本學生帳務中，請按「回報給總部」核對收據歸屬。',
      report_id: 9, student_class_id: 7, action: { type: 'manual_review', label: '回報給總部核對收據' } };
    const sibling = { ...manual, code: 'confirmed_receipt_without_payment' };
    const stale = { ...sibling, action: { type: 'void_report', report_id: 9 } };
    const ledger = { summary: {}, scope: { student_class_id: 1 }, student: { id: 55, name: '合成學生' }, invoices: [], receipts: [],
      anomalies: order === 'manual_only' ? [manual, sibling] : order === 'manual_first' ? [manual, stale] : [stale, manual] };
    const fetchMock = vi.fn(async () => ({ ok: true, status: 200, json: async () => ledger }));
    vi.stubGlobal('fetch', fetchMock);
    const sent = [];
    const onReport = (e) => sent.push(e.detail);
    window.addEventListener('alltrue-open-bug-report', onReport);
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    try {
      await flushPromises();
      expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]')).toHaveLength(0);
      expect(w.text()).toContain(manual.message);
      expect(w.text()).not.toContain('按「撤銷收據」');
      expect(w.text()).not.toContain('相關收據可撤銷');
      expect(w.findAll('[data-testid="ledger-exception-report"]')).toHaveLength(1);
      await w.get('[data-testid="ledger-exception-report"]').trigger('click');
      expect(sent).toHaveLength(1);
      expect(sent[0].relatedReference).toContain('收據ID 9');
      expect(fetchMock.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
    } finally {
      window.removeEventListener('alltrue-open-bug-report', onReport);
      w.unmount();
    }
  });

  it('a receipt that does not match a bill offers 回報給總部 beside 撤銷收據, prefilled with the receipt id', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const ledger = {
      summary: {}, scope: { student_class_id: 1 }, student: { id: 55, name: '合成學生' }, invoices: [], receipts: [],
      anomalies: [{ code: 'receipt_without_invoice', severity: 'warning', message: 'm', report_id: 9, invoice_id: null, student_class_id: 1, action: { type: 'void_report', report_id: 9 } }],
    };
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, json: async () => ledger })));
    const sent = [];
    const onReport = (e) => sent.push(e.detail);
    window.addEventListener('alltrue-open-bug-report', onReport);
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    try {
      await flushPromises();
      expect(w.find('[data-testid="ledger-exception-hint"]').text()).toContain('按「回報給總部」');
      expect(w.text()).not.toContain('請聯絡總部');
      expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]')).toHaveLength(1); // 撤銷收據 stays
      await w.get('[data-testid="ledger-exception-report"]').trigger('click');
      expect(sent).toHaveLength(1);
      expect(sent[0].relatedReference).toContain('收據ID 9');
      expect(sent[0].description).not.toContain('沒有可撤銷的收款');
    } finally {
      window.removeEventListener('alltrue-open-bug-report', onReport);
      w.unmount();
    }
  });

  it('in-app #669 / #6217: historical course overpayment deduplicates cards, hides impossible actions, and prefills clear numbers', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const ledger = {
      summary: { overpaid_total: 4000 },
      scope: { student_class_id: 1 },
      student: { id: 55, name: '合成王小明' },
      courses: [],
      receipts: [],
      invoices: [
        {
          id: 7301, student_class_id: 7299, historical_course_missing: true, status: 'paid',
          total_amount: 4000, paid_amount: 8000, calculated_applied_amount: 4000, overpaid_amount: 4000, outstanding_amount: 0,
          payments: [{ id: 9001, amount: 8000, applied_amount: 4000, unapplied_amount: 4000, application_status: 'partially_applied', report_id: 8001 }],
          reports: [],
        },
        {
          id: 7302, student_class_id: 7298, historical_course_missing: true, status: 'paid',
          total_amount: 0, paid_amount: 2000, calculated_applied_amount: 0, overpaid_amount: 2000, outstanding_amount: 0,
          payments: [{ id: 9002, amount: 2000, applied_amount: 0, unapplied_amount: 2000, application_status: 'overpayment_pending_review', report_id: 8002 }],
          reports: [],
        },
        {
          id: 7303, student_class_id: 7297, historical_course_missing: true, status: 'paid',
          total_amount: 4000, paid_amount: 6000, calculated_applied_amount: 4000, overpaid_amount: 2000, outstanding_amount: 0,
          // Applied receipt 8003 + unlinked cash overpay: must NOT misattribute 8003 to the overpayment.
          payments: [
            { id: 9003, amount: 4000, applied_amount: 4000, unapplied_amount: 0, application_status: 'applied', report_id: 8003 },
            { id: 9004, amount: 2000, applied_amount: 0, unapplied_amount: 2000, application_status: 'overpayment_pending_review', report_id: null },
          ],
          reports: [],
        },
      ],
      anomalies: [
        // Legacy server wording on partial overpay without report_id: frontend should still hide dead advice and resolve unique receipt 8001.
        { code: 'overpayment_pending_review', severity: 'critical', message: '同一張帳單的收款超過應收金額，多出的部分請撤銷或轉到其他帳單。', invoice_id: 7301, student_class_id: 7299, report_id: null },
        // Full overpay with both invoice anomaly and payment row must render ONE card, not two.
        { code: 'overpayment_pending_review', severity: 'critical', message: '原課程已移除，這張帳單收款超過應收金額，多出 NT$ 2,000，無法在這裡撤銷或轉移。請按「回報給總部」核對這筆多收。', invoice_id: 7302, student_class_id: 7298, report_id: 8002, action: { type: 'manual_review', label: '回報給總部核對多收', report_id: 8002 } },
        // Applied receipt + unlinked overpay: report_id must stay omitted.
        { code: 'overpayment_pending_review', severity: 'critical', message: '原課程已移除，這張帳單收款超過應收金額，多出 NT$ 2,000，無法在這裡撤銷或轉移。請按「回報給總部」核對這筆多收。', invoice_id: 7303, student_class_id: 7297, report_id: null, action: { type: 'manual_review', label: '回報給總部核對多收' } },
      ],
    };
    const fetchMock = vi.fn(async () => ({ ok: true, status: 200, json: async () => ledger }));
    vi.stubGlobal('fetch', fetchMock);
    const sent = [];
    const onReport = (e) => sent.push(e.detail);
    window.addEventListener('alltrue-open-bug-report', onReport);
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1, branchId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    try {
      await flushPromises();
      expect(w.text()).not.toContain('撤銷或轉到其他帳單');
      expect(w.findAll('button.ledger-action--danger, button[data-ledger-action="danger"]')).toHaveLength(0);
      await w.get('[data-testid="ledger-exceptions-more"]').trigger('click');
      const buttons = w.findAll('[data-testid="ledger-exception-report"]');
      expect(buttons).toHaveLength(3); // exactly one per invoice, never duplicated for full overpay
      await buttons[0].trigger('click');
      expect(sent).toHaveLength(1);
      expect(sent[0].relatedReference).toBe('學生ID 55 / 帳單ID 7301 / 課程ID 7299 / 收據ID 8001');
      expect(sent[0].description).toContain('收款超過帳單應收金額（overpayment_pending_review）');
      expect(sent[0].description).toContain('應收 4000、已沖抵 4000、多收 4000');
      expect(sent[0].description).not.toContain('沒有記進帳單');
      expect(sent[0].description).not.toContain('合成王小明');
      await buttons[2].trigger('click');
      expect(sent).toHaveLength(2);
      expect(sent[1].relatedReference).toBe('學生ID 55 / 帳單ID 7303 / 課程ID 7297');
      expect(sent[1].relatedReference).not.toContain('收據ID');
      expect(fetchMock.mock.calls.every(([, opts]) => !opts?.method || opts.method === 'GET')).toBe(true);
    } finally {
      window.removeEventListener('alltrue-open-bug-report', onReport);
      w.unmount();
    }
  });
});
