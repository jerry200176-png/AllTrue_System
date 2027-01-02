import { describe, expect, it } from 'vitest';
import { parseAttendance, parseLeaveRun, parseSlotSearch, parseTeacherChange, parseTeacherLeave, requestShape, suggestSlots } from './assistantRequests.js';
import { readAssistantSentence } from './directorAssistant.js';
import { parseScheduleSentence } from './scheduleSentence.js';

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

  // Codex on f76a753: the move to Friday was dropped and only the teacher changed.
  it.each([
    ['王小明 下週三 改到週五18:00 換林美玉老師', ['王小明 下週三 換成林美玉老師', '王小明 下週三 改 週五 18:00']],
    ['王小明 下週三 換林美玉老師 改週五18:00', ['王小明 下週三 換成林美玉老師', '王小明 下週三 改 週五 18:00']],
    ['王小明 下週三 換老師 時間改成 18:00', ['王小明 下週三 換老師', '王小明 下週三 改 18:00']],
    ['王小明 改到週五 換林志明老師', ['王小明 換成林志明老師']], ['王小明 改週五 換林志明老師', ['王小明 換成林志明老師']],
    ['王小明 下週三 調課 換老師', ['王小明 下週三 換老師']], ['王小明 下週三 換時間也換老師', ['王小明 下週三 換老師']],
    ['張同學 下週三 移到晚上 換林老師', ['張同學 下週三 換成林老師']], ['王小明 下週三 加課 換林志明老師', ['王小明 下週三 換成林志明老師']],
  ])('splits a teacher change that also moves the lesson: %s', (text, sentences) => {
    expect(readAssistantSentence(text).kind).toBe('teacher');
    const result = change(text);
    expect([result.ok, result.message, result.choices.map(({ sentence }) => sentence)]).toEqual([false, '換老師要自己一句，一次只能做一件事。', sentences]);
    if (sentences[1]) expect([readAssistantSentence(sentences[1]).kind, parseScheduleSentence(sentences[1], sessions, today)]).toMatchObject(['lesson', { ok: true, intent: 'reschedule', lesson: { id: 1 } }]);
  });

  it('leaves no word out of the two halves: 「不」, a wrong name, a subject', () => {
    for (const text of ['王小明 下週三 不要改到週五 換林志明老師', '王曉明 下週三 改到週五 換林志明老師']) expect(change(text)).toMatchObject({ ok: false, choices: [] });
    expect(search('王小明 下週三 不要改到週五 有空嗎')).toMatchObject({ ok: false, choices: [] });
    expect(change('王小明 下週三 數學 改到週五 換林志明老師').choices.map(({ sentence }) => sentence)).toEqual(['王小明 下週三 數學 換成林志明老師']);
  });

  it.each(['幫王小明換下週三的老師', '王小明換林志明 下週三', '王小明換下週三16:00的老師，換成林志明'])('a day that only names the lesson is not a move: %s', (text) => {
    expect(change(text)).toMatchObject({ ok: true, lesson: { id: 1 } });
  });

  it.each(['王小明 下週三 下週五 換林志明老師', '王小明 下週三 16:00 19:00 換林志明老師'])('asks when a second day or time is left over: %s', (text) => {
    const result = change(text);
    expect([result.ok, result.choices.map(({ name }) => name)]).toEqual([false, ['王小明 12/30（週三）16:00 數學']]);
    expect(change(result.choices[0].sentence)).toMatchObject({ ok: true, lesson: { id: 1 }, newTeacherId: 13 });
    expect(change('王小明 下週三 16:00到18:00 換林志明老師').ok).toBe(true);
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

  // Review of 2286a5c: 「以後」 and 「都」 were answered before the 「不」 was, with a button that did the opposite.
  it.each([
    '王小明 以後不要換老師', '王小明 下週三 都不要換老師', '王小明 以後都不用換老師', '王小明 每週三 別換老師', '王小明 固定不換老師', '王小明 之後取消換老師',
    '王小明 以後不要換陳老師', '王小明 以後不要讓黃老師代課', '王曉明 以後都換老師',
  ])('offers no change for a long-term sentence with a 「不」 or an unknown word: %s', (text) => {
    expect(readAssistantSentence(text).kind).toBe('teacher');
    const result = change(text);
    expect([result.ok, result.understood, result.choices]).toEqual([false, false, []]);
    expect(result.message).toContain('看不懂');
  });

  it.each(['王小明 以後都換老師', '王小明 以後都要換成黃老師', '王小明 每週都換老師', '王小明 每個星期三 換老師', '王小明 長期換老師', '王小明 固定換黃老師', '王小明 每次都換老師', '王小明 以後換別的老師'])('still leads a long-term change to the course page: %s', (text) => {
    expect(change(text)).toMatchObject({ ok: false, understood: true, choices: [{ name: '打開課程管理', open: { studentId: 1 } }, { name: '只換一堂' }] });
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
    const part = search(which.choices[0].sentence);
    expect([part.message, part.choices.map(({ name }) => name)]).toEqual(['是哪個時段？', ['下午', '晚上']]);
    expect(search(part.choices[1].sentence)).toMatchObject({ ok: true, name: '張大同', teachers: [{ id: 12 }], days: [{ date: '2026-12-28', from: '18:00', to: '21:30' }] });
    expect(search(search(which.choices[1].sentence).choices[1].sentence).message).toContain('由這門課的林美玉上');
    expect(search('下週三 16:00 18:00 20:00 找時段').choices.map(({ name }) => name)).toEqual(['16:00', '18:00', '20:00']);
  });

  it.each([
    ['下週三 16:00 或 18:00 找時段', ['16:00', '18:00']], ['下週三 下午4點或下午6點 有空嗎', ['下午4點', '下午6點']],
  ])('asks which of two offered times, never the hours between: %s', (text, names) => {
    const result = search(text);
    expect([result.ok, result.message, result.choices.map(({ name }) => name)]).toEqual([false, '一次只能找一個時間，是哪一個？', names]);
    expect(search(result.choices[1].sentence).ok).toBe(true);
  });

  it.each([
    '下週三16:00或週四18:00 找時段', '下週三下午4點或下週四下午6點 有空嗎',
    '明天 16:00 或 後天 18:00 找時段', '12/29 16:00，或 12/30 18:00 有空嗎',
    '下週三 16:00、下週四 18:00 找時段', '下週三 16:00 或週四 18:00 或週五 20:00 找時段',
  ])('does not combine separate dates and times into a shared range: %s', (text) => {
    expect(search(text)).toMatchObject({ ok: false, message: '請一次說一組日期和時間，例如「下週三 16:00」。', choices: [], understood: true });
  });

  it('keeps a shared range when the choice is between dates', () => {
    expect(search('下週三或週四 16:00 到 18:00 找時段').days).toEqual([
      { date: '2026-12-30', from: '16:00', to: '18:00' }, { date: '2026-12-31', from: '16:00', to: '18:00' },
    ]);
    expect(search('明天 １６：００，或 １８：００ 有空嗎').choices.map(({ name }) => name)).toEqual(['16:00', '18:00']);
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

  // add-session books and checks the contract's own teacher, so nobody else may be offered for it.
  it('looks only at the contract\'s own teacher, also when a substitute has the next lesson', () => {
    expect(search('王小明 下週三 找時段').teachers).toEqual([teachers[0]]);
    const covered = { ...ctx, sessions: [lesson(1, 1, '王小明', '2026-12-30', '16:00', '18:00', 'Math', 12, { contractTeacherId: 11 })] };
    expect(parseSlotSearch('王小明 下週三 找時段', covered).teachers).toEqual([teachers[0]]);
    const other = search('王小明 下週三 林美玉老師 有空嗎');
    expect([other.ok, other.message, other.choices[0].name]).toEqual([false, '加課由這門課的陳大文上。要換人，加好後再換老師。', '看陳大文的時段']);
    expect(parseSlotSearch(other.choices[0].sentence, { ...ctx, courseId: other.choices[0].courseId })).toMatchObject({ ok: true, teachers: [{ id: 11 }] });
    expect(search('下週三 林美玉老師 有空嗎')).toMatchObject({ ok: true, lesson: null, teachers: [{ id: 12 }] });
    expect(parseSlotSearch('王小明 下週三 找時段', { ...ctx, teachers: teachers.slice(1) })).toMatchObject({ ok: false, choices: [{ open: { target: 'course-mgmt', studentId: 1 } }] });
  });

  it('never drops the student when there is no course to add to', () => {
    const none = search('王小明 英文 下週三 找時段');
    expect([none.ok, none.message, none.choices.map(({ name }) => name)]).toEqual([false, '王小明這五週沒有英文課，不能從這裡加課。', ['看其他的課', '打開課程管理']]);
    expect(search(none.choices[0].sentence)).toMatchObject({ ok: true, lesson: { id: 1 } });
    expect(search('趙一 下週三 找時段')).toMatchObject({ ok: true, lesson: { studentId: 5 } });
  });

  it('counts a contract whose lessons are all on leave, and never swaps in the other one', () => {
    const away = lesson(8, 1, '王小明', '2026-12-29', '16:00', '17:00', 'Math', 12, { status: 'leave' });
    const two = { ...ctx, sessions: [away, ...sessions] };
    const { choices } = parseSlotSearch('王小明 下週 找時段', two);
    expect(choices.map(({ courseId }) => courseId)).toEqual([10, 80]);
    expect(parseSlotSearch(choices[1].sentence, { ...two, courseId: 80 })).toMatchObject({ ok: false, choices: [{ open: { target: 'course-mgmt' } }] });
  });

  it('keeps 「以後」 and the tapped contract through the next tap', () => {
    const [who] = search('張同學 下週一 晚上7點以後 空檔').choices;
    expect(search(who.sentence).days).toEqual([{ date: '2026-12-28', from: '19:00', to: '21:30' }]);
    expect(parseSlotSearch('李華 數學 下週一 找時段', { ...ctx, courseId: 40 }).others.map(({ courseId }) => courseId)).toEqual([40, 40, 40]);
  });

  it.each([
    ['王小明 下週三 改到下週五18:00 有空嗎', ['王小明 下週五 18:00 找時段', '王小明 下週三 改 下週五 18:00']],
    ['王小明 下週三 換時段', ['王小明 下週三 找時段']], ['王小明 下週三 想調 哪天有空', ['王小明 下週三 找時段']],
  ])('does not take moving a lesson for adding one: %s', (text, sentences) => {
    expect(readAssistantSentence(text).kind).toBe('slots');
    const result = search(text);
    expect([result.ok, result.message.slice(0, 11), result.choices.map(({ sentence }) => sentence)]).toEqual([false, '找時段是多加一堂新的課', sentences]);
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

  it('offers only free time: several times for one teacher, one each for several, never over the student\'s own lesson', () => {
    const taken = [{ start_time: '19:00', end_time: '19:30', campus_id: 3, class_type: 'one_on_one', remaining_capacity: 0 }];
    const slots = (plan, busy) => suggestSlots(plan, plan.teachers.length ? plan.teachers : teachers, { '2026-12-30': busy }, 3).map(({ start, end, teacher }) => [start, end, teacher.id]);
    expect(slots(search('王小明 下週三 14:00以後 找時段'), { 11: [] })).toEqual([['14:00', '16:00', 11], ['18:00', '20:00', 11]]); // 16:00 to 18:00 is the student's own
    expect(slots(search('王小明 下週三 找時段'), { 11: taken })).toEqual([['19:30', '21:30', 11]]);
    expect(slots(search('下週三 找時段'), { 11: taken, 12: [] })).toEqual([['16:00', '18:00', 11], ['16:00', '18:00', 12]]); // 13 was not read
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

describe('keeps the requested week and weekday together', () => {
  it.each([
    ['下週的星期五 找時段', ['2027-01-01']],
    ['下個星期 週五 找時段', ['2027-01-01']],
    ['下下禮拜 的 星期五 下午找時段', ['2027-01-08']],
    ['本週的周五 找時段', ['2026-12-25']],
    ['下週的星期三或星期四 找時段', ['2026-12-30', '2026-12-31']],
    ['本週五或下週的星期五 找時段', ['2026-12-25', '2027-01-01']],
  ])('only offers the requested dates for %s', (text, dates) => {
    expect(search(text).days?.map(({ date }) => date)).toEqual(dates);
    expect(requestShape(text, ctx).date_kind).toBe('week');
  });

  it('uses the same day when picking a lesson for a substitute', () => {
    expect(change('王小明下週的星期三要換黃老師')).toMatchObject({ ok: true, lesson: { id: 1 }, newTeacherId: 14 });
  });
});

describe('老師請假 (#6468)', () => {
  const leave = (text, more = {}) => parseTeacherLeave(text, { ...ctx, ...more });
  it.each([
    ['陳老師 下週三 請假', 11, '2026-12-30', '2026-12-30'], ['下週三陳大文老師請假', 11, '2026-12-30', '2026-12-30'], ['幫陳老師 12/28 請假', 11, '2026-12-28', '2026-12-28'],
    ['林美玉老師 明天 生病 請假', 12, '2026-12-25', '2026-12-25'], ['陳老師 下週 請假', 11, '2026-12-28', '2027-01-03'],
    ['陳老師 下週一到下週三 請假', 11, '2026-12-28', '2026-12-30'], ['陳老師 下週一到週三 請假', 11, '2026-12-28', '2026-12-30'], ['陳老師 下週一到三 請假', 11, '2026-12-28', '2026-12-30'], ['陳大文 下週三 請假', 11, '2026-12-30', '2026-12-30'],
  ])('names the teacher and the days: %s', (text, teacherId, start, end) => {
    if (text.includes('老師')) expect(readAssistantSentence(text).kind).toBe('teacher-leave');
    expect(leave(text)).toMatchObject({ ok: true, intent: 'teacher-leave', teacherId, start, end });
  });

  it.each([
    ['林老師 明天 請假', '是哪一位', ['林美玉', '林志明']], ['老師 下週一 請假', '是哪一位老師', ['林美玉', '陳大文']], ['吳老師 明天 請假', '找不到「吳老師」', []],
    ['陳老師 請假', '哪一天請假', ['12/28（週一）', '12/30（週三）', '1/6（週三）']], ['陳老師 昨天 請假', '已經過了', ['今天', '明天', '下週']], ['陳老師 週一 請假', '已經過了', ['下週一']],
    ['陳老師 下週一 下週三 請假', '是哪一天', ['12/28（週一）', '12/30（週三）']], ['陳老師 下週三到下週一 請假', '是哪一天', ['12/30（週三）', '12/28（週一）']],
    ['陳老師 下週三 下午 請假', '整天一起處理', ['整天都請假', '課表']], ['陳老師 下週三 16:00 請假', '整天一起處理', ['整天都請假', '課表']],
    ['黃老師 明天 請假', '沒有要上的課', []], ['林志明老師 請假', '沒有要上的課', []],
  ])('asks, and opens nothing: %s', (text, words, names) => {
    const result = leave(text);
    expect(result.ok).toBe(false);
    expect(result.message).toContain(words);
    expect(result.choices.map(({ name }) => name)).toEqual(names);
  });

  it('every button is a sentence that keeps the teacher and the day', () => {
    expect(leave('林老師 明天 請假').choices[0].sentence).toBe('明天 林美玉老師 請假');
    expect(leave('林老師 明天 請假').choices.map(({ sentence }) => leave(sentence).message ?? 'ok')).toEqual(['ok', expect.stringContaining('沒有要上的課')]);
    for (const text of ['陳老師 請假', '陳老師 下週一 下週三 請假']) for (const { sentence } of leave(text).choices) expect(leave(sentence)).toMatchObject({ ok: true, teacherId: 11 });
    expect(leave(leave('陳老師 下週三 下午 請假').choices[0].sentence)).toMatchObject({ ok: true, start: '2026-12-30' });
  });

  it.each([
    ['林老師 下週一到下週三 請假', '林美玉', '2026-12-28', '2026-12-30'], ['老師 下週一到週三 請假', '陳大文', '2026-12-28', '2026-12-30'],
    ['陳老師 下週一到下週三 下午 請假', '整天都請假', '2026-12-28', '2026-12-30'], ['陳老師 週一到下週三 請假', '下週一', '2026-12-28', '2026-12-30'], ['陳老師 12/20到12/30 請假', '明天', '2026-12-25', '2026-12-30'],
  ])('a button keeps every day of the range: %s', (text, name, start, end) => {
    const { choices } = leave(text);
    expect(leave(choices.find((one) => one.name === name).sentence)).toMatchObject({ ok: true, start, end });
  });

  it('picking the teacher keeps the time of a range, so whole days are still asked first', () => {
    const [{ sentence }] = leave('林老師 下週一到下週三 下午 請假').choices;
    expect(leave(sentence)).toMatchObject({ ok: false, message: expect.stringContaining('整天一起處理') });
  });

  it.each(['陳老師 下週三 不請假', '陳老師 下週三 沒有請假', '陳老師 下週三 取消請假', '陳老師 每週三 請假', '陳老師 下週三 請假嗎', '陳老師 下週三 有沒有請假', '陳老師 以後 請假', '陳老師 下週三 請假 改 週五', '陳老師 下週三 請假 代課找黃老師', '跟陳大文老師 下週三 請假'])('never opens the window for: %s', (text) => {
    expect(leave(text)).toMatchObject({ ok: false, choices: [], understood: false });
  });

  it.each(['王小明 下週三 請假', '王小明 下週三 陳老師的課 請假', '陳老師的學生 下週三 請假', '王同學的老師 下週三 請假', '吳大維 明天 請假'])('leaves a sentence about a student to the lesson rules: %s', (text) => {
    expect(leave(text)).toBeNull();
  });

  it('counts the lessons the window will not show, and does not open it for those alone', () => {
    const covering = lesson(9, 9, '趙一', '2026-12-30', '19:00', '20:00', 'Math', 11, { contractTeacherId: 13 });
    expect(leave('陳老師 下週三 請假', { sessions: [...sessions, covering] }).answer).toMatch(/的 1 堂課.*另外 1 堂不在那個視窗/);
    expect(leave('陳老師 下週三 請假').answer).not.toContain('另外');
    expect(leave('陳老師 下週三 請假').answer).toContain('堂數可能不同'); // this campus here, every managed campus in the window
    expect(leave('陳老師 下週三 請假', { sessions: [covering] })).toMatchObject({ ok: false, message: expect.stringContaining('一堂一堂換') });
    expect(leave('林老師 明天 請假', { teachers: [{ id: 12, name: '林美玉' }, { id: 15, name: '林美玉' }] }).message).toContain('兩位以上的老師');
  });
});

describe('學生連續幾天請假 (#6468)', () => {
  const more = [
    lesson(20, 1, '王小明', '2026-12-28', '19:00', '20:30', 'English', 12), lesson(21, 1, '王小明', '2026-12-29', '18:00', '20:00', 'Math', 11, { status: 'leave' }),
    lesson(22, 1, '王小明', '2026-12-28', '16:00', '18:00', 'Math', 11), lesson(23, 1, '王小明', '2026-12-31', '16:00', '18:00', 'Math', 11, { status: 'cancelled' }),
  ];
  const run = (text, extra = {}) => parseLeaveRun(text, { ...ctx, teachers: [], sessions: [...sessions, ...more], ...extra });
  const ids = (result) => (result.lessons ?? [result]).map((one) => one.lesson?.id);

  it.each([
    ['王小明 下週一到三 請假', [22, 20, 1]], ['王小明下週一到週三都請假', [22, 20, 1]], ['王小明 下週一～下週三 請假', [22, 20, 1]], ['幫王小明 12/28-12/30 請假', [22, 20, 1]],
    ['王小明 12月28日至12月30日 生病 請假', [22, 20, 1]], ['王小明 下禮拜一到五 請假', [22, 20, 1]], ['王小明 下週 請假', [22, 20, 1]], ['王小明 下週整週請假', [22, 20, 1]],
    ['王同學 下週一到三 請假', [22, 20, 1]], ['王小明 下週三到下下週三 請假', [1, 2]], ['王小明 下週一到三 數學 請假', [22, 1]], ['王小明 下週二到三 請假', [1]], ['李華 明天到下週一 請假', [3, 4]],
  ])('lists each lesson once, in order, without those already on leave: %s', (text, expected) => {
    expect(readAssistantSentence(text).kind).toBe('lesson');
    const result = run(text);
    expect(result).toMatchObject({ ok: true, intent: 'leave' });
    expect(ids(result)).toEqual(expected);
  });

  it('names every lesson by day, time and subject', () => {
    expect(run('王小明 下週一到三 請假')).toMatchObject({ who: '王小明 12/28（週一）到12/30（週三）', lessons: [{ name: '12/28（週一）16:00 數學' }, { name: '12/28（週一）19:00 英文' }, { name: '12/30（週三）16:00 數學' }] });
  });

  it.each([
    '王小明 下週一到三 不請假', '王小明 下週一到三 不要請假', '王小明 下週一到三 都不請假', '王小明 下週一到三 沒有請假', '王小明 下週一到三 取消請假', '王小明 下週一到三 請假嗎', '王小明 每週一到三 請假',
    '王小明 下週 不請假', '王小明 下週一到三 請假 換老師', '不王小明 下週一到三 請假', '王小明 下週以後 請假', '王曉明 下週一到三 不請假', '王小明 下週一到三 黃老師的課 請假',
  ])('never lists a lesson for: %s', (text) => {
    expect(run(text)).toMatchObject({ ok: false, choices: [], understood: false });
  });

  it.each([
    ['張同學 下週一到三 請假', '是哪一位', ['張大同', '張小美']], ['王曉明 下週一到三 請假', '找不到「王曉明」', ['王小明']], ['下週一到三 請假', '沒寫是哪位學生', []],
    ['王小明 下週一到三 下午 請假', '整天一起看', ['這幾天都請假']], ['王小明 下週一 16:00 到下週三 請假', '整天一起看', ['這幾天都請假']],
    ['王小明 週一到下週三 請假', '已經過了', ['下週一']], ['王小明 上週 請假', '已經過了', ['今天', '明天', '下週']], ['王小明 下週三到下週一 請假', '請先寫開始那一天', []],
    ['王小明 下週二到下週二 請假', '都已經請假了', []], ['王小明 下週四到五 請假', '找不到課', []], ['張大同 下週一到三 英文 請假', '找不到英文課', []],
  ])('asks, and lists nothing: %s', (text, words, names) => {
    const result = run(text);
    expect(result.ok).toBe(false);
    expect(result.message).toContain(words);
    expect(result.choices.map(({ name }) => name)).toEqual(names);
  });

  it.each(['王曉明 下週一到三 下午 請假', '王同學 下週一到三 16:00 請假', '王曉明 下週 下午 請假', '王曉明 下週一 16:00 到下週三 請假'])('picking the student keeps the time, so whole days are still asked first: %s', (text) => {
    const two = [...sessions, ...more, lesson(31, 8, '王小美', '2026-12-29', '10:00', '12:00', 'Math', 11)];
    const { choices } = run(text, { sessions: two });
    expect(run(choices.find(({ name }) => name === '王小明').sentence, { sessions: two })).toMatchObject({ ok: false, message: expect.stringContaining('整天一起看') });
  });

  it('a button keeps every day of the range', () => {
    for (const text of ['王曉明 下週一到三 請假', '王小明 下週一到三 下午 請假', '王小明 週一到下週三 請假']) expect(ids(run(run(text).choices[0].sentence))).toEqual([22, 20, 1]);
  });

  it.each(['王小明 下週三 請假', '王小明 下週一 下週三 請假', '王小明 下週一到三點 請假', '王小明 下週一到三天 請假', '王小明 下週一到三', '王小明 下週 請假 改 週五', '陳大文 下週三 請假'])('leaves the rest to the one-lesson rules: %s', (text) => {
    expect(run(text)).toBeNull();
  });

  it('never picks one of two students with the same name', () => {
    expect(run('王小明 下週一到三 請假', { sessions: [...sessions, lesson(30, 9, '王小明', '2026-12-29', '10:00', '12:00', 'Math', 11)] })).toMatchObject({ ok: false, message: expect.stringContaining('兩位以上') });
  });
});

describe('點名 (#6468)', () => {
  const now = [
    lesson(41, 1, '王小明', today, '16:00', '18:00', 'Math', 11),
    lesson(42, 2, '李華', today, '16:00', '18:00', 'Math', 11),
    lesson(43, 2, '李華', today, '18:00', '19:30', 'English', 12),
    lesson(44, 3, '張大同', today, '16:00', '18:00', 'Physics', 12, { status: 'attended' }),
    lesson(45, 4, '張小美', today, '16:00', '18:00', 'Physics', 12, { status: 'leave' }),
    lesson(46, 6, '陳一', today, '10:00', '12:00', 'Math', 12, { status: 'completed' }),
    lesson(null, 5, '趙一', today, '18:00', '20:00', 'Math', 12, { status: 'projected' }),
    lesson(47, 7, '林一', '2026-12-25', '18:00', '20:00', 'Math', 12),
  ];
  const mark = (text) => parseAttendance(text, { sessions: now, teachers: [], today });

  it.each([
    ['王小明 今天 到了', 41, 'present'], ['王小明到了', 41, 'present'], ['王小明 已經到班', 41, 'present'], ['王同學 來了', 41, 'present'],
    ['王小明 今天 有來', 41, 'present'], ['王小明來上課了', 41, 'present'], ['點名 王小明 今天 到了', 41, 'present'], ['王小明 週四 下午四點 到了', 41, 'present'],
    ['王小明 12/24 遲到', 41, 'late'], ['王小明 今天遲到了', 41, 'late'], ['王小明 今天 缺席', 41, 'absent'], ['王小明 缺課', 41, 'absent'],
    ['李華 今天 18:00 到了', 43, 'present'], ['李華 今天 英文 到了', 43, 'present'], ['李華 今天下午 遲到', 42, 'late'],
  ])('finds the lesson of today and the status: %s', (text, id, status) => {
    expect(readAssistantSentence(text).kind).toBe('attendance');
    const result = mark(text);
    expect([result.message, result.lesson?.id, result.status]).toEqual([undefined, id, status]);
  });

  it.each([
    ['王小明 今天 沒到', '要點哪一種', ['缺席', '請假']], ['王小明 沒有來', '要點哪一種', ['缺席', '請假']],
    ['王小明 今天 還沒到', '看不懂「還」', []], ['王小明 今天 沒遲到', '看不懂「沒」', []], ['王小明 今天 沒有遲到', '看不懂「沒」', []],
    ['王小明 今天 不要點到了', '看不懂', []], ['王小明 到了嗎', '看不懂「嗎」', []], ['王小明 到了沒', '看不懂「沒」', []], ['王小明 快到了', '看不懂「快」', []],
    ['王小明 要到了', '看不懂「要」', []], ['王小明 上課時間到了', '看不懂', []], ['王曉明快到了', '看不懂', []], ['王小明 遲到10分鐘', '看不懂', []],
    ['王小明 遲到 缺席', '只能點一種', []], ['王曉明 今天 到了', '找不到「王曉明」', ['王小明']], ['王小明 李華 到了', '是哪一位', ['王小明', '李華']],
    ['今天 有到', '沒寫是哪位學生', ['點名']], ['陳老師 到了', '只點學生', []],
    ['王小明 昨天 到了', '12/23（週三）已經過了', ['點名']], ['王小明 週三 到了', '12/23（週三）已經過了', ['點名']], ['林一 明天 到了', '還沒到，當天再點名', ['點名']],
    ['王小明 下週 到了', '只點今天', ['點名']], ['王小明 今天到明天 到了', '看不懂「到」', []], ['王小明 今天 明天 到了', '只點今天', ['點名']], ['王小明 2/30 到了', '不是正確的日期', []],
    ['李華 今天 到了', '有 2 堂課', ['16:00 數學', '18:00 英文']], ['李華 今天 20:00 到了', '沒有那個時間', ['16:00 數學', '18:00 英文']],
    ['王小明 今天 4點 到了', '上午還是下午', ['上午4點', '下午4點']], ['王小明 今天 16:10 到了', '不是上課時間', []], ['林一 今天 到了', '今天沒有課', ['點名']],
    ['張大同 今天 到了', '已經是「到班」', ['點名']], ['張小美 今天 到了', '已經是「請假」', ['點名']], ['陳一 今天 到了', '要在點名頁處理', ['點名']], ['趙一 今天 到了', '要在點名頁處理', ['點名']],
  ])('asks or says why, and opens nothing: %s', (text, words, names) => {
    const result = mark(text);
    expect(result.ok).toBe(false);
    expect(result.message).toContain(words);
    expect(result.choices.map(({ name }) => name)).toEqual(names);
  });

  it('keeps the status, and the lesson, in the sentence behind every button', () => {
    const next = (text, turn = 0) => mark(mark(text).choices[turn].sentence);
    expect(next('王曉明 今天 遲到')).toMatchObject({ ok: true, lesson: { id: 41 }, status: 'late' });
    expect(next('李華 今天 缺席', 1)).toMatchObject({ ok: true, lesson: { id: 43 }, status: 'absent' });
    expect(next('王小明 今天 4點 遲到', 1)).toMatchObject({ ok: true, lesson: { id: 41 }, status: 'late' });
    expect(next('王小明 沒來')).toMatchObject({ ok: true, lesson: { id: 41 }, status: 'absent' });
    expect(parseScheduleSentence(mark('王小明 沒來').choices[1].sentence, now, today)).toMatchObject({ ok: true, intent: 'leave', lesson: { id: 41 } });
    expect(next('李華 王小明 沒來')).toMatchObject({ ok: false, choices: [{ name: '缺席' }, { name: '請假' }] });
  });

  it.each([['點名', 'open'], ['課表出來了嗎', 'open'], ['王小明 今天 請假', 'lesson'], ['王小明 今天 改到了', 'lesson'], ['王小明 下週三 換老師', 'teacher']])('leaves other sentences alone: %s', (text, kind) => {
    expect(readAssistantSentence(text).kind).toBe(kind);
  });
});
