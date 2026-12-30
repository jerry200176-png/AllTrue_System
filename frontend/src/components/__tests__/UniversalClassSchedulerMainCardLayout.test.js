// ABOUTME: Tests the main card of the create-course form after the layout rework (#6884 §8.5, first slice).
// ABOUTME: Field order, the fee estimate sitting right under the fee, and the two removed items (payment date, start-date strip).
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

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
import UniversalClassScheduler from '../UniversalClassScheduler.vue';

async function mountScheduler(props = {}) {
  const wrapper = mount(UniversalClassScheduler, {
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

/** The first card's own grid: the fields a director fills for a common course, in screen order. */
const mainGrid = (wrapper) => wrapper.find('.scheduler-layout .scheduler-card > .scheduler-grid');
const mainLabels = (wrapper) => mainGrid(wrapper).findAll(':scope > .form-group > label').map((l) => l.text());
const mainOrder = (wrapper) => [...mainGrid(wrapper).element.children].map((el) => (
  el.classList.contains('fee-estimate') ? '[預估費用]' : (el.querySelector(':scope > label')?.textContent.trim() || el.className)
));

describe('新增課程主畫面版面（#6884 §8.5）', () => {
  beforeEach(() => vi.clearAllMocks());

  it('欄位順序：學生、老師、科目、上課類型、費用、購買堂數、試算、開課日、繳費方式', async () => {
    const wrapper = await mountScheduler();

    expect(mainOrder(wrapper)).toEqual([
      '學生 *', '老師 *', '科目 *', '上課類型 *', '單堂費用 *', '購買總堂數 *', '[預估費用]', '開課日 *', '繳費方式 *',
    ]);
    wrapper.unmount();
  });

  it('費用試算緊貼在費用欄下面（同一張卡片），不在右欄的日曆摘要裡', async () => {
    const wrapper = await mountScheduler();
    const estimates = wrapper.findAll('.fee-estimate');

    expect(estimates).toHaveLength(1);
    expect(estimates[0].element.parentElement).toBe(mainGrid(wrapper).element);
    expect(estimates[0].text()).toContain('每堂計費');
    expect(estimates[0].text()).toContain('NT$ 9,600');
    expect(estimates[0].text()).toContain('每堂 NT$ 1,200 × 8 堂');

    wrapper.vm.form.price_per_session = 1500;
    await flushPromises();
    expect(wrapper.find('.fee-estimate').text()).toContain('NT$ 12,000');
    wrapper.unmount();
  });

  it('月結制：結算日與課程結束日接在費用後面，試算與開課日順序不變', async () => {
    const wrapper = await mountScheduler();
    wrapper.vm.form.payment_type = 'monthly';
    await flushPromises();

    expect(mainLabels(wrapper)).toEqual([
      '學生 *', '老師 *', '科目 *', '上課類型 *', '單堂費用 *', '結算日 *', '課程結束日 *', '開課日 *', '繳費方式 *',
    ]);
    wrapper.unmount();
  });

  it('輔導課：沒有費用欄與試算，其他欄位順序不變', async () => {
    const wrapper = await mountScheduler();
    wrapper.vm.form.class_type = 'tutoring';
    await flushPromises();

    expect(wrapper.find('.fee-estimate').exists()).toBe(false);
    expect(wrapper.text()).toContain('輔導課免費，不需填金額，也不會產生應收帳款。');
    expect(mainLabels(wrapper)).toEqual(['學生 *', '老師 *', '科目 *', '上課類型 *', '購買總堂數 *', '開課日 *', '課程期間計算方式']);
    wrapper.unmount();
  });

  it('Q6：建課畫面沒有繳費日期（展開進階設定也沒有），送出的繳費日期維持空值', async () => {
    createUniversalClassSchedule.mockResolvedValue({ student_class_id: 1 });
    const wrapper = await mountScheduler();
    const more = wrapper.find('[data-testid="scheduler-more"]');
    more.element.open = true;
    await flushPromises();

    expect(more.find('summary').text()).toBe('進階設定');
    expect(wrapper.text()).not.toContain('繳費日期');
    expect(wrapper.find('input[id^="course-payment-date-"]').exists()).toBe(false);

    const vm = wrapper.vm;
    vm.form.student_id = 1;
    vm.form.teacher_id = 2;
    vm.form.scheduling_policy = 'manual_occurrence';
    vm.form.total_classes = 1;
    await vm.submit();

    expect(createUniversalClassSchedule).toHaveBeenCalledTimes(1);
    expect(createUniversalClassSchedule.mock.calls[0][0].paid_at).toBeNull();
    wrapper.unmount();
  });

  it.each([
    ['自動固定排課（按堂數）', (form) => { form.total_classes = 4; }, 'session'],
    ['月結制', (form) => { form.payment_type = 'monthly'; form.settlement_day = 5; form.end_date = '2027-02-28'; }, 'monthly'],
  ])('Q6：%s 送出的繳費日期也是空值，單價與計價單位不變', async (_name, fill, paymentType) => {
    createUniversalClassSchedule.mockResolvedValue({ student_class_id: 1 });
    const alerts = vi.spyOn(window, 'alert').mockImplementation(() => {});
    const wrapper = await mountScheduler({ initialCourseStartDate: '2027-01-06', initialCalendarYmd: '2027-01-06' });
    const vm = wrapper.vm;
    vm.form.student_id = 1;
    vm.form.teacher_id = 2;
    vm.form.days_of_week = [3]; // 2027-01-06 is a Wednesday
    vm.form.price_per_session = 1350;
    // A value left in the form by any other code path must not reach the request.
    vm.form.paid_at = '2026-12-01';
    fill(vm.form);
    await flushPromises();

    await vm.submit();
    await flushPromises();

    expect(alerts.mock.calls).toEqual([]);
    expect(createUniversalClassSchedule).toHaveBeenCalledTimes(1);
    const payload = createUniversalClassSchedule.mock.calls[0][0];
    expect(payload.scheduling_policy).toBe('auto_recurrence');
    expect(payload.payment_type).toBe(paymentType);
    expect(payload.paid_at).toBeNull();
    expect(payload.price_per_session).toBe(1350);
    expect(payload.rate_unit).toBe('session');
    alerts.mockRestore();
    wrapper.unmount();
  });

  it('#36：不再另外顯示「開課日：…」資訊條；開課日仍在欄位與月曆上', async () => {
    const wrapper = await mountScheduler({ initialCourseStartDate: '2027-01-06', initialCalendarYmd: '2027-01-06' });

    expect(wrapper.find('.course-start-info').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('開課日：');
    const startInput = mainGrid(wrapper).findAll('.form-group').find((g) => g.find('label').text() === '開課日 *').find('input[type="date"]');
    expect(startInput.element.value).toBe('2027-01-06');
    expect(wrapper.findAll('.cell-flag').map((f) => f.text())).toContain('開課');
    wrapper.unmount();
  });
});
