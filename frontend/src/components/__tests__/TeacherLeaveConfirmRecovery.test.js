import { afterEach, describe, expect, it, vi } from 'vitest';
import fc from 'fast-check';
import { flushPromises, mount } from '@vue/test-utils';
import TeacherLeaveConfirmCard from '../TeacherLeaveConfirmCard.vue';
import { authedFetchRetry401 as request } from '../../lib/authedFetch';

vi.mock('../../lib/authedFetch', () => ({ authedFetchRetry401: vi.fn() }));

const pending = [42, 43].map((id) => ({
  id, student_name: '練習學生' + id, status: 'teacher_pending',
  lesson: { date: '2026-12-18', start_time: '14:00', end_time: '16:00' },
}));
const response = (data, status = 200) => ({ ok: status === 200, status, json: async () => ({ data }) });
const options = (date) => ({ suggested_slots: [{ date, start_time: '14:00', end_time: '16:00' }] });
const writeCount = () => request.mock.calls.filter(([, opts]) => opts?.method === 'POST').length;
let view;
const item = (id) => view.find(`[data-testid="${id}"]`);
const click = async (id) => {
  await item(id).trigger('click');
  await flushPromises();
};
const show = async (...responses) => {
  for (const r of responses) request.mockResolvedValueOnce(r);
  view = mount(TeacherLeaveConfirmCard);
  await flushPromises();
};

afterEach(() => {
  view?.unmount();
  request.mockReset();
  vi.useRealTimers();
});

describe('Teacher leave read recovery (#6224)', () => {
  it.each([response(null, 503), response({}), response([null])])('keeps a failed queue visible until a valid empty read', async (bad) => {
    await show(bad, response([]));
    expect(item('teacher-leave-pending-error').exists()).toBe(true);
    await click('teacher-leave-retry-pending');
    expect(item('teacher-leave-confirm-section').exists()).toBe(false);
    expect(request.mock.calls.map(([url]) => url)).toEqual(Array(2).fill('/api/v1/leave-cases/pending'));
    expect(writeCount()).toBe(0);
  });

  it('recovers a timed out queue without a background retry', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    request.mockImplementationOnce((_, { signal }) => new Promise((resolve, reject) => {
      signal?.addEventListener('abort', () => reject(new Error('connection ended')));
    }));
    await show(response(pending));
    await vi.advanceTimersByTimeAsync(30_000);
    await flushPromises();
    expect(request).toHaveBeenCalledTimes(1);
    await click('teacher-leave-retry-pending');
    expect(item('teacher-leave-count').text()).toContain('2 筆');
    expect(writeCount()).toBe(0);
  });

  it.each([response(null, 503), response({}), response({ suggested_slots: [null] }),
    response(options('2026-02-30')), response(options(['2026-12-22']))])(
    'keeps the teacher’s manual entry when a suggestion read recovers', async (bad) => {
      await show(response(pending), bad, response(options('2026-12-23')), response({ id: 42, status: 'parent_choosing' }));
      await click('teacher-leave-open-42');
      expect(item('teacher-leave-no-suggestions').exists()).toBe(false);
      expect(item('teacher-leave-suggestion-error').exists()).toBe(true);
      await item('slot-date-0').setValue('2026-12-22');
      await click('teacher-leave-retry-suggestions');
      expect(item('slot-date-0').element.value).toBe('2026-12-22');
      expect(item('suggested-slot-0').element.checked).toBe(false);
      expect(writeCount()).toBe(0);
      await click('teacher-leave-submit-42');
      expect(JSON.parse(request.mock.calls.at(-1)[1].body).slots).toEqual([
        { date: '2026-12-22', start_time: '14:00', end_time: '16:00' },
      ]);
      expect(writeCount()).toBe(1);
    });

  it('never treats a closed case as a scheduling failure and refreshes the list without posting', async () => {
    await show(response(pending), response(null, 409), response([pending[1]]));
    await click('teacher-leave-open-42');
    expect(item('teacher-leave-submit-42').exists()).toBe(false);
    await click('teacher-leave-retry-pending');
    expect(item('teacher-leave-case-42').exists()).toBe(false);
    expect(item('teacher-leave-case-43').exists()).toBe(true);
    expect(writeCount()).toBe(0);
  });

  it.each([false, true])('ignores late body parsing after changing cases, including a return to the first case (%s)', async (back) => {
    let finish;
    const slow = { ok: true, json: () => new Promise((resolve) => { finish = resolve; }) };
    await show(response(pending), slow, response(options('2026-12-20')), response(options('2026-12-21')));
    await click('teacher-leave-open-42');
    await click('teacher-leave-open-43');
    if (back) await click('teacher-leave-open-42');
    finish({ data: options('2026-12-31') });
    await flushPromises();
    const id = back ? 42 : 43;
    request.mockReset().mockResolvedValueOnce(response({ id, status: 'parent_choosing' }));
    await click('teacher-leave-submit-' + id);
    expect(JSON.parse(request.mock.calls[0][1].body).slots[0].date).toBe(back ? '2026-12-21' : '2026-12-20');
  });

  it('keeps edits for a live case on manual refresh but discards them after it leaves the pending list', async () => {
    await show(response(pending), response({ suggested_slots: [] }), response(pending), response([pending[1]]),
      response(pending), response(options('2026-12-26')));
    await click('teacher-leave-open-42');
    await item('slot-date-0').setValue('2026-12-22');
    await view.vm.refresh();
    expect(item('slot-date-0').element.value).toBe('2026-12-22');
    await view.vm.refresh();
    expect(item('teacher-leave-case-42').exists()).toBe(false);
    await view.vm.refresh();
    expect(item('teacher-leave-editor-42').exists()).toBe(false);
    await click('teacher-leave-open-42');
    expect(item('suggested-slot-0').exists()).toBe(true);
    expect(writeCount()).toBe(0);
  });

  it('ends the outstanding read when closing the editor or leaving the page', async () => {
    let signal;
    await show(response(pending));
    request.mockImplementation((_, init) => {
      signal = init.signal;
      return new Promise((resolve) => signal?.addEventListener('abort', () => resolve(response(options('2026-12-29')))));
    });
    await click('teacher-leave-open-42');
    await view.get('[data-testid="teacher-leave-editor-42"]').findAll('button').find((b) => b.text() === '取消').trigger('click');
    expect(signal.aborted).toBe(true);
    await click('teacher-leave-open-43');
    view.unmount();
    view = null;
    expect(signal.aborted).toBe(true);
    expect(writeCount()).toBe(0);
  });

  it('sends only the last editor’s times across arbitrary late responses', async () => {
    await fc.assert(fc.asyncProperty(fc.uniqueArray(fc.integer({ min: 1, max: 8 }), {
      minLength: 2, maxLength: 7,
    }), async (order) => {
      request.mockReset();
      await show(response(pending));
      const late = [];
      for (let i = 0; i < order.length; i += 1) {
        const { promise, resolve } = Promise.withResolvers();
        late.push({ order: order[i], finish: () => resolve({ data: options('2026-12-2' + i) }) });
        request.mockResolvedValueOnce({ ok: true, json: () => promise });
        await click('teacher-leave-open-' + (42 + i % 2));
      }
      const id = 42 + order.length % 2;
      request.mockResolvedValueOnce(response(options('2026-12-31')))
        .mockResolvedValueOnce(response({ id, status: 'parent_choosing' }));
      await click('teacher-leave-open-' + id);
      late.sort((a, b) => a.order - b.order).forEach(action => action.finish());
      await flushPromises();
      await click('teacher-leave-submit-' + id);
      const [url, init] = request.mock.calls.at(-1);
      expect(writeCount()).toBe(1);
      expect(url).toBe(`/api/v1/leave-cases/${id}/teacher-confirm`);
      expect(JSON.parse(init.body).slots).toEqual(options('2026-12-31').suggested_slots);
      view.unmount();
      view = null;
    }), { seed: 622401, numRuns: 24 });
  });

  it('never reuses confirmation keys for a changed selection after an uncertain reply', async () => {
    await show(response(pending), response(options('2026-12-23')), response(null, 503), response(pending),
      response(null, 503), response(pending), response({ id: 42, status: 'teacher_confirmed' }));
    await click('teacher-leave-open-42');
    await click('teacher-leave-submit-42');
    await click('teacher-leave-retry-pending');
    await click('teacher-leave-submit-42');
    await click('teacher-leave-retry-pending');
    await click('teacher-leave-confirm-only-42');
    const [first, retry, changed] = request.mock.calls.filter(([, init]) => init.method === 'POST')
      .map(([, init]) => JSON.parse(init.body));
    expect(retry).toEqual(first);
    expect(changed.slots).toEqual([]);
    expect(changed.request_key).not.toEqual(first.request_key);
  });

  it('cannot mistake interrupted suggestions for a successful empty list when the queue recovers', async () => {
    await show(response(pending));
    request.mockImplementationOnce((_, init) => new Promise((resolve) => {
      init.signal.addEventListener('abort', () => resolve(response(options('2026-12-24'))));
    })).mockResolvedValueOnce(response(null, 503)).mockResolvedValueOnce(response(pending));
    await click('teacher-leave-open-42');
    await view.vm.refresh();
    await flushPromises();
    await click('teacher-leave-retry-pending');
    expect(item('teacher-leave-no-suggestions').exists()).toBe(false);
    expect(item('teacher-leave-retry-suggestions').exists()).toBe(true);
    expect(writeCount()).toBe(0);
  });

  it('does not repeat a write when its response was lost', async () => {
    await show(response(pending), response(options('2026-12-22')));
    await click('teacher-leave-open-42');
    request.mockRejectedValueOnce(new Error('disconnected')).mockResolvedValueOnce(response([pending[1]]));
    await click('teacher-leave-submit-42');
    expect(item('teacher-leave-success').exists()).toBe(false);
    await click('teacher-leave-retry-pending');
    expect(item('teacher-leave-case-42').exists()).toBe(false);
    expect(writeCount()).toBe(1);
  });

  it('does not lose the active case during a submission or report success for a different case', async () => {
    let finish;
    const slow = { ok: true, json: () => new Promise((resolve) => { finish = resolve; }) };
    await show(response(pending), response(options('2026-12-21')), slow, response(pending));
    await click('teacher-leave-open-42');
    await click('teacher-leave-submit-42');
    expect(item('teacher-leave-open-43').element.disabled).toBe(true);
    finish({ data: { id: 43, status: 'parent_choosing' } });
    await flushPromises();
    expect(item('teacher-leave-success').exists()).toBe(false);
    await click('teacher-leave-retry-pending');
    expect(item('teacher-leave-case-42').exists()).toBe(true);
    expect(writeCount()).toBe(1);
  });
});
