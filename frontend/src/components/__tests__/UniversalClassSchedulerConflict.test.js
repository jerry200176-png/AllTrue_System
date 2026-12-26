import { mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';
import { useToast } from '../../composables/useToast.js';

const json = (body, status) => new Response(JSON.stringify(body), { status });
const conflict = (over = {}, message = '老師這個時段已有課。') => json({
  message, conflicts: [{ schedule_date: '2027-01-06', start_time: '17:00:00', end_time: '19:00:00', student_id: 984321, note: '別人的課', ...over }],
}, 409);
const created = () => json({ package_id: 5, members: [{}, {}] }, 201);
const signIn = (id) => localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic', user: { id, role: 'director' } }));

let wrapper;
let reload;
/** The form filled with two synthetic subjects; `post` answers each create request. */
async function open(post) {
  vi.stubGlobal('fetch', (url, init) => (String(url).endsWith('/create-multi-subject')
    ? Promise.resolve(post(JSON.parse(init.body))) : Promise.resolve(json([], 200))));
  reload = vi.fn();
  wrapper = mount(UniversalClassScheduler, {
    props: {
      allowPackageMode: true, branchId: 17, initialStudentId: 21, students: [{ id: 21, name: '測試甲' }, { id: 22, name: '測試乙' }],
      teachers: [{ id: 31, name: '測試師', branch_id: 17, branch_ids: [17] }], rooms: [], reloadCourses: reload,
    },
    global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true } },
  });
  const { vm } = wrapper;
  vm.packageMode = true;
  vm.pkgForm.name = '測試方案';
  vm.addPkgSubject();
  vm.pkgForm.subjects.forEach((s, i) => Object.assign(s, { subject: i ? 'Chinese' : 'Math', teacher_id: 31, start_date: '2027-01-06', start_time: '17:00' }));
  await nextTick();
  return vm;
}

/** Sends the form, runs `change` while the request is pending, then answers it. */
async function answerAfter(change, answer) {
  let settle;
  const vm = await open(() => new Promise((ok, fail) => { settle = { ok, fail }; }));
  const sent = vm.submitPackage();
  await change(vm);
  if (answer instanceof Error) settle.fail(answer); else settle.ok(answer);
  await sent;
  await nextTick();
}
const alertBox = () => wrapper.find('.pkg-conflict');
const button = () => wrapper.get('.modal-actions .primary');
const titles = () => useToast().toasts.map((t) => t.title);

const changes = [
  ['campus', () => wrapper.setProps({ branchId: 18 })],
  ['campus and back', async () => { await wrapper.setProps({ branchId: 18 }); await wrapper.setProps({ branchId: 17 }); }],
  ['student', (vm) => { vm.pkgForm.student_id = 22; }],
  ['lesson time', (vm) => { vm.pkgForm.subjects[0].start_time = '20:00'; }],
  ['form to closed', () => wrapper.unmount()],
];

beforeEach(() => signIn(9021));
afterEach(() => {
  wrapper?.unmount();
  useToast().clear();
  localStorage.clear();
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('multi-subject plan: schedule conflict (#6663)', () => {
  it('stays in the form with the input kept, clears on an edit, and the next submit sends the edit', async () => {
    vi.useFakeTimers();
    const post = vi.fn().mockImplementationOnce(() => conflict()).mockImplementationOnce(created);
    const vm = await open(post);
    await vm.submitPackage();
    await vi.advanceTimersByTimeAsync(60000);
    expect(alertBox().text()).toContain('老師這個時段已有課。');
    expect(alertBox().text()).toContain('2027-01-06 17:00–19:00');
    expect(alertBox().text()).not.toMatch(/984321|別人的課/);
    expect(button().attributes('aria-describedby')).toBe(alertBox().attributes('id'));
    expect(vm.pkgForm.name).toBe('測試方案');
    expect(wrapper.emitted('success')).toBeUndefined();

    vm.pkgForm.subjects[1].start_time = '19:00';
    await nextTick();
    expect(alertBox().exists()).toBe(false);
    await vm.submitPackage();
    expect(post.mock.calls[1][0].subjects[1].start_time).toBe('19:00');
    expect(wrapper.emitted('success')).toHaveLength(1);
  });

  it('sends one request for two submits at once, and the same form can be sent again after a conflict', async () => {
    const post = vi.fn().mockImplementationOnce(() => conflict()).mockImplementationOnce(created);
    const vm = await open(post);
    await Promise.all([vm.submitPackage(), vm.submitPackage()]);
    expect(post).toHaveBeenCalledTimes(1);
    await vm.submitPackage();
    expect(post).toHaveBeenCalledTimes(2);
    expect(alertBox().exists()).toBe(false);
  });

  it('scrolls the shown conflict into view, because it pushes the buttons below the fold on a phone', async () => {
    const vm = await open(() => conflict());
    const scrolled = vi.fn(() => alertBox().exists());
    button().element.scrollIntoView = scrolled;
    await vm.submitPackage();
    expect(scrolled).toHaveBeenCalledWith({ block: 'nearest' });
    expect(scrolled).toHaveReturnedWith(true);
  });

  it('clears a shown conflict when the campus changes', async () => {
    const vm = await open(() => conflict());
    await vm.submitPackage();
    expect(alertBox().exists()).toBe(true);
    await wrapper.setProps({ branchId: 18 });
    expect(alertBox().exists()).toBe(false);
  });

  it.each([
    ['a slot the message already says', {}, '2027-01-06 17:00 老師已有課。'],
    ['an impossible date and time', { schedule_date: '2027-02-31', start_time: '25:00' }, '老師已有課。'],
    ['no slot', { schedule_date: null, start_time: undefined }, '老師已有課。'],
  ])('shows only the message for %s', async (_, over, message) => {
    const vm = await open(() => conflict(over, message));
    await vm.submitPackage();
    expect(wrapper.find('.pkg-conflict-slot').exists()).toBe(false);
    expect(alertBox().text()).toContain(message);
  });

  it.each([[409, '方案正在處理中'], [422, '請填寫方案名稱'], [500, '系統忙碌']])('keeps other errors (%i) in the toast', async (status, message) => {
    const vm = await open(() => json({ message }, status));
    await vm.submitPackage();
    expect(wrapper.get('.pkg-toast--error').text()).toContain(message);
    expect(alertBox().exists()).toBe(false);
  });
});

describe.each(changes)('multi-subject plan: an answer that arrives after a change of %s (#6663)', (_, change) => {
  it('never shows the old conflict', async () => {
    await answerAfter(change, conflict());
    expect(alertBox().exists()).toBe(false);
    expect(titles()).toEqual([]);
    expect(reload).not.toHaveBeenCalled();
  });

  it('says the plan was created and reloads the list, without closing the form', async () => {
    await answerAfter(change, created());
    expect(titles()).toEqual(['剛才送出的方案已建立，請勿重複建立。']);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(wrapper.emitted('success')).toBeUndefined();
  });

  it.each([
    ['500', () => json({ message: '系統忙碌' }, 500), '系統忙碌'],
    ['network', () => new TypeError('Failed to fetch'), 'Failed to fetch'],
  ])('still shows a %s error', async (__, answer, message) => {
    await answerAfter(change, answer());
    expect(useToast().toasts).toHaveLength(1);
    expect(useToast().toasts[0]).toMatchObject({ variant: 'error', description: message });
    expect(titles()[0]).toContain('請先查看方案清單');
  });
});

it.each([['created', created], ['conflict', conflict], ['500', () => json({ message: '系統忙碌' }, 500)]])(
  'tells another account nothing about the old request (%s)', async (_, answer) => {
    await answerAfter(() => signIn(9022), answer());
    expect(titles()).toEqual([]);
    expect(wrapper.find('.pkg-toast').exists() || alertBox().exists()).toBe(false);
    expect(wrapper.emitted('success')).toBeUndefined();
    expect(reload).not.toHaveBeenCalled();
    expect(button().attributes('disabled')).toBeUndefined();
  });

it.each(['StudentsList', 'CourseManagement'])('%s passes its list reload to the form', (page) => {
  const source = readFileSync(resolve(__dirname, `../../pages/${page}.vue`), 'utf8');
  expect(source.match(/<UniversalClassScheduler[\s\S]*?\/>/)[0]).toMatch(/:reload-courses="load\w*Courses"/);
});
