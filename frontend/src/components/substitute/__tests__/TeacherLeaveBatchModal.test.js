import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { invalidateRequestScope } from '@/lib/requestScope.js';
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

describe('TeacherLeaveBatchModal bulk assignments in the same preview', () => {
  async function preview(overrides = {}) {
    const view = await open({ prefill, teachers: [...teachers, { id: 7, name: '另一位老師' }], ...overrides });
    await view.get('.tlb-step1 .tlb-btn--primary').trigger('click');
    await flushPromises();
    return {
      view, bulk: view.get('.tlb-left select'), row: view.get('.tlb-row__select'),
      submit: view.get('.tlb-actions--wide .tlb-btn--primary'),
    };
  }

  it('ignores an older free result after the new substitute was found busy', async () => {
    const pending = [];
    const { view, bulk, row, submit } = await preview({
      fetchAvailability: () => new Promise(resolve => pending.push(resolve)),
    });
    await bulk.setValue('6');
    await bulk.setValue('7');
    pending[1]({ busy_slots: [{ start_time: '17:00', end_time: '19:00' }] });
    await vi.waitFor(() => expect(view.find('.tlb-row--bad').exists()).toBe(true));
    pending[0]({ busy_slots: [] });
    await flushPromises();
    expect(row.element.value).toBe('7');
    expect(view.find('.tlb-row--bad').exists()).toBe(true);
    expect(submit.element.disabled).toBe(true);
    expect(view.props('submitBatch')).not.toHaveBeenCalled();
  });

  it('keeps the previous choice while checking and lets the user cancel a slow bulk change', async () => {
    let resolve;
    const { view, bulk, row, submit } = await preview({
      fetchAvailability: () => new Promise(r => { resolve = r; }),
    });
    await row.setValue('6');
    await bulk.setValue('7');
    expect(submit.element.disabled).toBe(true);
    expect(row.element.disabled).toBe(true);
    expect(view.get('[role="status"]').text()).toContain('查詢');
    await bulk.setValue(bulk.findAll('option')[0].element.value);
    resolve({ busy_slots: [] });
    await flushPromises();
    expect(view.get('.tlb-summary__row').text()).toContain('0 / 1');
    expect(row.element.disabled).toBe(false);
    expect(submit.element.disabled).toBe(true);
  });

  it.each(['offline', 'incomplete'])('keeps earlier manual work when a lookup is %s and retries cleanly', async failure => {
    const fetchAvailability = vi.fn().mockResolvedValue({ busy_slots: [] });
    if (failure === 'offline') fetchAvailability.mockRejectedValueOnce(new Error('network'));
    else fetchAvailability.mockResolvedValueOnce({});
    const { view, bulk, row, submit } = await preview({ fetchAvailability });
    await row.setValue('6');
    await bulk.setValue('7');
    await flushPromises();
    expect(view.get('[role="alert"]').text()).toContain('未變更');
    expect(row.element.value).toBe('6');
    expect(submit.element.disabled).toBe(true);
    await bulk.setValue('7');
    await vi.waitFor(() => expect(row.element.value).toBe('7'));
    expect(view.find('[role="alert"]').exists()).toBe(false);
    expect(submit.element.disabled).toBe(false);
  });

  it('shows partial results and submit failures before leaving the assignment screen', async () => {
    const { view, submit, row } = await preview({
      fetchPreview: vi.fn(async () => ({ sessions: [session], truncated: true })),
      submitBatch: vi.fn(async () => { throw Object.assign(new Error('時段已被使用'), { status: 422 }); }),
    });
    expect(view.text()).toContain('僅列出部分堂次');
    await row.setValue('6');
    await submit.trigger('click');
    expect(view.get('.tlb-confirm').text()).toContain('只送出畫面上的');
    expect(row.element.disabled).toBe(true);
    await view.get('.tlb-confirm .tlb-btn--primary').trigger('click');
    await flushPromises();
    expect(view.get('.tlb-actions--wide [role="alert"]').text()).toContain('時段已被使用');
    expect(row.element.value).toBe('6');
    expect(view.emitted('submitted')).toBeUndefined();
  });

  it('treats a busy slot ending at the lesson start as adjacent and resets the bulk selector after a manual edit', async () => {
    const fetchAvailability = vi.fn(async () => ({ busy_slots: [{ start_time: '14:00:00', end_time: '16:00:00' }] }));
    const { row, bulk, submit } = await preview({ fetchAvailability });
    await bulk.setValue('6');
    await flushPromises();
    expect(submit.element.disabled).toBe(false);
    await row.setValue('7');
    expect(bulk.element.selectedIndex).toBe(0);
    await bulk.setValue('6');
    await flushPromises();
    expect(row.element.value).toBe('6');
    expect(fetchAvailability).toHaveBeenCalledTimes(2);
  });

  it.each([
    { teacher_id: 9, busy_slots: [] },
    { date: '2025-01-01', busy_slots: [] },
    { busy_slots: [{}] },
    { busy_slots: [{ start_time: '19:00', end_time: '18:00' }] },
  ])('never partially applies a bulk change if the second date is invalid (%j)', async bad => {
    const sessions = [session, { ...session, class_session_id: 2 }, { ...session, class_session_id: 3, session_date: '2026-12-30' }];
    const fetchAvailability = vi.fn().mockResolvedValueOnce({ busy_slots: [] }).mockResolvedValueOnce(bad);
    const { view, bulk, submit } = await preview({ fetchPreview: async () => ({ sessions }), fetchAvailability });
    const rows = view.findAll('.tlb-row__select');
    for (const row of rows) await row.setValue('6');
    await bulk.setValue('7');
    await flushPromises();
    expect(fetchAvailability.mock.calls).toEqual([[7, '2026-12-28'], [7, '2026-12-30']]);
    expect(rows.map(row => row.element.value)).toEqual(['6', '6', '6']);
    expect(view.get('.tlb-left [role="alert"]').text()).toContain('未變更');
    expect(submit.element.disabled).toBe(true);
  });

  it('drops a reviewed batch on an account or campus round trip before the final click', async () => {
    const { view, row, submit } = await preview();
    await row.setValue('6');
    await submit.trigger('click');
    invalidateRequestScope();
    await view.get('.tlb-confirm .tlb-btn--primary').trigger('click');
    expect(view.props('submitBatch')).not.toHaveBeenCalled();
    expect(view.emitted('update:modelValue')).toEqual([[false]]);
  });

  it.each(['missing', 'offline', 'partial'])('does not announce success or resend an uncertain %s receipt', async failure => {
    const submitBatch = vi.fn(async () => {
      if (failure === 'offline') throw new TypeError('Failed to fetch');
      return failure === 'partial' ? { summary: { success: 0, fail: 1 } } : {};
    });
    const { view, row, submit } = await preview({ submitBatch });
    await row.setValue('6');
    await submit.trigger('click');
    await view.get('.tlb-confirm .tlb-btn--primary').trigger('click');
    await flushPromises();
    expect(view.emitted('submitted')).toBeUndefined();
    expect(view.get('.tlb-actions--wide [role="alert"]').text()).toContain('先核對課表');
    expect(submit.element.disabled).toBe(true);
    await submit.trigger('click');
    expect(view.find('.tlb-confirm').exists()).toBe(false);
    expect(submitBatch).toHaveBeenCalledTimes(1);
  });

  it('keeps a late save from closing or reporting to a different campus', async () => {
    let finish;
    const { view, row, submit } = await preview({ branchId: 1, submitBatch: () => new Promise(r => { finish = r; }) });
    await row.setValue('6');
    await submit.trigger('click');
    await view.get('.tlb-confirm .tlb-btn--primary').trigger('click');
    await view.setProps({ branchId: 2 });
    finish({ summary: { success: 1 } });
    await flushPromises();
    expect(view.emitted('submitted')).toBeUndefined();
    expect(view.emitted('update:modelValue')).toEqual([[false]]);
  });

  it('clears the assistant dates and notices an invalid range when opening by hand', async () => {
    const view = await open({ prefill: { ...prefill, dateStart: '2010-01-01', dateEnd: '2010-01-02' } });
    await view.setProps({ modelValue: false });
    await view.setProps({ modelValue: true, prefill: null });
    const [, start, end] = shown(view);
    expect(start).not.toBe('2010-01-01');
    expect(start).toBe(end);
    await view.get('input[type="date"]').setValue('2099-12-31');
    expect(view.get('[role="alert"]').text()).toContain('結束日期');
    expect(view.get('.tlb-step1 .tlb-btn--primary').element.disabled).toBe(true);
  });

  it('rejects a mismatched preview before assigning a substitute', async () => {
    const view = await open({ prefill, fetchPreview: async () => ({ teacher_id: 6, sessions: [session] }) });
    await view.get('.tlb-step1 .tlb-btn--primary').trigger('click');
    await flushPromises();
    expect(view.get('[role="alert"]').text()).toContain('再查詢');
    expect(view.find('.tlb-step2').exists()).toBe(false);
  });
});
