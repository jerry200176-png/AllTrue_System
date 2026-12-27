import { addDays } from './calendarDateUtils.js';
import { SUBJECTS, getSubjectLabel } from './constants.js';
import { TOKEN, hm, letters, mondayOf, parseScheduleSentence, plain, readDay, readTime, takeNames } from './scheduleSentence.js';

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
// The words a button may leave out: they change neither who, when nor what. Any other word (前, 左右, 大概, 起, 英文,
// 一小時) refuses the button. A missing word only loses a button; never add one that bounds, doubts or repeats a day or time.
const SPARE = new RegExp([
  '身體不舒服', '身體欠佳', '不舒服', '來不了', '生病', '感冒', '發燒', '有事', '天氣差', '休息',
  '找時段', '調課', '補課', '加課', '代課', '上課', '頂一下', '幫忙', '找人', '交給', '找', '讓', '由', '頂', '補',
  '延後到', '延到', '提前到', '挪到', '搬到', '移到', '改到', '改成', '改為', '改給', '換成', '換給', '挪', '移', '改', '換',
  '可不可以', '能不能', '有沒有', '要不要', '可以', '別的', '麻煩', '謝謝', '一下', '老師', '同學', '學生',
  '那堂', '這堂', '那節', '這節', '堂', '節', '課', '幫', '我', '請', '想', '要', '得', '的', '嗎', '吧', '了', '呢', '啊', '喔', '啦',
].join('|'), 'g');
const PUNCTUATION = /[\s,。、.!?;:|\u0001]/g;
const allSpare = (text) => !text.replace(WHEN, '|').replace(SPARE, '|').replace(PUNCTUATION, '');

// What the words ask for. The button may only ask about that: 「要補課」 never becomes 「請假」.
const NEW_HAND = /代課|頂|換\s*老師|(?:[換改][成給由為]?|交給)\s*\u0001/g;
const REQUESTS = { move: /挪|移|搬|延|提前|調課|改|換/, leave: /請假|休息/, add: /補|加課|找時段/ };
const REASON = /不舒服|身體欠佳|來不了|生病|感冒|發燒/; // why someone stays away: a leave only when nothing else is asked
const ASKS = { leave: 'leave', 'leave-list': 'leave', reschedule: 'move', substitute: 'substitute', 'add-lesson': 'add' };

function requests(text) {
  const rest = text.replace(NEW_HAND, GAP);
  const found = Object.keys(REQUESTS).filter((name) => REQUESTS[name].test(rest));
  if (rest !== text) found.push('substitute');
  return !found.length && REASON.test(text) ? ['leave'] : found;
}

/**
 * What the director's own words say, read by the rules alone: { student, teacher, subject, date, time, newDate, newTime },
 * '' for what was not said, and what they ask for. null when any of it has no single meaning. The model's answer is not looked at here.
 */
function readWords(asked, names, lessons, today) {
  const list = (words) => words.map((studentName) => ({ studentName }));
  const students = takeNames(plain(asked), lessons, GAP);
  const teachers = takeNames(students.rest, list(names.teachers), TEACHER);
  const subjects = takeNames(teachers.rest, list([...names.subjects, ...SUBJECTS.map(({ label }) => label)]), GAP);
  const text = subjects.rest;
  if ([students, teachers, subjects].some(({ found }) => found.length > 1)) return null;

  const old = {};
  const moved = {};
  let end = -1;
  let side = old;
  let runs = 0;
  for (const { 0: raw, index, groups } of text.matchAll(WHEN)) {
    if (groups.leave || groups.move) continue;
    const before = text.slice(0, index);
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
  if (runs > 1 || old.day?.next || !allSpare(text)) return null;

  const date = old.day ? readDay(old.day, { monday: mondayOf(today), today }) : '';
  let newDate = '';
  if (moved.day) newDate = moved.day.next ? date && addDays(date, 1) : readDay(moved.day, { monday: mondayOf(date || today), today });
  const time = old.time ? readTime(old.time).value : '';
  const newTime = moved.time ? readTime(moved.time).value : '';
  if ((old.day && !date) || (moved.day && !newDate) || (old.time && !time) || (moved.time && !newTime)) return null;
  return {
    student: students.found[0]?.name ?? '', teacher: teachers.found[0]?.name ?? '', subject: subjects.found[0]?.name ?? '',
    date, time, newDate, newTime, newTeacher: NEW_TEACHER.test(text) && text.split(TEACHER).length === 2,
    requests: requests(text),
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
 * The answer as one sentence for the rules, or ''. The kind of request, every name, day and time on the button are read from
 * the director's words, and the answer has to say exactly the same. Words that ask for two things, or for none, give no button
 * that would touch a lesson.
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
  if (said.requests.length ? said.requests.length > 1 || said.requests[0] !== ASKS[intent] : HOLDS[intent]) return '';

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
