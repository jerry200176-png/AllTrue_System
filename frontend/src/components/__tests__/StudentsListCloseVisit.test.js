// Issue 6779: on 學生管理 a pending 結案 belongs to the student and course that asked. Moving to another one in the same campus
// (and even coming back) drops it, before the question and before the write.
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';

const session = vi.hoisted(() => ({ get: null }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: () => session.get() }, from: vi.fn() } }));
vi.mock('../../lib/classSessionsApi.js', () => ({ fetchClassSessions: async () => ({ byClass: {} }) }));
import { confirmState, settleConfirm } from '../../composables/useConfirmDialog';
import StudentsList from '../../pages/StudentsList.vue';

const signedIn = async () => ({ data: { session: { access_token: 'synthetic-token' } } });
const course = { id: 9001, subject: 'Math', subject_name: '數學', payment_type: 'session', PackageID: 81, student_id: 2001, status: 'active', payment_status: 'paid' };
const previewBody = { eligible: true, refusals: [], preview_token: 'a'.repeat(64), package: { before: { purchased_sessions: 6 } },
  members: [{ student_class_id: 9001, will_change: true, after: { closed_reason: 'completed' } }] };
const deferred = () => { let resolve; const promise = new Promise((r) => { resolve = r; }); return { promise, resolve }; };

afterEach(() => { settleConfirm(false); vi.unstubAllGlobals(); });

async function open(previewReply = async () => previewBody) {
  session.get = signedIn;
  const writes = [];
  vi.stubGlobal('fetch', vi.fn(async (input, init) => {
    const url = String(input);
    if (url.includes('/course-packages/81/close')) {
      const body = JSON.parse(init.body);
      writes.push(body.dry_run);
      return Response.json(body.dry_run ? await previewReply() : { eligible: true, refusals: [], correlation_id: 'c1', members: previewBody.members });
    }
    return Response.json(url.includes('/student-classes') ? { data: [course, { ...course, id: 9002, PackageID: null }] }
      : url.includes('/students?') ? { data: [{ id: 2001, name: '合成甲', status: 'active' }, { id: 2002, name: '合成乙', status: 'active' }], total: 2 }
        : { data: [] });
  }));
  const wrapper = shallowMount(StudentsList, { props: { branchId: 1, userRole: 'director' } });
  await flushPromises();
  const rows = wrapper.findAll('[data-testid="student-row"]');
  await rows[0].trigger('click');
  await flushPromises();
  return { wrapper, writes, state: wrapper.vm.$.setupState, toggle: (i) => rows[i].trigger('click') };
}

const moves = [
  ['another student', async ({ toggle }) => { await toggle(1); }],
  ['another student and back', async ({ toggle }) => { await toggle(1); await toggle(0); }],
  ['another course of the same student', async ({ state }) => { state.selectStudentCourse(2001, 9002); }],
];

describe('學生管理 結案 belongs to the student who asked', () => {
  it('ends the plan when the director stays', async () => {
    const page = await open();
    const done = page.state.closeCourseNoRenew(course, '合成甲');
    await flushPromises();
    settleConfirm(true);
    await flushPromises();
    settleConfirm(false); // 完成, no undo
    expect(await done).toBe(true);
    expect(page.writes).toEqual([true, false]);
    page.wrapper.unmount();
  });

  it.each(moves)('asks nothing when the preview answers after moving to %s', async (_, move) => {
    const slow = deferred();
    const page = await open(() => slow.promise);
    const done = page.state.closeCourseNoRenew(course, '合成甲');
    await flushPromises();
    await move(page);
    slow.resolve(previewBody);
    await flushPromises();
    expect(confirmState.value).toBeNull();
    expect(await done).toBe(false);
    expect(page.writes).toEqual([true]);
    page.wrapper.unmount();
  });

  it.each(moves)('writes nothing when the token arrives after moving to %s', async (_, move) => {
    const page = await open();
    const done = page.state.closeCourseNoRenew(course, '合成甲');
    await flushPromises();
    const slow = deferred();
    session.get = () => slow.promise;
    settleConfirm(true);
    await flushPromises();
    session.get = signedIn;
    await move(page);
    slow.resolve(await signedIn());
    expect(await done).toBe(false);
    expect(page.writes).toEqual([true]);
    page.wrapper.unmount();
  });
});
