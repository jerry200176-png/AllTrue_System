import assert from 'node:assert/strict';
import {
  buildDirectorDashboardTasks,
  directorDayRows,
  sortDirectorDashboardTasks,
} from './directorDashboardTasks.js';

const tasks = buildDirectorDashboardTasks({
  pendingAttendanceCount: 2,
  exceptionWorkflowCount: 1,
  pendingEvaluationsCount: 3,
  unreadFeedbackCount: 0,
  adoptionTasks: [
    { id: 'a', title: '低優先工作', status: 'pending', owner: '行政' },
    { id: 'b', title: '逾期工作', status: 'overdue', owner: '主任' },
  ],
});

assert.deepEqual(tasks.map((item) => item.type), ['adoption', 'attendance', 'parent-leave', 'evaluations', 'adoption']);
assert.equal(tasks.find((item) => item.type === 'attendance').actionLabel, '前往點名');
assert.equal(tasks.find((item) => item.type === 'parent-leave').target.section, 'exception-workflows');
assert.equal(tasks.find((item) => item.type === 'adoption').severity, 'critical');

const sorted = sortDirectorDashboardTasks([
  { id: 'late', severity: 'warning', dueAt: '明天', owner: '主任' },
  { id: 'urgent', severity: 'critical', dueAt: '今日', owner: '主任' },
]);
assert.deepEqual(sorted.map((item) => item.id), ['urgent', 'late']);

assert.equal(buildDirectorDashboardTasks({}).length, 0);

const date = '2026-06-20';
const day = { api_kind: 'director_today', completeness: 'full', branch_id: 1, date, data: [] };
const real = { id: 9, student_class_id: 3, status: 'scheduled', start_time: '10:00', end_time: '12:00' };
const preview = { ...real, id: null, status: 'projected', start_time: '14:00', end_time: '16:00' };
assert.deepEqual(directorDayRows(day, 1, date), []);
assert.deepEqual(directorDayRows({ ...day, data: [real, preview] }, 1, date).map(r => r.key), ['lesson-9', 'preview-3-14:00']);
for (const status of ['scheduled', 'rescheduled', 'leave', 'suspended', 'trial', 'trial_absent',
  'tutoring_attend', 'tutoring_absent', 'duty', 'late', 'attended', 'completed', 'absent']) {
  assert.equal(directorDayRows({ ...day, data: [{ ...real, status }] }, 1, date).length, 1);
}
for (const invalid of [{ ...real, status: 'superseded' }, { ...real, status: 'cancelled' }, { ...real, status: 'voided' },
  { ...preview, id: 12 }, { ...real, id: null }, { ...real, status: 'Leave' }, { ...real, status: 'unknown' },
  { ...real, status: 'constructor' }, { ...real, status: ['scheduled'] },
  { ...real, start_time: '24:00' }, { ...real, end_time: '10:72' }, { ...preview, start_time: null },
  { ...real, start_time: '9:30' }, { ...real, end_time: undefined }, { ...preview, end_time: ['15:00'] }]) {
  assert.throws(() => directorDayRows({ ...day, data: [invalid] }, 1, date));
}
for (const fields of [{ date: '2026-06-19' }, { branch_id: 2 }, { api_kind: 'projection' },
  { completeness: 'partial' }, { data: [preview, preview] }, { data: null }]) {
  assert.throws(() => directorDayRows({ ...day, ...fields }, 1, date));
}

// Sidebar IA: schedule reports, duplicate review and the inbox live in the to-do list, only while pending.
const todo = buildDirectorDashboardTasks({ scheduleDiscrepancyCount: 2, duplicateReviewCount: 3, inboxCount: 5 });
assert.deepEqual(todo.map((item) => item.type).sort(), ['duplicate-review', 'inbox', 'schedule-discrepancy']);
assert.equal(todo.find((item) => item.type === 'schedule-discrepancy').target.page, 'schedule-discrepancy');
assert.equal(todo.find((item) => item.type === 'duplicate-review').target.page, 'duplicate-review');
assert.equal(todo.find((item) => item.type === 'duplicate-review').count, 3);
assert.equal(todo.find((item) => item.type === 'inbox').target.page, 'notifications');
assert.equal(todo.find((item) => item.type === 'inbox').count, 5);
assert.equal(buildDirectorDashboardTasks({ scheduleDiscrepancyCount: 0, duplicateReviewCount: 0, inboxCount: 0 }).length, 0);
