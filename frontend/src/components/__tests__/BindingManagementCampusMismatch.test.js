import { describe, it, expect, vi, beforeEach } from 'vitest';
import { ref } from 'vue';
import { mount, flushPromises } from '@vue/test-utils';

vi.mock('../../lib/bindingsApi.js', () => ({
  fetchBindings: vi.fn(),
  fetchBindingStats: vi.fn(),
  unbindBinding: vi.fn(),
}));

vi.mock('../../lib/useBranches', () => ({
  branches: ref([{ id: 1, name: '大安舊校' }, { id: 2, name: '敦化新校' }]),
  loadBranches: vi.fn().mockResolvedValue([]),
  getBranchName: (id) => (Number(id) === 1 ? '大安舊校' : '敦化新校'),
}));

import BindingManagementPage from '../../pages/BindingManagementPage.vue';
import { fetchBindings, fetchBindingStats, unbindBinding } from '../../lib/bindingsApi.js';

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

  it('a super admin on 「全部」 still sees the requests of the campus chosen in the top bar (#1442)', async () => {
    const wrapper = mount(BindingManagementPage, {
      props: { userRole: 'super_admin', branchId: 2 },
      global: { stubs: { BindingRequestsReview: { name: 'BindingRequestsReview', props: ['campusId'], methods: { load() {} }, template: '<div />' } } },
    });
    await flushPromises();
    const asked = () => wrapper.findComponent({ name: 'BindingRequestsReview' }).props('campusId');
    expect(asked()).toBe(2);
    await wrapper.findAll('select').at(0).setValue('1');
    expect(asked()).toBe(1);
    expect(fetchBindings).toHaveBeenNthCalledWith(1, expect.objectContaining({ campusId: null }));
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

  it('removes the stale row and refreshes stats when unbinding under the old binding campus filter', async () => {
    unbindBinding.mockResolvedValue({ ok: true });
    const wrapper = mount(BindingManagementPage, {
      props: { userRole: 'super_admin', branchId: 1 },
      attachTo: document.body,
    });
    await flushPromises();

    await wrapper.find('#bmp-status').setValue('campus_mismatch');
    await flushPromises();

    // Subsequent refresh returns empty after the stale binding is deleted.
    fetchBindings.mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, total: 0 },
    });
    fetchBindingStats.mockResolvedValue({
      bound_count: 10,
      unverified_bound_count: 1,
      student_total: 20,
      campus_mismatch_count: 0,
    });

    const statsCallsBefore = fetchBindingStats.mock.calls.length;
    const unbindTrigger = wrapper.find('button[aria-label="解除 轉校學生 的綁定"]');
    expect(unbindTrigger.exists()).toBe(true);
    await unbindTrigger.trigger('click');
    await flushPromises();

    const confirmBtn = Array.from(document.body.querySelectorAll('button')).find(
      (b) => b.textContent?.trim() === '確認解除',
    );
    expect(confirmBtn).toBeTruthy();
    confirmBtn.click();
    await flushPromises();

    expect(unbindBinding).toHaveBeenCalledWith(101);
    expect(fetchBindingStats.mock.calls.length).toBeGreaterThan(statsCallsBefore);
    expect(wrapper.text()).not.toContain('舊綁定分校：大安舊校（已轉校）');
    wrapper.unmount();
  });

  it('keeps a failed removal in view and rechecks with a read, never another delete', async () => {
    unbindBinding.mockRejectedValueOnce(Object.assign(new Error('Server Error'), { status: 500 }));
    const w = mount(BindingManagementPage, { props: { userRole: 'super_admin', branchId: 1 }, attachTo: document.body });
    await flushPromises();
    try {
      await w.get('button[aria-label="解除 轉校學生 的綁定"]').trigger('click');
      await flushPromises();
      const button = (label) => [...document.body.querySelectorAll('button')].find(b => b.textContent.trim() === label);
      button('確認解除').click();
      await flushPromises();
      expect(document.body.textContent).not.toContain('Server Error');
      expect(document.body.textContent).toContain('還無法確認是否已解除');
      expect(button('確認解除')).toBeUndefined();
      const before = fetchBindings.mock.calls.length;
      button('重新查詢清單').click();
      await flushPromises();
      expect(fetchBindings).toHaveBeenCalledTimes(before + 1);
      expect(unbindBinding).toHaveBeenCalledTimes(1);
      expect(w.text()).toContain('轉校學生');
    } finally { w.unmount(); }
  });

  it('separates channel response from delivery and drops it on campus change', async () => {
    fetchBindingStats.mockResolvedValueOnce({
      recent_line_replies: [
        { at: '2026-12-29T17:51:35+08:00', outcome: 'accepted' },
        { at: '2026-12-29T17:50:35+08:00', outcome: 'rejected' },
        { at: '2026-12-29T17:48:35+08:00', outcome: 'unknown' },
      ],
    });
    const w = mount(BindingManagementPage, { props: { userRole: 'director', branchId: 1 } });
    await flushPromises();
    const guide = () => w.get('[data-testid="binding-guide"]').text();
    expect(guide()).toContain('家長沒有收到任何回覆');
    expect(guide()).toContain('17:51');
    expect(guide()).toContain('LINE 已受理');
    expect(guide()).toContain('LINE 拒收');
    expect(guide()).not.toContain('已送達');
    await w.setProps({ branchId: 2 });
    await flushPromises();
    expect(guide()).not.toContain('17:51');
    w.unmount();
  });
});
