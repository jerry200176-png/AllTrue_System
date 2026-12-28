import { describe, expect, it } from 'vitest';
import { mayAskModel, modelNames, proposedSentence } from './assistantModel.js';
import { parseTeacherChange } from './assistantRequests.js';
import { parseScheduleSentence } from './scheduleSentence.js';

const TODAY = '2026-12-24';
const LESSONS = [
  { id: 7, studentClassId: 70, studentId: 1, studentName: '王小明', subject: 'Math', date: '2026-12-30', startTime: '16:00', endTime: '18:00', status: 'scheduled' },
  { id: 8, studentClassId: 80, studentId: 2, studentName: '李華', subject: 'Math', date: '2026-12-30', startTime: '16:00', endTime: '18:00', status: 'scheduled' },
];
const TEACHERS = [{ id: 21, name: '陳大文' }];
const NAMES = modelNames(LESSONS, TEACHERS);
const read = (fields) => ({ intent: 'not_understood', student: null, teacher: null, subject: null, date: null, time: null, new_date: null, new_time: null, confident: false, ...fields });
const propose = (asked, fields) => proposedSentence(asked, read(fields), NAMES, LESSONS, TODAY);

describe('assistantModel (#6468)', () => {
  it('lists each student once, and two students with one name twice', () => {
    expect(NAMES).toEqual({ students: ['王小明', '李華'], teachers: ['陳大文'], subjects: ['數學'] });
    expect(modelNames([...LESSONS, LESSONS[0], { ...LESSONS[0], studentId: 3 }], []).students).toEqual(['王小明', '李華', '王小明']);
  });

  it('proposes a leave and a move the rules can read', () => {
    const leave = propose('王小明下週三感冒來不了', { intent: 'leave', student: 0, date: '2026-12-30' });
    expect(leave).toBe('王小明 12/30 請假');
    expect(parseScheduleSentence(leave, LESSONS, TODAY)).toMatchObject({ ok: true, intent: 'leave', lesson: { id: 7 } });
    const move = propose('王小明下週三那堂挪到隔天18:00', { intent: 'reschedule', student: 0, date: '2026-12-30', new_date: '2026-12-31', new_time: '18:00' });
    expect(parseScheduleSentence(move, LESSONS, TODAY)).toMatchObject({ ok: true, lesson: { id: 7 }, newDate: '2026-12-31', newStart: '18:00' });
  });

  it('proposes a teacher change the rules can read', () => {
    const change = propose('下週三王小明麻煩陳大文頂一下', { intent: 'substitute', student: 0, teacher: 0, date: '2026-12-30' });
    expect(change).toBe('王小明 12/30 換成陳大文老師');
    expect(parseTeacherChange(change, { sessions: LESSONS, teachers: TEACHERS, today: TODAY })).toMatchObject({ ok: true, lesson: { id: 7 }, newTeacherId: 21 });
  });

  it.each([
    ['an answer with no request', '天氣真好', {}],
    ['a leave without its day', '王小明最近要休息', { intent: 'leave', student: 0 }],
    ['a second day that was typed', '王小明 下週三 下週五 休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['a time that was typed', '王小明 下週三 挪到 週五 6點', { intent: 'reschedule', student: 0, date: '2026-12-30', new_date: '2027-01-01' }],
    ['the student who was typed', '王小明 下週三 頂一下', { intent: 'substitute', date: '2026-12-30' }],
    ['the second student who was typed', '王小明和李華下週三要休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['the student who was typed, for another one', '李華下週三要休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['a second day the leave has no place for', '王小明下週三和下週五要休息', { intent: 'leave', student: 0, date: '2026-12-30', new_date: '2027-01-01' }],
    ['a second time the leave has no place for', '王小明下週三16:00和18:00要休息', { intent: 'leave', student: 0, date: '2026-12-30', time: '16:00', new_time: '18:00' }],
    ['times said in Chinese', '王小明下週三下午四點和晚上六點要休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['dates said in Chinese', '王小明十二月三十日和一月一日要休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['how long the lesson is', '王小明下週三想補一小時', { intent: 'add-lesson', student: 0, date: '2026-12-30' }],
    ['how long, in digits', '王小明下週三想補90分鐘', { intent: 'add-lesson', student: 0, date: '2026-12-30' }],
    ['how many lessons', '王小明下週三想補兩堂', { intent: 'add-lesson', student: 0, date: '2026-12-30' }],
    ['the day after', '王小明下週三和隔天要休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['the half of the day', '王小明下週三上午要休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['the subject that was typed', '王小明下週三數學要休息', { intent: 'leave', student: 0, date: '2026-12-30', subject: 0 }],
    ['the teacher who was typed', '王小明下週三陳大文那堂要休息', { intent: 'leave', student: 0, date: '2026-12-30', teacher: 0 }],
    ['the student who was typed, for a page', '王小明下週三來了嗎', { intent: 'attendance', student: 0, date: '2026-12-30' }],
    ['a place that is not in the list', '下週三 休息', { intent: 'leave', student: 9, date: '2026-12-30' }],
    ['the same words again', '王小明 12/30 請假', { intent: 'leave', student: 0, date: '2026-12-30' }],
  ])('offers nothing rather than lose %s', (_name, asked, fields) => {
    expect(propose(asked, fields)).toBe('');
  });

  it.each([
    ['another day', '王小明下週三身體欠佳想休息', { intent: 'leave', student: 0, date: '2026-12-31' }],
    ['another time', '王小明下週三那堂挪到隔天18:00', { intent: 'reschedule', student: 0, date: '2026-12-30', new_date: '2026-12-31', new_time: '19:00' }],
    ['the two days swapped', '王小明下週三那堂挪到隔天18:00', { intent: 'reschedule', student: 0, date: '2026-12-31', new_date: '2026-12-30', new_time: '18:00' }],
    ['the new time as the old one', '王小明下週三那堂挪到隔天18:00', { intent: 'reschedule', student: 0, date: '2026-12-30', time: '18:00', new_date: '2026-12-31' }],
    ['a day nobody typed', '王小明最近想休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['a time nobody typed', '王小明下週三想休息', { intent: 'leave', student: 0, date: '2026-12-30', time: '16:00' }],
    ['an hour for half a day', '王小明下週三下午想休息', { intent: 'leave', student: 0, date: '2026-12-30', time: '16:00' }],
    ['a time that may be morning or evening', '王小明下週三6點想休息', { intent: 'leave', student: 0, date: '2026-12-30', time: '18:00' }],
    ['another year', '王小明2027/12/30想休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
    ['next year', '王小明明年12/30想休息', { intent: 'leave', student: 0, date: '2026-12-30' }],
  ])('offers nothing when the model answers with %s', (_name, asked, fields) => {
    expect(propose(asked, fields)).toBe('');
  });

  it.each([
    ['王小明 1/1 想休息', { intent: 'leave', date: '2027-01-01' }, '王小明 1/1 請假'],
    ['王小明明天晚上六點半那堂想休息', { intent: 'leave', date: '2026-12-25', time: '18:30' }, '王小明 12/25 18:30 請假'],
    ['王小明下週三16:00那堂挪到週五18:00', { intent: 'reschedule', date: '2026-12-30', time: '16:00', new_date: '2027-01-01', new_time: '18:00' }, '王小明 12/30 16:00 改 1/1 18:00'],
  ])('keeps the right days and times: %s', (asked, fields, sentence) => {
    expect(propose(asked, { student: 0, ...fields })).toBe(sentence);
  });

  // The rules are run on every sentence, so a wrong button here is one the director could really tap (12/27 review of 1f10d503b).
  const TWO_DAYS = [
    { ...LESSONS[0], teacherName: '林老師' },
    { ...LESSONS[0], id: 8, date: '2026-12-31', teacherName: '林老師' },
    { ...LESSONS[1], id: 9 },
  ];
  const STAFF = [...TEACHERS, { id: 22, name: '林老師' }];
  const TWO_NAMES = modelNames(TWO_DAYS, STAFF);
  const offer = (asked, fields, lessons = TWO_DAYS) => proposedSentence(asked, read({ student: 0, ...fields }), TWO_NAMES, lessons, TODAY);

  it.each([
    ['the two times swapped', '王小明下週三16:00那堂挪到18:00', { intent: 'reschedule', date: '2026-12-30', time: '18:00', new_time: '16:00' }],
    ['the right day of the wrong year', '王小明12/30想休息', { intent: 'leave', date: '2027-12-30' }],
    ['a day the rules only half read', '王小明大後天想休息', { intent: 'leave', date: '2026-12-26' }],
    ['a student nobody typed', '下週三那堂想休息', { intent: 'leave', date: '2026-12-30' }],
    ['a teacher nobody typed', '王小明下週三找人頂一下', { intent: 'substitute', teacher: 0, date: '2026-12-30' }],
    ['a subject nobody typed', '王小明下週三找人頂一下', { intent: 'substitute', subject: 0, date: '2026-12-30' }],
    ['the present teacher as the new one', '王小明下週三請林老師休息，找人頂', { intent: 'substitute', teacher: 1, date: '2026-12-30' }],
    ['a teacher who is only mentioned', '陳大文說王小明下週三找人頂', { intent: 'substitute', teacher: 0, date: '2026-12-30' }],
    ['no word of a subject the timetable does not have', '王小明下週三英文想休息', { intent: 'leave', date: '2026-12-30' }],
    ['no word of a teacher nobody knows', '王小明下週三陳老師那堂想休息', { intent: 'leave', date: '2026-12-30' }],
    ['a move for a leave', '王小明下週三身體欠佳想請假', { intent: 'substitute', date: '2026-12-30' }],
  ])('offers nothing when the model answers with %s', (_name, asked, fields) => {
    expect(offer(asked, fields)).toBe('');
  });

  it.each([
    ['the new day is said first', '王小明下週五要補下週三的課', '2027-01-01', '2026-12-30'],
    ['a range is not a move', '王小明下週三到下週五想挪', '2026-12-30', '2027-01-01'],
    ['the lesson that was moved before', '王小明上次挪到下週四那堂想改下週五', '2027-01-01', '2026-12-31'],
    ['both days have a lesson', '王小明下週三那堂挪到隔天', '2026-12-30', '2026-12-31'],
    ['a day that is only a reason', '王小明下週三想挪，下週五有考試', '2026-12-30', '2027-01-01'],
  ])('offers no move, either way round, when the words do not settle which day is the old one: %s', (_name, asked, one, other) => {
    expect(offer(asked, { intent: 'reschedule', date: one, new_date: other })).toBe('');
    expect(offer(asked, { intent: 'reschedule', date: other, new_date: one })).toBe('');
  });

  it.each([
    ['王小明下週三那堂挪到隔天18:00', { intent: 'reschedule', date: '2026-12-30', new_date: '2026-12-31', new_time: '18:00' }, '王小明 12/30 改 12/31 18:00'],
    ['挪到下週五18:00，王小明下週三那堂', { intent: 'reschedule', date: '2026-12-30', new_date: '2027-01-01', new_time: '18:00' }, '王小明 12/30 改 1/1 18:00'],
  ])('keeps the right lesson and the right new time: %s', (asked, fields, sentence) => {
    expect(offer(asked, fields)).toBe(sentence);
    expect(parseScheduleSentence(sentence, TWO_DAYS, TODAY)).toMatchObject({ ok: true, lesson: { id: 7 }, newDate: fields.new_date, newStart: '18:00' });
  });

  // Whatever the model answers, a button only ever says the one true reading.
  it('never offers any other combination of the days and times', () => {
    const days = [null, '2026-12-30', '2026-12-31', '2027-01-01', '2027-12-30'];
    const times = [null, '16:00', '18:00', '19:00'];
    const offered = new Set();
    for (const intent of ['leave', 'reschedule', 'substitute', 'add-lesson', 'leave-list', 'attendance', 'calendar', 'tuition-collect']) {
      for (const student of [null, 0, 1]) for (const date of days) for (const time of times) for (const new_date of days) for (const new_time of times) {
        offered.add(offer('王小明下週三那堂挪到隔天18:00', { intent, student, date, time, new_date, new_time }));
      }
    }
    expect([...offered].sort()).toEqual(['', '王小明 12/30 改 12/31 18:00']);
  });

  // A word that bounds or doubts a day or time would be dropped, so the button would say more than was typed.
  it.each(['前', '後', '左右', '以後', '以內', '內', '起', '大概', '附近', '或更晚', '才到'])('offers no move when the new time is followed by %s', (word) => {
    expect(offer(`王小明下週三那堂挪到隔天18:00${word}`, { intent: 'reschedule', date: '2026-12-30', new_date: '2026-12-31', new_time: '18:00' })).toBe('');
  });

  it.each([
    '王小明下週三那堂大概挪到隔天18:00', '王小明下週三那堂最晚挪到隔天18:00', '王小明下週三那堂可能挪到隔天18:00',
    '王小明下週三以前那堂挪到隔天18:00', '王小明下週三那堂挪到隔天18:00~', '王小明下週三那堂提前走，挪到隔天18:00',
  ])('offers no move when a word is left over: %s', (asked) => {
    expect(offer(asked, { intent: 'reschedule', date: '2026-12-30', new_date: '2026-12-31', new_time: '18:00' })).toBe('');
  });

  it.each(['王小明下週三提早走', '王小明下週三16:00那堂會晚到', '王小明下週三之前想休息'])('offers no leave for %s', (asked) => {
    expect(offer(asked, { intent: 'leave', date: '2026-12-30', time: asked.includes('16:00') ? '16:00' : null })).toBe('');
  });

  it.each(['王小明和某某下週三要休息', '王小明、某某下週三要休息'])('is not asked about a second person nobody knows: %s', (text) => {
    expect(mayAskModel(text)).toBe(false);
  });

  it.each(['王小明下週三無需請假', '王小明下週三無法請假', '王小明下週三起連續請假', '王小明下週三起三天休息', '王小明 不來了', '王小明 每週三 休息', '取消 王小明 下週三', '王小明 以後 休息', '長'.repeat(201)])('is not asked about: %s', (text) => {
    expect(mayAskModel(text)).toBe(false);
  });

  it('is asked about a polite question', () => {
    expect(mayAskModel('王小明禮拜三天氣差想休息')).toBe(true);
    expect(mayAskModel('可不可以幫王小明下週三休息')).toBe(true);
  });

  it.each(['王小明下週三英文要請假', '王小明下週三英語課要休息', '下週三王小明的作文麻煩陳大文頂一下'])('offers nothing when the subject is not on the timetable: %s', (asked) => {
    const change = asked.includes('陳大文');
    expect(propose(asked, { intent: change ? 'substitute' : 'leave', student: 0, teacher: change ? 0 : null, date: '2026-12-30' })).toBe('');
  });

  // The button asks about what the director asked for, whatever the model says (12/28 review of 5a065ee4d).
  const WRONG = ['leave', 'leave-list', 'reschedule', 'substitute', 'add-lesson', 'attendance', 'calendar', 'tuition-collect'];
  it.each([
    ['王小明下週三要休息', ['leave'], '王小明 12/30 請假'],
    ['王小明下週三要補課', ['add-lesson'], '王小明 12/30 找時段'],
    ['王小明下週三要加課', ['add-lesson'], '王小明 12/30 找時段'],
    ['王小明下週三生病要補課', ['add-lesson'], '王小明 12/30 找時段'],
    ['王小明下週三找人頂一下', ['substitute'], '王小明 12/30 換老師'],
    ['王小明下週三感冒', ['leave'], '王小明 12/30 請假'],
  ])('offers only what was asked for: %s', (asked, right, sentence) => {
    for (const intent of WRONG) {
      expect(propose(asked, { intent, student: 0, date: '2026-12-30' })).toBe(right.includes(intent) ? sentence : '');
    }
  });

  it.each(['王小明下週三休息改補課', '王小明下週三要休息，找人頂一下', '王小明下週三有事', '王小明下週三麻煩陳大文'])(
    'offers nothing when the words ask for two things or none: %s', (asked) => {
      const teacher = asked.includes('陳大文') ? 0 : null;
      for (const intent of WRONG) expect(propose(asked, { intent, student: 0, teacher, date: '2026-12-30' })).toBe('');
    });
});
