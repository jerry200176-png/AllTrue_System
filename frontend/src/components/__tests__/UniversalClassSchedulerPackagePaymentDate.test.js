// ABOUTME: Tests that the shared-package tab of the create-course form no longer asks for a payment date (#6884 Q6).
// ABOUTME: Both package billing modes send an empty payment date, with the rate and lesson count unchanged.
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

import { createMultiSubjectPackage } from '../../lib/coursePackagesApi';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';

const subject = (name, day) => ({
  subject: name, teacher_id: 2, duration_hours: 2, start_date: '2027-01-06', fixed_schedule: true,
  days_of_week: [day], start_time: '17:00', confirmed_dates: [],
});

async function mountPackage() {
  const wrapper = mount(UniversalClassScheduler, {
    props: {
      branchId: 1,
      allowPackageMode: true,
      students: [{ id: 1, name: '測試學生' }],
      teachers: [{ id: 2, name: '測試老師', branch_ids: [1] }],
      rooms: [],
    },
    attachTo: document.body,
  });
  await flushPromises();
  wrapper.vm.packageMode = true;
  await flushPromises();
  return wrapper;
}

describe('多科共用方案不再填繳費日期（#6884 Q6）', () => {
  beforeEach(() => vi.clearAllMocks());

  it.each(['session', 'monthly'])('%s：畫面上沒有繳費日期欄位', async (paymentType) => {
    const wrapper = await mountPackage();
    wrapper.vm.pkgForm.payment_type = paymentType;
    await flushPromises();

    expect(wrapper.text()).not.toContain('繳費日期');
    expect(wrapper.find('input[id^="course-payment-date-"]').exists()).toBe(false);
    wrapper.unmount();
  });

  it.each([
    ['session', (form) => { form.total_sessions = 8; form.rate = 500; }, { total_sessions: 8, rate: 500 }],
    ['monthly', (form) => { form.rate = 600; form.settlement_day = 5; }, { rate: 600, settlement_day: 5 }],
  ])('%s：送出的繳費日期是空值，費率與堂數不變', async (paymentType, fill, expected) => {
    const alerts = vi.spyOn(window, 'alert').mockImplementation(() => {});
    const wrapper = await mountPackage();
    const form = wrapper.vm.pkgForm;
    form.student_id = 1;
    form.name = '測試方案';
    form.payment_type = paymentType;
    await flushPromises();
    fill(form);
    form.subjects = [subject('Math', 2), subject('English', 4)];
    // A value left in the form by any other code path must not reach the request.
    form.paid_at = '2026-12-01';
    await flushPromises();

    await wrapper.vm.submitPackage();
    await flushPromises();

    expect(alerts.mock.calls).toEqual([]);
    expect(createMultiSubjectPackage).toHaveBeenCalledTimes(1);
    const payload = createMultiSubjectPackage.mock.calls[0][0];
    expect(payload.payment_type).toBe(paymentType);
    expect(payload.paid_at).toBeNull();
    expect(payload).toMatchObject(expected);
    alerts.mockRestore();
    wrapper.unmount();
  });
});
