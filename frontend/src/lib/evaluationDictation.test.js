import assert from 'node:assert/strict';
import { applyDictation, dictationOverwrites, splitDictation } from './evaluationDictation.js';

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

// A negated or softened good word is never taken as good (or as done); it goes back to the teacher.
for (const said of [
  '不太專心', '不怎麼專心', '沒有很專心', '不是很專心', '不是很好', '沒有很好', '不太認真', '不認真', '不夠認真', '沒那麼專心',
  '沒有像以前那麼專心', '很難專心', '專心度不夠', '不太，專心', '不是很 專心', '今天不太專心，作業很認真',
]) {
  assert.deepEqual(splitDictation(`上課狀況${said}`), { fields: {}, unmatched: `上課狀況：${said}` }, said);
}
for (const said of ['還沒全部寫完', '不是都有寫', '沒有全部完成']) {
  assert.equal(splitDictation(`上次作業${said}`).fields.HomeworkStatus, undefined, said);
}
assert.equal(splitDictation('上課狀況不太專心，還好').fields.Performance, 'average');
for (const said of ['很專心', '不錯', '表現不錯很認真', '有點吵，不過很認真', '題目不太會但很專心', '非常專心', '特別認真']) {
  assert.equal(splitDictation(`上課狀況${said}`).fields.Performance, 'good', said);
}

// Nothing is guessed: no label, an unknown choice, or a score that does not fit -> handed back.
assert.deepEqual(splitDictation('今天他有點累'), { fields: {}, unmatched: '今天他有點累' });
assert.deepEqual(splitDictation('他有點累，上次作業 交了'), { fields: {}, unmatched: '他有點累；上次作業：交了' });
assert.deepEqual(splitDictation('週考 ' + '九'.repeat(40)), { fields: {}, unmatched: '九'.repeat(40) });
assert.deepEqual(splitDictation(''), { fields: {}, unmatched: '' });
assert.deepEqual(splitDictation(null), { fields: {}, unmatched: '' });

// Words kept as said.
assert.equal(splitDictation('週考 缺考').fields.QuizScore, '缺考');
assert.equal(splitDictation('授課進度 第一節。授課進度 第二節').fields.Progress, '第一節\n第二節');

// What a choice did not use goes back to the teacher; words that only stress it do not.
assert.deepEqual(
  splitDictation('上次作業已完成，今天精神不佳，授課進度多項式'),
  { fields: { HomeworkStatus: 'completed', Progress: '多項式' }, unmatched: '今天精神不佳' },
);
for (const [said, field, choice, left] of [
  ['上次作業沒帶因為停電', 'HomeworkStatus', 'missing', '沒帶因為停電'],
  ['上課狀況有點吵，不過很認真', 'Performance', 'good', '有點吵，不過很認真'],
  ['上課狀況不太專心，還好', 'Performance', 'average', '不太專心'],
  ['上次作業都已經寫完了', 'HomeworkStatus', 'completed', ''],
  ['上課狀況今天表現非常好，很專心', 'Performance', 'good', '今天表現非常好'],
]) {
  assert.deepEqual(splitDictation(said), { fields: { [field]: choice }, unmatched: left }, said);
}
// Two different choices, or a negated one: nothing is picked.
for (const said of ['上課狀況：很好，今天精神不佳', '上課狀況：沒有不專心', '上課狀況：不是普通', '上次作業：還沒全部寫完']) {
  assert.deepEqual(splitDictation(said), { fields: {}, unmatched: said }, said);
}

// 是 and 為 are content unless a separator or a score follows.
assert.equal(splitDictation('授課進度是非題練習').fields.Progress, '是非題練習');
assert.equal(splitDictation('授課進度為什麼要通分').fields.Progress, '為什麼要通分');
assert.equal(splitDictation('為什麼遲到，授課進度 分數').unmatched, '為什麼遲到');
assert.equal(splitDictation('授課進度是：多項式').fields.Progress, '多項式');
assert.equal(splitDictation('週考成績是85分').fields.QuizScore, '85');

// 今天上課 and 今天教室 are sentences, not the short cues 今天上 and 今天教.
assert.deepEqual(
  splitDictation('授課進度 多項式，學習進度與家長溝通 今天上課很認真'),
  { fields: { Progress: '多項式', Comment: '今天上課很認真' }, unmatched: '' },
);
assert.deepEqual(splitDictation('評語 今天教室很吵').fields, { Comment: '今天教室很吵' });
assert.equal(splitDictation('今天上 多項式').fields.Progress, '多項式');

// The backend refuses more than 2000 characters, counting what is already typed: nothing is cut, all of it stays.
const long = '字'.repeat(2000);
assert.equal(splitDictation(`卡在 ${long}`).fields.StuckPoints, long);
assert.deepEqual(splitDictation(`卡在 ${long}字`), { fields: {}, unmatched: `卡在 ${long}字` });
assert.deepEqual(splitDictation(`卡在 ${long}，補強 多做三題`, { StuckPoints: '已打的字' }), { fields: { Remedy: '多做三題' }, unmatched: `卡在 ${long}` });
assert.deepEqual(splitDictation(`授課進度 ${long}。授課進度 第二節`), { fields: { Progress: long }, unmatched: '授課進度 第二節' });

// Filling the form: choices and the score are set, typed text is kept.
const form = { HomeworkStatus: 'completed', Performance: 'good', QuizScore: '70', Progress: '已打的字', Comment: '' };
applyDictation(form, { HomeworkStatus: 'partial', QuizScore: '85', Progress: '講的字', Comment: '很認真' });
assert.deepEqual(form, { HomeworkStatus: 'partial', Performance: 'good', QuizScore: '85', Progress: '已打的字\n講的字', Comment: '很認真' });

// What needs a confirm: a score or choice that is there and would change. Free text never does.
assert.deepEqual(
  dictationOverwrites({ HomeworkStatus: 'completed', Performance: 'good', QuizScore: '70', Progress: '已打的字' }, { HomeworkStatus: 'completed', Performance: 'bad', QuizScore: '85', Progress: '講的字' }),
  ['Performance', 'QuizScore'],
);
assert.deepEqual(dictationOverwrites({ QuizScore: '' }, { QuizScore: '85' }), []);

console.log('evaluationDictation: ok');
