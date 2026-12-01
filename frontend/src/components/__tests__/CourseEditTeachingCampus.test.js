import { nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import CourseEditForm from '../CourseEditForm.vue';

vi.mock('../../lib/substituteApi.js', () => ({ fetchTeacherAvailability: vi.fn(async () => []) }));

describe('CourseEditForm teaching campus selector (#5776)', () => {
  it('hides teaching campus selector when no partner campuses exist', () => {
    const w = mount(CourseEditForm, {
      props: {
        branchId: 6,
        modelValue: { subject: 'Math', teacher_id: 1, payment_type: 'session', teaching_campus_id: null },
        teachingCampusOptions: [],
      },
      global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
    });
    expect(w.find('[data-testid="teaching-campus-select"]').exists()).toBe(false);
  });

  it('shows teaching campus selector when partner options are provided and emits updated teaching_campus_id', async () => {
    const w = mount(CourseEditForm, {
      props: {
        branchId: 6,
        modelValue: { subject: 'Math', teacher_id: 1, payment_type: 'session', teaching_campus_id: null },
        teachingCampusOptions: [
          { id: null, name: '興隆分校（原分校）' },
          { id: 5, name: '木柵分校' },
        ],
      },
      global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
    });
    await nextTick();
    const sel = w.get('[data-testid="teaching-campus-select"]');
    expect(sel.findAll('option').map((o) => o.text())).toEqual(['興隆分校（原分校）', '木柵分校']);

    await sel.setValue(5);
    await nextTick();
    const emitted = w.emitted('update:modelValue');
    expect(emitted).toBeTruthy();
    expect(Number(emitted[emitted.length - 1][0].teaching_campus_id)).toBe(5);
  });
});
