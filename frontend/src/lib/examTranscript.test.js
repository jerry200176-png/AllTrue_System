import test from 'node:test';
import assert from 'node:assert/strict';
import { buildTranscript, examKind, schoolTerm, scoreCell } from './examTranscript.js';

test('January still belongs to 上學期 and February starts 下學期', () => {
  assert.deepEqual(['2026-08-01', '2027-01-20', '2027-02-10', '2027-07-31', ''].map(schoolTerm),
    [{ year: 115, semester: 1 }, { year: 115, semester: 1 }, { year: 115, semester: 2 }, { year: 115, semester: 2 }, null]);
});

test('a blank is never zero, and only an unusual full mark is written out', () => {
  assert.deepEqual([undefined, { score: null }, { score: 0, max_score: 100 }, { is_absent: true, score: 0 }, { score: 72.5, max_score: 120 }].map(scoreCell),
    ['—', '—', '0', '缺考', '72.5/120']);
});

test('段考, 模考 and 小考 of the same term stay in separate tables', () => {
  const row = (o) => ({ date: '2026-12-01', subject: '數學', score: 60, max_score: 100, grade: 9, ...o });
  const t = buildTranscript([row({ round_id: 3, title: '隨堂小考' }), row({ round_id: 2, title: '第一次模考' }), row({ round_id: 1, title: '115第二次段考' })]);
  assert.deepEqual(t.map((x) => x.title), ['國三上學期・115 學年', '國三上學期・115 學年・模考', '國三上學期・115 學年・小考']);
  assert.equal(t[0].exams[0].label, '第二次');
  const mixed = buildTranscript([row({ round_id: 4, title: '國三第一次複習考' }), row({ round_id: 5, title: '第一次段考' })]);
  assert.deepEqual(mixed.map((x) => x.exams[0].label), ['第一次', '國三第一次複習考']);
  assert.equal(examKind('115(上) - 國中 - 第二次段考'), '段考');
});

test('subjects keep the school order, and 自然 and 理化 of one exam both show', () => {
  const row = (subject, score, exam_subject) => ({ round_id: 1, title: '第一次段考', date: '2026-10-15', subject, exam_subject, score, max_score: 100 });
  const [t] = buildTranscript([row('理化', 70, '理化'), row('數學', 60), row('國文', 90), row('理化', 55, '自然')]);
  assert.deepEqual(t.subjects, [{ name: '國文', cells: ['90'] }, { name: '數學', cells: ['60'] }, { name: '自然', cells: ['55'] }, { name: '理化', cells: ['70'] }]);
});
