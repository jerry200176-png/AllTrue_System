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
});
