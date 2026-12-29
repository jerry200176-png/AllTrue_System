import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { readFileSync } from 'node:fs';

// Only the network and the session are faked: the real authedFetch builds the Authorization header (a token passed
// as an un-awaited Promise once went out as "Bearer [object Promise]").
const authedFetch = vi.fn();
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: (...a) => authedFetch(...a) }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'tok-1' } } }) } } }));
import { invalidateRequestScope } from '../../lib/requestScope.js';
import WaiveCourseDialog from '../tuition/WaiveCourseDialog.vue';

const json = (status, body) => ({ ok: status < 300, status, json: async () => body });
const q = (id) => document.querySelector(`[data-testid="${id}"]`);
const posts = () => authedFetch.mock.calls.filter(([, init]) => init?.method === 'POST');
const later = () => {
  let finish;
  const response = new Promise((resolve) => { finish = resolve; });
  return { response, finish };
};

let w;
const open = async (course = { id: 7, student_name: '學生甲', subject: '數學' }) => {
  w = mount(WaiveCourseDialog, { props: { course }, attachTo: document.body });
  await flushPromises();
};
const type = async (text) => {
  const t = document.querySelector('#tc-waive-reason');
  t.value = text;
  t.dispatchEvent(new Event('input'));
  await flushPromises();
};

describe('WaiveCourseDialog (改成不收), shared by 帳務中心 and 課程管理', () => {
  beforeEach(() => { authedFetch.mockReset(); });
  afterEach(() => { w?.unmount(); w = null; });

  it('needs the server amount and a reason, then posts both and reports waived once', async () => {
    authedFetch
      .mockResolvedValueOnce(json(200, { data: [{ student_class_id: 7, waivable_amount: 4400 }] }))
      .mockResolvedValueOnce(json(200, { message: '已確認不收', student_class_id: 7, outstanding_amount: 4400 }));
    await open();
    expect(authedFetch.mock.calls[0][0]).toBe('/api/v1/accounting/settled-courses?course_id=7');
    expect(new Headers(authedFetch.mock.calls[0][1].headers).get('Authorization')).toBe('Bearer tok-1');
    expect(q('tc-waive-amount').textContent).toContain('4,400');
    expect(q('tc-waive-confirm').disabled).toBe(true); // no reason yet
    await type('學生不上了');
    q('tc-waive-confirm').click();
    await flushPromises();
    q('tc-waive-confirm').click(); // locked after success; must not double-POST
    await flushPromises();
    expect(posts()).toHaveLength(1);
    const [url, init] = posts()[0];
    expect(url).toBe('/api/v1/accounting/courses/7/waive');
    expect(JSON.parse(init.body)).toEqual({ reason: '學生不上了', expected_amount: 4400 });
    expect(new Headers(init.headers).get('Authorization')).toBe('Bearer tok-1');
    expect(w.emitted('waived')).toHaveLength(1);
  });

  it('cannot be confirmed without the amount, and locks stale 409 conflict with the server message', async () => {
    authedFetch.mockResolvedValueOnce(json(500, {}));
    await open();
    await type('學生不上了');
    expect(q('tc-waive-confirm').disabled).toBe(true);
    w.unmount();

    authedFetch.mockReset();
    authedFetch
      .mockResolvedValueOnce(json(200, { data: [{ student_class_id: 7, waivable_amount: 100 }] }))
      .mockResolvedValueOnce(json(409, { message: '金額已變動，請重新整理' }));
    await open();
    await type('學生不上了');
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(q('tc-waive-error').textContent).toBe('金額已變動，請重新整理');
    expect(q('tc-waive-confirm').disabled).toBe(true);
    expect(w.emitted('waived')).toBeUndefined();
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(posts()).toHaveLength(1);
  });

  it('discards a late amount lookup after switching or reopening a course', async () => {
    const slow = later();
    authedFetch.mockReturnValueOnce(slow.response);
    w = mount(WaiveCourseDialog, { props: { course: { id: 7, student_name: '甲', subject: '數學' } }, attachTo: document.body });
    await flushPromises();

    authedFetch.mockResolvedValueOnce(json(200, { data: [{ student_class_id: 8, waivable_amount: 1900 }] }));
    await w.setProps({ course: { id: 8, student_name: '乙', subject: '英文' } });
    await flushPromises();

    slow.finish(json(200, { data: [{ student_class_id: 7, waivable_amount: 9999 }] }));
    await flushPromises();
    expect(q('tc-waive-amount').textContent).toContain('1,900');
    expect(posts()).toHaveLength(0);
  });

  it('clears draft fields and discards an in-flight POST completion when course changes', async () => {
    authedFetch.mockResolvedValueOnce(json(200, { data: [{ student_class_id: 7, waivable_amount: 3200 }] }));
    await open();
    await type('舊課程原因');
    const pendingPost = later();
    authedFetch.mockReturnValueOnce(pendingPost.response);
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(posts()).toHaveLength(1);

    authedFetch.mockResolvedValueOnce(json(200, { data: [{ student_class_id: 9, waivable_amount: 1500 }] }));
    await w.setProps({ course: { id: 9, student_name: '丙', subject: '物理' } });
    await flushPromises();

    pendingPost.finish(json(200, { message: '已確認不收', student_class_id: 7, outstanding_amount: 3200 }));
    await flushPromises();
    expect(w.emitted('waived')).toBeUndefined();
    expect(document.querySelector('#tc-waive-reason').value).toBe('');
    expect(q('tc-waive-amount').textContent).toContain('1,500');
  });

  it('blocks submission if campus or session scope changes while open', async () => {
    authedFetch.mockResolvedValueOnce(json(200, { data: [{ student_class_id: 7, waivable_amount: 2100 }] }));
    await open();
    await type('學生轉學');
    invalidateRequestScope();
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(posts()).toHaveLength(0);
    expect(q('tc-waive-error').textContent).toContain('分校');
    expect(q('tc-waive-confirm').disabled).toBe(true);
  });

  it.each([
    { label: 'missing', row: { student_class_id: 7 } },
    { label: 'zero', row: { student_class_id: 7, waivable_amount: 0 } },
    { label: 'negative', row: { student_class_id: 7, waivable_amount: -50 } },
    { label: 'string', row: { student_class_id: 7, waivable_amount: '4400' } },
    { label: 'missing course id', row: { waivable_amount: 4400 } },
    { label: 'string course id', row: { student_class_id: '7', waivable_amount: 4400 } },
    { label: 'wrong course', row: { student_class_id: 99, waivable_amount: 4400 } },
  ])('fails closed when settled-courses returns invalid waivable_amount ($label)', async ({ row }) => {
    authedFetch.mockResolvedValueOnce(json(200, { data: [row] }));
    await open();
    await type('學生不上了');
    expect(q('tc-waive-amount').textContent).toContain('無法取得不收金額');
    expect(q('tc-waive-confirm').disabled).toBe(true);
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(posts()).toHaveLength(0);
  });

  it.each(['disconnect', '502', 'unreadable', 'empty-200', 'wrong-course', 'wrong-amount'])(
    'holds and blocks repeat submit when POST result is uncertain (%s)',
    async (kind) => {
      authedFetch.mockResolvedValueOnce(json(200, { data: [{ student_class_id: 7, waivable_amount: 4400 }] }));
      await open();
      await type('學生不上了');
      if (kind === 'disconnect') authedFetch.mockRejectedValueOnce(new Error('network'));
      if (kind === '502') authedFetch.mockResolvedValueOnce(json(502, {}));
      if (kind === 'unreadable') authedFetch.mockResolvedValueOnce({ ok: true, status: 200, json: async () => { throw new Error('bad'); } });
      if (kind === 'empty-200') authedFetch.mockResolvedValueOnce(json(200, {}));
      if (kind === 'wrong-course') authedFetch.mockResolvedValueOnce(json(200, { student_class_id: 8, outstanding_amount: 4400 }));
      if (kind === 'wrong-amount') authedFetch.mockResolvedValueOnce(json(200, { student_class_id: 7, outstanding_amount: 1 }));

      q('tc-waive-confirm').click();
      await flushPromises();
      expect(w.emitted('waived')).toBeUndefined();
      expect(q('tc-waive-error').textContent).toContain('核對');
      expect(q('tc-waive-confirm').disabled).toBe(true);
      expect(document.querySelector('#tc-waive-reason').disabled).toBe(true);

      q('tc-waive-confirm').click();
      await flushPromises();
      expect(posts()).toHaveLength(1);
    },
  );

  it('keeps explicit 422 validation errors editable and accepts a verified retry once', async () => {
    authedFetch.mockResolvedValueOnce(json(200, { data: [{ student_class_id: 7, waivable_amount: 4400 }] }));
    await open();
    await type('原因');
    authedFetch.mockResolvedValueOnce(json(422, { message: '請先完成過去未點名堂次' }));
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(q('tc-waive-error').textContent).toContain('未點名');
    expect(q('tc-waive-confirm').disabled).toBe(false);
    expect(w.emitted('waived')).toBeUndefined();

    authedFetch.mockResolvedValueOnce(json(200, { message: '已確認不收', student_class_id: 7, outstanding_amount: 4400 }));
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(posts()).toHaveLength(2);
    expect(w.emitted('waived')).toHaveLength(1);
  });

  it('in-app #610: 課程管理 offers it on an ended contract that still owes, to directors, not for package members', () => {
    const page = readFileSync('src/pages/CourseManagement.vue', 'utf8');
    expect(page).toContain('const canWaiveClosed = (c) => isDirectorRole(props.userRole) && canWaiveClosedCourse(c);');
    expect(page).toContain('<button v-if="canWaiveClosed(c)"');
    expect(page).toContain('<button v-if="canWaiveClosed(hc)"'); // the history list, where an ended contract sits
    expect(page).toContain('<WaiveCourseDialog :course="waiveTarget" @close="waiveTarget = null" @waived="onCourseWaived" />');
    expect(page).not.toContain('在那一列的「•••」選「改成不收」');
  });
});
