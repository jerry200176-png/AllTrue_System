import { getSubjectLabel } from './constants.js';

/** Prefer a course's persisted subject name when presenting its subject. */
export function getStudentCourseSubjectDisplayLabel(course) {
  const subjectName = typeof course?.subject_name === 'string' ? course.subject_name.trim() : '';
  if (subjectName === '自然') return subjectName;
  // Several configured names share a key. Use the key only when the name is absent.
  return getSubjectLabel(subjectName || course?.subject);
}
