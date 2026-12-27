import { getSubjectLabel } from './constants.js';
import { TOKEN, letters, plain, takeNames } from './scheduleSentence.js';

/**
 * #6468: the second reading. When the rules cannot read a sentence, the server may ask a model (docs/REF_ASSISTANT_MODEL.md),
 * and what comes back becomes one sentence the rules know, shown as a button. It never opens a window by itself.
 */
const LONGEST = 200; // the server's limit
// 「不」, 「每週」, 「連續三天」: the closed form has no place for these words, so a button would leave them out.
const UNSAFE = /[不沒無別勿甭莫未免每都]|取消|以後|之後|固定|連續|整[天日週周]|幾天|(?<![週周期拜])[一二兩三四五六七八九十\d]\s*天/;
const HARMLESS = /有沒有|能不能|可不可以|要不要|別的/g;

export const mayAskModel = (text) => text.length <= LONGEST && !UNSAFE.test(text.replace(HARMLESS, ''));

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

const count = (text) => {
  const tokens = [...plain(text).matchAll(TOKEN)].map(({ groups }) => groups);
  return { days: tokens.filter((token) => token.dow || token.rel || token.slash || token.month).length, times: tokens.filter((token) => token.hour).length };
};

const NEXT_DAY = /隔[天日]|翌日/g;
// A number the rules read as neither a day nor a time (一小時, 三堂, 十二月三十日) has no place on the button. 一下 is not a number.
const NUMBER = /[\d一二兩三四五六七八九十廿半]/;
const NOT_A_NUMBER = /一[下起直定些樣]/g;
const DAY_PART = /上午|早上|中午|下午|傍晚|晚上|[今明昨]晚/;

/** Does the button still say everything that was typed? It is the button's own words that count, not the fields the model filled in. */
function saysItAll(sentence, asked, names, lessons) {
  const [typed, kept] = [count(asked), count(sentence)];
  const text = plain(asked);
  const known = [...names.teachers, ...names.subjects].map(plain).filter(Boolean);
  const unread = known.reduce((rest, word) => rest.replaceAll(word, ' '), takeNames(text, lessons).rest).replace(TOKEN, ' ').replace(NOT_A_NUMBER, ' ');
  if (NUMBER.test(unread) || (DAY_PART.test(text) && !kept.times)) return false;
  if (kept.days < typed.days + (text.match(NEXT_DAY) ?? []).length || kept.times < typed.times) return false;
  const students = (words) => takeNames(plain(words), lessons).found.map(({ name }) => name);
  const [named, shown] = [students(asked), students(sentence)];
  if (named.length > 1 || (named.length && named[0] !== shown[0])) return false;
  return [...names.teachers, ...names.subjects].every((word) => !letters(word) || !letters(asked).includes(letters(word)) || letters(sentence).includes(letters(word)));
}

/** The answer as one sentence for the rules, or '' when it is not whole: nothing that was typed is ever dropped. */
export function proposedSentence(asked, result, names, lessons) {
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
  if (!sentence || !saysItAll(sentence, asked, names, lessons)) return '';
  return letters(sentence) === letters(asked) ? '' : sentence; // the same words again would only go round in a circle
}
