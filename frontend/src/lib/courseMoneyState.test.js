import assert from 'node:assert/strict';
import * as M from './courseMoneyState.js';
import { packageMemberSessionSummary } from './packageSessions.js';

// ─── LEGACY ORACLES: verbatim copies of the page code this module replaced. ───
// The fixture table below asserts lib === each legacy copy for every fixture, and the
// DIVERGENCES block pins where the legacy copies disagree with each other.
const parseCourseNumber = (value) => { const n = Number(value); return Number.isFinite(n) ? n : null; };
const legacy = {
  // StudentsList.vue
  slRemaining: (c) => parseCourseNumber(c?.remaining_sessions ?? c?.RemainingSessions),
  slPkgMember: (c) => Number(c?.PackageID ?? c?.package_id ?? 0) > 0,
  slPkgTotal: (c) => { const t = Number(c?.package_total_sessions ?? c?.PackageTotalSessions ?? c?.sessions_purchased ?? 0); return Number.isFinite(t) && t > 0 ? t : 0; },
  slProgress(course) {
    if (legacy.slPkgMember(course)) return null;
    if (String(course?.payment_type || '').toLowerCase() === 'monthly') return null;
    const total = parseCourseNumber(course?.PackageID ? course?.package_total_sessions : course?.sessions_purchased);
    const remaining = parseCourseNumber(course?.PackageID ? course?.package_remaining_sessions : (course?.remaining_sessions ?? course?.RemainingSessions));
    if (total == null || total <= 0 || remaining == null || remaining < 0) return null;
    const reportedUsed = parseCourseNumber(course?.PackageID ? course?.package_used_sessions : (course?.used_sessions ?? course?.sessions_used));
    const used = Math.max(0, reportedUsed == null ? total - remaining : reportedUsed);
    const boundedUsed = Math.min(total, used);
    return { total, remaining, used: boundedUsed, percent: Math.min(100, Math.max(0, Math.round((boundedUsed / total) * 100))) };
  },
  slLow(course) {
    if (String(course?.payment_type || '').toLowerCase() === 'monthly') return false;
    if (course?.PackageID) { const pr = Number(course?.package_remaining_sessions ?? NaN); if (!Number.isFinite(pr)) return false; return pr <= 2; }
    const r = legacy.slRemaining(course); if (r == null) return false; return r <= 2;
  },
  slModalRemaining: (s) => (s?.PackageID ? (s?.package_remaining_sessions ?? 0) : (s?.remaining_sessions ?? 0)),
  // CourseManagement.vue + useCourseSessionsDisplay.js
  cmCloseRemaining: (c) => { const v = Number(c?.remaining_sessions ?? c?.RemainingSessions); return Number.isFinite(v) ? v : null; },
  cmRaw: (c) => { const v = c?.remaining_sessions ?? c?.RemainingSessions; return Number.isFinite(Number(v)) ? Number(v) : null; },
  cmPkgTotal: (c) => { const t = Number(c?.package_total_sessions ?? c?.PackageTotalSessions ?? c?.sessions_purchased ?? 0); return Number.isFinite(t) && t > 0 ? t : 0; },
  cmPkgUsed(c) {
    const total = legacy.cmPkgTotal(c);
    const remaining = Number(c?.package_remaining_sessions ?? c?.PackageRemainingSessions ?? 0);
    const used = total - (Number.isFinite(remaining) ? remaining : 0);
    return used > 0 ? used : 0;
  },
  cmIsSessionMode: (c) => { const t = String(c?.payment_type || '').trim(); if (t) return t === 'session'; return Number(c?.sessions_purchased ?? c?.SessionCount ?? 0) > 0; },
  cmPkgDisplay: (c) => Math.max(0, Number(c?.package_remaining_sessions ?? 0) || 0),
  cmPurchased: (c) => Math.max(0, Number(c?.sessions_purchased ?? c?.SessionCount ?? 0) || 0),
  // ParentPortal.vue
};

// ─── fixture table ───
const F = {
  sessionCourse: { id: 1, payment_type: 'session', sessions_purchased: 10, remaining_sessions: 7, used_sessions: 3 },
  sessionLow: { id: 2, payment_type: 'session', sessions_purchased: 10, remaining_sessions: 2 },
  sessionEmpty: { id: 3, payment_type: 'session', sessions_purchased: 10, remaining_sessions: 0 },
  sessionNoRemaining: { id: 4, payment_type: 'session', sessions_purchased: 10 },
  legacyCapitalized: { id: 5, payment_type: 'session', SessionCount: 12, RemainingSessions: 1 },
  packageMember: { id: 6, payment_type: 'session', PackageID: 9, package_total_sessions: 12, package_remaining_sessions: 2, sessions_purchased: 12, remaining_sessions: 99 },
  packageMemberHealthy: { id: 7, payment_type: 'session', PackageID: 9, package_total_sessions: 12, package_remaining_sessions: 8 },
  packageNoPool: { id: 8, payment_type: 'session', PackageID: 9, sessions_purchased: 12 },
  packageLowercaseIdOnly: { id: 9, payment_type: 'session', package_id: 9, package_total_sessions: 6, package_remaining_sessions: 1 },
  packagePascalPool: { id: 10, payment_type: 'session', PackageID: 9, PackageTotalSessions: 6, PackageRemainingSessions: 1 },
  monthly: { id: 11, payment_type: 'monthly', remaining_sessions: 0, schedule_mode: 'date', payment_status: 'unpaid' },
  monthlyCapitalized: { id: 12, payment_type: 'Monthly', remaining_sessions: 0 },
  blankType: { id: 13, payment_type: '', sessions_purchased: 5, remaining_sessions: 5 },
  noTypeNoSessions: { id: 14 },
  hourly: { id: 15, payment_type: 'hourly', remaining_sessions: 1 },
  paid: { id: 16, payment_type: 'session', sessions_purchased: 4, remaining_sessions: 4, payment_status: 'paid', Paid: 4000, Charge: 4000 },
  partial: { id: 17, payment_type: 'session', sessions_purchased: 4, remaining_sessions: 4, payment_status: 'partial', Paid: 1000, Charge: 4000 },
  waived: { id: 18, payment_type: 'session', sessions_purchased: 4, remaining_sessions: 4, payment_status: 'waived' },
  stringRemaining: { id: 19, payment_type: 'session', sessions_purchased: '8', remaining_sessions: '3' },
  nullRemainingFallsToPascal: { id: 20, payment_type: 'session', sessions_purchased: 8, remaining_sessions: null, RemainingSessions: 6 },
  nullRemaining: { id: 22, payment_type: 'session', sessions_purchased: 10, remaining_sessions: null },
  bothRemainingNull: { id: 23, payment_type: 'session', sessions_purchased: 10, remaining_sessions: null, RemainingSessions: null },
  sessionsUsedNull: { id: 24, payment_type: 'session', sessions_purchased: 10, remaining_sessions: 4, sessions_used: null, used_sessions: null },
  packageNullPool: { id: 25, payment_type: 'session', PackageID: 9, package_total_sessions: 12, package_remaining_sessions: null },
  junk: { id: 21, payment_type: 'session', sessions_purchased: 'x', remaining_sessions: 'abc' },
};

for (const [name, c] of Object.entries(F)) {
  const at = (label) => `${name}: ${label}`;
  if (name !== 'bothRemainingNull') { // D9 below: explicit null is "not sent", the legacy copies said 0
    assert.equal(M.ownRemainingSessions(c), legacy.slRemaining(c), at('own remaining == StudentsList'));
    assert.equal(M.ownRemainingSessions(c), legacy.cmRaw(c), at('own remaining == CourseManagement raw'));
    assert.equal(M.ownRemainingSessions(c), legacy.cmCloseRemaining(c), at('own remaining == close helper'));
  }
  assert.equal(M.isPackageMember(c), legacy.slPkgMember(c), at('isPackageMember'));
  assert.equal(M.poolTotalSessions(c, { fallbackToPurchased: true }), legacy.slPkgTotal(c), at('pool total (SL)'));
  assert.equal(M.poolTotalSessions(c, { fallbackToPurchased: true }), legacy.cmPkgTotal(c), at('pool total (CM)'));
  // #6612: used is the server's number. The old page formula (total - remaining) agrees with it unless the plan is overused.
  const remaining = M.poolRemainingSessions(c);
  const total = M.poolTotalSessions(c);
  if (M.isPackageMember(c) && total != null && remaining != null) {
    const sent = { ...c, package_used_sessions: total - remaining };
    assert.equal(M.poolUsedSessions(sent), legacy.cmPkgUsed(sent), at('pool used'));
  }
  assert.equal(M.poolUsedSessions(c), null, at('pool used not sent -> unknown, never total - remaining'));
  if (!['packageLowercaseIdOnly', 'bothRemainingNull'].includes(name)) { // unified below: package_id alone now counts as a package everywhere
    const sent = { ...c, used_sessions: M.purchasedSessions(c) - (M.ownRemainingSessions(c) ?? 0) };
    assert.deepEqual(M.courseProgress(sent), legacy.slProgress(sent), at('courseProgress'));
    assert.equal(M.isSessionPaymentLow(c), legacy.slLow(c), at('list low badge'));
    assert.equal(M.modalRemainingSessions(c), legacy.slModalRemaining(c), at('加購 modal remaining'));
  }
  assert.equal(M.isSessionPayment(c), legacy.cmIsSessionMode(c), at('CM isSessionMode'));
  assert.equal(M.purchasedSessions(c), legacy.cmPurchased(c), at('purchased'));
  assert.equal(M.isMonthlyPaymentType(c), String(c?.payment_type || '').toLowerCase() === 'monthly', at('monthly type'));
}

// packageMemberSessionSummary keeps its exact outputs after switching to the shared normalizers
assert.deepEqual(packageMemberSessionSummary({ ...F.packageMember, package_used_sessions: 10 }, { completed: 3, cancelled: 1 }), {
  isPackage: true, total: 12, used: 10, remaining: 2, purchased: 12,
  text: '本科已上 3 堂｜方案共用 12 堂（已用 10 / 剩 2），1 堂已取消',
});
assert.equal(packageMemberSessionSummary(F.packagePascalPool).remaining, 1);
assert.equal(packageMemberSessionSummary(F.packageNoPool).total, null, 'summary does NOT fall back to sessions_purchased');
assert.equal(packageMemberSessionSummary(F.sessionCourse, { completed: 3 }).text, '已上 3 / 購買 10 堂');
assert.equal(packageMemberSessionSummary(F.monthly, { completed: 2 }).text, '已上 2 堂');

// ─── UNIFIED (Founder-approved 2026-10-06) ───
// Rule 4: monthly is payment_type === 'monthly', case-insensitive, on every page (one function, one answer).
assert.equal(M.isMonthlyPaymentType(F.monthlyCapitalized), true);
assert.equal(M.isMonthlyPaymentType(F.monthly), true);
assert.equal(M.isMonthlyPaymentType(F.hourly), false, 'unknown billing type is not monthly');
assert.equal(M.isMonthlyPaymentType(F.noTypeNoSessions), false);
assert.equal(M.isSessionPayment(F.noTypeNoSessions), false);
// the backend emits only 'session' | 'monthly' (ScheduleMode count -> session), so no real course changes category
for (const [mode, type] of [['count', 'session'], ['date', 'monthly']]) {
  assert.equal(M.isMonthlyPaymentType({ payment_type: type, schedule_mode: mode }), mode !== 'count');
}
// D2 pool total: summary never falls back to sessions_purchased; StudentsList/CM do; progress ignores Pascal alias.
assert.equal(M.poolTotalSessions(F.packageNoPool), null);
assert.equal(M.poolTotalSessions(F.packageNoPool, { fallbackToPurchased: true }), 12);
// Rule 5: PackageID or package_id counts everywhere (list badge / progress / modal follow the pool too).
assert.equal(M.isPackageMember(F.packageLowercaseIdOnly), true);
assert.equal(M.isPackageMember({ PackageID: 3 }), true);
assert.equal(M.isPackageMember({ PackageID: 0, package_id: 0 }), false);
assert.equal(M.isSessionPaymentLow(F.packageLowercaseIdOnly), true, 'pool remaining 1 is low for a package_id-only course');
assert.equal(M.courseProgress(F.packageLowercaseIdOnly), null);
assert.equal(M.modalRemainingSessions(F.packageLowercaseIdOnly), 1);
// D4 加購 modal: missing remaining counts as 0 -> low hint; list badge says not low (null).
assert.equal(M.modalRemainingSessions(F.sessionNoRemaining), 0);
assert.equal(M.isSessionPaymentLow(F.sessionNoRemaining), false);
// D5 加購 modal has no monthly exclusion and ignores the Pascal alias.
assert.equal(M.modalRemainingSessions(F.monthly), 0);
assert.equal(M.modalRemainingSessions(F.legacyCapitalized), 0);
assert.equal(M.ownRemainingSessions(F.legacyCapitalized), 1);
// D6 Pascal pool aliases: honored by summary/used/total, ignored by progress, list badge and CM display (server never emits them).
assert.equal(M.poolRemainingSessions(F.packagePascalPool), 1);
for (const [name, c] of Object.entries(F)) {
  assert.equal(Math.max(0, M.poolRemainingSessions(c, { pascalAlias: false }) ?? 0), legacy.cmPkgDisplay(c), `${name}: CM display ignores Pascal pool alias`);
}
// D9: the legacy copies read an explicit null as 0; since #6612 null means "not sent" and a real 0 stays 0.
assert.equal(M.ownRemainingSessions(F.bothRemainingNull), null);
assert.equal(M.ownRemainingSessions(F.sessionEmpty), 0);
assert.equal(M.isSessionPaymentLow(F.bothRemainingNull), false, 'unknown is not low');
assert.equal(M.courseProgress({ ...F.bothRemainingNull, sessions_used: 3 }), null);
assert.equal(M.poolRemainingSessions(F.packageNullPool), null);
assert.equal(M.poolRemainingSessions(F.packageNullPool, { pascalAlias: false }), null);
assert.equal(M.poolRemainingSessions({ package_remaining_sessions: 0 }), 0);
assert.equal(M.poolUsedSessions({ package_used_sessions: null }), null);
assert.equal(M.poolUsedSessions({ package_used_sessions: 0 }), 0);
assert.equal(M.ownRemainingSessions(F.nullRemaining), null, 'null ?? undefined -> undefined -> no value');
assert.equal(M.courseProgress(F.sessionsUsedNull), null, '#6612: used not sent -> no progress bar, neither 0 nor total - remaining');
assert.equal(M.courseProgress(F.sessionNoRemaining), null);
// #6612 shared plan taught past its total: 18 taught of 16, remaining floored at 0. total - remaining said 16.
const overusedPlan = { payment_type: 'session', PackageID: 9, package_total_sessions: 16, package_remaining_sessions: 0, package_used_sessions: 18, sessions_purchased: 16, remaining_sessions: 7, sessions_used: 9 };
assert.equal(M.poolUsedSessions(overusedPlan), 18);
assert.match(packageMemberSessionSummary(overusedPlan, { completed: 9 }).text, /已用 18 \/ 剩 0/);
assert.equal(M.courseProgress(overusedPlan), null, 'a shared plan shows no per-course bar from its own counters');
// single contract: the server's used wins over purchased - remaining
assert.equal(M.ownUsedSessions({ sessions_purchased: 10, remaining_sessions: 4, sessions_used: 5 }), 5);
assert.equal(M.courseProgress({ payment_type: 'session', sessions_purchased: 10, remaining_sessions: 4, sessions_used: 5 }).used, 5);
assert.equal(M.isSessionPaymentLow(F.packagePascalPool), false);
assert.equal(legacy.cmPkgDisplay(F.packagePascalPool), 0);

// ─── thresholds / tone ───
assert.equal(M.LOW_SESSIONS_THRESHOLD, 2);
assert.deepEqual([3, 2, 1, 0, -1].map((n) => M.isLowRemaining(n)), [false, true, true, true, true]);
assert.equal(M.isLowRemaining(null), false);
assert.deepEqual([0, 1, 2, 3, 4, 5, null].map((n) => M.remainingTone(n)), ['empty', 'low', 'low', 'watch', 'watch', 'ok', 'empty']);
assert.equal(M.remainingTone(8, { watchAt: 8 }), 'watch');
assert.equal(M.remainingTone(9, { watchAt: 8 }), 'ok');

// ─── payment status labels: one wording per status (Rule 6) ───
assert.equal(M.TUITION_STATUS_CONFIG.paid.label, '已收');
assert.equal(M.TUITION_STATUS_CONFIG.partial.label, '繳了一部分');
assert.equal(M.TUITION_STATUS_CONFIG.waived.label, '不收了', 'Rule 1: the alert ladder shows waived too');
assert.equal(M.WAIVED_LABEL, '不收了');
assert.equal(M.TUITION_STATUS_CONFIG.pending_report.cls, 'st-pending');
assert.equal(M.TUITION_STATUS_CONFIG.pending_reconciliation.label, '未繳', 'tab/badge also holds paused courses');
assert.equal(M.ENDED_PENDING_LABEL, '未繳');
assert.equal(M.PAUSED_PENDING_LABEL, '未繳');
assert.equal(M.INVOICE_STATUS_LABELS.partial, '繳了一部分');
assert.equal(M.REPORT_STATUS_LABELS.confirmed, '已收');
assert.equal(M.REPORT_STATUS_LABELS.voided, '已撤銷', 'ledger keeps its voided label');
// #4114 (Founder Q3): paid by the legacy flag alone is its own neutral wording, only when the server says so.
assert.equal(M.LEGACY_FLAG_UNVERIFIED_HELP, '需核對（舊資料標已收，查無收款）');
assert.equal(M.LEGACY_FLAG_UNVERIFIED_LABEL, '需核對');
assert.equal(M.isWaivedContract({ waived: true, paid: false }), true);
assert.equal(M.isWaivedContract({ paid: true, stop: true, closed_reason: null }), false);
assert.equal(M.isLegacyPaidFlagOnly({ payment_status: 'paid', legacy_paid_flag_only: true }), true);
assert.equal(M.isLegacyPaidFlagOnly({ payment_status: 'paid' }), false, 'older payloads keep 已收');

// ─── folded monthlyPaymentDisplay ───
assert.equal(M.monthlyPaymentLabel({ monthly_payment: { billing_period: '2026-09', payment_status: 'unpaid' }, payment_status: 'paid' }), '2026-09 未繳');
assert.equal(M.monthlyPaymentLabel({ monthly_payment: { review_required: true }, payment_status: 'paid' }), '月結帳單與上課堂數不符，請核對');
assert.equal(M.monthlyPaymentLabel({ payment_status: 'paid' }), null);
const splitPeriodTone = { payment_status: 'unpaid', monthly_payment: { billing_period: '2026-09', payment_status: 'partial' } };
assert.equal(M.coursePaymentStatusTone(splitPeriodTone), 'danger');
assert.equal(M.coursePaymentStatusTone(splitPeriodTone, { monthlyPeriod: true }), 'warning');
assert.equal(M.coursePaymentStatusTone({ payment_status: 'review_required' }), 'warning');
// Count contract, director verdict review_required behind a legacy `paid` projection: never 已收.
const rr = { status: 'review_required' };
assert.deepEqual(M.coursePaymentBadge({ payment_status: 'paid', ScheduleMode: 'count', billing_verdict: rr }), { label: '需核對', tone: 'review', nextAction: 'billing' });
assert.equal(M.coursePaymentBadge({ payment_status: 'paid', ScheduleMode: 'count', billing_verdict: { status: 'paid' } }).label, '已收');
// Monthly courses and teachers (no billing_verdict) keep the projection.
assert.equal(M.coursePaymentBadge({ payment_status: 'paid', ScheduleMode: 'date', billing_verdict: rr }).label, '已收');
assert.equal(M.coursePaymentBadge({ payment_status: 'paid', ScheduleMode: 'count' }).label, '已收');
// Unpaid count-package members and pending reports keep their label; a review row's next step is 帳務, not 回報繳費.
assert.equal(M.coursePaymentBadge({ payment_status: 'unpaid', ScheduleMode: 'count', PackageID: 7, billing_verdict: rr }).label, M.coursePaymentBadge({ payment_status: 'unpaid', ScheduleMode: 'count', PackageID: 7 }).label);
assert.equal(M.coursePaymentBadge({ payment_status: 'pending_report', ScheduleMode: 'count', billing_verdict: rr }).label, M.coursePaymentBadge({ payment_status: 'pending_report', ScheduleMode: 'count' }).label);
assert.equal(M.coursePaymentBadge({ payment_status: 'unpaid', ScheduleMode: 'count', billing_verdict: rr }).nextAction, 'billing');
// A row without its billing mode keeps the projection (fail safe).
assert.equal(M.coursePaymentBadge({ payment_status: 'paid', billing_verdict: rr }).label, '已收');
assert.equal(M.coursePaymentStatusTone({ class_type: 'tutoring' }), 'neutral');
assert.equal(M.coursePaymentStatusTone({ class_type: 'tutoring', tutoring_billing_anomaly: true }), 'danger');
assert.equal(M.monthlyPaymentLabel({ monthly_payment: { billing_period: '2026-09', payment_status: 'unpaid' }, payment_status: 'pending_report' }), '2026-09 待確認入帳');
assert.equal(M.periodPaymentLabel('partial'), '繳了一部分');
// in-app #395-#404: review wording only for review_required; unknown statuses stay neutral.
assert.equal(M.periodPaymentLabel('review_required'), '月結帳單與上課堂數不符，請核對');
assert.equal(M.periodPaymentLabel('unknown'), '月結帳單與上課堂數不符，請核對', 'unattributed sessions are a review case');
assert.equal(M.periodPaymentLabel('something_new'), '需核對');
// Founder 2026-12-19 (in-app #680): a month still open is not a review; neutral badge, ledger bill row says the same.
assert.equal(M.periodPaymentLabel('month_open'), '本月尚未結束');
assert.equal(M.INVOICE_STATUS_LABELS.month_open, '本月尚未結束');
const monthOpenCourse = { payment_status: 'unpaid', ScheduleMode: 'date', monthly_payment: { billing_period: '2026-08', payment_status: 'month_open', review_required: false } };
assert.deepEqual(M.coursePaymentBadge(monthOpenCourse, { monthlyPeriod: true }), { label: '2026-08 本月尚未結束', tone: 'neutral', nextAction: 'billing' });
assert.equal(M.coursePaymentStatusTone(monthOpenCourse, { monthlyPeriod: true }), 'neutral');
// The student list badge (no monthlyPeriod) reads the course status the server sends: same label, neutral, no payment action.
const monthOpenListed = { ...monthOpenCourse, payment_status: 'month_open' };
assert.deepEqual(M.coursePaymentBadge(monthOpenListed), { label: '本月尚未結束', tone: 'neutral', nextAction: 'billing' });
assert.equal(M.coursePaymentStatusTone(monthOpenListed), 'neutral');
assert.equal(M.periodPaymentLabel('pending_report'), '待確認入帳');
assert.equal(M.REPORT_STATUS_LABELS.pending, '待確認入帳');
assert.equal(M.TUITION_STATUS_CONFIG.pending_report.label, '待確認入帳');

// ─── closed-reason verdict: legacy oracles (verbatim page copies) + pinned divergences ───
const cmClosed = (c) => {
  if (c.closed_reason) return c.closed_reason;
  if (c.status === 'inactive' && M.isSessionPayment(c) && c.payment_status === 'paid' && Number(c.remaining_sessions ?? 0) <= 0) return 'completed';
  if (c.status === 'inactive' && !M.isSessionPayment(c)) return 'completed';
  return null;
};
const slClosed = (course) => {
  const settled = (x) => { const st = String(x?.payment_status || '').toLowerCase(); return x?._noncanonical || !st ? null : st === 'paid'; };
  if (course?.closed_reason) return course.closed_reason;
  if (String(course?.status || '').toLowerCase() === 'inactive' && course?.payment_type === 'session' && settled(course)
    && M.ownRemainingSessions(course) != null && M.ownRemainingSessions(course) <= 0) return 'completed';
  if (String(course?.status || '').toLowerCase() === 'inactive' && course?.payment_type !== 'session') return 'completed';
  return null;
};
const base = { status: 'inactive', payment_type: 'session', payment_status: 'paid', remaining_sessions: 0 };
// [name, course, unified, cm legacy, sl legacy]
const closedCases = [
  ['server reason wins', { ...base, closed_reason: 'waived' }, 'waived', 'waived', 'waived'],
  ['active course', { ...base, status: 'active' }, null, null, null],
  ['paid + used up', base, 'completed', 'completed', 'completed'],
  ['unpaid + used up', { ...base, payment_status: 'unpaid' }, null, null, null],
  ['paid, sessions left', { ...base, remaining_sessions: 3 }, null, null, null],
  ['monthly inactive', { ...base, payment_type: 'monthly' }, 'completed', 'completed', 'completed'],
  // DIVERGENCES (unified rule = SL, the stricter one)
  ['remaining missing', { ...base, remaining_sessions: undefined }, null, 'completed', null],
  ['_noncanonical paid', { ...base, _noncanonical: true }, null, 'completed', null],
  ['Pascal remaining', { ...base, remaining_sessions: undefined, RemainingSessions: 0 }, 'completed', 'completed', 'completed'],
  ['status case', { ...base, status: 'Inactive' }, 'completed', null, 'completed'],
  ['no payment_type, purchased>0, unpaid', { status: 'inactive', sessions_purchased: 8, payment_status: 'unpaid', remaining_sessions: 2 }, null, null, 'completed'],
  ['no payment_type, purchased=0', { status: 'inactive', payment_status: 'paid', remaining_sessions: 0 }, 'completed', 'completed', 'completed'],
];
for (const [name, c, unified, cm, sl] of closedCases) {
  assert.equal(M.closedReason(c), unified, `unified: ${name}`);
  assert.equal(cmClosed(c), cm, `cm legacy: ${name}`);
  assert.equal(slClosed(c), sl, `sl legacy: ${name}`);
}
assert.equal(M.closedReason(null), null);
// #6456: a server row of a paused monthly course (no closed_reason, history_reason null) is 暫停, not 完課;
// the server's history_reason decides when a stopped monthly course has finished.
assert.equal(M.closedReason({ status: 'inactive', payment_type: 'monthly', closed_reason: null, history_reason: null }), null);
assert.equal(M.closedReason({ status: 'inactive', payment_type: 'monthly', closed_reason: null, history_reason: 'completed' }), 'completed');
assert.equal(M.closedReason({ status: 'inactive', payment_type: 'monthly', closed_reason: null, history_reason: 'settled_pending' }), 'settled_pending');
assert.deepEqual(['settled', 'settled_pending', 'waived', 'contract_amended', 'completed', 'converted_trial', 'x', null].map(M.isClosedReason),
  [true, true, true, true, true, true, false, false]);
// in-app #427: history is the server's verdict (history_reason / is_active_course); the client only reads it.
assert.equal(M.courseHistoryReason({ history_reason: 'completed' }), 'completed');
assert.equal(M.courseHistoryReason({ closed_reason: 'settled' }), null, 'no server flag, no client re-derivation');
assert.equal(M.isActiveCourse({ is_active_course: true }), true);
assert.equal(M.isActiveCourse({ is_active_course: false, history_reason: null }), false);
// Degraded fallback rows (no server verdict) keep only their recorded closure.
assert.equal(M.courseHistoryReason({ _noncanonical: true, closed_reason: 'settled', status: 'inactive' }), 'settled');
assert.equal(M.isActiveCourse({ _noncanonical: true, status: 'active' }), true);
assert.equal(M.isActiveCourse({ _noncanonical: true, status: 'inactive' }), false);
assert.deepEqual(['settled_pending', 'completed', 'converted_trial', null].map((r) => M.isCourseManagementHistory({ history_reason: r })),
  [false, true, true, false], 'CourseManagement keeps 待對帳結案 in its working list');
// #4790: settled_pending follows the server payment verdict.
{
  const sp = (extra) => ({ closed_reason: 'settled_pending', ...extra });
  assert.equal(M.closedPaymentState(sp({ payment_status: 'paid' })), 'settled');
  assert.equal(M.closedPaymentState(sp({ payment_status: 'review_required' })), 'review');
  assert.equal(M.closedPaymentState(sp({ payment_status: 'unpaid' })), 'pending');
  assert.equal(M.closedPaymentState(sp({})), 'pending');
  assert.equal(M.closedPaymentState(sp({ payment_status: 'paid', _noncanonical: true })), 'pending');
}

console.log('courseMoneyState passed');

// in-app #442: one lead row per count-mode shared package carries 繳費單 / 登記收款.
{
  const m = (id, extra = {}) => ({ course: { id, PackageID: 7, payment_type: 'session', payment_status: 'unpaid', ...extra }, reports: extra.reports || [] });
  const lead = (rows, i = 0) => M.sharedPackageBillingLead(rows[i].course, rows)?.id ?? null;
  assert.equal(lead([m(1), m(2)], 0), 1);
  assert.equal(lead([m(1), m(2)], 1), 1);
  assert.equal(lead([m(1), m(2, { reports: [{ status: 'pending' }] })]), 2);
  assert.equal(lead([m(1, { class_type: 'tutoring' }), m(2, { payment_status: 'paid' }), m(3)]), 3);
  const bill = (id) => ({ ...m(id), invoices: [{ status: 'unpaid', outstanding_amount: 1000 }] });
  assert.equal(M.sharedPackageBillingLead(bill(1).course, [bill(1), bill(2)]), null); // two open bills: per-member actions
  assert.equal(M.sharedPackageBillingLead(bill(1).course, [bill(1), m(2)])?.id, 1);
  assert.equal(lead([m(1), { ...m(2), invoices: [{ status: 'partial', outstanding_amount: 500 }] }]), 2); // the member holding the open bill leads
  assert.equal(lead([{ ...m(1, { class_type: 'tutoring' }), invoices: [{ status: 'unpaid', outstanding_amount: 1000 }] }, m(2)]), 2); // tutoring invoice never leads
  // #4672: a fully collected bill with a stale 'unpaid' status is not open, so the sibling with the real balance leads.
  assert.equal(lead([{ ...m(1), invoices: [{ status: 'unpaid', outstanding_amount: 0 }] }, { ...m(2), invoices: [{ status: 'partial', outstanding_amount: 300 }] }]), 2);
  const monthly = [m(1, { payment_type: 'monthly' }), m(2, { payment_type: 'monthly' })];
  assert.equal(M.sharedPackageBillingLead(monthly[0].course, monthly), null);
  assert.equal(M.sharedPackageBillingLead(m(1).course, [m(1)]), null);
  assert.equal(M.sharedPackageBillingLead({ id: 9 }, [m(1), m(2)]), null);
}

// in-app #645: only canonical coverage of the selected month can suppress a separate payment action.
{
  const anchor = { id: 1, payment_type: 'monthly' };
  const course = { id: 2, payment_type: 'monthly', Charge: 0, monthly_payment: { billing_period: '2026-11' } };
  const row = { course, invoicesKnown: true, invoices: [], reportsKnown: true, reports: [] };
  const shared = { status: 'unpaid', student_class_id: 1, billing_period: '2026-11', covered_student_class_ids: [1, '2'] };
  const rows = [{ course: anchor }, row];
  const finalized = { leadCourse: anchor, isEstimate: false };
  assert.deepEqual(M.sharedMonthlyBillForRow(row, rows, [shared]), finalized);
  assert.deepEqual(M.sharedMonthlyBillForRow(row, rows, [{ ...shared, status: 'estimate' }]), { leadCourse: anchor, isEstimate: true });
  assert.deepEqual(M.sharedMonthlyBillForRow(row, rows, [{ ...shared, status: 'paid' }]), finalized);
  assert.equal(M.sharedMonthlyBillForRow(row, rows, [{ ...shared, billing_period: '2026-10' }]), null);
  assert.equal(M.sharedMonthlyBillForRow(row, rows, [{ ...shared, covered_student_class_ids: [1, 3] }]), null);
  assert.equal(M.sharedMonthlyBillForRow(row, rows, [{ ...shared, status: 'void' }]), null);
  assert.equal(M.sharedMonthlyBillForRow(row, [row], [shared]), null);
  assert.equal(M.sharedMonthlyBillForRow(row, rows, [shared, shared]), null);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, invoicesKnown: false }, rows, [shared]), null);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, reportsKnown: false }, rows, [shared]), null);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, invoices: [{ status: 'unpaid' }] }, rows, [shared]), null);
  const earlierPaid = { status: 'paid', billing_period: '2026-10', outstanding_amount: 0 };
  assert.deepEqual(M.sharedMonthlyBillForRow({ ...row, invoices: [earlierPaid] }, rows, [shared]), finalized);
  assert.deepEqual(M.sharedMonthlyBillForRow({ ...row, invoices: [{ ...earlierPaid, outstanding_amount: '0.00' }] }, rows, [shared]), finalized);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, invoices: [{ ...earlierPaid, outstanding_amount: null }] }, rows, [shared]), null);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, invoices: [{ ...earlierPaid, billing_period: '2026-11' }] }, rows, [shared]), null);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, invoices: [{ ...earlierPaid, outstanding_amount: 500 }] }, rows, [shared]), null);
  assert.equal(M.sharedMonthlyBillForRow({ ...row, reports: [{ status: 'pending' }] }, rows, [shared]), null);
}

// in-app #469: every 需核對 reason has a next step, and the two buttons map to the reasons they fix.
{
  for (const code of Object.keys(M.REVIEW_REASON_LABELS)) assert.ok(M.REVIEW_REASON_FIX[code]?.text, `no next step for ${code}`);
  const fixes = M.reviewReasonFixes(['unbilled_month', 'amount_discrepancy', 'outside_contract_sessions', 'unknown_code']);
  assert.deepEqual(fixes.map((f) => [f.code, f.action]), [['unbilled_month', undefined], ['amount_discrepancy', undefined], ['outside_contract_sessions', 'course']]);
  // Codex #4836: never tell a director to void a bill for an uncovered lesson.
  assert.ok(!M.REVIEW_REASON_FIX.month_double_counted.text.startsWith('打開「繳費明細」，作廢'));
  // Codex #4836: void cannot reissue an old month, so no hint may tell a director to void and reissue.
  // A review reason never proves a bill is extra, so a hint may mention voiding only to say not to (Codex #4836).
  for (const [code, fix] of Object.entries(M.REVIEW_REASON_FIX)) assert.ok(!fix.text.includes('作廢') || /不要[先直接自己]*作廢/.test(fix.text), `${code} tells the director to void`);
  assert.deepEqual(M.reviewReasonFixes(null), []);
  // 帳務重整 §3: a step that needs HQ comes with the 回報給總部 button, and no hint just says 「請聯絡總部」.
  for (const [code, fix] of Object.entries(M.REVIEW_REASON_FIX)) {
    assert.ok(!fix.text.includes('請聯絡總部'), `${code} still says 請聯絡總部`);
    assert.equal(Boolean(fix.hq), fix.text.includes('回報給總部'), `${code}: hq flag and text disagree`);
  }
}

// #6124 item 1: the money chips use this word list. A new word needs a Founder decision, then a line here.
{
  // 本月尚未結束: Founder 2026-12-19 option A (in-app #680, #6448).
  const ALLOWED = ['未繳', '繳了一部分', '待確認入帳', '需核對', '已收', '不收了', '免費／贈送', '續課待處理', '月結將到期', '本月尚未結束'];
  const used = [...Object.values(M.TUITION_STATUS_CONFIG).map((c) => c.label), M.ENDED_PENDING_LABEL, M.ENDED_REVIEW_LABEL,
    M.PAUSED_PENDING_LABEL, M.LEGACY_FLAG_UNVERIFIED_LABEL, M.REVIEW_REQUIRED_SHORT_LABEL, M.UNKNOWN_STATUS_LABEL];
  assert.deepEqual([...new Set(used)].filter((w) => !ALLOWED.includes(w)), []);
}

// #6996 (in-app #708): completed count-mode courses with unused purchased sessions allow direct history makeup;
// refunded, waived, early-settled, locked, monthly, and 0-remaining courses stay blocked.
{
  const completedWithRoom = {
    status: 'inactive', payment_type: 'session', closed_reason: 'completed', history_reason: 'completed',
    sessions_purchased: 4, remaining_sessions: 1, settlement_locked_at: null,
  };
  assert.equal(M.canMakeupClosedCourse(completedWithRoom), true);
  assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, closed_reason: null }), true);
  assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, remaining_sessions: 0 }), false);
  assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, payment_type: 'monthly' }), false);
  assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, settlement_locked_at: '2026-12-30T00:00:00Z' }), false);
  for (const blocked of ['refunded', 'waived', 'settled', 'settled_pending', 'usage_settled', 'contract_amended', 'converted_trial']) {
    assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, closed_reason: blocked, history_reason: blocked }), false, `must block ${blocked}`);
  }
  assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, PackageID: 9, package_remaining_sessions: 2, remaining_sessions: 0 }), true);
  assert.equal(M.canMakeupClosedCourse({ ...completedWithRoom, PackageID: 9, package_remaining_sessions: 0, remaining_sessions: 1 }), false);
}
