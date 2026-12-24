import { computed, ref } from 'vue';

/** #6468: hands a parsed sentence to the calendar's own card click and dialogs. Nothing is saved here. */
export function useScheduleSentence({
  filteredCourses, dateOfDow, isCancelled, showModal, selectLesson, openLeaveModal, openRescheduleModal, rescheduleForm, onRescheduleNewStartChange,
}) {
  const schedulePilot = ref(false);
  // The lessons drawn on the shown week, each with its own date. Cancelled ones have no card, so no sentence reaches them.
  const sentenceLessons = computed(() => (schedulePilot.value ? filteredCourses.value : [])
    .map((lesson) => ({ ...lesson, date: dateOfDow(lesson.day_of_week) }))
    .filter((lesson) => !isCancelled(lesson, lesson.date)));

  const openFromSentence = ({ intent, lesson, newDate, newStart }) => {
    selectLesson(lesson, lesson.date);
    if (!showModal.value) return; // the card click refused this lesson and has said why
    if (intent === 'leave') return openLeaveModal();
    openRescheduleModal();
    Object.assign(rescheduleForm.value, { new_date: newDate, new_start: newStart });
    onRescheduleNewStartChange();
  };

  return { schedulePilot, sentenceLessons, openFromSentence };
}
