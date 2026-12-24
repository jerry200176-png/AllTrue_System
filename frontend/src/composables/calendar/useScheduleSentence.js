import { getCurrentInstance, onDeactivated, onScopeDispose, watch } from 'vue';
import { normalizeTimeTo30 } from '../../lib/calendarFormat.js';
import { courseIdOf } from '../../lib/workflowNavigationContext.js';
import { lessonKey } from '../../lib/lessonKey.js';

export const WAIT_MS = 15000; // a timetable that never loads must not leave the director waiting
const DAYS = [1, 2, 3, 4, 5, 6, 7];

/**
 * #6468: the home-page assistant hands over one action ({ intent, branchId, courseId, date, startTime, newDate, newStart,
 * isCurrent }). Once the calendar shows that week, open the lesson the way a card click does, with the usual dialog
 * filled in. Only rows read after the hand-off count, and only the exact lesson that was asked about. Used once (App drops it when the calendar is left first); nothing is saved here.
 * It always ends in a dialog or in one sentence from `tell`.
 */
export function useScheduleSentence({
  action, branchId, clearAction, calendarLoading, lastCalendarFetch, filterTeacherId, filteredCourses, dateOfDow, isCancelled, tell,
  showModal, findSessionRow, selectLesson, openLeaveModal, openRescheduleModal, rescheduleForm, onRescheduleNewStartChange,
}) {
  let waiting = null; // the action being placed
  let timer = null;
  let staleFetch = null; // what the kept-alive page already had when the action arrived

  const finish = (message) => {
    clearTimeout(timer);
    clearAction();
    if (message) tell(message);
  };
  onScopeDispose(() => clearTimeout(timer));
  if (getCurrentInstance()) onDeactivated(() => clearTimeout(timer)); // they left the calendar: say nothing later

  const openFromSentence = ({ intent, date, newDate, newStart }, lesson) => {
    selectLesson(lesson, date);
    if (!showModal.value) return; // the card click refused this lesson and has said why
    if (intent === 'leave') {
      openLeaveModal();
      return;
    }
    openRescheduleModal();
    Object.assign(rescheduleForm.value, { new_date: newDate, new_start: newStart });
    onRescheduleNewStartChange();
  };

  watch([action, branchId, calendarLoading, lastCalendarFetch, filteredCourses, () => dateOfDow(1)], () => {
    const wanted = action.value;
    if (!wanted) {
      waiting = null;
      clearTimeout(timer);
      return;
    }
    if (!wanted.isCurrent() || Number(branchId.value) !== wanted.branchId) {
      finish('分校剛換過，沒有打開那堂課，請回首頁再打一次。');
      return;
    }
    if (waiting !== wanted) {
      waiting = wanted;
      staleFetch = lastCalendarFetch.value;
      filterTeacherId.value = ''; // a teacher filter left on would hide the lesson
      clearTimeout(timer);
      timer = setTimeout(() => finish('課表讀不到，什麼都沒有改，請再試一次。'), WAIT_MS);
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
}
