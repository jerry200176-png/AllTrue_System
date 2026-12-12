import test from 'node:test';
import assert from 'node:assert/strict';
import { buildReport, needsAnswer } from './diagnosisReport.js';

const base = { studentName: '測試學生', subject: '數學', today: '2026-12-12' };
const lesson = (o) => ({ type: 'evaluation', date: '2026-12-05', approval_status: 'approved', session_status: 'attended', ...o });

test('uses what staff already recorded and asks nothing', () => {
  const src = { ...base,
    exams: [{ title: '第二次段考', score: 72, max_score: 100 }, { title: '第一次段考', score: 88, max_score: 120 }],
    lessons: [lesson({ stuck_points: '列式時\n找不到等量關係', remedy: '先畫線段圖再列式', next_check: '獨立列出兩題應用題' })],
    mastered: [{ text: '配方法' }], notYet: [{ text: '應用題列式' }], nextUnits: ['相似形'], nextExam: { label: '第三次段考', start_date: '2027-01-14' } };
  assert.equal(needsAnswer(src), false);
  assert.equal(buildReport(src), `測試學生｜數學 學習診斷（2026-12-12）

一、目前觀察到什麼
・段考：第二次段考 72 分，上一次 第一次段考 88/120。
・已經能獨立完成：配方法。
・還在練：應用題列式。
・12/05 上課時卡在：列式時 找不到等量關係

二、接下來怎麼教
・先畫線段圖再列式
・接下來的進度：相似形。

三、怎麼確認孩子會了
・下次課驗收：獨立列出兩題應用題
・第三次段考（01/14）前再看一次。`);
});

test('a score alone never becomes a guess: one question, and a skip says 下次課確認', () => {
  const src = { ...base, exams: [{ title: '第二次段考', score: 30, max_score: 100 }], lessons: [], mastered: [], notYet: [] };
  assert.equal(needsAnswer(src), true);
  const text = buildReport({ ...src, answer: 'skip' });
  assert.match(text, /能不能自己起手：下次課確認。/);
  assert.equal(text.match(/・下次課確認。/g).length, 2);
  assert.doesNotMatch(text, /不會|弱|落後/);
});

test('cancelled lessons and records sent back by the director are left out', () => {
  const lessons = [lesson({ stuck_points: '取消的課', session_status: 'cancelled' }), lesson({ stuck_points: '被退回', approval_status: 'rejected' })];
  assert.equal(needsAnswer({ lessons, mastered: [], notYet: [] }), true);
  assert.doesNotMatch(buildReport({ ...base, lessons }), /取消的課|被退回/);
});
