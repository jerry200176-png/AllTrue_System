import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import RecentHeldLessonReview from '../RecentHeldLessonReview.vue';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';
import { invalidateRequestScope } from '../../lib/requestScope.js';
import { authedFetch, getAccessToken } from '../../lib/authedFetch.js';
import { createdContracts, heldQuery } from '../../lib/recentHeldLessons.js';

vi.mock('../../lib/authedFetch.js', () => ({ authedFetch: vi.fn(), getAccessToken: vi.fn() }));
vi.mock('../../lib/universalSchedulerApi', () => ({
  createUniversalClassSchedule: async () => ({ student_class_id: 42 }),
}));
vi.mock('../../lib/subjectsApi', () => ({ fetchSubjectOptions: async () => options }));
vi.mock('../../lib/coursePackagesApi', () => ({
  createMultiSubjectPackage: async () => ({ members: [{ student_class_id: 42 }, { student_class_id: 43 }] }),
}));

const options = [{ value: 'Math', id: 5, label: '數學' }, { value: 'English', id: 6, label: '英文', campus_id: 2 }];
const query = heldQuery(2, 7, ['Math'], options);
const lesson = { locked: false, class_session_id: 99, student_class_id: 37, subject_id: 5, closed_on: '2026-12-22',
  date: '2026-12-12', start_time: '16:00', end_time: '18:00' };
const found = { data: [lesson], truncated: false };
const targets = { data: [{ id: 42, closed: false }, { id: 43, closed: false, other_subject: true },
  { id: 44, closed: true }, { id: 45, closed: false }] };
const counts = (id, used) => ({ id, used_sessions: used, remaining_sessions: 10 - used });
const result = { class_session_id: 99, dry_run: true, old_student_class_id: 37, new_student_class_id: 42,
  before: { old: counts(37, 9), new: counts(42, 0) }, after: { old: counts(37, 8), new: counts(42, 1) }, warnings: [] };
const response = data => ({ ok: true, json: async () => data });
const respond = (...args) => args.forEach(data => authedFetch.mockResolvedValueOnce(response(data)));
let wrapper;

async function tick() {
  await vi.advanceTimersByTimeAsync(200);
  await flushPromises();
}
function mountReview() {
  wrapper = mount(RecentHeldLessonReview, { props: { query, subjects: options, reviewing: false } });
}
async function offer(ids = [42, 43, 44]) {
  respond(found);
  mountReview();
  await tick();
  expect(wrapper.text()).toContain('請勿重複補登');
  expect(wrapper.vm.captureOffer()({ student_class_ids: ids })).toBe(true);
  await wrapper.setProps({ reviewing: true });
}
const preview = async () => { await wrapper.get('li button').trigger('click'); await flushPromises(); };

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  vi.resetAllMocks();
  getAccessToken.mockResolvedValue('synthetic');
  localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 88, role: 'director' } }));
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = null;
  vi.useRealTimers();
  localStorage.removeItem('alltrue_session');
});

describe('recently closed, attended lessons (#6665)', () => {
  it('queries selected subjects only, without a name or a foreign campus', () => {
    expect(heldQuery(1, 7, ['Math', 'Math', 'English'], options)).toEqual({ branch: 1, student: 7, subjects: [5] });
    expect(heldQuery(2, '', ['Math'], options)).toBeNull();
    expect(heldQuery(2, 7, ['unknown'], options)).toBeNull();
    expect(createdContracts({ student_class_ids: [41, 42], student_class_id: 41 })).toEqual([41, 42]);
    expect(createdContracts({ package_id: 40, members: [{ student_class_id: 42 }] })).toEqual([42]);
    expect(createdContracts({ package_id: 40 })).toEqual([]);
  });

  it('shows locked prior attendance without offering an impossible move or a duplicate entry', async () => {
    respond({ data: [{ ...lesson, locked: true }], truncated: false });
    mountReview();
    await tick();
    expect(wrapper.text()).toContain('不能改掛');
    expect(wrapper.vm.captureOffer()({ student_class_id: 42 })).toBe(true);
    await wrapper.setProps({ reviewing: true });
    expect(wrapper.find('li button').exists()).toBe(false);
    expect(wrapper.text()).toContain('帳務已鎖定');
    expect(authedFetch).toHaveBeenCalledTimes(1);
  });

  it('does nothing on no matches and never offers a previous selection after A → B → A', async () => {
    respond(found, { data: [], truncated: false });
    mountReview();
    await tick();
    const old = wrapper.vm.captureOffer();
    await wrapper.setProps({ query: { ...query, student: 8 } });
    await wrapper.setProps({ query });
    expect(wrapper.text()).not.toContain('已上課');
    expect(old({ student_class_id: 42 })).toBe(false);
    await tick();
    expect(wrapper.vm.captureOffer()({ student_class_id: 42 })).toBe(false);
    expect(authedFetch).toHaveBeenCalledTimes(2);
  });

  it('only previews the newly created open same-subject contract and never commits', async () => {
    await offer();
    expect(authedFetch.mock.calls[0][0]).toBe('/api/v1/students/7/recent-held-lessons?branch_id=2&subject_ids%5B%5D=5');
    respond(found, targets, result);
    await preview();
    expect(authedFetch).toHaveBeenCalledTimes(4);
    const [path, init] = authedFetch.mock.calls[3];
    expect(path).toBe('/api/v1/class-sessions/99/reassign-contract');
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body)).toMatchObject({ dry_run: true, new_student_class_id: 42 });
    expect(wrapper.text()).toContain('已用 9 → 8');
    expect(wrapper.text()).toContain('剩餘 10 → 9');
    await wrapper.get('[data-testid=finish-held-review]').trigger('click');
    expect(wrapper.emitted('done')).toHaveLength(1);
    expect(authedFetch).toHaveBeenCalledTimes(4);
  });

  it('asks for a choice and rechecks eligibility before sending the dry run', async () => {
    await offer([42, 45]);
    respond(found, targets, found, { data: [{ id: 45, closed: false }] });
    await preview();
    expect(wrapper.text()).toContain('預覽 #42');
    expect(wrapper.text()).toContain('預覽 #45');
    await wrapper.findAll('li button')[1].trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    expect(authedFetch.mock.calls.every(([, init]) => !init.body)).toBe(true);
  });

  it.each([{ dry_run: false }, { class_session_id: 88 }, { old_student_class_id: 5 },
    { new_student_class_id: 1 }, { after: { old: counts(37, 1), new: counts(88, 1) } },
  ])('rejects inconsistent preview %j', async patch => {
    await offer();
    respond(found, targets, { ...result, ...patch });
    await preview();
    expect(wrapper.text()).not.toContain('已用');
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
  });

  it('refuses a lesson moved after creation and cannot rerun multiple previews on a double click', async () => {
    await offer();
    respond({ data: [{ ...lesson, date: '2026-12-19' }], truncated: false });
    await Promise.all([preview(), preview()]);
    expect(authedFetch).toHaveBeenCalledTimes(2);
    expect(wrapper.text()).toContain('無法確認');
  });

  it('drops a late target response on branch change before issuing the POST', async () => {
    await offer();
    respond(found);
    authedFetch.mockImplementationOnce(async () => {
      invalidateRequestScope();
      return response(targets);
    });
    await preview();
    expect(wrapper.emitted('dismiss')).toHaveLength(1);
    expect(authedFetch.mock.calls.every(([, init]) => !init.body)).toBe(true);
  });

  it('does not start a second request on an account change while resolving the token', async () => {
    await offer();
    getAccessToken.mockImplementationOnce(async () => {
      localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 5, role: 'director' } }));
      return 'another';
    });
    await preview();
    expect(wrapper.emitted('dismiss')).toHaveLength(1);
    expect(authedFetch).toHaveBeenCalledTimes(1);
  });

  it('allows completion even when the lookup has not returned', async () => {
    mountReview();
    expect(wrapper.vm.captureOffer()({ student_class_id: 42 })).toBe(true);
    await wrapper.setProps({ reviewing: true });
    await wrapper.get('button').trigger('click');
    await tick();
    expect(authedFetch).not.toHaveBeenCalled();
    expect(wrapper.emitted('done')).toHaveLength(1);
  });

  it.each([true, false])('hands the first manual lesson to the calendar exactly once (review %s)', async reviewing => {
    respond(reviewing ? found : { data: [], truncated: false });
    wrapper = mount(UniversalClassScheduler, {
      props: { branchId: 2, initialStudentId: 7, initialTeacherId: 9,
        students: [{ id: 7, name: '測試' }], teachers: [{ id: 9, name: '教師', branch_ids: [2] }] },
    });
    await flushPromises();
    Object.assign(wrapper.vm.form, { subject: 'Math', scheduling_policy: 'manual_occurrence', payment_type: 'session',
      teacher_id: 9, total_classes: 6, course_start_date: '2027-01-06', price_per_session: 500 });
    await tick();
    await wrapper.get('.modal-actions .primary').trigger('click');
    await flushPromises();
    if (reviewing) {
      expect(wrapper.emitted('success')).toBeUndefined();
      await wrapper.get('.held-review [data-testid=finish-held-review]').trigger('click');
    }
    expect(wrapper.emitted('success')).toEqual([[{ student_class_id: 42, scheduling_policy: 'manual_occurrence' }]]);
  });

  it('holds the creation result once, hides the submit button and hands back the original members', async () => {
    respond(found);
    wrapper = mount(UniversalClassScheduler, {
      props: { branchId: 2, allowPackageMode: true, initialStudentId: 7,
        students: [{ id: 7, name: '測試' }], teachers: [{ id: 9, name: '教師', branch_ids: [2] }] },
    });
    await flushPromises();
    const vm = wrapper.vm;
    vm.packageMode = true;
    vm.pkgForm.name = '新方案';
    vm.addPkgSubject();
    vm.pkgForm.subjects.forEach((s, i) => Object.assign(s, { subject: i ? 'English' : 'Math',
      teacher_id: 9, start_date: '2027-01-06', planned_dates: ['2027-01-06'] }));
    await tick();
    await wrapper.get('.modal-actions .primary').trigger('click');
    await flushPromises();
    expect(wrapper.find('.modal-actions').exists()).toBe(false);
    expect(wrapper.emitted('success')).toBeUndefined();
    await wrapper.get('.held-review [data-testid=finish-held-review]').trigger('click');
    expect(wrapper.emitted('success')).toEqual([[{ members: [{ student_class_id: 42 }, { student_class_id: 43 }] }]]);
    expect(authedFetch).toHaveBeenCalledTimes(1);
  });
});
