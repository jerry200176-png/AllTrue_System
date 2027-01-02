// ABOUTME: Tests how the create-course form tells a director what is wrong (#6884 §8.4 C7, C8 and §8.3 O6).
// ABOUTME: Feedback is on the form itself: no browser alert/confirm boxes, missing fields listed together.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { flushPromises, mount } from '@vue/test-utils';
import { h, KeepAlive, ref } from 'vue';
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
import { invalidateRequestScope } from '../../lib/requestScope';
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
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('C7：必填沒填，按送出後一次列出缺哪幾格、欄位標紅，填了就從清單消失', async () => {
    await mountScheduler();

    const panel = wrapper.get('.universal-scheduler-modal').element;
    panel.scrollLeft = 69; // Before #6893, a fixed weekday made the 390px phone form 459px wide.
    expect(formError().exists()).toBe(false);
    await submitButton().trigger('click');
    await flushPromises();

    expect(formError().text()).toBe('還沒填：學生、老師');
    expect(panel.scrollLeft).toBe(0);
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

    expect(formError().text()).toBe('還沒填：學生、方案名稱、第 1 科老師、第 1 科開始日期');
    expect(nativeAlert).not.toHaveBeenCalled();
    expect(createMultiSubjectPackage).not.toHaveBeenCalled();
  });

  it('逐科列出老師與開始日期，已有逐堂日期就不再要求開始日期；減回一科仍說明停用原因', async () => {
    const { vm } = await mountScheduler({ allowPackageMode: true });
    vm.packageMode = true;
    vm.addPkgSubject();
    await flushPromises();
    await submitButton().trigger('click');
    expect(formError().text()).toBe('還沒填：學生、方案名稱、第 1 科老師、第 1 科開始日期、第 2 科老師、第 2 科開始日期');
    expect(wrapper.findAll('.pkg-inline-teacher.field-has-error')).toHaveLength(2);
    expect(wrapper.findAll('.pkg-inline-date[aria-invalid="true"]')).toHaveLength(2);
    vm.pkgForm.student_id = 1;
    vm.pkgForm.name = '合成方案';
    Object.assign(vm.pkgForm.subjects[0], { teacher_id: 2, planned_dates: [ymd(4)] });
    await flushPromises();
    expect(formError().text()).toBe('還沒填：第 2 科老師、第 2 科開始日期');
    expect(wrapper.findAll('.pkg-inline-teacher.field-has-error')).toHaveLength(1);
    expect(wrapper.findAll('.pkg-inline-date[aria-invalid="true"]')).toHaveLength(1);
    vm.pkgForm.subjects.shift();
    await flushPromises();
    expect(formError().text()).toBe('還沒填：第 1 科老師、第 1 科開始日期');
    const reason = wrapper.get('[data-testid="scheduler-submit-blocked"]');
    expect(submitButton().attributes('disabled')).toBeDefined();
    expect(submitButton().attributes('aria-describedby').split(' ')).toContain(reason.attributes('id'));
    expect(createMultiSubjectPackage).not.toHaveBeenCalled();
  });

  it('月結費率修正後減回一科，按鈕說明換成目前停用原因', async () => {
    const { vm } = await mountScheduler({ allowPackageMode: true });
    vm.packageMode = true;
    vm.addPkgSubject();
    await flushPromises();
    await wrapper.findAll('.pkg-billing-switch [role=tab]').at(1).trigger('click');
    Object.assign(vm.pkgForm, { name: '合成月結', student_id: 1, rate: 0 });
    for (const s of vm.pkgForm.subjects) Object.assign(s, { teacher_id: 2, start_date: ymd(3) });
    await flushPromises();
    await submitButton().trigger('click');
    expect(formError().text()).toContain('請輸入大於 0 的每堂費率');
    vm.pkgForm.rate = 500;
    vm.pkgForm.subjects.pop();
    await flushPromises();
    expect(formError().exists()).toBe(false);
    const reason = wrapper.get('[data-testid="scheduler-submit-blocked"]');
    expect(reason.text()).toContain('至少需要 2 個科目');
    expect(submitButton().attributes('aria-describedby')).toBe(reason.attributes('id'));
    expect(createMultiSubjectPackage).not.toHaveBeenCalled();
  });

  it('重複科目按真正的取消鈕不送出，按繼續建立只送一次', async () => {
    const { vm } = await mountScheduler({ allowPackageMode: true });
    vm.packageMode = true;
    vm.addPkgSubject();
    vm.pkgForm.student_id = 1;
    vm.pkgForm.name = '合成方案';
    for (const subject of vm.pkgForm.subjects) Object.assign(subject, { subject: 'Math', teacher_id: 2, start_date: ymd(3) });
    await flushPromises();
    for (const accept of [false, true]) {
      await submitButton().trigger('click');
      await flushPromises();
      const question = document.querySelector('[role="alertdialog"]');
      expect(question.textContent).toContain('科目重複了');
      question.querySelector(accept ? '[data-testid="confirm-dialog-confirm"]' : '[data-testid="confirm-dialog-cancel"]').click();
      await flushPromises();
      expect(createMultiSubjectPackage).toHaveBeenCalledTimes(accept ? 1 : 0);
    }
  });

  it.each(['改名稱', '請求失效'])('確認重複科目期間%s，舊的確認不能建立新方案', async (reason) => {
    const { vm } = await mountScheduler({ allowPackageMode: true });
    vm.packageMode = true;
    vm.addPkgSubject();
    vm.pkgForm.student_id = 1;
    vm.pkgForm.name = '合成方案';
    for (const subject of vm.pkgForm.subjects) Object.assign(subject, { subject: 'Math', teacher_id: 2, start_date: ymd(3) });
    await flushPromises();
    await submitButton().trigger('click');
    await flushPromises();
    if (reason === '改名稱') vm.pkgForm.name = '另一方案';
    else invalidateRequestScope();
    document.querySelector('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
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
    expect(dialog().props('title')).toBe('要預排早於開課日的課嗎？');
    expect(dialog().props('description')).toContain('建立時已下課的時段會補登，其餘預排');
    expect(dialog().props('confirmLabel')).toBe('預排這一天');
    expect(dialog().props('description')).toContain(ymd(3));
    expect(dialog().props('description')).toContain(ymd(10));

    document.querySelector('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(dialog()).toBeUndefined();
    expect(vm.form.confirmed_dates).toEqual([]);

    vm.onDateClick({ ymd: ymd(3) });
    await flushPromises();
    document.querySelector('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    expect(dialog()).toBeUndefined();
    expect(vm.form.confirmed_dates).toEqual([ymd(3)]);
    expect(vm.manualScheduledDates).toEqual([ymd(3)]);
    expect(vm.confirmedDates).toEqual([]);
  });

  it.each([
    [17, '預排這一天', false],
    [19, '補登這一天', true],
  ])('今天早於開課日，在 %i 時依下課時間顯示「%s」並沿用原先排課分類', async (hour, label, isConfirmed) => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 30, hour));
    const { vm } = await mountScheduler({ initialDaysOfWeek: [3], initialStartTime: '16:00' });
    vm.form.course_start_date = ymd(7);
    await flushPromises();
    vm.onDateClick({ ymd: ymd(0) });
    await flushPromises();
    const dialog = document.querySelector('[role="alertdialog"]');
    const confirm = dialog.querySelector('[data-testid="confirm-dialog-confirm"]');
    expect(confirm.textContent.trim()).toBe(label);
    expect(dialog.textContent).toContain(isConfirmed ? '補登後會記為已上課' : '建立時已下課的時段會補登，其餘預排');
    confirm.click();
    await flushPromises();
    expect(vm.confirmedDates).toEqual(isConfirmed ? [ymd(0)] : []);
    expect(vm.manualScheduledDates).toEqual(isConfirmed ? [] : [ymd(0)]);
  });

  async function askBeforeEnd() {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 30, 17, 59, 59));
    const { vm } = await mountScheduler({ initialDaysOfWeek: [3], initialStartTime: '16:00' });
    vm.form.course_start_date = ymd(7);
    await flushPromises();
    vm.onDateClick({ ymd: ymd(0) });
    await flushPromises();
    expect(confirmDate().textContent.trim()).toBe('預排這一天');
    return vm;
  }

  const confirmDate = () => document.querySelector('[data-testid="confirm-dialog-confirm"]');

  it('C7 月結第一次就標出結算日，選好即移除該欄的錯誤', async () => {
    const { vm } = await mountScheduler();
    vm.form.payment_type = 'monthly';
    await flushPromises();
    await submitButton().trigger('click');
    await flushPromises();
    expect(formError().text()).toBe('還沒填：學生、老師、結算日');
    const settlement = group('結算日 *');
    expect(settlement.classes()).toContain('field-has-error');
    expect(settlement.get('select').attributes('aria-invalid')).toBe('true');
    await settlement.get('select').setValue('5');
    expect(formError().text()).toBe('還沒填：學生、老師');
    expect(settlement.classes()).not.toContain('field-has-error');
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
  });

  it.each(['auto_recurrence', 'manual_occurrence'])('過期的 %s 回應不顯示舊錯誤或重開重複課程確認', async (policy) => {
    const { vm } = await mountScheduler({
      initialStudentId: 1, initialTeacherId: 2, initialDaysOfWeek: [3], initialStartTime: '16:00',
    });
    Object.assign(vm.form, { scheduling_policy: policy, total_classes: 1, course_start_date: ymd(1) });
    await flushPromises();
    for (const change of ['scope', 'branch', 'form']) {
      const duplicate = change !== 'scope';
      let reject;
      createUniversalClassSchedule.mockImplementationOnce(() => new Promise((_, fail) => { reject = fail; }));
      const sending = vm.submit();
      await flushPromises();
      expect(reject).toBeTypeOf('function');
      if (change === 'branch') {
        await wrapper.setProps({ branchId: 2 });
        await wrapper.setProps({ branchId: 1 });
      } else if (change === 'form') vm.form.memo = '已改內容';
      else invalidateRequestScope();
      reject(Object.assign(new Error('舊分校拒絕'), { isDuplicateCourse: duplicate }));
      await sending;
      await flushPromises();
      expect(formError().exists()).toBe(false);
      expect(wrapper.emitted('duplicate-course')).toBeUndefined();
      expect(vm.submitting).toBe(false);
    }
  });

  it.each([[1, 17, true], [3, 18, false], [3, 19, true]])(
    '月結手動排在固定星期外，依送出的 %i 小時在 %i 時判定補登',
    async (hours, now, due) => {
      vi.useFakeTimers({ toFake: ['Date'] });
      vi.setSystemTime(new Date(2026, 11, 30, 16, 59, 59));
      const { vm } = await mountScheduler({
        initialStudentId: 1, initialTeacherId: 2, initialDaysOfWeek: [4], initialStartTime: '16:00',
      });
      Object.assign(vm.form, { payment_type: 'monthly', settlement_day: 5, course_start_date: ymd(1), end_date: ymd(1) });
      await flushPromises();
      vm.form.day_time_slots[0].duration_hours = hours;
      vm.onDateClick({ ymd: ymd(0) });
      await flushPromises();
      confirmDate().click();
      await flushPromises();
      vm.form.course_start_date = ymd(0);
      await flushPromises();
      vi.setSystemTime(new Date(2026, 11, 30, now));
      const pending = vm.submit();
      await flushPromises();
      expect(Boolean(confirmDate())).toBe(due);
      if (due) {
        document.querySelector('[data-testid="confirm-dialog-cancel"]').click();
        expect(createUniversalClassSchedule).not.toHaveBeenCalled();
      } else {
        expect(createUniversalClassSchedule).toHaveBeenCalledWith(expect.objectContaining({ duration_minutes: hours * 60 }));
      }
      await pending;
    },
  );

  it('跨午夜無法正確表示下課日期，先說明並阻止送出', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 30, 20));
    const { vm } = await mountScheduler({
      initialStudentId: 1, initialTeacherId: 2, initialDaysOfWeek: [3], initialStartTime: '23:00',
    });
    Object.assign(vm.form, { total_classes: 1, confirmed_dates: [ymd(0)], course_start_date: ymd(0) });
    await flushPromises();
    await vm.submit();
    await flushPromises();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
    expect(formError().text()).toContain('跨日');
  });

  async function pickPlannedDate(twoSlots = false, monthly = false) {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 30, 17, 59, 59));
    const { vm } = await mountScheduler({
      initialStudentId: 1, initialTeacherId: 2, initialDaysOfWeek: [3], initialStartTime: '16:00',
    });
    if (twoSlots) vm.form.day_time_slots.push({ ...vm.form.day_time_slots[0], start_time: '19:00', duration_hours: 1 });
    if (monthly) Object.assign(vm.form, { payment_type: 'monthly', settlement_day: 5, end_date: ymd(14) });
    vm.form.course_start_date = ymd(7);
    await flushPromises();
    vm.onDateClick({ ymd: ymd(0) });
    await flushPromises();
    expect(confirmDate().textContent.trim()).toBe('預排這一天');
    confirmDate().click();
    await flushPromises();
    vm.form.course_start_date = ymd(0);
    await flushPromises();
    expect(vm.manualScheduledDates).toEqual([ymd(0)]);
    return vm;
  }

  it.each([
    ['按堂取消', false, false, false],
    ['按堂確認', false, false, true],
    ['月結取消', false, true, false],
    ['月結確認', false, true, true],
    ['同日只有第一堂下課', true, false, true],
  ])('#6893 已選預排，按建立才跨下課：%s', async (_, twoSlots, monthly, accept) => {
    await pickPlannedDate(twoSlots, monthly);
    vi.setSystemTime(new Date(2026, 11, 30, 18));
    await submitButton().trigger('click');
    await flushPromises();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
    const dialog = document.querySelector('[role="alertdialog"]');
    expect(dialog.textContent).toContain('補登');
    expect(dialog.textContent).toContain('2026-12-30 16:00');
    expect(dialog.textContent).not.toContain('19:00');
    dialog.querySelector(accept ? '[data-testid="confirm-dialog-confirm"]' : '[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(createUniversalClassSchedule).toHaveBeenCalledTimes(accept ? 1 : 0);
    if (accept) {
      const rows = createUniversalClassSchedule.mock.calls[0][0].session_plan.filter(r => r.session_date === '2026-12-30');
      expect(rows.map(r => r.kind)).toEqual(twoSlots ? ['future', 'future'] : ['confirmed']);
    }
  });

  it('#6893 看著第一堂補登問題時第二堂也下課，要重新取得兩堂同意', async () => {
    await pickPlannedDate(true);
    vi.setSystemTime(new Date(2026, 11, 30, 18));
    await submitButton().trigger('click');
    await flushPromises();
    vi.setSystemTime(new Date(2026, 11, 30, 20));
    confirmDate().click();
    await flushPromises();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
    expect(document.querySelector('[role="alertdialog"]').textContent).toContain('2026-12-30 19:00');
    invalidateRequestScope();
    confirmDate().click();
    await flushPromises();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
  });

  it('#6893 下課前送出不多問，保留手動預排', async () => {
    await pickPlannedDate();
    await submitButton().trigger('click');
    await flushPromises();
    expect(confirmDate()).toBeNull();
    expect(createUniversalClassSchedule).toHaveBeenCalledOnce();
    expect(createUniversalClassSchedule.mock.calls[0][0].session_plan[0].kind).toBe('future');
  });

  it('#6893 送出時跨日，改表單再改回也不能沿用補登同意', async () => {
    const vm = await pickPlannedDate();
    vi.setSystemTime(new Date(2026, 11, 31, 0, 0));
    await submitButton().trigger('click');
    await flushPromises();
    expect(confirmDate().textContent).toContain('補登並建立');
    confirmDate().click();
    vm.form.teacher_id = '';
    vm.form.teacher_id = 2;
    await flushPromises();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
  });

  it('#6893 取消選取後重新點已下課的日期，已明確選補登就不重問', async () => {
    const vm = await pickPlannedDate();
    vi.setSystemTime(new Date(2026, 11, 30, 18));
    await vm.onDateClick({ ymd: ymd(0) });
    vm.form.course_start_date = ymd(7);
    await flushPromises();
    vm.onDateClick({ ymd: ymd(0) });
    await flushPromises();
    expect(confirmDate().textContent).toContain('補登這一天');
    confirmDate().click();
    await flushPromises();
    vm.form.course_start_date = ymd(0);
    await flushPromises();
    await submitButton().trigger('click');
    await flushPromises();
    expect(confirmDate()).toBeNull();
    expect(createUniversalClassSchedule.mock.calls[0][0].session_plan[0].kind).toBe('confirmed');
  });

  it.each(['分校去回', '請求失效', '表單卸載'])('#6893 建立完成前%s，舊建課提醒不能出現在另一份表單', async (change) => {
    const vm = await pickPlannedDate();
    let respond;
    createUniversalClassSchedule.mockImplementationOnce(() => new Promise(resolve => { respond = resolve; }));
    const call = vm.submit();
    await flushPromises();
    if (change === '分校去回') {
      await wrapper.setProps({ branchId: 2 });
      await wrapper.setProps({ branchId: 1 });
    } else if (change === '請求失效') invalidateRequestScope();
    else wrapper.unmount();
    respond({ scope_warning: '學段提醒' });
    await flushPromises();
    expect(confirmDate()).toBeNull();
    expect(wrapper.emitted('success')).toBeUndefined();
    await call;
  });

  it.each(['回覆前', '提醒已開'])('#6893 KeepAlive 在%s離頁，回來才看建課提醒，已建課不重送', async (when) => {
    const active = ref(true);
    const props = {
      branchId: 1, students: [{ id: 1, name: '合成學生' }], teachers: [{ id: 2, name: '合成老師', branch_ids: [1] }],
      rooms: [], initialStudentId: 1, initialTeacherId: 2, initialDaysOfWeek: [3],
    };
    const Page = { render: () => h(UniversalClassScheduler, props) };
    wrapper = mount({
      render: () => h(KeepAlive, null, { default: () => active.value ? h(Page) : null }),
    }, { attachTo: document.body });
    await flushPromises();
    const scheduler = wrapper.getComponent(UniversalClassScheduler);
    let finish;
    createUniversalClassSchedule.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    await submitButton().trigger('click');
    await flushPromises();
    const result = { dual_teacher_warning: '雙師提醒', scope_warning: '學段提醒' };
    if (when === '提醒已開') {
      finish(result);
      await flushPromises();
      expect(confirmDate()).not.toBeNull();
    }
    active.value = false;
    await flushPromises();
    if (when === '回覆前') finish(result);
    await flushPromises();
    expect(confirmDate()).toBeNull();
    expect(scheduler.emitted('success')).toBeUndefined();
    active.value = true;
    await flushPromises();
    const dialog = document.querySelector('[role="alertdialog"]');
    expect(dialog.textContent).toContain('雙師提醒');
    expect(dialog.textContent).toContain('學段提醒');
    expect(submitButton().element.disabled).toBe(true);
    await scheduler.vm.submit();
    expect(createUniversalClassSchedule).toHaveBeenCalledOnce();
    confirmDate().click();
    await flushPromises();
    expect(scheduler.emitted('success')).toEqual([[result]]);
  });

  it('#6893 同日兩時段，第一堂下課仍是預排，最晚一堂下課才改問補登', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 30, 17, 59));
    const { vm } = await mountScheduler({ initialDaysOfWeek: [3], initialStartTime: '16:00' });
    vm.form.course_start_date = ymd(7);
    vm.form.day_time_slots.push({ ...vm.form.day_time_slots[0], start_time: '19:00', duration_hours: 1 });
    await flushPromises();
    const date = ymd(0);
    vm.onDateClick({ ymd: date });
    await flushPromises();
    vi.setSystemTime(new Date(2026, 11, 30, 18));
    confirmDate().click();
    await flushPromises();
    expect(vm.manualScheduledDates).toEqual([date]);
    await vm.onDateClick({ ymd: date }); // unselect
    vm.onDateClick({ ymd: date });
    await flushPromises();
    vi.setSystemTime(new Date(2026, 11, 30, 20));
    confirmDate().click();
    await flushPromises();
    expect(vm.form.confirmed_dates).toEqual([]);
    expect(confirmDate().textContent.trim()).toBe('補登這一天');
    document.querySelector('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(vm.confirmedDates).toEqual([]);
  });

  it.each([false, true])('#6893 下課前開啟，最晚下課時按預排，須重新確認才可補登（接受 %s）', async (accept) => {
    const vm = await askBeforeEnd();
    vi.setSystemTime(new Date(2026, 11, 30, 18));
    const originalButton = confirmDate();
    originalButton.click();
    await flushPromises();
    expect(vm.form.confirmed_dates).toEqual([]);
    expect(confirmDate()).not.toBe(originalButton);
    expect(confirmDate().textContent.trim()).toBe('補登這一天');
    expect(document.querySelector('[role="alertdialog"]').textContent).toContain('補登後會記為已上課');
    if (accept) confirmDate().click();
    else document.querySelector('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(vm.confirmedDates).toEqual(accept ? [ymd(0)] : []);
    expect(vm.manualScheduledDates).toEqual([]);
    expect(confirmDate()).toBeNull();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
  });

  it.each([
    ['分校切換後切回', async () => { await wrapper.setProps({ branchId: 2 }); await wrapper.setProps({ branchId: 1 }); }],
    ['開課日改動後改回', (vm) => { vm.form.course_start_date = ymd(3); vm.form.course_start_date = ymd(7); }],
    ['時段改動', (vm) => { vm.form.day_time_slots[0].duration_hours = 3; }],
    ['帳號或分校請求已失效', () => { invalidateRequestScope(); }],
    ['已送出', (vm) => { vm.submitting = true; }],
  ])('#6893 確認期間%s，不套用原先的預排', async (_, change) => {
    const vm = await askBeforeEnd();
    await change(vm);
    confirmDate()?.click();
    await flushPromises();
    expect(vm.form.confirmed_dates).toEqual([]);
    expect(confirmDate()).toBeNull();
    expect(createUniversalClassSchedule).not.toHaveBeenCalled();
  });

  it('#6893 確認後同一輪離開表單，舊回呼不再勾選日期', async () => {
    const vm = await askBeforeEnd();
    const form = vm.form;
    confirmDate().click();
    wrapper.unmount();
    wrapper = null;
    await flushPromises();
    expect(form.confirmed_dates).toEqual([]);
  });

  it.each([false, true])('#6893 同分校 KeepAlive 離頁再回來，舊問題及已排入的回答都失效（已按 %s）', async (clicked) => {
    const active = ref(true);
    const Page = { render: () => h(UniversalClassScheduler, { branchId: 1, students: [], teachers: [], rooms: [] }) };
    wrapper = mount({
      render: () => h(KeepAlive, null, { default: () => active.value ? h(Page) : null }),
    }, { attachTo: document.body });
    await flushPromises();
    const vm = wrapper.getComponent(UniversalClassScheduler).vm;
    vm.form.course_start_date = ymd(7);
    await flushPromises();
    vm.onDateClick({ ymd: ymd(2) });
    await flushPromises();
    expect(confirmDate()).not.toBeNull();
    if (clicked) confirmDate().click();
    active.value = false;
    await flushPromises();
    expect(confirmDate()).toBeNull();
    active.value = true;
    await flushPromises();
    expect(wrapper.getComponent(UniversalClassScheduler).vm.form).toBe(vm.form);
    expect(vm.form.confirmed_dates).toEqual([]);
    expect(confirmDate()).toBeNull();
    vm.onDateClick({ ymd: ymd(2) });
    await flushPromises();
    confirmDate().click();
    await flushPromises();
    expect(vm.form.confirmed_dates).toEqual([ymd(2)]);
  });

  it('#6893 跨日改問補登後切換表單，舊回答不能生效', async () => {
    const vm = await askBeforeEnd();
    vi.setSystemTime(new Date(2026, 11, 31, 0));
    confirmDate().click();
    await flushPromises();
    expect(confirmDate().textContent.trim()).toBe('補登這一天');
    expect(document.querySelector('[role="alertdialog"]').textContent).toContain('2026-12-30');
    confirmDate().click();
    vm.packageMode = true;
    await flushPromises();
    expect(vm.form.confirmed_dates).toEqual([]);
    expect(confirmDate()).toBeNull();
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
    Object.assign(wrapper.vm.pkgForm.subjects[0], { teacher_id: 2, start_date: ymd(3) });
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
