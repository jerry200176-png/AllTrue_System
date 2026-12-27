import { addDays } from './calendarDateUtils.js';
import { getSubjectLabel } from './constants.js';
import { TOKEN, letters, mondayOf, plain, readDay, readTime, takeNames } from './scheduleSentence.js';

/**
 * #6468: the second reading. When the rules cannot read a sentence, the server may ask a model (docs/REF_ASSISTANT_MODEL.md),
 * and what comes back becomes one sentence the rules know, shown as a button. It never opens a window by itself.
 */
const LONGEST = 200; // the server's limit
// 「不」, 「每週」, 「連續三天」, 「和某某」: the closed form has no place for these words, so a button would leave them out.
// No lookbehind in these patterns: Safari before 16.4 cannot parse it and the page would not load.
const UNSAFE = /[不沒無別勿甭莫未免每都]|取消|以後|之後|固定|連續|整[天日週周]|幾天|[一二兩三四五六七八九十\d]\s*天|[和跟與及、]/;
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
const day = (ymd) => (ymd ? `${Number(ymd.slice(5, 7))}/${Number(ymd.slice(8, 10))}` : '');
const join = (...parts) => parts.filter(Boolean).join(' ');

const DAY_OR_TIME = new RegExp(`${TOKEN.source}|(?<next>隔[天日]|翌日)`, 'g');
const OTHER_YEAR = /[去今明後]年/;

/**
 * The days and times of a sentence as real values, in the order they are said: ['2026-12-30', '18:00']. The rules' own
 * reading, so 週五 after 下週三 is that same week. null when one of them has no single meaning (6點, a year).
 */
function daysAndTimes(text, today) {
  if (OTHER_YEAR.test(text)) return null;
  const said = [];
  let last = '';
  for (const { groups } of plain(text).matchAll(DAY_OR_TIME)) {
    if (groups.leave || groups.move) continue;
    if (groups.hour) said.push(readTime(groups).value);
    else {
      last = groups.next ? last && addDays(last, 1) : readDay(groups, { monday: mondayOf(last || today), today });
      said.push(last);
    }
  }
  return said.every(Boolean) ? said : null;
}

// A number the rules read as neither a day nor a time (一小時, 三堂, 十二月三十日) has no place on the button. 一下 is not a number.
const NUMBER = /[\d一二兩三四五六七八九十廿半]/;
const NOT_A_NUMBER = /一[下起直定些樣]/g;
const DAY_PART = /上午|早上|中午|下午|傍晚|晚上|[今明昨]晚/;

/** Does the button still say everything that was typed? It is the button's own words that count, not the fields the model filled in. */
function saysItAll(sentence, asked, names, lessons, today) {
  const [typed, kept] = [daysAndTimes(asked, today), daysAndTimes(sentence, today)];
  if (!typed || !kept || typed.join() !== kept.join()) return false; // the same values in the same order: which day is the old one is never swapped
  const text = plain(asked);
  const known = [...names.teachers, ...names.subjects].map(plain).filter(Boolean);
  const unread = known.reduce((rest, word) => rest.replaceAll(word, ' '), takeNames(text, lessons).rest).replace(TOKEN, ' ').replace(NOT_A_NUMBER, ' ');
  if (NUMBER.test(unread) || DAY_PART.test(unread)) return false;
  const students = (words) => takeNames(plain(words), lessons).found.map(({ name }) => name);
  const [named, shown] = [students(asked), students(sentence)];
  if (named.length > 1 || (named.length && named[0] !== shown[0])) return false;
  return [...names.teachers, ...names.subjects].every((word) => !letters(word) || !letters(asked).includes(letters(word)) || letters(sentence).includes(letters(word)));
}

/** The answer as one sentence for the rules, or '' when it is not whole: nothing that was typed is ever dropped. */
export function proposedSentence(asked, result, names, lessons, today) {
  const student = names.students[result.student] ?? '';
  const teacher = names.teachers[result.teacher] ?? '';
  const subject = names.subjects[result.subject] ?? '';
  const lesson = join(student, day(result.date), result.time);
  const who = teacher && (teacher.endsWith('老師') ? teacher : `${teacher}老師`);
  let sentence = PAGES[result.intent] ?? '';
  if (result.intent === 'leave' && student && result.date) sentence = join(lesson, '請假');
  if (result.intent === 'reschedule' && student && result.date && (result.new_date || result.new_time)) sentence = join(lesson, '改', day(result.new_date), result.new_time);
  if (result.intent === 'substitute' && (student || result.date)) sentence = join(lesson, subject, who ? `換成${who}` : '換老師');
  if (result.intent === 'add-lesson' && (student || result.date)) sentence = join(lesson, subject, who, '找時段');
  if (!sentence || !saysItAll(sentence, asked, names, lessons, today)) return '';
  return letters(sentence) === letters(asked) ? '' : sentence; // the same words again would only go round in a circle
}
