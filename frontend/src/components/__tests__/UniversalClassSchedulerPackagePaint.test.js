import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const { createMultiSubjectPackageMock } = vi.hoisted(() => ({
  createMultiSubjectPackageMock: vi.fn(async () => ({
    package_id: 99,
    members: [
      { student_class_id: 101, subject_name: '英文', scheduling_policy: 'manual_occurrence' },
      { student_class_id: 102, subject_name: '國文', scheduling_policy: 'manual_occurrence' },
    ],
  })),
}));

vi.mock('../../lib/coursePackagesApi', () => ({
  createMultiSubjectPackage: createMultiSubjectPackageMock,
}));

import UniversalClassScheduler from '../UniversalClassScheduler.vue';

function futureYmd(daysAhead) {
  const d = new Date();
  d.setHours(12, 0, 0, 0);
  d.setDate(d.getDate() + daysAhead);
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

describe('UniversalClassScheduler multi-subject package paint & AB quick draft (#6065)', () => {
  it('supports AB-week quick draft across two manual subjects and submits planned_dates payload', async () => {
    createMultiSubjectPackageMock.mockClear();
    const wrapper = mount(UniversalClassScheduler, {
      props: {
        branchId: 17,
        students: [{ id: 2219, name: 'Test Student' }],
        teachers: [{ id: 151, name: 'Teacher A', branch_id: 17, branch_ids: [17] }],
        rooms: [],
        initialStudentId: 2219,
      },
      global: {
        stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true },
      },
    });

    // Switch to multi-subject package mode.
    const vm = wrapper.vm;
    vm.packageMode = true;
    await nextTick();
    vm.pkgForm.name = '英中 8 堂共用方案';
    vm.pkgForm.total_sessions = 8;
    vm.pkgForm.rate = 1650;
    vm.pkgForm.subjects[0].subject = 'English';
    vm.pkgForm.subjects[0].teacher_id = 151;
    vm.pkgForm.subjects[0].start_date = futureYmd(2);
    vm.pkgForm.subjects[0].start_time = '17:00';
    vm.addPkgSubject();
    vm.pkgForm.subjects[1].subject = 'Chinese';
    vm.pkgForm.subjects[1].teacher_id = 151;
    vm.pkgForm.subjects[1].start_date = futureYmd(2);
    vm.pkgForm.subjects[1].start_time = '17:00';
    await nextTick();

    // Repeated alternating quick-fill (4 + 4 from same start date) must preserve AB sequence with zero overlapping weeks.
    vm.pkgQuickFill.start_date = futureYmd(2);
    vm.pkgQuickFill.pattern = 'alternating';
    vm.pkgQuickFill.count = 4;
    await wrapper.get('[data-testid="pkg-quick-fill-btn"]').trigger('click');
    await nextTick();
    expect(vm.pkgForm.subjects[0].planned_dates).toEqual([futureYmd(2), futureYmd(16)]);
    expect(vm.pkgForm.subjects[1].planned_dates).toEqual([futureYmd(9), futureYmd(23)]);

    await wrapper.get('[data-testid="pkg-quick-fill-btn"]').trigger('click');
    await nextTick();
    expect(vm.pkgForm.subjects[0].planned_dates).toEqual([futureYmd(2), futureYmd(16), futureYmd(30), futureYmd(44)]);
    expect(vm.pkgForm.subjects[1].planned_dates).toEqual([futureYmd(9), futureYmd(23), futureYmd(37), futureYmd(51)]);

    // Toggle AB alternating paint mode and click an existing planned date to remove it, then re-paint.
    await wrapper.get('[data-testid="pkg-ab-toggle"]').trigger('click');
    expect(vm.pkgAlternatingMode).toBe(true);
    vm.pkgActiveSubjectIdx = 0;
    const d0 = vm.pkgForm.subjects[0].planned_dates[0];
    vm.onPkgDateClick({ ymd: d0, isPast: false, disabled: false });
    expect(vm.pkgForm.subjects[0].planned_dates).toHaveLength(3);
    vm.onPkgDateClick({ ymd: d0, isPast: false, disabled: false });
    expect(vm.pkgForm.subjects[0].planned_dates).toHaveLength(4);
    // Advancing in AB mode rotated active subject to index 1 (Chinese).
    expect(vm.pkgActiveSubjectIdx).toBe(1);

    await vm.submitPackage();
    expect(createMultiSubjectPackageMock).toHaveBeenCalledTimes(1);
    const payload = createMultiSubjectPackageMock.mock.calls[0][0];
    expect(payload.total_sessions).toBe(8);
    expect(payload.subjects[0].planned_dates).toHaveLength(4);
    expect(payload.subjects[0].planned_dates[0]).toEqual({ date: futureYmd(2), start_time: '17:00' });
    expect(payload.subjects[1].planned_dates).toHaveLength(4);
    expect(payload.subjects[1].planned_dates[0]).toEqual({ date: futureYmd(9), start_time: '17:00' });
  });

  it('deduplicates shared group slots (one_on_two) against total_sessions when painting and submitting', async () => {
    createMultiSubjectPackageMock.mockClear();
    const wrapper = mount(UniversalClassScheduler, {
      props: {
        branchId: 17,
        students: [{ id: 2219, name: 'Test Student' }],
        teachers: [{ id: 151, name: 'Teacher A', branch_id: 17, branch_ids: [17] }],
        rooms: [],
        initialStudentId: 2219,
      },
      global: {
        stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true },
      },
    });
    const vm = wrapper.vm;
    vm.packageMode = true;
    await nextTick();

    const sharedDate = futureYmd(5);
    vm.pkgForm.name = '團班 1 堂共用格';
    vm.pkgForm.class_type = 'one_on_two';
    vm.pkgForm.total_sessions = 1;
    vm.pkgForm.rate = 1650;
    vm.pkgForm.subjects[0].subject = 'English';
    vm.pkgForm.subjects[0].teacher_id = 151;
    vm.pkgForm.subjects[0].start_date = sharedDate;
    vm.pkgForm.subjects[0].start_time = '17:00';
    vm.addPkgSubject();
    vm.pkgForm.subjects[1].subject = 'Chinese';
    vm.pkgForm.subjects[1].teacher_id = 151;
    vm.pkgForm.subjects[1].start_date = sharedDate;
    vm.pkgForm.subjects[1].start_time = '17:00';
    await nextTick();

    vm.pkgActiveSubjectIdx = 0;
    vm.onPkgDateClick({ ymd: sharedDate, isPast: false, disabled: false });
    vm.pkgActiveSubjectIdx = 1;
    vm.onPkgDateClick({ ymd: sharedDate, isPast: false, disabled: false });

    expect(vm.pkgForm.subjects[0].planned_dates).toEqual([sharedDate]);
    expect(vm.pkgForm.subjects[1].planned_dates).toEqual([sharedDate]);
    expect(vm.pkgAllocatedSlotCount).toBe(1);

    await vm.submitPackage();
    expect(createMultiSubjectPackageMock).toHaveBeenCalledTimes(1);
    expect(createMultiSubjectPackageMock.mock.calls[0][0].subjects.map((x) => x.planned_dates))
      .toEqual([[{ date: sharedDate, start_time: '17:00' }], [{ date: sharedDate, start_time: '17:00' }]]);
  });

  it('keeps picked dates and the subject start date consistent, and stops at the package total', async () => {
    createMultiSubjectPackageMock.mockClear();
    const wrapper = mount(UniversalClassScheduler, {
      props: { branchId: 17, students: [{ id: 2219, name: 'Test Student' }], teachers: [], rooms: [], initialStudentId: 2219 },
      global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true } },
    });
    const vm = wrapper.vm;
    vm.packageMode = true;
    vm.addPkgSubject();
    vm.pkgForm.name = '共用方案';
    vm.pkgForm.total_sessions = 3;
    vm.pkgForm.subjects.forEach((s) => { s.teacher_id = 151; });
    vm.applyPkgQuickDraft(); // no date chosen anywhere: nothing is guessed
    expect(vm.pkgAllocatedSlotCount).toBe(0);
    vm.pkgForm.subjects[0].start_date = futureYmd(10);
    await nextTick();

    // The draft starts no earlier than the subject's own start date.
    vm.pkgQuickFill.count = 2;
    vm.applyPkgQuickDraft();
    expect(vm.pkgQuickFill.start_date).toBe(futureYmd(10));
    expect(vm.pkgForm.subjects.map((s) => s.planned_dates)).toEqual([[futureYmd(10)], [futureYmd(17)]]);

    // An earlier day clicked on purpose moves the start date sent; a subject with no start date takes its first lesson.
    vm.pkgActiveSubjectIdx = 0;
    vm.onPkgDateClick({ ymd: futureYmd(3), isPast: false, disabled: false });
    vm.onPkgDateClick({ ymd: futureYmd(4), isPast: false, disabled: false });
    expect(vm.pkgAllocatedSlotCount).toBe(3);
    await vm.submitPackage();
    expect(createMultiSubjectPackageMock.mock.calls[0][0].subjects.map((s) => s.start_date)).toEqual([futureYmd(3), futureYmd(17)]);
  });

  it('keeps an undated subject available for manual booking without changing fixed courses', async () => {
    createMultiSubjectPackageMock.mockClear();
    const vm = mount(UniversalClassScheduler, {
      props: { branchId: 17, students: [{ id: 22, name: 'Student' }], teachers: [], rooms: [], initialStudentId: 22 },
      global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true } },
    }).vm;
    vm.packageMode = true;
    vm.addPkgSubject();
    vm.pkgForm.name = '共用八堂';
    vm.pkgForm.total_sessions = 8;
    vm.pkgForm.subjects.forEach(s => Object.assign(s, { teacher_id: 151, start_date: futureYmd(2) }));
    Object.assign(vm.pkgForm.subjects[1], { fixed_schedule: true, days_of_week: [3] });
    await nextTick();
    await vm.submitPackage();
    expect(createMultiSubjectPackageMock).toHaveBeenCalledTimes(1);
    const [manual, fixed] = createMultiSubjectPackageMock.mock.calls[0][0].subjects;
    expect(manual).toMatchObject({ scheduling_policy: 'manual_occurrence', planned_dates: [] });
    expect(fixed.days_of_week).toEqual([3]);
    expect(fixed.scheduling_policy).toBeUndefined();
  });

  it('keeps the same subject selected when an earlier one is removed', async () => {
    const vm = mount(UniversalClassScheduler, {
      props: { branchId: 17, students: [], teachers: [], rooms: [] },
      global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true } },
    }).vm;
    vm.addPkgSubject();
    vm.addPkgSubject();
    vm.pkgActiveSubjectIdx = 2;
    const selected = vm.pkgForm.subjects[2].subject;
    vm.removePkgSubject(0);
    expect(vm.pkgForm.subjects[vm.pkgActiveSubjectIdx].subject).toBe(selected);
  });

  it('quick draft: joins full group slots, never fills another subject, keeps extending a long draft', async () => {
    const vm = mount(UniversalClassScheduler, {
      props: { branchId: 17, students: [], teachers: [], rooms: [] },
      global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true } },
    }).vm;
    vm.addPkgSubject();
    const dates = () => vm.pkgForm.subjects.map((s) => s.planned_dates.length);
    Object.assign(vm.pkgForm, { class_type: 'one_on_two', total_sessions: 8 });
    Object.assign(vm.pkgQuickFill, { start_date: futureYmd(2), pattern: 'weekly', count: 8 });
    vm.applyPkgQuickDraft();
    vm.pkgActiveSubjectIdx = 1;
    vm.applyPkgQuickDraft();
    expect(dates()).toEqual([8, 8]);
    expect(vm.pkgAllocatedSlotCount).toBe(8);

    vm.clearPkgPlannedDates();
    vm.pkgForm.subjects[1].fixed_schedule = true;
    vm.applyPkgQuickDraft();
    expect(dates()).toEqual([0, 0]);

    vm.pkgForm.subjects[1].fixed_schedule = false;
    Object.assign(vm.pkgForm, { class_type: 'one_on_one', total_sessions: 100 });
    vm.pkgQuickFill.pattern = 'alternating';
    for (let i = 0; i < 10; i++) vm.applyPkgQuickDraft();
    expect(dates()).toEqual([40, 40]);
  });

  it('opens on the one-course form and keeps both forms when switching (#6126)', async () => {
    const wrapper = mount(UniversalClassScheduler, {
      props: { branchId: 17, students: [{ id: 2219, name: 'Test Student' }], teachers: [{ id: 151, name: 'Teacher A', branch_id: 17, branch_ids: [17] }], rooms: [], allowPackageMode: true, title: '新增課程' },
      global: { stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true } },
    });
    const vm = wrapper.vm;
    const [single, shared] = wrapper.findAll('.usw-mode button');
    expect(single.attributes('aria-pressed')).toBe('true');
    expect(wrapper.find('.package-layout').exists()).toBe(false);
    const more = wrapper.get('[data-testid="scheduler-more"]');
    expect(more.attributes('open')).toBeUndefined();
    expect(more.text()).toContain('上課教室');
    vm.form.student_id = 2219;
    vm.form.memo = '週三晚上';
    vm.form.teaching_campus_id = 3;

    await shared.trigger('click');
    expect(wrapper.find('.package-layout').exists()).toBe(true);
    expect(vm.pkgForm.student_id).toBe(2219);
    expect(vm.teacherOptions.map((o) => o.value)).toEqual([151]); // home campus, whatever campus the other form chose
    await single.trigger('click');
    expect(vm.form.memo).toBe('週三晚上');
  });
});

it('shows a two-to-one timetable, warns about an extra first day and sends both weekly schedules intact #6671', async () => {
    createMultiSubjectPackageMock.mockClear();
    const wrapper = mount(UniversalClassScheduler, {
      props: {
        branchId: 17,
        students: [{ id: 2219, name: 'Test Student' }],
        teachers: [{ id: 151, name: 'Teacher A', branch_id: 17, branch_ids: [17] }],
        rooms: [],
        initialStudentId: 2219,
      },
      global: {
        stubs: { SearchableSelect: true, CoursePaymentDateField: true, AtNumberStepper: true, AtSubmitButton: true },
      },
    });

    // Switch to multi-subject package mode.
    const vm = wrapper.vm;
    vm.packageMode = true;
    await nextTick();
    vm.pkgForm.name = '共用 12 堂';
    vm.pkgForm.total_sessions = 12;
    vm.pkgForm.rate = 500;
    vm.addPkgSubject();
    const monday = 8 - new Date().getDay();
    const [math, english] = vm.pkgForm.subjects;
    Object.assign(math, { subject: 'Math', teacher_id: 151, start_date: futureYmd(monday), fixed_schedule: true, days_of_week: [1, 5] });
    Object.assign(english, { subject: 'English', teacher_id: 151, start_date: futureYmd(monday), fixed_schedule: true, days_of_week: [] });
    await nextTick();
    expect(wrapper.text()).toContain('請勾選固定上課的星期');
    await vm.submitPackage();
    expect(createMultiSubjectPackageMock).not.toHaveBeenCalled();
    english.days_of_week = [3];
    await nextTick();
    expect(wrapper.text()).toContain('每週 2 堂');
    expect(wrapper.text()).toContain('每週 1 堂');
    expect(wrapper.text()).toContain('與固定星期不同');
    english.start_date = futureYmd(monday + 2);
    await nextTick();
    expect(wrapper.text()).not.toContain('與固定星期不同');
    await vm.submitPackage();
    expect(createMultiSubjectPackageMock).toHaveBeenCalledOnce();
    const [payload] = createMultiSubjectPackageMock.mock.calls[0];
    expect(payload.total_sessions).toBe(12);
    expect(payload.subjects.map(s => s.days_of_week)).toEqual([[1, 5], [3]]);
    wrapper.unmount();
});
