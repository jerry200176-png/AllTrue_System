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
  mockFetch.mockResolvedValueOnce(res({ message: 'ok' }));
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
