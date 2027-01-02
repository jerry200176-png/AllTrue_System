// F4/F7 single module: every field-alias fallback and verdict about a course row's
// sessions / payment mode / payment labels lives here. Pages ask, they do not read
// RemainingSessions / PackageRemainingSessions / payment_type themselves.
//
// Founder-approved 2026-10-06 (option A): one verdict per course on every page. Monthly is
// payment_type === 'monthly' (case-insensitive); package membership is PackageID or package_id;
// one wording per payment status (see courseMoneyState.test.js). Remaining per-caller options
// (pascalAlias, fallbackToPurchased) are session-count display aliases, not money status.

import { isCourseSettled } from './paymentStatus.js';

/** 低堂數門檻：剩餘 <= 2 視為即將用完 */
export const LOW_SESSIONS_THRESHOLD = 2;

/**
 * Number(v) when finite, else null. Mirrors the old page parseCourseNumber: explicit `null`
 * coerces to 0 (Number(null)); only undefined/NaN/Infinity/junk give null.
 */
export const finiteOrNull = (value) => {
  const n = Number(value);
  return Number.isFinite(n) ? n : null;
};

/** a number the server sent, else null (null means "not sent", not 0) */
const sentNumber = (value) => (value == null ? null : finiteOrNull(value));

export const isLowRemaining = (remaining) => remaining != null && remaining <= LOW_SESSIONS_THRESHOLD;

/** 'empty' (<=0) | 'low' (<=2) | 'watch' (<=watchAt) | 'ok'. Pages map tone -> their own colour. */
export const remainingTone = (remaining, { watchAt = 4 } = {}) => {
  const r = remaining ?? 0;
  if (r <= 0) return 'empty';
  if (isLowRemaining(r)) return 'low';
  if (r <= watchAt) return 'watch';
  return 'ok';
};

// ── package pool ─────────────────────────────────────────────
/** PackageID or package_id > 0 */
export const isPackageMember = (course) => Number(course?.PackageID ?? course?.package_id ?? 0) > 0;

/** own-course remaining (`remaining_sessions` ?? `RemainingSessions`), null when absent */
export const ownRemainingSessions = (course) => sentNumber(course?.remaining_sessions ?? course?.RemainingSessions);

/** pool remaining, null when absent. pascalAlias:false = CourseManagement display, which never honored PackageRemainingSessions */
export const poolRemainingSessions = (course, { pascalAlias = true } = {}) => (
  sentNumber(pascalAlias
    ? (course?.package_remaining_sessions ?? course?.PackageRemainingSessions)
    : course?.package_remaining_sessions)
);

/** pool total, null when absent. fallbackToPurchased: StudentsList/CourseManagement fall back to sessions_purchased and clamp to >= 0. */
export const poolTotalSessions = (course, { fallbackToPurchased = false } = {}) => {
  const base = course?.package_total_sessions ?? course?.PackageTotalSessions;
  if (!fallbackToPurchased) return sentNumber(base);
  const total = Number(base ?? course?.sessions_purchased ?? 0);
  return Number.isFinite(total) && total > 0 ? total : 0;
};

/** pool used as the server counts it (may exceed the total when overused), null when not sent. Never total - remaining (#6612). */
export const poolUsedSessions = (course) => sentNumber(course?.package_used_sessions);

/** this contract's used lessons as the server counts them, null when not sent. Never purchased - remaining (#6612). */
export const ownUsedSessions = (course) => sentNumber(course?.used_sessions ?? course?.sessions_used ?? course?.UsedSessions);

/** purchased sessions of this course (>= 0) */
export const purchasedSessions = (course) => Math.max(0, Number(course?.sessions_purchased ?? course?.SessionCount ?? 0) || 0);

// ── payment mode ─────────────────────────────────────────────
/** The one monthly rule: backend billing type payment_type === 'monthly', case-insensitive */
export const isMonthlyPaymentType = (course) => String(course?.payment_type || '').toLowerCase() === 'monthly';

/** CourseManagement isSessionMode: explicit payment_type wins, else purchased > 0 */
export const isSessionPayment = (course) => {
  const paymentType = String(course?.payment_type || '').trim();
  if (paymentType) return paymentType === 'session';
  return Number(course?.sessions_purchased ?? course?.SessionCount ?? 0) > 0;
};

// ── remaining verdicts ───────────────────────────────────────
/**
 * StudentsList list badge: sessions-only, pool for package members, own count otherwise.
 * Monthly -> never low; package without a finite pool value -> not low.
 */
export const isSessionPaymentLow = (course) => {
  if (isMonthlyPaymentType(course)) return false;
  if (isPackageMember(course)) {
    const pr = Number(course?.package_remaining_sessions ?? NaN);
    return Number.isFinite(pr) && pr <= LOW_SESSIONS_THRESHOLD;
  }
  return isLowRemaining(ownRemainingSessions(course));
};

/**
 * StudentsList 加購堂數 modal: pool or own, missing -> 0 (so missing counts as low).
 * No monthly exclusion and no Pascal alias — kept as-is from the page.
 */
export const modalRemainingSessions = (course) => (
  isPackageMember(course) ? (course?.package_remaining_sessions ?? 0) : (course?.remaining_sessions ?? 0)
);

/** StudentsList 堂數進度條; null for package members / monthly / unverifiable data */
export const courseProgress = (course) => {
  if (isPackageMember(course)) return null;
  if (isMonthlyPaymentType(course)) return null;
  const total = finiteOrNull(course?.sessions_purchased);
  const remaining = ownRemainingSessions(course);
  const used = ownUsedSessions(course);
  if (total == null || total <= 0 || remaining == null || remaining < 0 || used == null) return null;
  const boundedUsed = Math.min(total, Math.max(0, used));
  return {
    total,
    remaining,
    used: boundedUsed,
    percent: Math.min(100, Math.max(0, Math.round((boundedUsed / total) * 100))),
  };
};

// ── closed-reason verdict ────────────────────────────────────
/** Reasons that put a course in the "已結案" family (CourseManagement callout / status label). */
const CLOSED_REASONS = ['settled', 'settled_pending', 'waived', 'contract_amended', 'completed', 'converted_trial'];
export const isClosedReason = (reason) => CLOSED_REASONS.includes(reason);

/**
 * A degraded fallback row (`_noncanonical`) that lacks the inputs the legacy inference needs: no status, or no way to
 * tell session from monthly (neither payment_type nor a purchased-session count). Server rows are never unknown:
 * they carry their own `history_reason`. The page keeps such a row in the working section and says it is unclassified.
 */
export const classificationUnknown = (course) => {
  if (!course?._noncanonical) return false;
  if (!String(course?.status || '').trim()) return true;
  const hasMode = String(course?.payment_type || '').trim() !== ''
    || course?.sessions_purchased != null || course?.SessionCount != null;
  return !hasMode;
};

/**
 * The one closed-reason verdict. Server `closed_reason` wins; for rows without one an inactive
 * monthly/non-session course follows the server `history_reason` (null = 暫停, #6456; 'completed' when
 * no server verdict is present), and a session-mode course counts as 'completed' with the
 * server saying paid (`isCourseSettled === true`, so `_noncanonical` rows never count) and a known
 * own remaining <= 0 (missing remaining is not "used up").
 */
export const closedReason = (course) => {
  if (course?.closed_reason) return course.closed_reason;
  if (String(course?.status || '').toLowerCase() !== 'inactive') return null;
  // in-app #540: unknown is not history. A fallback row that cannot tell session mode from monthly must not
  // fall into the `!isSessionPayment` default below and read as 'completed'.
  if (classificationUnknown(course)) return null;
  // #6456: a monthly pause keeps no closed_reason; on a server row its history_reason says whether it has finished.
  if (!isSessionPayment(course)) return !course?._noncanonical && course?.history_reason !== undefined ? course.history_reason || null : 'completed';
  const remaining = ownRemainingSessions(course);
  return isCourseSettled(course) === true && remaining != null && remaining <= 0 ? 'completed' : null;
};

/**
 * Money verdict of a closed course. settled_pending follows the server verdict: 'settled' (paid/free), 'review'
 * (payment_status review_required: money received, billing month needs checking), else 'pending' (unpaid, partial,
 * missing, `_noncanonical`). Other results: 'pending' (an amended contract the server says is not settled), 'unknown' (an amended contract without a server verdict, e.g. a `_noncanonical` fallback row:
 * never 已結算), 'settled' (an amended contract that is paid/free), null for every other row.
 */
export const closedPaymentState = (course) => {
  const reason = closedReason(course);
  if (reason === 'settled_pending') {
    // A legacy Paid flag with no payment record is 需核對, never a settlement claim.
    if (isLegacyPaidFlagOnly(course)) return 'review';
    if (isCourseSettled(course) === true) return 'settled';
    return String(course?.payment_status).toLowerCase() === 'review_required' ? 'review' : 'pending';
  }
  if (reason !== 'contract_amended') return null;
  const settled = isCourseSettled(course);
  if (settled === null) return 'unknown';
  return settled ? 'settled' : 'pending';
};

// ── 進行中 / history (server-owned, in-app #427) ─────────────
// The student-classes list computes these once (backend StudentClassActivity); the same verdict drives the
// 「已有進行中課程」 prompt and the create-time duplicate guard. Pages read the flags, never re-derive them.

/**
 * Why the row is history ('completed' | 'settled' | 'settled_pending' | 'waived' | 'converted_trial' | …), or null.
 * A degraded fallback row (`_noncanonical`, no server verdict) only shows its recorded closure (closedReason).
 */
export const courseHistoryReason = (course) => (
  course?._noncanonical ? closedReason(course) : (course?.history_reason || null)
);

/** 進行中: running and not history (paused courses are not 進行中 but stay in the active section). */
export const isActiveCourse = (course) => (course?._noncanonical
  ? String(course?.status || '').toLowerCase() !== 'inactive' && courseHistoryReason(course) === null
  : course?.is_active_course === true);

/** 課程管理 keeps 待對帳結案 rows in its working list (that is where they are reconciled); everything else follows the server. */
export const isCourseManagementHistory = (course) => {
  const reason = courseHistoryReason(course);
  return reason !== null && reason !== 'settled_pending';
};

/**
 * #6456 / in-app #680: true when the course or any of its monthly billing periods is still
 * `month_open` (stopped mid-month, awaiting month-end settlement). Mirrors WaiveGate: even when
 * an older unpaid period drives the top-level summary `payment_status`, WaiveGate refuses waiving
 * until every open month has finished.
 */
export const hasMonthOpenPeriod = (course) => {
  if (String(course?.payment_status ?? '').toLowerCase() === 'month_open') return true;
  const summary = course?.monthly_payment;
  if (!summary) return false;
  if (String(summary.payment_status ?? '').toLowerCase() === 'month_open') return true;
  return Array.isArray(summary.periods) && summary.periods.some(
    (p) => p?.month_open === true || String(p?.payment_status ?? '').toLowerCase() === 'month_open',
  );
};

/**
 * #6456 / in-app #610: whether CourseManagement offers 改成「不收了」 for a closed course row.
 * Mirrors WaiveGate's client-known preconditions: pending closed course, not in a shared package,
 * and no monthly period still `month_open`. The server WaiveGate still enforces the write path.
 */
export const canWaiveClosedCourse = (course) => closedPaymentState(course) === 'pending'
  && !isPackageMember(course)
  && !hasMonthOpenPeriod(course);

/**
 * #6996 (in-app #708): a completed count-mode contract that still has unused purchased lessons
 * (e.g. an attended lesson was cancelled after closure) may book a direct makeup/backfill lesson
 * from history without reopening the whole course. Refunded, waived, and early-settled closures stay blocked.
 */
const MAKEUP_BLOCKED_CLOSURES = ['settled', 'settled_pending', 'usage_settled', 'contract_amended', 'waived', 'refunded', 'converted_trial'];

export const canMakeupClosedCourse = (course) => {
  if (!course || classificationUnknown(course) || !isSessionPayment(course)) return false;
  if (course?.settlement_locked_at) return false;
  // Require persisted closed_reason === 'completed' so frontend eligibility matches backend
  // StudentClass::isCompletedMakeupEligibleCourse() / attendance / RFID / shared-pool predicates 1:1.
  const persisted = String(course?.closed_reason ?? '').toLowerCase();
  if (!persisted || MAKEUP_BLOCKED_CLOSURES.includes(persisted) || persisted !== 'completed') return false;
  if (isPackageMember(course)) {
    const poolRem = poolRemainingSessions(course);
    return poolRem !== null && poolRem > 0;
  }
  const rem = ownRemainingSessions(course);
  return purchasedSessions(course) > 0 && rem !== null && rem > 0;
};

// ── payment-status labels (display only; the server owns the status itself) ──
export const TUITION_STATUS_CONFIG = {
  unpaid: { label: '未繳', cls: 'st-unpaid' },
  partial: { label: '繳了一部分', cls: 'st-partial' },
  waived: { label: '不收了', cls: 'st-paid' },
  pending_report: { label: '待確認入帳', cls: 'st-pending' },
  // Tab/badge (in-app #395-#404): no money received yet. Rows say ended vs paused (ENDED_/PAUSED_PENDING_LABEL).
  pending_reconciliation: { label: '未繳', cls: 'st-pending' },
  // Founder D2 (in-app #394): an open bill whose amount is still to be confirmed. Listed, never summed as owed.
  amount_review: { label: '需核對', cls: 'st-pending' },
  // Founder 2026-12-19 (in-app #680): stopped mid-month, settled at month end; not a review, nothing to collect yet.
  month_open: { label: '本月尚未結束', cls: 'st-pending' },
  paid: { label: '已收', cls: 'st-paid' },
  // #4150: free-gift contract (BillingPayableResolver 'free'). Settled, nothing to collect. Same text as FREE_GIFT_LABEL.
  free: { label: '免費／贈送', cls: 'st-paid' },
  renew_needed: { label: '續課待處理', cls: 'st-renew' },
  monthly_due_soon: { label: '月結將到期', cls: 'st-monthly' },
};
export const WAIVED_LABEL = TUITION_STATUS_CONFIG.waived.label;
// #4150: the ledger row's server verdict (ContractMoneyState::isWaived). A real waiver keeps Paid=0, so never infer it here.
export const isWaivedContract = (course) => course?.waived === true;

// #4114 (Founder Q3): paid only by the legacy Paid / package flag, no Payment on record. Neutral: never green 已收, never 未繳.
// UI/UX #4659 (Q6): the row label is a short status word; the full sentence goes behind a 「?」 / title.
export const LEGACY_FLAG_UNVERIFIED_LABEL = '需核對';
export const LEGACY_FLAG_UNVERIFIED_HELP = '需核對（舊資料標已收，查無收款）';
export const isLegacyPaidFlagOnly = (row) => row?.legacy_paid_flag_only === true;
// Founder GO 2026-10-21: on the ledger card the director gets the next step, not a dead-end label.
export const LEGACY_FLAG_ACTION_HELP = '標已收但查無收款。收過了：補登收款。沒收：改成未繳。';
export const LEGACY_SHARED_PACKAGE_NOTE = '這門課屬於共用方案：方案內所有課程會一起改成未繳。';
export const LEGACY_CONFIRMED_REPORT_HELP = '這門課已有確認過的收款回報，請先在學生帳務的「收款紀錄」核對。';
// The ledger shortcut and card must use the same existing backfill eligibility. In-app #428/#438: every course mode
// (count or monthly, single or in a shared package) resolves the same two ways; a shared package acts on its lead
// card (sharedFollower cards point to it) and the server clears or records the package as one obligation.
export const canResolveLegacyPaidFlag = (course, {
  legacyUnverified, canResolveLegacy, waived, pendingReport, sharedFollower,
} = {}) => Boolean(legacyUnverified && canResolveLegacy && course?.paid === true
  && course.class_type !== 'tutoring' && !course.free_gift_settled && !waived
  && !pendingReport && !sharedFollower);
export const ENDED_PENDING_LABEL = '未繳';
export const ENDED_REVIEW_LABEL = '需核對';
export const REVIEW_REASON_LABELS = {
  billing_period_invalid: '帳單沒有填所屬月份',
  shared_or_multi_line_bill: '帳單含多個項目或其他課程',
  item_period_outside_contract: '帳單期間超出合約日期',
  period_mismatch: '同月份有兩張期間不同的帳單',
  contract_not_covered_to_end: '合約後段沒有帳單涵蓋',
  month_double_counted: '同月份有課不在帳單期間裡',
  amount_discrepancy: '帳單金額和堂數算出的金額不同',
  outside_contract_sessions: '有課排在合約日期外',
  unbilled_month: '有上課月份還沒開帳單',
  no_held_lesson: '這個月已結束，但沒有任何一堂點名上課',
};
// in-app #469: every reason says what to do next (Stripe Radar style: the reason plus its resolution).
// `action: 'course'` adds 到課程處理 (course management on this course); the rest use 繳費明細／已核對 on the row.
// Old months cannot be billed or reissued from the app yet (要開帳單 only proposes the next period; void does not reissue),
// so those point to HQ, as 需補開 does, and never suggest voiding a bill that needs a replacement.
// `hq: true` adds 回報給總部 (帳務重整 §3: a step only HQ can do is a button, never just 「請聯絡總部」).
export const REVIEW_REASON_FIX = {
  billing_period_invalid: { text: '這張帳單沒有所屬月份。舊帳單還不能自己重開，按「回報給總部」請總部更正，不要先作廢。', hq: true },
  shared_or_multi_line_bill: { text: '打開「繳費明細」，確認每一項是哪門課、哪個月；都對、也收齊了，就按「已核對」。' },
  item_period_outside_contract: { text: '打開「繳費明細」看帳單期間：帳單開錯，按「回報給總部」請總部更正（不要先作廢）；課其實要上更久，就按「到課程處理」用「續課」接下一期。', action: 'course', hq: true },
  period_mismatch: { text: '同一個月有兩張期間不同的帳單（例如 1–15 號和 16–30 號，這樣是正常的）。打開「繳費明細」對照兩張的期間；真的重複了，按「回報給總部」請總部更正，不要自己作廢。', hq: true },
  contract_not_covered_to_end: { text: '到期的月份會出現在「要開帳單」；已經上過課卻沒開的月份，按「回報給總部」請總部補開。', hq: true },
  month_double_counted: { text: '這個月有帳單，但有幾堂課不在帳單期間裡（例如帳單寫到 15 號，20 號還有課）。打開「繳費明細」對照帳單期間和上課日期，先確認再處理，不要直接作廢。' },
  amount_discrepancy: { text: '「繳費明細」會列出帳單金額和照堂數算的金額。金額沒錯、也收齊了，就按「已核對」；金額要改，按「回報給總部」請總部更正，不要先作廢（舊月份的帳單還不能自己重開）。', hq: true },
  outside_contract_sessions: { text: '有課排在合約日期外。按「到課程處理」：日期排錯，就把這幾堂改到合約日期內；其實是下一期的課，先「續課」建立下一期，再用「合約／堂次調整」把這幾堂移過去。', action: 'course' },
  no_held_lesson: { text: '這個月沒有點名紀錄。有上課：按「到課程處理」補點名，金額會照上課堂數計算；真的都沒上：按「確認不收」。', action: 'course' },
  unbilled_month: { text: '這個月有上課卻沒有帳單。舊月份還不能自己補開，按「回報給總部」請總部補開這個月的帳單。', hq: true },
};
export const reviewReasonFixes = (codes) => (Array.isArray(codes) ? codes : [])
  .filter((code) => REVIEW_REASON_LABELS[code])
  .map((code) => ({ code, label: REVIEW_REASON_LABELS[code], ...REVIEW_REASON_FIX[code] }));
export const reviewReasonsText = (codes) => (Array.isArray(codes) ? codes.map((code) => REVIEW_REASON_LABELS[code]).filter(Boolean).join('、') : '');
export const reviewReasonText = (course) => reviewReasonsText(course?.monthly_payment?.review_reasons);
export const PAUSED_PENDING_LABEL = '未繳';
// month_open (Founder 2026-12-19, in-app #680): a course stopped mid-month waits for month end; settled then at the lessons held.
export const MONTH_OPEN_LABEL = TUITION_STATUS_CONFIG.month_open.label;
export const INVOICE_STATUS_LABELS = { paid: '已收', unpaid: '未繳', partial: '繳了一部分', void: '已作廢', estimate: '預估', month_open: MONTH_OPEN_LABEL };
// #3991 (Founder 2026-10-13): a NT$0 bill exists only when marked free/gift. Mirrors Invoice::ZERO_REASON_FREE_GIFT.
export const ZERO_REASON_FREE_GIFT = 'free_gift';
export const FREE_GIFT_LABEL = '免費／贈送';
// `voided` only exists in the ledger, the one screen that lists voids.
export const REPORT_STATUS_LABELS = { pending: '待確認入帳', confirmed: '已收', rejected: '已退回', voided: '已撤銷' };

// ── monthly period payment labels (folded from monthlyPaymentDisplay.js) ──
// Review wording only for review cases; any other unmapped status stays neutral (in-app #395-#404).
export const REVIEW_REQUIRED_LABEL = '月結帳單與上課堂數不符，請核對';
export const REVIEW_REQUIRED_SHORT_LABEL = '需核對'; // chip text on the payment page; REVIEW_REQUIRED_LABEL goes in its title
export const UNKNOWN_STATUS_LABEL = '需核對';
export const periodPaymentLabel = (status) => ({
  paid: '已收', unpaid: '未繳', partial: '繳了一部分', pending_report: REPORT_STATUS_LABELS.pending, estimate: '預估', month_open: MONTH_OPEN_LABEL,
  // 'unknown' = sessions with no bill (MonthlyPeriodPaymentService), itself a review case.
  review_required: REVIEW_REQUIRED_LABEL, unknown: REVIEW_REQUIRED_LABEL,
})[status] || UNKNOWN_STATUS_LABEL;

/**
 * The one place a long billing sentence becomes its chip text (UI plan #4659 Q6: chips stay short, the sentence goes in
 * title / accessible name). Pass the badge `label`; labels with no short form come back unchanged.
 */
const SHORT_LABELS = { [REVIEW_REQUIRED_LABEL]: REVIEW_REQUIRED_SHORT_LABEL };
export const shortPaymentLabel = (label) => SHORT_LABELS[label] ?? label;

export function monthlyPaymentLabel(course) {
  const summary = course?.monthly_payment;
  if (!summary) return null;
  if (summary.review_required) return REVIEW_REQUIRED_LABEL;
  if (course.payment_status === 'pending_report' && summary.payment_status === 'unpaid') return `${summary.billing_period} ${periodPaymentLabel('pending_report')}`;
  return `${summary.billing_period} ${periodPaymentLabel(summary.payment_status)}`;
}

// ── course-level payment badge (StudentsList + CourseManagement) ──
export const PAYMENT_STATUS_LOADING_LABEL = '繳費狀態載入中';
const BADGE_TONES = {
  paid: 'settled', free: 'free', partial: 'owing', unpaid: 'owing',
  pending_report: 'review', amount_review: 'review', review_required: 'review', month_open: 'neutral',
};
const NEXT_ACTIONS = { unpaid: 'report_payment', partial: 'report_payment', pending_report: 'view_report' };

/**
 * #4150: the one course payment badge. Returns { label, tone, nextAction }; pages map tone to their
 * own CSS class and nextAction to their own button text. Every server status passes through;
 * a status this does not know is neutral (需核對), never 未繳.
 * tone: anomaly | no_payment | settled | free | owing | review | neutral
 * nextAction: none | report_payment | view_report | billing
 * monthlyPeriod: show the dated monthly period label (課程查找) when the course has one.
 */
export const coursePaymentBadge = (course, { monthlyPeriod = false } = {}) => {
  if (course?.class_type === 'tutoring') {
    return course?.tutoring_billing_anomaly === true
      ? { label: '帳務資料需修正', tone: 'anomaly', nextAction: 'none' }
      : { label: '無須繳費', tone: 'no_payment', nextAction: 'none' };
  }
  if (closedReason(course) === 'waived') return { label: WAIVED_LABEL, tone: 'settled', nextAction: 'billing' };
  // #4114 (Founder Q3): paid by the legacy flag alone (no Payment) is 需核對, never 已收.
  if (isLegacyPaidFlagOnly(course)) return { label: LEGACY_FLAG_UNVERIFIED_HELP, tone: 'review', nextAction: 'billing' };
  if (isCourseSettled(course) === null) return { label: PAYMENT_STATUS_LOADING_LABEL, tone: 'neutral', nextAction: 'billing' };
  const status = String(course.payment_status).toLowerCase();
  const nextAction = NEXT_ACTIONS[status] || 'billing';
  const tone = BADGE_TONES[status] || 'neutral';
  // Count contracts: the director-only server verdict review_required outranks the list's legacy paid/unpaid projection
  // (e.g. own bill paid, shared bill still owes). Monthly courses keep the projection; their review comes through monthly_payment.
  // Package members (their bill sits on the anchor course) and pending reports keep their own label.
  if (course.billing_verdict?.status === 'review_required' && !['review_required', 'pending_report'].includes(status)
    && String(course.ScheduleMode ?? course.schedule_mode ?? '') === 'count' && !isPackageMember(course)) {
    return { label: UNKNOWN_STATUS_LABEL, tone: 'review', nextAction: 'billing' };
  }
  // The free/gift verdict outranks the period label: its NT$0 period reads 已收 or review (Codex P2 on #4204).
  const monthly = monthlyPeriod && status !== 'free' ? monthlyPaymentLabel(course) : null;
  // month_open (Founder 2026-12-19): nothing to collect before month end, so no payment action either.
  if (monthly && course.monthly_payment.payment_status === 'month_open' && !course.monthly_payment.review_required) return { label: monthly, tone: 'neutral', nextAction: 'billing' };
  if (monthly) return { label: monthly, tone: course.monthly_payment.review_required ? 'review' : tone, nextAction };
  if (status === 'review_required') return { label: REVIEW_REQUIRED_LABEL, tone, nextAction };
  return { label: TUITION_STATUS_CONFIG[status]?.label || UNKNOWN_STATUS_LABEL, tone, nextAction };
};

/**
 * 部分繳費 as a status, not as words: true when the badge is an owing one and the status it shows is `partial`
 * (the monthly period's status when the period label is shown, else the course's own). Pages use it to give a part-paid
 * course the warning tone instead of the owing (danger) one, so a wording change in the labels cannot change a colour.
 */
export const isPartialCoursePayment = (course, { monthlyPeriod = false } = {}) => {
  if (coursePaymentBadge(course, { monthlyPeriod }).tone !== 'owing') return false;
  const status = String(course?.payment_status).toLowerCase();
  const summary = course?.monthly_payment;
  const periodShown = monthlyPeriod && status !== 'free' && summary && !summary.review_required;
  return (periodShown ? summary.payment_status : status) === 'partial';
};

const PAYMENT_BADGE_TONES = {
  anomaly: 'danger', owing: 'danger', settled: 'success', free: 'success',
  no_payment: 'neutral', neutral: 'neutral', review: 'warning',
};

export const coursePaymentStatusTone = (course, options) =>
  isPartialCoursePayment(course, options) ? 'warning' : (PAYMENT_BADGE_TONES[coursePaymentBadge(course, options).tone] || 'warning');

// A combined bill belongs to its anchor and the courses identified by its ledger lines (#3912).
export const invoiceCoversCourse = (invoice, courseId) => {
  const covered = Array.isArray(invoice?.covered_student_class_ids) && invoice.covered_student_class_ids.length
    ? invoice.covered_student_class_ids : [invoice?.student_class_id];
  return covered.some(id => Number(id) === Number(courseId));
};

const BILLING_PERIOD_PATTERN = /^\d{4}-(0[1-9]|1[0-2])$/;

export function sharedMonthlyBillForRow(row, rows, ledgerInvoices) {
  const course = row.course;
  const courseId = Number(course?.id);
  const period = course?.monthly_payment?.billing_period;
  if (!(courseId > 0) || !isMonthlyPaymentType(course) || !BILLING_PERIOD_PATTERN.test(period || '')) return null;
  if (!row.invoicesKnown || !row.reportsKnown || row.reports.some(report => report?.status === 'pending')) return null;

  const hasSeparateInvoice = row.invoices.some((invoice) => {
    if (invoice?.status === 'void') return false;
    const invoicePeriod = invoice?.billing_period;
    const balance = invoice?.outstanding_amount;
    const hasNoBalance = balance === 0
      || (typeof balance === 'string' && balance.trim() !== '' && Number(balance) === 0);
    const settledEarlier = invoice?.status === 'paid' && hasNoBalance
      && BILLING_PERIOD_PATTERN.test(invoicePeriod || '') && invoicePeriod < period;
    return !settledEarlier;
  });
  if (hasSeparateInvoice) return null;

  // Only the ledger establishes coverage. An estimate of zero, a matching subject, or a prior month's bill cannot do that.
  const shared = ledgerInvoices.filter(invoice => invoice?.status !== 'void' && invoice?.billing_period === period
    && Number(invoice?.student_class_id) > 0 && Number(invoice.student_class_id) !== courseId
    && invoiceCoversCourse(invoice, courseId));
  if (shared.length !== 1) return null;

  const [invoice] = shared;
  const leadCourse = rows.find(({ course: lead }) => Number(lead?.id) === Number(invoice.student_class_id)
    && lead.class_type !== 'tutoring')?.course;
  return leadCourse ? { leadCourse, isEstimate: invoice.status === 'estimate' } : null;
}

/**
 * in-app #442: members of one count-mode shared package are ONE payment obligation (PaymentReportController: one report
 * covers every member; the ledger gives the package a single lead card). Returns the member course whose billing row
 * carries 繳費單 / 登記繳費回報, or null when `course` is not in such a package. Lead = member holding a pending report, else the one with the open bill,
 * else the first regular (non-tutoring) member that is not settled, else the first member. Monthly members stay per course.
 * @param {{course: object, reports?: object[], invoices?: object[]}[]} rows
 */
export const sharedPackageBillingLead = (course, rows) => {
  const pid = Number(course?.PackageID ?? course?.package_id ?? 0);
  if (!(pid > 0) || !isSessionPayment(course)) return null;
  const members = (rows || []).filter((r) => Number(r.course?.PackageID ?? r.course?.package_id ?? 0) === pid && isSessionPayment(r.course));
  if (members.length < 2) return null;
  // Legacy package whose bills are open on several members: each bill is its own, so every member keeps its actions (ledger rule).
  // #4672: what the bill still owes, not its stored status (a fully collected bill can keep a stale 'unpaid').
  const openBill = (r) => (r.invoices || []).some((i) => Number(i?.outstanding_amount) > 0);
  if (members.filter((r) => r.course.class_type !== 'tutoring').filter(openBill).length > 1) return null;
  const regular = members.filter((r) => r.course.class_type !== 'tutoring');
  const lead = members.find((r) => r.reports?.some((x) => x.status === 'pending'))
    || regular.find(openBill) // its slip/payment resolves that bill, not the package's full estimate
    || regular.find((r) => !['paid', 'free'].includes(String(r.course.payment_status || '')))
    || regular[0] || members[0];
  return lead.course;
};
