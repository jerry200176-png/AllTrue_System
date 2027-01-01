import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import BindingRequestsReview from '../BindingRequestsReview.vue';
import ParentBindPage from '../../pages/ParentBindPage.vue';
import { buildDirectorDashboardTasks } from '../../lib/directorDashboardTasks.js';

const reply = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const row = (id, check, over = {}) => ({
  id, claimed_name: `學生${id}`, relationship: 'mother', phone: '0911000111', check, ready: ['phone_match', 'phone_new'].includes(check),
  candidates: [{ id: id + 100, name: `學生${id}`, school: '大直國小', grade_id: 7 }], ...over,
});
const button = (text) => [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === text);
const posted = () => fetch.mock.calls.filter(([, o]) => o?.method === 'POST').map(([, o]) => JSON.parse(o.body));
let wrapper;
afterEach(() => { wrapper?.unmount(); vi.unstubAllGlobals(); document.body.innerHTML = ''; });

describe('主任審核家長的綁定申請 (#1442)', () => {
  async function open(rows, results = []) {
    vi.stubGlobal('fetch', vi.fn(async (url, o) => {
      if (String(url).endsWith('/binding-requests/students')) return reply({ data: [{ id: 900, name: '正確名字', school: '大直國小', grade_id: 7 }] });
      return reply(o?.method === 'POST' ? { results } : { enabled: true, data: rows });
    }));
    wrapper = mount(BindingRequestsReview, { props: { campusId: 3 }, attachTo: document.body });
    await flushPromises();
  }

  it('batch-approves only the clear ones, after showing who they are', async () => {
    await open([row(1, 'phone_match'), row(2, 'phone_match'), row(3, 'phone_differs'), row(6, 'phone_new')], [
      { id: 1, result: 'approved', notified: true }, { id: 2, result: 'changed', notified: false }]);
    expect(document.querySelectorAll('[role=checkbox]')).toHaveLength(3);
    button('選取手機相符的 2 筆').click();
    await flushPromises();
    button('核准 2 筆').click();
    await flushPromises();
    expect(posted()).toEqual([]);
    const dialog = document.querySelector('[role=alertdialog]').textContent;
    expect(dialog).toContain('學生1');
    expect(dialog).toContain('0911-000-111');
    expect(dialog).toContain('手機相符');
    button('核准').click();
    await flushPromises();
    expect(posted()).toEqual([{ campus_id: 3, action: 'approve', confirmed: false, items: [{ id: 1, student_id: 101, check: 'phone_match' }, { id: 2, student_id: 102, check: 'phone_match' }] }]);
    expect(wrapper.text()).toContain('已核准 1 筆。1 筆沒有處理');
    expect(wrapper.emitted('approved')).toHaveLength(1);
  });

  it('never sends more than the 50 the server takes at once', async () => {
    await open(Array.from({ length: 51 }, (_, i) => row(i + 1, 'phone_match')));
    const boxes = () => [...document.querySelectorAll('[role=checkbox]')];
    const press = async (el) => { el.click(); await flushPromises(); };
    await press(button('選取手機相符的 50 筆'));
    expect(boxes()[50].disabled).toBe(true);
    await press(boxes()[50]);
    expect(wrapper.text()).toContain('已選 50 筆，一次最多 50 筆');
    await press(boxes()[0]);
    await press(boxes()[50]);
    await press(button('核准 50 筆'));
    await press(button('核准'));
    expect(posted()[0].items.map((i) => i.id)).toEqual(Array.from({ length: 50 }, (_, i) => i + 2));
  });

  it('needs a chosen student before a doubtful one can be approved', async () => {
    await open([row(4, 'not_found', { candidates: [] })], [{ id: 4, result: 'approved', notified: false }]);
    button('審核').click();
    await flushPromises();
    expect(button('核准').disabled).toBe(true);
    const search = document.querySelector('input[type=search]');
    search.value = '正確';
    search.dispatchEvent(new Event('input'));
    button('搜尋').click();
    await flushPromises();
    button('核准').click();
    await flushPromises();
    expect(posted()).toEqual([{ campus_id: 3, name: '正確' },
      { campus_id: 3, action: 'approve', confirmed: true, items: [{ id: 4, student_id: 900, check: 'not_found' }] }]);
    // The child's name travels in the body only: addresses end up in access logs.
    for (const [url] of fetch.mock.calls) expect(decodeURIComponent(String(url))).not.toMatch(/正確|name/);
    expect(wrapper.text()).toContain('通知未確認，請聯絡：學生4的媽媽。');
  });

  const ASK_AGAIN = [['removed_before', '分校曾解除過這個 LINE'], ['confirm_person', '請先核對身分']];
  it.each(ASK_AGAIN)('makes the reviewer choose the student again for %s', async (kind, label) => {
    await open([row(5, kind)]);
    expect(document.querySelectorAll('[role=checkbox]')).toHaveLength(0);
    button('審核').click();
    await flushPromises();
    expect(document.querySelector('[role=alertdialog]').textContent).toContain(label);
    expect(button('核准').disabled).toBe(true);
  });

  it.each(ASK_AGAIN)('stays open and warns when the student picked by hand turns out to be %s', async (kind, label) => {
    await open([row(4, 'same_name')], [{ id: 4, result: kind, notified: false }]);
    button('審核').click();
    await flushPromises();
    button('核准').click();
    await flushPromises();
    expect(document.querySelector('[role=alertdialog]').textContent).toContain(label);
    button('核准').click();
    await flushPromises();
    expect(posted().map((p) => p.items[0].check)).toEqual(['same_name', kind]);
  });

  it('takes a decided request and its phone off the screen before the list is read again, and keeps the rest', async () => {
    let reads = 0;
    const rows = [row(1, 'phone_match', { phone: '0911000001' }), row(2, 'phone_match', { phone: '0911000002' }), row(3, 'phone_differs', { phone: '0911000003' })];
    let results = [{ id: 1, result: 'approved', notified: true }, { id: 2, result: 'changed', notified: false }];
    vi.stubGlobal('fetch', vi.fn(async (url, o) => {
      if (o?.method === 'POST') return reply({ results });
      return reads++ ? new Promise(() => {}) : reply({ enabled: true, data: rows });
    }));
    wrapper = mount(BindingRequestsReview, { props: { campusId: 3 }, attachTo: document.body });
    await flushPromises();
    const press = async (text) => { button(text).click(); await flushPromises(); };
    await press('選取手機相符的 2 筆');
    await press('核准 2 筆');
    await press('核准');
    expect(document.body.textContent).not.toContain('0911-000-001');
    expect(document.body.textContent).toContain('0911-000-002');
    expect(button('核准 1 筆')).toBeTruthy();

    results = [{ id: 3, result: 'rejected', notified: true }];
    [...document.querySelectorAll('button')].filter((b) => b.textContent.trim() === '審核').at(-1).click();
    await flushPromises();
    await press('不核准');
    expect(document.body.textContent).not.toContain('0911-000-003');
    expect(document.body.textContent).toContain('0911-000-002');
  });

  it.each([[1, '學生1的媽媽', '學生2'], [2, '學生2的爸爸', '學生1']])('names whom to contact when LINE did not confirm request %i, without the phone, until the campus changes', async (id, who, other) => {
    await open([row(1, 'phone_match'), row(2, 'phone_match', { relationship: 'father' })],
      [1, 2].map((n) => ({ id: n, result: 'approved', notified: n !== id })));
    for (const text of ['選取手機相符的 2 筆', '核准 2 筆', '核准']) { button(text).click(); await flushPromises(); }
    const notice = wrapper.text().match(/通知未確認[^。]*。/)[0];
    expect(notice).toBe(`通知未確認，請聯絡：${who}。`);
    expect(notice).not.toContain(other);
    await wrapper.setProps({ campusId: 9 });
    await flushPromises();
    expect(wrapper.text()).not.toContain('通知未確認');
  });

  it('shows nothing when no one is waiting, and a campus switch drops the old list', async () => {
    await open([]);
    expect(wrapper.find('[data-testid=binding-requests]').exists()).toBe(false);
    let release;
    fetch.mockImplementationOnce(() => new Promise((ok) => { release = () => ok(reply({ data: [row(8, 'phone_match')] })); }));
    await wrapper.setProps({ campusId: 9 });
    await wrapper.setProps({ campusId: 15 });
    release();
    await flushPromises();
    expect(wrapper.text()).not.toContain('學生8');
  });

  it('puts waiting requests on the director to-do list', () => {
    expect(buildDirectorDashboardTasks({ bindingRequestCount: 2 }).find((t) => t.id === 'binding-requests')).toMatchObject({ count: 2, target: { page: 'binding-management' } });
    expect(buildDirectorDashboardTasks({}).some((t) => t.id === 'binding-requests')).toBe(false);
  });
});

describe('家長填綁定申請 (#1442)', () => {
  async function open(answer, hash = '#/bind?campus=3') {
    window.history.replaceState(null, '', `/${hash}`);
    vi.stubGlobal('fetch', vi.fn(async () => answer));
    wrapper = mount(ParentBindPage, { attachTo: document.body });
    await flushPromises();
  }
  const send = () => wrapper.find('[data-testid=bind-send]');

  async function fill() {
    await open(reply({ campus_name: '大直分校', line_id: '@abc123' }));
    await send().trigger('click');
    expect(wrapper.text()).toContain('請填孩子的姓名');
    await wrapper.find('#bind-name').setValue(' 王小明 ');
    await wrapper.find('input[value=媽媽]').setValue();
    await wrapper.find('#bind-phone').setValue('0911-000');
    await send().trigger('click');
    expect(wrapper.text()).toContain('09 開頭的 10 個數字');
    await wrapper.find('#bind-phone').setValue('0911-000-111');
  }
  const go = async (writeText) => {
    vi.stubGlobal('navigator', { clipboard: { writeText } });
    vi.stubGlobal('open', vi.fn());
    await fill();
    expect(writeText).not.toHaveBeenCalled();
    await send().trigger('click');
    await flushPromises();
  };
  const urls = () => [window.location.href, ...[...document.querySelectorAll('[href],[src]')].map((e) => e.href || e.src),
    ...fetch.mock.calls.map(([u]) => u), ...window.open.mock.calls.map(([u]) => u)].map(decodeURIComponent).join(' ');

  it('copies the message on the press, opens the campus chat, and puts nothing typed into any address', async () => {
    const writeText = vi.fn(async () => {});
    await go(writeText);
    expect(writeText.mock.calls).toEqual([['綁定申請 王小明 媽媽 0911000111']]);
    expect(window.open.mock.calls).toEqual([['https://line.me/R/oaMessage/%40abc123', '_self']]);
    expect(wrapper.text()).toContain('到「大直分校」的 LINE 貼上，按「傳送」');
    expect(urls()).not.toMatch(/王小明|媽媽|0911/);
    await wrapper.find('#bind-phone').setValue('0911-000-222');
    expect(wrapper.find('[data-testid=bind-message]').exists()).toBe(false);
  });

  it('does not open LINE when the form changed while the phone was still copying', async () => {
    let finish;
    const writeText = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
    await go(writeText);
    await wrapper.find('#bind-name').setValue('王小華');
    finish();
    await flushPromises();
    expect(window.open).not.toHaveBeenCalled();
    expect(wrapper.find('[data-testid=bind-message]').exists()).toBe(false);
    expect(wrapper.find('[role=alert]').text()).toContain('請再按一次');

    writeText.mockResolvedValue();
    await send().trigger('click');
    await flushPromises();
    expect(writeText).toHaveBeenLastCalledWith('綁定申請 王小華 媽媽 0911000111');
    expect(window.open).toHaveBeenCalledTimes(1);
  });

  it('lets the parent copy by hand when the phone refuses, without leaving the page', async () => {
    await go(vi.fn(async () => { throw new Error('denied'); }));
    expect(window.open).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain('請自己複製下面這段文字');
    expect(wrapper.find('[data-testid=bind-message]').element.value).toBe('綁定申請 王小明 媽媽 0911000111');
    expect(wrapper.find('[data-testid=bind-open]').attributes('href')).toBe('https://line.me/R/oaMessage/%40abc123');
    expect(urls()).not.toMatch(/王小明|媽媽|0911/);
  });

  it('says so when the campus is not open or cannot be reached', async () => {
    await open(reply({}, 404));
    expect(wrapper.text()).toContain('這間分校還沒開放');
    wrapper.unmount();
    await open(reply({}, 503));
    expect(wrapper.text()).toContain('再試一次');
    wrapper.unmount();
    await open(reply({}), '#/bind');
    expect(wrapper.text()).toContain('這間分校還沒開放');
  });
});
