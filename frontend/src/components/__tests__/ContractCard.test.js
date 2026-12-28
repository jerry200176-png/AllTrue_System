// Billing redesign PRD v2 (D11b/D13/D15/D16/D17): one card per contract with the
// full memo (editable), every lesson grouped by month with its payment state.
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils';

const authedFetch = vi.fn();
vi.mock('../../lib/authedFetch.js', () => ({ authedFetch: (...a) => authedFetch(...a), getAccessToken: async () => 'tok' }));

enableAutoUnmount(afterEach); // the payment form renders in a portal on the body: leave nothing open for the next test
import ContractCard from '../tuition/ContractCard.vue';
import { expandAll, pickMenu, unfold } from './cardMenu.js';

const respond = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const COVERAGE = {
  student_class_id: 9, subject: '數學', schedule_mode: 'count', start_date: '2026-09-01', end_date: '2026-12-31',
  memo: '家長要求週二上課\n第二行',
  unscheduled_count: 2,
  sessions: [
    { class_session_id: 1, date: '2026-09-01', start_time: '18:00', status: 'attended', payment: 'paid' },
    { class_session_id: 2, date: '2026-09-08', start_time: '18:00', status: 'leave', payment: 'paid' },
    { class_session_id: 3, date: '2026-10-06', start_time: '18:00', status: 'scheduled', payment: 'unpaid' },
  ],
};

beforeEach(() => authedFetch.mockReset());

describe('ContractCard', () => {
  it('in-app #686: a shared-plan course shows the plan remaining count, not a count of its own', async () => {
    authedFetch.mockResolvedValueOnce(respond({ ...COVERAGE, unscheduled_count: 0, package_remaining_sessions: 7 }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, subject: '數學', package_id: 3 } } });
    await flushPromises();

    expect(w.find('[data-testid="contract-left"]').text()).toBe('共用方案剩 7 堂');
    expect(w.find('[data-testid="contract-summary"]').text()).toBe('這門課已上 1・已排 1・請假／取消 1 次（不算堂數）');
    expect(w.find('[data-testid="contract-unscheduled"]').exists()).toBe(false);
  });

  it('an ordinary course whose API says package_remaining_sessions: null keeps its own count, open and closed', async () => {
    authedFetch.mockResolvedValueOnce(respond({ ...COVERAGE, package_remaining_sessions: null }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, subject: '數學' } } });
    await flushPromises();

    expect(w.find('[data-testid="contract-left"]').text()).toBe('剩 3 堂');
    expect(w.find('[data-testid="contract-summary"]').text()).toContain('共 4 堂');
    await w.find('[data-testid="contract-toggle"]').trigger('click');
    expect(w.find('[data-testid="contract-left-line"]').text()).toBe('剩 3 堂');
    expect(w.text()).not.toContain('共用方案剩');
  });

  it('a shared plan with nothing left says 0, not the course\'s own count', async () => {
    authedFetch.mockResolvedValueOnce(respond({ ...COVERAGE, unscheduled_count: 0, package_remaining_sessions: 0 }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, subject: '數學', package_id: 3 } } });
    await flushPromises();

    expect(w.find('[data-testid="contract-left"]').text()).toBe('共用方案剩 0 堂');
  });

  it('shows title, full memo, month groups, payment state and unscheduled count', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, subject: '數學' } } });
    await flushPromises();

    expect(authedFetch.mock.calls[0][0]).toBe('/api/v1/accounting/contracts/9/sessions');
    expect(w.find('h5').text().replace(/^[▾▸]/, '')).toBe('數學・2026/09/01–2026/12/31');
    expect(w.find('[data-testid="contract-memo"]').text()).toContain('第二行');
    expect(w.findAll('h6').map((h) => h.text())).toEqual(['2026 年 9 月', '2026 年 10 月']);
    const rows = w.findAll('[data-testid="contract-session"]').map((r) => r.text());
    expect(rows[0]).toContain('已收');
    expect(rows[2]).toContain('未繳');
    // in-app #472: 共 = 已上 + 還沒上 (incl. unscheduled); the leave is listed apart, not counted.
    expect(w.find('[data-testid="contract-summary"]').text()).toBe('共 4 堂・已上 1・還沒上 3・請假／取消 1 次（不算堂數）');
    expect(w.find('[data-testid="contract-unscheduled"]').text()).toBe('還有 2 堂還沒排日期');
    // Founder 2026-10-15 (Q9=A, in-app #396 / #3982): the card shows the course reference in the
    // same 「課程 000123」 format as the tables; invoice/receipt codes stay off the card.
    expect(w.find('[data-testid="contract-ref"]').text()).toBe('課程 000009');
    expect(w.text()).not.toMatch(/帳單-|收據-/);
  });

  it('hides the course reference when the contract id is not a positive integer', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 'x', subject: '數學' } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-ref"]').exists()).toBe(false);
  });

  it('U1 numbers count-mode lessons (第 n 堂, no per-row countdown: G-011) and skips cancelled/leave', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 } } });
    await flushPromises();
    // leave gets no number; rows never show a remaining count (the payload has no deduction units).
    expect(w.findAll('[data-testid="contract-session-no"]').map((n) => n.text())).toEqual(['第 1 堂', '第 2 堂']);
    // header counter = upcoming + unscheduled = 1 + 2
    expect(w.find('[data-testid="contract-left"]').text()).toBe('剩 3 堂');
    expect(w.findAll('[data-testid="contract-session"]')[1].text()).not.toContain('第');
  });

  it('U2 monthly: month heading shows count and paid state; U1 numbers within month', async () => {
    authedFetch.mockResolvedValueOnce(respond({
      ...COVERAGE, schedule_mode: 'date', unscheduled_count: 0,
      sessions: [
        { class_session_id: 1, date: '2026-09-01', status: 'attended', payment: 'paid' },
        { class_session_id: 2, date: '2026-09-08', status: 'cancelled', payment: 'paid' },
        { class_session_id: 3, date: '2026-09-15', status: 'attended', payment: 'paid' },
        { class_session_id: 4, date: '2026-10-06', status: 'scheduled', payment: 'unpaid' },
      ],
    }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 } } });
    await flushPromises();
    expect(w.findAll('[data-testid="contract-month-summary"]').map((n) => n.text())).toEqual(['2 堂・已收', '1 堂・未繳']);
    expect(w.findAll('[data-testid="contract-session-no"]').map((n) => n.text())).toEqual(['本月第 1 堂', '本月第 2 堂', '本月第 1 堂']);
  });

  it('U3 shows 繳費日 + amount on top, or 還沒繳費 when nothing was paid', async () => {
    authedFetch.mockResolvedValue(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, lastPayment: { date: '2026-10-05', amount: 6600 }, amounts: { due: 6600, received: 6600, owed: 0 } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-last-payment"]').text()).toBe('繳費日 2026/10/05　NT$ 6,600');
    expect(w.find('[data-testid="contract-amounts"]').text()).toBe('本合約帳單 應收 NT$ 6,600・已收 NT$ 6,600・未繳 NT$ 0');
    const w2 = mount(ContractCard, { props: { focused: true, course: { id: 9 } } });
    await flushPromises();
    expect(w2.find('[data-testid="contract-last-payment"]').text()).toBe('還沒繳費');
    expect(w2.find('[data-testid="contract-amounts"]').exists()).toBe(false);
  });

  // in-app #500: an all-NT$0 bill is not a billing line (a bare 應收 0・已收 0・未繳 0 read as a missing amount)
  it('shows no NT$0 bill line for tutoring, and one short label for any other all-zero bill', async () => {
    authedFetch.mockResolvedValue(respond(COVERAGE));
    const zero = { due: 0, received: 0, owed: 0 };
    const tutoring = mount(ContractCard, { props: { focused: true, course: { id: 9, no_payment_obligation: true }, amounts: zero } });
    await flushPromises();
    expect(tutoring.find('[data-testid="contract-amounts"]').exists()).toBe(false);
    expect(tutoring.text()).toContain('輔導課不用繳費');
    const plain = mount(ContractCard, { props: { focused: true, course: { id: 9 }, amounts: zero } });
    await flushPromises();
    expect(plain.find('[data-testid="contract-amounts"]').text()).toBe('金額未填');
    expect(plain.text()).not.toContain('NT$ 0');
    const gift = mount(ContractCard, { props: { focused: true, course: { id: 9, free_gift_settled: true }, amounts: zero } });
    await flushPromises();
    expect(gift.find('[data-testid="contract-amounts"]').exists()).toBe(false);
  });

  // in-app #414 / #4155: contract Charge vs stored bill total — labels must not call the bill 「應繳」alone
  it('shows 合約金額 apart from 本合約帳單 when Charge differs from bill due', async () => {
    authedFetch.mockResolvedValue(respond(COVERAGE));
    const w = mount(ContractCard, {
      props: {
        focused: true,
        course: { id: 9, current_contract_charge: 8800 },
        amounts: { due: 8000, received: 8000, owed: 0 },
        rateNote: { invoiceId: 1, issued: 8000, current: 8800 },
      },
    });
    await flushPromises();
    expect(w.find('[data-testid="contract-charge"]').text()).toBe('合約金額 NT$ 8,800');
    expect(w.find('[data-testid="contract-amounts"]').text()).toBe('本合約帳單 應收 NT$ 8,000・已收 NT$ 8,000・未繳 NT$ 0');
    expect(w.find('[data-testid="contract-rate-note"]').exists()).toBe(true);
  });

  // in-app #432: the server sends current_contract_charge = null for a monthly contract or a package member
  // (AccountingController::currentContractCharge). Their stored Charge is no contract price, so the card shows none.
  it.each([
    ['monthly', { schedule_mode: 'date', charge: 8250 }],
    ['package member', { schedule_mode: 'count', package_id: 3, charge: 4400 }],
  ])('shows no 合約金額 for a %s contract, whatever its stored Charge', async (_, course) => {
    authedFetch.mockResolvedValue(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, current_contract_charge: null, ...course } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-charge"]').exists()).toBe(false);
  });

  it('monthly mode: no 剩 counter, pay line inside each month heading', async () => {
    authedFetch.mockResolvedValue(respond({ ...COVERAGE, schedule_mode: 'date', unscheduled_count: 0, sessions: [
      { class_session_id: 1, date: '2026-09-01', status: 'attended', payment: 'paid' },
      { class_session_id: 4, date: '2026-10-06', status: 'scheduled', payment: 'unpaid' },
    ] }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, monthLines: {
      '2026-09': { due: 4800, paidDate: '2026-09-05', paidAmount: 4800, periodStart: '2026-09-01', periodEnd: '2026-09-30' },
      '2026-10': { due: 4800, paidDate: '', paidAmount: 0, periodStart: '2026-10-01', periodEnd: '2026-10-31' },
    } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-left"]').exists()).toBe(false);
    expect(w.findAll('[data-testid="contract-month-pay"]').map((n) => n.text())).toEqual(['應繳 NT$ 4,800　已收 9/5 NT$ 4,800', '應繳 NT$ 4,800']);
  });

  it('pending report line carries the reported date', async () => {
    authedFetch.mockResolvedValue(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, pendingReport: { report_id: 7, amount: 8000, date: '2026-10-05' } } });
    await flushPromises();
    expect(w.text()).toContain('待確認入帳 NT$ 8,000（10/5 家長回報）');
  });

  it('saves a memo-only PUT and shows the new memo', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE)).mockResolvedValueOnce(respond({}));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 } } });
    await flushPromises();

    await pickMenu(w, 'memo');
    await w.find('[data-testid="contract-memo-input"]').setValue('改成週四');
    await w.find('[data-testid="contract-memo-save"]').trigger('click');
    await flushPromises();

    const [url, init] = authedFetch.mock.calls[1];
    expect(url).toBe('/api/v1/student-classes/9');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body)).toEqual({ Memo: '改成週四' });
    expect(w.find('[data-testid="contract-memo"]').text()).toBe('改成週四');
    expect(w.emitted('changed')).toHaveLength(1);
  });

  it('keeps the card usable when dates fail to load', async () => {
    authedFetch.mockResolvedValueOnce(respond({}, 500));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, subject: '英文' } } });
    await flushPromises();
    expect(w.text()).toContain('上課日載入失敗');
  });
});

describe('AccountingLedgerModal contract cards', () => {
  it('renders one card per contract, money-owed first', async () => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't' }));
    vi.stubGlobal('fetch', vi.fn(async () => respond({
      summary: {}, scope: {}, receipts: [], anomalies: [],
      courses: [{ id: 1, subject: '英文' }, { id: 2, subject: '數學' }],
      invoices: [{ id: 5, student_class_id: 2, outstanding_amount: 3000, status: 'unpaid', payments: [] }],
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    expect(w.findAll('[data-testid^="contract-card-"]').map((c) => c.attributes('data-testid'))).toEqual(['contract-card-2', 'contract-card-1']);
    vi.unstubAllGlobals();
  });
});

describe('AccountingLedgerModal receipt after 確認入帳 (#398/#405)', () => {
  async function mountLedger() {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't' }));
    vi.stubGlobal('fetch', vi.fn(async () => respond({
      summary: {}, scope: {}, receipts: [], anomalies: [], invoices: [], courses: [{ id: 2, subject: '數學' }],
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true, ReceiptModal: true } } });
    await flushPromises();
    return w;
  }

  it('opens the receipt for the confirmed report, with 稍後再開', async () => {
    const w = await mountLedger();
    const receipt = () => w.findComponent({ name: 'ReceiptModal' });
    expect(receipt().props('show')).toBe(false);
    w.findComponent(ContractCard).vm.$emit('confirmed', 77);
    await flushPromises();
    expect(receipt().props()).toMatchObject({ show: true, reportId: 77, laterLabel: '稍後再開' });
    receipt().vm.$emit('close');
    await flushPromises();
    expect(receipt().props('show')).toBe(false);
    vi.unstubAllGlobals();
  });

  it('does not open the receipt on a plain change (退回 / 改備註)', async () => {
    const w = await mountLedger();
    w.findComponent(ContractCard).vm.$emit('changed');
    await flushPromises();
    expect(w.findComponent({ name: 'ReceiptModal' }).props('show')).toBe(false);
    vi.unstubAllGlobals();
  });
});

describe('ContractCard payment steps (PRD v2 D2/D9/D20)', () => {
  it('offers 登記收款 when money is due and emits record', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, outstanding: 3000 } });
    await flushPromises();
    expect(w.find('[data-testid="contract-money"]').text()).toContain('NT$ 3,000');
    await w.find('[data-testid="contract-record"]').trigger('click');
    expect(w.emitted('record')[0][0]).toEqual({ id: 9 });
  });

  it('asks before confirming, announces a failed request and retries the same report', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE))
      .mockResolvedValueOnce(respond({ message: '暫時無法確認入帳，請稍後再試' }, 503))
      .mockResolvedValueOnce(respond({}));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, outstanding: 3000, pendingReport: { report_id: 77, amount: 1000 } }, attachTo: document.body });
    await flushPromises();
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
    expect(w.text()).toContain('待確認入帳 NT$ 1,000');
    await w.find('[data-testid="contract-confirm"]').trigger('click');
    await flushPromises();
    // nothing is booked until the dialog is accepted; 取消 holds the focus
    expect(authedFetch).toHaveBeenCalledTimes(1);
    expect(document.activeElement?.getAttribute('data-testid')).toBe('confirm-dialog-cancel');
    expect(document.body.querySelector('[data-testid="confirm-dialog-message"]').textContent).toContain('NT$ 1,000');
    document.body.querySelector('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(authedFetch).toHaveBeenCalledTimes(1);
    await w.find('[data-testid="contract-confirm"]').trigger('click');
    await flushPromises();
    document.body.querySelector('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    const [url, init] = authedFetch.mock.calls[1];
    expect(url).toBe('/api/v1/payment-reports/77/confirm');
    expect(init.method).toBe('PUT');
    expect(w.get('[role="alert"]').text()).toBe('暫時無法確認入帳，請稍後再試');
    expect(w.emitted('changed')).toBeUndefined();
    expect(w.emitted('confirmed')).toBeUndefined();
    await w.get('[data-testid="contract-confirm"]').trigger('click');
    await flushPromises();
    expect(authedFetch).toHaveBeenCalledTimes(2);
    document.body.querySelector('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    expect(authedFetch).toHaveBeenCalledTimes(3);
    expect(authedFetch.mock.calls[2][0]).toBe(url);
    expect(authedFetch.mock.calls[2][1].method).toBe('PUT');
    expect(w.find('[role="alert"]').exists()).toBe(false);
    expect(w.emitted('changed')).toHaveLength(1);
    // #398/#405: a confirmed report is handed on so the receipt step opens right away
    expect(w.emitted('confirmed')).toEqual([[77]]);
    w.unmount();
  });


  it('rejects with a reason from an in-panel dialog (no window.prompt) and shows server errors', async () => {
    const prompt = vi.fn();
    vi.stubGlobal('prompt', prompt);
    authedFetch.mockResolvedValueOnce(respond(COVERAGE)).mockResolvedValueOnce(respond({ message: '已處理過' }, 422));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, pendingReport: { report_id: 77, amount: 1000 } }, attachTo: document.body });
    await flushPromises();
    await pickMenu(w, 'reject');
    const q = (id) => document.body.querySelector(`[data-testid="${id}"]`);
    expect(prompt).not.toHaveBeenCalled();
    expect(authedFetch).toHaveBeenCalledTimes(1);
    // empty / whitespace reason cannot be submitted (same rule as before)
    expect(q('contract-reject-submit').disabled).toBe(true);
    q('contract-reject-reason').value = '   ';
    q('contract-reject-reason').dispatchEvent(new Event('input'));
    await flushPromises();
    expect(q('contract-reject-submit').disabled).toBe(true);
    q('contract-reject-reason').value = ' 金額不對 ';
    q('contract-reject-reason').dispatchEvent(new Event('input'));
    await flushPromises();
    q('contract-reject-submit').click();
    await flushPromises();
    expect(authedFetch.mock.calls[1][0]).toBe('/api/v1/payment-reports/77/reject');
    expect(JSON.parse(authedFetch.mock.calls[1][1].body)).toEqual({ rejection_note: '金額不對' });
    expect(w.emitted('confirmed')).toBeUndefined();
    expect(w.get('[role="alert"]').text()).toBe('已處理過');
    expect(w.emitted('changed')).toBeUndefined();
    w.unmount();
    vi.unstubAllGlobals();
  });

  it('cancelling the reject dialog sends nothing', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 }, pendingReport: { report_id: 77, amount: 1000 } }, attachTo: document.body });
    await flushPromises();
    await pickMenu(w, 'reject');
    [...document.body.querySelectorAll('[data-testid="contract-reject-dialog"] button')].find((b) => b.textContent.trim() === '取消').click();
    await flushPromises();
    expect(document.body.querySelector('[data-testid="contract-reject-reason"]')).toBeNull();
    expect(authedFetch).toHaveBeenCalledTimes(1);
    w.unmount();
  });


  it('hides 登記收款 for a paid contract with nothing due', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: true }, outstanding: 0 } });
    await flushPromises();
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
  });
});

describe('AccountingLedgerModal 登記收款', () => {
  it('opens the entry form on the oldest open invoice of that contract', async () => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't' }));
    vi.stubGlobal('fetch', vi.fn(async () => respond({
      summary: {}, scope: {}, receipts: [], anomalies: [], student: { name: '學生' },
      courses: [{ id: 2, subject: '數學', paid: false }],
      invoices: [
        { id: 6, student_class_id: 2, outstanding_amount: 2000, due_date: '2026-10-01', status: 'unpaid', payments: [] },
        { id: 5, student_class_id: 2, outstanding_amount: 3000, due_date: '2026-09-01', status: 'unpaid', payments: [] },
      ],
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    await w.find('[data-testid="contract-record"]').trigger('click');
    const entry = w.findComponent({ name: 'PaymentEntryModal' });
    expect(entry.props('show')).toBe(true);
    expect(entry.props('row')).toMatchObject({ id: 2, invoice_id: 5, payable_amount: 3000, payable_status: 'invoiced' });
    vi.unstubAllGlobals();
  });
});

describe('ContractCard money states (#3731 review)', () => {
  it('tutoring shows no payment action', async () => {
    authedFetch.mockResolvedValueOnce(respond({ ...COVERAGE, class_type: 'tutoring' }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false, current_contract_charge: 0 }, outstanding: 0 } });
    await flushPromises();
    expect(w.text()).toContain('輔導課不用繳費');
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
    // in-app #475: no 還沒繳費, no NT$ 0 price, no per-lesson 還沒開帳單 on a course nobody pays for
    expect(w.text()).not.toContain('還沒繳費');
    expect(w.text()).not.toContain('還沒開帳單');
    expect(w.find('[data-testid="contract-charge"]').exists()).toBe(false);
  });

  it('unbilled debt is not shown as NT$ 0', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false }, outstanding: 0 } });
    await flushPromises();
    expect(w.find('[data-testid="contract-money"]').text()).toContain('還沒開帳單');
    expect(w.find('[data-testid="contract-money"]').text()).not.toContain('NT$ 0');
  });
});

describe('ContractCard fully paid monthly contract (in-app #457)', () => {
  const monthly = (sessions) => respond({ ...COVERAGE, schedule_mode: 'date', unscheduled_count: 0, sessions });
  const amounts = { due: 1800, received: 1800, owed: 0 };

  it('shows 已收, no 登記這筆, and no 還沒開帳單 on a leave lesson', async () => {
    authedFetch.mockResolvedValueOnce(monthly([
      { class_session_id: 1, date: '2026-10-10', status: 'attended', payment: 'paid' },
      { class_session_id: 2, date: '2026-10-16', status: 'leave', payment: 'no_invoice' },
    ]));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false, schedule_mode: 'date' }, outstanding: 0, amounts } });
    await flushPromises();
    expect(w.find('[data-testid="contract-money"]').text()).toContain('已收');
    expect(w.find('[data-testid="contract-money"]').text()).not.toContain('還沒開帳單');
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
    expect(w.findAll('[data-testid="contract-session"]')[1].text()).not.toContain('還沒開帳單');
  });

  it('obeys the server record_block: shows its reason and offers no 登記這筆 although a lesson has no bill (in-app #608)', async () => {
    authedFetch.mockResolvedValueOnce(monthly([
      { class_session_id: 1, date: '2026-09-07', status: 'attended', payment: 'paid' },
      { class_session_id: 2, date: '2026-09-29', status: 'attended', payment: 'no_invoice' },
    ]));
    const record_block = { code: 'month_partly_billed', message: '9/29 的課還沒算進帳單，但 9 月已經開過帳單。' };
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false, schedule_mode: 'date', record_block }, outstanding: 0, amounts } });
    await flushPromises();
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
    expect(w.find('[data-testid="contract-record-block"]').text()).toContain('9/29');
  });

  it('a card that already reads paid does not repeat the server "已收齊" block as a warning, and still offers no 登記這筆', async () => {
    authedFetch.mockResolvedValueOnce(monthly([{ class_session_id: 1, date: '2026-10-10', status: 'attended', payment: 'paid' }]));
    const record_block = { code: 'course_already_paid', message: '這門課的款項已收齊，不需要再登記；若收錯了，請先作廢原收款再重新登記。' };
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: true, schedule_mode: 'date', record_block }, outstanding: 0, amounts } });
    await flushPromises();
    expect(w.find('[data-testid="contract-record-block"]').exists()).toBe(false);
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
  });

  it('still offers 開帳單 for a ready next-period draft once the current period is collected', async () => {
    authedFetch.mockResolvedValueOnce(monthly([{ class_session_id: 1, date: '2026-10-10', status: 'attended', payment: 'paid' }]));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false, schedule_mode: 'date' }, outstanding: 0, amounts, billDraft: { amount: 3600 } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-money"]').text()).toContain('已收');
    expect(w.find('[data-testid="contract-issue"]').text()).toContain('開帳單');
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
  });

  it('keeps 還沒開帳單 + 登記這筆 when a billable lesson has no bill', async () => {
    authedFetch.mockResolvedValueOnce(monthly([
      { class_session_id: 1, date: '2026-10-10', status: 'attended', payment: 'paid' },
      { class_session_id: 2, date: '2026-10-17', status: 'attended', payment: 'no_invoice' },
    ]));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false, schedule_mode: 'date' }, outstanding: 0, amounts } });
    await flushPromises();
    expect(w.find('[data-testid="contract-money"]').text()).toContain('還沒開帳單');
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(true);
  });

  it('count contract with the same numbers is unchanged', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false }, outstanding: 0, amounts } });
    await flushPromises();
    expect(w.find('[data-testid="contract-money"]').text()).toContain('還沒開帳單');
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(true);
  });
});

describe('AccountingLedgerModal invoice pick (#3731 review)', () => {
  it('skips paid-status invoices and breaks ties oldest id first', async () => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't' }));
    vi.stubGlobal('fetch', vi.fn(async () => respond({
      summary: {}, scope: {}, receipts: [], anomalies: [], student: { name: '學生' },
      courses: [{ id: 2, subject: '數學', paid: false }],
      invoices: [
        { id: 9, student_class_id: 2, outstanding_amount: 500, status: 'paid', payments: [] },
        { id: 8, student_class_id: 2, outstanding_amount: 2000, status: 'unpaid', payments: [] },
        { id: 7, student_class_id: 2, outstanding_amount: 3000, status: 'unpaid', payments: [] },
      ],
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    await w.find('[data-testid="contract-record"]').trigger('click');
    expect(w.findComponent({ name: 'PaymentEntryModal' }).props('row')).toMatchObject({ invoice_id: 7 });
    vi.unstubAllGlobals();
  });
});

describe('AccountingLedgerModal keyboard / focus (a11y)', () => {
  it('moves focus in, traps Tab, closes on Esc and returns focus', async () => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't' }));
    vi.stubGlobal('fetch', vi.fn(async () => respond({ summary: {}, scope: {}, receipts: [], anomalies: [], courses: [], invoices: [] })));
    const opener = document.createElement('button');
    document.body.appendChild(opener);
    opener.focus();
    const w = mount(AccountingLedgerModal, { props: { show: false, studentClassId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } }, attachTo: document.body });
    await w.setProps({ show: true });
    await flushPromises();
    const dialog = w.find('[role="dialog"]');
    expect(dialog.attributes('aria-labelledby')).toBe('ledger-modal-title');
    expect(document.activeElement).toBe(dialog.find('.ledger-modal').element); // focus moves into the panel (Reka traps Tab inside the sheet)
    expect(w.find('.ledger-close').attributes('aria-label')).toBe('關閉學生帳務');

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    await flushPromises();
    expect(w.emitted('close')).toHaveLength(1);
    await w.setProps({ show: false });
    expect(document.activeElement).toBe(opener);
    w.unmount();
    opener.remove();
  });
});

describe('AccountingLedgerModal mobile (PRD v2 D5)', () => {
  const mountLedger = async (ledger) => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't' }));
    vi.stubGlobal('fetch', vi.fn(async () => respond(ledger)));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 1 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    await unfold(w, 'invoices');
    return w;
  };
  const INVOICE = { id: 5, student_class_id: 2, outstanding_amount: 3000, total_amount: 3000, status: 'unpaid', due_date: '2026-10-01', payments: [] };

  it('labels every invoice cell so the table can collapse into cards, and keeps a sticky 登記收款 for the first contract owing money', async () => {
    const w = await mountLedger({
      summary: {}, scope: {}, receipts: [], anomalies: [],
      courses: [{ id: 1, subject: '英文', paid: true }, { id: 2, subject: '數學', paid: false }],
      invoices: [INVOICE],
    });
    const labels = w.findAll('.ledger-table tbody tr:first-child td[data-label]').map((td) => td.attributes('data-label'));
    expect(labels).toEqual(['應繳日', '應收', '已收', '未繳', '狀態']);
    const bar = w.find('[data-testid="ledger-sticky-pay"]');
    expect(bar.exists()).toBe(true);
    expect(bar.text()).toContain('登記收款');
    expect(bar.text()).toContain('數學');
    await w.find('[data-testid="ledger-sticky-pay-btn"]').trigger('click');
    // the footer now opens the in-panel allocation step (PRD D18), the card keeps the single-contract dialog
    expect(w.find('[data-testid="alloc"]').exists()).toBe(true);
    expect(w.find('[data-testid="alloc-row-2"]').exists()).toBe(true);
    expect(w.findComponent({ name: 'PaymentEntryModal' }).props('show')).toBe(false);
    vi.unstubAllGlobals();
  });

  it('has no sticky bar when nothing is owed or a parent report is pending', async () => {
    const w = await mountLedger({
      summary: {}, scope: {}, anomalies: [], invoices: [],
      courses: [{ id: 2, subject: '數學', paid: true }],
      receipts: [],
    });
    expect(w.find('[data-testid="ledger-sticky-pay"]').exists()).toBe(false);
    vi.unstubAllGlobals();
    const w2 = await mountLedger({
      summary: {}, scope: {}, anomalies: [], invoices: [INVOICE],
      courses: [{ id: 2, subject: '數學', paid: false }],
      receipts: [{ report_id: 9, student_class_id: 2, status: 'pending', amount: 1000 }],
    });
    expect(w2.find('[data-testid="ledger-sticky-pay"]').exists()).toBe(false);
    vi.unstubAllGlobals();
  });
});

describe('billing panel visual tokens (spec B-PR2)', () => {
  const read = async (rel) => (await import('node:fs')).readFileSync(new URL(rel, import.meta.url), 'utf8');
  it('uses hairline borders, 12px minimum text and AtButton (no white text on --ds-primary)', async () => {
    for (const rel of ['../tuition/ContractCard.vue', '../AccountingLedgerModal.vue']) {
      const src = await read(rel);
      expect(src, rel).not.toMatch(/border[a-z-]*:\s*[\d.]+px solid var\(--ds-canvas-soft\)/);
      expect(src, rel).not.toContain('font-size:11px');
      expect(src, rel).not.toMatch(/color:var\(--ds-on-primary/);
    }
    expect(await read('../tuition/ContractCard.vue')).not.toContain('contract__btn');
  });

  it('keeps 已付 / 未付 stated on every lesson day (D16) with 已付 as plain text', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9 } } });
    await flushPromises();
    const rows = w.findAll('[data-testid="contract-session"]');
    expect(rows.every((r) => /已收|未繳/.test(r.text()))).toBe(true);
    const pay = rows[0].get('[data-testid="contract-session-pay"]');
    expect(pay.attributes('data-tone')).toBe('success');
    expect(pay.classes()).toContain('tw:bg-transparent'); // quiet: no wash behind 已收
  });
});

describe('AccountingLedgerModal copy + hierarchy (spec B-PR1)', () => {
  const mountLedger = async (ledger, extraFetch) => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const f = vi.fn(async (url) => (extraFetch?.(String(url)) || respond(String(url).includes('monthly-drafts') ? { data: [] } : ledger)));
    vi.stubGlobal('fetch', f);
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } }, attachTo: document.body });
    await flushPromises();
    await expandAll(w); await unfold(w, 'invoices'); await unfold(w, 'receipts');
    return { w, f };
  };
  const inv = (o) => ({ id: 1, student_class_id: 2, total_amount: 3000, calculated_applied_amount: 0, status: 'unpaid', payments: [], ...o });

  it('titles the panel 「{姓名}的帳務」 and leads with 到今天未繳, same rule as the student list', async () => {
    const { buildStudentBillingRows } = await import('../../lib/studentBillingRows.js');
    const { ymdInTaipei } = await import('../../lib/sessionDates.js');
    const today = ymdInTaipei();
    const past = '2020-01-01'; const future = '2099-01-01';
    const { w } = await mountLedger({
      student: { id: 1, name: '王小明' }, summary: { overpaid_total: 0 }, scope: {}, receipts: [], anomalies: [], courses: [{ id: 2, subject: '數學', paid: false }],
      invoices: [inv({ id: 1, outstanding_amount: 3000, due_date: past }), inv({ id: 2, outstanding_amount: 2000, due_date: future }), inv({ id: 3, outstanding_amount: 900, status: 'void', due_date: past })],
    });
    expect(w.find('#ledger-modal-title').text()).toBe('王小明的帳務');
    expect(w.text()).not.toMatch(/對帳|對齊帳單/);
    expect(w.find('[data-testid="ledger-owed-now"]').text()).toBe('NT$ 3,000');
    expect(w.find('[data-testid="ledger-owed-later"]').text()).toContain('NT$ 2,000');
    const row = buildStudentBillingRows([
      { id: 2, student_id: 1, student_name: '王小明', payment_status: 'unpaid', payable_outstanding: 3000, due_date: past },
      { id: 2, student_id: 1, student_name: '王小明', payment_status: 'unpaid', payable_outstanding: 2000, due_date: future },
    ], [], today)[0];
    expect([row.owed_now, row.owed_later]).toEqual([3000, 2000]);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('names the overpaid payment, offers 撤銷這筆 and a one-line explanation; no 請聯絡總部', async () => {
    const { w } = await mountLedger({
      student: { id: 1, name: '王小明' }, summary: { overpaid_total: 500 }, scope: {}, receipts: [], anomalies: [], courses: [{ id: 2, subject: '數學', paid: true }],
      invoices: [inv({ outstanding_amount: 0, status: 'paid', payments: [{ id: 7, report_id: 9, paid_at: '2026-10-05', amount: 3500, method: 'transfer', unapplied_amount: 500, application_status: 'overpayment_pending_review', receipt_no: 'RCPT-000123' }] })],
    });
    expect(w.find('[data-testid="ledger-overpaid"]').text()).toContain('多收 NT$ 500');
    const text = w.text();
    expect(text).toContain('2026/10/05 匯款 NT$ 3,500，比帳單多 NT$ 500');
    expect(text).toContain('撤銷這筆');
    expect(w.find('[data-testid="ledger-exception-hint"]').text()).toContain('撤銷這筆收款');
    expect(text).not.toMatch(/請聯絡總部|RCPT-|收據-/);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('in-app #474: one receipt failing two checks is one card that says what happened and what to do', async () => {
    const { w } = await mountLedger({
      student: { id: 1, name: '王小明' }, summary: {}, scope: {}, receipts: [], invoices: [], courses: [{ id: 2, subject: '數學', paid: true }],
      anomalies: [
        { code: 'receipt_without_invoice', severity: 'warning', message: '已確認收據尚未對到本學生帳單。', invoice_id: 77, report_id: 9, payment_id: 5, action: { type: 'void_report', label: '撤銷收據', report_id: 9 } },
        { code: 'receipt_payment_outside_ledger', severity: 'warning', message: '收據對應的收款不在本學生帳單紀錄內。', invoice_id: 77, report_id: 9, payment_id: 5, action: { type: 'view_receipt', label: '查看收據', report_id: 9 } },
      ],
    });
    const text = w.text();
    expect(text).toContain('這張收據對不到這位學生的帳單');
    expect(text).not.toContain('收據收款不在本學生帳本');
    expect(text).not.toContain('相關收據可撤銷');
    expect(w.findAll('[data-testid="ledger-exception-hint"]')).toHaveLength(1);
    expect(w.find('[data-testid="ledger-exception-hint"]').text()).toMatch(/^怎麼處理：先不要撤銷。/);
    expect(text).toContain('撤銷收據');
    expect(text).not.toContain('撤銷收款');
    w.unmount(); vi.unstubAllGlobals();
  });

  it('shows 已收 / 待核對入帳 receipts by default and folds rejected, voided and 0 元 under 其他紀錄', async () => {
    const r = (id, status, amount) => ({ report_id: id, student_class_id: 2, status, amount, payment_date: '2026-10-01', payment_method: 'cash', receipt_no: `RCPT-${id}` });
    const { w } = await mountLedger({
      student: { id: 1, name: '王小明' }, summary: {}, scope: {}, anomalies: [], courses: [], invoices: [],
      receipts: [r(1, 'confirmed', 3000), r(2, 'pending', 500), r(3, 'rejected', 800), r(4, 'voided', 700), r(5, 'confirmed', 0)],
    });
    expect(w.findAll('.ledger-receipt')).toHaveLength(2);
    expect(w.text()).not.toMatch(/RCPT-/);
    const toggle = w.find('[data-testid="ledger-other-receipts-toggle"]');
    expect(toggle.text()).toContain('已退回／已撤銷（3）');
    await toggle.trigger('click');
    expect(w.findAll('.ledger-receipt')).toHaveLength(5);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('offers 開帳單 in place only where a ready monthly draft exists, via the existing renew-monthly request', async () => {
    const draft = { student_class_id: 2, status: 'ready', subject: '數學', proposed_start_date: '2099-01-02', proposed_end_date: '2099-02-01', period_sessions: 4, amount: 4000, due_date: '2099-01-10' };
    const { w } = await mountLedger({
      student: { id: 1, name: '王小明' }, summary: {}, scope: {}, receipts: [], anomalies: [], invoices: [],
      courses: [{ id: 2, subject: '數學', paid: false }, { id: 3, subject: '英文', paid: false }],
    }, (url) => {
      if (url.includes('monthly-drafts')) return respond({ data: [draft] });
      return null;
    });
    await flushPromises();
    await flushPromises();
    expect(w.findAll('[data-testid="contract-issue"]')).toHaveLength(1);
    await w.find('[data-testid="contract-issue"]').trigger('click');
    await flushPromises();
    expect(document.body.querySelector('[data-testid="ledger-issue-text"]').textContent).toContain('NT$ 4,000');
    authedFetch.mockResolvedValueOnce(respond({}));
    document.body.querySelector('[data-testid="ledger-issue-submit"]').click();
    await flushPromises();
    const renew = authedFetch.mock.calls.find((c) => String(c[0]).includes('/student-classes/2/renew-monthly'));
    expect(renew).toBeTruthy();
    expect(JSON.parse(renew[1].body)).toEqual({ end_date: '2099-02-01' });
    w.unmount(); vi.unstubAllGlobals();
  });
});

describe('AccountingLedgerModal Excel-card sources (spec B-PR3)', () => {
  it('pay line comes from the latest confirmed receipt, then invoice payments (never PayDate, #4150); amounts are API sums', async () => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    const inv = (id, cls, o) => ({ id, student_class_id: cls, total_amount: 8000, calculated_applied_amount: 8000, outstanding_amount: 0, status: 'paid', payments: [], ...o });
    vi.stubGlobal('fetch', vi.fn(async (url) => respond(String(url).includes('monthly-drafts') ? { data: [] } : {
      student: { id: 1, name: '王小明' }, summary: {}, scope: {}, anomalies: [],
      courses: [{ id: 2, subject: '數學', paid: true, paid_at: '2026-08-01', charge: 1 }, { id: 3, subject: '英文', paid: true, paid_at: '2026-07-01', charge: 5000 }, { id: 4, subject: '國文', paid: false }],
      invoices: [
        inv(1, 2, { payments: [{ id: 1, paid_at: '2026-09-02', amount: 7000, method: 'cash' }] }),
        inv(2, 4, { total_amount: 3000, calculated_applied_amount: 0, outstanding_amount: 3000, status: 'unpaid' }),
      ],
      receipts: [
        { report_id: 1, student_class_id: 2, status: 'confirmed', amount: 8000, payment_date: '2026-09-03' },
        { report_id: 2, student_class_id: 2, status: 'rejected', amount: 9999, payment_date: '2026-10-01' },
      ],
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    await expandAll(w);
    const text = (id) => w.find(`[data-testid="contract-card-${id}"]`).text();
    expect(text(2)).toContain('繳費日 2026/09/03　NT$ 8,000');
    expect(text(2)).toContain('本合約帳單 應收 NT$ 8,000・已收 NT$ 8,000・未繳 NT$ 0');
    // #4150: course 3 has only a legacy PayDate + Charge, no receipt or payment -> neutral 需核對, no 繳費日 line.
    expect(text(3)).toContain('需核對（舊資料標已收，查無收款）');
    expect(text(3)).not.toContain('繳費日');
    expect(text(4)).toContain('還沒繳費');
    expect(text(4)).toContain('未繳 NT$ 3,000');
    vi.unstubAllGlobals();
  });
});

describe('AccountingLedgerModal drawer (spec B-PR6)', () => {
  const mountDrawer = async (props) => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    vi.stubGlobal('fetch', vi.fn(async (url) => respond(String(url).includes('monthly-drafts') ? { data: [] } : {
      student: { id: 1, name: '王小明' }, summary: {}, scope: {}, anomalies: [], receipts: [], invoices: [],
      courses: [{ id: 2, subject: '數學', paid: false }],
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2, ...props }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } }, attachTo: document.body });
    await flushPromises();
    return w;
  };

  it('↑/↓ and the 上一位／下一位 buttons ask for the adjacent student, only when stepping is on', async () => {
    const w = await mountDrawer({ canStep: true });
    const dialog = w.find('.ledger-modal');
    await dialog.trigger('keydown', { key: 'ArrowDown' });
    await dialog.trigger('keydown', { key: 'ArrowUp' });
    await w.find('[data-testid="ledger-step-next"]').trigger('click');
    await w.find('[data-testid="ledger-step-prev"]').trigger('click');
    expect(w.emitted('step')).toEqual([[1], [-1], [1], [-1]]);
    // arrows inside a field keep their normal meaning
    const input = document.createElement('input');
    dialog.element.appendChild(input);
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true }));
    expect(w.emitted('step')).toHaveLength(4);
    w.unmount(); vi.unstubAllGlobals();

    const w2 = await mountDrawer({});
    expect(w2.find('[data-testid="ledger-step-next"]').exists()).toBe(false);
    await w2.find('.ledger-modal').trigger('keydown', { key: 'ArrowDown' });
    expect(w2.emitted('step')).toBeUndefined();
    w2.unmount(); vi.unstubAllGlobals();
  });

  it('keeps the sticky 登記收款 footer at every width and a secondary 登記這筆 on the card', async () => {
    const w = await mountDrawer({});
    expect(w.find('[data-testid="ledger-sticky-pay"]').exists()).toBe(true);
    expect(w.find('[data-testid="contract-record"]').text()).toBe('登記這筆');
    expect(w.find('[data-testid="contract-record"]').attributes('data-variant')).toBe('outline');
    w.unmount(); vi.unstubAllGlobals();
  });
});

describe('AccountingLedgerModal allocation step (PRD D18/D19)', () => {
  it('lists every open contract oldest invoice first, records through one batch and reloads the ledger', async () => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ results: [{ student_class_id: 3, http_status: 201, status: 'confirmed' }, { student_class_id: 2, http_status: 201, status: 'confirmed' }] }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    let ledgerLoads = 0;
    vi.stubGlobal('fetch', vi.fn(async (url) => {
      if (String(url).includes('monthly-drafts')) return respond({ data: [] });
      ledgerLoads += 1;
      return respond({
        student: { id: 1, name: '王小明' }, summary: {}, scope: {}, receipts: [], anomalies: [],
        courses: [{ id: 2, subject: '數學', paid: false }, { id: 3, subject: '英文', paid: false }],
        invoices: [
          { id: 20, student_class_id: 2, total_amount: 4800, outstanding_amount: 4800, status: 'unpaid', due_date: '2026-10-20', payments: [] },
          { id: 30, student_class_id: 3, total_amount: 8000, outstanding_amount: 8000, status: 'unpaid', due_date: '2026-09-03', payments: [] },
        ],
      });
    }));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    expect(w.find('[data-testid="ledger-sticky-pay"]').text()).toContain('2 份合約');
    await w.find('[data-testid="ledger-sticky-pay-btn"]').trigger('click');
    const rows = w.findAll('[data-testid^="alloc-row-"]').map((r) => r.attributes('data-testid'));
    expect(rows).toEqual(['alloc-row-3', 'alloc-row-2']); // 英文 is due first (9/3)
    expect(w.find('[data-testid="alloc-amount-3"]').element.value).toBe('8000');
    expect(w.find('[data-testid="alloc-amount-2"]').element.value).toBe('');
    await w.find('[data-testid="alloc-amount-2"]').setValue('4800');
    await w.find('form').trigger('submit');
    await flushPromises();
    const body = JSON.parse(authedFetch.mock.calls.find((c) => String(c[0]).includes('director-record-batch'))[1].body);
    expect(body.entries).toEqual([{ student_class_id: 3, amount: 8000, invoice_id: 30 }, { student_class_id: 2, amount: 4800, invoice_id: 20 }]);
    await w.find('[data-testid="alloc-done"]').trigger('click');
    await flushPromises();
    expect(ledgerLoads).toBe(2);
    expect(w.find('[data-testid="alloc"]').exists()).toBe(false);
    vi.unstubAllGlobals();
  });
});

// #4150: legacy metadata (PayDate / Charge / Paid flag) is not a payment record; only real evidence becomes 繳費日.
describe('AccountingLedgerModal legacy payment display (#4150)', () => {
  const LEGACY = '需核對（舊資料標已收，查無收款）';
  const mountWith = async (body) => {
    const { default: AccountingLedgerModal } = await import('../AccountingLedgerModal.vue');
    authedFetch.mockResolvedValue(respond({ sessions: [], unscheduled_count: 0 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 't', user: { role: 'director' } }));
    vi.stubGlobal('fetch', vi.fn(async (url) => respond(String(url).includes('monthly-drafts') ? { data: [] } : {
      student: { id: 1, name: '測試生' }, summary: {}, scope: {}, anomalies: [], receipts: [], invoices: [], ...body,
    })));
    const w = mount(AccountingLedgerModal, { props: { show: true, studentClassId: 2 }, global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    await flushPromises();
    await expandAll(w);
    return w;
  };
  const card = (w) => w.find('[data-testid="contract-card-2"]');
  const inv = (o) => ({ id: 1, student_class_id: 2, total_amount: 6000, calculated_applied_amount: 0, outstanding_amount: 6000, status: 'unpaid', payments: [], ...o });

  it('(1) unpaid, received NT$0, with a legacy PayDate: no 繳費日 line, neutral note, invoice totals unchanged', async () => {
    const w = await mountWith({ courses: [{ id: 2, subject: '數學', paid: false, paid_at: '2026-08-01', charge: 6000 }], invoices: [inv()] });
    expect(card(w).find('[data-testid="contract-last-payment"]').exists()).toBe(false);
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').text()).toBe(LEGACY);
    expect(card(w).text()).not.toContain('2026/08/01');
    expect(card(w).find('[data-testid="contract-amounts"]').text()).toBe('本合約帳單 應收 NT$ 6,000・已收 NT$ 0・未繳 NT$ 6,000');
    w.unmount(); vi.unstubAllGlobals();
  });

  it('(2) legacy Paid flag without any receipt or payment: neutral note, never 已收清 or a 繳費日 amount', async () => {
    const w = await mountWith({ courses: [{ id: 2, subject: '數學', paid: true, paid_at: null, charge: 6000, current_contract_charge: 6000 }] });
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').text()).toBe(LEGACY);
    expect(card(w).find('[data-testid="contract-last-payment"]').exists()).toBe(false);
    expect(card(w).text()).not.toContain('已收清');
    // #4155: 合約金額 may show Charge; the forbidden money is a fabricated 繳費日 / bill settlement
    expect(card(w).find('[data-testid="contract-charge"]').text()).toBe('合約金額 NT$ 6,000');
    expect(card(w).find('[data-testid="contract-amounts"]').exists()).toBe(false);
    expect(card(w).text()).not.toMatch(/繳費日.*NT\$ 6,000/);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('(3) a confirmed receipt shows its own date and amount, with no note', async () => {
    const w = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: true, paid_at: '2026-08-01', charge: 9999 }],
      receipts: [{ report_id: 5, student_class_id: 2, status: 'confirmed', amount: 6000, payment_date: '2026-09-10' }],
    });
    expect(card(w).find('[data-testid="contract-last-payment"]').text()).toBe('繳費日 2026/09/10　NT$ 6,000');
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('(4) voided then repaid: only the valid payment is shown; a void-only history falls back to the note', async () => {
    const w = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: true, paid_at: '2026-08-01', charge: 6000 }],
      invoices: [inv({ calculated_applied_amount: 6000, outstanding_amount: 0, status: 'paid', payments: [
        // the real void shape (PaymentReportController::void): the positive row stays is_void=false, a negative void row cancels it
        { id: 1, paid_at: '2026-09-01', amount: 6000, method: 'cash', is_void: false, report_id: 4 },
        { id: 2, paid_at: '2026-09-02', amount: -6000, method: 'void', is_void: true, report_id: 4 },
        { id: 3, paid_at: '2026-09-05', amount: 6000, method: 'cash', is_void: false },
      ], standing_payment: { paid_at: '2026-09-05', amount: 6000 } })],
      receipts: [{ report_id: 4, student_class_id: 2, status: 'voided', amount: 6000, payment_date: '2026-09-20' }],
    });
    expect(card(w).find('[data-testid="contract-last-payment"]').text()).toBe('繳費日 2026/09/05　NT$ 6,000');
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    w.unmount(); vi.unstubAllGlobals();

    const w2 = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: true, paid_at: '2026-08-01', charge: 6000 }],
      invoices: [inv({ payments: [{ id: 1, paid_at: '2026-09-20', amount: 6000, method: 'cash', is_void: false, report_id: 4 }, { id: 2, paid_at: '2026-09-21', amount: -6000, method: 'void', is_void: true, report_id: 4 }] })],
      receipts: [{ report_id: 4, student_class_id: 2, status: 'voided', amount: 6000, payment_date: '2026-09-20' }],
    });
    expect(card(w2).find('[data-testid="contract-last-payment"]').exists()).toBe(false);
    expect(card(w2).find('[data-testid="contract-legacy-unverified"]').text()).toBe(LEGACY);
    expect(card(w2).text()).not.toContain('繳費日');
    w2.unmount(); vi.unstubAllGlobals();
  });

  it('a current-term 免費／贈送 (server free_gift_settled) or a course with no legacy marker keeps 還沒繳費 (no note)', async () => {
    const w = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: true, paid_at: null, charge: 0, free_gift_settled: true }],
      invoices: [inv({ total_amount: 0, outstanding_amount: 0, status: 'paid', zero_amount_reason: 'free_gift' })],
    });
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    expect(card(w).find('[data-testid="contract-last-payment"]').text()).toBe('還沒繳費');
    w.unmount(); vi.unstubAllGlobals();
    const w2 = await mountWith({ courses: [{ id: 2, subject: '數學', paid: false, paid_at: null, charge: 6000 }] });
    expect(card(w2).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    expect(card(w2).find('[data-testid="contract-last-payment"]').text()).toBe('還沒繳費');
    w2.unmount(); vi.unstubAllGlobals();
  });

  it('#4656: a current-term 全額折扣 renewal (server full_discount_settled) shows 不用繳費, not the legacy note', async () => {
    const w = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: true, paid_at: null, charge: 6000, free_gift_settled: false, full_discount_settled: true }],
      invoices: [inv({ total_amount: 0, outstanding_amount: 0, status: 'paid', zero_amount_reason: 'full_discount' })],
    });
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    expect(card(w).find('[data-testid="contract-last-payment"]').text()).toBe('全額折扣，不用繳費');
    expect(card(w).text()).not.toContain(LEGACY);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('review P2-1: a waived contract keeping legacy Paid/PayDate shows no note and no payment line', async () => {
    const w = await mountWith({ courses: [{ id: 2, subject: '數學', paid: true, paid_at: '2026-08-01', charge: 5000, waived: true }] });
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    expect(card(w).find('[data-testid="contract-last-payment"]').text()).toBe('不收了');
    expect(card(w).text()).not.toContain('繳費日');
    expect(card(w).text()).not.toContain(LEGACY);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('review P2-2: a stale-period gift mark next to a positive current bill does not hide the note', async () => {
    const w = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: false, paid_at: '2026-08-01', charge: 3000, free_gift_settled: false }],
      invoices: [
        inv({ id: 1, billing_period: '2026-09', total_amount: 0, outstanding_amount: 0, status: 'paid', zero_amount_reason: 'free_gift' }),
        inv({ id: 2, billing_period: '2026-10', total_amount: 3000, outstanding_amount: 3000 }),
      ],
    });
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').text()).toBe(LEGACY);
    expect(card(w).find('[data-testid="contract-last-payment"]').exists()).toBe(false);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('review round 2: shared-package siblings resolve the receipt / payment recorded on another member', async () => {
    const pkg = (o) => ({ subject: '數學', paid: true, paid_at: '2026-09-05', charge: 6000, package_id: 7, ...o });
    const w = await mountWith({
      courses: [pkg({ id: 2 }), pkg({ id: 3, subject: '英文' })],
      receipts: [{ report_id: 5, student_class_id: 2, status: 'confirmed', amount: 6000, payment_date: '2026-09-05' }],
      invoices: [inv({ calculated_applied_amount: 6000, outstanding_amount: 0, status: 'paid', payments: [{ id: 1, paid_at: '2026-09-05', amount: 6000 }], standing_payment: { paid_at: '2026-09-05', amount: 6000 } })],
    });
    const sib = w.find('[data-testid="contract-card-3"]');
    expect(sib.find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    expect(sib.find('[data-testid="contract-last-payment"]').text()).toBe('繳費日 2026/09/05　NT$ 6,000');
    w.unmount(); vi.unstubAllGlobals();

    // Payment only (no receipt) on the collecting member: the sibling still reads it.
    const w2 = await mountWith({
      courses: [pkg({ id: 2 }), pkg({ id: 3, subject: '英文' })],
      invoices: [inv({ calculated_applied_amount: 6000, outstanding_amount: 0, status: 'paid', payments: [{ id: 1, paid_at: '2026-09-06', amount: 6000 }], standing_payment: { paid_at: '2026-09-06', amount: 6000 } })],
    });
    expect(w2.find('[data-testid="contract-card-3"] [data-testid="contract-last-payment"]').text()).toBe('繳費日 2026/09/06　NT$ 6,000');
    expect(w2.find('[data-testid="contract-card-3"] [data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    w2.unmount(); vi.unstubAllGlobals();

    // A course outside the package never borrows a member's payment.
    const w3 = await mountWith({
      courses: [pkg({ id: 2 }), { id: 4, subject: '國文', paid: true, paid_at: '2026-09-05', charge: 6000, package_id: null }],
      invoices: [inv({ calculated_applied_amount: 6000, outstanding_amount: 0, status: 'paid', payments: [{ id: 1, paid_at: '2026-09-06', amount: 6000 }], standing_payment: { paid_at: '2026-09-06', amount: 6000 } })],
    });
    expect(w3.find('[data-testid="contract-card-4"] [data-testid="contract-legacy-unverified"]').text()).toBe(LEGACY);
    w3.unmount(); vi.unstubAllGlobals();
  });

  it('review round 2: a real waiver (Paid=0, open bills voided) shows no unpaid controls', async () => {
    const w = await mountWith({
      courses: [{ id: 2, subject: '數學', paid: false, paid_at: null, charge: 5000, stop: true, waived: true }],
      invoices: [inv({ status: 'void', outstanding_amount: 0 })],
    });
    expect(card(w).find('[data-testid="contract-last-payment"]').text()).toBe('不收了');
    expect(card(w).find('[data-testid="contract-money"]').text()).not.toContain('還沒開帳單');
    expect(card(w).find('[data-testid="contract-record"]').exists()).toBe(false);
    expect(card(w).find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    w.unmount(); vi.unstubAllGlobals();
  });

  it('ContractCard: a waived course offers neither 登記這筆 nor 開帳單, even with a ready draft', async () => {
    authedFetch.mockResolvedValueOnce(respond(COVERAGE));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: false, waived: true }, billDraft: { amount: 4000 }, lastPayment: { waived: true } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-issue"]').exists()).toBe(false);
    expect(w.find('[data-testid="contract-record"]').exists()).toBe(false);
    expect(w.find('[data-testid="contract-money"]').text()).toBe('不收了');
  });

  describe('review round 3: reversals are netted (Codex characterization, #4201 comment 6214846821)', () => {
    // Package 7, members 2 and 3; open bill on member 2; +6000 cash then a -6000 Method=void reversal, same report_id; receipt voided.
    const pkg = (o) => ({ subject: '數學', paid_at: null, charge: 6000, package_id: 7, ...o });
    // standing_payment is the server's netting (BillingPayableResolver::latestStandingReceipt, tested in PHP): the screen only reads it.
    const reversedBill = (extra = []) => inv({ total_amount: 6000, outstanding_amount: 6000, calculated_applied_amount: 0, status: 'unpaid', payments: [
      { id: 1, paid_at: '2026-09-06', amount: 6000, method: 'cash', is_void: false, report_id: 5 },
      { id: 2, paid_at: '2026-09-07', amount: -6000, method: 'void', is_void: true, report_id: 5 },
      ...extra,
    ], standing_payment: extra.length ? { paid_at: extra[0].paid_at, amount: extra[0].amount } : null });
    const body = (paid, extra) => ({
      courses: [pkg({ id: 2, paid }), pkg({ id: 3, subject: '英文', paid })],
      invoices: [reversedBill(extra)],
      receipts: [{ report_id: 5, student_class_id: 2, status: 'voided', amount: 6000, payment_date: '2026-09-06' }],
    });
    const line = (w, id) => w.find(`[data-testid="contract-card-${id}"]`);

    it('a sibling of a fully reversed payment shows no 繳費日', async () => {
      const w = await mountWith(body(false));
      expect(line(w, 3).text()).not.toContain('繳費日');
      expect(line(w, 3).find('[data-testid="contract-last-payment"]').text()).toBe('還沒繳費');
      w.unmount(); vi.unstubAllGlobals();
    });

    it('the collecting member with the same data shows no 繳費日', async () => {
      const w = await mountWith(body(false));
      expect(line(w, 2).text()).not.toContain('繳費日');
      expect(line(w, 2).find('[data-testid="contract-last-payment"]').text()).toBe('還沒繳費');
      w.unmount(); vi.unstubAllGlobals();
    });

    it('a reversal followed by a valid repayment shows the repayment date (even when it is dated before the reversed one)', async () => {
      // Repayment recorded after the void (higher id) with the date the parent actually paid, earlier than the cancelled receipt.
      const w = await mountWith(body(true, [{ id: 3, paid_at: '2026-09-04', amount: 6000, method: 'transfer', is_void: false, report_id: 6 }]));
      for (const id of [2, 3]) {
        expect(line(w, id).find('[data-testid="contract-last-payment"]').text()).toBe('繳費日 2026/09/04　NT$ 6,000');
      }
      w.unmount(); vi.unstubAllGlobals();
    });

    it('a legacy paid=true flag with only reversed payments reaches 需核對', async () => {
      const w = await mountWith(body(true));
      for (const id of [2, 3]) {
        expect(line(w, id).find('[data-testid="contract-legacy-unverified"]').text()).toBe(LEGACY);
        expect(line(w, id).text()).not.toContain('繳費日');
      }
      w.unmount(); vi.unstubAllGlobals();
    });
  });

  it('ContractCard: a tutoring course never shows the note', async () => {
    authedFetch.mockResolvedValueOnce(respond({ ...COVERAGE, class_type: 'tutoring' }));
    const w = mount(ContractCard, { props: { focused: true, course: { id: 9, paid: true }, lastPayment: { legacyUnverified: true } } });
    await flushPromises();
    expect(w.find('[data-testid="contract-legacy-unverified"]').exists()).toBe(false);
    // in-app #475: a tutoring course never reads 還沒繳費
    expect(w.find('[data-testid="contract-last-payment"]').exists()).toBe(false);
    expect(w.text()).toContain('輔導課不用繳費');
  });
});
