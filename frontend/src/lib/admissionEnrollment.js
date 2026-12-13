import { admissionAction, convertAdmissionTrial, getAdmissionInquiry } from '../api';

const validId = value => (typeof value === 'number' || typeof value === 'string')
  && /^[1-9]\d*$/.test(String(value)) && Number.isSafeInteger(Number(value));
const sameId = (left, right) => validId(left) && validId(right) && Number(left) === Number(right);

export async function enrollAdmission(token, inquiry, payload, isCurrent) {
  const { id, campus_id: campus, trial_student_class_id: trial } = inquiry;
  let course;
  try {
    const result = await convertAdmissionTrial(token, trial, { ...payload, admission_inquiry_id: id });
    if (!validId(result?.new_course?.id)) throw new Error('請重新整理，核對正式課程。');
    course = result.new_course.id;
    // Older servers link via the inquiry URL and do not return its ID.
    const legacy = result.admission_inquiry === undefined;
    const linked = legacy
      ? await admissionAction(token, id, 'enroll', { student_class_id: course })
      : result.admission_inquiry;
    if ((!legacy && !sameId(linked?.id, id)) || linked?.status !== 'enrolled'
      || !sameId(linked?.student_class_id, course)) {
      throw new Error('請重新整理，核對報名結果。');
    }
  } catch (error) {
    if (!isCurrent()) throw error;
    // A response can disappear after commit. Re-read once, never repeat the write.
    const saved = await getAdmissionInquiry(token, id).catch(() => null);
    if (sameId(saved?.id, id) && sameId(saved?.campus_id, campus)
      && sameId(saved?.trial_student_class_id, trial) && saved?.status === 'enrolled'
      && validId(saved?.enrolled_student_class_id)
      && (course === undefined || sameId(saved.enrolled_student_class_id, course))) return;
    if (!saved || error instanceof TypeError) throw new Error('尚無法核對報名結果，請重新整理後確認。');
    throw error;
  }
}
