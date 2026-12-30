// ABOUTME: Tests how the create-course form tells a director what is wrong (#6884 §8.4 C7, C8 and §8.3 O6).
// ABOUTME: Feedback is on the form itself: no browser alert/confirm boxes, missing fields listed together.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../lib/subjectsApi', () => ({
  fetchSubjectOptions: vi.fn(async () => []),
}));
vi.mock('../../lib/universalSchedulerApi', () => ({
  createUniversalClassSchedule: vi.fn(async () => ({})),
}));
vi.mock('../../lib/coursePackagesApi', () => ({
  createMultiSubjectPackage: vi.fn(async () => ({})),
}));

import { createUniversalClassSchedule } from '../../lib/universalSchedulerApi';
import { createMultiSubjectPackage } from '../../lib/coursePackagesApi';
import { useToast } from '../../composables/useToast';
import ConfirmDialog from '../app-overlay/ConfirmDialog.vue';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';

// A variable path: Vite rewrites `new URL('<literal>', import.meta.url)` into an asset URL, which is not a file path.
const read = (relative) => readFileSync(fileURLToPath(new URL(relative, import.meta.url)), 'utf8');
const ymd = (offsetDays) => {
  const d = new Date();
  d.setDate(d.getDate() + offsetDays);
  return d.toLocaleDateString('sv-SE');
};

let wrapper;
let nativeAlert;
let nativeConfirm;

async function mountScheduler(props = {}) {
  wrapper = mount(UniversalClassScheduler, {
    props: {
      branchId: 1,
      students: [{ id: 1, name: '測試學生' }],
      teachers: [{ id: 2, name: '測試老師', branch_ids: [1] }],
      rooms: [],
      ...props,
    },
    attachTo: document.body,
  });
  await flushPromises();
  return wrapper;
}

const formError = () => wrapper.find('[data-testid="scheduler-form-error"]');
const submitButton = () => wrapper.findAll('.modal-actions button').at(-1);
const group = (label) => wrapper.findAll('.form-group').find((g) => g.find('label').exists() && g.find('label').text() === label);

describe('新增課程表單的錯誤回饋（#6884 C7／C8／O6）', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useToast().clear();
    nativeAlert = vi.spyOn(window, 'alert').mockImplementation(() => {});
    nativeConfirm = vi.spyOn(window, 'confirm').mockImplementation(() => true);
  });
  afterEach(() => {
    wrapper?.unmount();
    vi.restoreAllMocks();
  });

  it('C7：必填沒填，按送出後一次列出缺哪幾格、欄位標紅，填了就從清單消失', async () => {
    await mountScheduler();

    expect(formError().exists()).toBe(false);
    await submitButton().trigger('click');
    await flushPromises();

    expect(formError().text()).toBe('還沒填：學生、老師');
    expect(formError().attributes('role')).toBe('alert');
    expect(submitButton().attributes('aria-describedby')).toBe(formError().attributes('id'));
    expect(group('學生 *').classes()).toContain('field-has-error');
    expect(group('老師 *').classes()).toContain('field-has-error');
    expect(group('科目 *').classes()).not.toContain('field-has-error');
    expect(nativeAlert).not.toHaveBeenCalled();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();

    wrapper.vm.form.student_id = 1;
    await flushPromises();
    expect(formError().text()).toBe('還沒填：老師');
    expect(group('學生 *').classes()).not.toContain('field-has-error');

    wrapper.vm.form.teacher_id = 2;
    await flushPromises();
    expect(formError().exists()).toBe(false);
  });

  it('C7：多科共用方案也一次列出沒填的必填', async () => {
    await mountScheduler({ allowPackageMode: true });
    wrapper.vm.packageMode = true;
    await flushPromises();

    await wrapper.vm.submitPackage();
    await flushPromises();

    expect(formError().text()).toBe('還沒填：學生、方案名稱');
    expect(nativeAlert).not.toHaveBeenCalled();
    expect(createMultiSubjectPackage).not.toHaveBeenCalled();
  });

  it('O6：其他不能送出的原因寫在表單上，不跳瀏覽器視窗；改了表單再送就清掉', async () => {
    await mountScheduler();
    const vm = wrapper.vm;
    vm.form.student_id = 1;
    vm.form.teacher_id = 2;
    vm.form.scheduling_policy = 'manual_occurrence';
    vm.form.total_classes = 1;
    vm.form.duration_hours = 9;

    await vm.submit();
    await flushPromises();

    expect(formError().text()).toBe('上課時長不可超過 8 小時');
    expect(nativeAlert).not.toHaveBeenCalled();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();

    vm.form.duration_hours = 2;
    await vm.submit();
    await flushPromises();

    expect(formError().exists()).toBe(false);
    expect(createUniversalClassSchedule).toHaveBeenCalledTimes(1);
  });

  it('O6：伺服器拒絕建課時，原因留在表單上（表單不關、不跳瀏覽器視窗）', async () => {
    createUniversalClassSchedule.mockRejectedValueOnce(new Error('老師這個時段已有課。'));
    await mountScheduler();
    const vm = wrapper.vm;
    vm.form.student_id = 1;
    vm.form.teacher_id = 2;
    vm.form.scheduling_policy = 'manual_occurrence';
    vm.form.total_classes = 1;

    await vm.submit();
    await flushPromises();

    expect(formError().text()).toBe('老師這個時段已有課。');
    expect(nativeAlert).not.toHaveBeenCalled();
    expect(wrapper.emitted('success')).toBeUndefined();
  });

  it('C8：送出鈕不能按的原因直接寫在鈕旁邊，不靠滑鼠停留', async () => {
    await mountScheduler({ allowPackageMode: true });
    wrapper.vm.packageMode = true;
    await flushPromises();

    const reason = wrapper.find('[data-testid="scheduler-submit-blocked"]');
    expect(submitButton().attributes('disabled')).toBeDefined();
    expect(reason.text()).toBe('多科共用方案至少需要 2 個科目');
    expect(submitButton().attributes('aria-describedby')).toBe(reason.attributes('id'));

    wrapper.vm.packageMode = false;
    await flushPromises();
    expect(wrapper.find('[data-testid="scheduler-submit-blocked"]').exists()).toBe(false);
    expect(submitButton().attributes('disabled')).toBeUndefined();
  });

  it('O6：月曆點到開課日以前的日期，用系統的確認框問；按取消不加入、按確定才加入', async () => {
    await mountScheduler();
    const vm = wrapper.vm;
    vm.form.course_start_date = ymd(10);
    await flushPromises();
    const dialog = () => wrapper.findAllComponents(ConfirmDialog).find((d) => d.props('open'));

    vm.onDateClick({ ymd: ymd(3) });
    await flushPromises();
    expect(nativeConfirm).not.toHaveBeenCalled();
    expect(dialog().props('title')).toBe('這天早於開課日，要當成已上過的課補登嗎？');
    expect(dialog().props('description')).toContain(ymd(3));
    expect(dialog().props('description')).toContain(ymd(10));

    dialog().vm.$emit('update:open', false);
    await flushPromises();
    expect(dialog()).toBeUndefined();
    expect(vm.form.confirmed_dates).toEqual([]);

    vm.onDateClick({ ymd: ymd(3) });
    await flushPromises();
    dialog().vm.$emit('confirm');
    await flushPromises();
    expect(dialog()).toBeUndefined();
    expect(vm.form.confirmed_dates).toEqual([ymd(3)]);
  });

  it('O6：確認框先送出「關閉」再送出「確定」時，仍然算按了確定（共用確認框的實際順序）', async () => {
    await mountScheduler();
    const vm = wrapper.vm;
    vm.form.course_start_date = ymd(10);
    await flushPromises();
    const dialog = () => wrapper.findAllComponents(ConfirmDialog).find((d) => d.props('open'));

    vm.onDateClick({ ymd: ymd(3) });
    await flushPromises();
    const open = dialog();
    open.vm.$emit('update:open', false);
    open.vm.$emit('confirm');
    await flushPromises();

    expect(dialog()).toBeUndefined();
    expect(vm.form.confirmed_dates).toEqual([ymd(3)]);
  });

  it('C8：表單上還留著上一次的錯誤時，按鈕現在不能按的原因照樣看得到', async () => {
    await mountScheduler({ allowPackageMode: true });
    wrapper.vm.packageMode = true;
    await flushPromises();
    wrapper.vm.pkgForm.student_id = 1;
    wrapper.vm.pkgForm.name = '測試方案';
    wrapper.vm.pkgForm.total_sessions = 0;
    wrapper.vm.pkgForm.subjects.push({ ...wrapper.vm.pkgForm.subjects[0] });
    await flushPromises();
    await wrapper.vm.submitPackage();
    await flushPromises();
    expect(formError().text()).toBe('總堂數至少為 1');

    wrapper.vm.pkgForm.subjects.pop();
    await flushPromises();

    const reason = wrapper.find('[data-testid="scheduler-submit-blocked"]');
    expect(reason.text()).toBe('多科共用方案至少需要 2 個科目');
    expect(submitButton().attributes('disabled')).toBeDefined();
    expect(submitButton().attributes('aria-describedby').split(' ')).toContain(reason.attributes('id'));
  });

  it('O6：月曆點到不在固定上課星期的日子，用系統提示說明，不跳瀏覽器視窗', async () => {
    await mountScheduler();
    const vm = wrapper.vm;
    const target = new Date();
    target.setDate(target.getDate() + 5);
    const dow = target.getDay() === 0 ? 7 : target.getDay();
    vm.form.days_of_week = [dow === 7 ? 1 : dow + 1];
    await flushPromises();

    vm.onDateClick({ ymd: target.toLocaleDateString('sv-SE') });
    await flushPromises();

    expect(nativeAlert).not.toHaveBeenCalled();
    expect(useToast().toasts.map((t) => `${t.variant}:${t.title}`)).toEqual([
      expect.stringMatching(/^warning:此日為週.，不在已勾選的固定上課星期內/),
    ]);
    expect(vm.form.confirmed_dates).toEqual([]);
  });

  it('O6：整個檔案不再呼叫瀏覽器原生的 alert／confirm', () => {
    const script = read('../UniversalClassScheduler.vue').split('<script setup>')[1];
    const nativeCalls = script.split('\n').filter((line) => /(^|[^.\w])(alert|confirm)\(/.test(line));
    expect(nativeCalls).toEqual([]);
  });
});
