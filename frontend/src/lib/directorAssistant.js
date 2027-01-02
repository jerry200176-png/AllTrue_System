import { isAttendance, isSlotSearch, isTeacherChange, isTeacherLeave } from './assistantRequests.js';
import { mentionsLesson } from './scheduleSentence.js';

/**
 * #6468: what one sentence typed to the home-page assistant asks for. Rules only, no model.
 * `lesson` means the sentence is about one lesson: read the timetable, then parseScheduleSentence().
 */
export const ASSISTANT_EXAMPLES = ['王小明 下週三 請假', '王小明 下週三 換老師', '找下週能排的時段'];

const PAGES = [
  { word: /點名/, answer: '已打開點名。', open: { target: 'attendance' } },
  { word: /排課|課表/, answer: '已打開課表。', open: { target: 'calendar' } },
  { word: /帳單|繳費/, answer: '已打開帳單。', open: { target: 'tuition-collect' } },
];
const LEAVE_ONLY = /請假|家長|學生|有沒有|有人|誰|今天|明天|幫我|[請我要想看查的有嗎了\s?!,，。？！]/g;

export function readAssistantSentence(text) {
  const sentence = String(text ?? '').normalize('NFKC').trim();
  const { leave, move, day } = mentionsLesson(sentence);
  if (leave && !sentence.replace(LEAVE_ONLY, '')) return { kind: 'leave-list', answer: '家長請假都在這裡。' };
  if (leave && isTeacherLeave(sentence)) return { kind: 'teacher-leave' };
  if (!leave && isTeacherChange(sentence)) return { kind: 'teacher' };
  if (!leave && isSlotSearch(sentence)) return { kind: 'slots' };
  const pages = PAGES.filter(({ word }) => word.test(sentence));
  if (!leave && !move && isAttendance(sentence) && pages.every(({ open }) => open.target === 'attendance')) return { kind: 'attendance' };
  if (!leave && !(move && day)) {
    if (pages.length > 1) return { kind: 'unknown', answer: `一次只能做一件事。例如：點名` };
    if (pages.length) return { kind: 'open', answer: pages[0].answer, open: pages[0].open };
  }
  if (leave || move || day) return { kind: 'lesson' };
  // It may be a student's name on its own, or words only the model can place: both need the timetable's names.
  return { kind: 'unknown', maybeName: sentence.length > 1 && sentence.length <= 200, answer: `我會調課、請假、換老師、找時段、點名、開課表、開帳單。例如：${ASSISTANT_EXAMPLES[0]}` };
}

/** A sentence that opened nothing always ends in something to tap: its own example first, then the usual ones. */
export function offer(message) {
  const [, words, example = ''] = /^(.*?)(?:例如：(.*))?$/s.exec(message);
  const mine = /請假|改|點名/.test(example) ? [example] : [];
  const names = message.includes('「課表」') ? [...mine, '課表'] : [...new Set([...mine, ...ASSISTANT_EXAMPLES])].slice(0, 3);
  return [example && !mine.length ? message : words, { choices: names.map((name) => ({ name, sentence: name })) }];
}

export const askWhatFor = (name) => [`${name}要做什麼？`, { choices: ['下週三 請假', '換老師', '找時段'].map((what) => ({ name: what, sentence: `${name} ${what}` })) }];
