import assert from 'node:assert/strict';
import { applyDictation, splitDictation } from './evaluationDictation.js';

// One paragraph with punctuation, as a phone's dictation writes it.
assert.deepEqual(
  splitDictation('上次作業已完成，週考 85 分，授課進度 多項式乘法，卡在 分配律常漏負號，補強 多做三題，下次驗收 分配律，本次作業 講義第 3 頁，下次週考範圍 第一章，上課狀況良好，評語 很認真。'),
  {
    fields: {
      HomeworkStatus: 'completed', QuizScore: '85', Progress: '多項式乘法', StuckPoints: '分配律常漏負號',
      Remedy: '多做三題', NextCheck: '分配律', NextHomework: '講義第 3 頁', NextWeekTestScope: '第一章',
      Performance: 'good', Comment: '很認真',
    },
    unmatched: '',
  },
);

// Full labels split even with no punctuation at all.
assert.deepEqual(
  splitDictation('授課進度一元二次方程式卡在哪裡配方法上課狀況普通').fields,
  { Progress: '一元二次方程式', StuckPoints: '配方法', Performance: 'average' },
);

// A short everyday word inside a sentence is not a new field.
assert.deepEqual(
  splitDictation('學習進度與家長溝通 孩子學習進度不錯，上課表現也穩定'),
  { fields: { Comment: '孩子學習進度不錯' }, unmatched: '上課狀況：也穩定' }, // 「穩定」 is not one of the three choices
);
assert.deepEqual(splitDictation('評語 這週進度有跟上').fields, { Comment: '這週進度有跟上' });

// The negative word wins over the plain word it contains.
assert.equal(splitDictation('上次作業未完成').fields.HomeworkStatus, 'incomplete');
assert.equal(splitDictation('上次作業部分完成').fields.HomeworkStatus, 'partial');
assert.equal(splitDictation('上次作業沒帶').fields.HomeworkStatus, 'missing');
assert.equal(splitDictation('上課狀況不好').fields.Performance, 'bad');
assert.equal(splitDictation('上課狀況 不專心').fields.Performance, 'bad');

// Nothing is guessed: no label, an unknown choice, or a score that does not fit -> handed back.
assert.deepEqual(splitDictation('今天他有點累'), { fields: {}, unmatched: '今天他有點累' });
assert.deepEqual(splitDictation('他有點累，上次作業 交了'), { fields: {}, unmatched: '他有點累；上次作業：交了' });
assert.deepEqual(splitDictation('週考 ' + '九'.repeat(40)), { fields: {}, unmatched: '九'.repeat(40) });
assert.deepEqual(splitDictation(''), { fields: {}, unmatched: '' });
assert.deepEqual(splitDictation(null), { fields: {}, unmatched: '' });

// Words kept as said.
assert.equal(splitDictation('週考 缺考').fields.QuizScore, '缺考');
assert.equal(splitDictation('授課進度 第一節。授課進度 第二節').fields.Progress, '第一節\n第二節');

// Casual speech, no labels (#6726). All content is made up.
const casual = [
  ['今天教了多項式乘法，他分配律不太會，回家寫講義第3頁。',
    { Progress: '多項式乘法', StuckPoints: '分配律不太會', NextHomework: '講義第3頁' }, ''],
  ['作業有寫完，小考考了85分，上課很專心', { HomeworkStatus: 'completed', QuizScore: '85', Performance: 'good' }, ''],
  ['功課有帶但是只寫一半，上課很專心', { HomeworkStatus: 'partial', Performance: 'good' }, ''],
  ['功課只寫一半；今天上課不專心', { HomeworkStatus: 'partial', Performance: 'bad' }, ''],
  ['作業沒寫\n常常分心', { HomeworkStatus: 'incomplete', Performance: 'bad' }, ''],
  ['作業沒帶，普通', { HomeworkStatus: 'missing', Performance: 'average' }, ''],
  ['今天上了加法、減法，卡在進位，再講一次直式', { Progress: '加法、減法', StuckPoints: '進位', Remedy: '再講一次直式' }, ''],
  ['今天講到圓周角、很專心、多練三題', { Progress: '圓周角', Performance: 'good', Remedy: '多練三題' }, ''],
  ['加法、減法不熟，補強進位', { StuckPoints: '加法、減法不熟', Remedy: '進位' }, ''],
  ['作業是習作第八頁，下週考第二章，下次檢查九九乘法',
    { NextHomework: '習作第八頁', NextWeekTestScope: '第二章', NextCheck: '九九乘法' }, ''],
  ['搞不懂過去式，下次要驗收單字，下次考第一課', { StuckPoints: '搞不懂過去式', NextCheck: '單字', NextWeekTestScope: '第一課' }, ''],
  ['今天教了吉他和弦，其他和弦不熟', { Progress: '吉他和弦', StuckPoints: '其他和弦不熟' }, ''],
  // An unrecognised clause goes back to the teacher, not into the field before it.
  ['卡在分配律，今天有點累，考了九十分，心情不錯', { StuckPoints: '分配律', QuizScore: '九十' }, '今天有點累；心情不錯'],
  // Labels and casual phrases in one paragraph; a label wins over a phrase inside it.
  ['週考 85 分，分配律不熟，上課狀況良好', { QuizScore: '85', StuckPoints: '分配律不熟', Performance: 'good' }, ''],
  ['補強：分配律不熟', { Remedy: '分配律不熟' }, ''],
  ['評語 上課很專心，回家寫字很漂亮', { Comment: '上課很專心，回家寫字很漂亮' }, ''],
  ['回家作業沒寫完，上次作業沒寫完', { HomeworkStatus: 'partial' }, ''],
  // The first answer stays; a second, different one is for the teacher to settle.
  ['上課很專心，上課分心', { Performance: 'good' }, '上課分心'],
];
for (const [said, fields, unmatched] of casual) {
  assert.deepEqual(splitDictation(said), { fields, unmatched }, said);
}

// Ambiguous: nothing is filled in.
for (const said of [
  '今天上課有點吵', '沒有分心', '不太專心', '他不太會', '不太會分心', '沒帶', '作業有帶', '段考考了85分', '上次考了60分',
  '下次考試會進步', '下次考90分', '下次考慮換班', '下次考試加油', '下次檢查一下', '都不熟', '今天他還是不太會', '之前分配律不熟', '分配律沒有不熟', '教了三次還是不懂', '回家寫得很亂',
  '今天教了多項式但是分配律不太會', '今天教了多項式乘法他分配律不太會回家寫講義第3頁',
]) {
  assert.deepEqual(splitDictation(said), { fields: {}, unmatched: said }, said);
}
assert.deepEqual(splitDictation(`考了${'9'.repeat(40)}分`), { fields: {}, unmatched: `考了${'9'.repeat(40)}分` });

// Filling the form: choices and the score are set, typed text is kept.
const form = { HomeworkStatus: 'completed', Performance: 'good', QuizScore: '70', Progress: '已打的字', Comment: '' };
applyDictation(form, { HomeworkStatus: 'partial', QuizScore: '85', Progress: '講的字', Comment: '很認真' });
assert.deepEqual(form, { HomeworkStatus: 'partial', Performance: 'good', QuizScore: '85', Progress: '已打的字\n講的字', Comment: '很認真' });

console.log('evaluationDictation: ok');
