import assert from 'node:assert/strict';
import {
  trustPeopleSlice,
  trustPeopleSummary,
  trustDecisionTitle,
  parseTrustFocus,
  filterGroupsByTrustFocus,
  trustStudentRows,
} from './trustDecisionDisplay.js';

const dupItem = {
  key: 'calendar_duplicate',
  title: '偵測到 3 組跨約重複堂',
  people_total: 3,
  people: [
    { student_id: 172, student_name: '高瑞璋', student_class_id: 315 },
    { student_id: 172, student_name: '高瑞璋', student_class_id: 315 },
    { student_id: 172, student_name: '高瑞璋', student_class_id: 315 },
  ],
};

assert.equal(trustPeopleSummary(dupItem), '高瑞璋', 'single student summary');
assert.equal(
  trustDecisionTitle(dupItem),
  '高瑞璋：3 組跨約重複堂',
  'single student title rewrite',
);

const multiItem = {
  key: 'calendar_duplicate',
  title: '偵測到 5 組跨約重複堂',
  people: [
    { student_name: '甲同學' },
    { student_name: '乙同學' },
  ],
};
assert.equal(trustPeopleSummary(multiItem), '甲同學、乙同學', 'multi student summary');
assert.equal(trustDecisionTitle(multiItem), '偵測到 5 組跨約重複堂', 'multi student keeps generic title');

assert.equal(trustPeopleSlice({ people: Array.from({ length: 12 }, (_, i) => ({ id: i })) }).length, 8);

const focus = parseTrustFocus(JSON.stringify({
  student_name: '高瑞璋',
  student_id: 172,
  decision_key: 'calendar_duplicate',
  at: Date.now(),
}));
assert.ok(focus);
assert.equal(focus.studentName, '高瑞璋');
assert.equal(focus.studentId, 172);

assert.equal(parseTrustFocus('not-json'), null);
assert.equal(parseTrustFocus(JSON.stringify({ at: Date.now(), decision_key: 'dormant_hold' })), null);

const groups = [
  { student_id: 172, student_name: '高瑞璋', _key: 'a' },
  { student_id: 99, student_name: '高瑞璋', _key: 'b' },
  { student_id: 100, student_name: '高瑞璋恩', _key: 'c' },
];
const filtered = filterGroupsByTrustFocus(groups, { studentName: '高瑞璋', studentId: 172 });
assert.deepEqual(filtered.map(group => group.student_id), [172]);
assert.deepEqual(filterGroupsByTrustFocus(groups, { studentName: '高瑞璋', studentId: 0 }), groups);
assert.equal(trustDecisionTitle({ ...dupItem, people: groups.slice(0, 2) }), dupItem.title);

// In-app 658: each student chip carries the duplicated date and time, one line per slot.
const slotItem = {
  people: [
    { student_id: 1, student_name: '甲同學', why: '2026/12/03 15:00 有 2 門課重疊' },
    { student_id: 1, student_name: '甲同學', why: '2026/12/10 15:00 有 2 門課重疊' },
    { student_id: 1, student_name: '甲同學', why: '2026/12/10 15:00 有 2 門課重疊' },
    { student_id: 2, student_name: '乙同學', why: '2026/11/05 16:00 有 2 門課重疊' },
    { student_id: 3, student_name: '', why: 'x' },
  ],
};
const slotRows = trustStudentRows(slotItem);
assert.deepEqual(slotRows.map(r => r.person.student_id), [1, 2]);
assert.deepEqual(slotRows[0].details, ['2026/12/03 15:00 有 2 門課重疊', '2026/12/10 15:00 有 2 門課重疊']);
const manySlots = trustStudentRows({
  people: [1, 2, 3, 4, 5].map(d => ({ student_id: 1, student_name: '甲同學', why: `12/0${d} 15:00` })),
});
assert.deepEqual(manySlots[0].details, ['12/01 15:00', '12/02 15:00', '12/03 15:00', '另 2 筆']);

// The server caps the payload campus-wide; its per-student total still drives the remainder.
const capped = trustStudentRows({
  people: [{ student_id: 1, student_name: '甲同學', why: '12/01 15:00', student_slot_total: 25 }],
});
assert.deepEqual(capped[0].details, ['12/01 15:00', '另 24 筆']);

// Capped preview shows one student, but the campus has groups for others too: keep the full title.
const cappedDup = {
  key: 'calendar_duplicate',
  title: '偵測到 21 組跨約重複堂',
  people_total: 21,
  people: [{ student_id: 1, student_name: '甲同學', student_slot_total: 20 }],
};
assert.equal(trustDecisionTitle(cappedDup), '偵測到 21 組跨約重複堂');
assert.equal(
  trustDecisionTitle({ ...cappedDup, people: [{ ...cappedDup.people[0], student_slot_total: 21 }] }),
  '甲同學：21 組跨約重複堂',
);

console.log('trustDecisionDisplay.test.js: all assertions passed');

// #6627: this list checks lessons left and the calendar, not whether money was received.
assert.equal(
  trustDecisionTitle({ key: 'stranded_paid', title: '3 堂還有剩餘，但沒有排未來的課', people: [{ student_id: 5, student_name: '測試生' }] }),
  '測試生：還有堂數，沒排未來的課',
  'stranded title does not claim payment',
);
