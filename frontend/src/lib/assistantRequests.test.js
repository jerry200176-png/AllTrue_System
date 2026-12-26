import { describe, expect, it } from 'vitest';
import { parseSlotSearch, parseTeacherChange, requestShape, suggestSlots } from './assistantRequests.js';
import { readAssistantSentence } from './directorAssistant.js';

// Synthetic people. Today is Thursday 2026-12-24.
const today = '2026-12-24';
const lesson = (id, studentId, studentName, date, startTime, endTime, subjectName, teacherId, extra = {}) => ({ id, studentClassId: id * 10, studentId, studentName, date, startTime, endTime, subjectName, teacherId, status: 'scheduled', ...extra });
const sessions = [
  lesson(1, 1, '王小明', '2026-12-30', '16:00', '18:00', 'Math', 11),
  lesson(2, 1, '王小明', '2027-01-06', '16:00', '18:00', 'Math', 11, { studentClassId: 10 }),
  lesson(3, 2, '李華', '2026-12-25', '18:00', '19:30', 'English', 12),
  lesson(4, 2, '李華', '2026-12-28', '19:00', '20:30', 'Math', 11),
  lesson(5, 3, '張大同', '2026-12-28', '18:00', '20:00', 'Physics', 12),
  lesson(6, 4, '張小美', '2026-12-29', '18:00', '20:00', 'Physics', 12),
  lesson(null, 5, '趙一', '2026-12-29', '18:00', '20:00', 'Math', 12, { status: 'projected' }),
];
const teachers = [{ id: 11, name: '陳大文' }, { id: 12, name: '林美玉' }, { id: 13, name: '林志明' }, { id: 14, name: '黃老師' }];
const ctx = { sessions, teachers, today };
const change = (text) => parseTeacherChange(text, ctx);
const search = (text, now) => parseSlotSearch(text, ctx, now);

describe('換老師 (#6468)', () => {
  it.each([
    ['幫王同學下週三的課換老師', 1, null], ['王小明 下週三 換老師', 1, null], ['王小明12/30換老師', 1, null],
    ['下週三王小明換黃老師', 1, 14], ['王小明下週三的數學課換成黃老師', 1, 14], ['小明同學下禮拜三換老師', 1, null],
    ['請幫我把王小明下週三的課換老師', 1, null], ['王小明 下週三 找人代課', 1, null],
    ['黃老師代王小明下週三的課', 1, 14], ['李華 明天 改成林志明', 3, 13], ['李華明天要換老師嗎？', 3, null],
    ['李同學數學課換成黃老師', 4, 14], ['李華 英文 換人', 3, null], ['李華 下週一 19:00 換黃老師', 4, 14],
    ['李華下週一晚上請黃老師代課', 4, 14], ['張大同換老師', 5, null], ['週五李華換別的老師', 3, null],
  ])('finds the one lesson: %s', (text, id, teacherId) => {
    expect(readAssistantSentence(text).kind).toBe('teacher');
    const result = change(text);
    expect([result.message, result.lesson?.id, result.newTeacherId]).toEqual([undefined, id, teacherId]);
  });

  it.each([
    ['張同學換老師', '是哪一位', ['張大同', '張小美']],
    ['王小明換老師', '要換哪一堂', ['王小明 12/30（週三）16:00 數學', '王小明 1/6（週三）16:00 數學']],
    ['數學課換成黃老師', '數學要換哪一堂', ['李華 12/28（週一）19:00 數學', '王小明 12/30（週三）16:00 數學', '王小明 1/6（週三）16:00 數學']],
    ['王小明 下週三 換林老師', '是哪一位老師', ['林美玉', '林志明']],
    ['王小明 下週三 換吳老師', '找不到「吳老師」', ['看誰有空']],
    ['王小明 下週三 換陳老師', '本來就是陳大文上課', ['換別的老師']],
    ['王小明 下週五 換老師', '找不到課', ['王小明 12/30（週三）16:00 數學', '王小明 1/6（週三）16:00 數學']],
    ['王小明 週三 換老師', '已經過了', ['下週三']],
    ['王曉明 下週三 換老師', '找不到「王曉明」', ['王小明']],
    ['王小明 每週三 都換老師', '只換一堂', ['打開課程管理', '只換一堂']],
    ['李華 下週一 7點 換老師', '上午還是下午', ['上午7點', '下午7點']],
  ])('asks instead of guessing: %s', (text, words, names) => {
    const result = change(text);
    expect(result.message).toContain(words);
    expect(result.choices.map(({ name }) => name)).toEqual(names);
    for (const { sentence } of result.choices.filter((choice) => choice.sentence)) expect(readAssistantSentence(sentence).kind).toBe('teacher');
  });

  it('reaches one lesson by tapping only', () => {
    let result = change('換老師');
    for (let taps = 0; !result.ok && taps < 3; taps += 1) result = change(result.choices[0].sentence);
    expect(result.lesson.id).toBe(3);
  });

  // Two parts are open: tapping the first never settles the second.
  it.each([
    ['張同學 下週 換林老師', ['張大同', '張小美'], 5], ['張大同 張小美 下週 換成林美玉 林志明老師', ['張大同', '張小美'], 5],
    ['張大銅 下週 換林老師', ['張大同', '張小美'], 5],
  ])('still asks which teacher after the student is tapped: %s', (text, students, id) => {
    const who = change(text);
    expect(who.choices.map(({ name }) => name)).toEqual(students);
    for (const { sentence } of who.choices) {
      const which = change(sentence);
      expect([which.ok, which.message, which.choices.map(({ name }) => name)]).toEqual([false, '是哪一位老師？', ['林美玉', '林志明']]);
    }
    expect(change(change(who.choices[0].sentence).choices[1].sentence)).toMatchObject({ ok: true, lesson: { id }, newTeacherId: 13 });
  });

  it('keeps a teacher nobody knows as a question too', () => {
    expect(change(change('張同學 下週 換吳老師').choices[0].sentence).message).toContain('找不到「吳老師」');
  });

  it('never picks one of two teachers with the same name, nor one of two students for the course page', () => {
    const twins = { ...ctx, teachers: [...teachers, { id: 15, name: '陳大文' }] };
    const result = parseTeacherChange('李華 明天 換陳大文老師', twins);
    expect([result.ok, result.choices.map(({ name }) => name)]).toEqual([false, ['看誰有空']]);
    expect(parseTeacherChange(result.choices[0].sentence, twins)).toMatchObject({ ok: true, newTeacherId: null });
    expect(change('張同學 以後都換老師').choices).toEqual([{ name: '打開課程管理', open: { target: 'course-mgmt', studentId: undefined, studentName: '' } }]);
    expect(change('張大同 以後都換老師').choices[0].open.studentId).toBe(3);
  });

  it.each(['王小明 下週三 不要換老師', '王小明 下週三 沒有要換老師', '王小明 下週三 請假 換老師', '趙一 換老師'])('never opens a lesson for: %s', (text) => {
    expect(change(text).ok).toBe(false);
  });
});

describe('找時段 (#6468)', () => {
  it.each([
    ['找下週能排的時段', '', '2026-12-28', 7, '16:00', '21:30'], ['下週什麼時候有空', '', '2026-12-28', 7, '16:00', '21:30'],
    ['王同學下週三晚上有沒有空', '王小明', '2026-12-30', 1, '18:00', '21:30'], ['王小明 下週三 有空嗎', '王小明', '2026-12-30', 1, '16:00', '21:30'],
    ['明天誰有空', '', '2026-12-25', 1, '16:00', '21:30'], ['陳老師下週二的空檔', '', '2026-12-29', 1, '16:00', '21:30'],
    ['幫我看12/29下午可以排課嗎', '', '2026-12-29', 1, '12:00', '18:00'], ['下週六 能排嗎', '', '2027-01-02', 1, '09:00', '21:30'],
    ['下週末找時段', '', '2027-01-02', 2, '09:00', '21:30'], ['王小明 下週三 18:00到20:00 有空嗎', '王小明', '2026-12-30', 1, '18:00', '20:00'],
    ['下週一 晚上7點以後 空檔', '', '2026-12-28', 1, '19:00', '21:30'], ['李華 英文 下週二 18:00 有沒有空', '李華', '2026-12-29', 1, '18:00', '19:30'],
    ['下週三或週四有時段嗎', '', '2026-12-30', 2, '16:00', '21:30'], ['這週 空堂', '', '2026-12-24', 4, '16:00', '21:30'],
  ])('knows where to look: %s', (text, name, date, count, from, to) => {
    expect(readAssistantSentence(text).kind).toBe('slots');
    const result = search(text);
    expect([result.message, result.name, result.days?.length]).toEqual([undefined, name, count]);
    expect(result.days[0]).toEqual({ date, from, to });
  });

  it.each([
    ['王小明有沒有空', '哪一天', ['今天', '明天', '這週', '下週']], ['找時段', '哪一天', ['今天', '明天', '這週', '下週']],
    ['張同學下週有空嗎', '是哪一位', ['張大同', '張小美']], ['李華下週找時段', '哪一門課', ['英文 12/25（週五）18:00', '數學 12/28（週一）19:00']],
    ['昨天有空嗎', '已經過了', ['今天', '明天', '下週']], ['王小明下週三沒有空', '看不懂「沒」', []],
  ])('asks instead of guessing: %s', (text, words, names) => {
    const result = search(text);
    expect(result.message).toContain(words);
    expect(result.choices.map(({ name }) => name)).toEqual(names);
  });

  it('asks student, teacher and part of the day one by one, never the first of each', () => {
    const who = search('張同學 下週一 下午或晚上 林老師 找時段');
    expect(who.choices.map(({ name }) => name)).toEqual(['張大同', '張小美']);
    const which = search(who.choices[0].sentence);
    expect(which.choices.map(({ name }) => name)).toEqual(['林美玉', '林志明']);
    const part = search(which.choices[1].sentence);
    expect([part.message, part.choices.map(({ name }) => name)]).toEqual(['是哪個時段？', ['下午', '晚上']]);
    expect(search(part.choices[1].sentence)).toMatchObject({ ok: true, name: '張大同', teachers: [{ id: 13 }], days: [{ date: '2026-12-28', from: '18:00', to: '21:30' }] });
    expect(search('下週三 16:00 18:00 20:00 找時段').choices.map(({ name }) => name)).toEqual(['16:00', '18:00', '20:00']);
  });

  it('asks which contract when two are for the same subject, and keeps to the one tapped', () => {
    const second = lesson(8, 1, '王小明', '2026-12-31', '16:00', '17:00', 'Math', 12);
    for (const rows of [[...sessions, second], [second, ...sessions]]) {
      const two = { ...ctx, sessions: rows };
      const { ok, choices } = parseSlotSearch('王小明 下週 找時段', two);
      expect([ok, choices.map(({ courseId }) => courseId).sort()]).toEqual([false, [10, 80]]);
      expect(parseSlotSearch(choices[0].sentence, { ...two, courseId: 80 })).toMatchObject({ ok: true, minutes: 60, lesson: { id: 8 } });
    }
  });

  it('asks also when the lessons of the other contract are over this week', () => {
    const over = lesson(8, 1, '王小明', '2026-12-22', '16:00', '17:00', 'Math', 12);
    const { ok, choices } = parseSlotSearch('王小明 數學 下週 找時段', { ...ctx, sessions: [over, ...sessions] });
    expect([ok, choices.map(({ courseId }) => courseId)]).toEqual([false, [10, 80]]);
  });

  it('checks the whole lesson when the typed time is shorter', () => {
    const plan = search('王小明 下週二 18:00到19:00 找時段');
    expect(plan).toMatchObject({ minutes: 120, days: [{ from: '18:00', to: '20:00' }] });
    const busy = { '2026-12-29': { 11: [{ start_time: '19:00', end_time: '20:00', campus_id: 3, class_type: 'one_on_one', remaining_capacity: 0 }] } };
    expect(suggestSlots(plan, teachers, busy, 3)).toEqual([]);
  });

  it('offers only free time, the usual teacher first, and never over the student\'s own lesson', () => {
    const plan = search('王小明 下週三 找時段');
    const busy = { '2026-12-30': { 11: [{ start_time: '18:00', end_time: '19:00', campus_id: 3, class_type: 'one_on_one', remaining_capacity: 0 }], 12: [] } }; // 13 was not read
    expect(suggestSlots(plan, teachers, busy, 3).map(({ start, end, teacher }) => [start, end, teacher.id])).toEqual([['19:00', '21:00', 11], ['18:00', '20:00', 12]]);
    expect(search('今天 找時段', '18:10').days).toEqual([{ date: today, from: '18:30', to: '21:30' }]);
  });
});

it.each([
  ['王同學下週三晚上有沒有空', [true, 'week', true, false, false]], ['找下週能排的時段', [false, 'week', false, false, false]],
  ['週五 數學課換成黃老師', [false, 'weekday', false, true, true]], ['明天 18:00 改成林志明', [false, 'near', true, true, false]],
  ['12/29 找時段', [false, 'date', false, false, false]], ['找時段', [false, 'none', false, false, false]],
])('keeps only closed values about: %s', (text, values) => {
  const shape = requestShape(text, ctx);
  expect([shape.has_student, shape.date_kind, shape.has_time, shape.has_teacher, shape.has_subject]).toEqual(values);
  expect(Object.keys(shape)).toHaveLength(5);
});
