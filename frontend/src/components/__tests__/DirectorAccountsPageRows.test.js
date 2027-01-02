// #6998 (in-app #709): merged director rows show one row per person with stacked 主任 / 老師 login accounts;
// standalone teachers who only hold a teacher account with director capability show plain guidance without 「由老師帳號授權」.
import { describe, it, expect, vi, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import DirectorAccountsPage from '../../pages/DirectorAccountsPage.vue';

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('DirectorAccountsPage one-row-per-person rendering (#6998)', () => {
  it('stacks linked teacher accounts under the director row and renders plain standalone teacher copy', async () => {
    const directors = [
      {
        id: 101,
        name: '合成主任甲',
        account: 'dir.a@example.test',
        campus_ids: [1, 2],
        campus_names: ['分校甲', '分校乙'],
        type: 'D',
        linked_accounts: [{ id: 201, name: '合成主任甲', account: 'tch.a@example.test', type: 'T' }],
      },
      {
        id: 102,
        name: '合成主任乙',
        account: 'dir.b@example.test',
        campus_ids: [1],
        campus_names: ['分校甲'],
        type: 'D',
        linked_accounts: [],
      },
      {
        id: 202,
        name: '合成老師丙',
        account: 'tch.c@example.test',
        campus_ids: [2],
        campus_names: ['分校乙'],
        type: 'T',
        linked_accounts: [],
      },
    ];
    vi.stubGlobal('fetch', vi.fn(async (url) => {
      const u = String(url);
      if (u.includes('/api/v1/directors/pending')) return { ok: true, status: 200, json: async () => [] };
      if (u.includes('/api/v1/directors')) return { ok: true, status: 200, json: async () => directors };
      if (u.includes('/api/v1/campuses')) return { ok: true, status: 200, json: async () => [{ id: 1, name: '分校甲' }, { id: 2, name: '分校乙' }] };
      return { ok: true, status: 200, json: async () => [] };
    }));

    const wrapper = mount(DirectorAccountsPage, {
      props: { token: 'synthetic-token' },
      global: { stubs: { teleport: true } },
    });
    await flushPromises();

    const rows = wrapper.findAll('section:first-of-type tbody tr');
    expect(rows).toHaveLength(3);

    // Merged person renders one row with both 主任 and 老師 login accounts + director action buttons.
    const mergedText = rows[0].text();
    expect(mergedText).toContain('合成主任甲');
    expect(mergedText).toContain('主任');
    expect(mergedText).toContain('dir.a@example.test');
    expect(mergedText).toContain('老師');
    expect(mergedText).toContain('tch.a@example.test');
    expect(rows[0].findAll('.account-entry')).toHaveLength(2);
    expect(rows[0].text()).toContain('編輯分校');
    expect(rows[0].text()).toContain('重設密碼');
    expect(rows[0].text()).toContain('刪除');

    // Plain single-account director renders without stacked role badges.
    expect(rows[1].findAll('.account-entry')).toHaveLength(0);
    expect(rows[1].text()).toContain('dir.b@example.test');

    // Standalone teacher with director capability renders clear plain copy and no legacy 「由老師帳號授權」 wording.
    const standaloneText = rows[2].text();
    expect(standaloneText).toContain('合成老師丙');
    expect(standaloneText).toContain('僅有老師帳號（可切換主任身分），請至「老師管理」維護');
    expect(standaloneText).not.toContain('由老師帳號授權');
    expect(standaloneText).not.toContain('編輯分校');

    wrapper.unmount();
  });
});
