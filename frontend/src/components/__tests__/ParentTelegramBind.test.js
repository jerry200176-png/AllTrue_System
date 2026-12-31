import { describe, it, expect, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import ParentTelegramBind from '../ParentTelegramBind.vue';
import { createParentTelegramBindCode } from '../../api';

vi.mock('../../api', () => ({ createParentTelegramBindCode: vi.fn(async () => ({ code: 'abc123def4', expires_in: 600 })) }));

describe('ParentTelegramBind', () => {
  it('shows the button, then the code and the instruction after a click', async () => {
    const w = mount(ParentTelegramBind, { props: { token: 't' } });
    expect(w.text()).toContain('綁定 Telegram 通知');
    expect(w.text()).toContain('原本的私人對話重新驗證，不用先解除綁定');
    expect(w.find('[data-testid="tg-code"]').exists()).toBe(false);
    await w.find('button').trigger('click');
    await flushPromises();
    expect(w.get('[data-testid="tg-code"]').text()).toBe('abc123def4');
    expect(w.text()).toContain('/start 加上這組代碼，10 分鐘內有效');
    expect(w.text()).toContain('請勿貼到群組');
    await w.setProps({ token: 'other-student' });
    expect(w.find('[data-testid="tg-code"]').exists()).toBe(false);
  });

  it('discards an earlier session’s delayed code', async () => {
    let resolve;
    createParentTelegramBindCode.mockImplementationOnce(() => new Promise((done) => { resolve = done; }));
    const w = mount(ParentTelegramBind, { props: { token: 'first' } });
    await w.find('button').trigger('click');
    await w.setProps({ token: 'next' });
    resolve({ code: 'old-code' });
    await flushPromises();
    expect(w.find('[data-testid="tg-code"]').exists()).toBe(false);
    expect(w.find('button').attributes('disabled')).toBeUndefined();
  });
});
