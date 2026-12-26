import { describe, it, expect, vi } from 'vitest';
import { ref, nextTick } from 'vue';
import { useCalendarLeaveExtra } from '../useCalendarLeaveExtra.js';

describe('useCalendarLeaveExtra', () => {
  const baseDeps = () => ({
    supabase: { from: vi.fn(() => ({ insert: vi.fn().mockResolvedValue({}) })) },
    branchId: ref(1),
    showModal: ref(true),
    modalForm: ref({
      student_id: 10, subject: 'Math', day_of_week: 3,
      start_time: '16:00', end_time: '18:00', teacher_id: 5,
      duration_hours: 2, class_type: 'one_on_one', action_date: '2026-06-10',
    }),
    editingCourseId: ref(99),
    contextMenu: ref({ show: false, x: 0, y: 0, course: null, date: null }),
    loadCourses: vi.fn().mockResolvedValue(undefined),
    getToken: vi.fn().mockResolvedValue('tok'),
    allStudents: ref([{ id: 10, name: '小明' }]),
    getSubjectLabel: (s) => s,
  });

  it('leaveDisplay reflects student name', async () => {
    const { leaveForm, leaveDisplay, openLeaveModal } = useCalendarLeaveExtra(baseDeps());
    openLeaveModal();
    leaveForm.value.student_id = 10;
    await nextTick();
    expect(leaveDisplay.value.studentName).toBe('小明');
  });

  it('openLeaveModal closes session edit modal', () => {
    const deps = baseDeps();
    const { openLeaveModal, showLeaveModal } = useCalendarLeaveExtra(deps);
    openLeaveModal();
    expect(deps.showModal.value).toBe(false);
    expect(showLeaveModal.value).toBe(true);
  });

  it('onContextLeave fills form from context menu course', () => {
    const deps = baseDeps();
    deps.contextMenu.value = {
      show: true, x: 1, y: 2,
      course: {
        id: 1, student_course_id: 2, student_id: 10, subject: 'Eng',
        teacher_id: 5, day_of_week: 4, start_time: '09:00', end_time: '11:00',
        duration_hours: 2, class_type: 'one_on_one', is_exception: false,
      },
      date: '2026-06-12',
    };
    const { onContextLeave, leaveForm, showLeaveModal } = useCalendarLeaveExtra(deps);
    onContextLeave();
    expect(leaveForm.value.schedule_date).toBe('2026-06-12');
    expect(leaveForm.value.course_id).toBe(1);
    expect(showLeaveModal.value).toBe(true);
  });

  // #6468: the assistant checked a teacher for this long, so the add window must open with it.
  it('opens the add window with the length it was given', () => {
    const deps = baseDeps();
    Object.assign(deps.modalForm.value, { action_date: '2026-12-30', start_time: '18:00', duration_hours: 1 });
    const { openExtraLesson, extraForm } = useCalendarLeaveExtra(deps);
    openExtraLesson();
    expect(extraForm.value).toMatchObject({ schedule_date: '2026-12-30', start_time: '18:00', end_time: '19:00', duration_hours: 1 });
  });

  // #6468: the assistant's record depends on this: told once the server has saved, never on a refusal.
  it.each([[true, 1], [false, 0]])('says the leave was saved only when it was (saved: %s)', async (ok, times) => {
    const cascade = { policy: 'KEEP_FUTURE_DATES_APPEND_TAIL', leave_session_date: '2026-06-10', future_dates_unchanged: true, moves: [], vacated: [], append: null, extended_end_date: null, next_billable_session: null };
    vi.stubGlobal('alert', vi.fn());
    vi.stubGlobal('fetch', vi.fn(async (url) => (url === '/api/v1/schedules' ? { ok, json: async () => ({}) }
      : { ok: true, json: async () => (url.includes('leave-cascade-preview') ? cascade : { applicable: false, data: [] }) })));
    const onLeaveCommitted = vi.fn();
    const { openLeaveModal, submitLeave, leaveForm, leavePreviewReady } = useCalendarLeaveExtra({ ...baseDeps(), userRole: ref('teacher'), onLeaveCommitted });
    openLeaveModal();
    await vi.waitFor(() => expect(leavePreviewReady.value).toBe(true));
    const form = leaveForm.value;
    await submitLeave();
    expect(onLeaveCommitted).toHaveBeenCalledTimes(times);
    if (ok) expect(onLeaveCommitted.mock.calls[0][0]).toBe(form);
    vi.unstubAllGlobals();
  });
});
