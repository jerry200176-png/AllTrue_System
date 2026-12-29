import { beforeEach, describe, expect, it, vi } from 'vitest';

import { flushPromises, mount } from '@vue/test-utils';
import { defineComponent, effectScope, h, nextTick } from 'vue';
import { invalidateRequestScope } from '../../../lib/requestScope';
import RevertModal from '../../../components/course-management/ContractAmendmentRevertModal.vue';

const authedFetch = vi.fn();
const getAccessToken = vi.fn();
vi.mock('../../../lib/authedFetch', () => ({
  authedFetch: (...a) => authedFetch(...a),
  getAccessToken: (...a) => getAccessToken(...a),
}));

import { useContractAmendment } from '../useContractAmendment';

const res = (ok, json) => ({ ok, json: async () => json });
const course = { id: 7 };
const init = (body) => ({
  method: 'POST', credentials: 'include',
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  body: JSON.stringify(body),
});
let reload, notify;
const make = () => useContractAmendment({ reload, notify });

beforeEach(() => {
  authedFetch.mockReset();
  getAccessToken.mockReset().mockResolvedValue('tok');
  reload = vi.fn(async () => {});
  notify = vi.fn();
});

describe('useContractAmendment amend', () => {
  it('open() resets preview/error and shows the modal', () => {
    const a = make();
    a.preview.value = { x: 1 }; a.error.value = 'e';
    a.open(course);
    expect([a.showModal.value, a.course.value, a.preview.value, a.error.value]).toEqual([true, course, null, '']);
  });

  it('loadPreview posts the numeric count and stores the preview', async () => {
    authedFetch.mockResolvedValue(res(true, { student_class_id: 7, new_session_count: 3 }));
    const a = make(); a.open(course);
    await a.loadPreview('3');
    expect(authedFetch).toHaveBeenCalledWith('/api/v1/student-classes/7/contract-amendment/preview', init({ new_session_count: 3 }), 'tok');
    expect(a.preview.value).toEqual({ student_class_id: 7, new_session_count: 3 });
    expect(a.previewLoading.value).toBe(false);
  });

  it('loadPreview reports login, server and fallback errors; no course sends nothing', async () => {
    const a = make();
    await a.loadPreview(3);
    expect(authedFetch).not.toHaveBeenCalled();
    a.open(course);
    getAccessToken.mockResolvedValue(undefined);
    await a.loadPreview(3);
    expect(a.error.value).toBe('登入狀態已失效，請重新登入。');
    getAccessToken.mockResolvedValue('tok');
    authedFetch.mockResolvedValueOnce(res(false, { message: 'nope' }));
    await a.loadPreview(3);
    expect(a.error.value).toBe('nope');
    authedFetch.mockResolvedValueOnce(res(false, {}));
    await a.loadPreview(3);
    expect(a.error.value).toBe('無法預覽合約調整。');
  });

  it('submit needs a preview, rejects a stale count, then posts count+reason, reloads and toasts', async () => {
    const a = make(); a.open(course);
    await a.submit({ newSessionCount: 3, reason: 'r' });
    expect(authedFetch).not.toHaveBeenCalled();
    a.preview.value = { student_class_id: 7, new_session_count: 2 };
    await a.submit({ newSessionCount: 3, reason: 'r' });
    expect(a.error.value).toBe('預覽已過期，請重新預覽後再送出。');
    expect(a.preview.value).toBeNull();
    expect(authedFetch).not.toHaveBeenCalled();

    a.preview.value = { student_class_id: 7, new_session_count: 3 };
    authedFetch.mockResolvedValue(res(true, {}));
    await a.submit({ newSessionCount: 3, reason: 'r' });
    expect(authedFetch).toHaveBeenCalledWith('/api/v1/student-classes/7/contract-amendment', init({ new_session_count: 3, reason: 'r' }), 'tok');
    expect(a.showModal.value).toBe(false);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(notify).toHaveBeenCalledWith({
      title: '合約已提前結束',
      description: '已調整為 3 堂；已上課紀錄保留，帳務未變更。',
      variant: 'success', durationMs: 7000,
    });
  });

  it('submit failure keeps the modal open with the server message and does not reload', async () => {
    const a = make(); a.open(course);
    a.preview.value = { student_class_id: 7, new_session_count: 3 };
    authedFetch.mockResolvedValue(res(false, {}));
    await a.submit({ newSessionCount: 3, reason: 'r' });
    expect(a.error.value).toBe('合約調整失敗。');
    expect(a.showModal.value).toBe(true);
    expect(reload).not.toHaveBeenCalled();
    expect(a.submitting.value).toBe(false);
  });

  it('close() is ignored while previewing or submitting', () => {
    const a = make(); a.open(course);
    a.submitting.value = true; a.close();
    expect(a.showModal.value).toBe(true);
    a.submitting.value = false; a.close();
    expect(a.showModal.value).toBe(false);
  });
});

describe('useContractAmendment revert', () => {
  it('openRevert loads the preview from revert/preview with an empty body', async () => {
    authedFetch.mockResolvedValue(res(true, { student_class_id: 7, ok: 1 }));
    const a = make();
    await a.openRevert(course);
    expect(authedFetch).toHaveBeenCalledWith('/api/v1/student-classes/7/contract-amendment/revert/preview', init({}), 'tok');
    expect(a.showRevertModal.value).toBe(true);
    expect(a.revertPreview.value).toEqual({ student_class_id: 7, ok: 1 });
    expect(a.revertLoading.value).toBe(false);
  });

  it('openRevert error uses the message, falling back to the revert copy', async () => {
    authedFetch.mockResolvedValue(res(false, {}));
    const a = make();
    await a.openRevert(course);
    expect(a.revertError.value).toBe('撤銷調整失敗。');
  });

  it('submitRevert posts the reason, closes, reloads and toasts the server message', async () => {
    authedFetch.mockResolvedValueOnce(res(true, { student_class_id: 7 }));
    const a = make();
    await a.openRevert(course);
    authedFetch.mockResolvedValue(res(true, { message: 'done' }));
    await a.submitRevert('why');
    expect(authedFetch).toHaveBeenLastCalledWith('/api/v1/student-classes/7/contract-amendment/revert', init({ reason: 'why' }), 'tok');
    expect(a.showRevertModal.value).toBe(false);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(notify).toHaveBeenCalledWith({ title: '已撤銷調整', description: 'done', variant: 'success', durationMs: 7000 });
  });

  it('submitRevert failure shows the error and does not reload', async () => {
    authedFetch.mockResolvedValueOnce(res(true, { student_class_id: 7 }));
    const a = make();
    await a.openRevert(course);
    authedFetch.mockResolvedValue(res(false, { message: 'bad' }));
    await a.submitRevert('why');
    expect(a.revertError.value).toBe('bad');
    expect(a.showRevertModal.value).toBe(true);
    expect(reload).not.toHaveBeenCalled();
  });
});

function held() {
  let resolve;
  const promise = new Promise(done => { resolve = done; });
  return { promise, resolve };
}
const result = (id, restored = 4) => res(true, {
  student_class_id: id, current_session_count: 3, restored_session_count: restored,
  current_remaining_sessions: 2, restored_remaining_sessions: 3,
  restorable_sessions_count: 1, restorable_schedules_count: 1,
});

describe('course adjustment preview ownership (#6189)', () => {
  it('closes during preview, then keeps confirmation off when the next course fails and the first arrives late', async () => {
    let a;
    const wrapper = mount(defineComponent({
      setup() {
        a = make();
        return () => h(RevertModal, {
          show: a.showRevertModal.value, course: a.revertCourse.value, preview: a.revertPreview.value,
          submitting: a.revertSubmitting.value, loadingPreview: a.revertLoading.value, errorMessage: a.revertError.value,
          onClose: () => { a.showRevertModal.value = false; }, onSubmit: a.submitRevert,
        });
      },
    }), { global: { renderStubDefaultSlot: true, stubs: { Transition: false, teleport: true } } });
    try {
      const old = held();
      authedFetch.mockReturnValueOnce(old.promise).mockResolvedValueOnce(res(false, { message: '無法預覽第二筆' }));
      const request = a.openRevert(course);
      await flushPromises();
      await wrapper.findAll('button').find((b) => b.text() === '取消').trigger('click');
      expect(a.showRevertModal.value).toBe(false);
      await a.openRevert({ id: 8, student_name: '乙' });
      await wrapper.get('textarea').setValue('核對');
      old.resolve(result(7));
      await request;
      await nextTick();
      expect(wrapper.text()).toContain('乙');
      expect(wrapper.get('[role="alert"]').text()).toBe('無法預覽第二筆');
      expect(wrapper.find('[data-testid="revert-preview"]').exists()).toBe(false);
      const confirm = wrapper.get('[data-testid="revert-submit"]');
      expect(confirm.element.disabled).toBe(true);
      await confirm.trigger('click');
      await a.submitRevert('核對');
      expect(authedFetch).toHaveBeenCalledTimes(2);
      expect(reload).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
    }
  });

  it.each([7, 8])('does not end the next pending preview or replace it with an older failure for course %i', async id => {
    const first = held(), second = held();
    authedFetch.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    const a = make();
    const earlier = a.openRevert(course);
    await flushPromises();
    a.showRevertModal.value = false;
    const later = a.openRevert({ id });
    first.resolve(res(false, { message: 'older failure' }));
    await earlier;
    expect(a.revertError.value).toBe('');
    expect(a.revertLoading.value).toBe(true);
    await a.submitRevert('too soon');
    expect(authedFetch).toHaveBeenCalledTimes(2);
    second.resolve(result(id, 5));
    await later;
    expect(a.revertPreview.value).toMatchObject({ student_class_id: id, restored_session_count: 5 });
    expect(a.revertLoading.value).toBe(false);
  });

  it('ignores a late parsed body after closing and reopening the same course', async () => {
    const body = held();
    authedFetch.mockResolvedValueOnce({ ok: true, json: () => body.promise }).mockResolvedValueOnce(result(7, 6));
    const a = make();
    const first = a.openRevert(course);
    await flushPromises();
    a.showRevertModal.value = false;
    await a.openRevert(course);
    body.resolve({ student_class_id: 7, restored_session_count: 9 });
    await first;
    expect(a.revertPreview.value.restored_session_count).toBe(6);
  });

  for (const revert of [false, true]) {
    describe(revert ? 'revert' : 'amend', () => {
      const open = (a) => {
        if (revert) return a.openRevert(course);
        a.open(course);
        return a.loadPreview(3);
      };
      const submit = (a) => revert ? a.submitRevert('why') : a.submit({ newSessionCount: 3, reason: 'why' });
      const ok = () => revert ? result(7) : res(true, { student_class_id: 7, new_session_count: 3 });

      it.each([{}, { student_class_id: 8, new_session_count: 3 }])('requires a preview for the selected course (%j)', async response => {
        const a = make();
        authedFetch.mockResolvedValueOnce(res(true, response));
        await open(a);
        expect((revert ? a.revertPreview : a.preview).value).toBeNull();
        expect((revert ? a.revertError : a.error).value).toContain('預覽已過期');
        await submit(a);
        expect(authedFetch).toHaveBeenCalledTimes(1);
      });

      it('does not dispatch a confirmation after a campus round trip during login', async () => {
        const a = make();
        authedFetch.mockResolvedValueOnce(ok());
        await open(a);
        const token = held();
        getAccessToken.mockReturnValueOnce(token.promise);
        const sent = submit(a);
        invalidateRequestScope();
        invalidateRequestScope();
        token.resolve('fresh');
        await sent;
        expect(authedFetch).toHaveBeenCalledTimes(1);
        expect(reload).not.toHaveBeenCalled();
        expect(notify).not.toHaveBeenCalled();
      });

      it('allows only one submission, and a disposed view neither refreshes nor notifies', async () => {
        const scope = effectScope();
        const a = scope.run(make);
        const response = held();
        authedFetch.mockResolvedValueOnce(ok()).mockReturnValueOnce(response.promise);
        await open(a);
        const sent = submit(a);
        await submit(a);
        await flushPromises();
        expect(authedFetch).toHaveBeenCalledTimes(2);
        scope.stop();
        response.resolve(res(true, { message: 'done' }));
        await sent;
        expect(reload).not.toHaveBeenCalled();
        expect(notify).not.toHaveBeenCalled();
      });

      it('does not show an old success after a new preview opens during refresh', async () => {
        const a = make();
        const refresh = held();
        reload.mockReturnValueOnce(refresh.promise);
        authedFetch.mockResolvedValueOnce(ok()).mockResolvedValueOnce(res(true, { message: 'done' })).mockResolvedValueOnce(ok());
        await open(a);
        const sent = submit(a);
        await flushPromises();
        expect(reload).toHaveBeenCalledTimes(1);
        await open(a);
        refresh.resolve();
        await sent;
        expect((revert ? a.showRevertModal : a.showModal).value).toBe(true);
        expect((revert ? a.revertPreview : a.preview).value.student_class_id).toBe(7);
        expect(notify).not.toHaveBeenCalled();
      });
    });
  }
});
