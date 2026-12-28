import { getSubjectLabel } from './constants.js';

const held = new Set(['scheduled', 'rescheduled', 'leave_requested']);
const positive = value => (typeof value === 'number' || (typeof value === 'string' && /^[1-9]\d*$/.test(value)))
  && Number.isSafeInteger(Number(value)) && Number(value) > 0;
const numberId = value => positive(value) ? Number(value) : null;
const student = row => numberId(row?.student_id ?? row?.StudentID);
const pool = row => numberId(row?.PackageID ?? row?.package_id);
// In the authorized student-classes list, branch_id describes the room. A shared site
// can lend a room to a student whose billing campus (student.CampusID) is different.
function inBranch(row, branch) {
  if (row.student?.id != null && numberId(row.student.id) !== student(row)) return false;
  const owners = [row.student?.CampusID, row.student?.campus_id, row.student_campus_id, row.campus_id]
    .filter(id => id != null);
  if (owners.length) return owners.every(id => numberId(id) === branch);
  return row.branch_id == null || numberId(row.branch_id) === branch;
}
const active = row => positive(row?.id) && !row._noncanonical && row.is_active_course === true
  && (row.Stop == null || row.Stop === false || row.Stop === 0 || row.Stop === '0')
  && row.status !== 'inactive' && !row.closed_reason;

export function sharedCourses({ source, courses, branchId }) {
  const branch = numberId(branchId);
  if (!branch || !active(source) || !inBranch(source, branch) || !student(source) || !pool(source)
    || !Array.isArray(courses)) return [];
  const matching = courses.filter(c => active(c) && inBranch(c, branch)
    && student(c) === student(source) && pool(c) === pool(source));
  if (!matching.some(c => Number(c.id) === Number(source.id))) return [];
  return matching;
}

// Only the server knows how many slots count against a shared pool.
export function bookingReviewLinks({ source, courses, rows, branchId, today }) {
  const branch = numberId(branchId);
  return sharedCourses({ source, courses, branchId }).map(c => {
    const sessions = rows?.[c.id];
    const next = (Array.isArray(sessions) ? sessions : [])
      .filter(s => s && !s.isProjected && s.kind !== 'projected' && held.has(s.status)
        && typeof s.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(s.date) && s.date >= today
        && (s.studentId == null || numberId(s.studentId) === student(c))
        && (s.studentClassId == null || numberId(s.studentClassId) === Number(c.id))
        && (s.branchId == null || numberId(s.branchId) === branch))
      .sort((a, b) => a.date.localeCompare(b.date) || String(a.startTime || '').localeCompare(String(b.startTime || '')))[0];
    return { courseId: Number(c.id), subject: getSubjectLabel(c.subject_name || c.subject) || '課程',
      date: next?.date || '', time: String(next?.startTime || '').slice(0, 5) };
  }).sort((a, b) => (a.date || 'z').localeCompare(b.date || 'z') || a.time.localeCompare(b.time));
}

export function packageBookingAdvice(result) {
  if (result?.can_add !== false || result.error_code !== 'PACKAGE_LIMIT') return null;
  const { remaining_sessions: left, future_planned_sessions: booked } = result;
  if (![left, booked].every(n => Number.isSafeInteger(n) && n >= 0)) return null;
  if (!left) return { headline: '共用方案的堂數已用完', next: '要再加一堂，請先確認續課。', review: false };
  return {
    headline: `共用方案還有 ${left} 堂，已排 ${booked} 堂`,
    next: booked >= left ? '要調課或換老師，請先找到原本那堂課。要多上一堂，再確認是否續課。'
      : '請先核對已排和未點名的課堂。確認堂數後再排課。',
    review: true,
  };
}
