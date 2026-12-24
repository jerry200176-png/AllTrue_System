import { watch } from 'vue';
import { normalizeTimeTo30 } from '../../lib/calendarFormat.js';
import { courseIdOf } from '../../lib/workflowNavigationContext.js';

const DAYS = [1, 2, 3, 4, 5, 6, 7];

/**
 * #6468: the home-page assistant hands over one action ({ intent, branchId, courseId, date, startTime, newDate, newStart,
 * isCurrent }). Once the calendar shows that week, open the lesson the way a card click does, with the usual dialog
 * filled in. Used once (App drops it when the
 * calendar is left first); nothing is saved here.
 */
export function useScheduleSentence({
  action, branchId, clearAction, calendarLoading, lastCalendarFetch, filterTeacherId, filteredCourses, dateOfDow, isCancelled, notFound,
  showModal, selectLesson, openLeaveModal, openRescheduleModal, rescheduleForm, onRescheduleNewStartChange,
}) {
  let waiting = null; // the action being placed
  let staleFetch = null; // what the kept-alive page already had when the action arrived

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
      return;
    }
    if (!wanted.isCurrent() || Number(branchId.value) !== wanted.branchId) {
      clearAction();
      return;
    }
    if (waiting !== wanted) {
      waiting = wanted;
      staleFetch = lastCalendarFetch.value;
      filterTeacherId.value = ''; // a teacher filter left on would hide the lesson
    }
    const day = DAYS.find((dow) => dateOfDow(dow) === wanted.date);
    if (!day || calendarLoading.value || !lastCalendarFetch.value) return;
    const start = normalizeTimeTo30(wanted.startTime);
    const cards = filteredCourses.value.filter((card) => card.day_of_week === day && courseIdOf(card) === wanted.courseId
      && normalizeTimeTo30(card.start_time) === start && !isCancelled(card, wanted.date));
    if (!cards.length && lastCalendarFetch.value === staleFetch) return; // the refresh on return is still coming
    clearAction();
    if (cards.length === 1) openFromSentence(wanted, cards[0]);
    else notFound();
  }, { immediate: true, flush: 'post' });
}
