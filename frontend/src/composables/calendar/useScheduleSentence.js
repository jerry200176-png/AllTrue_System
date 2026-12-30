import { getCurrentInstance, onDeactivated, onScopeDispose, watch } from 'vue';
import { normalizeTimeTo30 } from '../../lib/calendarFormat.js';
import { courseIdOf } from '../../lib/workflowNavigationContext.js';
import { lessonKey } from '../../lib/lessonKey.js';

export const WAIT_MS = 15000; // a timetable that never loads must not leave the director waiting
const DAYS = [1, 2, 3, 4, 5, 6, 7];

/**
 * #6468: the home-page assistant hands over one action ({ intent, branchId, courseId, date, startTime, newDate, newStart,
 * isCurrent, report }). Once the calendar shows that week, open the lesson the way a card click does, with the usual dialog
 * filled in. Only rows read after the hand-off count, and only the exact lesson that was asked about. Used once (App drops it when the calendar is left first); nothing is saved here.
 * It always ends in a dialog or in one sentence from `tell`. `report` hears how it ended; call `committed(form, saved)` when a
 * dialog's change is saved; `saved` is what was sent, for a dialog whose form does not hold all of it.
 */
export function useScheduleSentence({
  action, branchId, clearAction, calendarLoading, lastCalendarFetch, filterTeacherId, filteredCourses, dateOfDow, isCancelled, tell,
  showModal, findSessionRow, selectLesson, openLeaveModal, openRescheduleModal, rescheduleForm, onRescheduleNewStartChange,
  showLeaveModal, leaveForm, showRescheduleModal, modalForm, openSubstituteV2Modal, showSubstituteV2Modal, substituteV2Context,
  openExtraLesson, showExtraModal, extraForm, openNewCourse, openTeacherLeaveBatch, showTeacherLeaveBatchModal, teacherLeavePrefill, peopleLoaded,
}) {
  let waiting = null; // the action being placed
  let pending = false; // it has neither opened a dialog nor said why not
  let timer = null;
  let staleFetch = null; // what the kept-alive page already had when the action arrived
  let opened = null; // the dialog this opened and nobody closed yet: { wanted, show }
  const byForm = new WeakMap(); // every form this filled in, until it is saved: a save may answer long after the dialog is gone

  const letGo = () => {
    opened?.wanted.report?.('cancelled');
    opened = null;
  };
  /** Opens the dialog for this sentence. It may refuse while an earlier save is running: then the old form is still there. */
  const openDialog = (wanted, open, show, form) => {
    const before = form.value;
    open();
    if (form.value === before) {
      wanted.report?.('not_opened');
      return false;
    }
    letGo(); // the last sentence's dialog, if it was still open
    opened = { wanted, show };
    byForm.set(form.value, wanted);
    return true;
  };
  watch([showLeaveModal, showRescheduleModal, showSubstituteV2Modal, showExtraModal, showTeacherLeaveBatchModal], () => { if (opened && !opened.show.value) letGo(); }, { flush: 'sync' });
  /** The form object tells this dialog from one the director opened by hand later. */
  const committed = (form, saved = {}) => {
    const wanted = byForm.get(form);
    if (!wanted) return;
    byForm.delete(form);
    if (opened?.wanted === wanted) opened = null;
    const asAsked = wanted.intent === 'teacher-leave' ? Number(saved.teacher_id) === wanted.teacherId && saved.date_start === wanted.date && saved.date_end === wanted.dateEnd
      : wanted.intent === 'leave' ? form.schedule_date === wanted.date
      : wanted.intent === 'substitute' ? !saved.new_date && (!wanted.newTeacherId || Number(saved.substitute_teacher_id) === Number(wanted.newTeacherId))
      : wanted.intent === 'add-lesson' ? saved.session_date === wanted.newDate && saved.start_time === wanted.newStart
        && saved.duration_minutes === wanted.minutes && Number(saved.teacher_id) === Number(wanted.newTeacherId)
      : form.new_date === wanted.newDate && normalizeTimeTo30(form.new_start) === wanted.newStart;
    wanted.report?.(asAsked ? 'confirmed' : 'changed');
  };

  /** Left, replaced or cleared before it was placed. Says nothing on screen. */
  const abandon = () => {
    clearTimeout(timer);
    if (pending) waiting.report?.('not_opened');
    pending = false;
  };
  const finish = (message) => {
    clearTimeout(timer);
    pending = false;
    if (message) action.value?.report?.('not_opened');
    clearAction();
    if (message) tell(message);
  };
  onScopeDispose(() => { abandon(); letGo(); }); // a campus switch destroys the page with its dialog open
  if (getCurrentInstance()) onDeactivated(abandon); // a kept-alive page does not see App drop the action

  const openFromSentence = (wanted, lesson) => {
    const { intent, date, newDate, newStart, newTeacherId, minutes, report } = wanted;
    selectLesson(lesson, date);
    if (!showModal.value) { // the card click refused this lesson and has said why
      report?.('not_opened');
      return;
    }
    if (intent === 'leave') {
      openDialog(wanted, openLeaveModal, showLeaveModal, leaveForm);
      return;
    }
    if (intent === 'substitute') return openDialog(wanted, () => openSubstituteV2Modal(newTeacherId), showSubstituteV2Modal, substituteV2Context);
    if (intent === 'add-lesson') {
      Object.assign(modalForm.value, { action_date: newDate, start_time: newStart, teacher_id: newTeacherId, duration_hours: minutes / 60 });
      return openDialog(wanted, openExtraLesson, showExtraModal, extraForm);
    }
    if (!openDialog(wanted, openRescheduleModal, showRescheduleModal, rescheduleForm)) return;
    Object.assign(rescheduleForm.value, { new_date: newDate, new_start: newStart });
    onRescheduleNewStartChange();
  };

  watch([action, branchId, calendarLoading, lastCalendarFetch, filteredCourses, peopleLoaded, () => dateOfDow(1)], () => {
    const wanted = action.value;
    if (!wanted) {
      abandon();
      waiting = null;
      return;
    }
    if (waiting !== wanted) {
      abandon();
      waiting = wanted;
      pending = true;
      staleFetch = lastCalendarFetch.value;
      filterTeacherId.value = ''; // a teacher filter left on would hide the lesson
      timer = setTimeout(() => finish('課表讀不到，什麼都沒有改，請再試一次。'), WAIT_MS);
    }
    if (!wanted.isCurrent() || Number(branchId.value) !== wanted.branchId) {
      finish('分校剛換過，沒有打開那堂課，請回首頁再打一次。');
      return;
    }
    // These windows copy the names and check every teacher as they open, so an empty list would stay empty.
    if (!peopleLoaded.value && !['leave', 'reschedule'].includes(wanted.intent)) return;
    if (['new-course', 'teacher-leave'].includes(wanted.intent)) { // no lesson to find: the empty add window at that time, or the teacher's days
      if (calendarLoading.value || lastCalendarFetch.value === staleFetch) return;
      finish('');
      if (wanted.intent === 'new-course') openNewCourse(wanted);
      else openDialog(wanted, () => openTeacherLeaveBatch({ teacherId: wanted.teacherId, dateStart: wanted.date, dateEnd: wanted.dateEnd }), showTeacherLeaveBatchModal, teacherLeavePrefill);
      return;
    }
    const day = DAYS.find((dow) => dateOfDow(dow) === wanted.date);
    // Never open from the rows a kept-alive page already had: wait for the refresh on return.
    if (!day || calendarLoading.value || !lastCalendarFetch.value || lastCalendarFetch.value === staleFetch) return;
    const start = normalizeTimeTo30(wanted.startTime);
    const cards = filteredCourses.value.filter((card) => card.day_of_week === day && courseIdOf(card) === wanted.courseId
      && normalizeTimeTo30(card.start_time) === start && !isCancelled(card, wanted.date));
    const { courseId: studentClassId, date, startTime, sessionId } = wanted;
    const same = cards.length === 1
      && lastCalendarFetch.value.lessons?.has(lessonKey({ studentClassId, date, startTime, id: sessionId }))
      && (!sessionId || Number(findSessionRow(cards[0], date)?.id) === Number(sessionId));
    finish(same ? '' : '課表上找不到那堂課，請直接點課表上的課。');
    if (same) openFromSentence(wanted, cards[0]);
  }, { immediate: true, flush: 'post' });

  return { committed };
}
