// #6225 v3 學習診斷報告: plain text from records staff already wrote. Nothing is stored or sent; the reader edits and copies it.
// Only approved evaluations are used (the parent portal's rule), over all dates. A gap is written 「下次課確認」. A score is
// reported as a score and never turned into a guess about what the child cannot do.
import { examKind, scoreCell } from './examTranscript.js';

export const ASK = '遇到新題目，學生能自己起手，還是需要提示？';
export const ANSWERS = { own: '遇到新題目能自己起手。', hint: '遇到新題目需要提示才能起手。', skip: '遇到新題目能不能自己起手：下次課確認。' };
const LATER = '下次課確認。';
const RESULTS = ['independent', 'hinted', 'not_yet'];
const SENT_BACK = ['rejected', 'changes_requested'];

const line = (s) => String(s || '').replace(/\s+/g, ' ').trim();
const newestFirst = (a, b) => b.date.localeCompare(a.date) || String(b.start_time || '').localeCompare(String(a.start_time || '')) || b.id - a.id;
const points = (row) => { const c = scoreCell(row); return /^[\d.]+$/.test(c) ? `${c} 分` : c; };

/** Graded checks, newest first (same day: later lesson wins). Cancelled lessons and records the director sent back never count. */
export function gradedChecks(items) {
  return (items || []).filter((r) => r.type === 'evaluation' && RESULTS.includes(r.check_result) && r.check_of_record_id
    && r.session_status !== 'cancelled' && !SENT_BACK.includes(r.approval_status) && line(r.checked_text))
    .map((r) => ({ id: r.id, course: r.course_id, subject: r.subject, date: r.date, start_time: r.start_time, result: r.check_result, source: r.check_of_record_id,
      text: String(r.checked_text).trim(), remedy: String(r.checked_remedy || '').trim() }))
    .sort(newestFirst);
}
/** The latest result per check text decides mastered or not yet. */
export function latestPerCheck(checks) {
  const seen = new Set();
  return checks.filter((c) => { const k = `${c.course}|${c.text}`; return !seen.has(k) && seen.add(k); });
}

/** Older plan responses lack a subject. Only infer it from a course with one unambiguous subject. */
export function plansForSubject(plans, items, subject) {
  if (!subject) return plans;
  const subjects = new Map();
  for (const item of items || []) {
    const course = Number(item.course_id);
    if (!course || !item.subject) continue;
    if (!subjects.has(course)) subjects.set(course, item.subject);
    else if (subjects.get(course) !== item.subject) subjects.set(course, null);
  }
  return plans.filter(p => (p.course_subject || subjects.get(Number(p.student_class_id))) === subject);
}

function read({ items, subject }) {
  const rows = (items || []).filter((r) => r.subject === subject);
  const lessons = rows.filter((r) => r.type === 'evaluation' && r.approval_status === 'approved' && r.session_status !== 'cancelled').sort(newestFirst);
  const checks = gradedChecks(lessons), latest = latestPerCheck(checks);
  const found = lessons.find((r) => line(r.stuck_points) || line(r.remedy) || line(r.next_check));
  const question = String(found?.next_check || '').trim();
  const grades = checks.filter((c) => c.source === found?.id);
  // Grading saves the original wording. A replacement needs its own result, but clearing a check must not revive a settled note.
  const settled = question
    ? grades.find((c) => c.text === question)?.result === 'independent'
    : grades.some((c) => c.result === 'independent');
  const note = settled ? null : found;
  const exams = rows.filter((r) => r.type === 'exam_score' && examKind(r.title) === '段考' && (r.is_absent || r.score != null)).sort(newestFirst);
  return { lessons, latest, note, exam: exams[0], before: exams.find((e) => e.round_id !== exams[0].round_id && e.exam_subject === exams[0].exam_subject) };
}

/** Written evaluations still waiting for the director: left out, so the reader is told. Blank ones made in advance do not count. */
export const pendingCount = ({ items, subject }) => (items || []).filter((r) => r.type === 'evaluation' && r.subject === subject && r.approval_status === 'pending'
  && r.session_status !== 'cancelled' && [r.progress, r.stuck_points, r.remedy, r.next_check, r.check_result].some(line)).length;

/** Only asked when no record says how the child works; a low score alone is no reason to guess. */
export const needsAnswer = (source) => { const { latest, note } = read(source); return !latest.length && !line(note?.stuck_points); };

/** source: { studentName, subject, today, items, plans, nextExam } as the student file already holds them. */
export function buildReport({ answer = '', ...source }) {
  const { studentName, subject, today, plans = [], nextExam = null } = source;
  const { lessons, latest, note, exam, before } = read(source);
  const day = (ymd) => String(ymd || '').slice(String(ymd).slice(0, 4) === today.slice(0, 4) ? 5 : 0, 10).replaceAll('-', '/');
  const named = (ok) => latest.filter((c) => (c.result === 'independent') === ok).slice(0, 3).map((c) => line(c.text)).join('、');
  const progress = lessons.find((r) => line(r.progress));
  const units = plansForSubject(plans, source.items, subject).filter(p => p.status !== 'archived')
    .flatMap((p) => [...(p.units || [])].sort((x, y) => x.sort_order - y.sort_order).filter((u) => !u.completed_at).map((u) => line(u.title)));

  const seen = [
    exam && `${exam.exam_subject && exam.exam_subject !== subject ? `段考（${exam.exam_subject}）` : '段考'}：${exam.title} ${points(exam)}${before ? `，上一次 ${before.title} ${points(before)}` : ''}。`,
    named(true) && `已經能獨立完成：${named(true)}。`,
    named(false) && `還在練：${named(false)}。`,
    line(note?.stuck_points) && `${day(note.date)} 上課時卡在：${line(note.stuck_points)}`,
    !line(note?.stuck_points) && progress && `${day(progress.date)} 上課進度：${line(progress.progress)}`,
    ANSWERS[answer],
  ];
  const teach = [
    line(note?.remedy) && `延續 ${day(note.date)} 的做法：${line(note.remedy)}`,
    units.length && `接下來的進度：${units.slice(0, 3).join('、')}。`,
  ];
  const verify = [
    line(note?.next_check) && `下次課驗收：${line(note.next_check)}`,
    nextExam && nextExam.start_date > today && `${nextExam.label}（${day(nextExam.start_date)}）前再看一次。`,
  ];
  const section = (title, list) => { const kept = list.filter(Boolean); return [title, ...(kept.length ? kept : [LATER]).map((x) => `・${x}`)].join('\n'); };

  return [`${line(studentName)}｜${subject} 學習診斷（${today}）`, section('一、目前觀察到什麼', seen),
    section('二、接下來怎麼教', teach), section('三、怎麼確認孩子會了', verify)].join('\n\n');
}
