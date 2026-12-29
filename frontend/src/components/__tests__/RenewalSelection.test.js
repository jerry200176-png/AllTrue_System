import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, reactive, ref } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { readRenewalCourse, useRenewalSelection } from '../../composables/useRenewalSelection';

const item = (id) => ({ courseId: id, studentId: 100 + id });
const course = (id) => ({
  id, student_id: 100 + id, student_name: '學生' + id, student: { CampusID: 5 }, teacher_id: 6, teacher_name: '原老師',
  subject: '數學', status: 'active', payment_type: 'session', payment_status: 'paid', ScheduleMode: 'count',
  branch_id: 17, teaching_campus_id: 19, class_type: 'one_on_one',
});
const selection = { branchId: 5, items: [item(1), item(2), item(3)] };
const page = (id) => ({ ok: true, json: async () => ({ data: [course(id)] }) });
let visit;
afterEach(() => visit?.stop());

function setup(changes, impl) {
  const props = reactive({ initialRenewals: selection, branchId: '5', userRole: 'director', ...changes });
  const active = ref(true);
  const consume = vi.fn(() => { props.initialRenewals = null; });
  const request = vi.fn(impl || (async (path) => page(Number(new URLSearchParams(path.split('?')[1]).get('course_id')))));
  const close = vi.fn(), refresh = vi.fn(), open = vi.fn(() => true);
  visit = effectScope();
  const flow = visit.run(() => useRenewalSelection({
    props, active, consume, request, close, open, refresh, token: async () => 'test',
  }));
  return { flow, props, active, consume, request, open, close, refresh };
}

describe('逐門核對與切換', () => {
  it('loads just one verified course, preserves teaching campus and advances once at a time', async () => {
    const { flow, request, consume, open, close, refresh } = setup();
    await flushPromises();
    expect(consume).toHaveBeenCalledTimes(1);
    expect(request).toHaveBeenCalledTimes(1);
    expect(request.mock.calls[0][0]).toBe('/api/v1/student-classes?student_id=101&course_id=1&campus_id=5');
    expect(request.mock.calls[0][1].method).toBeUndefined();
    expect(open).toHaveBeenLastCalledWith(course(1));
    expect(flow.scope.progress).toBe('第 1/3 門');
    const one = flow.scope;
    const pending = flow.advance(true);
    flow.advance(true);
    expect(one.signal.aborted).toBe(true);
    await pending;
    expect(flow.scope.progress).toBe('第 2/3 門');
    expect(open).toHaveBeenCalledTimes(2);
    expect(close).toHaveBeenCalledOnce();
    expect(flow.reviewed).toBe(1);
    await flow.advance(true);
    await flow.advance();
    expect(flow.summary).toBe('已建立 2 門，略過 1 門');
    expect(flow.scope).toBeNull();
    expect(refresh).toHaveBeenCalledOnce();
    expect(request).toHaveBeenCalledTimes(3);
  });

  it.each([{ userRole: 'teacher' }, { branchId: 6 },
    { initialRenewals: { branchId: 5, items: [item(2), item(2)] } },
    { initialRenewals: { branchId: 5, items: [item(0)] } },
    { initialRenewals: { branchId: 5, items: [] } }])('discards invalid scope %j', async (change) => {
    const { flow, open, request } = setup(change);
    await flushPromises();
    expect(flow.summary).toContain('重新選取');
    expect(open).not.toHaveBeenCalled();
    expect(request).not.toHaveBeenCalled();
  });

  it('can renew a naturally completed paid contract, but not one closed or replaced', () => {
    const done = { ...course(1), remaining_sessions: 0, remaining_minutes: 0, history_reason: 'completed', is_active_course: false };
    const scope = { ...item(1), branchId: 5 };
    expect(readRenewalCourse([done], scope)).toEqual(done);
    for (const change of [{ Stop: 1 }, { payment_status: 'unpaid' }, { remaining_minutes: 30 },
      { closed_reason: 'settled' }, { history_reason: 'closed' }, { renewed_by_newer_course: true }]) {
      expect(() => readRenewalCourse([{ ...done, ...change }], scope)).toThrow('重新選取');
    }
  });

  it.each([{ id: 7 }, { student_id: 5 }, { student: { CampusID: 19 } }, { payment_type: 'monthly' },
    { status: 'inactive' }, { is_active_course: false }, { package_id: 4 }, { PackageID: 1 }, { payment_status: 'unpaid' },
    { usage_balance_status: 'review_required' }, { class_type: 'trial' }, { class_type: 'tutoring' }])('fails closed on %j', (change) => {
    expect(() => readRenewalCourse([{ ...course(1), ...change }], { ...item(1), branchId: 5 })).toThrow('重新選取');
  });

  it.each(['campus', 'role', 'visit', 'unmount'])('retires pending reads when switching %s', async change => {
    let answer;
    const { open, props, active, flow, request } = setup({}, () => new Promise(resolve => { answer = resolve; }));
    await flushPromises();
    const ticket = flow.scope;
    if (change === 'campus') { props.branchId = 6; props.branchId = 5; }
    if (change === 'role') { props.userRole = 'teacher'; props.userRole = 'director'; }
    if (change === 'visit') { active.value = false; await nextTick(); active.value = true; }
    if (change === 'unmount') visit.stop();
    answer(page(1));
    await flushPromises();
    expect(ticket.signal.aborted).toBe(true);
    expect(open).not.toHaveBeenCalled();
    expect(request).toHaveBeenCalledOnce();
    expect(flow.scope).toBeNull();
  });

  it('allows only one lookup and retains unresolved results in the final count', async () => {
    const { flow } = setup();
    await flushPromises();
    let respond;
    const check = vi.fn(() => new Promise(resolve => { respond = resolve; }));
    flow.hold(check);
    const result = flow.recheck();
    await flow.recheck();
    await flow.advance();
    expect(flow.scope.courseId).toBe(1);
    respond('待核對');
    expect(await result).toBe('待核對');
    expect(check).toHaveBeenCalledOnce();
    flow.stop();
    expect(flow.summary).toBe('已建立 0 門，略過 2 門，待核對 1 門');
  });

  it('keeps a failed read on its own item and does not forward internal errors', async () => {
    const request = vi.fn().mockRejectedValueOnce(new Error('private')).mockResolvedValueOnce(page(1));
    const { flow, open } = setup({}, request);
    await flushPromises();
    expect(flow.scope.courseId).toBe(1);
    expect(flow.problem).toContain('重查');
    expect(open).not.toHaveBeenCalled();
    await flow.retry();
    expect(open).toHaveBeenCalledWith(course(1));
    expect(flow.problem).toBe('');
  });
});
