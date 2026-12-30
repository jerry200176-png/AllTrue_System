/**
 * Course-management session planning status (F4 UX).
 * Separates package pool entitlement from per-course schedule rows.
 * Without package-level scheduled allocation aggregate: never surface
 * package_remaining / pool leftover as member-course scheduling capacity.
 */
import { isPackageMember, poolUsedSessions } from './courseMoneyState.js';
import { ymdInTaipei } from './sessionDates.js';

export function isSessionModeCourse(course) {
  const paymentType = String(course?.payment_type || '').trim();
  if (paymentType) return paymentType === 'session';
  const mode = String(course?.ScheduleMode ?? course?.schedule_mode ?? '').trim().toLowerCase();
  if (mode === 'date') return false;
  if (mode === 'count') return true;
  return Number(course?.sessions_purchased ?? course?.SessionCount ?? 0) > 0;
}

export function getCoursePurchasedSessions(course) {
  return Math.max(0, Number(course?.sessions_purchased ?? course?.SessionCount ?? 0) || 0);
}

/** A slot date with no lesson row: 預排 from today on, 未點名 once the day has passed (#6582). */
export function projectedSessionLabel(date, todayYmd = ymdInTaipei()) {
  return String(date || '').slice(0, 10) < todayYmd ? '未點名' : '預排';
}

/**
 * Strict mirror of ClassSessionController::ensureProjected:
 * only ScheduleMode=date. Missing/unknown mode → false (no monthly fallback).
 */
export function canMaterializeProjectedSession(course) {
  if (!course) return false;
  if (String(course?.scheduling_policy || 'auto_recurrence') === 'manual_occurrence') return false;
  if (Number(course?.Stop ?? course?.stop ?? 0) === 1) return false;
  const mode = String(course?.ScheduleMode ?? course?.schedule_mode ?? '').trim().toLowerCase();
  return mode === 'date';
}

/**
 * Mirror of the paused branch of ClassSessionController::ensureProjected (in-app #340): a paused monthly
 * course (Stop=1, no closed_reason) may have one 預排 date cancelled. Writes a cancelled row only.
 */
export function canCancelPausedProjectedSession(course) {
  if (!course) return false;
  if (String(course?.scheduling_policy || 'auto_recurrence') === 'manual_occurrence') return false;
  if (Number(course?.Stop ?? course?.stop ?? 0) !== 1) return false;
  if (String(course?.closed_reason ?? '').trim() !== '') return false;
  return String(course?.ScheduleMode ?? course?.schedule_mode ?? '').trim().toLowerCase() === 'date';
}

// Course management can show inferred dates beside lessons. Name the nearest one,
// without implying that it is a free slot or that a lesson must be added there.
function projectionNote(dates, fallback, today) {
  const ys = [...new Set(dates.filter(d => /^\d{4}-\d{2}-\d{2}$/.test(d)))].sort();
  if (!ys.length) return fallback ? '預排日期依固定時段推算，完成排課後才會計入已排堂數。' : '';
  const future = ys.filter(d => d >= today);
  const past = ys.length > future.length ? '標示「未點名」的日期請先核對上課紀錄。' : '';
  if (!future.length) return past + '完成排課後才會計入已排堂數。';
  const first = future[0].slice(5).replace('-', '/');
  const label = future.length === 1 ? first : first + ' 等 ' + future.length + ' 個日期';
  return label + ' 是預排，完成排課後才會計入已排堂數。若已改期，請先核對新日期，避免重複補排。' + past;
}

export function buildSessionPlanningStatus({
  course,
  effectiveCount = 0,
  leaveCount = 0,
  sessionLoadFailed = false,
  hasAnySessionRows = false,
  hasProjectedDates = false,
  projectedDates = [],
  confirmedSplit = null,
  asOf = null,
} = {}) {
  if (sessionLoadFailed) {
    return {
      code: 'session_load_failed',
      severity: 'danger',
      title: '堂次載入失敗',
      message: '目前無法確認這堂課的最新狀態，尚未進行任何變更。',
      action: 'reload_sessions',
      counts: {},
    };
  }
  if (!isSessionModeCourse(course)) return null;
  if (String(course?.scheduling_policy || 'auto_recurrence') === 'manual_occurrence') return null;

  const isPackage = isPackageMember(course);
  const poolTotal = isPackage ? Math.max(0, Number(course?.package_total_sessions ?? 0) || 0) : 0;
  const poolRemaining = isPackage ? Math.max(0, Number(course?.package_remaining_sessions ?? 0) || 0) : 0;
  const poolUsed = isPackage ? poolUsedSessions(course) : 0;
  const purchased = isPackage ? poolTotal : getCoursePurchasedSessions(course);
  const rawFuturePlanned = course?.package_future_planned_sessions;
  const packageFuturePlanned = isPackage && rawFuturePlanned !== null && rawFuturePlanned !== undefined
    && String(rawFuturePlanned).trim() !== '' && Number.isFinite(Number(rawFuturePlanned))
    ? Math.max(0, Number(rawFuturePlanned))
    : null;
  const packageOverage = isPackage && Number.isFinite(Number(course?.package_overage_sessions))
    ? Math.max(0, Number(course.package_overage_sessions))
    : null;
  const effective = Math.max(0, Number(effectiveCount) || 0);
  const leaves = Math.max(0, Number(leaveCount) || 0);
  if (purchased <= 0) return null;

  const counts = {
    poolTotal, poolUsed, poolRemaining, courseScheduled: effective, purchased, pendingMakeups: leaves,
    packageFuturePlanned, packageOverage,
  };

  const projectedDatesNote = projectionNote(projectedDates, hasProjectedDates, asOf ?? (projectedDates.length ? ymdInTaipei() : ''));

  // #6582: the shared-plan aggregate (whole plan, today onward) says how many lessons the schedule leaves over.
  // It outranks the per-course "healthy" / empty checks, which only see this course's rows; overuse and
  // over-planning warnings keep priority.
  const taughtPast = isPackage ? Number(course?.package_used_sessions) : NaN;
  const poolBlocked = isPackage && ((Number.isFinite(taughtPast) && taughtPast > poolTotal)
    || (packageOverage !== null && packageOverage > 0));
  if (isPackage && !poolBlocked && packageFuturePlanned !== null && poolRemaining > packageFuturePlanned) {
    // #6612: the server does not send "left over after what is booked" yet.
    const unscheduled = poolRemaining - packageFuturePlanned;
    return {
      code: 'package_unplanned_remaining',
      severity: 'info',
      title: `照現在的排法會剩 ${unscheduled} 堂`,
      message: `共用方案還剩 ${poolRemaining} 堂，已排 ${packageFuturePlanned} 堂。要上完請再加排。${leaves > 0 ? `另有 ${leaves} 堂請假待補。` : ''}`,
      action: 'quick_add',
      counts: { ...counts, unscheduled },
    };
  }

  if (!hasAnySessionRows && effective === 0) {
    return {
      code: 'empty_schedule',
      severity: 'info',
      title: '此科尚未排入堂次',
      message: isPackage
        ? '這是共用方案中的成員課程；新增排課後，日期會顯示在這裡。'
        : `購買 ${purchased} 堂。${projectedDatesNote || '新增排課後，日期會顯示在這裡。'}`,
      action: 'quick_add',
      counts,
    };
  }

  // Founder 2026-12-04: lessons taught past what the shared plan bought are said out loud (the remaining count stops at 0).
  const poolTaught = isPackage ? Number(course?.package_used_sessions) : NaN;
  if (isPackage && Number.isFinite(poolTaught) && poolTaught > poolTotal) {
    // #6612: the server does not send "lessons taught past the plan" yet.
    const overBy = poolTaught - poolTotal;
    return {
      code: 'package_overused',
      severity: 'danger',
      title: `共用方案已上課超出購買 ${overBy} 堂`,
      message: `購買 ${poolTotal} 堂，已上 ${poolTaught} 堂。要先續課才能再點名；超出的 ${overBy} 堂請在續課時一併處理。`,
      action: 'review_package_renewal',
      counts: { ...counts, overBy },
    };
  }

  if (isPackage && packageOverage !== null && packageOverage > 0) {
    return {
      code: 'package_overplanned',
      severity: 'warning',
      title: `共用方案預排超過剩餘 ${packageOverage} 堂`,
      message: course?.package_renewal_message || '請先續課再排新的堂次。',
      action: 'review_package_renewal',
      counts: { ...counts, overBy: packageOverage },
    };
  }

  // A member course may legitimately have more scheduled rows than the pool
  // because every subject can plan against the same shared entitlement. Only
  // the package-level aggregate can establish an over-plan.
  if (!isPackage && effective > purchased) {
    const overBy = effective - purchased;
    return {
      code: 'over_quota',
      severity: 'danger',
      title: isPackage ? `此課程可能超排 ${overBy} 堂` : `已超出購買堂數 ${overBy} 堂`,
      message: isPackage
        ? '已排且會占用額度的堂次超過方案可用堂數，請先檢查排程。'
        : '請取消多餘堂次、改為例外堂，或建立新批次。',
      action: 'inspect_over_quota',
      counts: { ...counts, overBy },
    };
  }

  if (leaves > 0 && effective < purchased) {
    return {
      code: 'pending_makeup',
      severity: 'warning',
      title: `有 ${leaves} 堂請假待補`,
      message: '請安排新的補課日期；完成後待補數會自動更新。',
      action: 'arrange_makeup',
      counts,
    };
  }

  if (effective === purchased) {
    return { code: 'healthy', severity: 'none', title: '', message: '', action: null, counts };
  }

  if (isPackage) {
    return {
      code: 'package_partially_scheduled',
      severity: 'info',
      title: '目前只排定部分堂次',
      message: '共用方案由多個成員課程共同使用堂數；此處只顯示本課程已排定的堂次，未排滿不代表資料異常。',
      action: 'quick_add',
      counts,
    };
  }

  const unscheduled = purchased - effective;
  const planned = confirmedSplit && confirmedSplit.held + confirmedSplit.scheduled === effective
    ? `已上 ${confirmedSplit.held} 堂、已排未上 ${confirmedSplit.scheduled} 堂，共 ${effective}／${purchased} 堂`
    : `已排 ${effective}／購買 ${purchased} 堂`;
  return {
    code: 'course_partially_scheduled',
    severity: 'info',
    title: '尚未排滿',
    message: `${planned}，尚有 ${unscheduled} 堂未安排。${projectedDatesNote || '下方日期清單只列已實際排定的堂次。'}`,
    action: 'quick_add',
    counts: { ...counts, unscheduled },
  };
}

/** @deprecated Prefer buildSessionPlanningStatus. */
export function planningStatusToLegacyWarning(status) {
  if (!status || status.code === 'healthy' || status.severity === 'none') return null;
  if (status.code === 'session_load_failed') return null;
  const typeMap = {
    over_quota: 'over',
    pending_makeup: 'under_leave',
    package_partially_scheduled: 'under_other',
    package_unplanned_remaining: 'under_other',
    package_overplanned: 'over',
    package_overused: 'over',
    course_partially_scheduled: 'under_other',
    empty_schedule: 'under_other',
  };
  return {
    show: true,
    type: typeMap[status.code] || 'under_other',
    message: status.title || status.message,
    severity: status.severity,
    code: status.code,
  };
}
