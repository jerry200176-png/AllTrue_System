import { afterEach, describe, expect, it, vi } from 'vitest';
import { createApp, effectScope, h, KeepAlive, nextTick, ref, shallowRef } from 'vue';
import { addDays } from '../../../lib/calendarDateUtils.js';
import { useScheduleSentence, WAIT_MS } from '../useScheduleSentence.js';

const move = { intent: 'reschedule', branchId: 3, courseId: 70, date: '2026-12-30', startTime: '16:00', sessionId: 7, newDate: '2027-01-01', newStart: '18:00', isCurrent: () => true };
const card = { id: 70, day_of_week: 3, start_time: '16:00:00' };
let scope;
const fresh = (keys = ['70|2026-12-30|16:00|7']) => ({ lessons: new Set(keys) });
afterEach(() => scope?.stop());

function setup({ action = move, cards = [card], opens = true, loading = false, monday = '2026-12-28', row = { id: 7 }, refresh = true, people = true } = {}) {
  const showModal = ref(false);
  const rescheduleForm = ref({});
  const showLeaveModal = ref(false);
  const leaveForm = ref({});
  const showRescheduleModal = ref(false);
  const shownMonday = ref(monday);
  const deps = {
    action: shallowRef(action), branchId: ref(3), calendarLoading: ref(loading), lastCalendarFetch: shallowRef(fresh([])), findSessionRow: () => row,
    filterTeacherId: ref('9'), filteredCourses: ref(cards),
    dateOfDow: (dow) => addDays(shownMonday.value, dow - 1),
    isCancelled: (lesson) => lesson.cancelled === true,
    tell: vi.fn(),
    showModal, rescheduleForm, showLeaveModal, leaveForm, showRescheduleModal,
    selectLesson: vi.fn(() => { showModal.value = opens; }),
    openLeaveModal: vi.fn(() => { leaveForm.value = { schedule_date: '2026-12-30' }; showLeaveModal.value = true; }),
    openRescheduleModal: vi.fn(() => { rescheduleForm.value = { course_id: 70, new_date: '2026-12-30', new_start: '16:00' }; showRescheduleModal.value = true; }),
    onRescheduleNewStartChange: vi.fn(),
    modalForm: ref({}), showSubstituteV2Modal: ref(false), substituteV2Context: ref({}), showExtraModal: ref(false), extraForm: ref({}), openNewCourse: vi.fn(), peopleLoaded: ref(people),
    showTeacherLeaveBatchModal: ref(false), teacherLeavePrefill: ref(null),
    openTeacherLeaveBatch: vi.fn((prefill) => { deps.teacherLeavePrefill.value = prefill; deps.showTeacherLeaveBatchModal.value = true; }),
    openSubstituteV2Modal: vi.fn((id) => { deps.substituteV2Context.value = { id }; deps.showSubstituteV2Modal.value = true; }),
    openExtraLesson: vi.fn(() => { deps.extraForm.value = { schedule_date: deps.modalForm.value.action_date, start_time: deps.modalForm.value.start_time }; deps.showExtraModal.value = true; }),
  };
  deps.clearAction = vi.fn(() => { deps.action.value = null; });
  scope = effectScope();
  const { committed } = scope.run(() => useScheduleSentence(deps));
  if (refresh) deps.lastCalendarFetch.value = fresh(); // the calendar reloads on return
  return { deps, shownMonday, committed };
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

  const moved = { new_date: '2026-12-30', new_start_time: '18:00', new_end_time: '20:00' };
  it.each([
    ['named teacher', 5, { substitute_teacher_id: 5 }, 'confirmed'], ['another teacher', 5, { substitute_teacher_id: 6 }, 'changed'], ['no teacher asked for', null, { substitute_teacher_id: 6 }, 'confirmed'],
    ['named teacher, also moved', 5, { substitute_teacher_id: 5, ...moved }, 'changed'], ['no teacher asked for, also moved', null, { substitute_teacher_id: 6, ...moved }, 'changed'],
  ])('opens the substitute window: %s', async (_name, asked, saved, outcome) => {
    const report = vi.fn();
    const { deps, committed } = setup({ action: { ...move, intent: 'substitute', newTeacherId: asked, report } });
    await nextTick();
    expect(deps.openSubstituteV2Modal).toHaveBeenCalledWith(asked);
    committed(deps.substituteV2Context.value, saved);
    expect(report.mock.calls).toEqual([[outcome]]);
  });

  it('waits for the names and teachers before the substitute window copies them', async () => {
    const { deps } = setup({ action: { ...move, intent: 'substitute' }, people: false });
    await nextTick();
    expect(deps.selectLesson).not.toHaveBeenCalled();
    deps.peopleLoaded.value = true;
    await nextTick();
    expect(deps.openSubstituteV2Modal).toHaveBeenCalledTimes(1);
  });

  it.each([['date', { session_date: '2027-01-02' }], ['start', { start_time: '18:30' }], ['length', { duration_minutes: 60 }], ['teacher', { teacher_id: 6 }]])('an added lesson saved with another %s was changed', async (_name, edit) => {
    const report = vi.fn();
    const { deps, committed } = setup({ action: { ...move, intent: 'add-lesson', newTeacherId: 5, minutes: 120, report } });
    await nextTick();
    committed(deps.extraForm.value, { session_date: '2027-01-01', start_time: '18:00', duration_minutes: 120, teacher_id: 5, ...edit });
    expect(report.mock.calls).toEqual([['changed']]);
  });

  it('opens the add-lesson window at the new time, and the empty add window without a lesson', async () => {
    const report = vi.fn();
    const { deps, committed } = setup({ action: { ...move, intent: 'add-lesson', newTeacherId: 5, minutes: 90, report } });
    await nextTick();
    expect(deps.modalForm.value).toEqual({ action_date: '2027-01-01', start_time: '18:00', teacher_id: 5, duration_hours: 1.5 });
    committed(deps.extraForm.value, { session_date: '2027-01-01', start_time: '18:00', duration_minutes: 90, teacher_id: 5 });
    expect(report.mock.calls).toEqual([['confirmed']]);
    scope.stop();
    const { deps: empty } = setup({ cards: [], action: { intent: 'new-course', branchId: 3, newDate: '2027-01-01', newStart: '18:00', isCurrent: () => true } });
    await nextTick();
    expect(empty.openNewCourse).toHaveBeenCalledTimes(1);
    expect(empty.tell).not.toHaveBeenCalled();
  });

  const away = { intent: 'teacher-leave', branchId: 3, teacherId: 5, date: '2026-12-28', dateEnd: '2026-12-30', isCurrent: () => true };
  const sent = { teacher_id: 5, date_start: '2026-12-28', date_end: '2026-12-30' };
  it.each([['as asked', sent, 'confirmed'], ['for another day', { ...sent, date_end: '2026-12-29' }, 'changed'], ['for another teacher', { ...sent, teacher_id: 6 }, 'changed'], ['never', null, 'cancelled']])('opens the teacher leave window, saved %s', async (_name, saved, outcome) => {
    const report = vi.fn();
    const { deps, committed } = setup({ cards: [], action: { ...away, report } });
    await nextTick();
    expect(deps.openTeacherLeaveBatch).toHaveBeenCalledWith({ teacherId: 5, dateStart: '2026-12-28', dateEnd: '2026-12-30' });
    if (saved) committed(deps.teacherLeavePrefill.value, saved);
    deps.showTeacherLeaveBatchModal.value = false;
    expect(report.mock.calls).toEqual([[outcome]]);
  });

  it('opens no teacher leave after the account or campus changed', async () => {
    const { deps } = setup({ cards: [], action: { ...away, isCurrent: () => false } });
    await nextTick();
    expect(deps.openTeacherLeaveBatch).not.toHaveBeenCalled();
    expect(deps.tell).toHaveBeenCalledTimes(1);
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

  describe('says how it ended', () => {
    const begin = async (intent, options = {}) => {
      const report = vi.fn();
      const made = setup({ ...options, action: { ...move, intent, report } });
      await nextTick();
      const [show, form] = intent === 'leave' ? [made.deps.showLeaveModal, made.deps.leaveForm] : [made.deps.showRescheduleModal, made.deps.rescheduleForm];
      return { ...made, report, show, form };
    };

    it.each([
      ['leave', {}, 'confirmed'], ['leave', { schedule_date: '2026-12-31' }, 'changed'],
      ['reschedule', {}, 'confirmed'], ['reschedule', { new_date: '2027-01-02' }, 'changed'], ['reschedule', { new_start: '19:00' }, 'changed'],
    ])('%s saved with %o is %s, once', async (intent, edits, outcome) => {
      const { committed, report, show, form } = await begin(intent);
      expect(report).not.toHaveBeenCalled();
      Object.assign(form.value, edits);
      committed(form.value);
      show.value = false;
      committed(form.value);
      expect(report.mock.calls).toEqual([[outcome]]);
    });

    it.each(['leave', 'reschedule'])('%s closed without saving is cancelled, and a dialog opened by hand later is not ours', async (intent) => {
      const { committed, report, show, form } = await begin(intent);
      show.value = false;
      form.value = { ...form.value };
      show.value = true;
      committed(form.value);
      show.value = false;
      expect(report.mock.calls).toEqual([['cancelled']]);
    });

    it('a save that answers after the dialog closed still counts', async () => {
      const { committed, report, show, form } = await begin('reschedule');
      show.value = false;
      committed(form.value);
      expect(report.mock.calls).toEqual([['cancelled'], ['confirmed']]);
    });

    it.each([
      ['the calendar is closed', () => scope.stop()],
      ['the action is dropped', ({ deps }) => { deps.action.value = null; }],
      ['another sentence takes its place', ({ deps }) => { deps.action.value = { ...move }; }],
    ])('%s while the timetable loads: nothing was opened, and nothing is said', async (_name, leave) => {
      const made = await begin('leave', { loading: true });
      leave(made);
      await nextTick();
      scope.stop();
      expect(made.report.mock.calls).toEqual([['not_opened']]);
      expect(made.deps.tell).not.toHaveBeenCalled();
    });

    it.each(['leave', 'reschedule'])('%s: the page is destroyed with the dialog open: cancelled, unless the save still comes back', async (intent) => {
      const { committed, report, form } = await begin(intent);
      scope.stop();
      expect(report.mock.calls).toEqual([['cancelled']]);
      committed(form.value);
      expect(report.mock.calls).toEqual([['cancelled'], ['confirmed']]);
    });

    it('a second sentence takes over from a dialog left open: each gets its own ending', async () => {
      const { deps, committed, report, form } = await begin('reschedule');
      const second = vi.fn();
      const firstForm = form.value;
      deps.action.value = { ...move, report: second };
      await nextTick();
      deps.lastCalendarFetch.value = fresh();
      await nextTick();
      expect(report.mock.calls).toEqual([['cancelled']]);
      committed(form.value);
      expect(second.mock.calls).toEqual([['confirmed']]);
      expect(report).toHaveBeenCalledTimes(1);
      committed(firstForm); // the first save was still on its way
      expect(report.mock.calls).toEqual([['cancelled'], ['confirmed']]);
      expect(second).toHaveBeenCalledTimes(1);
    });

    it('a dialog that refuses to open while the last save runs keeps that save for the first sentence', async () => {
      const { deps, committed, report, show, form } = await begin('leave');
      show.value = false;
      deps.openLeaveModal.mockImplementation(() => {}); // as useCalendarLeaveExtra does while it is submitting
      const second = vi.fn();
      deps.action.value = { ...move, intent: 'leave', report: second };
      await nextTick();
      deps.lastCalendarFetch.value = fresh();
      await nextTick();
      committed(form.value);
      expect(second.mock.calls).toEqual([['not_opened']]);
      expect(report.mock.calls).toEqual([['cancelled'], ['confirmed']]);
    });

    it('leaving a kept-alive calendar while it loads counts as not opened at once', async () => {
      const report = vi.fn();
      const shown = ref(true);
      const Calendar = { setup: () => { setup({ action: { ...move, report }, loading: true }); return () => null; } };
      const app = createApp({ render: () => h(KeepAlive, null, { default: () => (shown.value ? h(Calendar) : null) }) });
      app.mount(document.createElement('div'));
      shown.value = false;
      await nextTick();
      expect(report.mock.calls).toEqual([['not_opened']]);
      app.unmount();
      expect(report).toHaveBeenCalledTimes(1);
    });

    it.each([['the lesson is not there', { cards: [] }], ['the card click refuses it', { opens: false }]])('%s: nothing was opened', async (_name, options) => {
      const { report } = await begin('leave', options);
      expect(report.mock.calls).toEqual([['not_opened']]);
    });
  });
});
