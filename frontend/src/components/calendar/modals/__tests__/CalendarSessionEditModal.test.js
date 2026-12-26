import { afterEach, describe, it, expect } from 'vitest';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import CalendarSessionEditModal from '../CalendarSessionEditModal.vue';

enableAutoUnmount(afterEach);

async function mountSession(options) {
  const wrapper = mount(CalendarSessionEditModal, {
    ...options,
    global: { stubs: { SearchableSelect: true, DialogPortal: { template: '<slot />' } } },
  });
  await flushPromises();
  return wrapper;
}

const form = {
  student_id: 1, subject: 'Math', teacher_id: 2, class_type: 'one_on_one',
  start_time: '16:00', duration_hours: 2, payment_type: 'session', remaining_sessions: 5,
  day_of_week: 1,
};
const session = {
  actionDate: '2026-06-07', dayName: '週一', endTime: '18:00', chargeDisplay: { value: 2000, isAdjusted: false },
  conflictWarning: null, isTeacher: false, featureSubstituteV2: true, canCancelSession: true,
  cancelState: { show: false, loading: false },
  editingException: false, editingExceptionIsExtra: false,
  evalRecords: [], evalStatus: 'ready',
};

describe('CalendarSessionEditModal', () => {
  it('renders session info card when actionDate present', async () => {
    const w = await mountSession({
      props: { show: true, form, ratePer2h: 2000, session, options: { studentSelectOptions: [], subjectOptions: [], teachers: [], settlementDayOptions: [] } },
    });
    expect(w.text()).toContain('2026-06-07');
    expect(w.text()).toContain('NT$ 2,000');
  });

  it('shows no standard fee for a tutoring session (in-app #443)', async () => {
    const w = await mountSession({
      props: { show: true, form: { ...form, class_type: 'tutoring' }, session, options: {} },
    });
    expect(w.text()).toContain('輔導課不另收費');
    expect(w.text()).not.toContain('NT$ 2,000');
    expect(w.text()).not.toContain('標準費用');
  });

  it('SmartCalendar passes the campus name to useCalendarSubstitute (in-app #443 wiring)', () => {
    const src = readFileSync(resolve(process.cwd(), 'src/pages/SmartCalendar.vue'), 'utf8');
    const call = src.slice(src.indexOf('} = useCalendarSubstitute({'));
    expect(call.slice(0, 200)).toContain('branchName: computed(() => props.branchName)');
  });

  it('names the lesson a cancel will hit and SmartCalendar cancels the clicked one (in-app #690)', async () => {
    const w = await mountSession({
      props: { show: true, form, session: { ...session, cancelState: { show: true, loading: false }, cancelTargetLabel: '12/26 15:00–17:00（已點名）' }, options: {} },
    });
    expect(w.find('[data-testid="calendar-cancel-target"]').text()).toContain('確定取消 12/26 15:00–17:00（已點名） 這堂課？');
    const src = readFileSync(resolve(process.cwd(), 'src/pages/SmartCalendar.vue'), 'utf8');
    const target = src.slice(src.indexOf('const cancelTargetSession = computed'), src.indexOf('const canCancelSelectedSession'));
    expect(target).toContain('resolveClickedSessionRow(');
    expect(target).toContain('historySessionId.value');
    expect(target).not.toContain('findSessionRowForCell(');
    const confirm = src.slice(src.indexOf('const doConfirmCancelSession'), src.indexOf('/api/v1/class-sessions/${row.id}'));
    expect(confirm).toContain('sameLessonAsConfirmed(row, cancelConfirmedLesson.value, editingCourseId.value)');
    expect(src).toContain('@show-cancel-confirm="openCancelConfirm"');
    expect(src).toContain('historySessionId.value != null ? lessonStatusBadge(cancelTargetSession.value)');
  });

  it('shows conflict warning when provided', async () => {
    const w = await mountSession({
      props: { show: true, form, session: { ...session, conflictWarning: '教室已滿' }, options: {} },
    });
    expect(w.text()).toContain('衝堂警告');
    expect(w.text()).toContain('教室已滿');
  });

  it('provides an accessible top close action for the long mobile modal', async () => {
    const w = await mountSession({
      props: { show: true, form, session, options: {} },
    });
    const close = w.find('[data-testid="calendar-session-close"]');
    expect(close.attributes('aria-label')).toBe('關閉單堂檢視');
    await close.trigger('click');
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('keeps the close and exception actions in the sheet footer above the phone safe area', async () => {
    const w = await mountSession({
      props: { show: true, form, session },
    });
    expect(w.find('[data-slot="sheet-footer"] button.ghost').text()).toBe('關閉');
    expect(w.find('[role="dialog"]').exists()).toBe(true);
    const source = readFileSync(resolve(process.cwd(), 'src/components/calendar/modals/CalendarSessionEditModal.vue'), 'utf8');
    expect(source).toContain('padding-bottom: env(safe-area-inset-bottom, 0px)');
  });

  it('emits leave and reschedule from action buttons', async () => {
    const w = await mountSession({
      props: { show: true, form, session, options: {} },
    });
    const btns = w.findAll('.action-btn');
    await btns[0].trigger('click');
    expect(w.emitted('leave')).toHaveLength(1);
    await btns[1].trigger('click');
    expect(w.emitted('reschedule')).toHaveLength(1);
  });

  it('uses one time-first action for a change of time, teacher or both', async () => {
    const w = await mountSession({
      props: { show: true, form, session: { ...session, featureSubstituteV2: true }, options: {} },
    });
    expect(w.find('.action-btn.substitute').exists()).toBe(false);
    const button = w.get('.action-btn.reschedule');
    expect(button.text()).toContain('調課或換老師');
    await button.trigger('click');
    expect(w.emitted('reschedule')).toHaveLength(1);
  });

  it('still routes to the original picker when the feature is off', async () => {
    const w = await mountSession({
      props: { show: true, form, session: { ...session, featureSubstituteV2: false }, options: {} },
    });
    await w.get('.action-btn.substitute').trigger('click');
    expect(w.emitted('substitute')).toHaveLength(1);
  });

  it('never exposes whole-course deletion from a single calendar session', async () => {
    const w = await mountSession({
      props: { show: true, form, session, options: {} },
    });

    expect(w.text()).not.toContain('刪除整門課');
    expect(w.emitted('delete-course')).toBeUndefined();
  });

  it('shows a guarded recovery action only for a server-approved candidate', async () => {
    const w = await mountSession({
      props: {
        show: true,
        form,
        session: {
          ...session,
          recovery: {
            loading: false,
            available: true,
            previousStatus: 'scheduled',
            previousStatusLabel: '排程中',
            reason: '主任誤取消',
            submitting: false,
          },
        },
        options: {},
      },
    });
    expect(w.text()).toContain('這堂課可安全復原');
    await w.find('#session-recovery-reason').setValue('主任誤取消');
    await w.find('.restore-session').trigger('click');
    expect(w.emitted('restore-session')).toHaveLength(1);
  });

  it('改到其他合約: lists targets, emits submit only with target + reason', async () => {
    const targets = [{ id: 9, session_count: 8, used_sessions: 8, remaining_sessions: 0, closed: true }];
    const moveContract = reactive({ open: true, loading: false, targetId: '', reason: '', submitting: false, targets });
    const w = await mountSession({
      props: { show: true, form, ratePer2h: 2000, session: { ...session, canMoveContract: true, moveContract }, options: {} },
    });
    await w.find('[data-testid="calendar-move-contract"]').trigger('click');
    expect(w.emitted('open-move-contract')).toHaveLength(1);
    expect(w.text()).toContain('（已結束）');
    const submit = w.get('[data-testid="calendar-move-contract-submit"]');
    expect(submit.element.disabled).toBe(true);
    await w.find('#move-contract-target').setValue(9);
    expect(submit.element.disabled).toBe(true);
    await w.find('#move-contract-reason').setValue('掛錯合約');
    expect(submit.element.disabled).toBe(false);
    await submit.trigger('click');
    expect(w.emitted('submit-move-contract')).toHaveLength(1);
  });

  it('adapts modal for teacher: title, room/branch, roll call, hides financials & delete buttons', async () => {
    const teacherSession = {
      ...session,
      isTeacher: true,
      branchName: '台北分校',
      roomName: '教室 A',
      rollCallStatus: { kind: 'done', label: '✓', text: '已點名' },
    };
    const w = await mountSession({
      props: { show: true, form, ratePer2h: 2000, session: teacherSession, options: {} },
    });

    // Teacher-facing title
    expect(w.text()).toContain('單堂詳細資訊');

    // Branch / room and roll call status display
    expect(w.text()).toContain('台北分校 · 教室 A');
    expect(w.text()).toContain('點名狀態');
    expect(w.text()).toContain('已點名');

    // Sensitive financial/billing fields are hidden for teachers
    expect(w.text()).not.toContain('本堂費用');
    expect(w.text()).not.toContain('一堂課費用');
    expect(w.text()).not.toContain('時段與費用');
    expect(w.text()).not.toContain('繳費狀態（僅供參考）');

    // Forbidden director/admin actions remain strictly unavailable for teachers
    expect(w.find('.action-btn.leave').exists()).toBe(false);
    expect(w.find('.action-btn.reschedule').exists()).toBe(false);
    expect(w.find('.action-btn.substitute').exists()).toBe(false);
    expect(w.find('.action-btn.cancel-session').exists()).toBe(false);
    expect(w.find('.restore-session').exists()).toBe(false);
    expect(w.find('.actions button.danger').exists()).toBe(false);
    expect(w.text()).not.toContain('刪除整門課');
    expect(w.text()).not.toContain('刪除此調課');
    expect(w.text()).not.toContain('取消補課');

    // Only safe high-frequency navigation and close actions remain available
    const attendanceBtn = w.find('[data-testid="calendar-goto-attendance"]');
    expect(attendanceBtn.exists()).toBe(true);
    await attendanceBtn.trigger('click');
    expect(w.emitted('goto-attendance')).toHaveLength(1);

    const learningBtn = w.find('[data-testid="calendar-goto-learning"]');
    expect(learningBtn.exists()).toBe(true);
    await learningBtn.trigger('click');
    expect(w.emitted('goto-learning')).toHaveLength(1);

    expect(w.find('button.ghost').text()).toBe('關閉');
  });
});
