// #4529 A follow-up (#571 lesson): an entry point's 未填 count and the learning page it opens use the same scope.

const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const isYmd = (v) => typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v);
const ids = (list) => [...new Set((list || []).map(Number).filter((id) => Number.isSafeInteger(id) && id > 0))];

/** The days the fill-rate report counts: today and the (days - 1) days before it (fallback when the report has no start/end). */
export function fillRateWindow(days, now = new Date()) {
  const start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - (Math.max(1, Number(days) || 1) - 1));
  return { startDate: ymd(start), endDate: ymd(now) };
}

/** 待補評量 from the student list: that student's courses by id, not a name search. */
export function studentUnfilledNav(student, courses) {
  return {
    target: 'learning',
    onlyUnfilled: true,
    studentClassIds: ids((courses || []).map((c) => c?.id)),
    label: String(student?.name || '').trim(),
  };
}

/**
 * App side: the learning-page target for an explicit 未填 request, or null (plain open).
 * A campus window is honoured only for the campus the page opens on; a mismatch drops it, never widens it.
 */
export function unfilledTargetFromNav(payload = {}, currentBranch = null) {
  if (payload.target !== 'learning' || payload.onlyUnfilled !== true) return null;
  const studentClassIds = ids(payload.studentClassIds);
  if (studentClassIds.length) return { studentClassIds, label: String(payload.label || '').trim(), startDate: '', endDate: '' };
  if (Number(payload.branchId) > 0 && Number(payload.branchId) === Number(currentBranch)
    && isYmd(payload.startDate) && isYmd(payload.endDate)) {
    return { studentClassIds: [], label: '', startDate: payload.startDate, endDate: payload.endDate };
  }
  return null;
}
