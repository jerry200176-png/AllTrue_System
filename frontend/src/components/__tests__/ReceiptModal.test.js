import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { portalMount } from './portalMount.js';
import { nextTick } from 'vue';
import ReceiptModal from '../ReceiptModal.vue';
import {
  adaptPaymentReportReceipt,
  buildReceiptCopyText,
  paymentReportReceiptUrl,
  parsePositiveReportId,
} from '../../lib/paymentReportReceipt.js';
import { receiptImageBlob } from '../../lib/receiptImage.js';
import { domToBlob } from 'modern-screenshot';

vi.mock('modern-screenshot', () => ({ domToBlob: vi.fn() }));

const mockToken = 'test-token';

const VALID_PNG_BYTES = Uint8Array.from([
  0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a,
  0x00, 0x00, 0x00, 0x0d, 0x49, 0x48, 0x44, 0x52,
  0x00, 0x00, 0x00, 0x01, 0x00, 0x00, 0x00, 0x01,
  0x08, 0x06, 0x00, 0x00, 0x00, 0x1f, 0x15, 0xc4,
  0x89, 0x00, 0x00, 0x00, 0x0d, 0x49, 0x44, 0x41,
  0x54, 0x78, 0x9c, 0x63, 0x60, 0x00, 0x00, 0x00,
  0x02, 0x00, 0x01, 0xe2, 0x21, 0xbc, 0x33, 0x00,
  0x00, 0x00, 0x00, 0x49, 0x45, 0x4e, 0x44, 0xae,
  0x42, 0x60, 0x82,
]);

const SAMPLE = {
  receipt_no: 'R-000123',
  student_name: '王小明',
  campus_name: '大安分校',
  subject: '英文',
  session_count: 8,
  period_start: '2026/07/01',
  period_end: '2026/12/31',
  attended_dates: ['2026/07/03'],
  session_dates: [{ date: '2026/07/03', expected: false }],
  payment_date: '2026/07/13',
  payment_method: 'cash',
  note: '8/23現金繳費收據號碼:016272',
  amount: 12000,
  confirmed_at: '2026/07/13',
  confirmed_by: '主任A',
  schedule_mode: 'count',
  is_backfilled: false,
};

function ok(json) {
  return { ok: true, status: 200, json: () => Promise.resolve(json) };
}
function fail(status, message) {
  return { ok: false, status, json: () => Promise.resolve(message ? { message } : {}) };
}
function pngBlob() {
  return new Blob([VALID_PNG_BYTES], { type: 'image/png' });
}
async function pngEvidence(blob) {
  const bytes = new Uint8Array(await blob.arrayBuffer());
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  return {
    validSignature: bytes.slice(0, 8).every((byte, index) => byte === [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a][index]),
    width: view.getUint32(16),
    height: view.getUint32(20),
    bytes: bytes.length,
  };
}
async function tick() {
  await new Promise((r) => setTimeout(r, 30));
  await nextTick();
}

beforeEach(() => {
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: mockToken }));
  global.fetch = vi.fn();
});

describe('paymentReportReceipt helpers (#1197 closeout)', () => {
  it('parsePositiveReportId rejects null/empty/NaN/non-positive', () => {
    expect(parsePositiveReportId(null)).toBeNull();
    expect(parsePositiveReportId(undefined)).toBeNull();
    expect(parsePositiveReportId('')).toBeNull();
    expect(parsePositiveReportId('abc')).toBeNull();
    expect(parsePositiveReportId(NaN)).toBeNull();
    expect(parsePositiveReportId(0)).toBeNull();
    expect(parsePositiveReportId(-3)).toBeNull();
    expect(parsePositiveReportId(1.5)).toBeNull();
    expect(parsePositiveReportId(777)).toBe(777);
    expect(parsePositiveReportId('42')).toBe(42);
  });

  it('URL helper never builds /receipts or NaN path', () => {
    expect(paymentReportReceiptUrl(123)).toBe('/api/v1/payment-reports/123/receipt');
    expect(() => paymentReportReceiptUrl(null)).toThrow(/invalid_report_id/);
    expect(() => paymentReportReceiptUrl('x')).toThrow(/invalid_report_id/);
    expect(() => paymentReportReceiptUrl(NaN)).toThrow(/invalid_report_id/);
  });

  it('adapter maps real fields only', () => {
    const view = adaptPaymentReportReceipt(SAMPLE, 123);
    expect(view.receipt_number).toBe('R-000123');
    expect(view.content_snapshot.student_name).toBe('王小明');
    expect(view.content_snapshot.campus_name).toBe('大安分校');
    expect(view.content_snapshot.total_amount).toBe(12000);
    expect(view.content_snapshot.license_number).toBeUndefined();
    expect(view.content_snapshot.items[0].description).toBe('英文 · 8 堂 · 堂數制');
  });

  it('uses monthly settlement count and prints each billed lesson detail', () => {
    const view = adaptPaymentReportReceipt({
      ...SAMPLE,
      schedule_mode: 'date',
      period_sessions: 4,
      session_dates: [{
        date: '2026/07/03', start_time: '18:00', end_time: '20:00',
        subject: '英文', lesson: 1, expected: false,
      }],
    }, 123);
    expect(view.content_snapshot.items[0].description).toContain('4 堂');
    const text = buildReceiptCopyText(view.content_snapshot, view.receipt_number);
    expect(text).toContain('第1堂 2026/07/03 18:00–20:00 · 英文');
    expect(text).not.toContain('預計');
  });

  it('builds copy text from the fields visible on the receipt', () => {
    const view = adaptPaymentReportReceipt(SAMPLE, 123);
    const text = buildReceiptCopyText(view.content_snapshot, view.receipt_number);
    expect(text).toContain('電子收據');
    expect(text).toContain('收據號碼：R-000123');
    expect(text).toContain('學生姓名：王小明');
    expect(text).toContain('合計：NT$ 12,000');
    expect(text).toContain('上課日期與時間');
    expect(text).toContain('第1堂 2026/07/03 時間未記錄');
    expect(text).not.toContain('（預計）');
    expect(text).toContain('收款方式：現金');
    expect(text).toContain('備註：8/23現金繳費收據號碼:016272');
  });

  it('keeps each lesson time in the printable image source and copied text, including partial historical records', async () => {
    const api = { ...SAMPLE, session_dates: [
      { date: '2026/07/03', start_time: '00:00:00', end_time: '01:15:00', expected: false },
      { date: '2026/07/03', start_time: '18:45', end_time: '20:00', expected: true },
      { date: '2026/07/04', start_time: '09:00', expected: true },
      { date: '2026/07/05', end_time: '10:00', expected: true },
      { date: '2026/07/06', expected: true },
    ] };
    global.fetch.mockResolvedValueOnce(ok(api));
    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await flushPromises();
    const source = wrapper.get('.receipt-document');
    expect(source.text()).toContain('上課日期與時間');
    const rows = source.findAll('.slip-session-list li');
    expect(rows).toHaveLength(5);
    const text = buildReceiptCopyText(adaptPaymentReportReceipt(api, 123).content_snapshot);
    ['00:00–01:15', '18:45–20:00', '09:00 起', '至 10:00', '時間未記錄'].forEach((time, i) => {
      expect(rows[i].get('.slip-session-time').text()).toBe(time);
      expect(rows[i].get('.slip-status').text()).toBe(i ? '預計' : '已到課');
      expect(rows[i].get('.slip-session-subject').text()).toBe('英文');
      expect(text).toContain(`第${i + 1}堂 ${api.session_dates[i].date} ${time} · 英文${i ? '（預計）' : ''}`);
    });
    wrapper.unmount();
  });

  it('copies later lessons and keeps a date-only legacy record without guessing its time', () => {
    const session_dates = Array.from({ length: 17 }, (_, i) => ({
      date: `2026/07/${i + 10}`, start_time: '15:10', end_time: '16:40',
    }));
    expect(buildReceiptCopyText({ session_dates })).toContain('第17堂 2026/07/26 15:10–16:40');
    const legacy = adaptPaymentReportReceipt({ attended_dates: ['2026/07/03'] }, 123);
    expect(buildReceiptCopyText(legacy.content_snapshot)).toContain('第1堂 2026/07/03 時間未記錄');
  });

  it('prints every lesson inside the receipt itself, including lessons after the 40th', async () => {
    const session_dates = Array.from({ length: 41 }, (_, i) => ({
      date: '2026/09/10', start_time: i < 40 ? '08:30' : '18:45', end_time: i < 40 ? '10:00' : '20:15', expected: i === 40,
    }));
    global.fetch.mockResolvedValueOnce(ok({ ...SAMPLE, session_dates }));
    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await flushPromises();
    const document = wrapper.get('.receipt-document');
    expect(document.text()).toContain(SAMPLE.student_name);
    expect(document.text()).toContain('12,000');
    const rows = document.findAll('.slip-session-list li');
    expect(rows).toHaveLength(41);
    expect(rows[40].text()).toContain('18:45–20:15');
    expect(rows[40].text()).toContain('預計');
    expect(wrapper.find('[data-testid="receipt-mobile-summary"], [data-testid="receipt-lesson-list"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('查看上課時間');
    wrapper.unmount();
  });

  it('renders all eight expected sessions as 預計 in every receipt output', async () => {
    const eightExpectedSessions = Array.from({ length: 8 }, (_, index) => ({
      date: `2026/09/${String(index + 3).padStart(2, '0')}`,
      expected: true,
    }));
    const api = {
      ...SAMPLE,
      receipt_no: 'R-001622',
      attended_dates: [],
      session_dates: eightExpectedSessions,
    };
    global.fetch.mockResolvedValueOnce(ok(api));

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 1622 } });
    await tick();

    const renderedText = wrapper.find('.slip-session-list').text();
    expect(renderedText.match(/預計/g)).toHaveLength(8);
    expect(renderedText).not.toContain('尚未上');

    const view = adaptPaymentReportReceipt(api, 1622);
    const copiedText = buildReceiptCopyText(view.content_snapshot, view.receipt_number);
    expect(copiedText.match(/（預計）/g)).toHaveLength(8);
    expect(copiedText).not.toContain('尚未上');
  });

  it('receipt line names trial and tutoring', () => {
    const trial = adaptPaymentReportReceipt({ ...SAMPLE, class_type: 'trial', session_count: 1, amount: 0 }, 1);
    expect(trial.content_snapshot.items[0].description).toContain('試聽');
    const tutor = adaptPaymentReportReceipt({ ...SAMPLE, class_type: 'tutoring', amount: 0 }, 2);
    expect(tutor.content_snapshot.items[0].description).toContain('輔導');
  });
});

describe('#4148 latest receipt selection', () => {
  let wrapper;
  afterEach(() => { wrapper?.unmount(); wrapper = null; });
  const held = () => {
    let resolve;
    const promise = new Promise(r => { resolve = r; });
    return { promise, resolve };
  };
  const synthetic = (name, note = '') => ({ ...SAMPLE, student_name: name, amount: 1000, note });
  async function switchToB({ jsonSlow = false, sameId = false } = {}) {
    const a = held(); const b = held();
    global.fetch.mockImplementationOnce(() => jsonSlow ? Promise.resolve({ ok: true, status: 200, json: () => a.promise }) : a.promise).mockImplementationOnce(() => b.promise);
    wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 801 } });
    await flushPromises();
    await wrapper.setProps({ show: false });
    await wrapper.setProps({ show: true, reportId: sameId ? 801 : 802 });
    await flushPromises();
    return { a, b };
  }

  it.each(['success', 'forbidden'])('retains B when closed A finishes late: %s', async outcome => {
    const { a, b } = await switchToB();
    b.resolve(ok(synthetic('合成學生B'))); await flushPromises();
    expect(wrapper.text()).toContain('合成學生B');
    a.resolve(outcome === 'success' ? ok(synthetic('合成學生A')) : fail(403)); await flushPromises();
    expect(wrapper.text()).toContain('合成學生B');
    expect(wrapper.text()).not.toContain('合成學生A');
    expect(wrapper.find('.receipt-error').exists()).toBe(false);
  });

  it('ignores an old JSON body that completes after B has loaded', async () => {
    const { a, b } = await switchToB({ jsonSlow: true });
    b.resolve(ok(synthetic('合成學生B'))); await flushPromises();
    a.resolve(synthetic('合成學生A')); await flushPromises();
    expect(wrapper.text()).toContain('合成學生B');
    expect(wrapper.text()).not.toContain('合成學生A');
  });

  it('invalidates the prior intent even when the same report is reopened', async () => {
    const { a, b } = await switchToB({ sameId: true });
    b.resolve(ok(synthetic('合成學生', '最新合成備註'))); await flushPromises();
    a.resolve(ok(synthetic('合成學生', '舊合成備註'))); await flushPromises();
    expect(wrapper.text()).toContain('最新合成備註');
    expect(wrapper.text()).not.toContain('舊合成備註');
  });

  it('keeps the current loading state when the cancelled earlier request finishes', async () => {
    const { a, b } = await switchToB();
    a.resolve(ok(synthetic('合成學生A'))); await flushPromises();
    expect(wrapper.find('.receipt-loading').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('合成學生A');
    b.resolve(ok(synthetic('合成學生B'))); await flushPromises();
    expect(wrapper.text()).toContain('合成學生B');
  });

  it('preserves a current failure when an older successful document arrives', async () => {
    const { a, b } = await switchToB();
    b.resolve(fail(403)); await flushPromises();
    expect(wrapper.find('.receipt-error').exists()).toBe(true);
    a.resolve(ok(synthetic('合成學生A'))); await flushPromises();
    expect(wrapper.find('.receipt-error').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('合成學生A');
  });
});

describe('ReceiptModal payment-reports contract', () => {
  it('renders nothing when show is false', () => {
    portalMount(ReceiptModal, { props: { show: false, reportId: 1 } });
    expect(global.fetch).not.toHaveBeenCalled();
  });

  it('takes focus, closes on Escape, and returns focus when closed (#398/#405)', async () => {
    global.fetch.mockResolvedValue(ok(SAMPLE));
    const opener = document.createElement('button');
    document.body.appendChild(opener);
    opener.focus();

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 456 }, attachTo: document.body });
    await tick();
    const panel = wrapper.find('[data-testid="receipt-modal-panel"]');
    expect(panel.attributes('role')).toBe('dialog');
    expect(document.activeElement).toBe(panel.element);

    await panel.trigger('keydown', { key: 'Escape' });
    expect(wrapper.emitted('close')).toHaveLength(1);

    await wrapper.setProps({ show: false });
    await tick();
    expect(document.activeElement).toBe(opener);

    opener.remove();
  });

  it('falls back to returnFocusTo when the opener was removed while the receipt was open', async () => {
    global.fetch.mockResolvedValue(ok(SAMPLE));
    const ledger = document.createElement('div');
    ledger.tabIndex = -1;
    const card = document.createElement('button');
    document.body.append(ledger, card);
    card.focus();

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 456, returnFocusTo: ledger }, attachTo: document.body });
    await tick();
    card.remove(); // the ledger reloads and redraws its cards after 確認入帳
    await wrapper.setProps({ show: false });
    await tick();
    expect(document.activeElement).toBe(ledger);

    ledger.remove();
  });

  it('loads only GET /api/v1/payment-reports/{id}/receipt', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    portalMount(ReceiptModal, { props: { show: true, reportId: 456 } });
    await tick();
    expect(global.fetch).toHaveBeenCalledTimes(1);
    expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/payment-reports/456/receipt');
  });

  it('invalid reportId fail-fast: no fetch, no NaN URL', async () => {
    for (const bad of [null, undefined, 0, -1, NaN]) {
      global.fetch.mockClear();
      const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: bad } });
      await tick();
      expect(global.fetch).not.toHaveBeenCalled();
      expect(wrapper.text()).toContain('缺少核帳紀錄編號');
      expect(wrapper.text()).not.toContain('NaN');
      wrapper.unmount();
    }
  });

  it('success rendering shows key fields and 電子收據 title', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();
    const text = wrapper.text();
    expect(wrapper.find('.slip-doc-title').text()).toBe('電子收據');
    expect(text).toContain('R-000123');
    expect(text).toContain('王小明');
    expect(text).toContain('大安分校');
    expect(text).toContain('NT$ 12,000');
    expect(text).toContain('2026/07/13');
    expect(text).toContain('現金');
  });

  it('copies the receipt text without another API request', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();

    await wrapper.find('[data-testid="copy-receipt-text"]').trigger('click');
    await tick();
    expect(writeText).toHaveBeenCalledTimes(1);
    expect(writeText.mock.calls[0][0]).toContain('收據號碼：R-000123');
    expect(wrapper.text()).toContain('已複製');
    expect(global.fetch).toHaveBeenCalledTimes(1);
  });

  it('copies a rendered PNG image for LINE or other image-capable chat apps', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    const write = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { write } });
    Object.defineProperty(window, 'ClipboardItem', {
      configurable: true,
      value: class ClipboardItemMock {
        constructor(items) { this.items = items; }
      },
    });
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:receipt');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    domToBlob.mockResolvedValue(pngBlob());

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();
    await wrapper.find('[data-testid="copy-receipt-image"]').trigger('click');
    await tick();

    expect(write).toHaveBeenCalledTimes(1);
    const imageBlob = write.mock.calls[0][0][0].items['image/png'];
    const evidence = await pngEvidence(imageBlob);
    expect(imageBlob.type).toBe('image/png');
    expect(evidence).toMatchObject({ validSignature: true, width: 1, height: 1 });
    expect(evidence.bytes).toBeGreaterThan(0);
    expect(wrapper.text()).toContain('已複製圖片');
  });

  it('uses the same canonical PNG generator for a valid download with Traditional Chinese content', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    const generatedBlobs = [];
    vi.spyOn(URL, 'createObjectURL').mockImplementation((blob) => {
      generatedBlobs.push(blob);
      return `blob:receipt-${generatedBlobs.length}`;
    });
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    domToBlob.mockResolvedValue(pngBlob());
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();
    await wrapper.find('[data-testid="download-receipt-image"]').trigger('click');
    await tick();

    const downloadedPng = generatedBlobs.at(-1);
    const evidence = await pngEvidence(downloadedPng);
    expect(click).toHaveBeenCalled();
    expect(downloadedPng.type).toBe('image/png');
    expect(evidence).toMatchObject({ validSignature: true, width: 1, height: 1 });
    expect(wrapper.text()).toContain('電子收據');
    expect(wrapper.text()).toContain('王小明');
  });

  it('reports image generation failure without silently copying text', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    const write = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { write } });
    Object.defineProperty(window, 'ClipboardItem', { configurable: true, value: class ClipboardItemMock {} });
    domToBlob.mockRejectedValue(new Error('decode failed'));
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:receipt');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();
    await wrapper.find('[data-testid="copy-receipt-image"]').trigger('click');
    await tick();

    expect(write).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain('複製圖片失敗');
    expect(wrapper.text()).not.toContain('已複製文字');
  });

  it('captures the rendered receipt document without fetching web fonts', async () => {
    global.fetch.mockResolvedValueOnce(ok({ ...SAMPLE, session_dates: [
      { date: '2026/07/03', start_time: '23:30:00', end_time: '00:00:00', subject: '高中英文閱讀與寫作加強課程' },
      { date: '2026/07/04', start_time: '8:05', end_time: '9:25', subject: '數學', expected: true },
    ] }));
    domToBlob.mockResolvedValue(pngBlob());

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();
    const source = wrapper.find('.receipt-document').element;
    const blob = await receiptImageBlob({ source });

    expect(blob.type).toBe('image/png');
    expect(domToBlob).toHaveBeenCalledWith(source, expect.objectContaining({ font: false, type: 'image/png' }));
    expect([...source.querySelectorAll('.slip-session-subject')].map(el => el.textContent)).toEqual(['高中英文閱讀與寫作加強課程', '數學']);
    expect([...source.querySelectorAll('.slip-session-time')].map(el => el.textContent)).toEqual(['23:30–00:00', '08:05–09:25']);
    vi.spyOn(source, 'getBoundingClientRect').mockReturnValue({ height: 8192 });
    await receiptImageBlob({ source });
    expect(domToBlob).toHaveBeenLastCalledWith(source, expect.objectContaining({ scale: 1 }));
    await expect(receiptImageBlob({ source: null })).rejects.toMatchObject({ code: 'RECEIPT_NOT_READY' });
  });

  it('classifies 403/404/422 without generic 請求失敗', async () => {
    global.fetch.mockResolvedValueOnce(fail(404));
    let w = portalMount(ReceiptModal, { props: { show: true, reportId: 9 } });
    await tick();
    expect(w.text()).toContain('找不到這筆核帳紀錄');
    expect(w.text()).not.toContain('請求失敗（404）');
    w.unmount();

    global.fetch.mockResolvedValueOnce(fail(403, 'Forbidden'));
    w = portalMount(ReceiptModal, { props: { show: true, reportId: 1 } });
    await tick();
    expect(w.text()).toContain('Forbidden');
    w.unmount();

    global.fetch.mockResolvedValueOnce(fail(422, '尚未核帳確認，無法產生收據'));
    w = portalMount(ReceiptModal, { props: { show: true, reportId: 1 } });
    await tick();
    expect(w.text()).toContain('尚未核帳確認');
  });

  it('a failed load offers 再試一次 inside the dialog and loads the same receipt again', async () => {
    global.fetch.mockResolvedValueOnce(fail(500)).mockResolvedValueOnce(ok(SAMPLE));
    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 55 } });
    await tick();
    expect(wrapper.find('.receipt-error').exists()).toBe(true);
    expect(wrapper.find('[data-testid="copy-receipt-text"]').exists()).toBe(false);
    await wrapper.find('[data-testid="receipt-retry"]').trigger('click');
    await tick();
    expect(global.fetch.mock.calls.map((c) => c[0])).toEqual([
      '/api/v1/payment-reports/55/receipt',
      '/api/v1/payment-reports/55/receipt',
    ]);
    expect(wrapper.find('.receipt-error').exists()).toBe(false);
    expect(wrapper.text()).toContain('王小明');
  });

  it('uses reportId even if extraneous receiptId/paymentId props present', async () => {
    global.fetch.mockResolvedValueOnce(ok(SAMPLE));
    portalMount(ReceiptModal, { props: { show: true, reportId: 777, receiptId: 888, paymentId: 999 } });
    await tick();
    expect(global.fetch.mock.calls[0][0]).toBe('/api/v1/payment-reports/777/receipt');
  });

  it('switching reportId clears previous receipt before loading next', async () => {
    const second = { ...SAMPLE, receipt_no: 'R-000999', student_name: '另一位' };
    global.fetch
      .mockResolvedValueOnce(ok(SAMPLE))
      .mockResolvedValueOnce(ok(second));

    const wrapper = portalMount(ReceiptModal, { props: { show: true, reportId: 123 } });
    await tick();
    expect(wrapper.text()).toContain('王小明');
    expect(wrapper.text()).toContain('R-000123');

    await wrapper.setProps({ reportId: 999 });
    await tick();
    expect(wrapper.text()).toContain('另一位');
    expect(wrapper.text()).toContain('R-000999');
    expect(wrapper.text()).not.toContain('王小明');
    expect(global.fetch.mock.calls.map((c) => c[0])).toEqual([
      '/api/v1/payment-reports/123/receipt',
      '/api/v1/payment-reports/999/receipt',
    ]);
  });
});
