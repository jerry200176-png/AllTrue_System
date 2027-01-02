import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import { invalidateRequestScope } from '../../lib/requestScope.js';
import ReceiptModal from '../ReceiptModal.vue';
import BillingGuide from '../tuition/BillingGuide.vue';

const receipt = { receipt_no: 'R-000051', amount: 3210, student_name: '測試學生', note: '僅供測試的核對編號 Q51' };
const eligible = { eligible: true, recipient_count: 2, snapshot: 'test-snapshot', code: null, message: null };
const ok = { sent: 2, total: 2, uncertain: 0 };
const json = (body, status = 200) => ({ status, ok: status === 200, json: async () => body });
const send = '[data-testid="receipt-send-line"]';
const summary = '[data-testid="receipt-send-summary"]';
const refresh = '[data-testid="receipt-send-refresh"]';
const url = '/api/v1/payment-reports/51/receipt';
const writes = () => fetch.mock.calls.filter(([, init]) => init?.method === 'POST');
const click = async (w, selector) => { await w.get(selector).trigger('click'); await flushPromises(); };

async function submitReceipt(w) {
  await click(w, send);
}

async function open(delivery = eligible) {
  fetch.mockResolvedValueOnce(json({ ...receipt, parent_delivery: delivery }));
  const w = portalMount(ReceiptModal, { props: { show: true, reportId: 51 } });
  await flushPromises();
  return w;
}

beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn());
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic', user: { id: 3 } }));
});
afterEach(() => { vi.unstubAllGlobals(); localStorage.removeItem('alltrue_session'); });

describe('confirmed receipt delivery to parents', () => {
  it('keeps receipts without delivery metadata read-only and clears a prior prompt', async () => {
    const w = await open();
    expect(w.get(summary).text()).toContain('R-000051');
    fetch.mockResolvedValueOnce(json({ ...receipt, receipt_no: 'R-000052' }));
    await w.setProps({ reportId: 52 });
    await flushPromises();
    expect(w.text()).toContain('R-000052');
    expect(w.find(send).exists()).toBe(false);
    expect(w.find(summary).exists()).toBe(false);
    expect(writes()).toHaveLength(0);
  });

  it.each([
    [2, 0, 'Telegram 2 位'], [1, 1, 'Telegram 1 位、LINE 1 位'], [0, 2, 'LINE 2 位'],
  ])('confirms only the selected channels (%i Telegram, %i LINE)', async (telegram, line, label) => {
    const w = await open({ ...eligible, channels: { telegram, line } });
    expect(w.get(summary).text()).toContain(`2 位已驗證家長（${label}）`);
    expect(writes()).toHaveLength(0);
  });

  it('confirms the amount and verified recipients, and sends just the snapshot once', async () => {
    const w = await open();
    expect(w.get(send).text()).toContain('傳收據給家長');
    const text = w.get(summary).text();
    expect(document.activeElement).not.toBe(w.get(send).element);
    expect(w.get(send).attributes('aria-describedby')).toBe(w.get(summary).attributes('id'));
    expect(text).toContain('傳送後無法收回');
    for (const label of ['R-000051', 'NT$ 3,210', 'LINE', '2 位已驗證家長', '上課日期、時間']) expect(text).toContain(label);
    expect(text).not.toContain(receipt.note);
    expect(writes()).toHaveLength(0);
    fetch.mockResolvedValueOnce(json(ok));
    const submit = w.get(send).element;
    submit.click(); submit.click();
    await flushPromises();
    expect(writes()).toHaveLength(1);
    const [path, init] = writes()[0];
    expect(path).toBe(url + '/send-to-parents');
    expect(JSON.parse(init.body)).toEqual({ snapshot: eligible.snapshot });
    const headers = new Headers(init.headers);
    expect(headers.get('Authorization')).toBe('Bearer synthetic');
    expect(headers.get('Content-Type')).toBe('application/json');
    expect(w.text()).toContain('已傳給 2 位家長');
    expect(w.get(send).element.disabled).toBe(true);
  });

  it('shows a blocked reason and refreshes the same receipt without sending', async () => {
    const message = '還沒有已驗證的家長。';
    const w = await open({ eligible: false, recipient_count: 0, message });
    expect(w.get(send).element.disabled).toBe(true);
    expect(document.getElementById(w.get(send).attributes('aria-describedby')).textContent).toContain(message);
    fetch.mockResolvedValueOnce(json({ ...receipt, parent_delivery: eligible }));
    await click(w, refresh);
    expect(fetch.mock.calls.map(([path]) => path)).toEqual([url, url]);
    expect(w.get(send).element.disabled).toBe(false);
  });

  it.each([{ snapshot: null }, { eligible: 'false' }, { recipient_count: 0 }, { channels: { telegram: 2, line: 1 } }])('fails closed for malformed delivery metadata %#', async (invalid) => {
    const w = await open({ ...eligible, ...invalid });
    expect(w.get(send).element.disabled).toBe(true);
    expect(w.find(refresh).exists()).toBe(true);
    expect(writes()).toHaveLength(0);
  });

  it('requires a new confirmation and the new snapshot after the receipt changes', async () => {
    const w = await open();
    fetch.mockResolvedValueOnce(json({ code: 'receipt_changed' }, 409));
    await submitReceipt(w);
    fetch.mockResolvedValueOnce(json({ ...receipt, amount: 1600, parent_delivery: { ...eligible, recipient_count: 1, snapshot: 'updated' } }));
    await click(w, refresh);
    expect(w.get(summary).text()).toContain('NT$ 1,600');
    expect(writes()).toHaveLength(1);
    fetch.mockResolvedValueOnce(json({ sent: 1, total: 1, uncertain: 0 }));
    await click(w, send);
    expect(writes().map(([, init]) => JSON.parse(init.body))).toEqual([{ snapshot: eligible.snapshot }, { snapshot: 'updated' }]);
  });

  it.each([
    [409, 'receipt_changed', '收據已更新，請重新載入。'],
    [409, 'receipt_recently_sent', '剛剛已傳送過。'],
    [422, 'no_verified_parent', '沒有可傳送的家長。'],
    [502, 'delivery_unavailable', 'LINE 暫時無法使用。'],
  ])('blocks a retry after %s %s until a fresh GET', async (status, code, message) => {
    const w = await open();
    fetch.mockResolvedValueOnce(json({ code, message }, status));
    await submitReceipt(w);
    expect(w.text()).toContain(message);
    expect(w.get(send).element.disabled).toBe(true);
    expect(w.find(refresh).exists()).toBe(true);
    expect(writes()).toHaveLength(1);
  });

  it.each([json({ code: 'delivery_unknown' }, 502), json({ sent: 1, total: 2, uncertain: 1 }), null])('warns without retrying an uncertain outcome %#', async (answer) => {
    const w = await open();
    if (answer) fetch.mockResolvedValueOnce(answer);
    else fetch.mockRejectedValueOnce(new Error('network'));
    await submitReceipt(w);
    expect(w.text()).toContain('請勿重複傳送');
    expect(w.get(send).element.disabled).toBe(true);
    expect(writes()).toHaveLength(1);
  });

  it('removes the send action from an inactive cached page and renews the preview on return', async () => {
    fetch.mockResolvedValueOnce(json({ ...receipt, parent_delivery: eligible }));
    const w = portalMount({
      components: { ReceiptModal },
      data: () => ({ active: true }),
      template: '<KeepAlive><ReceiptModal v-if="active" :show="true" :report-id="51" /></KeepAlive>',
    });
    await flushPromises();
    expect(w.get(summary).text()).toContain('NT$ 3,210');
    await w.setData({ active: false });
    await flushPromises();
    expect(w.find(send).exists()).toBe(false);
    fetch.mockResolvedValueOnce(json({ ...receipt, amount: 2000, parent_delivery: { ...eligible, snapshot: 'new' } }));
    await w.setData({ active: true });
    await flushPromises();
    expect(w.get(summary).text()).toContain('NT$ 2,000');
    expect(writes()).toHaveLength(0);
    fetch.mockResolvedValueOnce(json(ok));
    await click(w, send);
    expect(writes().map(([, init]) => JSON.parse(init.body))).toEqual([{ snapshot: 'new' }]);
  });

  it('retires a confirmation when the campus changes', async () => {
    const w = await open();
    expect(w.get(summary).exists()).toBe(true);
    invalidateRequestScope();
    await click(w, send);
    expect(writes()).toHaveLength(0);
  });

  it.each([
    [2, 0, '已傳給 1 位家長，另有 1 位未送出'],
    [3, 1, '已傳給 1 位家長，另有 1 位未送出、1 位結果不明'],
  ])('accounts for all %i parents on partial delivery', async (total, uncertain, label) => {
    const w = await open({ ...eligible, recipient_count: total });
    fetch.mockResolvedValueOnce(json({ sent: 1, total, uncertain }));
    await submitReceipt(w);
    expect(w.text()).toContain(label);
    expect(w.get(send).element.disabled).toBe(true);
  });

  it.each([51, 52])('scopes the in-flight result to its own receipt after opening %i', async (reportId) => {
    let resolve;
    const w = await open();
    fetch.mockImplementationOnce(() => new Promise((done) => { resolve = done; }));
    await submitReceipt(w);
    expect(w.get(send).element.disabled).toBe(true);
    await w.setProps({ show: false });
    fetch.mockResolvedValueOnce(json({ ...receipt, receipt_no: 'R-0000' + reportId, parent_delivery: eligible }));
    await w.setProps({ show: true, reportId });
    await flushPromises();
    expect(w.get(send).element.disabled).toBe(reportId === 51);
    resolve(json(ok));
    await flushPromises();
    expect(w.get(send).element.disabled).toBe(reportId === 51);
    if (reportId === 51) expect(w.find(refresh).exists()).toBe(true);
    else expect(w.text()).not.toContain('已傳給');
    expect(writes()).toHaveLength(1);
  });

  it('offers the same explicit action in the guide after confirmation only', async () => {
    fetch.mockImplementation(async (path) => json(path === url ? { ...receipt, parent_delivery: eligible } : {}));
    const w = portalMount(BillingGuide, {
      props: { branchId: 1, bills: [{ key: 'b1', kind: 'owing', class_id: 7, src: {} }] },
      global: { stubs: { PaymentEntryModal: true } },
    });
    await flushPromises();
    expect(w.find(send).exists()).toBe(false);
    w.getComponent({ name: 'PaymentEntryModal' }).vm.$emit('confirmed', { status: 'confirmed', report_id: 51 });
    await flushPromises();
    expect(writes()).toHaveLength(0);
    fetch.mockResolvedValueOnce(json(ok));
    await submitReceipt(w);
    expect(writes().map(([path]) => path)).toEqual([url + '/send-to-parents']);
    expect(w.text()).toContain('已傳給 2 位家長');
    await w.setProps({ branchId: 2 });
    expect(w.find(send).exists()).toBe(false);
    expect(w.text()).not.toContain('已傳給 2 位家長');
  });
});
