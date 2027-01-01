import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import BranchManagementPage from '../../pages/BranchManagementPage.vue';

const net = vi.fn();
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: (...args) => net(...args) }));
const response = (body, ok = true) => ({ ok, json: async () => body });
const campus = { id: 7, name: '測試分校', code: 'demo', active: true, has_swipe_token: true };
let page;
const get = (name) => page.get('[data-testid="reader-' + name + '"]');
const click = (name) => get(name).trigger('click');
const open = async (status = vi.fn()) => {
  net.mockImplementation(async (url, opts) => {
    if (url.endsWith('/reader-status')) return status();
    if (opts.method === 'PUT') return response(campus);
    return response(url.endsWith('/campuses') ? [campus] : { pairs: [] });
  });
  page = mount(BranchManagementPage, { props: { token: 'test-admin' } });
  await flushPromises();
  await page.get('.branch-table__actions button').trigger('click');
};
afterEach(() => {
  page?.unmount();
  net.mockReset();
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

// #6941
it('generates locally, copies only on request and requires confirmation for the exact draft', async () => {
  const writeText = vi.fn().mockResolvedValue(undefined);
  vi.stubGlobal('navigator', { clipboard: { writeText } });
  await open();
  net.mockClear();
  await click('generate');
  const value = get('code').element.value;
  expect(value).toMatch(/^[a-f0-9]{64}$/);
  expect(get('code').attributes('type')).toBe('password');
  expect(writeText).not.toHaveBeenCalled();
  await click('copy');
  expect(writeText).toHaveBeenCalledWith(value);
  await page.get('form').trigger('submit');
  expect(net).not.toHaveBeenCalled();
  await get('ack').setValue(true);
  await get('code').setValue('different');
  expect(get('ack').element.checked).toBe(false);
  await get('code').setValue(value);
  await get('ack').setValue(true);
  await page.get('form').trigger('submit');
  await flushPromises();
  expect(net.mock.calls[0][0]).toBe('/api/v1/admin/campuses/7');
  expect(JSON.parse(net.mock.calls[0][1].body).Token).toBe(value);
  expect(page.find('form').exists()).toBe(false);
});
it('discards an unsaved code on close and never sends a swipe', async () => {
  await open();
  net.mockClear();
  await click('generate');
  await page.get('.modal-backdrop').trigger('keydown', { key: 'Escape' });
  await page.get('.branch-table__actions button').trigger('click');
  expect(get('code').element.value).toBe('');
  expect(net).not.toHaveBeenCalled();
});
it('requires a different, non-empty heartbeat from this campus after the test starts', async () => {
  vi.useFakeTimers();
  const status = vi.fn();
  for (const heartbeat of ['old', 'old', null, 'new']) status.mockResolvedValueOnce(response({ campus_id: 7, heartbeat }));
  await open(status);
  await click('check');
  await vi.advanceTimersByTimeAsync(10000);
  expect(get('result').text()).not.toContain('連線成功');
  await vi.advanceTimersByTimeAsync(5000);
  expect(get('result').text()).toContain('連線成功');
  expect(status).toHaveBeenCalledTimes(4);
  expect(net.mock.calls.filter(([url]) => url.endsWith('reader-status')).every(([url, opts]) =>
    url === '/api/v1/admin/campuses/7/reader-status' && !opts.body)).toBe(true);
});
it('ends on timeout and ignores a response for a different campus', async () => {
  vi.useFakeTimers();
  const status = vi.fn().mockResolvedValue(response({ campus_id: 7, heartbeat: null }));
  await open(status);
  await click('check');
  await vi.advanceTimersByTimeAsync(46000);
  expect(get('result').text()).toContain('未收到');
  status.mockResolvedValue(response({ campus_id: 9, heartbeat: 'other' }));
  await click('check');
  await flushPromises();
  expect(get('result').text()).toContain('無法');
});

it('preserves a draft after a rejected save and does not silently fall back to a weak generator', async () => {
  await open();
  await click('generate');
  const draft = get('code').element.value;
  vi.stubGlobal('crypto', {});
  await click('generate');
  expect(page.text()).toContain('無法安全產生');
  expect(get('code').element.value === draft).toBe(true);
  await get('ack').setValue(true);
  net.mockResolvedValueOnce(response({ message: '未儲存' }, false));
  await page.get('form').trigger('submit');
  await flushPromises();
  expect(get('code').element.value === draft).toBe(true);
  expect(page.text()).toContain('未儲存');
  await page.get('form').trigger('submit');
  await flushPromises();
  expect(page.find('form').exists()).toBe(false);
});

it('stops polling on close, even if a late response is delivered after reopening', async () => {
  vi.useFakeTimers();
  let resolve;
  const status = vi.fn().mockResolvedValueOnce(response({ campus_id: 7, heartbeat: null }))
    .mockImplementationOnce(() => new Promise(done => { resolve = done; }));
  await open(status);
  await click('check');
  await vi.advanceTimersByTimeAsync(5000);
  await page.get('.modal-backdrop').trigger('keydown', { key: 'Escape' });
  await page.get('.branch-table__actions button').trigger('click');
  resolve(response({ campus_id: 7, heartbeat: 'late' }));
  await vi.advanceTimersByTimeAsync(50000);
  expect(status).toHaveBeenCalledTimes(2);
  expect(page.text()).not.toContain('連線成功');
});

it('shows connection feedback and a masked draft in the same dialog without sending a write', async () => {
  vi.useFakeTimers();
  const status = vi.fn()
    .mockResolvedValueOnce(response({ campus_id: 7, heartbeat: 'before' }))
    .mockResolvedValueOnce(response({ campus_id: 7, heartbeat: 'after' }));
  await open(status);
  net.mockClear();
  expect(get('code').element.value).toBe('');
  await click('check');
  expect(get('result').text()).toContain('等待');
  await vi.advanceTimersByTimeAsync(5000);
  expect(get('result').text()).toContain('至少一台');
  await click('generate');
  expect(get('code').attributes('type')).toBe('password');
  expect(get('code').element.value.length).toBe(64);
  expect(page.find('[data-testid="reader-check"]').exists()).toBe(false);
  expect(page.get('[role="dialog"]').text()).toContain('舊碼會立即失效');
  await page.get('form').trigger('submit');
  expect(page.get('[role="dialog"]').text()).toContain('請先另存');
  await page.get('.modal-backdrop').trigger('keydown', { key: 'Escape' });
  expect(page.find('[role="dialog"]').exists()).toBe(false);
  expect(net.mock.calls.every(([, opts]) => (opts.method ?? 'GET') === 'GET')).toBe(true);
});

it('cancels an active check when the branch code changes and allows an explicit retry', async () => {
  vi.useFakeTimers();
  const status = vi.fn().mockResolvedValue(response({ campus_id: 7, heartbeat: 'before' }));
  await open(status);
  await click('check');
  const signal = net.mock.calls.at(-1)[1].signal;
  const branch = page.get('input[placeholder*="banqiao"]');
  await branch.setValue('other');
  expect(signal.aborted).toBe(true);
  expect(page.find('[data-testid="reader-check"]').exists()).toBe(false);
  await vi.advanceTimersByTimeAsync(45000);
  expect(status).toHaveBeenCalledTimes(1);
  await branch.setValue('demo');
  await click('check');
  await click('check');
  expect(status).toHaveBeenCalledTimes(2);
  expect(page.find('[data-testid="reader-result"]').exists()).toBe(false);
});
