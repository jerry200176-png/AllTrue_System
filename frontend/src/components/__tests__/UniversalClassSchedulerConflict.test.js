import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';
import { useToast } from '../../composables/useToast.js';
import { invalidateRequestScope } from '../../lib/requestScope.js';

const reply = (data, status = 409) => new Response(JSON.stringify(data), { status });
const clash = () => reply({
  message: '同一位學生的方案科目不能在同一時段排在兩個分校。',
  conflicts: [{ type: 'cross_campus', schedule_date: '2027-01-06', start_time: '17:00', end_time: '19:00', student_id: 984321 }],
});
const retry = () => vi.fn().mockResolvedValueOnce(clash()).mockResolvedValueOnce(reply({ members: [{}, {}] }, 201));

let wrapper;
async function form(post) {
  vi.stubGlobal('fetch', (url, init) => String(url).endsWith('/course-packages/create-multi-subject')
    ? post(JSON.parse(init.body)) : Promise.resolve(reply([], 200)));
  wrapper = mount(UniversalClassScheduler, {
    props: {
      allowPackageMode: true, branchId: 17, initialStudentId: 21, students: [{ id: 21, name: '測試甲' }],
      teachers: [{ id: 31, name: '測試乙', branch_id: 17, branch_ids: [17] }], rooms: [],
    },
    global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true } },
  });
  const vm = wrapper.vm;
  vm.packageMode = true;
  vm.pkgForm.name = '測試兩科';
  vm.addPkgSubject();
  vm.pkgForm.subjects.forEach((s, i) => Object.assign(s, {
    subject: i ? 'Chinese' : 'Math', teacher_id: 31, start_date: '2027-01-06', start_time: '17:00',
  }));
  await nextTick();
  return vm;
}

afterEach(() => {
  wrapper?.unmount();
  useToast().clear();
  localStorage.removeItem('alltrue_session');
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('shared package schedule conflict (#6663)', () => {
  it('keeps the actual slot visible after six seconds. Editing clears it, and the new submission uses the changed time', async () => {
    vi.useFakeTimers();
    const post = retry();
    const vm = await form(post);
    await vm.submitPackage();
    await vi.advanceTimersByTimeAsync(6000);
    const text = wrapper.get('[role=alert]').text();
    expect(text).toContain('2027-01-06');
    expect(text).toContain('17:00');
    expect(text).toContain('同一時段');
    expect(text).not.toContain('984321');
    expect(wrapper.emitted('success')).toBeUndefined();
    expect(vm.pkgForm.name).toBe('測試兩科');
    expect(vm.pkgForm.subjects).toHaveLength(2);
    expect(post).toHaveBeenCalledTimes(1);
    vm.pkgForm.subjects[1].start_time = '19:00';
    await nextTick();
    expect(wrapper.find('[role=alert]').exists()).toBe(false);
    await vm.submitPackage();
    expect(post).toHaveBeenCalledTimes(2);
    expect(post.mock.calls[1][0].subjects[1].start_time).toBe('19:00');
    expect(wrapper.emitted('success')).toHaveLength(1);
  });

  it('prevents a second submit in the same tick but allows a later retry after a conflict clears elsewhere', async () => {
    const post = retry();
    const vm = await form(post);
    await Promise.all([vm.submitPackage(), vm.submitPackage()]);
    expect(post).toHaveBeenCalledTimes(1);
    expect(wrapper.get('.modal-actions .primary').text()).toContain('重新檢查');
    await vm.submitPackage();
    expect(post).toHaveBeenCalledTimes(2);
    expect(wrapper.find('[role=alert]').exists()).toBe(false);
  });

  it.each(['campus', 'student', 'account', 'time', 'round-trip'])('drops a late old conflict after changing %s', async (change) => {
    let finish;
    const vm = await form(() => new Promise(resolve => { finish = resolve; }));
    const sent = vm.submitPackage();
    if (change === 'campus') await wrapper.setProps({ branchId: 18 });
    if (change === 'student') vm.pkgForm.student_id = 22;
    if (change === 'account') invalidateRequestScope();
    if (change === 'time') vm.pkgForm.subjects[0].start_time = '20:00';
    if (change === 'round-trip') {
      await wrapper.setProps({ branchId: 18 });
      await wrapper.setProps({ branchId: 17 });
    }
    finish(clash());
    await sent;
    await nextTick();
    expect(wrapper.text()).not.toContain('同一時段');
    expect(wrapper.emitted('success')).toBeUndefined();
    expect(wrapper.get('.modal-actions .primary').attributes('disabled')).toBeUndefined();
  });

  it('omits unknown times and repeated date labels. Dismisses on campus change', async () => {
    const vm = await form(async () => reply({ message: '2027-01-06 已有其他課程。', conflicts: [{ date: '2027-01-06', start_time: 'other' }] }));
    await vm.submitPackage();
    const message = wrapper.get('[role=alert]').text();
    expect(message.match(/2027-01-06/g)).toHaveLength(1);
    expect(message).not.toContain('other');
    await wrapper.setProps({ branchId: 20 });
    expect(wrapper.find('[role=alert]').exists()).toBe(false);
  });

  it('does not repeat a time or show impossible dates and untrusted fields', async () => {
    const vm = await form(async () => reply({
      message: '17:00 已有課程。',
      conflicts: [{ date: '2027-02-31', start_time: '17:00:00', end_time: '19:00:00', note: 'hidden' }],
    }));
    await vm.submitPackage();
    const message = wrapper.get('[role=alert]').text();
    expect(message.match(/17:00/g)).toHaveLength(1);
    expect(message).not.toMatch(/02-31|hidden/);
    expect(wrapper.get('.modal-actions .primary').attributes('aria-describedby')).toBe(wrapper.get('[role=alert]').attributes('id'));
    vm.packageMode = false;
    await nextTick();
    expect(wrapper.find('[role=alert]').exists()).toBe(false);
  });

  it('acknowledges an accepted request after the same director changes campuses, without touching the new form', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 9021, role: 'director' } }));
    let finish;
    const vm = await form(() => new Promise(resolve => { finish = resolve; }));
    const sent = vm.submitPackage();
    invalidateRequestScope();
    await wrapper.setProps({ branchId: 18 });
    finish(reply({ members: [{}, {}] }, 201));
    await sent;
    expect(wrapper.emitted('success')).toBeUndefined();
    expect(useToast().toasts.at(-1)?.title).toContain('剛才送出的方案已建立');
    expect(useToast().toasts.at(-1)?.title).not.toContain('測試兩科');
  });

  it('reports an uncertain result after editing, without repeating old details', async () => {
    let finish;
    const vm = await form(() => new Promise(resolve => { finish = resolve; }));
    const sent = vm.submitPackage();
    vm.pkgForm.name = '調整後的內容';
    finish(reply({ message: '舊表單的內容' }, 500));
    await sent;
    expect(useToast().toasts.at(-1)?.title).toContain('先查');
    expect(useToast().toasts.at(-1)?.title).not.toContain('舊表單');
    expect(wrapper.emitted('success')).toBeUndefined();
  });

  it('does not report another account’s completed submission as our own', async () => {
    let finish;
    const vm = await form(() => new Promise(resolve => { finish = resolve; }));
    const sent = vm.submitPackage();
    invalidateRequestScope();
    finish(reply({ members: [{}, {}] }, 201));
    await sent;
    expect(wrapper.emitted('success')).toBeUndefined();
    expect(wrapper.find('.pkg-toast').exists()).toBe(false);
    expect(useToast().toasts).toHaveLength(0);
  });

  it.each([422, 409])('keeps unrelated errors on the existing path (%s)', async (status) => {
    const vm = await form(async () => reply({ message: '請填寫方案名稱' }, status));
    await vm.submitPackage();
    expect(wrapper.get('.pkg-toast--error').text()).toContain('請填寫方案名稱');
    expect(wrapper.get('.modal-actions .primary').text()).toContain('建立方案');
  });
});
