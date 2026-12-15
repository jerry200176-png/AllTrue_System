import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import McpConnectorPanel from '../McpConnectorPanel.vue';

describe('McpConnectorPanel', () => {
  const sampleMcp = {
    eligible: true,
    endpoint: 'https://daan.lifenet.com.tw/mcp',
    tools: [
      { id: 'whoami', title: '身分', description: '查自己的角色與可見分校。' },
      { id: 'director_day', title: '今日點名摘要', description: '查台北今天授課分校的點名與預排。' },
    ],
  };

  it('hides itself when the current user is not eligible', () => {
    const w = mount(McpConnectorPanel, { props: { mcp: { eligible: false, endpoint: null, tools: [] }, sessions: [] } });
    expect(w.find('[data-testid="mcp-connector-panel"]').exists()).toBe(false);
  });

  it('renders endpoint, tools, active AI sessions, copies URL, and emits revoke', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });

    const w = mount(McpConnectorPanel, {
      props: {
        mcp: sampleMcp,
        sessions: [
          { token_id: 11, device_label: 'Chrome', scope: 'session', created_at: '2026-12-14T10:00:00+08:00', expires_at: '2026-12-21T10:00:00+08:00' },
          { token_id: 22, device_label: 'AI 連線', scope: 'mcp', created_at: '2026-12-14T12:00:00+08:00', expires_at: '2026-12-14T13:00:00+08:00' },
        ],
      },
    });

    expect(w.get('[data-testid="mcp-endpoint-input"]').element.value).toBe('https://daan.lifenet.com.tw/mcp');
    expect(w.findAll('[data-testid="mcp-tool-item"]')).toHaveLength(2);
    // Only scope === 'mcp' sessions appear in the AI connections table.
    expect(w.findAll('[data-testid="mcp-session-row"]')).toHaveLength(1);

    await w.get('[data-testid="mcp-copy-btn"]').trigger('click');
    expect(writeText).toHaveBeenCalledWith('https://daan.lifenet.com.tw/mcp');

    await w.get('[data-testid="mcp-revoke-btn"]').trigger('click');
    expect(w.emitted('revoke')).toEqual([[22]]);
  });

  it('shows empty state when there are no active AI connections', () => {
    const w = mount(McpConnectorPanel, { props: { mcp: sampleMcp, sessions: [] } });
    expect(w.find('[data-testid="mcp-sessions-empty"]').exists()).toBe(true);
  });
});
