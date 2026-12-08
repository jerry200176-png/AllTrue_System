import { ymdInTaipei } from './sessionDates';

// In-app #420: filter the 段考 score-entry rows by student name or number so a
// director can find one student without scrolling the whole round.
export function filterExamStudents(rows, query) {
  const list = Array.isArray(rows) ? rows : [];
  const needle = String(query ?? '').trim().toLowerCase();
  if (!needle) return list;
  return list.filter((row) => {
    const name = String(row?.student_name ?? '').toLowerCase();
    const number = String(row?.student_id ?? '');
    return name.includes(needle) || number === needle;
  });
}

// Directors may enter scores on published and closed rounds (the API rejects
// drafts); teachers only while the round is published and the entry deadline
// (a YYYY-MM-DD day, inclusive) has not passed.
export function canEditExamRound(round, isDirector, now = new Date()) {
  const status = round?.status;
  if (isDirector) return status === 'published' || status === 'closed';
  if (status !== 'published') return false;
  const deadline = round?.entry_deadline;
  if (!deadline) return true;
  const today = typeof now === 'string' ? now : ymdInTaipei(now);
  return today <= String(deadline).slice(0, 10);
}

export function examRoundDisplayStatus(round, now) {
  return round?.status === 'published' && !canEditExamRound(round, false, now) ? 'expired' : round?.status;
}

export function examRoundActionLabel(round, isDirector, now) {
  if (!canEditExamRound(round, isDirector, now)) return '查看';
  return round.status === 'published' ? '登分' : '查看／登分';
}
