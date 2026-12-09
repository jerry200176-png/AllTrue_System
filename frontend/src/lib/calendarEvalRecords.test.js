import assert from 'node:assert/strict';
import { toCalendarEvalRecords } from './calendarEvalRecords.js';

// in-app #648: field names as the learning-record list really sends them.
const row = { id: 7, SessionDate: '2026-11-09', Subject: 'Math', student_class_label: '數學', teacher_name: '王老師', Status: 'approved', Progress: '第三章' };
assert.deepEqual(toCalendarEvalRecords([row]), [
  { id: 7, session_date: '2026-11-09', subject: '數學', teacher_name: '王老師', status: 'approved', status_label: '已審核' },
]);
// A blank draft is not "awaiting review".
assert.equal(toCalendarEvalRecords([{ ...row, Status: 'pending', Progress: ' ' }])[0].status_label, '未填');
assert.equal(toCalendarEvalRecords([{ ...row, Status: 'pending' }])[0].status_label, '待審核');

console.log('calendarEvalRecords.test.js: ok');
