import { mount, flushPromises } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import CourseEditForm from '../CourseEditForm.vue';

vi.mock('../../lib/substituteApi.js', () => ({ fetchTeacherAvailability: vi.fn(async () => []) }));

const mountForm = (remaining) => mount(CourseEditForm, {
  props: { modelValue: { subject: 'Math', teacher_id: '', payment_type: 'session', remaining_sessions: remaining }, showRemaining: true },
  global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
});

describe('剩餘堂數 −/+ stepper', () => {
  it('+ and − change remaining_sessions by exactly 1 per tap', async () => {
    const w = mountForm(5);
    await flushPromises();
    await w.get('[data-testid="remaining-plus"]').trigger('click');
    expect(w.vm.form.remaining_sessions).toBe(6);
    await w.get('[data-testid="remaining-minus"]').trigger('click');
    await w.get('[data-testid="remaining-minus"]').trigger('click');
    expect(w.vm.form.remaining_sessions).toBe(4);
  });

  it('never goes below 0 and − is disabled at 0', async () => {
    const w = mountForm(1);
    await flushPromises();
    await w.get('[data-testid="remaining-minus"]').trigger('click');
    expect(w.vm.form.remaining_sessions).toBe(0);
    expect(w.get('[data-testid="remaining-minus"]').attributes('disabled')).toBeDefined();
    await w.get('[data-testid="remaining-minus"]').trigger('click');
    expect(w.vm.form.remaining_sessions).toBe(0);
  });
});

describe('共用總堂數 #6671', () => {
  it('shows the shared total without changing member values and counts only recurring slots', async () => {
    const w = mountForm(5);
    const course = { ...w.props('modelValue'), sessions_purchased: 6, day_time_slots: [{ day: 1, start_time: '13:00' }, { day: 3, start_time: '13:00' }], scheduling_policy: 'auto_recurrence' };
    await w.setProps({ modelValue: course, packageInfo: { total_sessions: 12 } });
    await flushPromises();
    expect(w.get('input[id$="-sessions"]').element.value).toBe('12');
    expect(w.get('input[id$="-sessions"]').element.disabled).toBe(true);
    expect(w.vm.form.sessions_purchased).toBe(6);
    expect(w.text()).toContain('每週 2 堂');
    expect(w.text()).toContain('方案共用總堂數');
    expect(w.find('[data-testid="remaining-plus"]').exists()).toBe(false);
    await w.setProps({ modelValue: { ...course, scheduling_policy: 'manual_occurrence' } });
    await flushPromises();
    expect(w.text()).toContain('逐堂選日期');
    expect(w.text()).not.toContain('每週 2 堂');
    w.unmount();
  });
});
