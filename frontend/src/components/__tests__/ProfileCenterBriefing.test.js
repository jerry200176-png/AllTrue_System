import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ProfileCenterPage from '../../pages/ProfileCenterPage.vue';
import McpConnectorPanel from '../McpConnectorPanel.vue';
import { getMe } from '../../lib/profileService';

vi.mock('../../lib/profileService', async importOriginal => ({
  ...await importOriginal(),
  getMe: vi.fn(),
}));

const mcp = { eligible: true, endpoint: 'https://school.example/mcp', tools: [{ id: 'director_day', title: '今日點名' }] };
const scope = { branchId: 15, branchName: '合成大安' };
const button = '[data-testid="ai-copy-briefing-btn"]';
const manual = '[data-testid="ai-briefing-manual"]';
const message = '[data-testid="ai-briefing-error"]';
const day = { api_kind: 'director_today', date: '2026-12-15', branch_id: 15, completeness: 'full', data: [] };
const lesson = { id: 9819, student_class_id: 8421, status: 'completed', start_time: '09:00', end_time: '11:00', ended_unmarked: false };
const response = (payload = day) => ({ ok: true, json: async () => payload });
const read = vi.fn();
const writeText = vi.fn();
const savedClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
function clipboard(value) {
  Object.defineProperty(navigator, 'clipboard', { value, configurable: true });
}

let view;
function panel(props = {}) {
  view = mount(McpConnectorPanel, { props: { mcp, token: 'fixture', ...scope, ...props } });
}

describe('今日分校重點', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-15T15:59:59Z'));
    vi.stubGlobal('fetch', read.mockResolvedValue(response()));
    clipboard({ writeText: writeText.mockResolvedValue(undefined) });
  });

  afterEach(() => {
    view?.unmount();
    view = null;
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.resetAllMocks();
    if (savedClipboard) Object.defineProperty(navigator, 'clipboard', savedClipboard);
    else delete navigator.clipboard;
  });

  it('uses the selected ready campus, never the first entry in /me', async () => {
    getMe.mockResolvedValue({ role: 'director', campuses: [9, 15], notification_preferences: {}, security_summary: { mcp } });
    view = mount(ProfileCenterPage, { props: { token: 'fixture', initialTab: 'ai' } });
    await flushPromises();
    expect(view.find(button).exists()).toBe(false);
    await view.setProps(scope);
    expect(view.get('#profile-panel-ai').text()).toContain(scope.branchName);
    expect(read).not.toHaveBeenCalled();
    await view.get(button).trigger('click');
    await flushPromises();
    expect(read).toHaveBeenCalledExactlyOnceWith('/api/v1/director/today-sessions?branch_id=15', expect.any(Object));
    expect(writeText).toHaveBeenCalledWith(expect.stringContaining('正式點名：0 堂'));
    expect(writeText.mock.calls[0][0]).not.toContain(scope.branchName);
    await view.setProps({ branchId: null });
    expect(view.find(button).exists()).toBe(false);
  });

  it.each([
    { mcp: { ...mcp, tools: [{ id: 'my_reports' }] } },
    { mcp: { ...mcp, tools: [] } },
    { branchId: -1 },
    { branchName: '' },
  ])('requires an identified campus and a director tool %j', props => {
    panel(props);
    expect(view.find(button).exists()).toBe(false);
    expect(read).not.toHaveBeenCalled();
  });

  it.each([
    { completeness: 'partial' }, { data: null }, { branch_id: 9 }, { date: '2026-12-14' },
    { data: [lesson, lesson] }, { data: [{ ...lesson, status: 'unknown' }] },
    { data: [{ ...lesson, ended_unmarked: undefined }] },
    { data: [{ ...lesson, status: 'scheduled', ended_unmarked: undefined }] },
  ])('never copies unverified counts %j', async patch => {
    panel();
    read.mockResolvedValueOnce(response({ ...day, ...patch }));
    await view.get(button).trigger('click');
    await flushPromises();
    expect(writeText).not.toHaveBeenCalled();
    expect(view.get(message).text()).toContain('再試');
    expect(view.find(manual).exists()).toBe(false);
    expect(view.get(button).attributes('disabled')).toBeUndefined();
  });

  it.each(['campus', 'login', 'leave', 'midnight', 'copyPrompt'])('drops a late read after %s', async mode => {
    panel();
    let release;
    read.mockResolvedValueOnce({ ok: true, json: () => new Promise(resolve => { release = resolve; }) });
    await view.get(button).trigger('click');
    await flushPromises();
    expect(view.get(button).attributes('disabled')).toBeDefined();
    if (mode === 'campus') {
      await view.setProps({ branchId: 9 });
      await view.setProps(scope);
    } else if (mode === 'login') {
      await view.setProps({ token: 'replacement' });
    } else if (mode === 'leave') {
      view.unmount();
      view = null;
    } else if (mode === 'copyPrompt') {
      await view.get('[data-testid="ai-prompt-chip"]').trigger('click');
      await flushPromises();
      expect(writeText).toHaveBeenCalledTimes(1);
      writeText.mockClear();
    } else {
      vi.setSystemTime(new Date('2026-12-15T16:00:01Z'));
    }
    release(day);
    await flushPromises();
    expect(writeText).not.toHaveBeenCalled();
    if (view) {
      expect(view.get(button).text()).not.toContain('已複製');
      expect(view.find(manual).exists()).toBe(false);
      expect(view.find(message).exists()).toBe(mode === 'midnight');
      expect(view.get(button).attributes('disabled')).toBeUndefined();
    }
  });

  it.each(['absent', 'denied'])('offers the same totals for manual copy when clipboard is %s', async mode => {
    panel();
    if (mode === 'absent') clipboard(undefined);
    else writeText.mockRejectedValueOnce(new Error('denied'));
    read.mockResolvedValueOnce(response({ ...day, data: [{ ...lesson, student_name: '合成名字', notes: '合成備註' }] }));
    await view.get(button).trigger('click');
    await flushPromises();
    const summary = view.get(manual).element.value;
    expect(view.get(button).text()).not.toContain('已複製');
    expect(summary).toContain('正式點名：1 堂');
    expect(summary).not.toMatch(/合成|9819|8421/);
    if (mode === 'denied') expect(writeText).toHaveBeenCalledWith(summary);
    await view.setProps({ branchId: 9 });
    expect(view.find(manual).exists()).toBe(false);
  });

  it('keeps the last request independent of the previous reply and clipboard completion', async () => {
    panel();
    let first, second;
    writeText.mockImplementationOnce(() => new Promise(done => { first = done; }));
    await view.get(button).trigger('click');
    await flushPromises();
    expect(view.get(button).text()).not.toContain('已複製');
    await view.setProps({ branchId: 9, branchName: '合成新店' });
    read.mockImplementationOnce(() => new Promise(done => { second = done; }));
    await view.get(button).trigger('click');
    first();
    await flushPromises();
    expect(view.get(button).attributes('disabled')).toBeDefined();
    expect(view.get(button).text()).not.toContain('已複製');
    second(response({ ...day, branch_id: 9, data: [lesson] }));
    await flushPromises();
    expect(writeText).toHaveBeenCalledTimes(2);
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining('正式點名：1 堂'));
    expect(view.get(button).text()).toContain('已複製');
  });

  it('returns to a retryable state if the source stops responding', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
    vi.setSystemTime(new Date('2026-12-15T15:00:00Z'));
    panel();
    let release;
    read.mockImplementationOnce(() => new Promise(done => { release = done; }));
    await view.get(button).trigger('click');
    await vi.advanceTimersByTimeAsync(30000);
    expect(view.get(button).attributes('disabled')).toBeUndefined();
    expect(view.get(message).text()).toContain('再試');
    expect(read.mock.calls[0][1].signal.aborted).toBe(true);
    release(response());
    await flushPromises();
    expect(writeText).not.toHaveBeenCalled();
    await view.get(button).trigger('click');
    await flushPromises();
    expect(writeText).toHaveBeenCalledTimes(1);
    expect(view.find(message).exists()).toBe(false);
  });

  it('lists only usable questions when the tool catalog is empty', async () => {
    panel({ mcp: { ...mcp, tools: [] } });
    const chips = view.findAll('[data-testid="ai-prompt-chip"]');
    expect(chips).toHaveLength(1);
    expect(chips[0].text()).toContain('看所有功能');
    expect(view.text()).not.toContain('老師排課空檔');
  });
});
