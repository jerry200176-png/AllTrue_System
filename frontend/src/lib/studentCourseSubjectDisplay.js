import { getSubjectLabel } from './constants.js';

/** Prefer a course's persisted subject name when presenting its subject. */
export function getStudentCourseSubjectDisplayLabel(course) {
  const subjectName = typeof course?.subject_name === 'string' ? course.subject_name.trim() : '';
  if (subjectName === '自然') return subjectName;
  // Several configured names share a key. Use the key only when the name is absent.
  const value = subjectName || course?.subject;
  if (typeof value !== 'string' && !Number.isFinite(value)) return '';
  const label = getSubjectLabel(value);
  // A custom name can also be an inherited property of the legacy lookup table.
  return typeof label === 'string' ? label : String(value);
}
