// In-app #398: 「登記收款」 from 課程查找 opened the student ledger and the director still had to find the card
// and click 「登記這筆」. With initialAction='record' the entry form opens for that course once the ledger has loaded;
// a course whose card would not offer 登記這筆 just shows the ledger (no new eligibility rule).
// In-app #425: the ledger also offers 查看收據 on confirmed receipt rows and 繳費單 on contract cards.
import { describe, it, expect, vi, afterEach } from 'vitest';
import {  flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import * as auth from '../../lib/authedFetch';
import { invalidateRequestScope } from '../../lib/requestScope';
import AccountingLedgerModal from '../AccountingLedgerModal.vue';
import { menuIds, expandAll, openCardMenu, menuItem, pickMenu, unfold } from './cardMenu.js';

const course = (id, extra = {}) => ({ id, subject: `科目${id}`, schedule_mode: 'count', charge: 4400, paid: false, stop: false, package_id: null, ...extra });
const inv = (id, scId) => ({ id, student_class_id: scId, status: 'unpaid', outstanding_amount: 4400, total_amount: 4400, due_date: '2026-10-01', payments: [] });

const EntryStub = { name: 'PaymentEntryModal', props: ['show', 'row', 'mode', 'placement'], template: '<div v-if="show" data-testid="entry-stub">{{ row && row.id }}</div>' };
const ReceiptStub = { name: 'ReceiptModal', props: ['show', 'reportId', 'laterLabel'], template: '<div v-if="show" data-testid="receipt-stub">{{ reportId }}|{{ laterLabel }}</div>' };
const SlipStub = { name: 'PaymentSlipModal', props: ['show', 'invoiceId', 'studentClassId'], template: '<div v-if="show" data-testid="slip-stub">{{ invoiceId }}|{{ studentClassId }}</div>' };

function mountLedger({
  courses, invoices = [], receipts = [], props = {}, role = 'director', drafts = [], realEntry = false, recordedPayment,
  userId, beforeLedger, renew,
}) {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { id: userId, role } }));
  const payload = { summary: {}, scope: { student_class_id: props.studentClassId ?? 11 }, anomalies: [], courses, invoices, receipts };
  const fetchMock = vi.fn(async (url, options) => {
    if (String(url).startsWith('/api/v1/accounting/ledger')) {
      return { ok: true, status: 200, json: async () => {
        if (beforeLedger) await beforeLedger();
        return payload;
      } };
    }
    if (String(url).startsWith('/api/v1/accounting/monthly-drafts')) {
      return { ok: true, status: 200, json: async () => ({ data: await (typeof drafts === 'function' ? drafts() : drafts) }) };
    }
    if (renew && String(url).endsWith('/renew-monthly') && options?.method === 'POST') return renew();
    if (recordedPayment && url === '/api/v1/payment-reports/director-record' && options?.method === 'POST') {
      return { ok: true, status: 200, json: async () => recordedPayment };
    }
    return { ok: false, status: 500, json: async () => ({}) };
  });
  vi.stubGlobal('fetch', fetchMock);
  return portalMount(AccountingLedgerModal, {
    attachTo: document.body,
    props: { show: true, studentClassId: 11, branchId: 1, ...props },
    global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true, PaymentEntryModal: realEntry ? false : EntryStub, ReceiptModal: ReceiptStub, PaymentSlipModal: SlipStub, ContractCard: false } },
  });
}

afterEach(() => { vi.unstubAllGlobals(); localStorage.clear(); document.body.innerHTML = ''; });

describe('學生帳務 · 右側收款面板 (sheetEntry, #4659 step 3)', () => {
  it('forwards save-next after the real payment sheet saves the current bill', async () => {
    const w = mountLedger({
      courses: [course(11)], invoices: [inv(1, 11)],
      props: { initialAction: 'record', sheetEntry: true, nextOffer: true },
      realEntry: true,
      recordedPayment: { report_id: 5, status: 'confirmed' },
    });
    try {
      await flushPromises();
      const saveNext = document.body.querySelector('[data-testid="pe-save-next"]');
      expect(saveNext).toBeInstanceOf(HTMLButtonElement);
      expect(saveNext.disabled).toBe(false);
      saveNext.click();
      await flushPromises();

      expect(w.emitted('save-next')).toEqual([[]]);
      expect(w.emitted('close')).toBeUndefined();
    } finally {
      w.unmount();
    }
  });

  it('offers the next confirmation while the optional renewal draft read is still pending', async () => {
    let releaseDrafts;
    const drafts = new Promise((resolve) => { releaseDrafts = resolve; });
    const receipts = [];
    const w = mountLedger({ courses: [course(11), course(12)], invoices: [inv(1, 11)], receipts, drafts,
      props: { initialAction: 'record', sheetEntry: true } });
    try {
      await flushPromises();
      receipts.push({ report_id: 5, student_class_id: 11, status: 'pending', amount: 4400 });
      w.getComponent(EntryStub).vm.$emit('confirmed', { report_id: 5, status: 'pending' });
      await flushPromises();
      expect(document.body.querySelector('[data-testid="ledger-recorded-confirm"]')?.textContent).toContain('現在確認入帳');
    } finally {
      releaseDrafts([]);
      await flushPromises();
      w.unmount();
    }
  });

  it('opens the exact still-unbilled priced count contract from the direct action', async () => {
    const w = mountLedger({ courses: [course(11)], props: { initialAction: 'record-unbilled', sheetEntry: true } });
    await flushPromises();
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('11');
    w.unmount();
  });

  it.each([
    ['unpriced', { charge: 0, current_contract_rate_positive: true }, [], 'director'],
    ['shared', { package_id: 8, in_package: true }, [], 'director'],
    ['monthly', { schedule_mode: 'date' }, [], 'director'],
    ['stopped', { stop: true }, [], 'director'],
    ['outdated', {}, [inv(1, 11)], 'director'],
    ['non-director', {}, [], 'teacher'],
  ])('does not open the direct entry if the current ledger is %s', async (_shape, terms, invoices, role) => {
    const w = mountLedger({ courses: [course(11, terms)], invoices, role, props: { initialAction: 'record-unbilled', sheetEntry: true } });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.get('[data-testid="ledger-sheet"]').isVisible()).toBe(true);
    expect(w.get('[data-testid="ledger-initial-action-note"]').text()).toContain('請先核對');
    w.unmount();
  });

  it('shows only the entry sheet (ledger hidden), and saving closes it and refreshes the list', async () => {
    const w = mountLedger({ courses: [course(11)], invoices: [inv(1, 11)], props: { initialAction: 'record', sheetEntry: true } });
    await flushPromises();
    expect(w.getComponent(EntryStub).props('placement')).toBe('right');
    expect(w.get('[data-testid="ledger-sheet"]').isVisible()).toBe(false);
    w.getComponent(EntryStub).vm.$emit('confirmed', { report_id: 5, status: 'pending' });
    await flushPromises();
    expect(w.emitted('changed')).toHaveLength(1);
    expect(w.emitted('close')).toHaveLength(1);
    w.unmount();
  });

  it('passes the bill\'s cycle range to the entry form (in-app #514)', async () => {
    const bill = { ...inv(1, 11), billing_period: '2026-05', period_start: '2026-04-29', period_end: '2026-05-27' };
    const w = mountLedger({ courses: [course(11)], invoices: [bill], props: { initialAction: 'record', sheetEntry: true } });
    await flushPromises();
    expect(w.getComponent(EntryStub).props('row')).toMatchObject({ billing_period: '2026-05', billing_period_start: '2026-04-29', billing_period_end: '2026-05-27' });
    w.unmount();
  });

  it('cancelling the sheet closes everything', async () => {
    const w = mountLedger({ courses: [course(11)], invoices: [inv(1, 11)], props: { initialAction: 'record', sheetEntry: true } });
    await flushPromises();
    w.getComponent(EntryStub).vm.$emit('close');
    expect(w.emitted('close')).toHaveLength(1);
    w.unmount();
  });

  it('another row\'s 登記收款 while the sheet is open re-arms it for that course (no dead sheet)', async () => {
    const w = mountLedger({ courses: [course(11), course(12)], invoices: [inv(1, 11), inv(2, 12)], props: { initialAction: 'record', sheetEntry: true } });
    await flushPromises();
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('11');
    await w.setProps({ studentClassId: 12 });
    await flushPromises();
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('12');
    expect(w.get('[data-testid="ledger-sheet"]').isVisible()).toBe(false);
    w.unmount();
  });

  it('a 補登收款 blocked by a confirmed report after a conflict shows the visible ledger with the reason', async () => {
    const receipts = [];
    const w = mountLedger({ courses: [course(11)], invoices: [inv(1, 11)], receipts, props: { initialAction: 'record', sheetEntry: true } });
    await flushPromises();
    w.vm.$.setupState.openEntry(course(11), 'legacy-backfill');
    await flushPromises();
    receipts.push({ report_id: 5, student_class_id: 11, status: 'confirmed', amount: 4400 });
    w.getComponent(EntryStub).vm.$emit('conflict');
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.get('[data-testid="ledger-sheet"]').isVisible()).toBe(true);
    expect(w.get('[data-testid="ledger-initial-action-note"]').exists()).toBe(true);
    w.unmount();
  });

  it('shows a loading sheet while the ledger loads, and the ledger itself if it never answers', async () => {
    vi.useFakeTimers();
    try {
      const w = mountLedger({ courses: [course(11)], invoices: [inv(1, 11)], props: { initialAction: 'record', sheetEntry: true } });
      vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
      await w.setProps({ studentClassId: 12 });
      expect(document.body.querySelector('[data-testid="ledger-sheet-loading"]')).not.toBeNull();
      await vi.advanceTimersByTimeAsync(10_100);
      expect(w.get('[data-testid="ledger-sheet"]').isVisible()).toBe(true);
      expect(document.body.querySelector('[data-testid="ledger-sheet-loading"]')).toBeNull();
      w.unmount();
    } finally { vi.useRealTimers(); }
  });

  it('a blocked course falls back to the visible ledger with the reason', async () => {
    const w = mountLedger({ courses: [course(11, { class_type: 'tutoring' })], invoices: [inv(1, 11)], props: { initialAction: 'record', sheetEntry: true } });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.get('[data-testid="ledger-sheet"]').isVisible()).toBe(true);
    expect(w.get('[data-testid="ledger-initial-action-note"]').text()).toContain('輔導課不用繳費');
    w.unmount();
  });
});

describe('學生帳務 · 從課程查找直接登記 (in-app #398)', () => {
  it('a tutoring course with a stale paid flag still explains that no payment is required', async () => {
    const w = mountLedger({ courses: [course(11, { class_type: 'tutoring', paid: true })], invoices: [inv(1, 11)], props: { initialAction: 'record' } });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.get('[data-testid="ledger-initial-action-note"]').text()).toContain('輔導課不用繳費');
    w.unmount();
  });

  it('a legacy paid flag keeps its explicit backfill choice instead of opening the ordinary record form', async () => {
    const w = mountLedger({ courses: [course(11, { paid: true })], invoices: [inv(1, 11)], props: { initialAction: 'record' } });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.get('[data-testid="ledger-initial-action-note"]').text()).toContain('舊資料標記已收');
    expect(w.find('[data-testid="ledger-sticky-pay"]').exists()).toBe(false);
    await pickMenu(w, 'legacy-backfill');
    expect(w.getComponent(EntryStub).props('mode')).toBe('legacy-backfill');
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('11');
    w.unmount();
  });

  it.each([[true, false], [false, true], [undefined, false]])('real backfill form preserves the ledger rate flag %s and shows the zero-fee hint=%s (#4990)', async (ratePositive, hint) => {
    const w = mountLedger({
      courses: [course(11, { paid: true, charge: 0, current_contract_charge: 0, current_contract_rate_positive: ratePositive })],
      props: { initialAction: 'legacy-backfill' }, realEntry: true,
    });
    try {
      await flushPromises();
      expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
      expect(document.body.querySelector('[data-testid="payment-entry"]')).not.toBeNull();
      expect(!!document.body.querySelector('[data-testid="pe-legacy-zero-hint"]')).toBe(hint);
    } finally { w.unmount(); }
  });

  it("initialAction='legacy-backfill' opens the back-fill form straight away for a legacy-paid course (in-app #490)", async () => {
    const w = mountLedger({ courses: [course(11, { paid: true })], invoices: [inv(1, 11)], props: { initialAction: 'legacy-backfill' } });
    await flushPromises();
    expect(w.getComponent(EntryStub).props('mode')).toBe('legacy-backfill');
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('11');
    w.unmount();
  });

  it("initialAction='legacy-backfill' on an ordinary course just shows the ledger", async () => {
    const w = mountLedger({ courses: [course(11)], invoices: [inv(1, 11)], props: { initialAction: 'legacy-backfill' } });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    w.unmount();
  });

  it("initialAction='record' opens the entry form for the opened course once, after the ledger loads", async () => {
    const w = mountLedger({ courses: [course(11), course(12)], invoices: [inv(1, 11)], props: { initialAction: 'record' } });
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false); // not before load
    await flushPromises();
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('11');
    expect(w.findComponent(EntryStub).props('row')).toMatchObject({ id: 11, invoice_id: 1, payable_status: 'invoiced' });
    // Cancelling returns to the ledger; a reload of the same open does not reopen the form.
    w.findComponent(EntryStub).vm.$emit('close');
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.find('[data-testid="contract-card-11"]').exists()).toBe(true);
    await w.setProps({ branchId: 2 }); // same open, ledger reloads
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    // A new open re-arms it.
    await w.setProps({ show: false });
    await w.setProps({ show: true });
    await flushPromises();
    expect(w.get('[data-testid="entry-stub"]').text()).toBe('11');
    w.unmount();
  });

  it.each([
    ['pending report', { courses: [course(11)], invoices: [inv(1, 11)], receipts: [{ report_id: 5, student_class_id: 11, status: 'pending', amount: 4400, payment_date: '2026-10-02' }] }],
    ['waived', { courses: [course(11, { waived: true })], invoices: [] }],
    ['tutoring', { courses: [course(11, { class_type: 'tutoring' })], invoices: [inv(1, 11)] }],
    ['multi-bill package member', { courses: [course(11, { package_id: 3 }), course(12, { package_id: 3 })], invoices: [inv(1, 11), inv(2, 12)] }],
  ])('%s: opens the ledger only, no form, and says why', async (_label, data) => {
    const w = mountLedger({ ...data, props: { initialAction: 'record' } });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.get('[data-testid="ledger-initial-action-note"]').attributes('role')).toBe('status');
    w.unmount();
  });

  it("initialAction='issue' opens the 開立這期帳單 question straight away when a draft is ready", async () => {
    const w = mountLedger({ courses: [course(11)], props: { initialAction: 'issue' }, drafts: [{ student_class_id: 11, status: 'ready', subject: '科目11', proposed_start_date: '2026-11-01', proposed_end_date: '2999-11-30', period_sessions: 4, amount: 4400 }] });
    await flushPromises();
    expect(document.body.querySelector('[data-testid="ledger-issue-text"]')).not.toBeNull();
    w.unmount();
  });

  it("initialAction='issue' does nothing when the drawer moved on while drafts loaded", async () => {
    const w = mountLedger({ courses: [course(11)], props: { initialAction: 'issue' }, drafts: [{ student_class_id: 11, status: 'ready', subject: '科目11', proposed_start_date: '2026-11-01', proposed_end_date: '2999-11-30', period_sessions: 4, amount: 4400 }] });
    await w.setProps({ show: false });
    await flushPromises();
    expect(document.body.querySelector('[data-testid="ledger-issue-text"]')).toBeNull();
    w.unmount();
  });

  it("initialAction='issue' without a ready draft says so instead of opening nothing", async () => {
    const w = mountLedger({ courses: [course(11)], props: { initialAction: 'issue' } });
    await flushPromises();
    expect(document.body.querySelector('[data-testid="ledger-issue-text"]')).toBeNull();
    expect(w.get('[data-testid="ledger-initial-action-note"]').text()).toContain('沒有可以開立');
    w.unmount();
  });

  it('F-5a1: a card action is passed up with the contract id, and only where the page allowed it', async () => {
    const w = mountLedger({ courses: [course(11), course(12)], invoices: [inv(1, 11)], props: { rowActions: { 11: { waive: true } } } });
    await flushPromises();
    expect(await menuIds(w.find('[data-testid="contract-card-12"]'))).not.toContain('waive');
    await expandAll(w);
    await openCardMenu(w);
    expect(menuItem('waive')).not.toBeNull();
    menuItem('waive').click();
    await flushPromises();
    expect(w.emitted('row-action')).toEqual([[{ kind: 'waive', courseId: 11 }]]);
    w.unmount();
  });

  it('without initialAction the ledger opens as before', async () => {
    const w = mountLedger({ courses: [course(11)], invoices: [inv(1, 11)] });
    await flushPromises();
    expect(w.find('[data-testid="entry-stub"]').exists()).toBe(false);
    expect(w.find('[data-testid="ledger-initial-action-note"]').exists()).toBe(false);
    w.unmount();
  });
});

describe('學生帳務 · 繳費單與收據 (in-app #425)', () => {
  const receipts = [
    { report_id: 7, student_class_id: 11, status: 'confirmed', amount: 4400, payment_date: '2026-09-02' },
    { report_id: 8, student_class_id: 11, status: 'pending', amount: 4400, payment_date: '2026-10-02' },
    { report_id: 9, student_class_id: 11, status: 'void', amount: 4400, payment_date: '2026-08-02' },
  ];

  it('confirmed receipt rows open that receipt; pending and void rows have no button', async () => {
    const w = mountLedger({ courses: [course(12)], invoices: [inv(1, 12)], receipts });
    await flushPromises();
    await unfold(w, 'receipts');
    await w.get('[data-testid="ledger-other-receipts-toggle"]').trigger('click');
    expect(w.findAll('[data-testid^="ledger-receipt-view-"]').map((b) => b.attributes('data-testid'))).toEqual(['ledger-receipt-view-7']);
    await w.get('[data-testid="ledger-receipt-view-7"]').trigger('click');
    expect(w.get('[data-testid="receipt-stub"]').text()).toBe('7|'); // viewing, not the 稍後再開 step after 確認入帳
    w.unmount();
  });

  // in-app #521: money of the student's other courses must not read as money for the unbilled course.
  it('labels each receipt with its course and lists other courses\' receipts last under their own heading', async () => {
    const mixed = [
      { report_id: 20, student_class_id: 12, status: 'confirmed', amount: 3000, payment_date: '2026-09-02' },
      { report_id: 21, student_class_id: 11, status: 'confirmed', amount: 4400, payment_date: '2026-10-02' },
    ];
    const w = mountLedger({ courses: [course(11, { start_date: '2026-09-01' }), course(12)], invoices: [inv(1, 11)], receipts: mixed, props: { studentClassId: 11 } });
    await flushPromises();
    await unfold(w, 'receipts');
    const order = w.findAll('[data-testid^="ledger-receipt-course-"]').map((e) => e.attributes('data-testid'));
    expect(order).toEqual(['ledger-receipt-course-21', 'ledger-receipt-course-20']);
    expect(w.get('[data-testid="ledger-receipt-course-21"]').text()).toBe('科目11（2026-09-01 開始）');
    expect(w.get('[data-testid="ledger-receipt-course-20"]').text()).toBe('科目12');
    expect(w.findAll('[data-testid="ledger-foreign-receipts"]')).toHaveLength(1);
    w.unmount();
  });

  // PR #5107: an invoice/package can pay the opened course through another member.
  it.each([
    ['shared package', [course(11, { package_id: 3 }), course(12, { package_id: 3 })], [], { student_class_id: 12 }],
    ['combined invoice', [course(11), course(12)], [{ ...inv(1, 12), covered_student_class_ids: [11, 12] }], { student_class_id: 12, invoice_id: 1 }],
    ['combined invoice via its payment', [course(11), course(12)], [{ ...inv(1, 12), covered_student_class_ids: [11, 12], payments: [{ id: 8, report_id: 21 }] }], { student_class_id: 12, invoice_id: null }],
  ])('keeps a %s receipt with the opened obligation', async (_, courses, invoices, receipt) => {
    const mixed = [
      { report_id: 20, student_class_id: 13, status: 'confirmed', amount: 3000 },
      { report_id: 21, status: 'confirmed', amount: 4400, ...receipt },
    ];
    const w = mountLedger({ courses: [...courses, course(13, { package_id: 4 })], invoices, receipts: mixed });
    await flushPromises();
    await unfold(w, 'receipts');
    const section = w.get('#ledger-sec-receipts');
    expect(section.findAll('[data-testid^="ledger-receipt-course-"]').map((e) => e.attributes('data-testid')))
      .toEqual(['ledger-receipt-course-21', 'ledger-receipt-course-20']);
    const headings = section.findAll('[data-testid="ledger-foreign-receipts"]');
    expect(headings).toHaveLength(1);
    expect(headings[0].element.nextElementSibling.querySelector('[data-testid="ledger-receipt-course-20"]')).not.toBeNull();
    expect(global.fetch.mock.calls.filter(([, init]) => (init?.method || 'GET') !== 'GET')).toEqual([]);
    w.unmount();
  });

  it('does not call another student-wide receipt foreign', async () => {
    const w = mountLedger({ courses: [course(11), course(12)], receipts: [
      { report_id: 20, student_class_id: 12, status: 'confirmed', amount: 3000 },
    ], props: { studentWide: true } });
    await flushPromises();
    await unfold(w, 'receipts');
    expect(w.find('[data-testid="ledger-foreign-receipts"]').exists()).toBe(false);
    w.unmount();
  });

  // Moved from the old queue-table doc-entry test (#3894): opening a slip or a receipt only ever reads.
  it('opening 繳費單 and 查看收據 sends no write request', async () => {
    const w = mountLedger({ courses: [course(12)], invoices: [inv(1, 12)], receipts });
    await flushPromises();
    await pickMenu(w, 'slip');
    await unfold(w, 'receipts');
    await w.get('[data-testid="ledger-other-receipts-toggle"]').trigger('click');
    await w.get('[data-testid="ledger-receipt-view-7"]').trigger('click');
    const writes = global.fetch.mock.calls.filter(([, init]) => (init?.method || 'GET').toUpperCase() !== 'GET');
    expect(writes).toEqual([]);
    w.unmount();
  });

  it('non-director sees no receipt button and no 繳費單', async () => {
    const w = mountLedger({ courses: [course(12)], invoices: [inv(1, 12)], receipts, role: 'teacher' });
    await flushPromises();
    expect(w.find('[data-testid^="ledger-receipt-view-"]').exists()).toBe(false);
    await openCardMenu(w);
    expect(menuItem('slip')).toBeNull();
    w.unmount();
  });

  it('繳費單 on a card opens the slip for its oldest open bill, or by course when it has none', async () => {
    const w = mountLedger({ courses: [course(12)], invoices: [{ ...inv(2, 12), due_date: '2026-11-01' }, inv(1, 12)] });
    await flushPromises();
    await pickMenu(w, 'slip');
    expect(w.get('[data-testid="slip-stub"]').text()).toBe('1|');
    w.unmount();
  });

  it('繳費單 on a contract with no bill yet opens the estimated slip by course', async () => {
    const w = mountLedger({ courses: [course(12)], invoices: [] });
    await flushPromises();
    await pickMenu(w, 'slip');
    expect(w.get('[data-testid="slip-stub"]').text()).toBe('|12');
    w.unmount();
  });

  it('a 金額待確認 contract keeps 繳費單 disabled with the list reason', async () => {
    const w = mountLedger({ courses: [course(12, { stop: true, amount_pending_confirmation: true })], invoices: [inv(1, 12)] });
    await flushPromises();
    await openCardMenu(w);
    expect(menuItem('slip').getAttribute('aria-disabled')).toBe('true');
    expect(w.get('[data-testid="contract-slip-reason"]').text()).toBe('金額需核對，不能產生繳費單');
    w.unmount();
  });
});

// in-app #432 (Founder 2026-10-28, option A): a monthly contract with no open bill collects the month the server names
// (courses[].collection_period, the same answer directorRecord checks), so the form shows that month and its amount.
describe('學生帳務 · 月結依月份收款 (in-app #432)', () => {
  it('the entry form for an unbilled monthly contract carries the server month and amount', async () => {
    const monthly = course(11, { schedule_mode: 'date', charge: 8250, collection_period: { billing_period: '2026-08', amount: 1650 } });
    const w = mountLedger({ courses: [monthly], props: { initialAction: 'record' } });
    await flushPromises();
    expect(w.findComponent(EntryStub).props('row')).toMatchObject({ id: 11, payable_status: 'unbilled', billing_period: '2026-08', estimated_amount: 1650 });
    w.unmount();
  });

  it('in-app #623: an unbilled count contract shows its fee as the estimate; a package member does not', async () => {
    const w = mountLedger({ courses: [course(11, { schedule_mode: 'count', charge: 9600 })], props: { initialAction: 'record' } });
    await flushPromises();
    expect(w.findComponent(EntryStub).props('row')).toMatchObject({ id: 11, payable_status: 'unbilled', estimated_amount: 9600 });
    w.unmount();
    for (const extra of [{ package_id: 3 }, { amount_pending_confirmation: true }, { stop: true }, { record_block: { message: 'x' } }]) {
      const other = mountLedger({ courses: [course(11, { schedule_mode: 'count', charge: 9600, ...extra })], props: { initialAction: 'record' } });
      await flushPromises();
      const entry = other.findComponent(EntryStub);
      expect(entry.exists(), JSON.stringify(extra)).toBe(true);
      expect(entry.props('row')?.estimated_amount, JSON.stringify(extra)).toBeUndefined();
      other.unmount();
    }
  });

  it('an open bill still wins: its own period, no estimate', async () => {
    const monthly = course(11, { schedule_mode: 'date', collection_period: { billing_period: '2026-08', amount: 1650 } });
    const w = mountLedger({ courses: [monthly], invoices: [{ ...inv(1, 11), billing_period: '2026-09' }], props: { initialAction: 'record' } });
    await flushPromises();
    expect(w.findComponent(EntryStub).props('row')).toMatchObject({ invoice_id: 1, billing_period: '2026-09', payable_status: 'invoiced' });
    expect(w.findComponent(EntryStub).props('row').estimated_amount).toBeUndefined();
    w.unmount();
  });
});

describe('月結開單只屬於這一次打開的學生帳務 (#6189)', () => {
  const draft = (id = 11) => ({
    student_class_id: id, status: 'ready', subject: '合成科目' + id,
    proposed_start_date: '2999-11-01', proposed_end_date: '2999-11-30', period_sessions: 4, amount: 400,
  });
  function deferred() {
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    return { pending, release };
  }
  function issueLedger(extra = {}) {
    return mountLedger({
      courses: [course(11), course(12)], userId: 1,
      props: { initialAction: 'issue' }, drafts: [draft(), draft(12)], ...extra,
    });
  }
  const calls = (path) => global.fetch.mock.calls.filter(([url]) => String(url).includes(path));
  const question = () => document.querySelector('[data-testid="ledger-issue-text"]');
  const button = () => document.querySelector('[data-testid="ledger-issue-submit"]');
  const storeSession = (id, role = 'director') => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'fresh', user: { id, role } }));
  };

  it.each(['unmount', 'account', 'role', 'revision'])('skips the follow-up read after %s while the ledger is pending', async (why) => {
    const gate = deferred();
    const w = issueLedger({ beforeLedger: () => gate.pending });
    await flushPromises();
    expect(calls('/accounting/ledger')).toHaveLength(1);
    if (why === 'unmount') w.unmount();
    if (why === 'account') storeSession(2);
    if (why === 'role') storeSession(1, 'teacher');
    if (why === 'revision') invalidateRequestScope();
    gate.release();
    await flushPromises();
    expect(calls('/monthly-drafts')).toHaveLength(0);
    expect(question()).toBeNull();
  });

  it('uses a refreshed token of the same user for the follow-up read', async () => {
    const gate = deferred();
    issueLedger({ beforeLedger: () => gate.pending });
    await flushPromises();
    storeSession(1);
    gate.release();
    await flushPromises();
    expect(calls('/monthly-drafts')).toHaveLength(1);
    expect(calls('/monthly-drafts')[0][1].headers.Authorization).toBe('Bearer fresh');
    expect(question().textContent).toContain('合成科目11');
  });

  it('does not pass the shortcut on to the next row before the first ledger arrives', async () => {
    const gate = deferred();
    const w = issueLedger({ beforeLedger: vi.fn().mockReturnValueOnce(gate.pending) });
    await flushPromises();
    await w.setProps({ studentClassId: 12 });
    await flushPromises();
    gate.release();
    await flushPromises();
    expect(calls('/monthly-drafts')).toHaveLength(1);
    expect(question()).toBeNull();
    expect(w.find('[data-testid="ledger-initial-action-note"]').exists()).toBe(false);
  });

  it('ignores an old continuation on reopening the same course with a different intent', async () => {
    const first = deferred();
    const drafts = vi.fn().mockReturnValueOnce(first.pending).mockResolvedValue([draft()]);
    const w = issueLedger({ drafts });
    await flushPromises();
    expect(drafts).toHaveBeenCalledTimes(1);
    await w.setProps({ show: false });
    await w.setProps({ show: true, initialAction: null });
    await flushPromises();
    expect(drafts).toHaveBeenCalledTimes(2);
    first.release([]);
    await flushPromises();
    expect(question()).toBeNull();
    expect(w.find('[data-testid="ledger-initial-action-note"]').exists()).toBe(false);
  });

  it('retires an already visible question and permits a fresh visit on a new campus', async () => {
    const w = issueLedger();
    await flushPromises();
    expect(question()).not.toBeNull();
    invalidateRequestScope();
    await w.setProps({ branchId: 2 });
    await flushPromises();
    expect(question()).toBeNull();
    expect(calls('/monthly-drafts').at(-1)[0]).toContain('branch_id=2');
    await w.setProps({ show: false });
    await w.setProps({ show: true, studentClassId: 12 });
    await flushPromises();
    expect(question().textContent).toContain('合成科目12');
    expect(calls('/renew-monthly')).toHaveLength(0);
  });

  it('does not send the old bill after a row change during token lookup', async () => {
    const w = issueLedger();
    await flushPromises();
    const gate = deferred();
    const token = vi.spyOn(auth, 'getAccessToken').mockReturnValueOnce(gate.pending);
    try {
      button().click();
      await flushPromises();
      expect(token).toHaveBeenCalledTimes(1);
      await w.setProps({ studentClassId: 12 });
      gate.release('token');
      await flushPromises();
      expect(calls('/renew-monthly')).toHaveLength(0);
      expect(question()).toBeNull();
      expect(w.emitted('changed')).toBeUndefined();
    } finally { token.mockRestore(); }
  });

  it.each([true, false])('drops an old POST result (ok=%s) without closing or unlocking another visit', async (ok) => {
    const first = deferred();
    const second = deferred();
    const renew = vi.fn().mockReturnValueOnce(first.pending).mockReturnValueOnce(second.pending);
    const w = issueLedger({ renew });
    await flushPromises();
    const token = vi.spyOn(auth, 'getAccessToken').mockResolvedValue('t');
    try {
      button().click();
      await flushPromises();
      expect(renew).toHaveBeenCalledTimes(1);
      await w.setProps({ show: false });
      await w.setProps({ show: true, studentClassId: 12 });
      await flushPromises();
      button().click();
      await flushPromises();
      expect(renew).toHaveBeenCalledTimes(2);
      first.release({ ok, status: ok ? 200 : 409, json: async () => ({ message: '舊單訊息' }) });
      await flushPromises();
      expect(question().textContent).toContain('合成科目12');
      expect(w.text()).not.toContain('舊單訊息');
      expect(button().disabled).toBe(true);
      // The first bill was issued, so the list rereads; this drawer does not.
      expect(w.emitted('changed') || []).toHaveLength(ok ? 1 : 0);
      expect(calls('/accounting/ledger')).toHaveLength(2);
      second.release({ ok: true, status: 200, json: async () => ({}) });
      await flushPromises();
      expect(question()).toBeNull();
      expect(w.emitted('changed')).toHaveLength(ok ? 2 : 1);
      expect(calls('/accounting/ledger')).toHaveLength(3);
      expect(calls('/renew-monthly').map(([url]) => url)).toEqual([
        '/api/v1/student-classes/11/renew-monthly', '/api/v1/student-classes/12/renew-monthly',
      ]);
    } finally { token.mockRestore(); }
  });

  const leave = {
    close: (w) => w.setProps({ show: false }),
    step: (w) => w.setProps({ studentClassId: 12 }),
    campus: async (w) => { invalidateRequestScope(); await w.setProps({ branchId: 2 }); },
    account: async () => storeSession(2),
  };

  it.each([['close', 1], ['step', 1], ['campus', 0], ['account', 0]])('after a payment succeeds, %s during the reload notifies the list %i time(s)', async (how, times) => {
    const gate = deferred();
    const beforeLedger = vi.fn().mockResolvedValueOnce().mockReturnValueOnce(gate.pending);
    const w = issueLedger({ beforeLedger, invoices: [inv(1, 11)], props: { initialAction: 'record' } });
    await flushPromises();
    w.getComponent(EntryStub).vm.$emit('confirmed', { report_id: 5, status: 'confirmed' });
    await flushPromises();
    expect(beforeLedger).toHaveBeenCalledTimes(2);
    await leave[how](w);
    gate.release();
    await flushPromises();
    expect(w.emitted('changed') || []).toHaveLength(times);
  });

  it.each([['close', 1], ['step', 1], ['campus', 0], ['account', 0]])('after a bill was sent, %s before the answer notifies the list %i time(s)', async (how, times) => {
    const gate = deferred();
    const w = issueLedger({ renew: () => gate.pending });
    await flushPromises();
    const token = vi.spyOn(auth, 'getAccessToken').mockResolvedValue('t');
    try {
      button().click();
      await flushPromises();
      expect(calls('/renew-monthly')).toHaveLength(1);
      await leave[how](w);
      gate.release({ ok: true, status: 200, json: async () => ({}) });
      await flushPromises();
      expect(w.emitted('changed') || []).toHaveLength(times);
    } finally { token.mockRestore(); }
  });
});
