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

vi.mock('../../lib/universalScheduleApi', () => ({
  createUniversalClassSchedule: vi.fn(),
  fetchCourseCalendarSnapshot: vi.fn(async () => ({ occupied: [] })),
  fetchPartnerCampusOptions: vi.fn(async () => ({ teachers: [], rooms: [] })),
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
});
