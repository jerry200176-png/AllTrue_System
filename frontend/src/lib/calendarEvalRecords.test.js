import assert from 'node:assert/strict';
import { toCalendarEvalRecords } from './calendarEvalRecords.js';

// in-app #648: field names as the learning-record list really sends them.
const row = { id: 7, SessionDate: '2026-11-09', Subject: 'Math', student_class_label: '數學', teacher_name: '王老師', Status: 'approved', Progress: '第三章' };
assert.deepEqual(toCalendarEvalRecords([row]), [
  { id: 7, session_date: '2026-11-09', subject: '數學', teacher_name: '王老師', status: 'approved', status_label: '已審核', parent_feedback: null },
]);
// Preserves parent_feedback so teachers & directors see parent messages directly from the calendar session sheet (#6346).
const withFb = {
  ...row,
  parent_feedback: {
    id: 41,
    content: ' 孩子說單元三應用題還不太熟 ',
    updated_at: '2026-12-14T10:00:00+08:00',
    unread_for_teacher: true,
    unread_for_director: false,
    awaiting_staff_reply: true,
    reply_count: 0,
  },
};
assert.deepEqual(toCalendarEvalRecords([withFb])[0].parent_feedback, {
  id: 41,
  content: '孩子說單元三應用題還不太熟',
  updated_at: '2026-12-14T10:00:00+08:00',
  unread_for_teacher: true,
  unread_for_director: false,
  awaiting_staff_reply: true,
  reply_count: 0,
});
assert.equal(toCalendarEvalRecords([{ ...row, parent_feedback: { id: 42, content: '   ' } }])[0].parent_feedback, null);
// A blank draft is not "awaiting review".
assert.equal(toCalendarEvalRecords([{ ...row, Status: 'pending', Progress: ' ' }])[0].status_label, '未填');
assert.equal(toCalendarEvalRecords([{ ...row, Status: 'pending' }])[0].status_label, '待審核');

console.log('calendarEvalRecords.test.js: ok');
