import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { readFileSync } from 'node:fs';

// Only the network and the session are faked: the real authedFetch builds the Authorization header (a token passed
// as an un-awaited Promise once went out as "Bearer [object Promise]").
const authedFetch = vi.fn();
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: (...a) => authedFetch(...a) }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'tok-1' } } }) } } }));
import WaiveCourseDialog from '../tuition/WaiveCourseDialog.vue';

const json = (status, body) => ({ ok: status < 300, status, json: async () => body });
const q = (id) => document.querySelector(`[data-testid="${id}"]`);
let w;
const open = async () => {
  w = mount(WaiveCourseDialog, { props: { course: { id: 7, student_name: '學生甲', subject: '數學' } }, attachTo: document.body });
  await flushPromises();
};
const type = async (text) => { const t = document.querySelector('#tc-waive-reason'); t.value = text; t.dispatchEvent(new Event('input')); await flushPromises(); };

describe('WaiveCourseDialog (改成不收), shared by 帳務中心 and 課程管理', () => {
  beforeEach(() => { authedFetch.mockReset(); });
  afterEach(() => { w?.unmount(); });

  it('needs the server amount and a reason, then posts both and reports waived', async () => {
    authedFetch.mockResolvedValueOnce(json(200, { data: [{ waivable_amount: 4400 }] })).mockResolvedValueOnce(json(200, {}));
    await open();
    expect(authedFetch.mock.calls[0][0]).toBe('/api/v1/accounting/settled-courses?course_id=7');
    expect(new Headers(authedFetch.mock.calls[0][1].headers).get('Authorization')).toBe('Bearer tok-1');
    expect(q('tc-waive-amount').textContent).toContain('4,400');
    expect(q('tc-waive-confirm').disabled).toBe(true); // no reason yet
    await type('學生不上了');
    q('tc-waive-confirm').click();
    await flushPromises();
    const [url, init] = authedFetch.mock.calls[1];
    expect(url).toBe('/api/v1/accounting/courses/7/waive');
    expect(JSON.parse(init.body)).toEqual({ reason: '學生不上了', expected_amount: 4400 });
    expect(new Headers(init.headers).get('Authorization')).toBe('Bearer tok-1');
    expect(w.emitted('waived')).toHaveLength(1);
  });

  it('cannot be confirmed without the amount, and shows the server refusal without closing', async () => {
    authedFetch.mockResolvedValueOnce(json(500, {}));
    await open();
    await type('學生不上了');
    expect(q('tc-waive-confirm').disabled).toBe(true);
    w.unmount();

    authedFetch.mockReset();
    authedFetch.mockResolvedValueOnce(json(200, { data: [{ waivable_amount: 100 }] })).mockResolvedValueOnce(json(409, { message: '金額已變動，請重新整理' }));
    await open();
    await type('學生不上了');
    q('tc-waive-confirm').click();
    await flushPromises();
    expect(q('tc-waive-error').textContent).toBe('金額已變動，請重新整理');
    expect(w.emitted('waived')).toBeUndefined();
  });

  it('in-app #610: 課程管理 offers it on an ended contract that still owes, to directors, not for package members', () => {
    const page = readFileSync('src/pages/CourseManagement.vue', 'utf8');
    expect(page).toContain("const canWaiveClosed = (c) => isDirectorRole(props.userRole) && closedPaymentState(c) === 'pending' && !isPackageMember(c);");
    expect(page).toContain('<button v-if="canWaiveClosed(c)"');
    expect(page).toContain('<button v-if="canWaiveClosed(hc)"'); // the history list, where an ended contract sits
    expect(page).toContain('<WaiveCourseDialog :course="waiveTarget" @close="waiveTarget = null" @waived="onCourseWaived" />');
    expect(page).not.toContain('在那一列的「•••」選「改成不收」');
  });
});
