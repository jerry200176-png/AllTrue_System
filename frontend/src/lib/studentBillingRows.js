import { ymdInTaipei } from './sessionDates.js';
import { isLegacyPaidFlagOnly } from './courseMoneyState.js';
import { formatNewerCourseOverlapWarning } from './studentClassDisplay.js';

// Billing redesign PRD v2 D1/D3/D8/D12: one row per student, built from the
// existing per-contract alert rows (same numbers as the queue), plus every
// student of the campus so a fully paid student is still findable.

const OWING = new Set(['unpaid', 'partial', 'pending_reconciliation', 'monthly_due_soon', 'renew_needed']);
// Statuses the server only sends for a contract it judges fully paid (ContractMoneyState::alertStatus /
// computePackageCountPaymentStatus: Paid flag OR valid invoice payments, invoices that still owe win).
const PAID = new Set(['paid', 'renew_needed', 'monthly_due_soon']);

const dayStart = (d) => new Date(`${String(d).slice(0, 10)}T00:00:00`);
const todayYmd = () => ymdInTaipei();

/** D8: a future due date is 'owed later'; no due date or due by today counts now. One rule for list and panel. */
export const isDueLater = (dueDate, today = todayYmd()) => Boolean(dueDate) && dayStart(dueDate) > dayStart(today);

/** Split open invoice balances [{ amount, due_date }] into owed-now / owed-later (same rule as the student list). */
export function splitOwed(items, today = todayYmd()) {
  let now = 0; let later = 0;
  for (const it of items || []) {
    const amount = Number(it.amount || 0);
    if (amount <= 0) continue;
    if (isDueLater(it.due_date, today)) later += amount; else now += amount;
  }
  return { now, later };
}

/**
 * What one alert row still owes, per bill: every open period when the server sends `open_periods` (same invoices the
 * student panel sums), else the single bill `payable_outstanding` describes (package rows, older payloads).
 */
export function owedItems(r) {
  if (Array.isArray(r.open_periods) && r.open_periods.length) {
    return r.open_periods.map((p) => ({ amount: Number(p.outstanding || 0), due_date: p.due_date || null }));
  }
  // #4011: a shared package row owes the sum of its member bills; payable_outstanding is only the bill 登記收款 collects.
  // Only a count-mode package whose money comes from bills; an unbilled / monthly package's outstanding is an estimate.
  if (r.package_id != null && r.schedule_mode === 'count' && r.payable_status !== 'unbilled' && r.outstanding != null) return [{ amount: Number(r.outstanding), due_date: r.due_date || null }];
  return [{ amount: Number(r.payable_outstanding ?? 0), due_date: r.due_date || null }];
}

/**
 * Founder D2 (in-app #394): an open bill whose amount is still to be confirmed (server `amount_review`).
 * The amount is the server's `pending_confirmation_amount`, the same resolver field 已結清 → 待核對 shows.
 */
export const isPendingConfirmation = (r) => r?.payment_status === 'amount_review' || r?.amount_pending_confirmation === true;
export const pendingReviewAmount = (r) => (isPendingConfirmation(r) ? Math.max(0, Number(r.pending_confirmation_amount ?? 0)) : 0);

/** Total a row still owes (all open bills); the campus-wide totals use the same number as the student list. */
export const rowOwedTotal = (r) => owedItems(r).reduce((sum, it) => sum + Math.max(0, it.amount), 0);

/** 「課程 000123」: the one contract reference the queue, the student list and the course page all show. */
export function formatCourseRef(id) {
  const n = Number(id);
  return Number.isInteger(n) && n > 0 ? `課程 ${String(n).padStart(6, '0')}` : '課程';
}

/**
 * The course number typed in a search box: `4635`, `004635`, `#4635` or `課程 004635`. Null when the text is not one.
 * Mirrors StudentClass::idFromSearch on the server.
 */
export function courseNumberFromSearch(text) {
  const m = /^\s*(?:課程)?\s*#?\s*0*([1-9]\d{0,7})\s*$/.exec(String(text ?? ''));
  return m ? Number(m[1]) : null;
}

/** "2026-09-01 ~ 2026-12-31"; a missing end shows as an em dash (same as the queue table). */
export const formatCoursePeriod = (start, end) => (start || end ? `${start ? String(start).slice(0, 10) : '—'} ~ ${end ? String(end).slice(0, 10) : '—'}` : '—');

/**
 * @param {Array} alertRows rows from GET /alerts/tuition
 * @param {Array} students  [{ id, name }] of the campus (may be empty)
 * @param {string} today    YYYY-MM-DD
 */
export function buildStudentBillingRows(alertRows, students = [], today = ymdInTaipei()) {
  const byStudent = new Map();
  const ensure = (id, name) => {
    if (!byStudent.has(id)) {
      byStudent.set(id, {
        student_id: id, student_name: name || '', owed_now: 0, owed_later: 0, open_contracts: 0,
        waiting_confirm: 0, pending_review_amount: 0, pending_review_count: 0,
        overdue_days: 0, last_paid_at: null, first_class_id: null, confirm_class_id: null, record_class_id: null, unbilled_class_id: null, contracts: [], notes: [], unbilled: 0, has_paid: false, legacy_flag_only: 0, renewing: 0, min_remaining: null, remaining_hint: '',
      });
    }
    return byStudent.get(id);
  };
  const now = dayStart(today);

  for (const r of alertRows || []) {
    const id = Number(r.student_id);
    if (!id) continue;
    const row = ensure(id, r.student_name);
    row.first_class_id ??= r.id != null ? Number(r.id) : null;
    if (r.last_paid_at && (!row.last_paid_at || r.last_paid_at > row.last_paid_at)) row.last_paid_at = r.last_paid_at;
    // Facts the old queue table showed beside the row and the list must not lose (director-facing, no dates are shifted).
    const money = (v) => 'NT$ ' + Number(v || 0).toLocaleString('zh-TW');
    const who = r.subject ? `${r.subject}：` : '';
    const overlap = formatNewerCourseOverlapWarning(r);
    if (overlap.show) row.notes.push(`${who}${overlap.primary}`);
    if (r.invoice_amount_discrepancy) row.notes.push(`${who}依實際 ${r.invoice_period_sessions} 堂計算（原始帳單 ${money(r.invoice_stored_amount)}；實際計算 ${money(r.invoice_computed_amount)}）`);
    if (r.id != null) {
      row.contracts.push({
        id: Number(r.id), ref: formatCourseRef(r.id), period: formatCoursePeriod(r.course_start_date, r.course_end_date),
        owed: OWING.has(r.payment_status) && !isPendingConfirmation(r) ? rowOwedTotal(r) : 0, paid: Number(r.paid_amount ?? 0),
        pending_review: pendingReviewAmount(r),
        // in-app #465: the per-course table that showed 剩餘堂數 was removed (#4715); each contract line carries it again.
        subject: r.subject || '',
        remaining: r.schedule_mode === 'date' || r.remaining_sessions == null ? null : Math.max(0, Number(r.remaining_sessions)),
      });
      // in-app #495: a contract already renewed by a newer one is not the student's lessons-left signal.
      // in-app #467: the student's fewest lessons left, so the list can sort by it like the old 剩餘堂數 column (#309).
      const left = row.contracts[row.contracts.length - 1].remaining;
      if (left !== null && r.renewed_by_newer_course !== true && (row.min_remaining === null || left < row.min_remaining)) {
        row.min_remaining = left;
        row.remaining_hint = `${r.subject ? `${r.subject} ` : ''}剩 ${left} 堂`;
      }
    }
    // in-app #407 / #4123: 已收 follows the server's authoritative paid status only. A payment date alone
    // (legacy PayDate, an earlier term's payment) is not proof the contract is paid, nor is the raw `paid` flag
    // when the invoices say it still owes.
    const paidSignal = PAID.has(r.payment_status);
    // #4114 (Founder Q3): paid by the legacy flag alone is 需核對, not 已收; still not owed (status unchanged).
    if (paidSignal && isLegacyPaidFlagOnly(r)) row.legacy_flag_only += 1;
    else if (paidSignal) row.has_paid = true;
    // The old queue's 續課/將到期 tab: few lessons left (renew_needed) or a monthly term ending (monthly_due_soon).
    if (r.renewed_by_newer_course !== true && (r.payment_status === 'renew_needed' || r.payment_status === 'monthly_due_soon')) row.renewing += 1;
    if (r.payment_status === 'pending_report') { row.waiting_confirm += 1; row.confirm_class_id ??= r.id != null ? Number(r.id) : null; }
    // Founder D2: 金額待確認 is its own line, never part of owed_now / owed_later.
    if (pendingReviewAmount(r) > 0) {
      row.pending_review_amount += pendingReviewAmount(r);
      row.pending_review_count += 1;
    }
    if (!OWING.has(r.payment_status) || isPendingConfirmation(r)) continue;
    const items = owedItems(r);
    // in-app #407: an owing contract with no bill yet must not read as 已收.
    if (!items.some((it) => it.amount > 0)) { if (r.payable_status === 'unbilled' && !paidSignal) { row.unbilled += 1; row.unbilled_class_id ??= r.id != null ? Number(r.id) : null; } continue; }
    row.open_contracts += 1;
    for (const it of items) {
      if (it.amount <= 0) continue;
      // D8: due by today counts now; a future due date is "之後還會到期".
      if (isDueLater(it.due_date, today)) {
        row.owed_later += it.amount;
      } else {
        row.owed_now += it.amount;
        row.record_class_id ??= r.id != null ? Number(r.id) : null;
        if (it.due_date) row.overdue_days = Math.max(row.overdue_days, Math.round((now - dayStart(it.due_date)) / 86400000));
      }
    }
  }
  for (const s of students || []) ensure(Number(s.id), s.name);

  return [...byStudent.values()].sort((a, b) => b.owed_now - a.owed_now
    || b.waiting_confirm - a.waiting_confirm
    || b.owed_later - a.owed_later
    || a.student_name.localeCompare(b.student_name, 'zh-Hant'));
}

/**
 * Billing UX F-2 (L3): the one button a list row offers, named after the result. It only picks which contract the
 * drawer opens on; the drawer decides (with the same card rules) whether the form can really open.
 */
export function rowPrimaryAction(r) {
  if (r.waiting_confirm > 0 && r.confirm_class_id) return { kind: 'confirm', label: '確認入帳', classId: r.confirm_class_id };
  if (r.owed_now > 0 && r.record_class_id) return { kind: 'record', label: '登記收款', classId: r.record_class_id };
  // Spec T3: an unbilled student's button opens the drawer's issue dialog directly.
  if (r.unbilled > 0 && r.unbilled_class_id) return { kind: 'issue', label: '開帳單', classId: r.unbilled_class_id };
  return null;
}

export const STUDENT_FILTERS = {
  all: { label: '全部', test: () => true },
  owing: { label: '有未繳', test: (r) => r.owed_now > 0 },
  confirm: { label: '待確認入帳', test: (r) => r.waiting_confirm > 0 },
  pending_review: { label: '需核對金額', test: (r) => r.pending_review_count > 0 },
  renew: { label: '需續課', test: (r) => r.renewing > 0 },
  clear: { label: '沒有未繳', test: (r) => r.owed_now === 0 && r.owed_later === 0 && r.waiting_confirm === 0 && !r.unbilled && !r.pending_review_count },
};
