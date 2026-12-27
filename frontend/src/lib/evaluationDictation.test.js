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

// Casual speech, no labels (#6726). All content is made up.
const casual = [
  ['今天教了多項式乘法，他分配律不太會，回家寫講義第3頁。',
    { Progress: '多項式乘法', StuckPoints: '他分配律不太會', NextHomework: '講義第3頁' }, ''],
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
  // A whole-clause answer keeps the teacher's own words: 他／我／學生 may be part of the subject.
  ...['我國歷史不太熟', '他動詞不熟', '他律道德不熟', '學生自治不熟'].map(said => [said, { StuckPoints: said }, '']),
  ['然後他需要多練習分數', { Remedy: '他需要多練習分數' }, ''],
  ['今天教了加法下次考第二章，還沒確定', { Progress: '加法' }, '下次考第二章，還沒確定'],
  ['下次考第二章，還沒確定，', {}, '下次考第二章，還沒確定'], // EvaluationDictation.vue adds the comma
  ['下次考第二章，範圍還沒確定，很專心', { Performance: 'good' }, '下次考第二章，範圍還沒確定'],
  ['下次考第二章，座位還沒確定', { NextWeekTestScope: '第二章' }, '座位還沒確定'],
  // An unrecognised clause goes back to the teacher, not into the field before it.
  ['卡在分配律，今天有點累，考了九十分，心情不錯', { StuckPoints: '分配律', QuizScore: '九十' }, '今天有點累；心情不錯'],
  // Labels and casual phrases in one paragraph; a label wins over a phrase inside it.
  ['週考 85 分，分配律不熟，上課狀況良好', { QuizScore: '85', StuckPoints: '分配律不熟', Performance: 'good' }, ''],
  ['補強：分配律不熟', { Remedy: '分配律不熟' }, ''],
  ['評語 上課很專心，回家寫字很漂亮', { Comment: '上課很專心，回家寫字很漂亮' }, ''],
  ['回家作業沒寫完，上次作業沒寫完', { HomeworkStatus: 'partial' }, ''],
  // The first answer stays; a second, different one is for the teacher to settle.
  ['上課很專心，上課分心', { Performance: 'good' }, '上課分心'],
  ['考了85分，週考成績90分', { QuizScore: '85' }, '週考成績90分'],
  ['上課很專心，上課狀況不良', { Performance: 'good' }, '上課狀況不良'],
  // A list before another phrase keeps all its items.
  ['今天教了加法、減法、很專心', { Progress: '加法、減法', Performance: 'good' }, ''],
  // A pause after 「不太」: both halves stay, and what came before is still read.
  ['今天教了加法，不太，專心', { Progress: '加法' }, '不太，專心'],
  ['今天教了加法、不太、專心', { Progress: '加法' }, '不太、專心'],
  ['分配律不熟，很專心', { StuckPoints: '分配律不熟', Performance: 'good' }, ''],
  ['下次考是非題', { NextWeekTestScope: '是非題' }, ''],
  ['上課狀況很專心，他今天有點累，多練三題', { Performance: 'good', Remedy: '多練三題' }, '他今天有點累'],
  // No pause before the exam: split there when both halves are clear on their own.
  ['今天教了加法下星期考第二章', { Progress: '加法', NextWeekTestScope: '第二章' }, ''],
  ['回家寫第三頁下禮拜考第二章', { NextHomework: '第三頁', NextWeekTestScope: '第二章' }, ''],
  ['今天教了加法、減法 下週要考第二章、第三章，很專心', { Progress: '加法、減法', NextWeekTestScope: '第二章、第三章', Performance: 'good' }, ''],
  ['作業有寫完下次考第二章', { HomeworkStatus: 'completed', NextWeekTestScope: '第二章' }, ''],
  ['評語 教了加法下星期考第二章', { Comment: '教了加法下星期考第二章' }, ''],
  ['今天教了加法下星期考試範圍第二章', { NextWeekTestScope: '第二章' }, '今天教了加法下星期'],
];
for (const [said, fields, unmatched] of casual) {
  assert.deepEqual(splitDictation(said), { fields, unmatched }, said);
}

// Question words inside an ordinary labelled statement are content, not a question.
for (const [said, field, value] of [
  ['授課進度 複習前幾課的單字', 'Progress', '複習前幾課的單字'],
  ['卡在哪裡 不知道什麼時候要變號', 'StuckPoints', '不知道什麼時候要變號'],
  ['補強 多做幾題', 'Remedy', '多做幾題'],
  ['本次作業範圍 講義最後幾題', 'NextHomework', '講義最後幾題'],
  ['下次要驗收 看看有沒有背熟單字', 'NextCheck', '看看有沒有背熟單字'],
]) {
  assert.deepEqual(splitDictation(said), { fields: { [field]: value }, unmatched: '' }, said);
}

// Ambiguous: nothing is filled in.
for (const said of [
  '下次考第二章，還沒確定', '還沒確定，下次考第二章',
  '下次考第二章。還沒確定', '下次考第二章，取消了', '暫定，下次考第二章', '下次考第二章，老師還沒公布',
  '還沒確定，下次週考範圍第二章', '還沒確定，下次考試範圍：第二章',
  '今天上課有點吵', '沒有分心', '不太專心', '他不太會', '不太會分心', '沒帶', '作業有帶', '段考考了85分', '上次考了60分',
  '下次考試會進步', '下次考90分', '下次考慮換班', '下次考試加油', '下次考試是取消了', '下次考試是延期了', '作業是非題第三題', '下次檢查一下', '都不熟', '今天他還是不太會', '之前分配律不熟', '分配律沒有不熟', '教了三次還是不懂', '回家寫得很亂',
  // No pause, and not clear where to split.
  '今天教了加法下星期三考第二章', '今天教了加法下下星期考第二章', '今天教了加法準備下星期考第二章', '今天教了加法不是下星期考第二章',
  '今天教了加法下星期考的範圍', '今天教了一些下星期考第二章的題目', '今天教了加法明天考第一章下星期考第二章', '今天教了加法下星期考',
  '今天教了加法下星期考第二章分配律不太會', '今天教了加法回家寫第三頁下星期考第二章', '下星期考第二章下禮拜考第三章', '回家寫第三頁今天教到加法',
  '今天教了多項式但是分配律不太會', '今天教了多項式乘法他分配律不太會回家寫講義第3頁',
  // Questions said without a question mark stay with the teacher.
  '下次考什麼', '下次考甚麼', '下次考試是否第二章', '下次考第幾章', '下次考幾章', '下次考第二章嗎', '下次考第二章呢',
  '今天教了加法下次考什麼', '下次週考範圍 什麼',
]) {
  assert.deepEqual(splitDictation(said), { fields: {}, unmatched: said }, said);
}
for (const not of ['不太', '不怎麼', '沒有很', '不是很', '不', '沒', '沒那麼']) {
  for (const said of [`${not}，專心`, `他${not}， 專心`, `上課${not}。很專心`]) {
    assert.deepEqual(splitDictation(said), { fields: {}, unmatched: said }, said);
  }
}
// The same length limit as under a label.
assert.deepEqual(splitDictation(`卡在${'字'.repeat(1999)}`, { StuckPoints: '已打' }), { fields: {}, unmatched: `卡在${'字'.repeat(1999)}` });
assert.deepEqual(splitDictation('回家寫第三頁，多練三題', { NextHomework: '字'.repeat(2000) }), { fields: { Remedy: '多練三題' }, unmatched: '回家寫第三頁' });
assert.deepEqual(splitDictation(`考了${'9'.repeat(40)}分`), { fields: {}, unmatched: `考了${'9'.repeat(40)}分` });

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

const commentForm = { Comment: '老師既有評語', HomeworkStatus: '' };
const note = '請不要把上次作業寫成已完成';
const negativeComment = splitDictation(`評語：${note}。`, commentForm);
assert.deepEqual(negativeComment, { fields: { Comment: note }, unmatched: '' });
assert.deepEqual(splitDictation('評語：請不要把， 上次作業寫成已完成。').fields, {
  Comment: '請不要把， 上次作業寫成已完成',
});
applyDictation(commentForm, negativeComment.fields);
assert.deepEqual(commentForm, { Comment: `老師既有評語\n${note}`, HomeworkStatus: '' });
assert.deepEqual(
  splitDictation('評語：下週要確認作業範圍。下次再處理。'),
  { fields: { Comment: '下週要確認作業範圍。下次再處理' }, unmatched: '' },
);
assert.deepEqual(
  splitDictation('評語：今天穩定。評語：今天穩定。週考範圍：第二章。').fields,
  { Comment: '今天穩定\n今天穩定', NextWeekTestScope: '第二章' },
);
for (const said of [
  '今天教了加法不是下星期考試範圍第二章',
  '今天教了加法下回不考第二章',
  '今天教了加法下星期不考第二章',
  '不是．考試範圍第二章',
  '考試範圍不是第二章',
  '下星期考第二章不是第三章',
  '今天教了加法下星期考第二章不是第三章',
  '沒有提到考試範圍第二章',
  '下星期考試範圍可能是第二章',
  '下星期考試範圍還沒決定',
  '今天教了加法下星期考第二章？',
  '考試範圍第二章？',
]) {
  const { fields, unmatched } = splitDictation(said);
  assert.deepEqual(fields, {}, said);
  assert.equal(unmatched.replaceAll('；', ''), said);
}
for (const said of ['今天教了加法下回考第二章', '今天教了加法．下星期考第二章。']) {
  assert.deepEqual(splitDictation(said), { fields: { Progress: '加法', NextWeekTestScope: '第二章' }, unmatched: '' }, said);
}
assert.deepEqual(splitDictation('授課進度：；下次週考範圍：　'), { fields: {}, unmatched: '' });
for (const [label, body] of [
  ['評語', '請問家長是否方便陪讀'], ['評語', '孩子做了幾題就累了'],
  ['備註', '回家練習時有沒有遇到問題？'], ['給家長的話', '您覺得哪裡需要加強？'],
]) {
  assert.deepEqual(splitDictation(label + '：' + body), { fields: { Comment: body }, unmatched: '' });
}
for (const pending of [
  '還沒確定', '沒有確定', '還沒有確認', '還沒決定', '沒定案', '尚未確定', '尚未公布', '未確認', '待確認', '還在討論',
]) {
  for (const phrase of ['下次考試', '下次考第二章', '下次考第二章、第三章都', '下次週考範圍：第二章', '下次考試範圍：第二章']) {
    const input = phrase + pending;
    assert.deepEqual(splitDictation(input), { fields: {}, unmatched: input }, input);
  }
}
assert.deepEqual(splitDictation('今天教了加法，下次考試還沒確定'), {
  fields: { Progress: '加法' }, unmatched: '下次考試還沒確定',
});
for (const label of ['下次考試範圍', '下週考試範圍', '下周考試範圍']) {
  assert.deepEqual(splitDictation(label + '：第二章'), { fields: { NextWeekTestScope: '第二章' }, unmatched: '' });
}
assert.equal(splitDictation('下次考英文不定詞').fields.NextWeekTestScope, '英文不定詞');
assert.equal(splitDictation('評語：時間還沒確定').fields.Comment, '時間還沒確定');
for (const question of [
  '下次考第二章、第三章都還沒決定',
  '下次考第二章、第三章都不考',
  '週考範圍：第二章、第三章都不考',
  '下次考試範圍：第二章、第三章都還沒決定',
  '今天教了什麼？', '今天教了什麼',
  '回家寫哪一頁？', '回家寫哪一頁',
  '下次檢查第二章嗎？', '下次檢查第二章嗎',
  '授課進度：今天教了什麼？',
  '本次作業範圍：要寫第幾頁',
  '下次驗收：是否檢查第二章',
  '授課進度 加法，回家寫哪一頁？',
]) {
  assert.deepEqual(splitDictation(question), { fields: {}, unmatched: question }, question);
}
assert.deepEqual(splitDictation('今天教了幾何、哪吒的故事。').fields, { Progress: '幾何、哪吒的故事' });
for (const [said, fields] of [
  ['教了幾題應用題', { Progress: '幾題應用題' }],
  ['卡在為什麼要通分', { StuckPoints: '為什麼要通分' }],
  ['卡在哪裡：為什麼要通分', { StuckPoints: '為什麼要通分' }],
  ['今天教了為什麼要通分', { Progress: '為什麼要通分' }],
  ['回家寫幾何', { NextHomework: '幾何' }],
]) {
  assert.deepEqual(splitDictation(said), { fields, unmatched: '' }, said);
}
for (const asked of [
  '回家寫幾題', '回家寫幾題應用題', '下次考幾章', '今天教了什麼',
  '教了幾題應用題嗎', '教了幾題應用題？', '教了幾題啊',
  '卡在為什麼要通分嗎', '今天教了為什麼要通分？',
]) {
  assert.deepEqual(splitDictation(asked), { fields: {}, unmatched: asked }, asked);
}
for (const asked of [
  '下次考試要考哪些章節',
  '下次考第幾單元呢',
  '下次考哪一課',
  '下次考哪三章',
  '下次考第二章嗎還是第三章',
  '下次考第二章還是第三章',
  '請問下次週考範圍第二章',
  '下次考試範圍是否第二章',
  '下次考第二章、第三章嗎',
  '想確認下次考試範圍是否第二章',
  '請問下次考試範圍第二章嗎',
  '下次週考範圍：哪幾頁',
  '下次週考範圍第二章、第三章嗎',
  '今天教了加法下次考試是否第二章',
]) {
  assert.deepEqual(splitDictation(asked), { fields: {}, unmatched: asked }, asked);
}
assert.deepEqual(splitDictation('今天教了加法，下次考試是否第二章'), {
  fields: { Progress: '加法' }, unmatched: '下次考試是否第二章',
});
for (const [said, scope] of [
  ['下次考是非題', '是非題'], ['下次考幾何', '幾何'], ['下次考哪吒的故事', '哪吒的故事'],
]) {
  assert.equal(splitDictation(said).fields.NextWeekTestScope, scope, said);
}
assert.deepEqual(splitDictation('今天教了加法！下星期考第二章？'), {
  fields: { Progress: '加法' }, unmatched: '下星期考第二章？',
});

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



for (const phrase of ['不要，上次作業寫成已完成', '請勿 將 上次作業填成已完成', '請不要把週考成績填成85', '不是上次作業已完成']) {
  assert.deepEqual(splitDictation(phrase), { fields: {}, unmatched: phrase });
  assert.deepEqual(splitDictation('評語：' + phrase).fields, { Comment: phrase });
}
assert.deepEqual(splitDictation('評語：很細心 上次作業：完成').fields, { Comment: '很細心', HomeworkStatus: 'completed' });

console.log('evaluationDictation: ok');
