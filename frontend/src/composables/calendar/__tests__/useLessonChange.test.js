import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { substitutionUndo } from '@/lib/substituteApi';
import { invalidateRequestScope } from '@/lib/requestScope';
import { calendarLessonForm, useLessonChange } from '../useLessonChange';

const today = '2099-04-12';
const tomorrow = '2099-04-13';
const teachers = ids => ids.map(id => ({ id, name: '老師 ' + id }));
const result = (ids, date) => ({ date, teachers: ids.map(teacher_id => ({ teacher_id, busy_slots: [] })) });
const batch = async (ids, date) => result(ids, date);
const scopes = [];
afterEach(() => { for (const s of scopes.splice(0)) s.stop(); });

function setup(opts = {}) {
  const scope = effectScope();
  scopes.push(scope);
  const form = ref({
    session_id: 123, student_id: 7, session_date: today, start_time: '17:15', end_time: '19:00',
    new_date: today, new_start: '17:15', duration_hours: 1.75, teacher_id: 1, class_type: 'one_on_one',
    course: { teacher_id: 1 }, ...opts.form,
  });
  const dependencies = {
    form, branchId: ref(2), open: ref(true), teachers: ref(teachers(opts.ids ?? [1, 2, 3])),
    fetchBatch: vi.fn(opts.fetchBatch || batch), close: vi.fn(), submitTime: vi.fn(),
    submitTeacher: vi.fn(async (_, request) => request.complete()),
  };
  const edit = scope.run(() => useLessonChange(dependencies));
  return { edit, ...dependencies };
}

async function changeTeacher(edit, id = 2) {
  edit.keep = false;
  await nextTick();
  await flushPromises();
  edit.selection = String(id);
}

describe('one lesson, one write (#6698)', () => {
  it('rejects a no-op, preserves a quarter-hour start, and keeps time-only on the reschedule API', async () => {
    const { edit, form, submitTime, submitTeacher, fetchBatch } = setup();
    expect(edit.keep).toBe(true);
    expect(edit.ready).toBe(false);
    await edit.submit();
    expect(submitTime).not.toHaveBeenCalled();
    form.value.new_date = tomorrow;
    await edit.submit();
    expect(submitTime).toHaveBeenCalledOnce();
    expect(submitTeacher).not.toHaveBeenCalled();
    expect(fetchBatch).not.toHaveBeenCalled();
  });

  it.each([true, false])('selects at the destination slot and writes once with a time change = %s', async move => {
    const { edit, form, submitTeacher, fetchBatch, submitTime, close } = setup();
    if (move) Object.assign(form.value, { new_date: tomorrow, new_start: '18:00' });
    await changeTeacher(edit);
    edit.reason = '  換老師  ';
    const target = move ? tomorrow : today;
    expect(fetchBatch).toHaveBeenCalledWith([2, 3], target, {
      excludeStudentId: 7, classType: 'one_on_one',
      startTime: move ? '18:00' : '17:15', endTime: move ? '19:45' : '19:00',
    });
    expect(edit.ready).toBe(true);
    await Promise.all([edit.submit(), edit.submit()]);
    expect(submitTime).not.toHaveBeenCalled();
    expect(submitTeacher).toHaveBeenCalledOnce();
    expect(submitTeacher).toHaveBeenCalledWith({
      substitute_teacher_id: 2, reason: '換老師',
      ...(move ? { new_date: tomorrow, new_start_time: '18:00', new_end_time: '19:45' } : {}),
    }, expect.objectContaining({ sessionId: 123 }));
    expect(close).toHaveBeenCalledOnce();
  });

  it('never turns failed, partial or malformed reads into available teachers', async () => {
    const { edit, submitTeacher, fetchBatch } = setup({ fetchBatch: async () => { throw new Error('offline'); } });
    await changeTeacher(edit);
    expect(edit.ready).toBe(false);
    expect(edit.choices).toEqual([]);
    expect(edit.lookupError).toBeTruthy();
    await edit.submit();
    expect(submitTeacher).not.toHaveBeenCalled();
    fetchBatch.mockResolvedValueOnce({ date: today, teachers: [
      { teacher_id: 2, busy_slots: [{}] }, { teacher_id: 4, busy_slots: [] },
    ] });
    await edit.retry();
    expect(edit.choices).toEqual([]);
    fetchBatch.mockImplementation(batch);
    await edit.retry();
    expect(edit.choices.map(t => t.id)).toEqual([2, 3]);
    expect(edit.ready).toBe(false);
  });

  it('filters collisions, allows mixed group capacity and rejects a different campus', async () => {
    const slot = { start_time: '17:00', end_time: '18:00', class_type: 'one_on_two', campus_id: 2, remaining_capacity: 0 };
    const { edit } = setup({
      ids: [1, 2, 3, 4, 5], form: { class_type: 'one_on_three' },
      fetchBatch: async () => ({ date: today, teachers: [
        { teacher_id: 2, busy_slots: [{ ...slot, class_type: 'one_on_one' }] },
        { teacher_id: 3, busy_slots: [slot] },
        { teacher_id: 4, busy_slots: [{ ...slot, campus_id: 9 }] },
        { teacher_id: 5, busy_slots: [{ ...slot, start_time: '19:00', end_time: '21:00' }] },
      ] }),
    });
    await changeTeacher(edit);
    expect(edit.choices.map(t => t.id)).toEqual([3, 5]);
    expect(edit.ready).toBe(false);
  });

  it('splits batches at 30, ignores duplicate identities, clears the teacher on time or scope change', async () => {
    const { edit, form, branchId, fetchBatch, submitTeacher } = setup({ ids: [...Array.from({ length: 34 }, (_, n) => n + 1), 2] });
    await changeTeacher(edit);
    expect(fetchBatch.mock.calls.map(([ids]) => ids.length)).toEqual([30, 3]);
    form.value.new_start = '16:00';
    expect(edit.ready).toBe(false);
    await flushPromises();
    expect(edit.selection).toBe('');
    edit.selection = 2;
    branchId.value = 3;
    branchId.value = 2;
    await edit.submit();
    expect(submitTeacher).not.toHaveBeenCalled();
  });

  it('ignores a delayed response after two edits and a new login', async () => {
    let finish;
    const { edit, form, fetchBatch, submitTeacher } = setup();
    fetchBatch.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    edit.keep = false;
    await nextTick();
    form.value.new_date = tomorrow;
    await flushPromises();
    finish(result([2], today));
    await flushPromises();
    expect(edit.choices.map(t => t.id)).toEqual([2, 3]);
    edit.selection = '2';
    invalidateRequestScope();
    await edit.submit();
    expect(submitTeacher).not.toHaveBeenCalled();
  });

  it('keeps the original teacher only as a restore option on a real unchanged substitution', async () => {
    for (const real of [false, true]) {
      const { edit, form } = setup({ form: { teacher_id: 2, substitute_notice: real } });
      await changeTeacher(edit, 1);
      expect(edit.choices.map(t => t.id)).toEqual(real ? [1, 3] : [3]);
      expect(edit.ready).toBe(real);
      form.value.new_date = tomorrow;
      await flushPromises();
      expect(edit.choices.map(t => t.id)).toEqual([3]);
    }
  });

  it.each(['busy', 'offline', 'former teacher', 'missing result'])('corrects a real historical substitute despite %s without freeing a new assignment', async mode => {
    const date = '2020-04-13';
    const { edit, form, submitTeacher, fetchBatch } = setup({
      form: { teacher_id: 2, substitute_notice: true, session_date: date, new_date: date },
      ids: mode === 'former teacher' ? [2, 3] : [1, 2, 3],
      fetchBatch: async ids => {
        if (mode === 'offline') throw new Error('offline');
        return { date, teachers: mode === 'missing result' ? [] : ids.map(teacher_id => ({
          teacher_id, busy_slots: [{ start_time: '17:15', end_time: '19:00', campus_id: 2, class_type: 'one_on_one' }],
        })) };
      },
    });
    await changeTeacher(edit, 1);
    expect(edit.choices.map(t => t.id)).toEqual([1]);
    expect(edit.ready).toBe(true);
    expect(edit.label).toBe('回正班老師');
    expect(fetchBatch).toHaveBeenCalledWith([3], date, expect.anything());
    await edit.submit();
    expect(submitTeacher).toHaveBeenCalledWith({ substitute_teacher_id: 1, reason: null }, expect.objectContaining({ sessionId: 123 }));
    form.value.new_start = '17:30';
    await flushPromises();
    expect(edit.ready).toBe(false);
    expect(edit.choices).toEqual([]);
  });

  it('keeps current and future conflicts blocked, including the minute before the Taipei end time', async () => {
    const date = '2026-04-13';
    const now = vi.spyOn(Date, 'now').mockReturnValue(Date.parse(date + 'T18:59:59+08:00'));
    try {
      for (const [ended, real] of [[false, true], [true, true], [true, false]]) {
        if (ended) now.mockReturnValue(Date.parse(date + 'T19:00:00+08:00'));
        const { edit } = setup({ form: { teacher_id: 2, substitute_notice: real, session_date: date, new_date: date },
          fetchBatch: async () => ({ date, teachers: [] }) });
        await changeTeacher(edit, 1);
        expect(edit.ready).toBe(ended && real);
      }
    } finally { now.mockRestore(); }
  });

  it('blocks invalid end time and an unidentified occurrence', async () => {
    const { form, edit, submitTeacher, fetchBatch } = setup({ form: { session_id: null } });
    await changeTeacher(edit);
    await edit.submit();
    expect(submitTeacher).not.toHaveBeenCalled();
    expect(fetchBatch).not.toHaveBeenCalled();
    edit.keep = true;
    form.value.new_start = '23:15';
    expect(edit.ready).toBe(false);
  });

  it('does not close another lesson or auto-resend after a rejection', async () => {
    const { edit, form, submitTeacher, close } = setup();
    await changeTeacher(edit);
    submitTeacher.mockImplementationOnce(async (_, r) => r.fail('時段已滿'));
    await edit.submit();
    expect(edit.error).toContain('已滿');
    expect(close).not.toHaveBeenCalled();
    let resolve;
    submitTeacher.mockImplementationOnce((_, r) => new Promise(done => { resolve = () => { r.complete(); done(); }; }));
    const pending = edit.submit();
    await nextTick();
    form.value = { ...form.value, session_id: 132 };
    resolve();
    await pending;
    expect(close).not.toHaveBeenCalled();
    expect(edit.keep).toBe(true);
    expect(submitTeacher).toHaveBeenCalledTimes(2);
  });
});

it('prefers the clicked session over a rounded contract slot', () => {
  const form = calendarLessonForm({ original_start: '17:30', original_end: '19:30', duration_hours: 2 },
    { occurrence_teacher_id: 2, teacher_id: 1 }, { id: 12, start_time: '17:15:00', end_time: '18:15:00', teacher_id: 2 }, 'Test');
  expect(form).toMatchObject({ original_start: '17:15', new_start: '17:15', duration_hours: 1, session_id: 12, teacher_id: 2 });
  expect(calendarLessonForm({}, {}, null, '').session_id).toBeNull();
});

it.each([null, {}, { class_session_id: 124, substitute_teacher_id: 2 }, { class_session_id: 123, substitute_teacher_id: 1 }])(
  'never retries an unconfirmed response %o', async reply => {
    const { edit, close, submitTeacher } = setup();
    await changeTeacher(edit);
    submitTeacher.mockImplementationOnce((_, r) => { if (r.accept(reply)) r.complete(); });
    await edit.submit();
    expect(edit.uncertain).toBe(true);
    await edit.submit();
    expect(submitTeacher).toHaveBeenCalledOnce();
    expect(close).not.toHaveBeenCalled();
  });

describe('undo for the same substitution', () => {
  it('does not offer undo without a server revision', () => {
    expect(substitutionUndo(1, null, vi.fn())).toBeUndefined();
  });

  it('will not send an old undo after switching away and back', async () => {
    const refresh = vi.fn();
    const undo = substitutionUndo(1, 'original', refresh);
    invalidateRequestScope();
    invalidateRequestScope();
    await expect(undo()).rejects.toThrow('帳號或分校已切換');
    expect(refresh).not.toHaveBeenCalled();
  });
});
