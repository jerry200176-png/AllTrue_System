import assert from 'node:assert/strict';
import {
  buildSessionPlanningStatus,
  canMaterializeProjectedSession,
  canCancelPausedProjectedSession,
  isSessionModeCourse,
  planningStatusToLegacyWarning,
  projectedSessionLabel,
} from './sessionPlanningStatus.js';

// #6582: 預排 means today or later; a passed slot date without a lesson row is 未點名.
assert.equal(projectedSessionLabel('2026-08-19', '2026-08-20'), '未點名');
assert.equal(projectedSessionLabel('2026-08-20', '2026-08-20'), '預排');
assert.equal(projectedSessionLabel('2026-08-21T00:00:00', '2026-08-20'), '預排');

function assertNoPackagePoolCopy(status, forbiddenDigits = []) {
  const text = `${status?.title || ''}${status?.message || ''}`;
  assert.doesNotMatch(text, /還可排/);
  assert.doesNotMatch(text, /剩餘/);
  assert.doesNotMatch(text, /尚有\s*\d+\s*堂/);
  assert.doesNotMatch(text, /\d+\s*堂未使用/);
  assert.doesNotMatch(text, /不一致/);
  for (const n of forbiddenDigits) {
    assert.doesNotMatch(text, new RegExp(String(n)));
  }
}

// capability truth table — ScheduleMode=date only
assert.equal(canMaterializeProjectedSession({ ScheduleMode: 'date', payment_type: 'monthly' }), true);
// in-app #340: only a paused (Stop=1, no closed_reason) monthly course may cancel a 預排 date.
assert.equal(canCancelPausedProjectedSession({ ScheduleMode: 'date', Stop: 1 }), true);
assert.equal(canCancelPausedProjectedSession({ ScheduleMode: 'date', Stop: 1, closed_reason: 'completed' }), false);
assert.equal(canCancelPausedProjectedSession({ ScheduleMode: 'date', Stop: 0 }), false);
assert.equal(canCancelPausedProjectedSession({ ScheduleMode: 'count', Stop: 1 }), false);
assert.equal(canCancelPausedProjectedSession({ ScheduleMode: 'date', Stop: 1, scheduling_policy: 'manual_occurrence' }), false);
assert.equal(canMaterializeProjectedSession({ payment_type: 'monthly', ScheduleMode: 'date' }), true);
assert.equal(canMaterializeProjectedSession({ payment_type: 'monthly', ScheduleMode: 'count' }), false);
assert.equal(canMaterializeProjectedSession({ payment_type: 'monthly' }), false);
assert.equal(canMaterializeProjectedSession({ ScheduleMode: 'count', payment_type: 'session' }), false);
assert.equal(canMaterializeProjectedSession({ payment_type: 'session', PackageID: 9 }), false);
assert.equal(canMaterializeProjectedSession({ ScheduleMode: 'date', Stop: 1 }), false);
assert.equal(canMaterializeProjectedSession({ schedule_mode: 'date' }), true);
assert.equal(canMaterializeProjectedSession({ ScheduleMode: 'unknown', payment_type: 'monthly' }), false);

// AC-01 package partial → info; no pool remaining digits in copy
{
  const s = buildSessionPlanningStatus({
    course: { payment_type: 'session', PackageID: 115, package_total_sessions: 56, package_remaining_sessions: 56 },
    effectiveCount: 8, leaveCount: 0, hasAnySessionRows: true,
  });
  assert.equal(s.code, 'package_partially_scheduled');
  assert.equal(s.severity, 'info');
  assert.match(s.title, /只排定部分/);
  assert.match(s.message, /共用方案/);
  assertNoPackagePoolCopy(s, [56]);
  assert.equal(s.counts.poolRemaining, 56); // internal diagnostic only
}

// #6582: shared plan with known aggregate → say how many lessons the schedule leaves over
{
  const pkg = { payment_type: 'session', PackageID: 124, package_total_sessions: 56, package_remaining_sessions: 20, package_future_planned_sessions: 6 };
  const s = buildSessionPlanningStatus({ course: pkg, effectiveCount: 6, leaveCount: 0, hasAnySessionRows: true });
  assert.equal(s.code, 'package_unplanned_remaining');
  assert.equal(s.title, '照現在的排法會剩 14 堂');
  assert.equal(s.action, 'quick_add');
  // unknown aggregate (null / '' / missing) is not 0
  for (const v of [null, '', undefined]) {
    const u = buildSessionPlanningStatus({ course: { ...pkg, package_future_planned_sessions: v }, effectiveCount: 6, hasAnySessionRows: true });
    assert.equal(u.code, 'package_partially_scheduled');
  }
  // a real 0 is known: nothing future is booked
  const z = buildSessionPlanningStatus({ course: { ...pkg, package_future_planned_sessions: 0 }, effectiveCount: 6, hasAnySessionRows: true });
  assert.equal(z.title, '照現在的排法會剩 20 堂');
  // this course's rows equal the pool total (past rows included) yet the plan still leaves lessons over
  const eq = buildSessionPlanningStatus({
    course: { ...pkg, package_total_sessions: 8, package_remaining_sessions: 3, package_future_planned_sessions: 1 },
    effectiveCount: 8, hasAnySessionRows: true,
  });
  assert.equal(eq.title, '照現在的排法會剩 2 堂');
  // empty schedule for this course, but other member courses booked some
  const empty = buildSessionPlanningStatus({ course: pkg, effectiveCount: 0, hasAnySessionRows: false });
  assert.equal(empty.code, 'package_unplanned_remaining');
  // pending makeups are listed alongside
  const mk = buildSessionPlanningStatus({ course: pkg, effectiveCount: 6, leaveCount: 2, hasAnySessionRows: true });
  assert.match(mk.message, /2 堂請假待補/);
  // exactly enough booked → no leftover hint
  const enough = buildSessionPlanningStatus({ course: { ...pkg, package_future_planned_sessions: 20 }, effectiveCount: 6, hasAnySessionRows: true });
  assert.notEqual(enough.code, 'package_unplanned_remaining');
  // overplanned keeps priority
  const over = buildSessionPlanningStatus({ course: { ...pkg, package_overage_sessions: 2 }, effectiveCount: 6, hasAnySessionRows: true });
  assert.equal(over.code, 'package_overplanned');
}

// package empty → info; no pool remaining digits
{
  const s = buildSessionPlanningStatus({
    course: { payment_type: 'session', PackageID: 1, package_total_sessions: 56, package_remaining_sessions: 56 },
    effectiveCount: 0, hasAnySessionRows: false,
  });
  assert.equal(s.code, 'empty_schedule');
  assert.equal(s.severity, 'info');
  assert.match(s.title, /尚未排入/);
  assert.match(s.message, /成員課程/);
  assertNoPackagePoolCopy(s, [56]);
}

// AC-02 pending leave → warning
{
  const s = buildSessionPlanningStatus({
    course: { payment_type: 'session', PackageID: 115, package_total_sessions: 56, package_remaining_sessions: 56 },
    effectiveCount: 6, leaveCount: 2, hasAnySessionRows: true,
  });
  assert.equal(s.code, 'pending_makeup');
  assert.equal(s.severity, 'warning');
  assert.match(s.title, /2 堂請假待補/);
}

// AC-03 package-level over-plan → warning (member schedule count is not a quota)
{
  const s = buildSessionPlanningStatus({
    course: {
      payment_type: 'session', PackageID: 115, package_total_sessions: 56,
      package_remaining_sessions: 50, package_future_planned_sessions: 59,
      package_overage_sessions: 3, package_renewal_message: '請安排續約',
    },
    effectiveCount: 59, leaveCount: 0, hasAnySessionRows: true,
  });
  assert.equal(s.code, 'package_overplanned');
  assert.equal(s.severity, 'warning');
  assert.match(s.title, /超過剩餘 3/);
  assert.match(s.message, /續約/);
}

// Founder 2026-12-04: lessons taught past the shared plan are named, ahead of the over-planned notice
{
  const s = buildSessionPlanningStatus({
    course: {
      payment_type: 'session', PackageID: 170, package_total_sessions: 16, package_remaining_sessions: 0,
      package_used_sessions: 18, package_overage_sessions: 2,
    },
    effectiveCount: 9, leaveCount: 0, hasAnySessionRows: true,
  });
  assert.equal(s.code, 'package_overused');
  assert.equal(s.severity, 'danger');
  assert.match(s.title, /超出購買 2 堂/);
  assert.equal(s.counts.overBy, 2);
  assert.equal(s.counts.poolUsed, 18, '#6612: used is the number the server sent, not total - remaining (16)');
}

// single course partial (non-package may show course remaining)
{
  const s = buildSessionPlanningStatus({
    course: { payment_type: 'session', sessions_purchased: 12 },
    effectiveCount: 8, leaveCount: 0, hasAnySessionRows: true,
  });
  assert.equal(s.code, 'course_partially_scheduled');
  assert.match(s.message, /已排 8／購買 12/);
  assert.match(s.message, /尚有 4 堂未安排/);
  assert.match(s.message, /日期清單只列已實際排定的堂次/);
}

assert.equal(buildSessionPlanningStatus({
  course: { payment_type: 'session', sessions_purchased: 8 },
  effectiveCount: 8, leaveCount: 0, hasAnySessionRows: true,
}).code, 'healthy');
assert.equal(planningStatusToLegacyWarning({ code: 'healthy', severity: 'none' }), null);
assert.equal(buildSessionPlanningStatus({
  course: { payment_type: 'session', PackageID: 1, package_total_sessions: 56, package_remaining_sessions: 56 },
  sessionLoadFailed: true,
}).code, 'session_load_failed');
assert.equal(isSessionModeCourse({ payment_type: 'monthly' }), false);
assert.equal(isSessionModeCourse({ ScheduleMode: 'date', SessionCount: 4, sessions_purchased: 4 }), false);
assert.equal(isSessionModeCourse({ ScheduleMode: 'count', SessionCount: 8 }), true);
assert.equal(buildSessionPlanningStatus({
  course: { payment_type: 'monthly' }, effectiveCount: 2, hasAnySessionRows: true,
}), null);

console.log('sessionPlanningStatus.test.js: all assertions passed');
