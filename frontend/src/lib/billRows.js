import { ymdInTaipei } from './sessionDates.js';
import { isLegacyPaidFlagOnly, LEGACY_FLAG_UNVERIFIED_HELP, LEGACY_FLAG_UNVERIFIED_LABEL, REPORT_STATUS_LABELS, reviewReasonFixes, TUITION_STATUS_CONFIG, WAIVED_LABEL } from './courseMoneyState.js';
import { formatCoursePeriod, isDueLater, isPendingConfirmation, owedItems, pendingReviewAmount, splitOwed } from './studentBillingRows.js';
import { formatNewerCourseOverlapWarning } from './studentClassDisplay.js';
import { slipAvailability } from './billingDocState.js';

// Billing v3 (PRD §0): one row per contract that needs something, built from the same /alerts/tuition rows as before.
// `kind` drives the chip, the primary button and which rows can be batched together.
export const BILL_KINDS = ['confirm', 'owing', 'issue', 'review', 'paid', 'waived'];
export const TODO_KINDS = ['confirm', 'owing', 'issue', 'review'];

const OWING = new Set(['unpaid', 'partial', 'pending_reconciliation', 'monthly_due_soon', 'renew_needed']);
const PAID = new Set(['paid', 'renew_needed', 'monthly_due_soon', 'free']);
const KIND_ORDER = Object.fromEntries(BILL_KINDS.map((k, i) => [k, i]));
const dayStart = (d) => new Date(`${String(d).slice(0, 10)}T00:00:00`);
const money = (v) => `NT$ ${Number(v || 0).toLocaleString('zh-TW')}`;

function kindOf(r, items) {
  const s = r.payment_status;
  if (s === 'pending_report' || r.latest_payment_report_id) return 'confirm';
  if (isPendingConfirmation(r) || (PAID.has(s) && isLegacyPaidFlagOnly(r))) return 'review';
  if (s === 'waived' || r.closed_reason === 'waived') return 'waived';
  if (OWING.has(s) && items.some((it) => it.amount > 0)) return 'owing';
  // Same renew threshold/status as the old 需續課 chip: the server's renew_needed / monthly_due_soon.
  if (r.renewed_by_newer_course !== true && (s === 'renew_needed' || s === 'monthly_due_soon')) return 'issue';
  if (OWING.has(s) && !PAID.has(s) && r.payable_status === 'unbilled') return 'issue';
  return PAID.has(s) ? 'paid' : 'review'; // never drop a row: an unknown state is something to check
}

function labelOf(kind, r, owedNow) {
  if (kind === 'confirm') return REPORT_STATUS_LABELS.pending;
  if (kind === 'review') return isLegacyPaidFlagOnly(r) ? LEGACY_FLAG_UNVERIFIED_LABEL : '需核對';
  if (kind === 'waived') return WAIVED_LABEL;
  if (kind === 'paid') return REPORT_STATUS_LABELS.confirmed;
  if (kind === 'issue') return r.payment_status === 'renew_needed' || r.payment_status === 'monthly_due_soon' ? TUITION_STATUS_CONFIG[r.payment_status].label : '要開帳單';
  if (owedNow <= 0) return '快到期';
  return r.payment_status === 'partial' || r.payment_status === 'pending_reconciliation' ? TUITION_STATUS_CONFIG[r.payment_status].label : TUITION_STATUS_CONFIG.unpaid.label;
}

function hintOf(kind, r) {
  if (kind === 'confirm') return '家長已回報';
  if (kind === 'owing' && r.payment_status === 'partial' && Number(r.paid_amount) > 0) return `已收 ${money(r.paid_amount)}`;
  // #5866: a finished package month with no bill yet; the amount is what 開整包帳單 will bill (held lessons).
  if (kind === 'issue' && r.package_month_period) return `${Number(r.monthly_sessions) || 0} 堂，應收 ${money(r.estimated_amount)}`;
  return '';
}

// Notes the old list carried beside a row (#1100 期間重疊, 依實際堂數計算): always shown, never replaced by a hint.
function warningsOf(r) {
  const who = r.subject ? `${r.subject}：` : '';
  const out = [];
  const overlap = formatNewerCourseOverlapWarning(r);
  if (overlap.show) out.push(`${who}${overlap.primary}`);
  if (r.invoice_amount_discrepancy) out.push(`${who}依實際 ${r.invoice_period_sessions} 堂計算（原始帳單 ${money(r.invoice_stored_amount)}；實際計算 ${money(r.invoice_computed_amount)}）`);
  // #6124: only the reasons; billWarningActions() gives the buttons and the guide shows the step (fixStepOf).
  const fixes = reviewReasonFixes(r.review_reasons);
  if (fixes.length) out.push(`${fixes.map((f) => f.label).join('、')}。`);
  return out;
}
/** One next step for a 需核對 row, the one only HQ can do first. Too long for a list row: the billing guide shows it. */
function fixStepOf(r) {
  const fixes = reviewReasonFixes(r.review_reasons);
  return (fixes.find((f) => f.hq) || fixes[0])?.text || '';
}

/**
 * @param {Array} alertRows rows from GET /alerts/tuition
 * @param {string} today    YYYY-MM-DD
 */
export function billRows(alertRows, today = ymdInTaipei()) {
  const seen = new Set();
  const out = (alertRows || []).map((r, i) => {
    const items = owedItems(r);
    const { now: owed, later } = splitOwed(items, today);
    const kind = kindOf(r, items);
    const dues = items.filter((it) => it.amount > 0 && it.due_date && !isDueLater(it.due_date, today)).map((it) => String(it.due_date).slice(0, 10)).sort();
    const nextDue = dues[0] || items.filter((it) => it.amount > 0 && it.due_date).map((it) => String(it.due_date).slice(0, 10)).sort()[0] || null;
    const base = r.id != null ? `c${r.id}` : r.package_id != null ? `p${r.package_id}${r.package_month_period ? `-${r.package_month_period}` : ''}` : `i${i}`;
    const key = seen.has(base) ? `${base}-${i}` : base;
    seen.add(base);
    const remaining = r.schedule_mode === 'date' || r.remaining_sessions == null ? null : Math.max(0, Number(r.remaining_sessions));
    return {
      key, kind, src: r,
      class_id: r.id ?? null,
      package_id: r.package_id ?? null,
      student_id: Number(r.student_id) || null,
      student_name: r.student_name || '',
      subject: r.subject || '',
      period: remaining !== null ? `剩 ${remaining} 堂` : formatCoursePeriod(r.course_start_date, r.course_end_date),
      // One scope for the money columns (all open periods due by today): 應收 = 已收 + 未收, never one invoice's amount.
      owed: kind === 'owing' ? owed : 0,
      paid: Number(r.paid_amount) || 0,
      payable: (Number(r.paid_amount) || 0) + (kind === 'owing' ? owed : 0),
      owed_later: later,
      due_date: nextDue,
      overdue_days: kind === 'owing' && dues[0] ? Math.max(0, Math.round((dayStart(today) - dayStart(dues[0])) / 86400000)) : 0,
      remaining,
      sort_remaining: r.renewed_by_newer_course === true ? null : remaining, // in-app #495: a renewed contract is not the lessons-left signal
      review_amount: pendingReviewAmount(r),
      warnings: warningsOf(r),
      fix_step: fixStepOf(r),
      label: labelOf(kind, r, owed),
      hint: hintOf(kind, r),
      help: kind === 'review' && isLegacyPaidFlagOnly(r) ? LEGACY_FLAG_UNVERIFIED_HELP : '',
    };
  });
  return out.sort((a, b) => KIND_ORDER[a.kind] - KIND_ORDER[b.kind] || b.overdue_days - a.overdue_days || b.owed - a.owed
    || a.student_name.localeCompare(b.student_name, 'zh-Hant'));
}

/** A paid count contract that only needs renewing (#4919 rule of the list's 續課 button): there is no bill to issue. */
export const isPaidCountRenewal = (b) => b.kind === 'issue' && b.src.schedule_mode === 'count' && b.src.payment_status === 'renew_needed'
  && !b.package_id && Number.isSafeInteger(Number(b.class_id)) && Number(b.class_id) > 0
  && Number.isSafeInteger(b.student_id) && b.student_id > 0;

const md = (d) => { const [, m, day] = String(d).slice(0, 10).split('-'); return `${Number(m)}/${Number(day)}`; };
/** The 到期／逾期 cell of a row (the server export has a PHP twin, BillRowText; fixtures keep them equal). */
export const billDueText = (b) => (b.overdue_days > 0 ? `逾期 ${b.overdue_days} 天` : b.due_date && b.kind === 'owing' ? `${md(b.due_date)} 到期` : '—');

/** Per-kind counts, plus `todo` (the 要處理 union). */
export function billCounts(rows) {
  const c = Object.fromEntries(BILL_KINDS.map((k) => [k, 0]));
  for (const r of rows || []) c[r.kind] += 1;
  c.todo = TODO_KINDS.reduce((n, k) => n + c[k], 0);
  return c;
}

/**
 * #6124: a warning always carries a button that deals with it. `id` is a ⋯ menu id of the page (onBillMenu).
 * 已核對 only where the server takes it: one course, nothing owed in any period, no lesson without a bill.
 */
const LESSON_WITHOUT_BILL = ['unbilled_month', 'billing_period_invalid', 'month_double_counted', 'outside_contract_sessions', 'no_held_lesson'];
export function billWarningActions(b) {
  const fixes = reviewReasonFixes(b.src.review_reasons);
  const overlap = formatNewerCourseOverlapWarning(b.src).show;
  const recounted = Boolean(b.src.invoice_amount_discrepancy);
  if (!fixes.length && !overlap && !recounted) return [];
  const out = [
    ...(b.class_id != null && recounted ? [{ id: 'sessions', label: '上課明細' }] : []),
    ...(b.class_id != null && (overlap || fixes.some((f) => f.action === 'course')) ? [{ id: 'course', label: '到課程處理' }] : []),
    ...(fixes.some((f) => f.hq) ? [{ id: 'ask-hq', label: '回報給總部' }] : []),
    ...(fixes.length && b.class_id != null && b.package_id == null && b.kind === 'review' && b.src.outstanding != null && Number(b.src.outstanding) === 0
      && !fixes.some((f) => LESSON_WITHOUT_BILL.includes(f.code)) ? [{ id: 'checked', label: '已核對' }] : []),
  ];
  return out.length ? out : [{ id: 'student', label: '看帳務' }];
}

/**
 * The ⋯ menu of a bill row (and of its quick view): light actions first, then after the divider the dangerous ones, only
 * where the page allows them (same guards as the drawer's contract card). `rowActions` = { [contractId]: { waive, void, settle } }.
 */
export function billMenuGroups(b, { rowActions = {}, canDocs = false } = {}) {
  const a = (b.class_id != null && rowActions[b.class_id]) || {};
  // Only a finished package month has the 開整包帳單 action on this row (BillList.primaryOf).
  const slip = slipAvailability({ ...b.src, id: b.class_id }, canDocs, {
    opensPackageMonth: b.kind === 'issue' && Boolean(b.package_id && b.src.package_month_period),
  });
  const canRefund = b.class_id != null && b.src.schedule_mode !== 'date' && Number(b.src.paid_amount) > 0 && !b.src.closed_reason && !b.src.stop;
  const safe = [
    ...(b.kind === 'confirm' ? [{ id: 'reject', label: '退回' }] : []),
    { id: 'slip', label: '傳繳費單', disabled: !slip.ok, reason: slip.ok ? '' : slip.reason },
    { id: 'student', label: '看學生全部帳務' },
    ...(b.class_id != null ? [{ id: 'sessions', label: '上課明細' }] : []),
    ...(canDocs && b.class_id > 0 && b.student_id > 0 ? [{ id: 'report-bill', label: '回報這筆帳務' }] : []),
  ];
  const danger = [
    ...(a.waive ? [{ id: 'waive', label: '改成不收', danger: true, disabled: Boolean(a.waiveBlock), reason: a.waiveBlock || '' }] : []),
    ...(a.void ? [{ id: 'void', label: '撤銷收款', danger: true }] : []),
    ...(a.settle ? [{ id: 'settle', label: '結案', danger: true }] : []),
    ...(canRefund ? [{ id: 'refund', label: '退費', danger: true }] : []),
  ];
  return [{ id: 'safe', label: '', items: safe }, ...(danger.length ? [{ id: 'danger', label: '', items: danger }] : [])];
}
