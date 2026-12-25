import { isSessionModeCourse } from './sessionPlanningStatus.js';
import { isPackageMember, ownRemainingSessions, poolTotalSessions, poolRemainingSessions, poolUsedSessions, purchasedSessions } from './courseMoneyState.js';

/**
 * Pure helpers for shared-package (共用方案) total-session edits.
 *
 * A shared-package course (StudentClass.PackageID > 0) draws from one pooled
 * total. The pool total is the single source of truth and must be changed via
 * PUT /course-packages/{id} (total_sessions) — never via per-member edits.
 *
 * Directors need two operations on that pool:
 *   - 'add': 加購 — increase the total by N.
 *   - 'set': 設定總堂數 — set the total to an absolute value (correction).
 *
 * computePackageNextTotal resolves the resulting absolute total and validates
 * it against the already-used sessions (the backend rejects total < used). (#553)
 */

/**
 * @param {Object} args
 * @param {('add'|'set')} args.mode
 * @param {number} args.currentTotal  current pooled total_sessions
 * @param {number} args.value         the user-entered number (delta for add, absolute for set)
 * @param {number|null} [args.usedSessions] sessions already consumed from the pool; 'set' is refused while it is unknown
 * @returns {{ ok: boolean, nextTotal: number|null, error: string }}
 */
export function computePackageNextTotal({ mode, currentTotal, value, usedSessions = null } = {}) {
  const cur = Number(currentTotal);
  const val = Number(value);
  const used = usedSessions == null ? NaN : Number(usedSessions);

  if (!Number.isFinite(val)) {
    return { ok: false, nextTotal: null, error: '請輸入正確的堂數' };
  }

  if (mode === 'set') {
    if (!Number.isInteger(val) || val < 1) {
      return { ok: false, nextTotal: null, error: '請輸入正確的總堂數（需為大於 0 的整數）' };
    }
    if (!Number.isFinite(used)) {
      return { ok: false, nextTotal: null, error: '找不到方案已用堂數，請先重新整理後再試' };
    }
    if (val < used) {
      return {
        ok: false,
        nextTotal: null,
        error: `總堂數不可小於已使用的 ${used} 堂`,
      };
    }
    return { ok: true, nextTotal: val, error: '' };
  }

  // default: 'add'
  if (!Number.isInteger(val) || val < 1) {
    return { ok: false, nextTotal: null, error: '請輸入正確的續課堂數（需為大於 0 的整數）' };
  }
  if (!Number.isFinite(cur) || cur <= 0) {
    return { ok: false, nextTotal: null, error: '找不到方案總堂數，請先重新整理後再試' };
  }
  return { ok: true, nextTotal: cur + val, error: '' };
}

/**
 * Build the session-count summary for a course's「上課日期」panel header (#806).
 *
 * Shared-package members all carry `StudentClass.SessionCount = pool total`, so
 * showing「購買 12」per subject reads as additive (數學12 + 物理12 ≈ 24) and hides
 * the pool's already-used count. Frame package members around the SHARED pool —
 * the single source of truth (`package_total/remaining_sessions`) — instead.
 * Non-package session courses keep the per-course「已上 / 購買」framing.
 * Monthly courses have no purchased-session cap (R102); never say「購買 N 堂」.
 *
 * @param {Object} course   StudentClass row (with package_* fields when pooled)
 * @param {Object} [counts]
 * @param {number|null} [counts.completed] this course's completed sessions; null = the server did not send it
 * @param {number} [counts.cancelled] cancelled sessions to annotate
 * @returns {{ isPackage: boolean, total: number|null, used: number|null, remaining: number|null, purchased: number|null, text: string }}
 */
export function packageMemberSessionSummary(course, { completed = 0, cancelled = 0 } = {}) {
  const done = Math.max(0, Number(completed) || 0);
  const cancelledN = Math.max(0, Number(cancelled) || 0);
  const cancelledSuffix = cancelledN > 0 ? `，${cancelledN} 堂已取消` : '';
  const isPackage = isPackageMember(course);

  if (isPackage) {
    // null = the server did not send it; shown as —, never as 0.
    const atLeastZero = (n) => (n == null ? null : Math.max(0, n));
    const total = atLeastZero(poolTotalSessions(course));
    const remaining = atLeastZero(poolRemainingSessions(course));
    const used = poolUsedSessions(course); // the server's count, same number as the 加購／設定總堂數 dialog (#6612)
    return {
      isPackage: true,
      total,
      used,
      remaining,
      purchased: total,
      text: `本科已上 ${done} 堂｜方案共用 ${total ?? '—'} 堂（已用 ${used ?? '—'} / 剩 ${remaining ?? '—'}）${cancelledSuffix}`,
    };
  }

  const purchased = purchasedSessions(course);
  if (!isSessionModeCourse(course)) {
    return {
      isPackage: false,
      total: purchased,
      used: done,
      remaining: null,
      purchased,
      text: `已上 ${done} 堂${cancelledSuffix}`,
    };
  }
  return {
    isPackage: false,
    total: purchased,
    used: completed == null ? null : done,
    remaining: ownRemainingSessions(course),
    purchased,
    text: `已上 ${completed == null ? '—' : done} / 購買 ${purchased} 堂${cancelledSuffix}`,
  };
}
