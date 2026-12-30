import { describe, expect, it } from 'vitest';
import { billCounts, billMenuGroups, billRows, billWarningActions } from './billRows.js';
import { REVIEW_REASON_FIX, REVIEW_REASON_LABELS } from './courseMoneyState.js';

const T = '2026-11-05';
const r = (o) => ({ id: 1, student_id: 1, student_name: 'S', subject: '數學', schedule_mode: 'count', remaining_sessions: 4, payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 1000, ...o });
const kinds = (rows) => Object.fromEntries(billRows(rows, T).map((b) => [b.key, b.kind]));

describe('billRows', () => {
  it('keys a monthly package row with a null id on package_id and never drops a row', () => {
    const out = billRows([r({ id: null, package_id: 7, schedule_mode: 'date', payment_status: 'unpaid', payable_status: 'unbilled', payable_outstanding: null }), r({ id: null, package_id: null })], T);
    expect(out).toHaveLength(2);
    expect(out.map((b) => b.key).sort()).toEqual(['i1', 'p7']);
    expect(out.find((b) => b.key === 'p7')).toMatchObject({ kind: 'issue', class_id: null, package_id: 7 });
  });

  it('puts amount_review in review, with no owed amount', () => {
    const [b] = billRows([r({ payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 900 })], T);
    expect(b).toMatchObject({ kind: 'review', owed: 0, label: '需核對' });
  });

  it('takes count-mode overdue days from open_periods due dates', () => {
    const [b] = billRows([r({ due_date: null, open_periods: [{ outstanding: 500, due_date: '2026-11-01' }, { outstanding: 500, due_date: '2026-12-01' }] })], T);
    expect(b).toMatchObject({ kind: 'owing', owed: 500, owed_later: 500, overdue_days: 4, period: '剩 4 堂' });
  });

  it('shows a shared package row owing the sum of its member bills, not only the bill it collects (#4011)', () => {
    const [b] = billRows([r({ package_id: 9, payment_status: 'partial', payable_outstanding: 6000, outstanding: 12000, paid_amount: 24000 })], T);
    expect(b).toMatchObject({ kind: 'owing', owed: 12000, payable: 36000 });
  });

  it('keeps an unbilled package estimate out of what is owed (#4011 review)', () => {
    const out = billRows([
      r({ id: null, package_id: 7, schedule_mode: 'date', payable_status: 'unbilled', payable_outstanding: null, outstanding: 9000 }),
      r({ id: 2, package_id: 8, schedule_mode: 'count', payable_status: 'unbilled', payable_outstanding: null, outstanding: 12000 }),
    ], T);
    expect(out.map((b) => [b.kind, b.owed])).toEqual([['issue', 0], ['issue', 0]]);
  });

  it('treats a partial payment as owing', () => {
    const [b] = billRows([r({ payment_status: 'partial', payable_outstanding: 300, paid_amount: 700 })], T);
    expect(b).toMatchObject({ kind: 'owing', owed: 300, label: '繳了一部分', hint: 'NT$ 700'.replace('NT$ ', '已收 NT$ ') });
  });

  it('lets a waiting parent report win over owing on the same contract', () => {
    expect(kinds([r({ payment_status: 'pending_report', latest_payment_report_id: 5 })])).toEqual({ c1: 'confirm' });
    expect(kinds([r({ payment_status: 'unpaid', latest_payment_report_id: 5 })])).toEqual({ c1: 'confirm' });
  });

  it('uses the existing renew status for issue, and counts every kind', () => {
    const rows = billRows([
      r({ id: 1, payment_status: 'pending_report', latest_payment_report_id: 5 }),
      r({ id: 2 }), r({ id: 3, payment_status: 'partial' }),
      r({ id: 4, payment_status: 'renew_needed', payable_outstanding: 0 }),
      r({ id: 5, payment_status: 'amount_review', amount_pending_confirmation: true }),
      r({ id: 6, payment_status: 'paid', payable_outstanding: 0 }),
      r({ id: 7, payment_status: 'waived', payable_outstanding: 0 }),
    ], T);
    expect(billCounts(rows)).toEqual({ confirm: 1, owing: 2, issue: 1, review: 1, paid: 1, waived: 1, todo: 5 });
    expect(rows.map((b) => b.kind)).toEqual(['confirm', 'owing', 'owing', 'issue', 'review', 'paid', 'waived']);
  });

  it('always carries the old warning notes, even on a confirm row, and never replaces them with the hint', () => {
    const [b] = billRows([r({
      payment_status: 'pending_report', latest_payment_report_id: 5,
      newer_course_overlap: true, current_course_end_date: '2026-12-31', newer_course_start_date: '2026-12-01',
      invoice_amount_discrepancy: true, invoice_period_sessions: 8, invoice_stored_amount: 9000, invoice_computed_amount: 8800,
    })], T);
    expect(b.kind).toBe('confirm');
    expect(b.hint).toBe('家長已回報');
    expect(b.warnings).toHaveLength(2);
    expect(b.warnings[0]).toMatch(/^數學：這一期到 12\/31 才結束，下一期卻 12\/1 就開課。/);
    expect(b.warnings[1]).toBe('數學：依實際 8 堂計算（原始帳單 NT$ 9,000；實際計算 NT$ 8,800）');
  });

  it('keeps the 需核對 amount on review rows and uses no retired wording', () => {
    const [b] = billRows([r({ payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 3400 })], T);
    expect(b.review_amount).toBe(3400);
    const all = billRows([r({ payment_status: 'pending_report', latest_payment_report_id: 5 })], T).map((x) => `${x.hint}${x.label}`).join();
    expect(all).not.toMatch(/等你確認|已回報付款|待核對入帳/);
  });

  it('gives the lessons-left sort signal only to contracts not renewed by a newer one', () => {
    const [a, b] = billRows([r({ id: 1, remaining_sessions: 2 }), r({ id: 2, remaining_sessions: 1, renewed_by_newer_course: true })], T);
    expect([a.sort_remaining, b.sort_remaining].sort()).toEqual([2, null]);
  });
});

// Ported from the retired student-list tests (#4114): nothing without a real payment on record reads 已收.
describe('billRows 已收 regressions (#4114)', () => {
  const kindOf = (o) => billRows([r(o)], T)[0].kind;
  it.each([
    ['no invoice and no payment', { payment_status: 'unpaid', payable_status: 'unbilled', payable_outstanding: null, last_paid_at: null }, 'issue'],
    ['a zero amount due alone', { payment_status: 'unpaid', payable_status: 'review_required', payable_outstanding: 0, last_paid_at: null }, 'review'],
    ['a pending payment report', { payment_status: 'pending_report', payable_status: 'unbilled', payable_outstanding: null }, 'confirm'],
    ['a voided report (invoice back to unpaid)', { payment_status: 'unpaid', payable_status: 'unpaid', payable_outstanding: 5000, paid_amount: 0, due_date: '2026-10-01' }, 'owing'],
    ['a stale PayDate with no payment', { payment_status: 'unpaid', payable_status: 'review_required', payable_outstanding: null, last_paid_at: '2025-01-15' }, 'review'],
    ['a partial payment', { payment_status: 'partial', payable_status: 'partial', payable_outstanding: 3000, paid_amount: 2000, due_date: '2026-10-01' }, 'owing'],
    ['a legacy paid flag alone', { payment_status: 'paid', payable_status: 'paid', payable_outstanding: 0, legacy_paid_flag_only: true }, 'review'],
  ])('%s is not 已收', (_n, o, kind) => {
    expect(kindOf(o)).toBe(kind);
  });
  it('a paid contract next to an owing one stays its own row', () => {
    expect(kinds([r({ id: 281, payment_status: 'paid', payable_status: 'paid', payable_outstanding: 0 }), r({ id: 282, payment_status: 'unpaid', due_date: '2026-10-01' })])).toEqual({ c281: 'paid', c282: 'owing' });
  });

  it('a 需核對 row says only why; the one next step is kept for the guide', () => {
    const [b] = billRows([r({ payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 4400, payable_outstanding: 4400,
      review_reasons: ['contract_not_covered_to_end', 'not_a_known_code'] })], T);
    expect(b.kind).toBe('review');
    expect(b.warnings).toHaveLength(1); // an unknown code adds nothing
    expect(b.warnings[0]).toBe('合約後段沒有帳單涵蓋。');
    expect(b.fix_step).toBe(REVIEW_REASON_FIX.contract_not_covered_to_end.text);
    // Several reasons: still one line, and the step is the one only HQ can do.
    const [m] = billRows([r({ payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 4400, payable_outstanding: 4400,
      review_reasons: ['shared_or_multi_line_bill', 'unbilled_month', 'amount_discrepancy'] })], T);
    expect(m.warnings).toHaveLength(1);
    expect(m.warnings[0]).toBe('帳單含多個項目或其他課程、有上課月份還沒開帳單、帳單金額和堂數算出的金額不同。');
    expect(m.fix_step).toBe(REVIEW_REASON_FIX.unbilled_month.text);
    // No reasons from the server: nothing is invented.
    expect(billRows([r({ payment_status: 'amount_review', amount_pending_confirmation: true })], T)[0].warnings).toEqual([]);
  });
});

describe('finished package month with no bill (#5866)', () => {
  it('points to the package-month button without enabling a slip or hiding an earlier refusal', () => {
    const month = r({ id: null, package_id: 7, package_month_period: '2026-10', schedule_mode: 'date', payable_status: 'unbilled', payable_outstanding: null, monthly_sessions: 3, estimated_amount: 4950 });
    const slip = (extra = {}, canDocs = true) => {
      const [b] = billRows([{ ...month, ...extra }], T);
      return billMenuGroups(b, { canDocs }).flatMap((g) => g.items).find((i) => i.id === 'slip');
    };
    expect(slip()).toMatchObject({ disabled: true, reason: '請先按「開整包帳單」' });
    expect(slip({}, false)).toMatchObject({ disabled: true, reason: '沒有權限' });
    expect(slip({ amount_pending_confirmation: true })).toMatchObject({ disabled: true, reason: '金額需核對，不能產生繳費單' });
    expect(slip({ payable_status: 'review_required' })).toMatchObject({ disabled: true, reason: '請在原共用帳單查看繳費單' });
    expect(slip({ package_month_period: null })).toMatchObject({ disabled: true, reason: '共用方案繳費單請至成員課程開立' });
    expect(slip({ latest_payment_report_id: 12 }).reason).not.toContain('開整包帳單');
    expect(slip({ id: 41, invoice_id: 9, payable_invoice_id: 9, payable_status: 'invoiced', payable_outstanding: 4950 })).toMatchObject({ disabled: false, reason: '' });
  });

  it('is its own 要開帳單 row per month, saying what will be billed', () => {
    const month = (ym) => r({ id: null, package_id: 7, package_month_period: ym, schedule_mode: 'date', payable_status: 'unbilled', payable_outstanding: null, monthly_sessions: 3, estimated_amount: 4950 });
    const out = billRows([month('2026-10'), month('2026-09')], T);
    expect(out.map((b) => [b.key, b.kind, b.owed])).toEqual([['p7-2026-10', 'issue', 0], ['p7-2026-09', 'issue', 0]]);
    expect(out[0].hint).toBe('3 堂，應收 NT$ 4,950');
  });
});

describe('billMenuGroups 改成不收 (#5721)', () => {
  it('shows a refused waive as a disabled item with the server reason, and a clear one as enabled', () => {
    const b = billRows([r({ id: 5, payment_status: 'pending_reconciliation', closed_reason: 'settled_pending', stop: 1 })], T)[0];
    const waive = (a) => billMenuGroups(b, { rowActions: { 5: a } }).flatMap((g) => g.items).find((i) => i.id === 'waive');
    expect(waive({ waive: true, waiveBlock: '此合約已有收款紀錄，請先到帳務更正後再處理' })).toMatchObject({ disabled: true, reason: '此合約已有收款紀錄，請先到帳務更正後再處理' });
    expect(waive({ waive: true, waiveBlock: '' })).toMatchObject({ disabled: false, reason: '' });
    expect(waive({ waive: false, waiveBlock: 'x' })).toBeUndefined();
  });
});

describe('billWarningActions (#6124: no warning without a button)', () => {
  const ids = (codes, o = {}) => billWarningActions(billRows([r({ payment_status: 'amount_review', amount_pending_confirmation: true, review_reasons: codes, ...o })], T)[0]).map((a) => a.id);
  it('gives every reason a button, and the very button its text names', () => {
    for (const code of Object.keys(REVIEW_REASON_LABELS)) {
      const got = ids([code]);
      expect(got.length, code).toBeGreaterThan(0);
      if (REVIEW_REASON_FIX[code].text.includes('回報給總部')) expect(got, code).toContain('ask-hq');
      if (REVIEW_REASON_FIX[code].text.includes('到課程處理')) expect(got, code).toContain('course');
    }
  });
  it('offers 已核對 only when nothing is owed, course buttons only with a course, and nothing without a reason', () => {
    expect(ids(['amount_discrepancy'])).toEqual(['ask-hq']);
    expect(ids(['amount_discrepancy'], { outstanding: 0 })).toEqual(['ask-hq', 'checked']);
    expect(ids(['amount_discrepancy'], { payable_outstanding: 0, outstanding: 900 })).toEqual(['ask-hq']); // another period is owed
    expect(ids(['unbilled_month'], { outstanding: 0 })).toEqual(['ask-hq']);
    expect(ids(['month_double_counted'], { outstanding: 0 })).toEqual(['student']);
    expect(ids(['outside_contract_sessions'], { outstanding: 0 })).toEqual(['course']);
    expect(ids(['no_held_lesson'], { outstanding: 0 })).toEqual(['course']);
    expect(ids(['outside_contract_sessions'], { id: null, package_id: 7 })).toEqual(['student']);
    expect(ids([])).toEqual([]);
  });
  it('gives the 期間重疊 and 依實際堂數 notes a button too, on any kind of row', () => {
    const overlap = { payment_status: 'unpaid', amount_pending_confirmation: false, newer_course_overlap: true };
    expect(ids([], overlap)).toEqual(['course']);
    expect(ids([], { ...overlap, remaining_sessions: 0 })).toEqual([]); // the note itself is hidden (in-app #554)
    expect(ids([], { payment_status: 'unpaid', amount_pending_confirmation: false, invoice_amount_discrepancy: true })).toEqual(['sessions']);
    expect(ids(['amount_discrepancy'], overlap)).toEqual(['course', 'ask-hq']);
    expect(ids([], { newer_course_overlap: true, outstanding: 0 })).toEqual(['course']); // no reason to check, so no 已核對
  });
});
