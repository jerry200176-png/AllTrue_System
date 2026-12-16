/** Resolve safe, existing records for task-first navigation. */
export function normalizeNavigationId(value) {
  const id = Number(value);
  return Number.isSafeInteger(id) && id > 0 ? id : null;
}
export function courseIdOf(row) {
  return normalizeNavigationId(row?.student_class_id ?? row?.student_course_id ?? row?.course_id ?? row?.class_id ?? row?.studentClassId ?? row?.id);
}

export function resolveTuitionFocusRow(rows = [], { studentId, courseId } = {}) {
  const sid = normalizeNavigationId(studentId);
  const cid = normalizeNavigationId(courseId);
  const list = Array.isArray(rows) ? rows : [];
  if (cid) {
    const exact = list.find((row) => {
      const matchCourse = courseIdOf(row) === cid
        || (Array.isArray(row?.member_class_ids) && row.member_class_ids.includes(cid))
        || (Array.isArray(row?.all_member_class_ids) && row.all_member_class_ids.includes(cid));
      return matchCourse && (!sid || normalizeNavigationId(row?.student_id) === sid);
    });
    if (exact) return exact;
  }
  if (sid) return list.find((row) => normalizeNavigationId(row?.student_id) === sid) || null;
  return null;
}

export function resolveCalendarFocusCourse(courses = [], { studentId, courseId } = {}) {
  const sid = normalizeNavigationId(studentId);
  const cid = normalizeNavigationId(courseId);
  const list = Array.isArray(courses) ? courses : [];
  if (studentId != null && studentId !== '' && !sid) return null;
  if (courseId != null && courseId !== '') {
    if (!cid) return null;
    return list.find((course) => courseIdOf(course) === cid && (!sid || normalizeNavigationId(course?.student_id) === sid)) || null;
  }
  if (sid) return list.find((course) => normalizeNavigationId(course?.student_id) === sid) || null;
  return null;
}
