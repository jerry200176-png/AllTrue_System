import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { useScheduleSentence } from '../useScheduleSentence.js';

function setup({ opens = true } = {}) {
  const showModal = ref(false);
  const rescheduleForm = ref({});
  const deps = {
    filteredCourses: ref([{ id: 1, day_of_week: 3 }, { id: 2, day_of_week: 5 }]),
    dateOfDow: (dow) => `2026-12-${20 + dow}`,
    isCancelled: (lesson) => lesson.id === 2,
    showModal,
    selectLesson: vi.fn(() => { showModal.value = opens; }),
    openLeaveModal: vi.fn(),
    openRescheduleModal: vi.fn(() => { rescheduleForm.value = { course_id: 1, new_date: '2026-12-23', new_start: '16:00' }; }),
    rescheduleForm,
    onRescheduleNewStartChange: vi.fn(),
  };
  return { deps, ...useScheduleSentence(deps) };
}
const move = { intent: 'reschedule', lesson: { id: 1, date: '2026-12-23' }, newDate: '2026-12-25', newStart: '18:00' };

describe('useScheduleSentence (#6468)', () => {
  it('offers the dated lessons of the shown week without cancelled ones, only for a pilot campus', () => {
    const { schedulePilot, sentenceLessons } = setup();
    expect(sentenceLessons.value).toEqual([]);
    schedulePilot.value = true;
    expect(sentenceLessons.value).toEqual([{ id: 1, day_of_week: 3, date: '2026-12-23' }]);
  });

  it('selects the lesson like a card click, then fills in the new slot', () => {
    const { deps, openFromSentence } = setup();
    openFromSentence(move);
    expect(deps.selectLesson).toHaveBeenCalledWith(move.lesson, '2026-12-23');
    expect(deps.rescheduleForm.value).toEqual({ course_id: 1, new_date: '2026-12-25', new_start: '18:00' });
    expect(deps.onRescheduleNewStartChange).toHaveBeenCalledTimes(1);
    expect(deps.openLeaveModal).not.toHaveBeenCalled();
  });

  it('opens the leave dialog for a leave', () => {
    const { deps, openFromSentence } = setup();
    openFromSentence({ intent: 'leave', lesson: move.lesson });
    expect(deps.openLeaveModal).toHaveBeenCalledTimes(1);
    expect(deps.openRescheduleModal).not.toHaveBeenCalled();
  });

  it('opens nothing when the card click refuses the lesson', () => {
    const { deps, openFromSentence } = setup({ opens: false });
    openFromSentence(move);
    expect(deps.openRescheduleModal).not.toHaveBeenCalled();
    expect(deps.openLeaveModal).not.toHaveBeenCalled();
  });
});
