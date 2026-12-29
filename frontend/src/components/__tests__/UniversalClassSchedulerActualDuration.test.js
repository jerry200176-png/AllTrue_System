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

import perfFlags from '../../lib/perfFlags';
import { createMultiSubjectPackage } from '../../lib/coursePackagesApi';
import {
  buildScheduleCandidates,
  mergeRecurringScheduleCandidates,
  nextOccurrenceDate,
  nextOccurrenceDates,
  rankScheduleCandidates,
} from '../../lib/scheduleCandidateSlots.js';
import UniversalClassScheduler from '../UniversalClassScheduler.vue';

/**
 * RFC_NONSTANDARD_SESSION_DURATION_BILLING — 建課表單的扣堂方式選項。
 *
 * 這組測試最重要的一條：旗標關閉時，表單必須跟改動前一模一樣。
 */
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

describe('UniversalClassScheduler — 依實際時長扣堂', () => {
  beforeEach(() => {
    perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED = false;
  });

  it('旗標關閉時完全看不到扣堂方式，也不會送出任何新欄位', async () => {
    const wrapper = await mountScheduler();

    expect(wrapper.find('.duration-basis-group').exists()).toBe(false);
    expect(wrapper.find('.coverage-preview').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('依實際上課時長換算');
    expect(wrapper.text()).not.toContain('標準一堂時長');

    wrapper.unmount();
  });

  it('旗標關閉時，排課次數仍然綁定購買總堂數（原有規則不變）', async () => {
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    vm.form.total_classes = 8;
    // 就算 deduction_basis 被塞成 actual_duration，旗標關閉時也不得生效。
    vm.form.deduction_basis = 'actual_duration';
    vm.form.planned_occurrences = 6;
    await flushPromises();

    expect(vm.isActualDuration).toBe(false);
    expect(vm.occurrenceTarget).toBe(8);
    expect(vm.durationCoverage).toBe(null);
    expect(vm.overageBlocksSubmit).toBe(false);

    wrapper.unmount();
  });

  // #6468: 12/24, a free slot on Wednesday 1/6. Before, the first lesson was 12/30, a day nobody checked.
  it.each([['2027-01-06', '2027-01-06'], ['', '2026-12-30']])('第一堂從帶進來的開課日起排：%s', async (initialCourseStartDate, first) => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T10:00:00+08:00') });
    try {
      const wrapper = await mountScheduler({ initialDaysOfWeek: [3], initialStartTime: '18:00', initialCalendarYmd: '2027-01-06', initialCourseStartDate });
      expect(wrapper.vm.form.course_start_date).toBe(initialCourseStartDate || '2026-12-24');
      expect(wrapper.vm.futureSessionOccurrences[0]).toMatchObject({ ymd: first, start_time: '18:00', duration_minutes: 120 });
      wrapper.unmount();
    } finally {
      vi.useRealTimers();
    }
  });

  // #6468: the subject typed to the assistant; the first slot follows it. Before, it was always 數學.
  it.each([['English', 'English'], ['', 'Math']])('打開時就是帶進來的科目：%s', async (initialSubject, subject) => {
    const wrapper = await mountScheduler({ initialDaysOfWeek: [3], initialStartTime: '18:00', initialSubject });
    expect([wrapper.vm.form.subject, wrapper.vm.form.day_time_slots.map((slot) => slot.subject)]).toEqual([subject, [subject]]);
    wrapper.unmount();
  });

  it('月結開課日不在固定星期時，仍顯示開課日首堂並保留後續固定星期', async () => {
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    vm.form.payment_type = 'monthly';
    vm.form.course_start_date = '2026-05-01';
    vm.form.end_date = '2026-05-31';
    vm.form.days_of_week = [4];
    vm.form.start_time = '18:00';
    vm.form.duration_hours = 2;
    await flushPromises();

    expect(vm.monthlySystemOccurrences.map((entry) => entry.ymd)).toEqual([
      '2026-05-01', '2026-05-07', '2026-05-14', '2026-05-21', '2026-05-28',
    ]);
    expect(vm.monthlyPreviewText).toContain('含開課日首堂');
    expect(vm.monthlyPreviewText).toContain('共 5 堂');

    wrapper.unmount();
  });

  it('未來月結開課日剛好在固定星期時，開課日就是首堂（不可被略過）', async () => {
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    // Future date: a past fixed-weekday opening date is auto-added to confirmed_dates instead.
    vm.form.payment_type = 'monthly';
    vm.form.course_start_date = '2099-01-01';
    vm.form.end_date = '2099-01-31';
    vm.form.days_of_week = [4];
    vm.form.start_time = '18:00';
    vm.form.duration_hours = 2;
    await flushPromises();

    expect(vm.monthlySystemOccurrences.map((entry) => entry.ymd)).toEqual([
      '2099-01-01', '2099-01-08', '2099-01-15', '2099-01-22', '2099-01-29',
    ]);
    expect(vm.monthlyPreviewText).toContain('共 5 堂');

    wrapper.unmount();
  });

  it('in-app #320 / GitHub #3070: package session subjects preserve fixed-vs-flexible pre-schedule choice in payload', async () => {
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;
    vm.packageMode = true;
    await flushPromises();
    const controls = wrapper.findAll('[aria-label="第 1 科排課方式"] [data-slot=button]');
    expect(controls.map(c => c.text())).toEqual(['逐堂選日期', '每週固定']);
    await controls[1].trigger('click');
    expect(controls[1].attributes('aria-pressed')).toBe('true');
    expect(wrapper.text()).toContain('每週 1 堂');
    await controls[0].trigger('click');
    expect(controls[0].attributes('aria-pressed')).toBe('true');
    expect(wrapper.find('.pkg-fixed-schedule-fields').exists()).toBe(false);
    vm.pkgForm.student_id = 1;
    vm.pkgForm.name = '多科共用方案 #320';
    vm.pkgForm.payment_type = 'session';
    vm.pkgForm.total_sessions = 8;
    vm.pkgForm.rate = 500;
    vm.pkgForm.subjects = [
      {
        subject: 'Math',
        teacher_id: 2,
        duration_hours: 2,
        start_date: '2026-09-21',
        fixed_schedule: true,
        days_of_week: [2],
        start_time: '17:00',
        confirmed_dates: [],
      },
      {
        subject: 'English',
        teacher_id: 2,
        duration_hours: 2,
        start_date: '2026-09-21',
        fixed_schedule: false,
        days_of_week: [5],
        start_time: '18:00',
        confirmed_dates: [],
      },
    ];

    await vm.submitPackage();

    expect(createMultiSubjectPackage).toHaveBeenCalledWith(expect.objectContaining({
      subjects: [
        expect.objectContaining({ days_of_week: [2], start_time: '17:00' }),
        expect.not.objectContaining({ days_of_week: expect.anything(), start_time: expect.anything() }),
      ],
    }));

    wrapper.unmount();
  });

  it('旗標開啟後，選了依實際時長才會出現標準堂長與排課次數', async () => {
    perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED = true;
    const wrapper = await mountScheduler();

    expect(wrapper.find('.duration-basis-group').exists()).toBe(true);
    // 預設仍是「每次上課扣一堂」，不是預設換算。
    expect(wrapper.vm.form.deduction_basis).toBe('fixed_session');
    expect(wrapper.find('.coverage-preview').exists()).toBe(false);

    wrapper.vm.form.deduction_basis = 'actual_duration';
    await flushPromises();

    expect(wrapper.vm.isActualDuration).toBe(true);
    expect(wrapper.text()).toContain('這門課的標準一堂時長');
    expect(wrapper.text()).toContain('預計排課次數');

    wrapper.unmount();
  });

  it('排課次數可以與購買堂數不同（D6 解耦）', async () => {
    perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED = true;
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    vm.form.deduction_basis = 'actual_duration';
    vm.form.total_classes = 8;
    vm.form.planned_occurrences = 6;
    await flushPromises();

    expect(vm.occurrenceTarget).toBe(6);
    expect(vm.safePlannedSessions).toBe(8);

    wrapper.unmount();
  });

  it('標準堂長是這門課自己的值：同一份排課會因標準不同而超額或有餘額', async () => {
    perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED = true;
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    vm.form.deduction_basis = 'actual_duration';
    vm.form.total_classes = 8;
    vm.form.planned_occurrences = 6;
    vm.form.duration_hours = 3; // 每次 180 分鐘
    vm.form.days_of_week = [1, 2, 3, 4, 5, 6, 7];
    await flushPromises();

    // 標準 120：8 × 120 = 960 分鐘 < 6 × 180 = 1080 → 超額
    vm.form.standard_lesson_minutes = 120;
    await flushPromises();
    expect(vm.durationCoverage.entitlementMinutes).toBe(960);
    expect(vm.durationCoverage.scheduledMinutes).toBe(1080);
    expect(vm.durationCoverage.fullyCoveredOccurrences).toBe(5);
    expect(vm.durationCoverage.uncoveredMinutes).toBe(120);
    expect(vm.durationCoverage.uncoveredLessonEquivalent).toBe('1.00');
    expect(vm.needsOverageConfirmation).toBe(true);
    expect(vm.overageBlocksSubmit).toBe(true);

    // 同一份排課，標準改成 180：8 × 180 = 1440 分鐘 > 1080 → 有餘額
    vm.form.standard_lesson_minutes = 180;
    await flushPromises();
    expect(vm.durationCoverage.entitlementMinutes).toBe(1440);
    expect(vm.durationCoverage.fullyCoveredOccurrences).toBe(6);
    expect(vm.durationCoverage.uncoveredMinutes).toBe(0);
    expect(vm.durationCoverage.remainingLessonEquivalent).toBe('2.00');
    expect(vm.needsOverageConfirmation).toBe(false);
    expect(vm.overageBlocksSubmit).toBe(false);

    wrapper.unmount();
  });

  it('超額時未勾確認就擋住送出，勾了才放行', async () => {
    perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED = true;
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    vm.form.deduction_basis = 'actual_duration';
    vm.form.standard_lesson_minutes = 120;
    vm.form.total_classes = 8;
    vm.form.planned_occurrences = 6;
    vm.form.duration_hours = 3;
    vm.form.days_of_week = [1, 2, 3, 4, 5, 6, 7];
    await flushPromises();

    expect(vm.overageBlocksSubmit).toBe(true);
    expect(wrapper.find('.coverage-overage').exists()).toBe(true);

    vm.form.overage_confirmed = true;
    await flushPromises();
    expect(vm.overageBlocksSubmit).toBe(false);

    wrapper.unmount();
  });

  it('每次上課的扣堂比例照這門課的標準換算，不是固定 1.5', async () => {
    perfFlags.ACTUAL_DURATION_DEDUCTION_ENABLED = true;
    const wrapper = await mountScheduler();
    const vm = wrapper.vm;

    vm.form.deduction_basis = 'actual_duration';
    vm.form.total_classes = 8;
    vm.form.planned_occurrences = 6;
    vm.form.duration_hours = 3; // 180 分鐘
    vm.form.days_of_week = [1, 2, 3, 4, 5, 6, 7];

    for (const [standard, expected] of [[120, '1.50'], [180, '1.00'], [90, '2.00'], [60, '3.00']]) {
      vm.form.standard_lesson_minutes = standard;
      await flushPromises();
      expect(vm.perOccurrenceLessonEquivalents).toEqual([{ minutes: 180, lessons: expected }]);
    }

    wrapper.unmount();
  });
});

describe('scheduleCandidateSlots', () => {
  it('calculates the next weekday and ranks free slots before blocked slots', () => {
    expect(nextOccurrenceDate('2026-09-01', 1)).toBe('2026-09-07');
    expect(nextOccurrenceDates('2026-09-01', 1, 4)).toEqual([
      '2026-09-07', '2026-09-14', '2026-09-21', '2026-09-28',
    ]);
    const candidates = buildScheduleCandidates({ date: '2026-09-01', weekday: 2, windowStart: '16:00', windowEnd: '18:00', durationMinutes: 60, classType: 'one_on_one', busySlots: [] });
    expect(rankScheduleCandidates(candidates)[0].status).toBe('available');
    expect(candidates).toHaveLength(3);
  });

  it('blocks a recurring candidate when any checked occurrence conflicts', () => {
    const occurrence = (date, busySlots) => buildScheduleCandidates({
      date,
      weekday: 2,
      windowStart: '16:00',
      windowEnd: '18:00',
      durationMinutes: 60,
      classType: 'one_on_one',
      busySlots,
    });
    const candidates = mergeRecurringScheduleCandidates([
      occurrence('2026-09-01', []),
      occurrence('2026-09-08', [{ start_time: '16:00', end_time: '17:00', class_type: 'one_on_one' }]),
      occurrence('2026-09-15', []),
      occurrence('2026-09-22', []),
    ]);

    expect(candidates.find((candidate) => candidate.start_time === '16:00')).toMatchObject({
      status: 'conflict',
      occurrenceCount: 3,
      occurrenceTotal: 4,
    });
    expect(candidates.find((candidate) => candidate.start_time === '17:00')).toMatchObject({
      status: 'available',
      occurrenceCount: 4,
      occurrenceTotal: 4,
    });
  });
});

describe('teacher service branches', () => {
  it('shows existing branch bindings in teacher choices and the coordination badge', async () => {
    const wrapper = await mountScheduler();
    wrapper.vm.form.teacher_id = 2;
    await flushPromises();
    expect(wrapper.vm.teacherOptions[0].label).toContain('內湖分校');
    expect(wrapper.vm.selectedTeacherBranchSummary).toBe('可服務：內湖分校');
    wrapper.unmount();
  });
});
