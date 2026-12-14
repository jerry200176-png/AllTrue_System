import test from 'node:test';
import assert from 'node:assert/strict';
import { buildReport, gradedChecks, needsAnswer, pendingCount } from './diagnosisReport.js';

let id = 0;
const base = { studentName: '測試學生', subject: '數學', today: '2026-12-12' };
const lesson = (o) => ({ type: 'evaluation', id: ++id, course_id: 30, date: '2026-12-05', subject: '數學', approval_status: 'approved', session_status: 'attended', ...o });
const exam = (round_id, date, title, score, o) => ({ type: 'exam_score', id: ++id, round_id, date, title, subject: '數學', exam_subject: '數學', score, max_score: 100, ...o });
const graded = (text, check_result, o) => lesson({ check_result, checked_text: text, check_of_record_id: 1, ...o });

test('uses the enrolled course subject without a lesson and ignores an older conflicting subject', () => {
  const text = buildReport({ ...base, items: [lesson({ course_id: 12 })], plans: [
    { student_class_id: 10, course_subject: '數學', units: [{ title: '通分' }] },
    { student_class_id: 12, course_subject: '英文', units: [{ title: '子句' }] },
  ] });
  assert.match(text, /接下來的進度：通分。/);
  assert.doesNotMatch(text, /子句/);
});

test('a legacy plan cannot be assigned to two subjects by conflicting records or a matching title', () => {
  const items = [lesson({ course_id: 30 }), lesson({ course_id: '30', subject: '英文' })];
  const plans = [{ student_class_id: 30, title: '數學', units: [{ title: '未核對的單元' }] }];
  for (const subject of ['數學', '英文']) {
    assert.doesNotMatch(buildReport({ ...base, subject, items, plans }), /未核對的單元/);
  }
});

test('uses what staff already recorded and asks nothing', () => {
  const src = { ...base,
    items: [exam(2, '2026-12-01', '第二次段考', 72), exam(1, '2026-10-15', '第一次段考', 88, { max_score: 120 }), exam(9, '2026-12-03', '第一次模考', 40),
      lesson({ id: 500, stuck_points: '列式時\n找不到等量關係', remedy: '先畫線段圖再列式', next_check: '獨立列出兩題應用題' }),
      graded('配方法', 'independent', { date: '2026-11-20' }), graded('應用題列式', 'hinted', { date: '2026-11-21' })],
    plans: [{ status: 'active', student_class_id: 30, units: [{ sort_order: 2, title: '圓' }, { sort_order: 1, title: '相似形' }, { sort_order: 0, title: '教過的', completed_at: '2026-11-01' }] },
      { status: 'active', student_class_id: 31, units: [{ sort_order: 1, title: '別科的單元' }] }],
    nextExam: { label: '第三次段考', start_date: '2027-01-14' } };
  assert.equal(needsAnswer(src), false);
  assert.equal(buildReport(src), `測試學生｜數學 學習診斷（2026-12-12）

一、目前觀察到什麼
・段考：第二次段考 72 分，上一次 第一次段考 88/120。
・已經能獨立完成：配方法。
・還在練：應用題列式。
・12/05 上課時卡在：列式時 找不到等量關係

二、接下來怎麼教
・延續 12/05 的做法：先畫線段圖再列式
・接下來的進度：相似形、圓。

三、怎麼確認孩子會了
・下次課驗收：獨立列出兩題應用題
・第三次段考（2027/01/14）前再看一次。`);
});

test('a score alone never becomes a guess: one question, and a skip says 下次課確認', () => {
  const src = { ...base, items: [exam(2, '2026-12-01', '第二次段考', 30)] };
  assert.equal(needsAnswer(src), true);
  const text = buildReport({ ...src, answer: 'skip' });
  assert.match(text, /能不能自己起手：下次課確認。/);
  assert.equal(text.match(/・下次課確認。/g).length, 2);
  assert.doesNotMatch(text, /不會|弱|落後/);
});

test('only approved evaluations on lessons that happened reach a parent', () => {
  for (const o of [{ session_status: 'cancelled' }, { approval_status: 'pending' }, { approval_status: 'rejected' }, { approval_status: 'changes_requested' }]) {
    const items = [lesson({ stuck_points: '不該出現', remedy: '不該出現', next_check: '不該出現', progress: '不該出現', ...o }), graded('不該出現', 'independent', o)];
    assert.equal(needsAnswer({ ...base, items }), true);
    assert.doesNotMatch(buildReport({ ...base, items }), /不該出現/);
  }
  // A result that was sent back does not hide the earlier one that counts.
  assert.deepEqual(gradedChecks([graded('配方法', 'independent', { approval_status: 'rejected' }), graded('配方法', 'hinted', { date: '2026-11-01' })]).map((c) => c.result), ['hinted']);
});

test('written evaluations waiting for review are counted, blank ones made in advance are not', () => {
  const pending = { approval_status: 'pending' };
  assert.equal(pendingCount({ ...base, items: [lesson({ ...pending, stuck_points: '列式' }), lesson({ ...pending, check_result: 'hinted' }), lesson(pending), lesson({ ...pending, progress: ' ' }),
    lesson({ ...pending, progress: '英文', subject: '英文' }), lesson({ ...pending, progress: '取消', session_status: 'cancelled' }), lesson({ progress: '已核准' })] }), 2);
});

test('a check the child already passed is not asked for again', () => {
  const items = [lesson({ id: 700, date: '2026-11-28', stuck_points: '列式', remedy: '畫圖', next_check: '獨立列兩題' }),
    graded('獨立列兩題', 'independent', { check_of_record_id: 700, progress: '相似形' })];
  const text = buildReport({ ...base, items });
  assert.match(text, /已經能獨立完成：獨立列兩題。/);
  assert.doesNotMatch(text, /下次課驗收|上課時卡在|延續/);
});

test('passing the original check does not settle a new question on the same lesson', () => {
  const items = [
    lesson({ id: 701, date: '2026-11-28', next_check: '異分母加減' }),
    graded('通分', 'independent', { check_of_record_id: 701 }),
  ];
  const text = buildReport({ ...base, items });
  assert.match(text, /已經能獨立完成：通分。/);
  assert.match(text, /下次課驗收：異分母加減/);
  assert.doesNotMatch(text, /已經能獨立完成：異分母加減|下次課驗收：通分/);
});

test('the most recent approved result for that check decides whether to keep the next step', () => {
  const source = lesson({ id: 702, date: '2026-11-28', next_check: '通分', remedy: '先畫分數條' });
  const result = (id, start_time, grade, extra = {}) => graded('通分', grade, {
    id, start_time, check_of_record_id: 702, ...extra,
  });
  const items = [source, result(730, '09:00', 'independent'), result(720, '12:00', 'hinted'),
    result(740, '16:00', 'independent', { approval_status: 'pending' }),
    result(750, '17:00', 'independent', { session_status: 'cancelled' })];
  const text = buildReport({ ...base, items });
  assert.match(text, /還在練：通分。/);
  assert.match(text, /延續 11\/28 的做法：先畫分數條/);
  assert.match(text, /下次課驗收：通分/);
  const done = buildReport({ ...base, items: [result(710, '18:00', 'independent'), ...items] });
  assert.match(done, /已經能獨立完成：通分。/);
  assert.doesNotMatch(done, /還在練|下次課驗收|延續/);
});

test('a pass belongs to the original lesson and its saved question, regardless of other grades', () => {
  const source = lesson({ id: 703, date: '2026-11-28', next_check: '通分', remedy: '分數條' });
  const other = graded('通分', 'independent', { check_of_record_id: 704, course_id: 31 });
  const pass = graded('通分', 'independent', { check_of_record_id: 703, date: '2026-12-01' });
  const changed = graded('加減', 'hinted', { check_of_record_id: 703 });
  assert.match(buildReport({ ...base, items: [source, other] }), /下次課驗收：通分/);
  for (const next_check of ['  通分  ', null]) {
    const text = buildReport({ ...base, items: [{ ...source, next_check }, pass, other, changed] });
    assert.doesNotMatch(text, /下次課驗收|延續/);
  }
});

test('an exam under way is not called upcoming, one round is one exam, and last year is dated with its year', () => {
  const items = [exam(2, '2026-12-01', '第二次段考', 70, { exam_subject: '理化' }), exam(2, '2026-12-01', '第二次段考', 82, { exam_subject: '自然' }), lesson({ date: '2025-12-03', stuck_points: '單位換算' })];
  const text = buildReport({ ...base, items, nextExam: { label: '第三次段考', start_date: '2026-12-11', end_date: '2026-12-13' } });
  assert.doesNotMatch(text, /上一次|前再看一次/);
  assert.match(text, /段考（自然）：第二次段考 82 分。/);
  assert.match(text, /2025\/12\/03 上課時卡在：單位換算/);
});
