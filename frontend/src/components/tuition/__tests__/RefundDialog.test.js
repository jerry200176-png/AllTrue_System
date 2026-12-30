import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import RefundDialog from '../RefundDialog.vue';

const mockFetch = vi.fn();
vi.mock('../../../lib/authedFetch', () => ({ authedFetch: (...a) => mockFetch(...a) }));
vi.mock('../../../lib/authedFetch.js', () => ({ authedFetch: (...a) => mockFetch(...a) }));

const res = (body, ok = true) => ({ ok, status: ok ? 200 : 422, json: async () => body });
const preview = { paid: 4000, used_lessons: 3, rate: 500, refundable: 2500 };

async function open(body = preview, ok = true) {
  mockFetch.mockResolvedValueOnce(res(body, ok));
  const w = mount(RefundDialog, { props: { open: true, courseId: 9 }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
}
// The dialog renders in a portal, so look it up in the document.
const t = (_w, id) => ({
  get element() { return document.querySelector(`[data-testid="${id}"]`); },
  exists: () => !!document.querySelector(`[data-testid="${id}"]`),
  text: () => document.querySelector(`[data-testid="${id}"]`)?.textContent.trim(),
  attributes: (name) => document.querySelector(`[data-testid="${id}"]`)?.getAttribute(name) ?? undefined,
  async setValue(v) {
    const el = document.querySelector(`[data-testid="${id}"]`);
    el.value = v;
    el.dispatchEvent(new Event('input', { bubbles: true }));
    await flushPromises();
  },
});
const submitButton = () => [...document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent.trim() === '確認退費');
const submitForm = async () => {
  document.querySelector('[role="dialog"] form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await flushPromises();
};

let wrappers = [];
beforeEach(() => mockFetch.mockReset());
afterEach(() => { wrappers.forEach((w) => w.unmount()); wrappers = []; document.body.innerHTML = ''; });

it('shows the server numbers and suggests the refundable amount', async () => {
  const w = await open();
  expect(t(w, 'refund-paid').text()).toContain('4,000');
  expect(document.querySelector('[role="dialog"]').getAttribute('data-testid')).toBe('refund-dialog');
  expect(t(w, 'refund-used').text()).toContain('已上 3 堂');
  expect(t(w, 'refund-suggested').text()).toContain('2,500');
  expect(t(w, 'refund-amount').element.value).toBe('2500');
});

it('FSD-2026-12-19: names the cross-subject remainder that is not refunded, only when there is one', async () => {
  const w = await open();
  expect(t(w, 'refund-used').text()).not.toContain('不退');
  w.unmount(); wrappers = []; document.body.innerHTML = '';
  const k = await open({ ...preview, refundable: 2000, kept_remainder: 500 });
  expect(t(k, 'refund-used').text()).toContain('跨科轉用留下的 NT$500 不退');
});

it('refuses an amount above the maximum', async () => {
  const w = await open();
  await t(w, 'refund-reason').setValue('搬家');
  await t(w, 'refund-amount').setValue('2501');
  expect(t(w, 'refund-problem').text()).toContain('不能超過');
  expect(submitButton().disabled).toBe(true);
});

it('directs an incorrect partial receipt back to the original receipt when refund preview is blocked', async () => {
  const message = '這門課還有未繳金額，請先在帳務處理完再退費。';
  const w = await open({ errors: { course: [message] } }, false);
  expect(t(w, 'refund-load-error').text()).toBe(message);
  expect(t(w, 'refund-load-error').attributes('role')).toBe('alert');
  const guidance = t(w, 'refund-correction-guidance').text();
  expect(guidance).toContain('收款紀錄');
  expect(guidance).toContain('核對原收據');
  expect(guidance).toContain('撤銷');
  expect(submitButton().disabled).toBe(true);
  await submitForm();
  expect(mockFetch.mock.calls.map(([url]) => url)).toEqual(['/api/v1/student-classes/9/refund/preview']);
  expect(w.emitted('done')).toBeUndefined();
});

it('requires a reason', async () => {
  const w = await open();
  expect(t(w, 'refund-problem').text()).toContain('原因');
  expect(submitButton().disabled).toBe(true);
});

it('submits and emits done', async () => {
  const w = await open();
  await t(w, 'refund-reason').setValue('搬家');
  mockFetch.mockResolvedValueOnce(res({ message: 'ok', amount: 2500, payment_ids: [55] }));
  await submitForm();
  const body = JSON.parse(mockFetch.mock.calls[1][1].body);
  expect(body).toMatchObject({ amount: 2500, method: 'cash', reason: '搬家' });
  expect(w.emitted('done')).toHaveLength(1);
});

afterEach(() => vi.useRealTimers());

it('defaults and caps the date at today in Taipei, not UTC', async () => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-11-04T17:30:00Z')); // Taipei 2026-11-05 01:30
  const w = await open();
  expect(t(w, 'refund-date').element.value).toBe('2026-11-05');
  expect(t(w, 'refund-date').attributes('max')).toBe('2026-11-05');
});

it('has no accessibility violations (axe) with the form shown', async () => {
  const { default: axe } = await import('axe-core');
  await open();
  const result = await axe.run(document.querySelector('[role="dialog"]'), { rules: { 'color-contrast': { enabled: false } } });
  expect(result.violations.map((v) => v.id)).toEqual([]);
});

it('shows a loading skeleton, then keeps the dialog name and a labelled amount field', async () => {
  let release;
  mockFetch.mockReturnValueOnce(new Promise((r) => { release = r; }));
  const w = mount(RefundDialog, { props: { open: true, courseId: 9 }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  expect(t(w, 'refund-loading').exists()).toBe(true);
  expect(submitButton().disabled).toBe(true);
  release(res(preview));
  await flushPromises();
  expect(t(w, 'refund-loading').exists()).toBe(false);
  expect(document.querySelector('label[for="refund-amount"]').textContent).toContain('2,500');
});

const later = () => {
  let finish;
  const response = new Promise(resolve => { finish = resolve; });
  return { response, finish };
};
const posts = () => mockFetch.mock.calls.filter(([, init]) => init?.method === 'POST');

it('discards a late preview after closing and reopening for another course', async () => {
  const pending = later();
  mockFetch.mockReturnValueOnce(pending.response);
  const w = mount(RefundDialog, { props: { open: true, courseId: 9 }, attachTo: document.body });
  wrappers.push(w);
  await w.setProps({ open: false });
  mockFetch.mockResolvedValueOnce(res({ ...preview, refundable: 1300 }));
  await w.setProps({ open: true, courseId: 10 });
  await flushPromises();
  pending.finish(res(preview));
  await flushPromises();
  expect(t(w, 'refund-amount').element.value).toBe('1300');
  expect(posts()).toHaveLength(0);
});

it('changing the course while open clears all fields before loading the next preview', async () => {
  const w = await open();
  await t(w, 'refund-reason').setValue('舊課程');
  const pending = later();
  mockFetch.mockReturnValueOnce(pending.response);
  await w.setProps({ courseId: 10 });
  await submitForm();
  expect(posts()).toHaveLength(0);
  expect(t(w, 'refund-loading').exists()).toBe(true);
  expect(mockFetch.mock.calls[1][0]).toBe('/api/v1/student-classes/10/refund/preview');
  pending.finish(res({ ...preview, refundable: 1400 }));
  await flushPromises();
  expect(t(w, 'refund-amount').element.value).toBe('1400');
  expect(t(w, 'refund-reason').element.value).toBe('');
  expect(submitButton().disabled).toBe(true);
});

it('does not submit a preview from the previous campus', async () => {
  const { invalidateRequestScope } = await import('../../../lib/requestScope.js');
  const w = await open();
  await t(w, 'refund-reason').setValue('退費');
  invalidateRequestScope();
  await submitForm();
  expect(posts()).toHaveLength(0);
  expect(document.body.textContent).toContain('分校');
  expect(submitButton().disabled).toBe(true);
});

it('ignores a previous refund result after closing and opening a new form', async () => {
  const w = await open();
  await t(w, 'refund-reason').setValue('退費');
  const pending = later();
  mockFetch.mockReturnValueOnce(pending.response);
  await submitForm();
  expect(posts()).toHaveLength(1);
  await w.setProps({ open: false });
  mockFetch.mockResolvedValueOnce(res({ ...preview, refundable: 1700 }));
  await w.setProps({ open: true, courseId: 11 });
  await flushPromises();
  pending.finish(res({ message: 'ok', amount: 2500, payment_ids: [54] }));
  await flushPromises();
  expect(w.emitted('done')).toBeUndefined();
  expect(t(w, 'refund-amount').element.value).toBe('1700');
  expect(posts()).toHaveLength(1);
});

it('prevents submitting below an explicit server minimum, without computing a minimum from charged lessons', async () => {
  const w = await open({ ...preview, minimum_refund: 800 });
  await t(w, 'refund-reason').setValue('退費');
  await t(w, 'refund-amount').setValue(799);
  expect(t(w, 'refund-amount').attributes('min')).toBe('800');
  expect(t(w, 'refund-problem').text()).toContain('800');
  await submitForm();
  expect(posts()).toHaveLength(0);
  await t(w, 'refund-amount').setValue(800);
  expect(submitButton().disabled).toBe(false);
  mockFetch.mockResolvedValueOnce(res({ message: 'ok', amount: 800, payment_ids: [57, 58] }));
  await submitForm();
  expect(posts()).toHaveLength(1);
  expect(w.emitted('done')).toHaveLength(1);
});

it.each(['disconnect', 'server', 'unreadable', 'amount', 'missing transfer', 'conflict'])('blocks repeat when the result is uncertain (%s)', async kind => {
  const w = await open();
  await t(w, 'refund-reason').setValue('退費');
  if (kind === 'disconnect') mockFetch.mockRejectedValueOnce(new Error('network'));
  if (kind === 'server') mockFetch.mockResolvedValueOnce({ ...res({}, false), status: 502 });
  if (kind === 'unreadable') mockFetch.mockResolvedValueOnce({ ...res({}), json: async () => { throw new Error('bad reply'); } });
  if (kind === 'amount') mockFetch.mockResolvedValueOnce(res({ message: 'ok', amount: 1, payment_ids: [26] }));
  if (kind === 'missing transfer') mockFetch.mockResolvedValueOnce(res({ message: 'ok', amount: 2500, payment_ids: [] }));
  if (kind === 'conflict') mockFetch.mockResolvedValueOnce({ ...res({}, false), status: 409 });
  await submitForm();
  expect(w.emitted('done')).toBeUndefined();
  expect(t(w, 'refund-error').text()).toContain('核對');
  expect(submitButton().disabled).toBe(true);
  await submitForm();
  expect(posts()).toHaveLength(1);
});


it.each([0, -1, 9999, '42', null])('fails closed for inconsistent amount limits (%s)', async (minimum) => {
  const w = await open({ ...preview, minimum_refund: minimum });
  expect(t(w, 'refund-load-error').text()).toContain('核對');
  expect(submitButton().disabled).toBe(true);
  await submitForm();
  expect(posts()).toHaveLength(0);
});

it('keeps explicit validation errors editable and accepts a verified correction only once', async () => {
  const w = await open();
  await t(w, 'refund-reason').setValue('退費');
  mockFetch.mockResolvedValueOnce(res({ errors: { amount: ['請核對餘額。'] } }, false));
  await submitForm();
  expect(t(w, 'refund-error').text()).toContain('餘額');
  expect(w.emitted('done')).toBeUndefined();
  await t(w, 'refund-amount').setValue(1500);
  mockFetch.mockResolvedValueOnce(res({ amount: 1500, payment_ids: [71] }));
  await submitForm();
  await submitForm();
  expect(posts()).toHaveLength(2);
  expect(w.emitted('done')).toHaveLength(1);
});

it('shows a settled zero as non-refundable', async () => {
  const w = await open({ ...preview, minimum_refund: 0, refundable: 0 });
  expect(t(w, 'refund-problem').text()).toContain('沒有可退金額');
  expect(submitButton().disabled).toBe(true);
});

it('reveals the hold notice even when the mobile footer covers the end of the form', async () => {
  const w = await open();
  await t(w, 'refund-reason').setValue('搬家');
  const original = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollIntoView');
  const shown = [];
  Object.defineProperty(Element.prototype, 'scrollIntoView', {
    configurable: true,
    value() { shown.push(this); },
  });
  try {
    mockFetch.mockRejectedValueOnce(new Error('network'));
    await submitForm();
    expect(shown.some(el => el.contains(t(w, 'refund-error').element))).toBe(true);
  } finally {
    if (original) Object.defineProperty(Element.prototype, 'scrollIntoView', original);
    else delete Element.prototype.scrollIntoView;
  }
});

it.each([
  { paid: undefined }, { paid: 2499 }, { used_lessons: -1 }, { rate: null }, { kept_remainder: -1 },
])('refuses a preview with missing or impossible ledger facts (%o)', async patch => {
  const w = await open({ ...preview, ...patch });
  expect(t(w, 'refund-load-error').text()).toContain('核對');
  expect(t(w, 'refund-amount').exists()).toBe(false);
  await submitForm();
  expect(posts()).toHaveLength(0);
});
