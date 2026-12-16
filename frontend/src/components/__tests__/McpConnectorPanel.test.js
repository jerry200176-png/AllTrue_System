import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { ymdInTaipei } from '../../lib/sessionDates';
import McpConnectorPanel from '../McpConnectorPanel.vue';

vi.mock('../../lib/loadingBar', () => ({
  trackedFetch: vi.fn(),
}));

import { trackedFetch } from '../../lib/loadingBar';

describe('McpConnectorPanel', () => {
  const sampleMcp = {
    eligible: true,
    endpoint: 'https://daan.lifenet.com.tw/mcp',
    tools: [
      { id: 'whoami', title: '身分與分校', description: '查自己的角色與可見分校。' },
      { id: 'my_reports', title: '我的回報進度', description: '查本人近期回報進度。' },
      { id: 'director_briefing', title: '分校班務總覽', description: '查單一分校今日點名與優先待處理事項。' },
      { id: 'find_available_slots', title: '老師排課空檔', description: '查單一分校老師可排課空檔。' },
      { id: 'student_snapshot', title: '學生現況快覽', description: '查單一學生在學課程、請假與帳務摘要。' },
      { id: 'leave_and_makeup_list', title: '請假與待補課名單', description: '查請假申請、待老師回覆與待補課名單。' },
      { id: 'billing_status_lookup', title: '分校帳務繳費狀態', description: '查本月已入帳、待對帳與未繳帳單。' },
    ],
  };

  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('hides itself when the current user is not eligible', () => {
    const w = mount(McpConnectorPanel, { props: { mcp: { eligible: false, endpoint: null, tools: [] }, sessions: [] } });
    expect(w.find('[data-testid="mcp-connector-panel"]').exists()).toBe(false);
  });

  it('renders plain-language guide, switches ChatGPT/Claude, copies URL & prompts, and emits revoke', async () => {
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

    expect(w.get('[data-testid="ai-connection-status"]').text()).toContain('已連線 1 台');
    expect(w.get('[data-testid="mcp-endpoint-input"]').element.value).toBe('https://daan.lifenet.com.tw/mcp');
    expect(w.findAll('[data-testid="mcp-tool-item"]')).toHaveLength(7);
    expect(w.findAll('[data-testid="mcp-session-row"]')).toHaveLength(1);
    // Avoid technical jargon in director-facing setup steps.
    expect(w.get('[data-testid="ai-setup-steps"]').text()).not.toContain('OAuth');
    expect(w.get('[data-testid="mcp-tools-list"]').text()).not.toContain('director_briefing');

    // Switch between ChatGPT and Claude guides.
    expect(w.get('[data-testid="ai-open-settings-link"]').attributes('href')).toContain('chatgpt.com');
    await w.get('[data-testid="ai-client-claude"]').trigger('click');
    expect(w.get('[data-testid="ai-open-settings-link"]').attributes('href')).toContain('claude.ai');

    await w.get('[data-testid="mcp-copy-btn"]').trigger('click');
    expect(writeText).toHaveBeenCalledWith('https://daan.lifenet.com.tw/mcp');

    const chips = w.findAll('[data-testid="ai-prompt-chip"]');
    expect(chips).toHaveLength(7);
    expect(chips.map((c) => c.text()).join(' ')).toContain('查學生現況');
    expect(chips.map((c) => c.text()).join(' ')).toContain('請假與待補課');
    expect(chips.map((c) => c.text()).join(' ')).toContain('當月帳務對帳');
    await chips[0].trigger('click');
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('點名進度'));

    await w.get('[data-testid="mcp-revoke-btn"]').trigger('click');
    expect(w.emitted('revoke')).toEqual([[22]]);
  });

  it('filters quick prompt chips to only tools enabled for the current user role', () => {
    const w = mount(McpConnectorPanel, {
      props: {
        mcp: {
          eligible: true,
          endpoint: 'https://daan.lifenet.com.tw/mcp',
          tools: [
            { id: 'whoami', title: '身分與分校', description: '查分校。' },
            { id: 'my_reports', title: '我的回報進度', description: '查回報。' },
          ],
        },
        sessions: [],
      },
    });
    const text = w.findAll('[data-testid="ai-prompt-chip"]').map((c) => c.text()).join(' ');
    expect(text).toContain('看所有功能');
    expect(text).toContain('查回報進度');
    expect(text).not.toContain('當月帳務對帳');
    expect(text).not.toContain('查學生現況');
  });

  it('copies a zero-PII today briefing summary without requiring MCP setup', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    trackedFetch.mockResolvedValueOnce({
      ok: true,
      json: async () => ({
        api_kind: 'director_today', date: ymdInTaipei(), branch_id: 15, completeness: 'full',
        data: [
          { id: 1, student_class_id: 981, start_time: '09:00', end_time: '10:00', status: 'scheduled', ended_unmarked: true, student_name: '不應出現的學生姓名' },
          { id: 2, student_class_id: 982, start_time: '10:00', end_time: '11:00', status: 'leave_requested', ended_unmarked: false, student_name: '不應出現的學生乙' },
        ],
      }),
    });

    const w = mount(McpConnectorPanel, {
      props: { mcp: sampleMcp, sessions: [], token: 'tok', branchId: 15, branchName: '合成大安' },
    });

    await w.get('[data-testid="ai-copy-briefing-btn"]').trigger('click');
    await vi.waitFor(() => expect(writeText).toHaveBeenCalledTimes(1));

    const copiedText = writeText.mock.calls[0][0];
    expect(copiedText).toContain('今日課堂總數：2 堂');
    expect(copiedText).toContain('正式點名：1 堂');
    expect(copiedText).toContain('待點名：1 堂');
    expect(copiedText).toContain('已下課待補登：1 堂');
    expect(copiedText).toContain('請假申請中：1 堂');
    expect(copiedText).not.toContain('不應出現的學生姓名');
    expect(copiedText).not.toContain('不應出現的學生乙');
  });

  it('shows empty state when there are no active AI connections', () => {
    const w = mount(McpConnectorPanel, { props: { mcp: sampleMcp, sessions: [] } });
    expect(w.get('[data-testid="ai-connection-status"]').text()).toContain('尚未連線');
    expect(w.find('[data-testid="mcp-sessions-empty"]').exists()).toBe(true);
  });
});
