import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import TeacherLeaveBatchModal from '../TeacherLeaveBatchModal.vue';

const teachers = [{ id: 5, name: '陳大文' }, { id: 6, name: '林美玉' }];
const prefill = { teacherId: 5, dateStart: '2026-12-28', dateEnd: '2026-12-30' };
const session = { class_session_id: 1, student_name: '王小明', session_date: '2026-12-28', start_time: '16:00', end_time: '18:00' };

async function open(props = {}) {
  const view = mount(TeacherLeaveBatchModal, { props: {
    modelValue: false, teachers, fetchPreview: vi.fn(async () => ({ sessions: [session] })), submitBatch: vi.fn(async () => ({ summary: { success: 1 } })), fetchAvailability: vi.fn(async () => ({ busy_slots: [] })), ...props } });
  await view.setProps({ modelValue: true });
  return view;
}
const shown = (view) => [view.get('select').element.value, ...view.findAll('input[type="date"]').map((input) => input.element.value)];

describe('TeacherLeaveBatchModal prefill (#6468)', () => {
  it('starts with the teacher and days, and sends nothing until it is confirmed', async () => {
    const view = await open({ prefill });
    expect(shown(view)).toEqual(['5', '2026-12-28', '2026-12-30']);
    expect(view.props('fetchPreview')).not.toHaveBeenCalled();
    await view.get('.tlb-btn--primary').trigger('click');
    await flushPromises();
    await view.get('.tlb-row__select').setValue('6');
    await view.get('.tlb-actions--wide .tlb-btn--primary').trigger('click');
    expect(view.props('submitBatch')).not.toHaveBeenCalled();
    await view.get('.tlb-confirm .tlb-btn--primary').trigger('click');
    await flushPromises();
    expect(view.emitted('submitted')).toEqual([[{ summary: { success: 1 } }, { teacher_id: 5, date_start: '2026-12-28', date_end: '2026-12-30' }, prefill]]);
  });

  it('chooses nobody when opened by hand, or when the teacher is not on the list', async () => {
    expect(shown(await open())[0]).toBe('請選擇');
    expect(shown(await open({ prefill: { ...prefill, teacherId: 9 } }))[0]).toBe('請選擇');
  });

  it('starts over when another sentence arrives while it is open', async () => {
    const view = await open({ prefill });
    await view.get('.tlb-btn--primary').trigger('click');
    await flushPromises();
    await view.setProps({ prefill: { teacherId: 6, dateStart: '2027-01-04', dateEnd: '2027-01-04' } });
    expect(shown(view)).toEqual(['6', '2027-01-04', '2027-01-04']);
  });
});
