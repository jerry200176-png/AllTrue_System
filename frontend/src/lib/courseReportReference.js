import { buildCourseFocusUrl } from './appNavigationHistory.js';

// An API ID may arrive as a string. Never coerce arrays, booleans or conflicting aliases.
function sameId(...ids) {
  return ids.every(id => (typeof id === 'number' || typeof id === 'string')
    && /^[1-9]\d*$/.test(id) && String(id) === String(ids[0]));
}

// #6189. Rooms can belong to a partner school. Use the student's campus for the contract.
export function courseReportReference(base, branchId, row, rows, sourceId) {
  if (!row?.student) return null;
  const { student } = row;
  const studentId = row.student_id ?? row.StudentID;
  const owner = student.CampusID ?? student.campus_id;
  if (!sameId(sourceId, row.id, row.ID ?? row.id)
    || !sameId(studentId, row.StudentID ?? studentId, student.id)
    || !sameId(branchId, owner, student.campus_id ?? owner)) return null;
  const matches = rows.filter(c => c.id === row.id);
  if (matches.length !== 1 || matches[0] !== row) return null;
  return buildCourseFocusUrl(base, { branchId, studentId, courseId: row.id });
}
