import { addDays } from './calendarDateUtils.js';
import { SUBJECTS, getSubjectLabel } from './constants.js';
import { SUBJECT, TOKEN, hm, letters, mentionsLesson, mondayOf, parseScheduleSentence, plain, readDay, readTime, takeNames } from './scheduleSentence.js';

/**
 * #6468: the second reading. When the rules cannot read a sentence, the server may ask a model (docs/REF_ASSISTANT_MODEL.md),
 * and what comes back becomes one sentence the rules know, shown as a button. It never opens a window by itself.
 */
const LONGEST = 200; // the server's limit
// 「不」, 「每週」, 「連續三天」, 「和某某」: the closed form has no place for these words, so a button would leave them out.
// No lookbehind in this file: Safari before 16.4 cannot read it and the page would not load.
const UNSAFE = /[不沒無別勿甭莫未免每都和跟與及、]|取消|以後|之後|固定|連續|整[天日週周]|幾天|[一二兩三四五六七八九十\d]\s*天/;
const WEEKDAY = /(?:週|周|星期|禮拜)\s*[一二三四五六日天]/g; // 禮拜三天氣差 is not 三天
const HARMLESS = /有沒有|能不能|可不可以|要不要|別的/g;

export const mayAskModel = (text) => text.length <= LONGEST && !UNSAFE.test(text.replace(HARMLESS, '').replace(WEEKDAY, ' '));

/** The names the screen already read, in the order the answer points into. Two students with one name stay two. */
export function modelNames(lessons, teachers) {
  return {
    students: [...new Map(lessons.map((lesson) => [String(lesson.studentId), lesson.studentName])).values()].filter(Boolean).slice(0, 500),
    teachers: teachers.map(({ name }) => name).slice(0, 200),
    subjects: [...new Set(lessons.map((lesson) => getSubjectLabel(lesson.subjectName || lesson.subject)).filter(Boolean))].slice(0, 50),
  };
}

/** The server's answer, or null when it gave none. */
export async function askModel({ token, branchId, sentence, names }) {
  const response = await fetch('/api/v1/schedule-sentence/parse', {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ branch_id: branchId, sentence, ...names }),
  });
  return response.ok ? response.json() : null;
}

const PAGES = { 'leave-list': '請假', attendance: '點名', calendar: '課表', 'tuition-collect': '帳單' };
// What each button has a place for. Anything else that was typed would be lost, so then there is no button.
const LESSON = ['student', 'date', 'time'];
const HOLDS = { leave: LESSON, reschedule: [...LESSON, 'newDate', 'newTime'], substitute: [...LESSON, 'subject', 'teacher'], 'add-lesson': [...LESSON, 'subject', 'teacher'] };
const day = (ymd) => (ymd ? `${Number(ymd.slice(5, 7))}/${Number(ymd.slice(8, 10))}` : '');
const join = (...parts) => parts.filter(Boolean).join(' ');

const GAP = '|';
const TEACHER = '\u0001'; // where a teacher's name stood
const WHEN = new RegExp(`${TOKEN.source}|(?<next>隔[天日]|翌日)`, 'g');
// Only 「挪到 …」 makes a day or time the new one. 「下週三到週五」 is a range, 「上次挪到下週三那堂」 names a lesson.
const MOVED_TO = /(?:改期?|調課?|換|移|挪|搬|延後?|提前)\s*[到至成為]\s*$/;
const NAMES_A_LESSON = /^\s*[的那這]/;
const NEW_TEACHER = new RegExp(`(?:[換改][成給由為]?|交給|麻煩|請|由|找|讓)\\s*${TEACHER}`);
// A piece of a day, a time or an amount that WHEN did not take (明年, 大後天, 下午, 一小時): something was said that nobody read.
const UNREAD = /[\d一二兩三四五六七八九十廿半年月日週周號早晚午夜末]|天(?!氣)|星期|禮拜/;
const NOT_A_NUMBER = /一[下起直定些樣]/g;

/**
 * What the director's own words say, read by the rules alone: { student, teacher, subject, date, time, newDate, newTime },
 * '' for what was not said. null when any of it has no single meaning. The model's answer is not looked at here.
 */
function readWords(asked, names, lessons, today) {
  const list = (words) => words.map((studentName) => ({ studentName }));
  const students = takeNames(plain(asked), lessons, GAP);
  const teachers = takeNames(students.rest, list(names.teachers), TEACHER);
  const subjects = takeNames(teachers.rest, list([...names.subjects, ...SUBJECTS.map(({ label }) => label)]), GAP);
  const text = subjects.rest;
  if ([students, teachers, subjects].some(({ found }) => found.length > 1)) return null;

  // A subject or teacher the timetable does not have (英文, 陳老師): the lesson that day may be another one.
  if (SUBJECT.test(text) || /老師|教師/.test(text.replace(`${TEACHER}老師`, ' '))) return null;

  const old = {};
  const moved = {};
  let end = -1;
  let side = old;
  let runs = 0;
  for (const { 0: raw, index, groups } of text.matchAll(WHEN)) {
    if (groups.leave || groups.move) continue;
    const before = text.slice(0, index);
    if (before.endsWith('大')) return null; // 大後天
    if (end < 0 || text.slice(end, index).trim()) { // words in between: a new group of day and time
      side = MOVED_TO.test(before) ? moved : old;
      if (side === moved) runs += 1;
    }
    end = index + raw.length;
    if (side === moved && NAMES_A_LESSON.test(text.slice(end))) return null;
    const kind = groups.hour ? 'time' : 'day';
    if (side[kind]) return null; // two old days: which one is meant is a guess
    side[kind] = groups;
  }
  if (runs > 1 || old.day?.next || UNREAD.test(text.replace(WHEN, ' ').replace(NOT_A_NUMBER, ' '))) return null;

  const date = old.day ? readDay(old.day, { monday: mondayOf(today), today }) : '';
  let newDate = '';
  if (moved.day) newDate = moved.day.next ? date && addDays(date, 1) : readDay(moved.day, { monday: mondayOf(date || today), today });
  const time = old.time ? readTime(old.time).value : '';
  const newTime = moved.time ? readTime(moved.time).value : '';
  if ((old.day && !date) || (moved.day && !newDate) || (old.time && !time) || (moved.time && !newTime)) return null;
  return {
    student: students.found[0]?.name ?? '', teacher: teachers.found[0]?.name ?? '', subject: subjects.found[0]?.name ?? '',
    date, time, newDate, newTime, newTeacher: NEW_TEACHER.test(text) && text.split(TEACHER).length === 2,
  };
}

/** Is the part each word plays certain too: which lesson is the old one, and who is the new teacher? The timetable has to agree. */
function rolesAreClear(intent, said, sentence, lessons, today) {
  const mine = lessons.filter((lesson) => letters(lesson.studentName) === letters(said.student));
  if (intent === 'reschedule') {
    // A lesson of this student already at the new place: the words may mean moving that one.
    const taken = mine.some((lesson) => lesson.date === (said.newDate || said.date) && (!said.newTime || hm(lesson.startTime) === said.newTime));
    return !taken && parseScheduleSentence(sentence, lessons, today).ok;
  }
  if (intent === 'substitute' && said.teacher) {
    return said.newTeacher && !mine.some((lesson) => lesson.date === said.date && letters(lesson.teacherName) === letters(said.teacher));
  }
  return true;
}

/**
 * The answer as one sentence for the rules, or ''. The model only chooses what kind of request it is, which the button asks
 * about; every name, day and time on the button is read from the director's words, and the answer has to say exactly the same.
 */
export function proposedSentence(asked, result, names, lessons, today) {
  const { intent } = result;
  const said = readWords(asked, names, lessons, today);
  if (!said) return '';
  const answer = {
    student: names.students[result.student], teacher: names.teachers[result.teacher], subject: names.subjects[result.subject],
    date: result.date, time: result.time, newDate: result.new_date, newTime: result.new_time,
  };
  const holds = HOLDS[intent] ?? [];
  if (Object.entries(answer).some(([part, value]) => letters(value) !== letters(said[part]) || (said[part] && !holds.includes(part)))) return '';
  const { leave, move } = mentionsLesson(asked);
  if ((leave && !['leave', 'leave-list'].includes(intent)) || (move && !['reschedule', 'substitute'].includes(intent))) return '';

  const { student, teacher, subject, date, time, newDate, newTime } = said;
  const lesson = join(student, day(date), time);
  const who = teacher && (teacher.endsWith('老師') ? teacher : `${teacher}老師`);
  let sentence = PAGES[intent] ?? '';
  if (intent === 'leave' && student && date) sentence = join(lesson, '請假');
  if (intent === 'reschedule' && student && date && (newDate || newTime)) sentence = join(lesson, '改', day(newDate), newTime);
  if (intent === 'substitute' && (student || date)) sentence = join(lesson, subject, who ? `換成${who}` : '換老師');
  if (intent === 'add-lesson' && (student || date)) sentence = join(lesson, subject, who, '找時段');
  if (!sentence || !rolesAreClear(intent, said, sentence, lessons, today)) return '';
  return letters(sentence) === letters(asked) ? '' : sentence; // the same words again would only go round in a circle
}
