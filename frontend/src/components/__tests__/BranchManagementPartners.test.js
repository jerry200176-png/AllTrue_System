import { mount, flushPromises } from '@vue/test-utils';
import { describe, expect, it, vi, beforeEach } from 'vitest';

const fetchMock = vi.fn();
vi.mock('../../lib/loadingBar', () => ({
  trackedFetch: (...args) => fetchMock(...args),
}));

import BranchManagementPage from '../../pages/BranchManagementPage.vue';

const jsonResp = (data, ok = true) => ({
  ok,
  status: ok ? 200 : 422,
  json: async () => data,
});

describe('BranchManagementPage campus partners (#5776)', () => {
  beforeEach(() => {
    fetchMock.mockReset();
  });

  it('loads partner pairs, adds a new pair (木柵 ↔ 興隆), and saves via PUT', async () => {
    fetchMock.mockImplementation(async (url, opts = {}) => {
      if (url === '/api/v1/admin/campuses') {
        return jsonResp([
          { id: 11, name: '新莊分校', code: 'xinzhuang', active: true, SwipeWindowMinutes: 30 },
          { id: 13, name: '新莊中平分校', code: 'zhongping', active: true, SwipeWindowMinutes: 30 },
          { id: 5, name: '木柵分校', code: 'muzha', active: true, SwipeWindowMinutes: 30 },
          { id: 6, name: '興隆分校', code: 'xinglong', active: true, SwipeWindowMinutes: 30 },
          { id: 1, name: '內湖分校', code: 'neihu', active: false, SwipeWindowMinutes: 30 },
        ]);
      }
      if (url === '/api/v1/system/settings/campus-partners' && (!opts.method || opts.method === 'GET')) {
        return jsonResp({ pairs: [[11, 13]], default: [[11, 13]] });
      }
      if (url === '/api/v1/system/settings/campus-partners' && opts.method === 'PUT') {
        const sent = JSON.parse(opts.body);
        return jsonResp({ message: '已更新合作分校', pairs: sent.pairs, affected_courses: 0 });
      }
      return jsonResp({}, false);
    });

    const w = mount(BranchManagementPage, { props: { token: 'super-tok' } });
    await flushPromises();

    expect(w.findAll('[data-testid="campus-partner-row"]')).toHaveLength(1);
    // #6172: a switched-off campus is not offered for a new pairing.
    expect(w.get('[data-testid="partner-select-a"]').text()).not.toContain('內湖分校');
    expect(w.get('[data-testid="partner-select-b"]').text()).not.toContain('內湖分校');
    expect(w.get('[data-testid="campus-partners-section"]').text()).toContain('新莊分校');
    expect(w.get('[data-testid="campus-partners-section"]').text()).toContain('新莊中平分校');

    // Prevent self-pair
    await w.get('[data-testid="partner-select-a"]').setValue('5');
    await w.get('[data-testid="partner-select-b"]').setValue('5');
    await w.get('[data-testid="add-campus-partner"]').trigger('click');
    expect(w.get('[role="alert"]').text()).toContain('不能與自己配對');

    // Add 木柵 (5) ↔ 興隆 (6) and save
    await w.get('[data-testid="partner-select-a"]').setValue('6');
    await w.get('[data-testid="partner-select-b"]').setValue('5');
    await w.get('[data-testid="add-campus-partner"]').trigger('click');
    expect(w.findAll('[data-testid="campus-partner-row"]')).toHaveLength(2);

    await w.get('[data-testid="save-campus-partners"]').trigger('click');
    await flushPromises();

    const putCall = fetchMock.mock.calls.find(([, opts]) => opts?.method === 'PUT');
    expect(putCall?.[0]).toBe('/api/v1/system/settings/campus-partners');
    expect(JSON.parse(putCall[1].body)).toEqual({ pairs: [[5, 6], [11, 13]] });
    expect(w.get('[data-testid="campus-partners-section"]').text()).toContain('已更新合作分校');
  });

  it('blocks editing and saving until initial partner read succeeds, and allows retry', async () => {
    let attempts = 0;
    fetchMock.mockImplementation(async (url) => {
      if (url === '/api/v1/admin/campuses') {
        return jsonResp([
          { id: 11, name: '新莊分校', code: 'xinzhuang', active: true, SwipeWindowMinutes: 30 },
          { id: 13, name: '新莊中平分校', code: 'zhongping', active: true, SwipeWindowMinutes: 30 },
        ]);
      }
      if (url === '/api/v1/system/settings/campus-partners') {
        attempts += 1;
        if (attempts === 1) return jsonResp({ message: '載入失敗' }, false);
        return jsonResp({ pairs: [[11, 13]], default: [[11, 13]] });
      }
      return jsonResp({}, false);
    });

    const w = mount(BranchManagementPage, { props: { token: 'super-tok' } });
    await flushPromises();

    expect(w.find('[data-testid="add-campus-partner"]').exists()).toBe(false);
    expect(w.get('[data-testid="save-campus-partners"]').attributes('disabled')).toBeDefined();
    expect(w.get('[role="alert"]').text()).toContain('載入失敗');

    await w.get('[data-testid="retry-campus-partners"]').trigger('click');
    await flushPromises();

    expect(w.findAll('[data-testid="campus-partner-row"]')).toHaveLength(1);
    expect(w.find('[data-testid="add-campus-partner"]').exists()).toBe(true);
  });
});
