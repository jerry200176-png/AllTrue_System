// #6779 row 13: once a lesson has been taught, the lesson count is changed in 合約／堂次調整 (reduce, correct, or 續課),
// never by closing the course, which throws the unused lessons away.
import { flushPromises, mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { h } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import CourseEditForm from '../../CourseEditForm.vue';
import { isLockedLessonCountError } from '../../../lib/courseEditability.js';
import CourseManager from '../CourseManager.vue';
import CourseSaveErrorAlert from '../CourseSaveErrorAlert.vue';
import CourseEditStatus from '../../CourseEditStatus.vue';

vi.mock('../../../lib/substituteApi.js', () => ({ fetchTeacherAvailability: vi.fn(async () => []) }));
const read = (rel) => readFileSync(new URL(rel, import.meta.url), 'utf8');
const mountForm = (props, provide) => mount(CourseEditForm, {
  props: { modelValue: { subject: 'Math', teacher_id: '', payment_type: 'session', sessions_purchased: 8 }, ...props },
  global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true }, provide },
});

describe('locked lesson count', () => {
  it('in the course drawer the button opens the existing 合約／堂次調整 action', async () => {
    const drawer = mount(CourseManager, {
      props: { course: { id: 7 }, tab: 'settings' },
      slots: { settings: () => h(CourseEditForm, {
        modelValue: { subject: 'Math', teacher_id: '', payment_type: 'session', sessions_purchased: 8 },
        editability: { locked_fields: ['sessions_purchased'], reasons: [] },
      }) },
      global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
    });
    await flushPromises();
    await drawer.get('[data-testid="adjust-lessons"]').trigger('click');
    expect(drawer.emitted('action')).toEqual([[{ name: 'contract-adjust' }]]);
    drawer.unmount();
  });

  it('offers one button to the working action, only while the count is locked', async () => {
    const adjustLessons = vi.fn();
    const w = mountForm({ editability: { locked_fields: ['sessions_purchased'], reasons: [] } }, { adjustLessons });
    await flushPromises();
    expect(w.get('input[id$="-sessions"]').element.disabled).toBe(true);
    await w.get('[data-testid="adjust-lessons"]').trigger('click');
    expect(adjustLessons).toHaveBeenCalledTimes(1);

    await w.setProps({ editability: { locked_fields: [], reasons: [] } });
    expect(w.find('[data-testid="adjust-lessons"]').exists()).toBe(false);
    await w.setProps({ editability: { locked_fields: ['sessions_purchased'] }, packageInfo: { total_sessions: 12 } });
    expect(w.find('[data-testid="adjust-lessons"]').exists()).toBe(false);
  });

  it('a refused save in the drawer opens the adjustment although the page has no handler for it', async () => {
    const adjustLessons = vi.fn();
    const props = { error: { message: 'x', nextStep: 'contract_adjustment' }, canOpen: () => false };
    const w = mount(CourseSaveErrorAlert, { props, global: { provide: { adjustLessons } } });
    await w.get('[data-testid="save-error-action"]').trigger('click');
    expect(adjustLessons).toHaveBeenCalledTimes(1);
    expect(w.emitted('action')).toBeUndefined();
    await w.setProps({ error: { message: 'x', nextStep: 'unknown' } });
    expect(w.find('[data-testid="save-error-action"]').exists()).toBe(false);
  });

  it('a refused save in 學生管理 shows the way out next to the error', async () => {
    const w = mount(CourseEditStatus, { props: { error: '堂數不能在這裡改', errorAction: '合約／堂次調整' } });
    await w.get('[data-testid="course-edit-error-action"]').trigger('click');
    expect(w.emitted('error-action')).toHaveLength(1);
    await w.setProps({ errorAction: '' });
    expect(w.find('[data-testid="course-edit-error-action"]').exists()).toBe(false);
  });

  it('only a refused lesson count, not a locked lesson length, gets that way out', () => {
    expect(isLockedLessonCountError({ code: 'billing_contract_locked', locked_fields: ['SessionCount'] })).toBe(true);
    expect(isLockedLessonCountError({ code: 'billing_contract_locked', locked_fields: ['standard_lesson_minutes'] })).toBe(false);
    expect(isLockedLessonCountError({ code: 'payment_record_locked' })).toBe(false);
    const students = read('../../../pages/StudentsList.vue');
    expect(students).toContain('courseEditNeedsAdjustment.value = isLockedLessonCountError(err);');
    expect(students).toContain('@error-action="openLessonAdjustment"');
  });
});
