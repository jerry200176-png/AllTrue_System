import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ParentLoginCard from '../ParentLoginCard.vue';
import ParentSettingsTab from '../ParentSettingsTab.vue';

describe('ParentLoginCard (Apple-style login, #4986)', () => {
  it('associates labels with inputs and emits login & field updates', async () => {
    const w = mount(ParentLoginCard, {
      props: { name: '', phone: '', liffAvailable: true, loginError: '' },
    });
    await w.get('#parent-login-name').setValue('王小明');
    await w.get('#parent-login-phone').setValue('0912345678');
    expect(w.emitted('update:name')?.[0]).toEqual(['王小明']);
    expect(w.emitted('update:phone')?.[0]).toEqual(['0912345678']);
    const loginBtn = w.findAll('button').find((b) => b.text().trim() === '登入');
    await loginBtn.trigger('click');
    expect(w.emitted('login')).toHaveLength(1);
  });

  it('gives staff a way out to the staff sign-in (#6584)', () => {
    const w = mount(ParentLoginCard, { props: { name: '', phone: '', liffAvailable: false, loginError: '' } });
    const link = w.get('[data-testid="parent-login-staff-link"]');
    expect(link.text()).toBe('老師／職員登入');
    expect(link.attributes('href')).toBe('/?staff=1');
  });
});

describe('ParentSettingsTab (Apple-style settings, #4986)', () => {
  it('exposes settings region, LINE bind status, and logout action', async () => {
    const w = mount(ParentSettingsTab, {
      props: {
        studentName: '王小明',
        lineLinked: true,
        learningFeedbackPush: true,
        parentReleaseNotes: [{ id: 'n1', title: '介面更新', summary: '全新清爽版面' }],
      },
      global: { stubs: { TextSizeToggle: true, ParentTelegramBind: true } },
    });

    expect(w.get('#parent-panel-settings').attributes('aria-label')).toBe('設定');
    expect(w.text()).toContain('已綁定 LINE');
    const logoutBtn = w.findAll('button').find((b) => b.text().trim() === '登出');
    await logoutBtn.trigger('click');
    expect(w.emitted('logout')).toHaveLength(1);
  });
});
