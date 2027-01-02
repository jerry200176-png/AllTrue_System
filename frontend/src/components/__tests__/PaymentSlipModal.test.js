import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { KeepAlive, h, ref } from 'vue';
import { portalMount } from './portalMount.js';
import PaymentSlipModal from '../PaymentSlipModal.vue';
import { domToBlob } from 'modern-screenshot';
import { askConfirm } from '../../composables/useConfirmDialog';
import { clearUiBreadcrumbs } from '../../lib/recentApiFailures';

vi.mock('modern-screenshot', () => ({ domToBlob: vi.fn() }));
vi.mock('../../composables/useConfirmDialog', () => {
  const askConfirm = vi.fn(async () => true);
  return { askConfirm, useScopedConfirm: () => () => ({ ask: askConfirm }) };
});

const ok = (body) => ({ ok: true, json: async () => body });
const INVOICE = {
  invoice_id: 1623, student_name: '王小明', campus_name: '木柵分校', status: 'partial',
  remaining: 3600, total_amount: 6600, paid_amount: 3000, due_date: '2026-08-28', issue_date: '2026-08-15',
  items: [{ description: '數學月結費用', amount: 6600, period_start: '2026-08-15', period_end: '2026-09-13' }],
  sessions: [{ date: '2026-08-04', start_time: '18:00', end_time: '20:00', status: 'attended' }],
};
const TUITION = {
  student_class_id: 9, student_name: '王小明', subject: '英文', schedule_mode: 'count',
  remaining_sessions: 3, estimated_amount: 4500, sessions: [{ date: '2026-09-02', status: 'scheduled' }],
};

describe('PaymentSlipModal', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    domToBlob.mockReset();
    domToBlob.mockResolvedValue(new Blob(['png'], { type: 'image/png' }));
    global.fetch = vi.fn();
    Object.defineProperty(document, 'fonts', { configurable: true, value: { ready: Promise.resolve() } });
  });
  afterEach(() => localStorage.removeItem('alltrue_session'));

  it('renders an invoice slip and downloads the captured PNG', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:slip');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();

    expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/invoices/1623/slip-data');
    expect(wrapper.text()).toContain('尚欠金額');
    expect(wrapper.text()).toContain('NT$ 3,600');
    expect(wrapper.text()).toContain('2026/08/04（二）');

    await wrapper.find('[data-testid="slip-download"]').trigger('click');
    await flushPromises();
    expect(domToBlob).toHaveBeenLastCalledWith(wrapper.find('.slip').element, expect.objectContaining({ font: false }));
    expect(click).toHaveBeenCalled();
  });

  it.each(['success', 'failure'])('ignores an old download %s while a new preview warms up', async (result) => {
    const oldDownload = Promise.withResolvers();
    const newWarmUp = Promise.withResolvers();
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    global.fetch.mockResolvedValueOnce(ok(INVOICE))
      .mockResolvedValueOnce(ok({ ...INVOICE, invoice_id: 1700, student_name: '新學生' }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    domToBlob.mockReturnValueOnce(oldDownload.promise).mockReturnValueOnce(newWarmUp.promise);
    await wrapper.get('[data-testid="slip-download"]').trigger('click');
    await flushPromises();
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, invoiceId: 1700 });
    await flushPromises();
    expect(wrapper.text()).toContain('新學生');
    expect(wrapper.get('[data-testid="slip-download"]').attributes('disabled')).toBeDefined();
    if (result === 'success') oldDownload.resolve(new Blob(['old']));
    else oldDownload.reject(new Error('old capture failed'));
    await flushPromises();
    expect(click).not.toHaveBeenCalled();
    expect(wrapper.find('[data-testid="slip-action-error"]').exists()).toBe(false);
    expect(wrapper.get('[data-testid="slip-download"]').attributes('disabled')).toBeDefined();
    newWarmUp.resolve(new Blob(['new']));
    await flushPromises();
    expect(wrapper.get('[data-testid="slip-download"]').attributes('disabled')).toBeUndefined();
  });

  it('closes a pending preview on KeepAlive deactivation and loads only when manually reopened', async () => {
    const oldLoad = Promise.withResolvers();
    global.fetch.mockReturnValueOnce(oldLoad.promise)
      .mockResolvedValueOnce(ok({ ...INVOICE, invoice_id: 1700, student_name: '新學生' }));
    const active = ref(true);
    const open = ref(true);
    const invoice = ref(1623);
    const wrapper = portalMount({ setup: () => () => h(KeepAlive, null, () => active.value
      ? h(PaymentSlipModal, { show: open.value, invoiceId: invoice.value, onClose: () => { open.value = false; } })
      : null) });
    await flushPromises();
    expect(wrapper.find('[data-testid="slip-loading"]').exists()).toBe(true);
    active.value = false;
    await flushPromises();
    active.value = true;
    await flushPromises();
    oldLoad.resolve(ok(INVOICE));
    await flushPromises();
    expect(wrapper.find('[data-testid="slip-modal-panel"]').exists()).toBe(false);
    expect(global.fetch).toHaveBeenCalledTimes(1);
    invoice.value = 1700;
    open.value = true;
    await flushPromises();
    expect(wrapper.text()).toContain('新學生');
    expect(wrapper.find('[data-testid="slip-loading"]').exists()).toBe(false);
    expect(global.fetch).toHaveBeenCalledTimes(2);
  });

  it.each([
    [{ invoiceId: 1623 }, INVOICE, '/api/v1/invoices/1623/slip-data'],
    [{ studentClassId: 9 }, TUITION, '/api/v1/alerts/tuition-slip/9'],
  ])('keeps the staff QR outside the document and refreshes without sending for %o', async (target, data, url) => {
    global.fetch.mockResolvedValueOnce(ok({ ...data, parent_line_bound: 0, line_pairing_student: { id: 81, branch_id: 2 } }))
      .mockResolvedValueOnce(ok({ ...data, parent_line_bound: 1 }));
    const wrapper = portalMount(PaymentSlipModal, {
      props: { show: true, ...target },
      global: { stubs: { LinePairingDialog: { props: ['student'], emits: ['close'], template: '<button data-testid="test-finish" @click="$emit(\'close\')">{{ student.id }}</button>' } } },
    });
    await flushPromises();
    expect(wrapper.find('.slip').text()).not.toContain('綁定');
    expect(wrapper.find('[data-testid="line-binding-state"]').text()).toBe('LINE 未綁定');
    expect(global.fetch).toHaveBeenCalledTimes(1);
    await wrapper.find('[data-testid="line-binding-issue"]').trigger('click');
    expect(wrapper.find('[data-testid="test-finish"]').text()).toBe('81');
    await wrapper.find('[data-testid="test-finish"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="line-binding-state"]').text()).toBe('LINE 已綁定');
    expect(wrapper.find('[data-testid="line-binding-issue"]').exists()).toBe(false);
    expect(global.fetch.mock.calls.map(([input]) => input)).toEqual([url, url]);
    expect(askConfirm).not.toHaveBeenCalled();
  });

  it('ignores the issue action on a slip from a different account before the storage event arrives', async () => {
    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, parent_line_bound: 0, line_pairing_student: { id: 81, branch_id: 2 } }));
    const wrapper = portalMount(PaymentSlipModal, {
      props: { show: true, invoiceId: 1623 },
      global: { stubs: { LinePairingDialog: { template: '<span data-testid="test-pairing"></span>' } } },
    });
    await flushPromises();
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 79, role: 'director' } }));
    await wrapper.find('[data-testid="line-binding-issue"]').trigger('click');
    expect(wrapper.find('[data-testid="test-pairing"]').exists()).toBe(false);
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true });
    expect(global.fetch).toHaveBeenCalledTimes(1);
  });

  it.each(['account', 'campus'])('checks the %s after asking permission and before sending a slip', async (change) => {
    global.fetch.mockResolvedValue(ok(INVOICE));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    askConfirm.mockImplementationOnce(async () => {
      if (change === 'campus') clearUiBreadcrumbs();
      else localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 79, role: 'director' } }));
      return true;
    });
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(global.fetch).toHaveBeenCalledTimes(1);
  });

  it.each(['new invoice', 'reopen', 'new campus'])('loads the requested slip without accepting the late first slip (%s)', async (change) => {
    let finish;
    global.fetch.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }))
      .mockResolvedValueOnce(ok({ ...INVOICE, student_name: '新學生', parent_line_bound: 0, line_pairing_student: { id: 9 } }));
    const invoiceId = change === 'new invoice' ? 5 : 1623;
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId } });
    await flushPromises();
    if (change === 'new campus') clearUiBreadcrumbs();
    if (change !== 'new invoice') await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, invoiceId: 1623 });
    await flushPromises();
    expect(wrapper.text()).toContain('新學生');
    finish(ok({ ...INVOICE, parent_line_bound: 0, line_pairing_student: { id: 8, branch_id: 7 } }));
    await flushPromises();
    expect(wrapper.text()).toContain('新學生');
    expect(wrapper.find('[data-testid="line-binding-issue"]').exists()).toBe(false);
    expect(global.fetch).toHaveBeenCalledTimes(2);
  });

  it('clears an open slip and its pairing dialog when the campus changes', async () => {
    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, parent_line_bound: 0, line_pairing_student: { id: 81, branch_id: 2 } }))
      .mockResolvedValueOnce(ok({ ...INVOICE, invoice_id: 1700, student_name: '新學生', parent_line_bound: 0,
        line_pairing_student: { id: 82, branch_id: 3 } }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 },
      global: { stubs: { LinePairingDialog: { template: '<span data-testid="test-pairing"></span>' } } } });
    await flushPromises();
    await wrapper.get('[data-testid="line-binding-issue"]').trigger('click');
    expect(wrapper.find('[data-testid="test-pairing"]').exists()).toBe(true);
    clearUiBreadcrumbs();
    await flushPromises();
    expect(wrapper.find('.slip').exists()).toBe(false);
    expect(wrapper.find('[data-testid="test-pairing"]').exists()).toBe(false);
    expect(global.fetch).toHaveBeenCalledTimes(1);
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, invoiceId: 1700 });
    await flushPromises();
    expect(wrapper.text()).toContain('新學生');
    expect(wrapper.find('[data-testid="line-binding-issue"]').exists()).toBe(true);
    expect(global.fetch.mock.calls.map(([url]) => url)).toEqual(['/api/v1/invoices/1623/slip-data', '/api/v1/invoices/1700/slip-data']);
  });

  it('#6425: an issued bill can be sent to parents; the server reply is shown, and its refusal too', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();

    domToBlob.mockResolvedValue(new Blob(['jpg'], { type: 'image/jpeg' }));
    global.fetch.mockResolvedValueOnce(ok(INVOICE)); // look again before sending (#6537)
    global.fetch.mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    const [url, init] = global.fetch.mock.calls.at(-1);
    expect(url).toBe('/api/v1/invoices/1623/send-to-parents');
    expect(init.method).toBe('POST');
    // The client supplies the picture it shows and no text: the amounts in the message are the server's.
    expect([...init.body.keys()]).toEqual(['image']);
    expect(init.body.get('image').type).toBe('image/jpeg');
    expect(domToBlob).toHaveBeenLastCalledWith(wrapper.find('.slip').element, expect.objectContaining({ type: 'image/jpeg', scale: 2 }));
    expect(wrapper.find('[data-testid="slip-sent-notice"]').text()).toContain('已傳給 1 位家長');

    expect(wrapper.get('[data-testid="slip-send-line"]').element.disabled).toBe(true);
    await wrapper.setProps({ show: false });
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    await wrapper.setProps({ show: true });
    await flushPromises();
    global.fetch.mockResolvedValueOnce(ok(INVOICE)); // look again before sending (#6537)
    global.fetch.mockResolvedValueOnce({ ok: false, json: async () => ({ message: '這位學生還沒有綁定家長的 LINE，請改用「複製文字」。' }) });
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="slip-action-error"]').text()).toContain('還沒有綁定家長的 LINE');
    expect(wrapper.find('[data-testid="slip-sent-notice"]').exists()).toBe(false);
  });

  it('#6425: a reply that arrives after the dialog moved to another bill is not shown on that bill', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();

    global.fetch.mockResolvedValueOnce(ok(INVOICE)); // look again before sending (#6537)
    let reply;
    global.fetch.mockReturnValueOnce(new Promise((resolve) => { reply = resolve; }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();

    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, invoice_id: 1700 }));
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, invoiceId: 1700 });
    await flushPromises();
    reply(ok({ sent: 1, total: 1 }));
    await flushPromises();

    expect(wrapper.find('[data-testid="slip-sent-notice"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="slip-send-line"]').attributes('disabled')).toBeUndefined();
  });

  it('#6425: a slip too big for LINE is rendered smaller, and never sent when it still does not fit', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    const big = new Blob([new Uint8Array(1000 * 1000 + 1)], { type: 'image/jpeg' });

        global.fetch.mockResolvedValueOnce(ok(INVOICE)); // look again before sending (#6537)
    domToBlob.mockResolvedValueOnce(big).mockResolvedValueOnce(new Blob(['ok'], { type: 'image/jpeg' }));
    global.fetch.mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(domToBlob).toHaveBeenLastCalledWith(expect.anything(), expect.objectContaining({ scale: 1.5 }));
    expect(global.fetch.mock.calls.at(-1)[1].body.get('image').size).toBe(2);

    const sends = () => global.fetch.mock.calls.filter(([url]) => String(url).includes('send-to-parents')).length;
    const before = sends();
    expect(wrapper.get('[data-testid="slip-send-line"]').element.disabled).toBe(true);
    await wrapper.setProps({ show: false });
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    await wrapper.setProps({ show: true });
    await flushPromises();
    global.fetch.mockResolvedValueOnce(ok(INVOICE)); // look again before sending (#6537)
    domToBlob.mockResolvedValue(big);
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(sends()).toBe(before);
    expect(wrapper.find('[data-testid="slip-action-error"]').text()).toContain('圖片太大');
  });

  it('#6425: nothing is sent when the dialog moved to another bill while the picture was being drawn', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();

    global.fetch.mockResolvedValueOnce(ok(INVOICE)); // look again before sending (#6537)
    let drawn;
    domToBlob.mockReturnValueOnce(new Promise((resolve) => { drawn = resolve; }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();

    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, invoice_id: 1700 }));
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, invoiceId: 1700 });
    await flushPromises();
    drawn(new Blob(['jpg'], { type: 'image/jpeg' }));
    await flushPromises();

    expect(global.fetch.mock.calls.some(([url]) => String(url).includes('send-to-parents'))).toBe(false);
  });

  it('#6537: a warm-up left over from the previous bill does not free the buttons of the next one', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    let warmed;
    domToBlob.mockReturnValueOnce(new Promise((resolve) => { warmed = resolve; }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    expect(wrapper.find('[data-testid="slip-send-line"]').attributes('disabled')).toBeDefined();

    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, invoice_id: 1700 }));
    domToBlob.mockReturnValueOnce(new Promise(() => {})); // the new bill's own warm-up never finishes
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, invoiceId: 1700 });
    await flushPromises();
    warmed(new Blob(['png'], { type: 'image/png' })); // the old one ends late
    await flushPromises();

    expect(wrapper.find('[data-testid="slip-send-line"]').attributes('disabled')).toBeDefined();
  });

  it('#6537: when the amounts moved since the dialog opened, nothing is sent and the screen shows the new amounts', async () => {
    global.fetch.mockResolvedValueOnce(ok(INVOICE));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    expect(wrapper.text()).toContain('NT$ 3,600');

    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, paid_amount: 4000, remaining: 2600 }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();

    expect(global.fetch.mock.calls.some(([url]) => String(url).includes('send-to-parents'))).toBe(false);
    expect(wrapper.find('[data-testid="slip-action-error"]').text()).toContain('金額剛剛有變動');
    expect(wrapper.text()).toContain('NT$ 2,600');

    // The button is free again, and a second press sends the bill as it now stands.
    expect(wrapper.find('[data-testid="slip-send-line"]').attributes('disabled')).toBeUndefined();
    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, paid_amount: 4000, remaining: 2600 }));
    global.fetch.mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(global.fetch.mock.calls.filter(([url]) => String(url).includes('send-to-parents')).length).toBe(1);
    expect(wrapper.find('[data-testid="slip-sent-notice"]').text()).toContain('已傳給 1 位家長');
  });

  it('#6573: a slip with no bill yet is sent by its course, with the snapshot the server gave', async () => {
    const slip = { ...TUITION, parent_line_bound: 1, send_snapshot: 'abc' };
    global.fetch.mockResolvedValueOnce(ok(slip)).mockResolvedValueOnce(ok(slip)).mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    domToBlob.mockResolvedValue(new Blob(['x'], { type: 'image/jpeg' }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, studentClassId: 9 } });
    await flushPromises();
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(global.fetch.mock.calls.at(-1)[0]).toBe('/api/v1/alerts/tuition-slip/9/send-to-parents');
    expect(global.fetch.mock.calls.at(-1)[1].body.get('snapshot')).toBe('abc');
    expect(wrapper.find('[data-testid="slip-sent-notice"]').text()).toContain('已傳給 1 位家長');
  });

  it('#6573: the server says the slip changed: nothing more is sent, the new amount is shown, the button is free', async () => {
    const slip = { ...TUITION, parent_line_bound: 1, send_snapshot: 'abc' };
    global.fetch.mockResolvedValueOnce(ok(slip)).mockResolvedValueOnce(ok(slip))
      .mockResolvedValueOnce({ ok: false, json: async () => ({ code: 'slip_changed', message: 'x' }) })
      .mockResolvedValueOnce(ok({ ...slip, estimated_amount: 3000, send_snapshot: 'def' }));
    domToBlob.mockResolvedValue(new Blob(['x'], { type: 'image/jpeg' }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, studentClassId: 9 } });
    await flushPromises();
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="slip-action-error"]').text()).toContain('金額剛剛有變動');
    expect(wrapper.text()).toContain('NT$ 3,000');
    expect(wrapper.find('[data-testid="slip-send-line"]').attributes('disabled')).toBeUndefined();
  });

  it('#6573: a course that already has a bill shows that bill first, then sends it as the bill', async () => {
    global.fetch.mockResolvedValueOnce(ok({ ...TUITION, parent_line_bound: 1, payable_status: 'invoiced', payable_amount: 6600, payable_invoice_id: 1623 }))
      .mockResolvedValueOnce(ok({ ...INVOICE, parent_line_bound: 1, send_snapshot: 'bill' }));
    domToBlob.mockResolvedValue(new Blob(['x'], { type: 'image/jpeg' }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, studentClassId: 9 } });
    await flushPromises();
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(global.fetch.mock.calls.some(([url]) => String(url).includes('send-to-parents'))).toBe(false);
    expect(wrapper.find('[data-testid="slip-action-error"]').text()).toContain('已換成那張帳單');
    expect(wrapper.text()).toContain('帳單編號 #1623');

    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, parent_line_bound: 1, send_snapshot: 'bill' })).mockResolvedValueOnce(ok({ sent: 1, total: 1 }));
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(global.fetch.mock.calls.at(-1)[0]).toBe('/api/v1/invoices/1623/send-to-parents');
    expect(global.fetch.mock.calls.at(-1)[1].body.get('snapshot')).toBe('bill');
  });

  it('#6573: with no bound parent the button stays, says why, and nothing is asked or sent', async () => {
    global.fetch.mockResolvedValueOnce(ok({ ...INVOICE, parent_line_bound: 0 }));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, invoiceId: 1623 } });
    await flushPromises();
    askConfirm.mockClear();
    await wrapper.find('[data-testid="slip-send-line"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="slip-not-bound"]').text()).toContain('核對本校的家長綁定與通知設定');
    expect(askConfirm).not.toHaveBeenCalled();
    expect(global.fetch).toHaveBeenCalledTimes(1);
  });

  it('renders a count-mode tuition notice as 課程明細', async () => {
    global.fetch.mockResolvedValueOnce(ok(TUITION));
    const wrapper = portalMount(PaymentSlipModal, { props: { show: true, studentClassId: 9 } });
    await flushPromises();

    expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/alerts/tuition-slip/9');
    expect(wrapper.text()).toContain('預估金額（尚無帳單）');
    expect(wrapper.text()).toContain('課程明細');
    expect(wrapper.text()).toContain('剩餘 3 堂');
  });
});
