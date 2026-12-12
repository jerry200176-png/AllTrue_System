import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ParentBillingTab from '../ParentBillingTab.vue';
import { pickAmountDueForDashboard, invoiceMoney, pickAmountDue } from '../../../lib/parentHome';
import { findBannedTerms } from '../../../lib/parentLabels';

const invoices = [
  { id: 1, StudentClassID: 10, IssueDate: '2026-11-01', TotalAmount: 12000, Status: 'paid', campus_name: '興隆分校', reconciled_at: '2026-11-02', payments: [{ Amount: 12000, Method: 'cash' }] },
  { id: 2, StudentClassID: 11, IssueDate: '2026-12-01', TotalAmount: 9600, Status: 'partial', campus_name: '興隆分校', payments: [{ Amount: 8000, Method: 'cash' }] },
];
const courses = [{ id: 10, subject: '英文' }, { id: 11, subject: '數學' }];

describe('ParentBillingTab: a parent reads what is left to pay (parent report 2026-12-05)', () => {
  it('says the amount left first, and each bill names its subject, bill total, amount paid and amount left', () => {
    const paymentAlerts = [{ class_id: 11, subject: '數學', remaining_sessions: 2, paid: false }];
    const w = mount(ParentBillingTab, { props: { paymentAlerts, invoices, courses, due: pickAmountDue(invoices, paymentAlerts) } });

    const summary = w.find('[data-testid="parent-billing-summary"]').text();
    expect(summary).toContain('目前還要繳');
    expect(summary).toContain('$1,600');
    const rows = w.findAll('[data-testid="parent-bill-row"]').map((r) => r.text());
    expect(rows[0]).toContain('英文');
    expect(rows[0]).toContain('已繳');
    expect(rows[0]).not.toContain('還要繳');
    expect(rows[1]).toContain('數學');
    expect(rows[1]).toContain('帳單 $9,600');
    expect(rows[1]).toContain('已繳 $8,000');
    expect(rows[1]).toContain('還要繳 $1,600');
    expect(rows[1]).toContain('部分已繳');
    expect(w.text()).toContain('已確認');
    expect(w.text()).not.toContain('欠');
    expect(findBannedTerms(w.text())).toEqual([]);
  });

  it('says which month each monthly bill is for and when it is due, so a late bill does not read as a double charge (parent report 2026-12-06)', () => {
    const year = new Date().getFullYear();
    const monthly = [
      { id: 21, StudentClassID: 40, IssueDate: `${year}-12-03`, DueDate: `${year}-12-03`, billing_period: `${year}-11`, TotalAmount: 13200, Status: 'unpaid', payments: [],
        items: [{ StudentClassID: 40 }, { StudentClassID: 41 }] },
      { id: 22, StudentClassID: 42, IssueDate: `${year}-12-01`, DueDate: `${year}-12-31`, billing_period: `${year}-12`, TotalAmount: 6600, Status: 'unpaid', payments: [] },
      { id: 23, StudentClassID: 43, IssueDate: `${year}-12-01`, DueDate: `${year}-12-31`, billing_period: `${year - 1}-12`, TotalAmount: 8250, Status: 'paid', payments: [{ Amount: 8250, Method: 'cash' }] },
      { id: 24, StudentClassID: 44, IssueDate: `${year}-12-01`, TotalAmount: 6000, Status: 'unpaid', payments: [] },
    ];
    const rows = mount(ParentBillingTab, { props: { invoices: monthly, courses: [{ id: 40, subject: '數學' }, { id: 41, subject: '英文' }, { id: 42, subject: '英文' }, { id: 43, subject: '數學' }, { id: 44, subject: '國文' }] } })
      .findAll('[data-testid="parent-bill-row"]').map((r) => r.text());
    expect(rows[0]).toContain('11 月學費');
    expect(rows[0]).toContain('繳費期限 12/3');
    expect(rows[1]).toContain('12 月學費');
    expect(rows[1]).toContain('繳費期限 12/31');
    expect(rows[2]).toContain(`${year - 1} 年 12 月學費`);
    expect(rows[2]).not.toContain('繳費期限');
    expect(rows[3]).toContain(`開單 ${year}-12-01`);
    expect(rows[3]).not.toContain('月學費');
  });

  it('names a course that owes but has no bill yet, without inventing an amount', () => {
    const paymentAlerts = [{ class_id: 12, subject: '國文', remaining_sessions: 4, paid: false }];
    const w = mount(ParentBillingTab, { props: { paymentAlerts, invoices: [], courses: [], due: pickAmountDue([], paymentAlerts) } });
    expect(w.text()).toContain('有課程要繳費');
    expect(w.find('[data-testid="parent-billing-courses"]').text()).toContain('國文');
    expect(w.text()).not.toContain('$');
  });

  it('never says a course has no bill: a used-up course whose bill is not sent, and a shared bill that names every subject (#5938 review)', () => {
    const shared = [{ id: 5, StudentClassID: 20, IssueDate: '2026-12-01', TotalAmount: 6000, Status: 'unpaid', payments: [],
      items: [{ StudentClassID: 20 }, { StudentClassID: 21 }] }];
    const paymentAlerts = [
      { class_id: 21, subject: '數學', remaining_sessions: 3, paid: false },
      { class_id: 30, subject: '英文', remaining_sessions: 0, paid: false },
    ];
    const w = mount(ParentBillingTab, { props: { paymentAlerts, invoices: shared, courses: [{ id: 20, subject: '國文' }, { id: 21, subject: '數學' }],
      due: pickAmountDue(shared, paymentAlerts) } });
    expect(w.text()).not.toContain('還沒開帳單');
    expect(w.find('[data-testid="parent-billing-courses"]').text()).toBe('要繳費的課程：數學、英文');
    expect(w.find('[data-testid="parent-bill-row"]').text()).toContain('國文、數學');
  });

  it('shows 確認中 with no amount on a stored-paid bill whose payments fall short', () => {
    const short = [{ id: 7, StudentClassID: 10, IssueDate: '2026-12-01', TotalAmount: 5000, Status: 'paid', payments: [{ Amount: 3000, Method: 'cash' }] }];
    const row = mount(ParentBillingTab, { props: { invoices: short, courses, due: pickAmountDue(short, []) } }).find('[data-testid="parent-bill-row"]');
    expect(row.text()).toContain('確認中');
    expect(row.text()).not.toContain('還要繳');
  });

  it('uses the same server balance for home, billing summary and the individual row', () => {
    const bill = { ...invoices[1], TotalAmount: 7500, amount_applied: 1500, amount_due: 6000, payments: [] };
    const due = pickAmountDue([bill], [{ class_id: 11 }]);
    expect(due).toMatchObject({ amount: 6000, count: 1 });
    expect(invoiceMoney(bill)).toEqual({ total: 7500, paid: 1500, due: 6000, status: 'partial' });
    const tab = mount(ParentBillingTab, { props: { courses, invoices: [bill], due } });
    expect(tab.get('[data-testid="parent-billing-summary"]').text()).toContain('$6,000');
    const row = tab.get('[data-testid="parent-bill-row"]').text();
    expect(row).toContain('帳單 $7,500');
    expect(row).toContain('已繳 $1,500');
    expect(row).toContain('還要繳 $6,000');
  });

  it.each([null, '', false, -1, '6000', 8000, 2000])('does not infer a due amount from an invalid or undecided balance of %s', (amount) => {
    const bill = { ...invoices[1], TotalAmount: 7500, amount_applied: 1500, amount_due: amount };
    expect(invoiceMoney(bill)).toMatchObject({ due: null, status: 'review_required' });
    expect(pickAmountDue([bill, invoices[1]], [])).toMatchObject({ amount: null, review: true });
  });

  it('keeps a legitimate zero distinct from a bill that needs review', () => {
    const paid = { ...invoices[1], amount_applied: 9600, amount_due: 0, payments: [] };
    expect(invoiceMoney(paid)).toEqual({ total: 9600, paid: 9600, due: 0, status: 'paid' });
    expect(pickAmountDue([paid], [])).toBeNull();
    const review = { ...paid, Status: 'paid', amount_applied: 8000, amount_due: null, reconciled_at: '2026-12-02' };
    const due = pickAmountDue([review], []);
    const alert = { class_id: review.StudentClassID, subject: '國文' };
    const tab = mount(ParentBillingTab, { props: { courses, invoices: [review], paymentAlerts: [alert], due } });
    expect(tab.text()).toContain('帳務確認中');
    expect(tab.text()).not.toMatch(/已確認|繳費|還要繳/);
    const mixed = [review, { ...invoices[1], StudentClassID: 22 }];
    const combined = mount(ParentBillingTab, { props: { courses, invoices: mixed, paymentAlerts: [alert, { class_id: 22, subject: '英文' }], due: pickAmountDue(mixed, []) } });
    expect(combined.get('[data-testid="parent-billing-courses"]').text()).toBe('要繳費的課程：英文');
  });

  it('never equates unavailable invoices with a settled account', () => {
    const due = pickAmountDueForDashboard({ invoices: [], payment_alerts: [], invoices_available: false });
    expect(due).toMatchObject({ amount: null, review: true });
    const tab = mount(ParentBillingTab, { props: { invoices: [], paymentAlerts: [{ class_id: 11, subject: '數學' }], due } });
    expect(tab.text()).toContain('帳務確認中');
    expect(tab.text()).not.toMatch(/繳費|\$/);
  });

  it('shows the server summary across bills and never falls back from an undecided amount', () => {
    const result = { invoices, payment_alerts: [], invoices_available: true, amount_due: 7500, amount_due_count: 1,
      amount_due_status: 'unpaid', amount_due_date: '2026-07-17' };
    expect(pickAmountDueForDashboard(result)).toEqual({ amount: 7500, count: 1, dueDateLabel: '7/17' });
    expect(pickAmountDueForDashboard({ ...result, amount_due: null, amount_due_status: 'review_required' }))
      .toMatchObject({ amount: null, review: true });
    expect(pickAmountDueForDashboard({ ...result, amount_due: 0 })).toMatchObject({ amount: null, review: true });
    expect(pickAmountDueForDashboard({ ...result, amount_due: null, amount_due_status: 'unbilled', amount_due_count: 0 }))
      .toEqual({ amount: null, dueDateLabel: '', count: 0 });
    expect(pickAmountDueForDashboard({ ...result, amount_due: 0, amount_due_status: 'paid', amount_due_count: 0 })).toBeNull();
    expect(pickAmountDueForDashboard({ ...result, amount_due: 0, amount_due_status: 'not_due', amount_due_count: 0 })).toBeNull();
    expect(pickAmountDueForDashboard({ invoices, payment_alerts: [] })).toMatchObject({ amount: 1600 });
  });

  it('shows a calm state when nothing is owed', () => {
    const w = mount(ParentBillingTab, { props: { paymentAlerts: [], invoices: [], due: null } });
    expect(w.text()).toContain('目前不用繳費');
  });

  it('never claims an amount for a stored-paid bill whose payments fall short', () => {
    expect(invoiceMoney({ TotalAmount: 5000, Status: 'paid', payments: [{ Amount: 3000, Method: 'cash' }] }))
      .toEqual({ total: 5000, paid: 3000, due: null, status: 'review_required' });
    expect(invoiceMoney({ TotalAmount: 5000, Status: 'unpaid', payments: [{ Amount: 3000, Method: 'cash' }, { Amount: 3000, Method: 'void' }] }))
      .toEqual({ total: 5000, paid: 0, due: 5000, status: 'unpaid' });
  });

  it('shows an estimate bill as 預估 and keeps it out of 目前還要繳 (Founder 2026-12-06)', () => {
    const year = new Date().getFullYear();
    const invoices = [
      { id: 31, StudentClassID: 50, IssueDate: `${year}-12-01`, DueDate: null, billing_period: `${year}-12`, TotalAmount: 6600, Status: 'estimate', payments: [] },
      { id: 32, StudentClassID: 51, IssueDate: `${year}-12-01`, DueDate: `${year}-12-08`, billing_period: `${year}-11`, TotalAmount: 4950, Status: 'unpaid', payments: [] },
    ];
    const due = pickAmountDue(invoices, []);
    expect(due).toMatchObject({ amount: 4950, count: 1 });
    const w = mount(ParentBillingTab, { props: { invoices, due, courses: [{ id: 50, subject: '數學' }, { id: 51, subject: '英文' }] } });
    const rows = w.findAll('[data-testid="parent-bill-row"]').map((r) => r.text());
    expect(rows[0]).toContain('12 月預估學費，月底依實際上課結算');
    expect(rows[0]).toContain('預估 $6,600');
    expect(rows[0]).not.toContain('還要繳');
    expect(rows[0]).not.toContain('繳費期限');
    expect(rows[1]).toContain('11 月學費');
    expect(rows[1]).toContain('繳費期限 12/8');
    expect(pickAmountDue([invoices[0]], [])).toBeNull();
  });
});
