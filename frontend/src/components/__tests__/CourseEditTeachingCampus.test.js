import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { defineComponent, h, nextTick, ref } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import CourseEditForm from '../CourseEditForm.vue';
import {
  notifyCampusPartnersUpdated,
  usePartnerCampuses,
  useTeachingCampusEditPickers,
} from '../../composables/usePartnerCampuses';

vi.mock('../../lib/substituteApi.js', () => ({ fetchTeacherAvailability: vi.fn(async () => []) }));

describe('CourseEditForm teaching campus selector (#5776)', () => {
  it('hides teaching campus selector when no partner campuses exist', () => {
    const w = mount(CourseEditForm, {
      props: {
        branchId: 6,
        modelValue: { subject: 'Math', teacher_id: 1, payment_type: 'session', teaching_campus_id: null },
        teachingCampusOptions: [],
      },
      global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
    });
    expect(w.find('[data-testid="teaching-campus-select"]').exists()).toBe(false);
  });

  it('shows teaching campus selector when partner options are provided and emits updated teaching_campus_id', async () => {
    const w = mount(CourseEditForm, {
      props: {
        branchId: 6,
        modelValue: { subject: 'Math', teacher_id: 1, payment_type: 'session', teaching_campus_id: null },
        teachingCampusOptions: [
          { id: null, name: '興隆分校（原分校）' },
          { id: 5, name: '木柵分校' },
        ],
      },
      global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
    });
    await nextTick();
    const sel = w.get('[data-testid="teaching-campus-select"]');
    expect(sel.findAll('option').map((o) => o.text())).toEqual(['興隆分校（原分校）', '木柵分校']);

    await sel.setValue(5);
    await nextTick();
    const emitted = w.emitted('update:modelValue');
    expect(emitted).toBeTruthy();
    expect(Number(emitted[emitted.length - 1][0].teaching_campus_id)).toBe(5);
  });
});

describe('usePartnerCampuses & useTeachingCampusEditPickers (#5776)', () => {
  it('loads partner campuses, refreshes on campus-partners-updated, clears on branch change, and respects enabled()', async () => {
    const branchId = ref(6);
    const enabled = ref(true);
    let call = 0;
    const fetchFn = vi.fn(async () => {
      call += 1;
      const rows = call === 1
        ? [{ id: 6, name: '興隆分校', partner_campuses: [{ id: 5, name: '木柵分校' }] }]
        : [
            { id: 6, name: '興隆分校', partner_campuses: [{ id: 5, name: '木柵分校' }, { id: 11, name: '新莊分校' }] },
            { id: 13, name: '新莊中平', partner_campuses: [] },
          ];
      return { ok: true, json: async () => rows };
    });

    let api;
    const Host = defineComponent({
      setup() {
        api = usePartnerCampuses(() => branchId.value, { fetchFn, enabled: () => enabled.value });
        return () => h('div');
      },
    });
    const w = mount(Host);

    await api.loadPartnerCampuses();
    expect(api.currentBranchName.value).toBe('興隆分校');
    expect(api.partnerCampuses.value).toEqual([{ id: 5, name: '木柵分校' }]);

    notifyCampusPartnersUpdated();
    await flushPromises();
    expect(api.partnerCampuses.value).toEqual([
      { id: 5, name: '木柵分校' },
      { id: 11, name: '新莊分校' },
    ]);

    branchId.value = 13;
    await api.loadPartnerCampuses();
    expect(api.currentBranchName.value).toBe('新莊中平');
    expect(api.partnerCampuses.value).toEqual([]);

    const callsBeforeDisabled = fetchFn.mock.calls.length;
    enabled.value = false;
    await api.loadPartnerCampuses();
    expect(fetchFn.mock.calls.length).toBe(callsBeforeDisabled);

    w.unmount();
  });

  it('reconciles incompatible teacher/room only when user switches campus and partner fetch succeeds', async () => {
    const branchId = ref(6);
    const isOpen = ref(false);
    const editingId = ref(100);
    const editingCourseRaw = ref({ id: 100, teacher_id: 1, teacher_name: '甲師' });
    const form = ref({
      student_id: 20,
      teacher_id: 1,
      room_id: 10,
      teaching_campus_id: null,
      original_teaching_campus_id: null,
    });
    const partnerCampuses = ref([{ id: 5, name: '木柵分校' }]);
    const currentBranchName = ref('興隆分校');
    const baseTeachers = ref([{ id: 1, username: '甲師' }]);
    const baseRooms = ref([{ id: 10, name: '興隆A' }]);
    const fetchFn = vi.fn(async (url) => {
      if (url.startsWith('/api/v1/teachers')) return { ok: true, json: async () => [{ id: 2, name: '乙師' }] };
      return { ok: true, json: async () => [{ id: 20, name: '木柵B' }] };
    });

    let pickers;
    const Host = defineComponent({
      setup() {
        pickers = useTeachingCampusEditPickers({
          getBranchId: () => branchId.value,
          form,
          isOpen: () => isOpen.value,
          editingId,
          editingCourseRaw,
          partnerCampuses,
          currentBranchName,
          baseTeachers,
          baseRooms,
          fetchFn,
        });
        return () => h('div');
      },
    });
    const w = mount(Host);

    // Opening editor preserves existing teacher & room
    isOpen.value = true;
    await flushPromises();
    expect(form.value.teacher_id).toBe(1);
    expect(form.value.room_id).toBe(10);
    expect(pickers.editTeachingCampusOptions.value.map((o) => o.id)).toEqual([null, 5]);

    // Switching campus fetches partner pickers and clears incompatible teacher/room
    form.value = { ...form.value, teaching_campus_id: 5 };
    await flushPromises();
    expect(fetchFn).toHaveBeenCalledWith('/api/v1/teachers?teaching_campus_id=5&student_id=20', expect.any(Object));
    expect(fetchFn).toHaveBeenCalledWith('/api/v1/rooms?teaching_campus_id=5&student_id=20', expect.any(Object));
    expect(pickers.editTeacherOptions.value.map((t) => t.id)).toEqual([2]);
    expect(pickers.editRoomOptions.value.map((r) => r.id)).toEqual([20]);
    expect(form.value.teacher_id).toBe('');
    expect(form.value.room_id).toBeNull();

    w.unmount();
  });

  it('wires teaching campus props into CourseManagement, StudentsList, and SmartCalendar', () => {
    const read = (rel) => readFileSync(resolve(__dirname, rel), 'utf8');
    const courseMgmt = read('../../pages/CourseManagement.vue');
    const studentsList = read('../../pages/StudentsList.vue');
    const smartCalendar = read('../../pages/SmartCalendar.vue');

    for (const src of [courseMgmt, studentsList]) {
      expect(src).toContain(':teaching-campus-options="editTeachingCampusOptions"');
      expect(src).toContain(':teaching-campus-loading="partnerEditLoading"');
      expect(src).toContain(':partner-campuses="partnerCampuses"');
    }
    expect(studentsList).toContain('teaching_campus_id: form.teaching_campus_id || null');
    expect(smartCalendar).toContain(':partner-campuses="partnerCampuses"');
  });
});
