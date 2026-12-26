import assert from 'node:assert/strict';
import {
  dedupeSessionsByStudentSlot,
  pickBestSessionRow,
  resolveSessionIdForSubstitute,
  resolveSessionRowForCell,
  resolveClickedSessionRow,
  exactSessionIdForCell,
  cancelTargetLabel,
  sameLessonAsConfirmed,
  lessonSnapshot,
} from './classSessionPick.js';

const rows = [
  { id: 9421, session_date: '2026-05-17', start_time: '10:00', status: 'attended' },
  { id: 9427, session_date: '2026-05-17', start_time: '12:30', status: 'scheduled' },
];

assert.equal(
  resolveSessionIdForSubstitute(rows, '2026-05-17', '12:30'),
  9427,
  'substitute must target the cell start_time, not the attended row'
);

assert.equal(
  resolveSessionIdForSubstitute(rows, '2026-05-17', ''),
  9421,
  'without start hint, attended row still wins'
);

assert.equal(
  resolveSessionIdForSubstitute(
    [
      { id: 1, session_date: '2026-05-17', start_time: '12:30:00', status: 'scheduled' },
      { id: 2, session_date: '2026-05-17', start_time: '10:00:00', status: 'attended' },
    ],
    '2026-05-17',
    '12:30'
  ),
  1,
  'HH:mm:ss start times normalize correctly'
);

assert.equal(
  pickBestSessionRow([
    { id: 10, status: 'scheduled' },
    { id: 20, status: 'attended' },
  ]).id,
  20,
  'pickBestSessionRow prefers attended when no time hint'
);

// in-app #224: a manually-booked session (逐堂手動排課, #211) can have a
// start_time that differs from the course's default/contract start_time.
// findSessionRowForCell() in SmartCalendar.vue must still find it (via this
// resolver) so 取消本堂/roll-call/eval badges stay available — not just the
// grid-render path, which never had this restriction.
assert.equal(
  resolveSessionRowForCell(
    [{ id: 5001, session_date: '2026-08-08', start_time: '17:00', status: 'scheduled' }],
    '2026-08-08',
    '18:00' // course.start_time — the course's usual slot, different from this row's actual time
  )?.id,
  5001,
  'off-template session (time differs from course default) must still resolve via same-date fallback'
);

assert.equal(
  resolveSessionRowForCell(
    [{ id: 5002, session_date: '2026-08-08', start_time: '18:00', status: 'scheduled' }],
    '2026-08-08',
    '18:00'
  )?.id,
  5002,
  'exact-time match still wins when the row matches the course default (no regression)'
);

assert.equal(
  resolveSessionRowForCell([], '2026-08-08', '18:00'),
  null,
  'no rows for the date resolves to null'
);

assert.equal(
  resolveSessionRowForCell(
    [{ id: 5003, session_date: '2026-08-09', start_time: '18:00', status: 'scheduled' }],
    '2026-08-08',
    '18:00'
  ),
  null,
  'rows on a different date must not match'
);

// in-app #239: a course can have more than one ClassSession on the same date
// (R39 — e.g. a same-day reschedule leaves a leftover row, or a leave/makeup
// pair shares the date). When the cell's time hint doesn't exactly match any
// row, the resolver must not silently fall back to "any row on this date" by
// status/id alone — that can target a completely different occurrence than
// the one the director clicked, so the substitute POST "succeeds" against the
// wrong ClassSession and the cell the director is looking at never changes.
// It must prefer the same-date row whose time is *closest* to the hint.
assert.equal(
  resolveSessionRowForCell(
    [
      { id: 9002, session_date: '2026-08-21', start_time: '09:00', status: 'scheduled' }, // higher id, far from hint
      { id: 9001, session_date: '2026-08-21', start_time: '15:30', status: 'scheduled' }, // lower id, close to hint
    ],
    '2026-08-21',
    '15:00' // no exact 30-min-rounded match; must not fall back to "highest id" (9002, wrong)
  )?.id,
  9001,
  'ambiguous same-date match must prefer the row closest to the hinted time, not the highest id'
);

assert.equal(
  resolveSessionRowForCell(
    [
      { id: 8001, session_date: '2026-08-21', start_time: '09:00', status: 'attended' }, // far from hint, but higher status priority
      { id: 8002, session_date: '2026-08-21', start_time: '15:15', status: 'scheduled' }, // close to hint, lower status priority
    ],
    '2026-08-21',
    '15:00' // must not fall back to "attended wins" (8001, wrong) when time clearly disambiguates
  )?.id,
  8002,
  'nearest-time match wins over status priority when times clearly disambiguate'
);

const deduped = dedupeSessionsByStudentSlot([
  { id: 100, student_id: 5, session_date: '2026-06-28', start_time: '10:00', status: 'scheduled', learning_record_status: 'missing' },
  { id: 200, student_id: 5, session_date: '2026-06-28', start_time: '10:00', status: 'attended', learning_record_status: 'approved' },
]);
assert.equal(deduped.length, 1, 'same student slot collapses to one row');
assert.equal(deduped[0].id, 200, 'attended session wins over scheduled duplicate');

// fetchClassSessions normalizes rows to camelCase before TeacherHomePage uses
// this helper. The same renewal-overlap pair must still collapse.
const camelCaseDeduped = dedupeSessionsByStudentSlot([
  { id: 210, studentId: 5, date: '2026-06-28', startTime: '12:00', status: 'scheduled', learningRecordStatus: 'missing' },
  { id: 220, studentId: 5, date: '2026-06-28', startTime: '12:00', status: 'attended', learningRecordStatus: 'approved' },
]);
assert.equal(camelCaseDeduped.length, 1, 'normalized SessionViewModels collapse to one teacher-home row');
assert.equal(camelCaseDeduped[0].id, 220, 'normalized attended session wins over scheduled duplicate');

// in-app #188 regression: rows that cannot be keyed must NEVER be dropped.
const twoStudentsSameSlot = dedupeSessionsByStudentSlot([
  { id: 301, student_id: 5, session_date: '2026-06-28', start_time: '10:00', status: 'attended' },
  { id: 302, student_id: 9, session_date: '2026-06-28', start_time: '10:00', status: 'scheduled' },
]);
assert.equal(twoStudentsSameSlot.length, 2, 'distinct students sharing a slot are both kept');

const missingStart = dedupeSessionsByStudentSlot([
  { id: 401, student_id: 5, session_date: '2026-06-28', start_time: '', status: 'attended' },
  { id: 402, student_id: 9, session_date: '2026-06-28', start_time: null, status: 'scheduled' },
]);
assert.equal(missingStart.length, 2, 'rows with empty/null start_time pass through instead of being dropped');

const missingStudent = dedupeSessionsByStudentSlot([
  { id: 501, session_date: '2026-06-28', start_time: '10:00', status: 'attended' },
  { id: 502, session_date: '2026-06-28', start_time: '11:00', status: 'scheduled' },
]);
assert.equal(missingStudent.length, 2, 'rows with no student identifier pass through instead of being dropped');

const mixed = dedupeSessionsByStudentSlot([
  { id: 601, student_id: 5, session_date: '2026-06-28', start_time: '10:00', status: 'scheduled' },
  { id: 602, student_id: 5, session_date: '2026-06-28', start_time: '10:00', status: 'attended' },
  { id: 603, session_date: '2026-06-28', start_time: '', status: 'scheduled' },
]);
assert.equal(mixed.length, 2, 'true duplicate collapses while the unkeyable row is still kept');
assert.ok(mixed.some((r) => r.id === 603), 'unkeyable row survives alongside collapsed duplicate');

// in-app #690: two lessons of one contract on one day, the contract's default time (16:00) exactly between them.
const twoADay = [
  { id: 54873, session_date: '2026-12-26', start_time: '15:00', end_time: '17:00', status: 'attended' },
  { id: 54874, session_date: '2026-12-26', start_time: '17:00', end_time: '19:00', status: 'scheduled' },
];
assert.equal(resolveSessionRowForCell(twoADay, '2026-12-26', '16:00').id, 54873, 'the old guess: a tie goes to the taught lesson');
assert.equal(resolveClickedSessionRow(twoADay, 54874, '2026-12-26', '16:00').id, 54874, 'cancel hits the clicked lesson, not the taught one');
assert.equal(resolveClickedSessionRow(twoADay, '54873', '2026-12-26', '16:00').id, 54873, 'a clicked taught lesson is still itself');
assert.equal(resolveClickedSessionRow(twoADay, 54874, '2026-12-27', '16:00'), null, 'a click remembered from another day is not reused');
assert.equal(resolveClickedSessionRow(twoADay, 999, '2026-12-26', '17:00'), null, 'a remembered lesson that is gone is never replaced by a guess');
// Astra's counter-example: 09:00 taught (1), 11:00 scheduled (2), default 10:00; a refresh removes or moves lesson 2.
const taughtOnly = [{ id: 1, session_date: '2026-12-26', start_time: '09:00', status: 'attended' }];
assert.equal(resolveClickedSessionRow(taughtOnly, 2, '2026-12-26', '10:00'), null, 'clicked lesson removed: not the taught one');
assert.equal(resolveClickedSessionRow([...taughtOnly, { id: 2, session_date: '2026-12-27', start_time: '11:00', status: 'scheduled' }], 2, '2026-12-26', '10:00'), null, 'clicked lesson moved to the next day: not the taught one');
assert.equal(sameLessonAsConfirmed(twoADay[1], { ...twoADay[1] }), true);
assert.equal(sameLessonAsConfirmed(twoADay[0], twoADay[1]), false, 'another lesson');
assert.equal(sameLessonAsConfirmed({ ...twoADay[1], status: 'attended' }, twoADay[1]), false, 'status changed since the confirm opened');
assert.equal(sameLessonAsConfirmed({ ...twoADay[1], session_date: '2026-12-27' }, twoADay[1]), false, 'moved since the confirm opened');
assert.equal(sameLessonAsConfirmed(null, twoADay[1]), false);
assert.equal(resolveClickedSessionRow(twoADay, null, '2026-12-26', '15:00').id, 54873, 'no click remembered: the time match as before');
assert.equal(cancelTargetLabel(twoADay[1]), '12/26 17:00–19:00');
assert.equal(cancelTargetLabel(twoADay[0]), '12/26 15:00–17:00（已點名）');
assert.equal(cancelTargetLabel(null), '');
// Review 2026-12-26: a cell without a lesson row must not borrow another lesson, and a retime on the same day is a change.
assert.equal(resolveClickedSessionRow(twoADay, null, '2026-12-26', '16:00', true), null, 'opened from a cell that has no lesson: nothing is guessed');
assert.equal(resolveClickedSessionRow(taughtOnly, null, '2026-12-26', '10:00', true), null, 'cell had no row, a refresh brings another lesson: still nothing');
const overlapping = [
  { id: 71, session_date: '2026-12-26', start_time: '17:00', end_time: '19:00', status: 'scheduled' },
  { id: 72, session_date: '2026-12-26', start_time: '17:00', end_time: '19:00', status: 'scheduled' },
];
assert.equal(resolveClickedSessionRow(overlapping, 72, '2026-12-26', '17:00', true).id, 72, 'two lessons at one time: the cell\'s own id decides');
assert.equal(sameLessonAsConfirmed({ ...twoADay[1], start_time: '18:00', end_time: '20:00' }, lessonSnapshot(twoADay[1])), false, 'retimed on the same day since the confirm opened');
assert.equal(sameLessonAsConfirmed({ ...twoADay[1], start_time: '17:00:00', end_time: '19:00:00' }, lessonSnapshot(twoADay[1])), true, 'seconds in the time are not a change');
assert.equal(lessonSnapshot(twoADay[1], 88).student_class_id, 88, 'falls back to the editing contract id when row omits it');
assert.equal(sameLessonAsConfirmed({ ...twoADay[1], student_class_id: 99 }, lessonSnapshot(twoADay[1], 88), 88), false, 'reassigned to another contract since the confirm opened');
assert.equal(sameLessonAsConfirmed({ ...twoADay[1], start_time: '17:00' }, lessonSnapshot({ ...twoADay[1], start_time: '' }, 88), 88), false, 'blank start_time filled since the confirm opened');
// Day-view teacher columns populate exact non-cancelled class_session_id before fromCell=true click handling.
assert.equal(exactSessionIdForCell(twoADay, '2026-12-26', '17:00'), 54874, 'day-view cell gets exact materialized session id');
assert.equal(exactSessionIdForCell(twoADay, '2026-12-26', '16:00'), null, 'day-view projected time without exact session stays null (never guesses 15:00 or 17:00)');
assert.equal(exactSessionIdForCell([
  { id: 90, session_date: '2026-12-26', start_time: '17:00', status: 'cancelled' },
  { id: 91, session_date: '2026-12-26', start_time: '17:00', status: 'scheduled' },
], '2026-12-26', '17:00'), 91, 'day-view exact match skips cancelled rows');
