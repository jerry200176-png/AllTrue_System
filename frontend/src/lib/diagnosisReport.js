// #6225 v3 學習診斷報告: plain text from records staff already wrote. Nothing is stored or sent; the reader edits and copies it.
// A gap is written 「下次課確認」. A score is reported as a score and never turned into a guess about what the child cannot do.
import { scoreCell } from './examTranscript.js';

export const ASK = '這類題目學生能自己起手，還是需要提示？';
export const ANSWERS = { own: '題目能自己起手。', hint: '題目需要提示才能起手。', skip: '能不能自己起手：下次課確認。' };
const LATER = '下次課確認。';
const DROPPED = ['rejected', 'changes_requested']; // sent back by the director: not settled enough to tell a parent

const line = (s) => String(s || '').replace(/\s+/g, ' ').trim();
const md = (ymd) => String(ymd || '').slice(5, 10).replace('-', '/');
const points = (row) => { const c = scoreCell(row); return /^[\d.]+$/.test(c) ? `${c} 分` : c; };

/** Newest lesson notes that count, newest first. */
export const usableLessons = (rows) => (rows || []).filter((r) => r.type === 'evaluation' && r.session_status !== 'cancelled' && !DROPPED.includes(r.approval_status));
const newest = (rows, field) => rows.find((r) => line(r[field]));

/** Only asked when no record says how the child works; a low score alone is no reason to guess. */
export const needsAnswer = ({ lessons, mastered, notYet }) => !mastered.length && !notYet.length && !newest(usableLessons(lessons), 'stuck_points');

/** exams: this subject's 段考 rows, newest first. nextUnits: titles of the plan's next unfinished units. */
export function buildReport({ studentName, subject, today, exams = [], lessons = [], mastered = [], notYet = [], nextUnits = [], nextExam = null, answer = '' }) {
  const rows = usableLessons(lessons), sat = exams.filter((e) => e.is_absent || e.score != null);
  const stuck = newest(rows, 'stuck_points'), remedy = newest(rows, 'remedy'), check = newest(rows, 'next_check'), progress = newest(rows, 'progress');
  const seen = [
    sat[0] && `段考：${sat[0].title} ${points(sat[0])}${sat[1] ? `，上一次 ${sat[1].title} ${points(sat[1])}` : ''}。`,
    mastered.length && `已經能獨立完成：${mastered.slice(0, 3).map((c) => line(c.text)).join('、')}。`,
    notYet.length && `還在練：${notYet.slice(0, 3).map((c) => line(c.text)).join('、')}。`,
    stuck && `${md(stuck.date)} 上課時卡在：${line(stuck.stuck_points)}`,
    !stuck && progress && `${md(progress.date)} 上課進度：${line(progress.progress)}`,
    ANSWERS[answer],
  ].filter(Boolean);
  const teach = [
    remedy && line(remedy.remedy),
    nextUnits.length && `接下來的進度：${nextUnits.slice(0, 3).join('、')}。`,
  ].filter(Boolean);
  const verify = [
    check && `下次課驗收：${line(check.next_check)}`,
    nextExam && `${nextExam.label}（${md(nextExam.start_date)}）前再看一次。`,
  ].filter(Boolean);
  const section = (title, list) => [title, ...(list.length ? list : [LATER]).map((x) => `・${x}`)].join('\n');

  return [`${line(studentName)}｜${subject} 學習診斷（${today}）`, section('一、目前觀察到什麼', seen),
    section('二、接下來怎麼教', teach), section('三、怎麼確認孩子會了', verify)].join('\n\n');
}
