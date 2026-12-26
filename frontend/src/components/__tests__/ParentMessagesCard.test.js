import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ParentMessagesCard from '../ParentMessagesCard.vue';

const reply = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
const asked = { id: 7, sent_at: '2027-01-06T18:30:00+08:00', body: '還剩幾堂', students: ['測試甲生'], draft: '您好，\n還有 6 堂', reason: null, can_reply: true, bound: [21, 22] };
const refund = { id: 8, sent_at: '2027-01-06T18:31:00+08:00', body: '我要退費', students: ['測試甲生'], draft: null, reason: '這類事情請您親自回覆', can_reply: true, bound: [21, 22] };
const stranger = { id: 9, sent_at: '2027-01-06T18:32:00+08:00', body: '請問有試聽嗎', students: [], draft: null, reason: '這個 LINE 還沒有綁定學生', can_reply: false, bound: [] };
let list;
let posts;
let answer;
let view;

async function open(props = {}) {
  view = mount(ParentMessagesCard, { props: { branchId: 3, getToken: () => 'test-token', ...props } });
  await flushPromises();
}
const button = (text) => view.findAll('button').find((b) => b.text() === text);
async function press(text) {
  await button(text).trigger('click');
  await flushPromises();
}

describe('ParentMessagesCard (#6440)', () => {
  beforeEach(() => {
    list = () => reply({ enabled: true, total: 3, items: [asked, refund, stranger] });
    posts = [];
    answer = () => reply({ ok: true });
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
      expect(options.headers.Authorization).toBe('Bearer test-token');
      if (options.method !== 'POST') return list(url);
      posts.push([url, JSON.parse(options.body)]);
      return answer();
    }));
  });
  afterEach(() => {
    view?.unmount();
    vi.unstubAllGlobals();
  });

  it.each([
    ['off', () => reply({ enabled: false, total: 0, items: [] })],
    ['empty', () => reply({ enabled: true, total: 0, items: [] })],
    ['refused', () => reply({ message: 'Forbidden' }, 403)],
    ['offline', () => { throw new Error('offline'); }],
  ])('stays off the page when it is %s', async (_name, body) => {
    list = body;
    await open();
    expect(view.find('[data-testid="parent-messages"]').exists()).toBe(false);
  });

  it('shows the draft, and sends nothing until 送出 is pressed', async () => {
    await open();
    expect(view.get('textarea').element.value).toBe(asked.draft);
    expect(view.text()).toContain('這類事情請您親自回覆');
    expect(posts).toEqual([]);
    await press('送出');
    expect(posts).toEqual([['/api/v1/parent-messages/7/reply', { branch_id: 3, text: asked.draft, draft: asked.draft, bound: [21, 22] }]]);
    expect(view.get('[role="status"]').text()).toBe('已傳給家長。');
  });

  it('sends the changed words together with the draft they replaced', async () => {
    await open();
    await view.get('textarea').setValue('還有 6 堂喔');
    await press('送出');
    expect(posts[0][1]).toEqual({ branch_id: 3, text: '還有 6 堂喔', draft: asked.draft, bound: [21, 22] });
  });

  it('starts a refund question with an empty box and cannot send it empty', async () => {
    await open();
    await press('自己回覆');
    expect(view.get('textarea').element.value).toBe('');
    expect(button('送出').attributes('disabled')).toBeDefined();
    await view.get('textarea').setValue('主任明天打電話給您');
    await press('送出');
    expect(posts).toEqual([['/api/v1/parent-messages/8/reply', { branch_id: 3, text: '主任明天打電話給您', draft: null, bound: [21, 22] }]]);
  });

  it('offers no reply to someone who is not bound', async () => {
    list = () => reply({ enabled: true, total: 1, items: [stranger] });
    await open();
    expect(view.findAll('button').map((b) => b.text())).toEqual(['不用回']);
    await press('不用回');
    expect(posts).toEqual([['/api/v1/parent-messages/9/close', { branch_id: 3 }]]);
  });

  it('says what the server said and drops words typed over a number that changed', async () => {
    await open();
    await view.get('textarea').setValue('還有 6 堂喔');
    answer = () => reply({ message: '資料剛剛有變動，沒有傳送。' }, 409);
    list = () => reply({ enabled: true, total: 1, items: [{ ...asked, draft: '您好，\n還有 5 堂' }] });
    await press('送出');
    expect(view.get('[role="status"]').text()).toBe('資料剛剛有變動，沒有傳送。');
    expect(view.get('textarea').element.value).toBe('您好，\n還有 5 堂');
  });

  it('drops typed words when a child was unlinked since, even without a draft', async () => {
    list = () => reply({ enabled: true, total: 1, items: [refund] });
    await open();
    await press('自己回覆');
    await view.get('textarea').setValue('兩位的說明');
    answer = () => reply({ message: '資料剛剛有變動，沒有傳送。' }, 409);
    list = () => reply({ enabled: true, total: 1, items: [{ ...refund, bound: [21] }] });
    await press('送出');
    expect(view.get('textarea').element.value).toBe('');
  });

  it('keeps typed words when the page refreshes and the draft is the same', async () => {
    await open();
    await view.get('textarea').setValue('還有 6 堂喔');
    await view.setProps({ refreshing: true });
    await flushPromises();
    expect(view.get('textarea').element.value).toBe('還有 6 堂喔');
  });

  it('never claims a lost connection was sent', async () => {
    await open();
    answer = () => { throw new Error('offline'); };
    await press('送出');
    expect(view.get('[role="status"]').text()).toContain('不確定有沒有傳出去');
  });

  it('drops one campus\'s messages when another is chosen, even if the first answer is late', async () => {
    let late;
    list = (url) => (url.endsWith('=3') ? new Promise((done) => { late = () => done(reply({ enabled: true, total: 1, items: [asked] })); }) : reply({ enabled: true, total: 1, items: [stranger] }));
    await open();
    await view.setProps({ branchId: 4 });
    await flushPromises();
    late();
    await flushPromises();
    expect(view.text()).toContain('請問有試聽嗎');
    expect(view.text()).not.toContain('還剩幾堂');
  });
});
