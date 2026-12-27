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

// Filling the form: choices and the score are set, typed text is kept.
const form = { HomeworkStatus: 'completed', Performance: 'good', QuizScore: '70', Progress: '已打的字', Comment: '' };
applyDictation(form, { HomeworkStatus: 'partial', QuizScore: '85', Progress: '講的字', Comment: '很認真' });
assert.deepEqual(form, { HomeworkStatus: 'partial', Performance: 'good', QuizScore: '85', Progress: '已打的字\n講的字', Comment: '很認真' });

console.log('evaluationDictation: ok');
