import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { invalidateRequestScope } from '../../../lib/requestScope';
import FeeLedgerPanel from '../FeeLedgerPanel.vue';

const mockFetch = vi.fn();
const mockToken = vi.fn();
vi.mock('../../../lib/authedFetch', () => ({
  getAccessToken: () => mockToken(),
  authedFetch: (...a) => mockFetch(...a),
}));
const toast = { success: vi.fn(), error: vi.fn() };
vi.mock('../../../composables/useToast', () => ({ useToast: () => toast }));

const ledger = {
  charges: [
    { id: 7, student_name: '王小明', category: 'books', category_label: '書籍費', title: '講義', amount: 350, charged_on: '2026-10-28', status: 'unpaid' },
    { id: 8, student_name: '李小華', category: 'books', category_label: '書籍費', title: '講義', amount: 350, charged_on: '2026-10-28', status: 'paid', paid_on: '2026-10-28', paid_method: 'cash' },
  ],
  payouts: [{ id: 3, category_label: '書籍費', title: '書商', amount: 600, paid_on: '2026-10-27', status: 'active' }],
  summary: {
    rows: [{ category: 'books', label: '書籍費', charged: 700, collected: 350, outstanding: 350, paid_out: 600, balance: -250 }],
    total: { charged: 700, collected: 350, outstanding: 350, paid_out: 600, balance: -250 },
  },
  categories: { books: '書籍費', materials: '教材費', sundry: '雜費', other: '其他' },
  methods: { cash: '現金', transfer: '匯款' },
};
const students = [{ id: 1, name: '王小明' }, { id: 2, name: '李小華' }, { id: 3, name: '王大同' }];
const res = (body, ok = true, status = 200) => ({ ok, status, json: async () => body });
let wrapper;
const mountIt = (props = { branchId: 5, students }) => mount(FeeLedgerPanel, { props, attachTo: document.body });
// The dialog renders in a portal: look it up in the document. Buttons are found by their exact visible text.
const btn = (t) => [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === t);
const dlg = () => document.querySelector('[role="dialog"]');
const dlgBtn = (t) => [...(dlg()?.querySelectorAll('button') || [])].find((b) => b.textContent.trim() === t);
const field = async (el, v) => { el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); await flushPromises(); };
const click = async (el) => { el.click(); await flushPromises(); };
const pickBoxes = () => [...dlg().querySelectorAll('[data-testid="fee-student-list"] [data-slot="checkbox"]')];
const pickAll = () => dlg().querySelector('[data-testid="fee-pick-all"]');
const posts = () => mockFetch.mock.calls.filter(([, init]) => init?.method === 'POST').map(([u, init]) => [u, JSON.parse(init.body)]);
const text = () => document.body.textContent;

let previousSession;
beforeEach(() => {
  previousSession = localStorage.getItem('alltrue_session');
  mockToken.mockReset().mockResolvedValue('tok');
  mockFetch.mockReset();
  toast.success.mockReset();
  toast.error.mockReset();
  mockFetch.mockImplementation(async (url, init) => (init?.method === 'POST' ? res({ charges: [{}, {}] }, true, 201) : res(ledger)));
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = '';
  if (previousSession == null) localStorage.removeItem('alltrue_session');
  else localStorage.setItem('alltrue_session', previousSession);
});


it('asks for a campus first and loads nothing without one', async () => {
  wrapper = mountIt({ branchId: null, students });
  await flushPromises();
  expect(wrapper.text()).toContain('請先選擇分校');
  expect(mockFetch).not.toHaveBeenCalled();
});

it('shows the month summary, charges and payouts kept apart from tuition', async () => {
  wrapper = mountIt();
  await flushPromises();
  expect(mockFetch.mock.calls[0][0]).toMatch(/^\/api\/v1\/fee-ledger\?campus_id=5&month=\d{4}-\d{2}$/);
  const t = text();
  expect(t).toContain('NT$ -250');
  expect(t).toContain('代收款（2）');
  expect(t).toContain('2026-10-28 現金');
  expect(t).toContain('代付（1）');
  // one status word per row, as a badge
  expect(document.querySelectorAll('[data-slot="status-badge"]').length).toBe(3);
  expect(document.querySelector('[data-testid="fee-ledger"] h2')).toBeNull();
});

it('charges the searched students in one request, with tri-state select-all', async () => {
  wrapper = mountIt();
  await flushPromises();
  await click(btn('新增代收款'));
  await field(dlg().querySelector('input[type=search]'), '王');
  expect(pickBoxes().length).toBe(2);
  await click(pickAll());
  expect(text()).toContain('已選 2 位');
  await click(pickBoxes()[0]);
  expect(pickAll().getAttribute('data-state')).toBe('indeterminate');
  await click(pickBoxes()[0]);
  expect(pickAll().getAttribute('data-state')).toBe('checked');
  await field(dlg().querySelector('input[maxlength="60"]'), '國二講義');
  await field(dlg().querySelector('input[type=number]'), '350');
  expect(text()).toContain('會建立 2 筆，共 NT$ 700');
  await click(dlgBtn('建立代收款'));
  expect(posts()[0][0]).toBe('/api/v1/fee-charges');
  expect(posts()[0][1]).toMatchObject({ campus_id: 5, category: 'books', title: '國二講義', amount: 350 });
  expect([...posts()[0][1].student_ids].sort()).toEqual([1, 3]);
  expect(toast.success).toHaveBeenCalledWith('已建立 2 筆代收款');
});

it('keeps the creation key after a lost response and replaces it for a new draft', async () => {
  const keys = [];
  mockFetch.mockImplementation(async (url, init) => {
    if (init?.method !== 'POST') return res(ledger);
    keys.push(init.headers['Idempotency-Key']);
    if (keys.length === 1) throw new TypeError('connection lost');
    return res({ payout: { id: 3 } }, true, 201);
  });
  wrapper = mountIt();
  await flushPromises();

  const fillPayout = async () => {
    await click(btn('記一筆代付'));
    await field(dlg().querySelector('#fee-title'), '書商');
    await field(dlg().querySelector('#fee-amount'), '350');
  };
  await fillPayout();
  await click(dlgBtn('記下代付'));
  expect(dlg().querySelector('[data-testid="fee-save-error"]').textContent).toContain('connection lost');

  await click(dlgBtn('記下代付'));
  expect(keys).toHaveLength(2);
  expect(keys[0]).toMatch(/^[0-9a-f-]{36}$/);
  expect(keys[1]).toBe(keys[0]);

  await fillPayout();
  await click(dlgBtn('記下代付'));
  expect(keys).toHaveLength(3);
  expect(keys[2]).toMatch(/^[0-9a-f-]{36}$/);
  expect(keys[2]).not.toBe(keys[0]);
});

it('records a payment and keeps the server refusal inside the dialog when it fails', async () => {
  wrapper = mountIt();
  await flushPromises();
  await click(btn('收款'));
  await click(dlgBtn('登記收款'));
  expect(posts()[0][0]).toBe('/api/v1/fee-charges/7/pay');
  expect(posts()[0][1]).toMatchObject({ method: 'cash' });

  mockFetch.mockImplementation(async (url, init) => (init?.method === 'POST' ? res({ message: '這筆代收款已經收過了。' }, false, 409) : res(ledger)));
  await click(btn('收款'));
  await click(dlgBtn('登記收款'));
  expect(dlg().querySelector('[data-testid="fee-save-error"]').textContent).toContain('這筆代收款已經收過了。');
  expect(toast.error).not.toHaveBeenCalled();
});

it('voids a charge only with a reason', async () => {
  wrapper = mountIt();
  await flushPromises();
  await click([...document.querySelectorAll('button')].find((b) => b.getAttribute('aria-label') === '作廢：王小明'));
  expect(dlgBtn('作廢').disabled).toBe(true);
  await field(dlg().querySelector('#fee-reason'), '登記錯學生');
  await click(dlgBtn('作廢'));
  expect(posts()[0][0]).toBe('/api/v1/fee-charges/7/void');
  expect(posts()[0][1]).toEqual({ reason: '登記錯學生' });
});

it('drops a slow reply for the previous campus and clears its rows on switch', async () => {
  const pending = {};
  mockFetch.mockImplementation((url) => new Promise((resolve) => { pending[new URLSearchParams(url.split('?')[1]).get('campus_id')] = resolve; }));
  wrapper = mountIt();
  await flushPromises();
  await wrapper.setProps({ branchId: 6 });
  await flushPromises();
  expect(text()).not.toContain('王小明');
  pending['6'](res({ ...ledger, charges: [{ ...ledger.charges[1], id: 9, student_name: '六號分校學生' }], payouts: [] }));
  await flushPromises();
  pending['5'](res(ledger)); // campus 5 answers last
  await flushPromises();
  expect(text()).toContain('六號分校學生');
  expect(text()).not.toContain('王小明');
});

it('shows a retry inside the page when the ledger cannot be loaded', async () => {
  mockFetch.mockImplementation(async () => res({ message: '暫時無法讀取' }, false, 500));
  wrapper = mountIt();
  await flushPromises();
  expect(text()).toContain('暫時無法讀取');
  mockFetch.mockImplementation(async () => res(ledger));
  await click(btn('重新載入'));
  expect(text()).toContain('代收款（2）');
});

it('blocks a charge for more than 200 students with a clear message', async () => {
  const many = Array.from({ length: 201 }, (_, i) => ({ id: i + 1, name: `學生${i + 1}` }));
  wrapper = mountIt({ branchId: 5, students: many });
  await flushPromises();
  await click(btn('新增代收款'));
  await click(pickAll());
  await field(dlg().querySelector('input[maxlength="60"]'), '講義');
  await field(dlg().querySelector('input[type=number]'), '100');
  expect(text()).toContain('一次最多 200 位');
  expect(dlgBtn('建立代收款').disabled).toBe(true);
});

function deferNext(mock) {
  let resolve;
  const pending = new Promise((done) => { resolve = done; });
  mock.mockReturnValueOnce(pending);
  return resolve;
}
function session(id, role = 'director', token = 'first') {
  localStorage.setItem('alltrue_session', JSON.stringify({ user: { id, role }, access_token: token }));
}
async function readyToPay() {
  wrapper = mountIt();
  await flushPromises();
  await click(btn('收款'));
}
async function switchTo(branchId) {
  await wrapper.setProps({ branchId });
  await flushPromises();
}

it('drops the old read before dispatch and starts a fresh visit on a new campus', async () => {
  const finish = deferNext(mockToken);
  wrapper = mountIt();
  await flushPromises();
  expect(wrapper.vm.loading).toBe(true);
  await switchTo(null);
  expect(wrapper.vm.loading).toBe(false);
  invalidateRequestScope();
  await switchTo(6);
  finish('stale');
  await flushPromises();
  expect(mockFetch).toHaveBeenCalledTimes(1);
  expect(mockFetch.mock.calls[0][0]).toContain('campus_id=6');
  expect(text()).toContain('代收款（2）');
});

it('retires the dirty draft and its discard confirmation when switching campuses', async () => {
  wrapper = mountIt();
  await flushPromises();
  await click(btn('新增代收款'));
  await field(dlg().querySelector('input[type=search]'), '王');
  await click(pickAll());
  await click(dlgBtn('取消'));
  expect(text()).toContain('放棄未儲存的變更');
  await switchTo(6);
  await switchTo(5);
  expect(text()).not.toContain('放棄未儲存的變更');
  expect(dlg()).toBeNull();
  await click(btn('新增代收款'));
  expect(dlg().querySelector('input[type=search]').value).toBe('');
  expect(dlgBtn('建立代收款').disabled).toBe(true);
  expect(posts()).toHaveLength(0);
});

it('never sends the first payment after a campus round trip during token lookup', async () => {
  await readyToPay();
  const finish = deferNext(mockToken);
  await click(dlgBtn('登記收款'));
  await switchTo(6);
  await switchTo(5);
  finish('late');
  await flushPromises();
  expect(posts()).toHaveLength(0);
  expect(toast.success).not.toHaveBeenCalled();
  expect(dlg()).toBeNull();
  await click(btn('收款'));
  await click(dlgBtn('登記收款'));
  expect(posts()).toHaveLength(1);
  expect(toast.success).toHaveBeenCalledTimes(1);
});

it('does not start a pending payment or reload after unmount', async () => {
  await readyToPay();
  const finish = deferNext(mockToken);
  await click(dlgBtn('登記收款'));
  const reload = wrapper.vm.reload;
  wrapper.unmount();
  wrapper = undefined;
  finish('late');
  await reload();
  await flushPromises();
  expect(mockFetch).toHaveBeenCalledTimes(1);
  expect(mockToken).toHaveBeenCalledTimes(2);
  expect(toast.success).not.toHaveBeenCalled();
});

it.each(['account', 'role', 'revision'])('stops before dispatch on a changed %s even without a prop update', async (change) => {
  session(1);
  await readyToPay();
  const finish = deferNext(mockToken);
  await click(dlgBtn('登記收款'));
  if (change === 'revision') invalidateRequestScope();
  else if (change === 'account') session(2);
  else session(1, 'teacher');
  finish('late');
  await flushPromises();
  expect(mockFetch).toHaveBeenCalledTimes(1);
  expect(toast.success).not.toHaveBeenCalled();
});

it('will not adopt a different account on the next campus', async () => {
  session(1);
  await readyToPay();
  session(2);
  await switchTo(6);
  await wrapper.vm.reload();
  expect(mockFetch).toHaveBeenCalledTimes(1);
  expect(dlg()).toBeNull();
  expect(text()).not.toContain(ledger.charges[0].student_name);
});

it('allows a token refresh for the same account and role', async () => {
  session(1);
  await readyToPay();
  const finish = deferNext(mockToken);
  await click(dlgBtn('登記收款'));
  session(1, 'director', 'fresh');
  finish('fresh');
  await flushPromises();
  expect(posts()).toHaveLength(1);
  expect(mockFetch.mock.calls[1][2]).toBe('fresh');
  expect(toast.success).toHaveBeenCalledTimes(1);
  expect(dlg()).toBeNull();
});

it.each([true, false])('ignores a dispatched payment (ok=%s) without unlocking the next save', async (ok) => {
  await readyToPay();
  const first = deferNext(mockFetch);
  await click(dlgBtn('登記收款'));
  expect(posts()).toHaveLength(1);
  invalidateRequestScope();
  await switchTo(6);
  await click(btn('收款'));
  const second = deferNext(mockFetch);
  await click(dlgBtn('登記收款'));
  expect(posts()).toHaveLength(2);
  first(res({ message: '舊校拒絕' }, ok, ok ? 200 : 409));
  await flushPromises();
  expect(toast.success).not.toHaveBeenCalled();
  expect(text()).not.toContain('舊校拒絕');
  expect(dlg().querySelector('button[type=submit]').disabled).toBe(true);
  expect(mockFetch).toHaveBeenCalledTimes(4);
  second(res({}));
  await flushPromises();
  expect(toast.success).toHaveBeenCalledTimes(1);
  expect(mockFetch).toHaveBeenCalledTimes(5);
  expect(mockFetch.mock.calls[4][0]).toContain('campus_id=6');
  expect(dlg()).toBeNull();
});

it('drops a response after unmount even when payment already reached the server', async () => {
  await readyToPay();
  const finish = deferNext(mockFetch);
  await click(dlgBtn('登記收款'));
  wrapper.unmount();
  wrapper = undefined;
  finish(res({}));
  await flushPromises();
  expect(posts()).toHaveLength(1);
  expect(mockFetch).toHaveBeenCalledTimes(2);
  expect(toast.success).not.toHaveBeenCalled();
});

it('rejects a previous account response even if JSON becomes available before the storage event', async () => {
  session(1);
  await readyToPay();
  const json = vi.fn();
  const finish = deferNext(json);
  mockFetch.mockResolvedValueOnce({ ok: true, json });
  await click(dlgBtn('登記收款'));
  expect(json).toHaveBeenCalledTimes(1);
  session(2);
  finish({});
  await flushPromises();
  expect(posts()).toHaveLength(1);
  expect(mockFetch).toHaveBeenCalledTimes(2);
  expect(toast.success).not.toHaveBeenCalled();
});

it('skips a superseded month read waiting for the same session', async () => {
  wrapper = mountIt();
  await flushPromises();
  const finish = deferNext(mockToken);
  await field(document.querySelector('#fee-month'), '2024-05');
  await field(document.querySelector('#fee-month'), '2024-06');
  finish('late');
  await flushPromises();
  expect(mockFetch).toHaveBeenCalledTimes(2);
  expect(mockFetch.mock.calls[1][0]).toContain('month=2024-06');
  expect(wrapper.vm.loading).toBe(false);
});
