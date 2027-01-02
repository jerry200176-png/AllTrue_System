import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import PaymentSlipModal from '../PaymentSlipModal.vue';
import { askConfirm } from '../../composables/useConfirmDialog';
import { invalidateRequestScope } from '../../lib/requestScope.js';

vi.mock('modern-screenshot', () => ({ domToBlob: vi.fn(async () => new Blob(['test'], { type: 'image/jpeg' })) }));
vi.mock('../../composables/useConfirmDialog', () => {
  const askConfirm = vi.fn(async () => true);
  return { askConfirm, useScopedConfirm: () => () => ({ ask: askConfirm }) };
});

const ok = (data) => ({ ok: true, json: async () => data });
const bill = {
  invoice_id: 12, student_name: '測試', status: 'unpaid', remaining: 3000, total_amount: 3000, paid_amount: 0,
  due_date: '2026-12-01', issue_date: '2026-11-01', items: [{ description: '合約', amount: 3000 }],
  parent_line_bound: 1, send_snapshot: 'test',
};
const shared = {
  student_class_id: 11, subject: '課程一、課程二', package_id: 7, schedule_mode: 'count', payable_status: 'unbilled',
  student_name: '測試', estimated_amount: 3000, parent_line_bound: 1, send_snapshot: 'preview',
};
const click = async (w, name = 'slip-send-line') => {
  await w.get('[data-testid="' + name + '"]').trigger('click');
  await flushPromises();
};
const open = async (slip) => {
  global.fetch.mockResolvedValueOnce(ok(slip));
  const w = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: slip.invoice_id, studentClassId: slip.student_class_id } });
  await flushPromises();
  return w;
};
const posts = () => global.fetch.mock.calls.filter(([, init]) => init?.method === 'POST');

describe('#6814 payment notice eligibility', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    global.fetch = vi.fn();
    Object.defineProperty(document, 'fonts', { configurable: true, value: { ready: Promise.resolve() } });
  });
  afterEach(() => vi.unstubAllGlobals());

  it('does not encourage a second submission after a lost response', async () => {
    const view = await open(bill);
    global.fetch.mockResolvedValueOnce(ok(bill)).mockRejectedValueOnce(new TypeError('Failed to fetch'));
    await click(view);
    expect(view.text()).toContain('避免重複傳送');
    expect(view.get('[data-testid="slip-send-line"]').attributes('disabled')).toBeDefined();
    await click(view);
    expect(posts()).toHaveLength(1);
    view.unmount();
  });

  it.each([
    ['explicit unknown', { ok: false, status: 502, json: async () => ({ code: 'delivery_unknown', message: '傳送結果未確認。' }) }],
    ['bad gateway', { ok: false, status: 502, json: async () => { throw new Error('not json'); } }],
    ['invalid receipt', ok({ sent: 1, total: 7 })],
  ])('holds the current slip after %s and clears only on another slip', async (_, result) => {
    const view = await open(bill);
    global.fetch.mockResolvedValueOnce(ok(bill)).mockResolvedValueOnce(result);
    await click(view);
    const send = () => view.get('[data-testid="slip-send-line"]');
    expect(send().attributes('disabled')).toBeDefined();
    expect(view.text()).toContain('核對');
    expect(view.text()).not.toContain('再試');
    await click(view);
    expect(posts()).toHaveLength(1);
    global.fetch.mockResolvedValueOnce(ok({ ...bill, invoice_id: 23 }));
    await view.setProps({ invoiceId: 23 });
    await flushPromises();
    expect(send().attributes('disabled')).toBeUndefined();
    expect(view.text()).not.toContain('結果未確認');
    view.unmount();
  });

  it('an explicit rejection allows a deliberate retry', async () => {
    const view = await open(bill);
    global.fetch.mockResolvedValueOnce(ok(bill)).mockResolvedValueOnce({
      ok: false, status: 502, json: async () => ({ code: 'delivery_rejected', message: '未傳送，請檢查設定。' }),
    });
    await click(view);
    expect(view.get('[data-testid="slip-send-line"]').attributes('disabled')).toBeUndefined();
    global.fetch.mockResolvedValueOnce(ok(bill)).mockResolvedValueOnce(ok({ total: 1, sent: 1 }));
    await click(view);
    expect(posts()).toHaveLength(2);
    expect(view.text()).toContain('已傳給 1 位家長');
    view.unmount();
  });

  it('counts Telegram parents even without a LINE recipient and confirms the channel before posting', async () => {
    const receipt = { ...bill, recipient_snapshot: 'telegram', recipient_count: 1, parent_line_bound: 0,
      delivery_channels: { telegram: 1, line: 0 } };
    const view = await open(receipt);
    global.fetch.mockResolvedValueOnce(ok(receipt)).mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    const summary = view.get('[data-testid="slip-send-summary"]').text();
    expect(summary).toContain('Telegram 1 位');
    expect(summary).toContain('3,000');
    expect(summary).not.toContain('LINE');
    expect(posts()).toHaveLength(0);
    await click(view);
    expect(askConfirm).not.toHaveBeenCalled();
    expect(posts()[0][1].body.get('expected_parent_count')).toBe('1');
    expect(posts()[0][1].body.get('recipient_snapshot')).toBe('telegram');
    expect(view.text()).toContain('已傳給 1 位');
    expect(view.get('[data-testid="slip-send-line"]').element.disabled).toBe(true);
    await click(view);
    expect(posts()).toHaveLength(1);
    view.unmount();
  });

  it('will not offer a one-click send when channel counts do not add up', async () => {
    const w = await open({ ...bill, recipient_count: 1, recipient_snapshot: 'test-version', delivery_channels: { line: 1, telegram: 1 } });
    expect(w.get('[data-testid="slip-send-line"]').element.disabled).toBe(true);
    expect(w.text()).toContain('收件人數異常');
    expect(posts()).toHaveLength(0);
    w.unmount();
  });

  it.each([true, false])('invalidates the cached dialog and reloads only an open slip on return (owner closes: %s)', async (closes) => {
    let finish;
    global.fetch.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    const w = portalMount({
      components: { PaymentSlipModal },
      data: () => ({ active: true, open: true, billId: 12, closes }),
      template: '<KeepAlive><PaymentSlipModal v-if="active" :show="open" :invoice-id="billId" @close="open = !closes" /></KeepAlive>',
    });
    await flushPromises();
    expect(global.fetch).toHaveBeenCalledTimes(1);
    await w.setData({ active: false });
    await flushPromises();
    expect(w.vm.open).toBe(!closes);
    expect(w.find('[data-testid="slip-modal-panel"]').exists()).toBe(false);
    global.fetch.mockResolvedValueOnce(ok({ ...bill, student_name: '重新查詢學生' }));
    await w.setData({ active: true });
    await flushPromises();
    expect(global.fetch).toHaveBeenCalledTimes(closes ? 1 : 2);
    if (closes) await w.setData({ open: true });
    await flushPromises();
    finish(ok({ ...bill, student_name: '過期學生' }));
    await flushPromises();
    expect(w.text()).toContain('重新查詢學生');
    expect(w.text()).not.toContain('過期學生');
    expect(w.find('[data-testid="slip-loading"]').exists()).toBe(false);
    expect(posts()).toHaveLength(0);
    expect(global.fetch).toHaveBeenCalledTimes(2);
  });

  it('rechecks a previously empty recipient list without sending or assuming the parent must rebind', async () => {
    const w = await open({ ...bill, parent_line_bound: 0 });
    expect(w.get('[data-testid="slip-send-line"]').element.disabled).toBe(true);
    expect(w.get('[data-testid="slip-not-bound"]').text()).toContain('驗證');
    global.fetch.mockResolvedValueOnce(ok(bill));
    await click(w, 'slip-refresh');
    expect(w.find('[data-testid="slip-not-bound"]').exists()).toBe(false);
    expect(w.text()).toContain('1 位');
    expect(w.text()).toContain('尚未傳送');
    expect(askConfirm).not.toHaveBeenCalled();
    expect(posts()).toHaveLength(0);
    global.fetch.mockResolvedValueOnce(ok(bill)).mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    await click(w);
    expect(posts()).toHaveLength(1);
    expect(posts()[0][1].body.get('expected_parent_count')).toBe('1');
    expect(askConfirm).toHaveBeenCalledTimes(1);
  });

  it.each([0, 2])('rechecks after confirmation and stops if the recipient count changed to %d', async (count) => {
    const w = await open(bill);
    global.fetch.mockResolvedValueOnce(ok({ ...bill, parent_line_bound: count }));
    await click(w);
    expect(posts()).toHaveLength(0);
    expect(w.text()).toContain(count === 0 ? '驗證' : '2 位');
    expect(w.text()).not.toContain('已傳給');
    if (count === 2) {
      global.fetch.mockResolvedValueOnce(ok({ ...bill, parent_line_bound: 2 })).mockResolvedValueOnce(ok({ sent: 2, total: 2 }));
      await click(w);
      expect(posts()).toHaveLength(1);
      expect(askConfirm).toHaveBeenCalledTimes(2);
    }
  });

  it('stops on an equal-size recipient change during rendering, even at the last server check', async () => {
    const previous = { ...bill, recipient_snapshot: 'previous' };
    const next = { ...bill, recipient_snapshot: 'current' };
    const w = await open(previous);
    global.fetch.mockResolvedValueOnce(ok(previous)).mockResolvedValueOnce({
      ok: false, json: async () => ({ code: 'slip_recipients_changed' }),
    }).mockResolvedValueOnce(ok(next));
    await click(w);
    expect(posts()).toHaveLength(1);
    expect(posts()[0][1].body.get('recipient_snapshot')).toBe('previous');
    expect(w.text()).toContain('尚未傳送');
    expect(w.get('[data-testid="slip-send-summary"]').text()).toContain('1 位');
    global.fetch.mockResolvedValueOnce(ok(next)).mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    await click(w);
    expect(posts()).toHaveLength(2);
    expect(posts()[1][1].body.get('recipient_snapshot')).toBe('current');
    expect(askConfirm).not.toHaveBeenCalled();
  });

  it('shows the next step before sending a shared estimate, and rechecks a newly issued bill without posting it', async () => {
    const w = await open(shared);
    expect(w.text()).toContain('帳務中心');
    expect(w.text()).toContain('這筆共用課還沒開帳單');
    await click(w);
    expect(askConfirm).not.toHaveBeenCalled();
    global.fetch.mockResolvedValueOnce(ok({ ...shared, payable_invoice_id: 12, payable_status: 'invoiced', payable_amount: 3000 }));
    await click(w, 'slip-refresh');
    expect(w.find('[data-testid="slip-estimate"]').exists()).toBe(false);
    expect(posts()).toHaveLength(0);
    expect(askConfirm).not.toHaveBeenCalled();
  });

  it('drops a late binding lookup when the preview is reopened on a different student', async () => {
    const w = await open({ ...bill, parent_line_bound: 0 });
    await click(w);
    let complete;
    global.fetch.mockReturnValueOnce(new Promise((resolve) => { complete = resolve; }));
    await click(w, 'slip-refresh');
    await w.setProps({ show: false });
    global.fetch.mockResolvedValueOnce(ok({ ...bill, student_name: '下一張', invoice_id: 13 }));
    await w.setProps({ show: true, invoiceId: 13 });
    await flushPromises();
    complete(ok({ ...bill, parent_line_bound: 3 }));
    await flushPromises();
    expect(w.text()).toContain('下一張');
    expect(w.text()).not.toContain('3 位');
    expect(posts()).toHaveLength(0);
  });

  it('aborts and clears the preview after a campus change while a recipient check is in flight', async () => {
    const w = await open(bill);
    let finish;
    global.fetch.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    await click(w);
    invalidateRequestScope();
    finish(ok(bill));
    await flushPromises();
    expect(posts()).toHaveLength(0);
    expect(w.find('.slip').exists()).toBe(false);
    expect(w.find('[data-testid="slip-send-line"]').exists()).toBe(false);
    expect(askConfirm).toHaveBeenCalledTimes(1);
  });

  it('can return from an estimate to the originating billing context without a send', async () => {
    const w = await open(shared);
    const reviewBilling = vi.fn();
    await w.setProps({ reviewBilling });
    await click(w, 'slip-review-billing');
    expect(reviewBilling).toHaveBeenCalledTimes(1);
    expect(askConfirm).not.toHaveBeenCalled();
    expect(posts()).toHaveLength(0);
  });

  it('identifies an eligible standalone contract fee without presenting it as an issued invoice', async () => {
    const w = await open({ ...shared, subject: '英文', package_id: null, charge_semantics: 'contract_fee' });
    expect(w.text()).toContain('合約學費（尚無帳單）');
    expect(w.text()).not.toContain('預估金額');
    expect(w.text()).not.toContain('・估算');
    expect(w.get('[data-testid="slip-send-line"]').attributes('disabled')).toBeUndefined();
    expect(posts()).toHaveLength(0);
  });

  it('requires a refresh if the last recipient disappears at the final check', async () => {
    const data = { ...bill, recipient_snapshot: 'bound' };
    const w = await open(data);
    global.fetch.mockResolvedValueOnce(ok(data)).mockResolvedValueOnce({
      ok: false, json: async () => ({ code: 'no_verified_campus_parent' }),
    });
    await click(w);
    expect(w.get('[data-testid="slip-send-line"]').element.disabled).toBe(true);
    expect(w.find('[data-testid="slip-send-summary"]').exists()).toBe(false);
    await click(w);
    expect(posts()).toHaveLength(1);
    global.fetch.mockResolvedValueOnce(ok(data));
    await click(w, 'slip-refresh');
    expect(w.get('[data-testid="slip-send-summary"]').text()).toContain('本校 LINE');
    expect(posts()).toHaveLength(1);
  });

  it('requires a new click after the Telegram setting changes even for the same parent', async () => {
    const previous = { ...bill, recipient_snapshot: 'same', recipient_count: 1, delivery_channels: { line: 0, telegram: 1 } };
    const current = { ...previous, delivery_channels: { line: 1, telegram: 0 } };
    const w = await open(previous);
    expect(w.get('[data-testid="slip-send-summary"]').text()).toContain('Telegram');
    global.fetch.mockResolvedValueOnce(ok(current));
    await click(w);
    expect(posts()).toHaveLength(0);
    expect(w.get('[data-testid="slip-send-summary"]').text()).toContain('本校 LINE');
    expect(w.text()).toContain('尚未傳送');
    global.fetch.mockResolvedValueOnce(ok(current)).mockResolvedValueOnce(ok({ total: 1, sent: 1 }));
    await click(w);
    expect(posts()).toHaveLength(1);
    expect(askConfirm).not.toHaveBeenCalled();
  });

  it('keeps a channel error distinct from an unverified binding', async () => {
    const w = await open(bill);
    global.fetch.mockResolvedValueOnce(ok(bill)).mockResolvedValueOnce({
      ok: false, json: async () => ({ code: 'campus_line_unavailable', message: '分校 LINE 尚未設定完成。' }),
    });
    await click(w);
    expect(w.get('[data-testid="slip-action-error"]').text()).toContain('分校 LINE');
    expect(w.find('[data-testid="slip-not-bound"]').exists()).toBe(false);
    expect(posts()).toHaveLength(1);
  });

  it('cannot begin a download while the recipient check is pending, and frees the controls on changed amounts', async () => {
    const w = await open(bill);
    let finish;
    global.fetch.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    await click(w);
    expect(w.get('[data-testid="slip-download"]').attributes('disabled')).toBeDefined();
    finish(ok({ ...bill, remaining: 1000, send_snapshot: 'new' }));
    await flushPromises();
    expect(w.get('[data-testid="slip-download"]').attributes('disabled')).toBeUndefined();
    expect(w.get('[data-testid="slip-send-line"]').attributes('disabled')).toBeUndefined();
    expect(posts()).toHaveLength(0);
  });

  it('ignores a clipboard failure left over from another preview', async () => {
    let fail;
    const write = vi.fn(() => new Promise((_, reject) => { fail = reject; }));
    vi.stubGlobal('ClipboardItem', class {});
    const old = Object.getOwnPropertyDescriptor(navigator, 'clipboard');
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { write } });
    try {
      const w = await open(bill);
      await w.findAll('button').find((b) => b.text().includes('複製圖片')).trigger('click');
      expect(write).toHaveBeenCalledTimes(1);
      await w.setProps({ show: false });
      global.fetch.mockResolvedValueOnce(ok({ ...bill, student_name: '下一張', invoice_id: 13 }));
      await w.setProps({ show: true, invoiceId: 13 });
      await flushPromises();
      fail(new Error('clipboard unavailable'));
      await flushPromises();
      expect(w.text()).toContain('下一張');
      expect(w.text()).not.toContain('複製失敗');
    } finally {
      if (old) Object.defineProperty(navigator, 'clipboard', old);
      else delete navigator.clipboard;
    }
  });
});
