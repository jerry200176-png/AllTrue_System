import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

vi.mock('../../lib/bindingsApi.js', () => ({
  fetchBindings: vi.fn(),
  fetchBindingStats: vi.fn(),
  unbindBinding: vi.fn(),
}));

vi.mock('../../composables/useBranches', () => ({
  useBranches: () => ({
    branches: { value: [{ id: 1, name: '大安舊校' }, { id: 2, name: '敦化新校' }] },
    loadBranches: vi.fn().mockResolvedValue([]),
    getBranchName: (id) => (Number(id) === 1 ? '大安舊校' : '敦化新校'),
  }),
}));

import BindingManagementPage from '../../pages/BindingManagementPage.vue';
import { fetchBindings, fetchBindingStats } from '../../lib/bindingsApi.js';

describe('BindingManagementPage (#4075 stale campus-mismatch bindings)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    fetchBindings.mockResolvedValue({
      data: [
        {
          id: 101,
          student_id: 55,
          student_name: '轉校學生',
          campus_id: 2,
          campus_name: '敦化新校',
          binding_campus_id: 1,
          binding_campus_name: '大安舊校',
          campus_mismatch: true,
          line_user_id_masked: 'U1111111…1111',
          bound_at: '2026-10-01 10:00:00',
          verified_at: '2026-10-01 10:05:00',
        },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    });
    fetchBindingStats.mockResolvedValue({
      bound_count: 10,
      unverified_bound_count: 1,
      student_total: 20,
      campus_mismatch_count: 1,
    });
  });

  it('shows super admins the campus_mismatch filter, stat count, and stale binding campus label', async () => {
    const wrapper = mount(BindingManagementPage, {
      props: { userRole: 'super_admin', branchId: null },
    });
    await flushPromises();

    const statusOptions = wrapper.findAll('#bmp-status option').map((o) => o.element.value);
    expect(statusOptions).toContain('campus_mismatch');
    expect(wrapper.text()).toContain('分校不符舊綁定');
    expect(wrapper.text()).toContain('舊綁定分校：大安舊校（已轉校）');

    await wrapper.find('#bmp-status').setValue('campus_mismatch');
    await flushPromises();
    expect(fetchBindings).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'campus_mismatch' }));
    wrapper.unmount();
  });

  it('hides the super-admin campus_mismatch filter option and mismatch stat from directors', async () => {
    fetchBindingStats.mockResolvedValue({
      bound_count: 10,
      unverified_bound_count: 1,
      student_total: 20,
      campus_mismatch_count: 0,
    });
    fetchBindings.mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, total: 0 },
    });

    const wrapper = mount(BindingManagementPage, {
      props: { userRole: 'director', branchId: 2 },
    });
    await flushPromises();

    const statusOptions = wrapper.findAll('#bmp-status option').map((o) => o.element.value);
    expect(statusOptions).not.toContain('campus_mismatch');
    expect(wrapper.text()).not.toContain('分校不符舊綁定');
    wrapper.unmount();
  });
});
