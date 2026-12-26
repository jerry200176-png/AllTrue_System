import { ymdInTaipei } from '@/lib/sessionDates.js';
import { ref, computed } from 'vue';
import {
  dayLabel,
  normalizeTimeTo30,
  computeEndTime,
} from '../../lib/calendarFormat.js';
import {
  formatRescheduleSuccessMessage,
  rescheduleReceipt,
  formatRescheduleFailure,
} from '../../lib/scheduleDisplay.js';
import { captureRequestScope } from '../../lib/requestScope.js';
import { commitReschedule } from '../../lib/rescheduleApi.js';
import { buildReschedulePreview } from '../../lib/reschedulePreview.js';

export function findExactRescheduleAnchor(exceptions, courseId, date, startTime) {
  const startHm = String(startTime || '').slice(0, 5);
  return (exceptions || []).find((ex) =>
    ex.status === 'rescheduled'
    && String(ex.student_course_id) === String(courseId)
    && ex.schedule_date === date
    && String(ex.start_time || '').slice(0, 5) === startHm,
  ) || null;
}

/** #740 Step 7b2b：調課 modal + submit（拖曳 handler 留 SmartCalendar） */
export function useCalendarReschedule({
  branchId,
  showModal,
  modalForm,
  editingCourseId,
  loadCourses,
  getToken,
  allStudents,
  getSubjectLabel,
  lessonDisplay,
  courses,
  sessionDatesByCourseId,
  exceptions,
  onCommitted,
}) {
  const showRescheduleModal = ref(false);
  const rescheduleSubmitting = ref(false);
  const rescheduleError = ref('');
  const rescheduleForm = ref({
    student_id: '', subject: '', course_id: '',
    original_day: 1, original_start: '', original_end: '',
    new_date: '', new_day_of_week: 1, new_start: '', new_end: '',
    teacher_id: '', class_type: '', duration_hours: 2,
  });

  const onRescheduleNewStartChange = () => {
    rescheduleError.value = '';
    if (!rescheduleForm.value.lesson_change) rescheduleForm.value.new_start = normalizeTimeTo30(rescheduleForm.value.new_start);
    rescheduleForm.value.new_end = computeEndTime(rescheduleForm.value.new_start, rescheduleForm.value.duration_hours);
  };
  const computedRescheduleNewEnd = computed(() =>
    computeEndTime(rescheduleForm.value.new_start, rescheduleForm.value.duration_hours),
  );
  const reschedulePreview = computed(() => buildReschedulePreview({
    courses: courses?.value || [],
    currentCourseId: rescheduleForm.value.course_id,
    studentId: rescheduleForm.value.student_id,
    teacherId: rescheduleForm.value.teacher_id,
    targetDate: rescheduleForm.value.new_date,
    startTime: rescheduleForm.value.new_start,
    endTime: computedRescheduleNewEnd.value,
    classType: rescheduleForm.value.class_type,
    sessionDatesByCourseId: sessionDatesByCourseId?.value || {},
    exceptions: exceptions?.value || [],
  }));

  // A drag and a click both bind the dialog to the visit that created it.
  // Retrying after changing campus must never grant a fresh scope to old data.
  let currentVisit = () => false;
  const beginReschedule = (form) => {
    const current = captureRequestScope();
    const campus = Number(branchId.value ?? branchId);
    currentVisit = () => current() && Number(branchId.value ?? branchId) === campus;
    rescheduleError.value = '';
    rescheduleForm.value = form;
    showRescheduleModal.value = true;
  };

  const openRescheduleModal = () => {
    const exactDate = modalForm.value.action_date || ymdInTaipei();
    const newStart = normalizeTimeTo30(modalForm.value.start_time);
    const dur = modalForm.value.duration_hours || 2;
    beginReschedule({
      student_id: modalForm.value.student_id,
      subject: modalForm.value.subject,
      course_id: editingCourseId.value,
      original_day: modalForm.value.day_of_week,
      original_start: modalForm.value.start_time,
      original_end: modalForm.value.end_time,
      original_date: exactDate,
      new_date: exactDate,
      new_day_of_week: modalForm.value.day_of_week,
      new_start: newStart,
      new_end: computeEndTime(newStart, dur),
      teacher_id: modalForm.value.teacher_id,
      class_type: modalForm.value.class_type,
      duration_hours: dur,
    });
    showModal.value = false;
  };


  const submitReschedule = async (onUnknown) => {
    if (!showRescheduleModal.value || rescheduleSubmitting.value) return;
    const current = currentVisit;
    if (!current()) {
      showRescheduleModal.value = false;
      return;
    }
    if (!rescheduleForm.value.new_date) {
      rescheduleError.value = '請選擇新日期';
      return;
    }
    const bid = Number(branchId.value ?? branchId) || 0;
    if (!bid) {
      rescheduleError.value = '請先選擇分校';
      return;
    }
    // The preview only has a partial client-side projection of date-level
    // occupancy.  In particular, a leave row can arrive after the course
    // list/session projection or use a shape the preview cannot reconcile.
    // Keep it as a warning; the atomic API is the authority and will reject a
    // genuine conflict without changing data.
    const submitted = rescheduleForm.value;
    const owns = () => current() && showRescheduleModal.value && rescheduleForm.value === submitted;
    const newEnd = computeEndTime(submitted.new_start, submitted.duration_hours);
    rescheduleError.value = '';
    rescheduleSubmitting.value = true;

    try {
      // The dialog may be reopened while waiting for a token or refreshing.
      // Build both the receipt and the wire payload from the confirmed lesson.
      const payload = {
        student_class_id: submitted.course_id,
        old_date: submitted.original_date,
        old_start_time: submitted.original_start,
        new_date: submitted.new_date,
        start_time: submitted.lesson_change ? submitted.new_start : normalizeTimeTo30(submitted.new_start),
        end_time: newEnd,
        subject: submitted.subject || null,
      };
      const receipt = formatRescheduleSuccessMessage({
        studentName: rescheduleDisplay.value.studentName,
        subject: rescheduleDisplay.value.subjectLabel,
        originalDate: payload.old_date,
        originalStart: payload.old_start_time,
        originalEnd: submitted.original_end,
        newDate: payload.new_date,
        newStart: payload.start_time,
        newEnd,
      });
      const token = await getToken();
      if (!owns()) return;
      const result = await commitReschedule({ token, payload });
      onCommitted?.(submitted);
      if (!owns()) return;
      showRescheduleModal.value = false;
      await loadCourses();
      if (!current()) return;
      alert(rescheduleReceipt(receipt, result));
      return result.committed;
    } catch (error) {
      if (!owns()) return;
      if (error?.uncertain && typeof onUnknown === 'function') return onUnknown();
      rescheduleError.value = formatRescheduleFailure(error);
    } finally {
      if (!current() && rescheduleForm.value === submitted) showRescheduleModal.value = false;
      rescheduleSubmitting.value = false;
    }
  };

  const rescheduleDisplay = computed(() => {
    const form = rescheduleForm.value;
    const lesson = lessonDisplay?.(form.subject, form, form.course_id);
    return {
      studentName: lesson?.studentName || allStudents.value.find(s => s.id === form.student_id)?.name || '—',
      subjectLabel: lesson?.subjectLabel ?? getSubjectLabel(form.subject, form),
      originalSlot: `${dayLabel(form.original_day)} ${form.original_start}~${form.original_end}`,
    };
  });

  return {
    showRescheduleModal,
    rescheduleForm,
    rescheduleDisplay,
    computedRescheduleNewEnd,
    reschedulePreview,
    rescheduleSubmitting,
    rescheduleError,
    onRescheduleNewStartChange,
    beginReschedule,
    openRescheduleModal,
    submitReschedule,
  };
}
