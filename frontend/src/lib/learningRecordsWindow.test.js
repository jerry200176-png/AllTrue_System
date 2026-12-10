import assert from 'node:assert/strict';
import {
  resolveLearningRecordsDefaultWindowStart,
  shouldApplyLearningRecordsDefaultWindow,
} from './learningRecordsWindow.js';

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'all',
    teacherPriorityFilter: 'unfilled',
  }),
  false,
  'teacher unfilled priority must not hide old pending work behind the default window'
);

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'pending',
    teacherPriorityFilter: 'all',
  }),
  false,
  'teacher pending tab must not apply the default window'
);

assert.equal(
  resolveLearningRecordsDefaultWindowStart({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'all',
    teacherPriorityFilter: 'overdue',
    now: '2026-12-04T12:00:00+08:00',
  }),
  '',
  'teacher overdue priority must preserve older unfinished evaluations'
);

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'approved',
    teacherPriorityFilter: 'all',
  }),
  true,
  'completed/non-todo views should keep the default history window'
);

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: false,
    reviewTab: 'pending',
  }),
  false,
  'director pending review must remain outside the default window'
);

assert.equal(
  resolveLearningRecordsDefaultWindowStart({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'approved',
    teacherPriorityFilter: 'all',
    now: '2026-05-16T12:00:00+08:00',
  }),
  '2026-02-15'
);

// #138/#139: filtering by parent feedback must lift the window so older feedback is reachable.
assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: false,
    reviewTab: 'approved',
    feedbackFilter: 'unread',
  }),
  false,
  'director unread-feedback filter must not hide older feedback behind the default window'
);

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'approved',
    teacherPriorityFilter: 'all',
    feedbackFilter: 'has',
  }),
  false,
  'teacher has-feedback filter must not apply the default window'
);

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: true,
    teacherFilterTab: 'approved',
    teacherPriorityFilter: 'all',
    feedbackFilter: 'awaiting_reply',
  }),
  false,
  'awaiting_reply filter must not apply the default window'
);

assert.equal(
  shouldApplyLearningRecordsDefaultWindow({
    days: 90,
    isTeacher: false,
    reviewTab: 'approved',
    feedbackFilter: 'all',
  }),
  true,
  'feedback filter "all" keeps the normal default history window'
);

console.log('learningRecordsWindow.test.js: all assertions passed');
