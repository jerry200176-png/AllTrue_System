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

describe('TeacherLeaveBatchModal: only the reviewed lookup counts (#6810 review)', () => {
  const later = () => {
    const calls = [];
    const fn = vi.fn(() => new Promise((resolve, reject) => calls.push({ resolve, reject })));
    return { fn, calls };
  };
  const look = (view) => view.get('.tlb-step1 .tlb-btn--primary').trigger('click');
  const next = { teacherId: 6, dateStart: '2027-01-04', dateEnd: '2027-01-04' };

  it.each([
    ['another sentence arrives', (view) => view.setProps({ prefill: next })],
    ['another teacher is picked', (view) => view.get('select').setValue('6')],
    ['another day is picked', (view) => view.get('input[type="date"]').setValue('2026-12-29')],
    ['the window is closed and opened again', async (view) => { await view.setProps({ modelValue: false }); await view.setProps({ modelValue: true }); }],
  ])('drops a late reply after %s', async (_name, change) => {
    const { fn, calls } = later();
    const view = await open({ prefill, fetchPreview: fn });
    await look(view);
    await change(view);
    const form = shown(view);
    calls[0].resolve({ sessions: [session] });
    await flushPromises();
    expect(view.find('.tlb-step2').exists()).toBe(false);
    expect(shown(view)).toEqual(form);
    expect(view.get('.tlb-step1 .tlb-btn--primary').text()).toBe('查看受影響堂次');
  });

  it('keeps the newer lookup when the older one answers or fails last', async () => {
    const { fn, calls } = later();
    const view = await open({ prefill, fetchPreview: fn });
    await look(view);
    await view.setProps({ prefill: next });
    await look(view);
    calls[1].resolve({ sessions: [{ ...session, class_session_id: 2 }] });
    await flushPromises();
    calls[0].reject(new Error('舊的錯誤'));
    await flushPromises();
    await view.get('.tlb-row__select').setValue('5');
    await view.get('.tlb-actions--wide .tlb-btn--primary').trigger('click');
    await view.get('.tlb-confirm .tlb-btn--primary').trigger('click');
    await flushPromises();
    expect(view.props('submitBatch').mock.calls[0][0].assignments.map((a) => a.class_session_id)).toEqual([2]);
    expect(view.emitted('submitted')[0].slice(1)).toEqual([{ teacher_id: 6, date_start: '2027-01-04', date_end: '2027-01-04' }, next]);
  });

  it('closes on a campus switch and drops the reply of the old campus', async () => {
    const { fn, calls } = later();
    const view = await open({ prefill, branchId: 1, fetchPreview: fn });
    await look(view);
    await view.setProps({ branchId: 2 });
    calls[0].resolve({ sessions: [session] });
    await flushPromises();
    expect(view.emitted('update:modelValue')).toEqual([[false]]);
    expect(view.find('.tlb-step2').exists()).toBe(false);
  });

  it('does not mark the next lookup with the clashes of the last one', async () => {
    const { fn, calls } = later();
    const view = await open({ prefill, fetchAvailability: fn });
    await look(view);
    await flushPromises();
    await view.get('.tlb-left select').setValue('6');
    await view.setProps({ prefill: next });
    await look(view);
    await flushPromises();
    calls[0].resolve({ busy_slots: [{ start_time: '16:00', end_time: '18:00' }] });
    await new Promise((r) => setTimeout(r, 80));
    expect(view.get('.tlb-row__select').element.value).toBe(view.get('.tlb-row__select option').element.value);
    expect(view.get('.tlb-summary__row').text()).toContain('0 / 1');
    expect(view.find('.tlb-row__tag').exists()).toBe(false);
  });
});
