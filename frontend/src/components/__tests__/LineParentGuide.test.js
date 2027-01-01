import { afterEach, expect, it, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import LineIntegration from '../../pages/LineIntegration.vue';

const net = vi.hoisted(() => vi.fn());
vi.mock('../../lib/loadingBar', () => ({ trackedFetch: net }));
vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: null } }) } } }));
const reply = (body, ok = true) => ({ ok, json: async () => body });
const form = (id) => reply({ campus_name: '分校' + id, line_id: '@test' });
const writeText = vi.fn();
let page;
let guide;

async function open(readForm, configured = true) {
  vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } });
  net.mockImplementation(async (path, options) => {
    const url = new URL(path, 'https://example.test');
    const campus_id = Number(url.searchParams.get('branch_id'));
    if (url.pathname === '/api/v1/line/status') {
      return reply({ campus_id, campus_name: '分校' + campus_id, channel_configured: configured });
    }
    if (url.pathname === '/api/v1/parent/binding-form') return readForm(Number(url.searchParams.get('campus_id')), options);
    return reply({ campus_id, settings: {} });
  });
  page = mount(LineIntegration, { props: { branchId: 3 }, global: { stubs: { TelegramBindingReview: true } } });
  await flushPromises();
  guide = page.get('[data-guide="line-parent-guide"]');
}

async function texts() {
  writeText.mockClear();
  for (const button of guide.findAll('button')) await button.trigger('click');
  expect(writeText).toHaveBeenCalledTimes(2);
  return [guide.text(), ...writeText.mock.calls.map(([value]) => value)];
}

afterEach(() => {
  page?.unmount();
  net.mockReset();
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

it.each([
  ['closed or absent', () => reply({}, false)],
  ['offline', () => { throw new Error('offline'); }],
  ['incomplete', () => reply({ campus_name: '分校3' })],
  ['different campus', () => form(9)],
])('uses the QR and registered phone instructions when the form is %s', async (_, readForm) => {
  await open(readForm);
  const all = await texts();
  for (const text of all) {
    expect(text).toContain('專屬 QR Code');
    expect(text).toContain('已登記');
    expect(text).toContain('綁定 學生姓名 家長手機');
    expect(text).toContain('例：綁定 王小明 0912345678');
    expect(text).toContain('私訊分校');
    expect(text).toContain('查看學習狀況');
    expect(text).not.toMatch(/任意訊息|任何訊息|綁定孩子|送出申請/);
  }
  expect(all[1]).toContain('綁定 學生姓名 家長手機\n例：綁定 王小明 0912345678');
  expect(all[2]).toContain('各空一格');
});

it('explains the actual submission step and campus review on screen and in both clipboard versions', async () => {
  const read = vi.fn(form);
  await open(read);
  expect(read).toHaveBeenCalledTimes(1);
  expect(read).toHaveBeenCalledWith(3, expect.objectContaining({ credentials: 'omit' }));
  expect(new Headers(read.mock.calls[0][1].headers).has('Authorization')).toBe(false);
  const all = await texts();
  for (const text of all) {
    expect(text).toMatch(/綁定孩子.*姓名.*關係.*手機.*複製申請.*LINE.*貼上.*傳送.*分校.*確認.*綁定成功.*查看學習狀況/s);
    expect(text).not.toMatch(/任意訊息|任何訊息|@test/);
  }
  expect(all[1]).not.toContain('0912345678');
  expect(all[2]).toContain('專屬 QR Code');
  expect(all[2]).toContain('綁定 學生姓名 家長手機');
  expect(net.mock.calls.every(([, options]) => !options.method || options.method === 'GET')).toBe(true);
});

it('drops the previous campus result when the director switches during a request', async () => {
  let finish;
  await open(id => id === 3 ? new Promise(resolve => { finish = resolve; }) : reply({}, false));
  expect(guide.findAll('button').every(b => b.element.disabled)).toBe(true);
  await page.setProps({ branchId: 9 });
  await flushPromises();
  finish(form(3));
  await flushPromises();
  for (const text of await texts()) expect(text).not.toContain('綁定孩子');
});

it('clears a confirmed option at refresh and does not keep the guide locked on timeout', async () => {
  vi.useFakeTimers();
  const read = vi.fn().mockResolvedValueOnce(form(3)).mockImplementationOnce(() => new Promise(() => {}));
  await open(read);
  expect(guide.text()).toContain('綁定孩子');
  await page.get('[data-guide="line-header"] button').trigger('click');
  await flushPromises();
  expect(guide.text()).not.toContain('綁定孩子');
  await vi.advanceTimersByTimeAsync(6000);
  expect(read.mock.calls[1][1].signal.aborted).toBe(true);
  for (const text of await texts()) expect(text).not.toContain('綁定孩子');
});

it('copies only the selected campus guide after changing from an open campus to a closed one and back', async () => {
  const read = vi.fn(id => id === 3 ? form(3) : reply({}, false));
  await open(read);
  expect(guide.text()).toContain('綁定孩子');
  await page.setProps({ branchId: 9 });
  await flushPromises();
  for (const text of await texts()) expect(text).not.toContain('綁定孩子');
  await page.setProps({ branchId: 3 });
  await flushPromises();
  for (const text of await texts()) expect(text).toContain('綁定孩子');
  expect(read.mock.calls.map(([id]) => id)).toEqual([3, 9, 3]);
});

it('does not look for a form without a configured channel', async () => {
  const read = vi.fn(form);
  await open(read, false);
  expect(read).not.toHaveBeenCalled();
  for (const text of await texts()) expect(text).not.toContain('綁定孩子');
});
