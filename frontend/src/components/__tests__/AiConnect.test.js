import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { h, KeepAlive, reactive } from 'vue';
import { invalidateRequestScope } from '../../lib/requestScope.js';
import AiConnectEntry from '../AiConnectEntry.vue';
import AiConnectRows from '../AiConnectRows.vue';

vi.mock('../../lib/profileService', () => ({ getSecuritySummary: vi.fn() }));
import { getSecuritySummary } from '../../lib/profileService';

const endpoint = 'https://school.example/mcp';

describe('AiConnectRows (#6223)', () => {
  const rows = () => mount(AiConnectRows, { props: { endpoint } });

  it('opens Claude with this server and a Chinese name already filled in', () => {
    const link = rows().get('a[data-testid="ai-connect-claude"]');
    const url = new URL(link.attributes('href'));
    expect(url.origin + url.pathname).toBe('https://claude.ai/customize/connectors');
    expect(Object.fromEntries(url.searchParams)).toEqual({ modal: 'add-custom-connector', connectorName: '全真', connectorUrl: endpoint });
    expect(link.attributes('href')).toContain('connectorUrl=https%3A%2F%2Fschool.example%2Fmcp');
    expect(link.attributes('rel')).toContain('noopener');
  });

  it('gives ChatGPT the address, a copy button and at most three steps, on a computer', async () => {
    const w = rows();
    const row = w.get('[data-testid="ai-row-chatgpt"]');
    expect(row.get('input').element.value).toBe(endpoint);
    expect(row.findAll('li').length).toBeLessThanOrEqual(3);
    expect(row.text()).toContain('請用電腦設定一次');
    // OpenAI's two pages disagree on Plus and Pro: never promise them until a real account has done it.
    expect(row.text()).toContain('Plus、Pro 還不確定能不能接');
    expect(row.text()).toContain('由公司的管理者新增');
    expect(row.text()).not.toContain('手機'); // no source says a phone works afterwards
    expect(row.get('a').attributes('href')).toBe('https://chatgpt.com/plugins');
    await row.get('button').trigger('click');
    expect(w.emitted('copy')).toHaveLength(1);
  });

  it('says plainly that Gemini cannot be connected and offers nothing to press', () => {
    const row = rows().get('[data-testid="ai-row-gemini"]');
    expect(row.text()).toContain('台灣目前無法連接');
    expect(row.find('a, button, input').exists()).toBe(false);
  });
});

describe('AiConnectEntry (#6223)', () => {
  afterEach(() => vi.resetAllMocks());
  const open = async () => {
    const w = mount(AiConnectEntry, { props: { getToken: () => 'fixture' } });
    await flushPromises();
    return w;
  };

  it('takes an account that may connect to the screen', async () => {
    getSecuritySummary.mockResolvedValue({ data: { mcp: { eligible: true } } });
    const w = await open();
    expect(getSecuritySummary).toHaveBeenCalledExactlyOnceWith('fixture');
    await w.get('button').trigger('click');
    expect(w.emitted('open')).toHaveLength(1);
  });

  it.each([
    ['not allowed', () => getSecuritySummary.mockResolvedValue({ data: { mcp: { eligible: false } } })],
    ['unknown', () => getSecuritySummary.mockRejectedValue(new Error('offline'))],
  ])('is not on the page when the account is %s', async (_name, answer) => {
    answer();
    expect((await open()).find('button').exists()).toBe(false);
  });

  it('asks again when the kept-alive home page comes back for another account', async () => {
    getSecuritySummary.mockResolvedValue({ data: { mcp: { eligible: true } } });
    const show = reactive({ on: true });
    const w = mount({ render: () => h(KeepAlive, () => (show.on ? h(AiConnectEntry, { getToken: () => 'fixture' }) : null)) });
    await flushPromises();
    expect(w.find('button').exists()).toBe(true);
    show.on = false;
    await flushPromises();
    show.on = true;
    await flushPromises();
    expect(getSecuritySummary).toHaveBeenCalledTimes(1);
    show.on = false;
    await flushPromises();
    invalidateRequestScope();
    getSecuritySummary.mockResolvedValue({ data: { mcp: { eligible: false } } });
    show.on = true;
    await flushPromises();
    expect(w.find('button').exists()).toBe(false);
  });
});
