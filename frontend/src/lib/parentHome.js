import { canRequestParentLeave } from './parentLeavePolicy';

const WEEKDAYS = ['日', '一', '二', '三', '四', '五', '六'];
const ymd = (v) => String(v ?? '').substring(0, 10);
const dayNumber = (s) => {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s);
  return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) / 86400000 : null;
};
const md = (s) => { const m = /^\d{4}-(\d{2})-(\d{2})$/.exec(s); return m ? `${+m[1]}/${+m[2]}` : ''; };

/** 下一堂課: first upcoming session still on the calendar. `today` is a YYYY-MM-DD string. */
export function pickNextLesson(sessions, today, { actionsEnabled = true } = {}) {
  const s = (Array.isArray(sessions) ? sessions : []).find((x) => (
    ['scheduled', 'rescheduled', 'leave_requested'].includes(String(x?.Status || '').toLowerCase())
    && ymd(x?.SessionDate) >= today
    && x?.is_past_or_started !== true
  ));
  if (!s) return null;
  const date = ymd(s.SessionDate);
  const d = dayNumber(date);
  const t = dayNumber(today);
  return {
    session: s,
    dateLabel: md(date),
    weekday: d == null ? '' : WEEKDAYS[new Date(d * 86400000).getUTCDay()],
    time: String(s.StartTime || '').substring(0, 5),
    subject: s.Subject || '課程',
    teacher: s.teacher_name || '',
    daysLeft: d == null || t == null ? null : d - t,
    leaveRequested: String(s.Status).toLowerCase() === 'leave_requested',
    canLeave: canRequestParentLeave(s, actionsEnabled),
  };
}

const netPaid = (inv) => (inv.payments || []).reduce((sum, p) => {
  const a = Number(p?.Amount) || 0;
  return sum + (String(p?.Method || '') === 'void' ? -Math.abs(a) : a);
}, 0);

export const isEstimateBill = (i) => String(i?.Status ?? i?.status ?? '').toLowerCase() === 'estimate';

/** Updated dashboards carry one balance for the active student and campus selection. */
export function pickAmountDueForDashboard(dashboard) {
  if (!Object.hasOwn(dashboard, 'amount_due') && !Object.hasOwn(dashboard, 'invoices_available')) {
    return pickAmountDue(dashboard.invoices, dashboard.payment_alerts);
  }
  const { amount_due: amount, amount_due_status: status, amount_due_count: count } = dashboard;
  const dueDateLabel = md(ymd(dashboard.amount_due_date));
  const review = { amount: null, review: true, count: 0, dueDateLabel: '' };
  if (!dashboard.invoices_available || !Array.isArray(dashboard.invoices) || !Number.isSafeInteger(count) || count < 0) return review;
  if (amount === 0 && ['paid', 'not_due'].includes(status) && count === 0) return null;
  if (amount === null && status === 'unbilled' && count === 0) return { amount: null, count, dueDateLabel: '' };
  if (status === 'unpaid' && Number.isSafeInteger(amount) && amount > 0 && count > 0) return { amount, count, dueDateLabel };
  return { ...review, count, dueDateLabel };
}

/** Older dashboards lack the server summary. Reuse the row balance until the server is updated. */
export function pickAmountDue(invoices, paymentAlerts) {
  const list = (Array.isArray(invoices) ? invoices : []).filter((i) => !isEstimateBill(i))
    .map((i) => ({ ...invoiceMoney(i), dueDate: ymd(i.DueDate), classId: Number(i.StudentClassID ?? i.student_class_id) }));
  const staleSuspect = list.some((i) => i.status === 'review_required');
  const open = list.filter((i) => i.due > 0);
  const dates = open.map((i) => i.dueDate).filter(Boolean).sort();
  const dueDateLabel = dates[0] ? md(dates[0]) : '';
  // An unpaid course with no open bill (resolver `unbilled`) still owes, but has no invoice amount here.
  // Matched by course: any alerted course without an open bill makes the total unknown, never a short sum.
  const billed = new Set(open.map((i) => i.classId));
  const unbilled = (Array.isArray(paymentAlerts) ? paymentAlerts : []).some((a) => !billed.has(Number(a?.class_id)));
  // Nothing billed yet: owed but amount unknown (有課程待繳). Some billed, some not: 確認中 rather than a short sum.
  if (staleSuspect || (unbilled && open.length)) return { amount: null, dueDateLabel, review: true, count: open.length };
  if (open.length) return { amount: open.reduce((sum, i) => sum + i.due, 0), dueDateLabel, count: open.length };
  return unbilled ? { amount: null, dueDateLabel: '', count: 0 } : null;
}

/**
 * One bill as a parent reads it: how much the bill is, how much came in, how much is left.
 * Same payment arithmetic as pickAmountDue, so the 繳費 tab and the home card never disagree.
 * status: paid | partial | unpaid | estimate | review_required (stored "paid" but the payments fall short: no amount is claimed).
 */
export function invoiceMoney(inv) {
  const total = Number(inv?.TotalAmount ?? inv?.total_amount) || 0;
  if (isEstimateBill(inv)) return { total, paid: 0, due: 0, status: 'estimate' };
  const storedPaid = String(inv?.Status ?? inv?.status ?? '').toLowerCase() === 'paid';
  let paid;
  let due;
  if (inv && (Object.hasOwn(inv, 'amount_due') || Object.hasOwn(inv, 'amount_applied'))) {
    ({ amount_due: due, amount_applied: paid } = inv);
    if (![due, paid, total].every((value) => Number.isSafeInteger(value) && value >= 0)
      || due + paid !== total || (storedPaid && due > 0)) {
      return { total, paid, due: null, status: 'review_required' };
    }
  } else {
    paid = Array.isArray(inv?.payments) ? Math.min(total, Math.max(0, netPaid(inv))) : (storedPaid ? total : 0);
    if (storedPaid && paid < total) return { total, paid, due: null, status: 'review_required' };
    due = Math.max(0, total - paid);
  }
  return { total, paid, due, status: due === 0 ? 'paid' : paid > 0 ? 'partial' : 'unpaid' };
}

/** 老師的新回饋: latest record with an unread teacher reply, else the latest record. */
export function pickLatestFeedback(records) {
  const list = Array.isArray(records) ? records : [];
  const rec = list.find((r) => r?.parent_feedback?.has_unread_reply) || list[0];
  if (!rec) return null;
  const date = ymd(rec.SessionDate);
  return {
    isNew: !!rec.parent_feedback?.has_unread_reply,
    dateLabel: md(date),
    subject: rec.Subject || '課程',
    text: String(
      (rec.parent_feedback?.has_unread_reply && [...rec.parent_feedback.replies].reverse().find((r) => r.author_role !== 'parent')?.content)
      || rec.Comment || rec.Progress || rec.Content || '',
    ).trim(),
  };
}
