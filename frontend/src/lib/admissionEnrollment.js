import { admissionAction, convertAdmissionTrial, getAdmissionInquiry } from '../api';

const validId = value => /^[1-9]\d*$/.test(String(value)) && Number.isSafeInteger(Number(value));

export async function enrollAdmission(token, inquiry, payload, isCurrent) {
  const { id, campus_id: campus, trial_student_class_id: trial } = inquiry;
  try {
    const result = await convertAdmissionTrial(token, trial, { ...payload, admission_inquiry_id: id });
    const course = result?.new_course?.id;
    const linked = result?.admission_inquiry;
    if (!validId(course)) throw new Error('請重新整理，核對正式課程。');
    if (linked === undefined) {
      // Older servers need the second request. Bind it to the original inquiry even if the view changed.
      await admissionAction(token, id, 'enroll', { student_class_id: course });
    } else if (Number(linked?.id) !== Number(id) || linked?.status !== 'enrolled'
      || Number(linked?.student_class_id) !== Number(course)) {
      throw new Error('請重新整理，核對報名結果。');
    }
  } catch (error) {
    if (!isCurrent()) throw error;
    // A response can disappear after commit. Re-read once, never repeat the write.
    const saved = await getAdmissionInquiry(token, id).catch(() => null);
    if (Number(saved?.id) === Number(id) && Number(saved?.campus_id) === Number(campus)
      && Number(saved?.trial_student_class_id) === Number(trial) && saved?.status === 'enrolled'
      && validId(saved?.enrolled_student_class_id)) return;
    if (!saved || error instanceof TypeError) throw new Error('尚無法核對報名結果，請重新整理後確認。');
    throw error;
  }
}
