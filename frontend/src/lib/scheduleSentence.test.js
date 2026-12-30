import { describe, expect, it } from 'vitest';
import { parseSlotSearch } from './assistantRequests.js';
import { mentionsLesson, onlyName, parseScheduleSentence, sentenceRange, sentenceShape } from './scheduleSentence.js';

const TODAY = '2026-12-24'; // Thursday; this week is 12/21–12/27
const lesson = (id, studentId, studentName, date, startTime, status = 'scheduled') => ({ id, studentClassId: 900 + id, studentId, studentName, date, startTime, status });
const LESSONS = [
  lesson(1, 1, '王小明', '2026-12-23', '16:00'),
  lesson(2, 1, '王小明', '2026-12-26', '10:00:00'),
  lesson(3, 2, '王小', '2026-12-23', '16:00'),
  lesson(4, 3, '李華', '2026-12-24', '16:00'),
  lesson(5, 3, '李華', '2026-12-24', '19:00'),
  lesson(6, 4, '陳安', '2026-12-25', '16:00'),
  lesson(7, 5, '陳安', '2026-12-26', '18:00'),
  lesson(8, 6, 'Amy Lin', '2026-12-25', '18:00'),
  lesson(9, 7, '林一', '2026-12-25', '18:00'),
  lesson(10, 7, '林一', '2026-12-25', '18:00'),
  lesson(11, 1, '王小明', '2026-12-30', '16:00'),
  lesson(12, 8, '周請', '2026-12-25', '18:00', 'leave'),
  lesson(14, 2, '王小', '2026-12-26', '16:00'),
  lesson(13, 9, '吳消', '2026-12-25', '18:00', 'cancelled'),
];
const parse = (text, lessons = LESSONS) => parseScheduleSentence(text, lessons, TODAY);

describe('fail closed (#6579 review)', () => {
  const rows = [{ id: 7, studentClassId: 70, studentId: 1, studentName: '王小明', date: '2026-12-30', startTime: '16:00', status: 'scheduled' }];
  const read = (text) => parseScheduleSentence(text, rows, '2026-12-24');

  it.each(['王曉明 下週三 不請假', '王曉明不 下週三 請假', '不王明 下週三 請假', '王曉明 每 下週三 請假', '王曉明 不要 下週三 請假'])(
    'offers no one-tap name that would drop a word: %s', (text) => {
      expect(read(text)).toMatchObject({ ok: false });
      expect(read(text).choices ?? []).toEqual([]);
    });

  it('a name choice changes only the name', () => {
    expect(read('王曉明 下週三 請假').choices).toEqual([{ name: '王小明', sentence: '王小明 下週三 請假' }]);
  });

  it.each(['王小明 下週三 改 改 週五 18:00', '王小明 下週三 改 週五 改 18:00', '王小明 下週三 請假 請假',
    '王小明 下週三 改 週五 晚上16:00', '王小明 下週三 改 週五 晚上4點', '王小明 下週三 改 週五 傍晚21:00'])(
    'refuses a repeated action or a contradicting time: %s', (text) => {
      expect(read(text).ok).toBe(false);
    });
});

describe('parseScheduleSentence (#6468)', () => {
  it.each([
    ['王小明 下週三 改 週五 18:00', 11, '2027-01-01', '18:00'], // a bare new weekday: the lesson's own week
    ['王小明 下週三 改 這週五 18:00', 11, '2026-12-25', '18:00'],
    ['王小明這週六的課調到12/30 19:00', 2, '2026-12-30', '19:00'],
    ['王 小 明　這星期六 改 １２／３０ １９：００', 2, '2026-12-30', '19:00'],
    ['幫我把王小明下禮拜三的課移到12月31日下午6點，謝謝', 11, '2026-12-31', '18:00'],
    ['王小明 下週三 換到 明天 晚上7點半', 11, '2026-12-25', '19:30'],
    ['王小明 12/26 改 後天 18點半', 2, '2026-12-26', '18:30'],
    ['王小明 週六 改 18點', 2, '2026-12-26', '18:00'], // only a new time: same day
    ['王小明 週六 改 下週一', 2, '2026-12-28', '10:00'], // only a new day: same time
    ['王小明 週六 改 1/2', 2, '2027-01-02', '10:00'], // the nearest 1/2 is next year
    ['李華 今天 19:00 改 週五', 5, '2026-12-25', '19:00'],
    ['李華 週四 19:00 改 週五', 5, '2026-12-25', '19:00'], // today has not passed
    ['王小 這週六 改 週日 18:00', 14, '2026-12-27', '18:00'],
  ])('moves a lesson: %s', (text, id, newDate, newStart) => {
    expect(parse(text)).toMatchObject({ ok: true, intent: 'reschedule', lesson: { id }, newDate, newStart });
  });

  it.each([
    ['王小明 下週三 請假', 11],
    ['王小明 這週六 請假', 2],
    ['王小明 12/26 請假', 2],
    ['王小明 請假 後天', 2],
    ['李華 週四 19:00 請假', 5],
    ['amy lin 週五 請假', 8],
  ])('takes leave: %s', (text, id) => {
    expect(parse(text)).toMatchObject({ ok: true, intent: 'leave', lesson: { id } });
  });

  it.each([
    ['', '請先打一句話'],
    ['張三 週三 請假', '找不到這位學生'],
    ['王小明明 週三 請假', '看不懂「明」'], // someone else, not 王小明
    ['王小明 李華 週三 請假', '一次只能處理一位學生'],
    ['陳安 週五 請假', '有兩位以上的學生叫陳安'],
    ['王小明 週三', '沒寫要調課還是請假'],
    ['王小明 週三 請假 改 週五', '一次只能做一件'],
    ['王小明 請假', '沒寫是哪一天的課'],
    ['王小明 改 週五 18:00', '沒寫是哪一天的課'],
    ['王小明 週三 改', '沒寫要改到什麼時候'],
    ['王小明 週三 改 週五 週六', '一次只能改一堂課'],
    ['王小明 週三 改 週五 18:00-20:00', '新的時間只要寫幾點開始'],
    ['王小明 週三 週六 請假', '一次只能請一堂課的假'],
    ['王小明 週三 不請假', '看不懂「不」'],
    ['王小明 每週三 改 週五', '看不懂「每」'],
    ['王小明 下週三 改 週五 6點', '上午還是下午'],
    ['王小明 下週三 改 週五 6:00', '上午還是下午'],
    ['王小明 下週三 改 週五 18:15', '整點或半點'],
    ['王小明 下週三 改 週五 06:00', '08:00 到 22:30'],
    ['王小明 2/30 請假', '不是正確的日期'],
    ['王小明 下週三 改 13/1', '不是正確的日期'],
    ['王小明 週三 請假', '這週三已經過了，請寫下週三或日期。例如：王小明 下週三 請假'],
    ['王小明 週三 改 週五 18:00', '例如：王小明 下週三 改 週五 18:00'],
    ['王小明 1/25 請假', '只能改這五週內的課'],
    ['吳消 週五 請假', '找不到這位學生'], // a cancelled lesson has no card to open
    ['周請 週五 請假', '周請 12/25（週五）已經請假了'],
    ['周請 週五 改 週六', '已經請假了'],
    ['王小明 週日 請假', '王小明 12/27（週日）找不到課'],
    ['李華 週四 請假', '有 2 堂課（16:00、19:00），請加上原本的時間。例如：李華 12/24 16:00 請假'],
    ['李華 週四 17:00 請假', '沒有 17:00 的課'],
    ['林一 週五 請假', '兩堂同時間的課'],
    ['王小明 週六 改 週三', '12/23（週三）已經過了'],
    ['王小明 週六 改 12/20', '12/20（週日）已經過了'],
    ['王小明 週六 改 10:00', '和原本一樣'],
  ])('refuses instead of guessing: %s', (text, reason) => {
    const result = parse(text);
    expect(result.ok).toBe(false);
    expect(result.message).toContain(reason);
    expect(result.message).toMatch(/例如：|直接點那堂課|已經請假了/);
  });

  it.each([
    ['王小明 昨天 請假', '12/23（週三）', '王小明 下週三 請假'],
    ['王小明 昨日 請假', '12/23（週三）', '王小明 下週三 請假'],
    ['王小明 昨晚 請假', '12/23（週三）', '王小明 下週三 請假'],
    ['王小明 前天 請假', '12/22（週二）', '王小明 下週二 請假'],
    ['王小明 大前天 請假', '12/21（週一）', '王小明 下週一 請假'],
    ['王小明 12/23 請假', '12/23（週三）', '王小明 下週三 請假'], // there is a lesson that day: still not opened
    ['王小明 12月23日 請假', '12/23（週三）', '王小明 下週三 請假'],
    ['王小明 這週三 請假', '12/23（週三）', '王小明 下週三 請假'],
    ['王小明 上週三 請假', '12/16（週三）', '王小明 下週三 請假'],
    ['王小明 上上週三 請假', '12/9（週三）', '王小明 下週三 請假'],
    ['王小明 昨天 改 週五 18:00', '12/23（週三）', '王小明 下週三 改 週五 18:00'],
    ['王小明 下週三 改 昨天 18:00', '12/23（週三）', '王小明 下週三 改 週五 18:00'],
    ['王小明 昨天', '12/23（週三）', '王小明 下週三 請假'],
    ['王小明 昨天 沒來 請假', '12/23（週三）', '王小明 下週三 請假'], // not 「看不懂」
    ['王小明 昨天 不請假', '12/23（週三）', '王小明 下週三 請假'],
    ['王曉明 昨天 請假', '12/23（週三）', '王小明 下週三 請假'],
    ['昨天 請假', '12/23（週三）', '王小明 下週三 請假'],
  ])('says the day is over: %s', (text, day, example) => {
    expect(parse(text)).toMatchObject({ ok: false, message: `${day}已經過了，請寫今天以後的日期。例如：${example}` });
  });

  it.each([
    ['王小明 昨天 請假', true], ['王小明 上上週三 請假', true], ['王小明 昨天 改 週五 18:00', true], ['王小明 下週三 改 昨天 18:00', true],
    ['王小明 昨天', false], ['昨天 請假', false], ['王曉明 昨天 請假', false], ['王小明 昨天 不請假', false], ['王小明 昨天 前天 請假', false],
  ])('a day that is over counts as understood only when the rest is clear: %s', (text, understood) => {
    expect(parse(text).understood === true).toBe(understood);
  });

  it('a wrong new date is not understood, whether or not there is a lesson to move', () => {
    for (const day of ['下週三', '下週四']) {
      const result = parse(`王小明 ${day} 改 2/30 18:00`);
      expect(result.message).toContain('「2/30」不是正確的日期');
      expect(result.understood).toBeUndefined();
    }
  });

  it.each([['陳安 明天 請假', true], ['陳安 明天 不請假', false], ['陳安 明天 改 2/30 18:00', false], ['陳安 明天', false]])(
    'two students with one name do not make unclear words understood: %s', (text, understood) => {
      const result = parse(text);
      expect(result.ok).toBe(false);
      expect(result.understood === true).toBe(understood);
      expect(result.message.includes('有兩位以上的學生叫陳安')).toBe(understood);
    });

  it('today and later days are not over', () => {
    expect(parse('李華 今天 19:00 請假')).toMatchObject({ ok: true, lesson: { id: 5 } });
    expect(parse('王小明 後天 請假')).toMatchObject({ ok: true, lesson: { id: 2 } });
    expect(parse('王小明 後天 不請假').message).toContain('看不懂「不」');
    expect(parse('王小明 1/2 請假').message).toContain('1/2（週六）找不到課'); // next year, not last January
  });

  it.each([
    ['王曉明 下週三 改 週五 18:00', '王曉明', [['王小明', '王小明 下週三 改 週五 18:00'], ['王小', '王小 下週三 改 週五 18:00']]],
    ['幫我把 小明 下週三 請假', '小明', [['王小明', '幫我把 王小明 下週三 請假'], ['王小', '幫我把 王小 下週三 請假']]],
  ])('offers the closest students for a wrong name: %s', (text, typed, choices) => {
    const result = parse(text);
    expect(result).toMatchObject({ ok: false, message: `本分校找不到「${typed}」，請點正確的學生。` });
    expect(result.choices.map(({ name, sentence }) => [name, sentence])).toEqual(choices);
    expect(parse(result.choices[0].sentence)).toMatchObject({ ok: true, lesson: { id: 11 } });
  });

  it('offers at most three names, and asks who when no name was written', () => {
    const many = ['林一', '林二', '林三', '林四'].map((name, i) => lesson(20 + i, 20 + i, name, '2026-12-30', '16:00'));
    expect(parse('林五 下週三 請假', many).choices).toHaveLength(3);
    expect(parse('下週三 請假').message).toContain('沒寫是哪位學生');
  });

  it('knows a name on its own', () => {
    expect(onlyName(' 王 小明 ', LESSONS)).toBe('王小明');
    for (const text of ['你好', '王小明明', '王小明 李華', '']) expect(onlyName(text, LESSONS)).toBe('');
  });

  it('finds nobody without lessons, and never throws', () => {
    expect(parse('王小明 下週三 請假', []).message).toContain('找不到這位學生');
    expect(parseScheduleSentence('王小明 下週三 請假', undefined, TODAY).ok).toBe(false);
  });

  it.each([
    ['王小明 週三 請假', 'leave', true, 'weekday'],
    ['王小明 下週三 改 12/30 18:00', 'reschedule', true, 'week', { has_time: true }],
    ['王小明 明天 換老師', 'reschedule', true, 'near', { has_teacher: true }],
    ['王曉明 12/30 的數學 請假', 'leave', false, 'date', { has_subject: true }],
    ['王小明 1月5日 請假 改 18:00', 'several', true, 'date', { has_time: true }],
    ['王小明', 'student-only', true, 'none'],
    ['王小明 住院', 'not_understood', true, 'none'],
    ['', 'not_understood', false, 'none'],
  ])('keeps only the shape: %s', (text, intent, student, day, also = {}) => {
    const shape = { intent, has_student: student, date_kind: day, has_time: false, has_teacher: false, has_subject: false, ...also };
    expect(sentenceShape(text, LESSONS)).toEqual(shape);
    if (intent !== 'student-only') expect(sentenceShape(text)).toEqual({ ...shape, has_student: null }); // no timetable was read
  });

  it('covers five weeks from this Monday, also on a Sunday', () => {
    expect(sentenceRange(TODAY)).toEqual({ start: '2026-12-21', end: '2027-01-24' });
    expect(sentenceRange('2026-12-27').start).toBe('2026-12-21');
  });

  it('tells a lesson sentence from a shortcut', () => {
    expect(mentionsLesson('王小明 下週三 改 18:00')).toEqual({ leave: false, move: true, day: true });
    expect(mentionsLesson('請假')).toEqual({ leave: true, move: false, day: false });
    expect(mentionsLesson('點名')).toEqual({ leave: false, move: false, day: false });
  });
});

describe('hours said in Chinese (#6468, a phone keyboard\'s microphone)', () => {
  it.each([
    ['王小明下週三改到週五晚上六點', 11, '2027-01-01', '18:00'],
    ['王小明 下週三 改 週五 下午三點半', 11, '2027-01-01', '15:30'],
    ['王小明 下週三 改 週五 晚上七點三十分', 11, '2027-01-01', '19:30'],
    ['王小明 下週三 改 週三晚上八點', 11, '2026-12-30', '20:00'],
    ['王小明 下週三下午四點 改 週一下午兩點', 11, '2026-12-28', '14:00'], // 週一 keeps its 一
    ['王小明 下週三 改 週五 上午十一點', 11, '2027-01-01', '11:00'],
    ['王小明 下週三 改 週五 中午十二點', 11, '2027-01-01', '12:00'],
  ])('moves a lesson: %s', (text, id, newDate, newStart) => {
    expect(parse(text)).toMatchObject({ ok: true, intent: 'reschedule', lesson: { id }, newDate, newStart });
  });

  it('keeps the day when the hour follows it at once', () => {
    expect(parse('李華 週四四點 請假')).toMatchObject({ ok: false, message: expect.stringContaining('「4點」請寫清楚是上午還是下午') });
    expect(parse('李華 週四下午四點 請假')).toMatchObject({ ok: true, lesson: { id: 4 } });
  });

  it.each([
    ['王小明 下週三 改 週五 晚上六點十五分', '「晚上6點15分」不能排課'],
    ['王小明 下週三 改 週五 晚一點', '看不懂「晚一點」'],
    ['王小明 下週三 改 週五 早一點', '看不懂「早一點」'],
    ['王小明 下週三 改 週五 二二點', '看不懂「二二點」'],
  ])('does not guess: %s', (text, message) => {
    expect(parse(text)).toMatchObject({ ok: false, message: expect.stringContaining(message) });
  });

  it('does not take 點名 for a time', () => {
    expect(sentenceShape('週一點名').has_time).toBe(false);
    expect(sentenceShape('下週三晚上六點').has_time).toBe(true);
  });

  it('is read the same way when looking for a free time', () => {
    const ctx = { sessions: LESSONS, teachers: [{ id: 1, name: '陳大文' }], today: TODAY };
    expect(parseSlotSearch('下週一晚上六點有沒有空', ctx)).toMatchObject({ ok: true, days: [{ date: '2026-12-28', from: '18:00' }] });
  });
});
