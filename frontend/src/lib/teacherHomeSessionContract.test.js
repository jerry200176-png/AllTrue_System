import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../pages/TeacherHomePage.vue', import.meta.url), 'utf8');

// fetchClassSessions returns SessionViewModel (camelCase). Reading the old API
// row names makes valid sessions render as "—" / "Branch #0" (in-app #235).
const staleFields = [
  's.start_time',
  's.end_time',
  's.student_class_id',
  's.student_name',
  's.subject_name',
  's.teacher_name',
  's.learning_record_status',
  's.learning_record_id',
];

for (const field of staleFields) {
  assert.equal(source.includes(field), false, `TeacherHomePage must not read stale class-session field ${field}`);
}

// #5177: a single-day class-sessions GET can create records. Both login reads must use the
// same read-only attendance contract. SessionViewModel checks below still apply to the week.
const app = readFileSync(new URL('../App.vue', import.meta.url), 'utf8');
const today = source.match(/async function fetchPendingAttendance\(\) \{[\s\S]*?\n\}/)?.[0];
const badge = app.match(/async function mergeTeacherAttendanceBadge\(\) \{[\s\S]*?\n\}/)?.[0];
for (const reader of [today, badge]) {
  assert.match(reader, /await fetchTeacherTodayAttendance\(token[,)]/, 'both attendance reads must use the shared client');
  assert.doesNotMatch(reader, /fetchClassSessions\(|class-sessions\b/, 'login must not materialize lessons');
}
assert.match(today, /pendingAttendance\.value = rows/, 'keep the validated lessons for the task queue');
assert.match(today, /projectedAttendanceCount\.value = projectedCount/, 'keep projections separate from real lessons');
assert.match(badge, /attendance: \{ total, urgent: total \}/, 'the badge must include both task sources');
assert.match(
  source,
  /fetchClassSessionsProjection\(\{ token, start: startStr, end: endStr \}\)/,
  'weekly teacher schedule must use the completeness-safe projection API',
);
assert.equal(source.includes('branchId: s.branchId || 0'), false, 'missing branchId must not coerce to 0');
assert.equal(source.includes('Branch #'), false, 'teacher home must not render Branch #N labels');

for (const field of ['s.date', 's.startTime', 's.studentName', 's.branchId', 's.learningRecordStatus', 's.learningRecordBodyFilled']) {
  assert.equal(source.includes(field), true, `TeacherHomePage must read SessionViewModel field ${field}`);
}
assert.equal(source.includes('isProjected: !!s.isProjected'), true,
  'weekly events must preserve projected-vs-materialized state for safe actions');
assert.equal(source.includes('!ev.isProjected'), true,
  'projected weekly slots must not invoke ClassSession-only actions before materialization');

// issue 3760: submitted pending must stay visible as「已送出待審」with a view CTA;
// work queue (todayPendingEvents) still only lists missing / changes_requested.
assert.match(source, /pending:\s*'已送出待審'/,
  'TeacherHome pending chip must read 已送出待審 after submit');
assert.match(source, /ev\.formStatus === 'pending'/,
  'TeacherHome must expose a view path for submitted-pending assessments');
assert.match(source, /查看已送出/,
  'submitted-pending CTA must be labeled for viewing, not filling');
assert.match(
  source,
  /formStatus === 'missing' \|\| ev\.formStatus === 'changes_requested'/,
  'today work queue must still exclude plain pending (director review) rows',
);

// #236: a reactive week reload must retain the last good projection while the
// next request is loading, and must not let an older response replace it.
assert.equal(source.includes("weekStates.set(key, { ...previous, loading: true, error: '' });"), true,
  'week reload must retain the selected week before its replacement is ready');
assert.match(source, /pendingWeeks\.get\(key\) === pending\s*&& \(key === selectedWeek\.value\.key \|\| key === currentWeek\.value\.key\)/,
  'week reload must keep only the latest relevant request');
assert.equal(source.includes("weekStates.set(key, { sessions, loading: false, error: '', checkedAt: Date.now() });"), true,
  'a successful projection must save the result for the requested week');
const refreshNotice = source.match(/v-if="weekLoadError"[^\n]*\n\s*<p v-if="weekLoadedOnce"[^>]*>([^<]+)<\/p>/);
assert.equal(refreshNotice?.[1].trim(), '仍顯示這週上次成功載入的課表。',
  'a failed refresh must distinguish retained data from an unavailable week');

console.log('teacher home SessionViewModel contract tests passed');
