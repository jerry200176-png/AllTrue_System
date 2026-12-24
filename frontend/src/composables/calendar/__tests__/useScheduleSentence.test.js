import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref, shallowRef } from 'vue';
import { addDays } from '../../../lib/calendarDateUtils.js';
import { useScheduleSentence, WAIT_MS } from '../useScheduleSentence.js';

const move = { intent: 'reschedule', branchId: 3, courseId: 70, date: '2026-12-30', startTime: '16:00', sessionId: 7, newDate: '2027-01-01', newStart: '18:00', isCurrent: () => true };
const card = { id: 70, day_of_week: 3, start_time: '16:00:00' };
let scope;
const fresh = (keys = ['70|2026-12-30|16:00|7']) => ({ lessons: new Set(keys) });
afterEach(() => scope?.stop());

function setup({ action = move, cards = [card], opens = true, loading = false, monday = '2026-12-28', row = { id: 7 }, refresh = true } = {}) {
  const showModal = ref(false);
  const rescheduleForm = ref({});
  const shownMonday = ref(monday);
  const deps = {
    action: shallowRef(action), branchId: ref(3), calendarLoading: ref(loading), lastCalendarFetch: shallowRef(fresh([])), findSessionRow: () => row,
    filterTeacherId: ref('9'), filteredCourses: ref(cards),
    dateOfDow: (dow) => addDays(shownMonday.value, dow - 1),
    isCancelled: (lesson) => lesson.cancelled === true,
    tell: vi.fn(),
    showModal, rescheduleForm,
    selectLesson: vi.fn(() => { showModal.value = opens; }),
    openLeaveModal: vi.fn(),
    openRescheduleModal: vi.fn(() => { rescheduleForm.value = { course_id: 70, new_date: '2026-12-30', new_start: '16:00' }; }),
    onRescheduleNewStartChange: vi.fn(),
  };
  deps.clearAction = vi.fn(() => { deps.action.value = null; });
  scope = effectScope();
  scope.run(() => useScheduleSentence(deps));
  if (refresh) deps.lastCalendarFetch.value = fresh(); // the calendar reloads on return
  return { deps, shownMonday };
}

describe('useScheduleSentence (#6468)', () => {
  it('selects the lesson like a card click, fills in the new slot, and does it once', async () => {
    const { deps } = setup();
    await nextTick();
    expect(deps.selectLesson).toHaveBeenCalledWith(card, '2026-12-30');
    expect(deps.rescheduleForm.value).toEqual({ course_id: 70, new_date: '2027-01-01', new_start: '18:00' });
    expect(deps.onRescheduleNewStartChange).toHaveBeenCalledTimes(1);
    expect(deps.openLeaveModal).not.toHaveBeenCalled();
    expect(deps.filterTeacherId.value).toBe('');
    deps.lastCalendarFetch.value = {};
    await nextTick();
    expect(deps.selectLesson).toHaveBeenCalledTimes(1);
  });

  it('opens the leave dialog, also for a moved lesson', async () => {
    const moved = { id: 'x1', is_exception: true, student_course_id: 70, day_of_week: 3, start_time: '16:00' };
    const { deps } = setup({ action: { ...move, intent: 'leave' }, cards: [moved] });
    await nextTick();
    expect(deps.selectLesson).toHaveBeenCalledWith(moved, '2026-12-30');
    expect(deps.openLeaveModal).toHaveBeenCalledTimes(1);
    expect(deps.openRescheduleModal).not.toHaveBeenCalled();
  });

  it('waits for the load and for the week', async () => {
    const { deps, shownMonday } = setup({ loading: true, monday: '2026-12-21' });
    deps.calendarLoading.value = false;
    await nextTick();
    expect(deps.selectLesson).not.toHaveBeenCalled();
    shownMonday.value = '2026-12-28';
    await nextTick();
    expect(deps.selectLesson).toHaveBeenCalledTimes(1);
  });

  it('lets the background refresh finish before saying the lesson is not there', async () => {
    const { deps } = setup({ cards: [], refresh: false });
    expect(deps.tell).not.toHaveBeenCalled();
    deps.lastCalendarFetch.value = fresh();
    await nextTick();
    expect(deps.tell).toHaveBeenCalledTimes(1);
    expect(deps.action.value).toBeNull();
  });

  it.each([['the timetable never loads', { loading: true }], ['the refresh never ends', { refresh: false }]])('says so when %s', (_name, options) => {
    vi.useFakeTimers();
    const { deps } = setup(options);
    vi.advanceTimersByTime(WAIT_MS);
    expect(deps.tell).toHaveBeenCalledTimes(1);
    expect(deps.tell.mock.calls[0][0]).toContain('什麼都沒有改');
    expect(deps.action.value).toBeNull();
    vi.useRealTimers();
  });

  it('never opens from the rows the page already had', () => {
    const { deps } = setup({ refresh: false });
    expect(deps.selectLesson).not.toHaveBeenCalled();
  });

  it.each([
    ['the lesson is gone from the new read', [], { id: 7 }],
    ['the lesson moved to another time', ['70|2026-12-30|16:30|7'], { id: 7 }],
    ['another lesson took the slot', ['70|2026-12-30|16:00|8'], { id: 8 }],
    ['the card points at another lesson', ['70|2026-12-30|16:00|7'], { id: 8 }],
  ])('refuses when %s', async (_name, keys, row) => {
    const { deps } = setup({ refresh: false, row });
    deps.lastCalendarFetch.value = fresh(keys);
    await nextTick();
    expect(deps.openRescheduleModal).not.toHaveBeenCalled();
    expect(deps.tell).toHaveBeenCalledTimes(1);
    expect(deps.action.value).toBeNull();
  });

  it.each([
    ['two cards match', { cards: [card, { ...card }] }, 1],
    ['the campus is another one', { action: { ...move, branchId: 4 } }, 1],
    ['the account or campus changed', { action: { ...move, isCurrent: () => false } }, 1],
    ['the card click refuses the lesson', { opens: false }, 0],
  ])('opens no dialog when %s', async (_name, options, told) => {
    const { deps } = setup(options);
    await nextTick();
    expect(deps.openRescheduleModal).not.toHaveBeenCalled();
    expect(deps.openLeaveModal).not.toHaveBeenCalled();
    expect(deps.tell).toHaveBeenCalledTimes(told);
    expect(deps.action.value).toBeNull();
  });
});
