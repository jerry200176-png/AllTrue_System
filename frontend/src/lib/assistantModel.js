import { getSubjectLabel } from './constants.js';
import { TOKEN, letters, plain, takeNames } from './scheduleSentence.js';

/**
 * #6468: the second reading. When the rules cannot read a sentence, the server may ask a model (docs/REF_ASSISTANT_MODEL.md),
 * and what comes back becomes one sentence the rules know, shown as a button. It never opens a window by itself.
 */
const LONGEST = 200; // the server's limit
// 「不」, 「每週」: the closed form has no place for these words, so a button would leave them out.
const UNSAFE = /[不沒別勿未免每都]|取消|以後|之後|固定/;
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

/** The answer as one sentence for the rules, or '' when it is not whole: a day, a time or a student that was typed is never dropped. */
export function proposedSentence(asked, result, names, lessons) {
  const student = names.students[result.student] ?? '';
  const teacher = names.teachers[result.teacher] ?? '';
  const subject = names.subjects[result.subject] ?? '';
  const typed = [...plain(asked).matchAll(TOKEN)].map(({ groups }) => groups);
  const days = typed.filter((token) => token.dow || token.rel || token.slash || token.month).length;
  const times = typed.filter((token) => token.hour).length;
  if ([result.date, result.new_date].filter(Boolean).length < days || [result.time, result.new_time].filter(Boolean).length < times) return '';
  const named = takeNames(plain(asked), lessons).found.map(({ name }) => name);
  if (named.length > 1 || (named.length && named[0] !== student)) return '';

  const lesson = join(student, day(result.date), result.time);
  const who = teacher && (teacher.endsWith('老師') ? teacher : `${teacher}老師`);
  let sentence = PAGES[result.intent] ?? '';
  if (result.intent === 'leave' && student && result.date) sentence = join(lesson, '請假');
  if (result.intent === 'reschedule' && student && result.date && (result.new_date || result.new_time)) sentence = join(lesson, '改', day(result.new_date), result.new_time);
  if (result.intent === 'substitute' && (student || result.date)) sentence = join(lesson, subject, who ? `換成${who}` : '換老師');
  if (result.intent === 'add-lesson' && (student || result.date)) sentence = join(lesson, subject, who, '找時段');
  return letters(sentence) === letters(asked) ? '' : sentence; // the same words again would only go round in a circle
}
