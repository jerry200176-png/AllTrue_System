import assert from 'node:assert/strict';
import {
  buildTeacherTasks,
  countTeacherTasks,
  TEACHER_LEAVE_STATUSES,
} from './teacherDailyWorkflow.js';

const base = {
  pendingAttendance: [],
  pendingLearning: [],
  overdueLearning: [],
  awaitingReplies: [],
};

const makeSession = (id, status = 'scheduled') => ({
  class_session_id: id,
  session_date: '2026-08-02',
  start_time: '10:00',
  end_time: '11:00',
  student_name: `學生${id}`,
  subject_name: '英文',
  status,
});

const makeLearning = (id, status = 'pending') => ({
  id,
  class_session_id: id,
  session_date: '2026-08-02',
  start_time: '09:00',
  end_time: '10:00',
  student_name: `學生${id}`,
  subject_name: '數學',
  form_status: status,
});

assert.deepEqual(TEACHER_LEAVE_STATUSES, ['leave', 'leave_requested', 'leave_adjusted', 'excused']);

const tasks = buildTeacherTasks({
  ...base,
  pendingAttendance: [makeSession(1), makeSession(2, 'leave_requested')],
  pendingLearning: [makeLearning(1), makeLearning(3, 'changes_requested')],
  overdueLearning: [makeLearning(3, 'pending'), makeLearning(4, 'pending')],
  awaitingReplies: [{ id: 99, count: 2 }],
});

assert.equal(tasks.filter((task) => task.type === 'attendance').length, 1, 'attendance should exclude leave_requested');
assert.equal(tasks.filter((task) => task.type === 'learning' && task.id === 'learning-3').length, 1, 'learning should dedupe overdue and pending');
assert.equal(tasks[0].actionLabel, '修改評量', 'changes requested should be first and actionable');
assert.equal(tasks.filter((task) => task.type === 'feedback').length, 1);
assert.equal(tasks.find((task) => task.type === 'attendance').actionLabel, '開始點名');
assert.equal(countTeacherTasks(tasks), 6, 'aggregate count should include grouped feedback messages');
assert.equal(countTeacherTasks([{ count: 2 }, { count: 'bad' }, { count: 0 }]), 3);

const chronologicalTodayTasks = buildTeacherTasks({
  ...base,
  pendingAttendance: [{
    ...makeSession(10),
    start_time: '10:00',
    end_time: '12:00',
  }],
  pendingLearning: [{
    ...makeLearning(13),
    start_time: '13:00',
    end_time: '15:00',
  }],
});

assert.equal(
  chronologicalTodayTasks[0].id,
  'attendance-10',
  'same-tier work due at 10:00 should come before a 13:00 learning record',
);

const sameSessionTasks = buildTeacherTasks({
  ...base,
  pendingAttendance: [{ ...makeSession(20), start_time: '14:00', end_time: '16:00' }],
  pendingLearning: [{ ...makeLearning(20), start_time: '14:00', end_time: '16:00' }],
});
assert.deepEqual(
  sameSessionTasks.map((task) => task.type),
  ['attendance', 'learning'],
  'attendance comes first only when both ordinary tasks carry the same class-session id',
);

const sameSessionWithStaleTimes = buildTeacherTasks({
  ...base,
  pendingAttendance: [{ ...makeSession(21), start_time: '14:05', end_time: '16:05' }],
  pendingLearning: [{ ...makeLearning(21), start_time: '14:00', end_time: '16:00' }],
});
assert.deepEqual(
  sameSessionWithStaleTimes.map((task) => task.type),
  ['attendance', 'learning'],
  'a reliable same-session id keeps attendance first even if one payload carries stale display times',
);

const campusA = { ...makeSession(31), branch_id: 9, start_time: '15:00', end_time: '17:00' };
const campusB = { ...makeSession(32), branch_id: 15, start_time: '15:00', end_time: '17:00' };
const campusLearningA = { ...makeLearning(31), branch_id: 9, start_time: '15:00', end_time: '17:00' };
const campusLearningB = { ...makeLearning(32), branch_id: 15, start_time: '15:00', end_time: '17:00' };
const crossCampusFirst = buildTeacherTasks({
  ...base,
  pendingAttendance: [campusB, campusA],
  pendingLearning: [campusLearningB, campusLearningA],
});
const crossCampusSecond = buildTeacherTasks({
  ...base,
  pendingAttendance: [campusA, campusB],
  pendingLearning: [campusLearningA, campusLearningB],
});
assert.deepEqual(
  crossCampusFirst.map((task) => task.id),
  crossCampusSecond.map((task) => task.id),
  'same-time cross-campus sessions keep deterministic ordering without a global attendance priority',
);

const empty = buildTeacherTasks(base);
assert.deepEqual(empty, []);
assert.equal(countTeacherTasks(empty), 0);

const examTasks = buildTeacherTasks({
  ...base,
  pendingExams: [{
    exam_round_id: 7,
    title: '第一次段考',
    incomplete_students: 3,
    entry_deadline: '2026-10-20',
    campus_id: 1,
  }],
});
assert.equal(examTasks.length, 1);
assert.equal(examTasks[0].type, 'exam');
assert.equal(examTasks[0].actionLabel, '去登分');
assert.equal(examTasks[0].target.examRoundId, 7);
assert.equal(countTeacherTasks(examTasks), 3);

const examCompleteIgnored = buildTeacherTasks({
  ...base,
  pendingExams: [{ exam_round_id: 8, title: '已登完', incomplete_students: 0 }],
});
assert.deepEqual(examCompleteIgnored, []);

const leaveTasks = buildTeacherTasks({
  ...base, pendingAttendance: [makeSession(9)], pendingLeaveCount: 2, awaitingReplies: [{ count: 3 }],
});
assert.deepEqual(leaveTasks.map(t => t.type), ['attendance', 'leave', 'feedback']);
assert.equal(countTeacherTasks(leaveTasks), 6);
assert.equal(leaveTasks[1].actionLabel, '查看請假');
assert.deepEqual(buildTeacherTasks({ ...base, pendingLeaveCount: -1 }), []);
