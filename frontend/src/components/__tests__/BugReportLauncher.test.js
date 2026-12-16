import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { flushPromises, mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import BugReportLauncher from '../BugReportLauncher.vue';
import {
  extractImageFiles,
  MAX_BUG_ATTACHMENT_BYTES,
  namePastedImage,
  validateBugAttachments,
} from '../../lib/bugReportAttachments';
import { submitBugReport, fetchOpenReportsOnPage } from '../../lib/bugReportsApi';
import { registerPageDiagnostics } from '../../lib/pageDiagnostics';
import * as diagnostics from '../../lib/recentApiFailures';

vi.mock('../../lib/bugReportsApi', () => ({
  submitBugReport: vi.fn(() => Promise.resolve({ id: 1, attachment_errors: 0 })),
  fetchOpenReportsOnPage: vi.fn(() => Promise.resolve([])),
}));

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../BugReportLauncher.vue'), 'utf8');

let previewCounter = 0;

function makeFile(name = 'capture.png', type = 'image/png', size = 10) {
  return new File([new Uint8Array(size)], name, { type });
}

function makeTransfer(files = [], items = null) {
  return {
    files,
    items: items || files.map((file) => ({
      kind: 'file',
      type: file.type,
      getAsFile: () => file,
    })),
    types: files.length ? ['Files'] : [],
  };
}

function makeEvent(type, dataTransfer) {
  const event = new Event(type, { bubbles: true, cancelable: true });
  Object.defineProperty(event, type === 'paste' ? 'clipboardData' : 'dataTransfer', {
    value: dataTransfer,
  });
  return event;
}

async function openLauncher(props = {}) {
  const wrapper = mount(BugReportLauncher, {
    props: { branchId: 9, currentPageKey: 'attendance', ...props },
  });
  await wrapper.find('.fab').trigger('click');
  return wrapper;
}

function bodyElement(selector) {
  const element = document.body.querySelector(selector);
  if (!element) throw new Error(`Expected ${selector} in teleported dialog`);
  return element;
}

function bodyCount(selector) {
  return document.body.querySelectorAll(selector).length;
}

function seedCampusHistory() {
  window.history.replaceState(null, '', '/?app_page=students&student_id=81#record');
  vi.spyOn(diagnostics, 'getRecentApiFailures').mockReturnValue([{ path: '/api/v1/students/81/guardians', status: 404 }]);
  vi.spyOn(diagnostics, 'getRecentClicks').mockReturnValue([{ label: '展開課程' }]);
  vi.spyOn(diagnostics, 'getRecentMessages').mockReturnValue([{ text: '無法讀取第 81 筆' }]);
}

function expectNoCampusHistory(payload) {
  expect(payload.url).toBe(window.location.origin + '/');
  expect(JSON.parse(payload.client_info)).toMatchObject({
    recentApiFailures: [], recentClicks: [], recentMessages: [], pageSnapshot: null,
    route: { page: 'students', branchId: 2 },
  });
}

describe('bug report attachments', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    previewCounter = 0;
    Object.defineProperty(URL, 'createObjectURL', {
      configurable: true,
      writable: true,
      value: vi.fn(() => `blob:bug-preview-${++previewCounter}`),
    });
    Object.defineProperty(URL, 'revokeObjectURL', {
      configurable: true,
      writable: true,
      value: vi.fn(),
    });
  });

  afterEach(() => {
    vi.restoreAllMocks();
    localStorage.removeItem('alltrue_session');
    window.history.replaceState(null, '', '/');
    document.body.innerHTML = '';
  });

  it('opens a normal calendar draft from the compact header and restores the exact trigger', async () => {
    const trigger = document.createElement('button');
    trigger.dataset.calendarFeedback = '';
    document.body.appendChild(trigger);
    const wrapper = mount(BugReportLauncher, { props: { branchId: 9, currentPageKey: 'calendar' } });
    try {
      trigger.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { bubbles: true }));
      await flushPromises();
      const s = wrapper.vm.$.setupState;
      expect(s.draft).toMatchObject({ page: 'calendar', sourceBranch: 9, prefilled: false });
      expect(bodyElement('#bug-report-description').value).toBe('');
      expect(bodyElement('#bug-related-reference').value).toBe('');
      s.requestCloseForm();
      await vi.waitFor(() => expect(document.activeElement).toBe(trigger));
      expect(submitBugReport).not.toHaveBeenCalled();
    } finally {
      wrapper.unmount();
      trigger.remove();
    }
  });

  it('extracts image files, names pasted blobs, and validates limits', () => {
    const image = makeFile('screen.png');
    const text = { kind: 'string', type: 'text/plain', getAsFile: () => null };
    expect(extractImageFiles(makeTransfer([], [text, {
      kind: 'file', type: image.type, getAsFile: () => image,
    }]))).toEqual([image]);
    expect(extractImageFiles(makeTransfer([image]))).toEqual([image]);

    const pasted = namePastedImage(new File([new Uint8Array(3)], '', { type: 'image/png' }), 123);
    expect(pasted.name).toBe('pasted-image-123.png');

    const result = validateBugAttachments([
      image,
      makeFile('notes.txt', 'text/plain'),
      makeFile('large.png', 'image/png', MAX_BUG_ATTACHMENT_BYTES + 1),
    ]);
    expect(result.accepted).toEqual([image]);
    expect(result.errors.join('；')).toContain('支援的圖片格式');
    expect(result.errors.join('；')).toContain('超過 5MB');
  });

  it('accepts pasted images, previews them, and leaves text paste untouched', async () => {
    const wrapper = await openLauncher();
    const image = makeFile('screen.png');
    const imageEvent = makeEvent('paste', makeTransfer([image]));

    expect(bodyElement('.bug-report-form').dispatchEvent(imageEvent)).toBe(false);
    await nextTick();
    expect(bodyCount('.att-row')).toBe(1);
    expect(bodyElement('.att-preview').getAttribute('src')).toMatch(/^blob:/);
    expect(document.body.textContent).toContain('已加入 1 / 5 張');

    const textEvent = makeEvent('paste', makeTransfer([], [{
      kind: 'string', type: 'text/plain', getAsFile: () => null,
    }]));
    expect(bodyElement('.bug-report-form').dispatchEvent(textEvent)).toBe(true);
    expect(bodyCount('.att-row')).toBe(1);
    wrapper.unmount();
  });

  it('accepts dropped images and reports unsupported files', async () => {
    const wrapper = await openLauncher();
    const dropzone = bodyElement('.attachment-dropzone');
    const image = makeFile('dropped.webp', 'image/webp');

    await dropzone.dispatchEvent(makeEvent('dragenter', makeTransfer([image])));
    expect(dropzone.classList.contains('is-dragging')).toBe(true);
    await dropzone.dispatchEvent(makeEvent('drop', makeTransfer([image])));
    await nextTick();
    expect(dropzone.classList.contains('is-dragging')).toBe(false);
    expect(bodyCount('.att-row')).toBe(1);

    await dropzone.dispatchEvent(makeEvent('drop', makeTransfer([makeFile('notes.txt', 'text/plain')])));
    await nextTick();
    expect(bodyElement('.attachment-error').textContent).toContain('支援的圖片格式');
    wrapper.unmount();
  });

  it('submits the original files and revokes preview URLs on removal', async () => {
    const wrapper = await openLauncher();
    const image = makeFile('screen.jpg', 'image/jpeg');
    await bodyElement('.bug-report-form').dispatchEvent(makeEvent('paste', makeTransfer([image])));
    await nextTick();
    const textarea = bodyElement('textarea');
    textarea.value = '畫面無法載入';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();
    bodyElement('.btn-submit').click();
    await flushPromises();
    await nextTick();

    expect(submitBugReport).toHaveBeenCalledWith(expect.objectContaining({ files: [image] }), null);
    expect(document.body.textContent).toContain('編號 #1');
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:bug-preview-1');
    wrapper.unmount();
  });

  it('includes optional occurrence context without changing the user description', async () => {
    const wrapper = await openLauncher();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '帳務列表顯示錯誤';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));

    const occurrenceAt = bodyElement('#bug-occurrence-at');
    occurrenceAt.value = '2026-08-29T14:30';
    occurrenceAt.dispatchEvent(new Event('input', { bubbles: true }));
    const relatedReference = bodyElement('#bug-related-reference');
    relatedReference.value = '學生 271／課堂 32570';
    relatedReference.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-submit').click();
    await nextTick();

    const payload = submitBugReport.mock.calls.at(-1)[0];
    expect(payload.description).toBe('帳務列表顯示錯誤');
    expect(JSON.parse(payload.client_info)).toMatchObject({
      occurrenceAt: '2026-08-29T14:30',
      relatedReference: '學生 271／課堂 32570',
      feedbackType: 'bug',
    });
    wrapper.unmount();
  });

  it('offers friendly feedback directions and preserves the internal category', async () => {
    const wrapper = await openLauncher();
    expect(document.body.textContent).toContain('使用上有問題');
    expect(document.body.textContent).toContain('希望更好用');
    expect(document.body.textContent).toContain('想要新功能');

    const featureOption = bodyElement('input[type="radio"][value="feature"]');
    featureOption.click();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '希望依月份查看老師統計';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();
    bodyElement('.btn-submit').click();
    await flushPromises();

    expect(JSON.parse(submitBugReport.mock.calls.at(-1)[0].client_info)).toMatchObject({ feedbackType: 'feature' });
    expect(submitBugReport.mock.calls.at(-1)[0].title).toBe('[想要新功能] 希望依月份查看老師統計');
    expect(document.body.textContent).not.toContain('Bug');
    wrapper.unmount();
  });

  async function sendDraft(files = [makeFile()]) {
    const wrapper = await openLauncher();
    if (files.length) {
      bodyElement('.bug-report-form').dispatchEvent(makeEvent('paste', makeTransfer(files)));
    }
    const text = bodyElement('#bug-report-description');
    text.value = '本機測試，點名還在等待';
    text.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();
    bodyElement('.btn-submit').click();
    await flushPromises();
    return wrapper;
  }

  it.each([null, {}, { id: 0 }, { id: true }, { id: '41' }, { id: -2 }, { id: 1.5 }])(
    'retains the draft until a report number is confirmed (%j)', async result => {
      submitBugReport.mockResolvedValueOnce(result);
      const wrapper = await sendDraft();
      expect(bodyCount('.submission-success')).toBe(0);
      expect(bodyElement('.error-msg').textContent).toContain('尚未確認');
      expect(bodyElement('#bug-report-description').value).toContain('點名還在等待');
      expect(bodyCount('.att-preview')).toBe(1);
      expect(URL.revokeObjectURL).not.toHaveBeenCalled();
      expect(submitBugReport).toHaveBeenCalledTimes(1);
      wrapper.unmount();
    });

  it('checks the same page without retrying the write or treating three results as a total', async () => {
    submitBugReport.mockRejectedValueOnce(Object.assign(new Error('test interruption'), { code: 'report_unconfirmed' }));
    const wrapper = await sendDraft();
    expect(bodyElement('.error-msg').textContent).toContain('尚未確認');
    expect(fetchOpenReportsOnPage).toHaveBeenCalledTimes(1);
    fetchOpenReportsOnPage.mockResolvedValueOnce([
      { id: 77, title: '最新一筆', status: 'resolved' },
      { id: 76, title: '另一件事', status: 'triaged' },
      { id: 75, title: '等待中', status: 'new' },
    ]);
    bodyElement('.receipt-check').click();
    await flushPromises();
    expect(fetchOpenReportsOnPage).toHaveBeenLastCalledWith(9, 'attendance', null);
    expect(fetchOpenReportsOnPage).toHaveBeenCalledTimes(2);
    expect(submitBugReport).toHaveBeenCalledTimes(1);
    expect(bodyElement('.open-on-page').textContent).toContain('最近');
    expect(bodyElement('.open-on-page').textContent).not.toContain('3 筆回報處理中');
    expect(bodyElement('.open-on-page-link').textContent).toContain('最新一筆');
    expect(bodyElement('.open-on-page-link').textContent).toContain('#77');
    expect(bodyCount('.att-preview')).toBe(1);
    expect(bodyElement('#bug-report-description').value).toContain('點名還在等待');
    wrapper.unmount();
  });

  it('does not infer failure from an empty or unavailable lookup, or leak a late result on reopen', async () => {
    submitBugReport.mockResolvedValueOnce(null);
    const wrapper = await sendDraft();
    fetchOpenReportsOnPage.mockResolvedValueOnce([]);
    bodyElement('.receipt-check').click();
    await flushPromises();
    expect(bodyElement('.error-msg').textContent).toContain('沒有找到');
    fetchOpenReportsOnPage.mockRejectedValueOnce(new Error('offline'));
    bodyElement('.receipt-check').click();
    await flushPromises();
    expect(bodyElement('.error-msg').textContent).toContain('無法核對');
    let finish;
    fetchOpenReportsOnPage.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    bodyElement('.receipt-check').click();
    await nextTick();
    expect(bodyElement('.receipt-check').disabled).toBe(true);
    expect(bodyElement('.btn-submit').disabled).toBe(true);
    bodyElement('.btn-cancel').click();
    await nextTick();
    bodyElement('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    await wrapper.find('.fab').trigger('click');
    finish([{ id: 81, title: '已經關閉的視窗' }]);
    await flushPromises();
    expect(bodyCount('.receipt-check')).toBe(0);
    expect(bodyCount('.open-on-page')).toBe(0);
    expect(bodyCount('.error-msg')).toBe(0);
    expect(submitBugReport).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it.each([
    [{ id: 41, attachment_errors: 1 }, '1 張截圖未能確認'],
    [{ id: 41, duplicate: true, attachment_errors: 0 }, '請核對原回報的截圖'],
    [{ id: 41 }, '無法確認截圖'],
    [{ id: 41, attachment_errors: 9 }, '無法確認截圖'],
  ])('keeps the receipt and flags unverified pictures (%j)', async (result, line) => {
    submitBugReport.mockResolvedValueOnce(result);
    const wrapper = await sendDraft();
    const status = bodyElement('.submission-success');
    expect(status.textContent).toContain('#41');
    expect(status.textContent).toContain(line);
    expect(status.textContent).not.toContain('後續回覆');
    expect(status.querySelector('.receipt-previews summary').textContent).toContain('關閉前');
    expect(status.querySelector('.receipt-previews img').getAttribute('src')).toBe('blob:bug-preview-1');
    expect(URL.revokeObjectURL).not.toHaveBeenCalled();
    expect(bodyCount('#bug-report-description')).toBe(0);
    expect(submitBugReport).toHaveBeenCalledTimes(1);
    bodyElement('.success-track-button').click();
    await flushPromises();
    expect(wrapper.emitted('open-bugs')).toEqual([[41]]);
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:bug-preview-1');
    expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
    await wrapper.find('.fab').trigger('click');
    expect(document.body.textContent).not.toContain(line);
    wrapper.unmount();
  });

  it('distinguishes an existing report from a new submission without requiring another form', async () => {
    submitBugReport.mockResolvedValueOnce({ id: 41, duplicate: true, attachment_errors: 0 });
    const wrapper = await sendDraft([]);
    expect(bodyElement('.submission-success').textContent).toContain('已有相同回報');
    expect(bodyElement('.submission-success').textContent).not.toContain('截圖');
    expect(bodyElement('.submission-success').textContent).toContain('#41');
    wrapper.unmount();
  });

  it('freezes the submitted snapshot until the response, including paste, drop, external prefill and double taps', async () => {
    let finish;
    submitBugReport.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    const wrapper = await sendDraft();
    const form = bodyElement('.bug-report-form');
    expect(form.hasAttribute('inert')).toBe(true);
    form.dispatchEvent(makeEvent('paste', makeTransfer([makeFile('late.png')])));
    bodyElement('.attachment-dropzone').dispatchEvent(makeEvent('drop', makeTransfer([makeFile('late2.png')])));
    bodyElement('.att-remove').click();
    window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: { description: '另一個畫面' } }));
    bodyElement('.btn-submit').click();
    finish({ id: null });
    await flushPromises();
    expect(form.hasAttribute('inert')).toBe(false);
    expect(bodyElement('#bug-report-description').value).toContain('點名還在等待');
    expect(bodyCount('.att-preview')).toBe(1);
    expect(bodyElement('.att-name').textContent).not.toContain('late');
    expect(submitBugReport).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it('keeps the report acknowledgement open and opens bug tracking from the CTA', async () => {
    const wrapper = await openLauncher();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '測試回報內容';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-submit').click();
    await flushPromises();
    await nextTick();

    expect(bodyElement('.submission-success').textContent).toContain('編號 #1');
    expect(bodyElement('.success-track-button').textContent).toContain('查看回報進度');
    expect(document.body.querySelector('#bug-report-description')).toBeNull();

    bodyElement('.success-track-button').click();
    await flushPromises();
    expect(wrapper.emitted('open-bugs')).toEqual([[1]]);
    expect(bodyCount('.bug-report-dialog')).toBe(0);
    wrapper.unmount();
  });

  it('clears the previous success state when the composer is closed and reopened', async () => {
    const wrapper = await openLauncher();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '提交後立即關閉視窗';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-submit').click();
    await flushPromises();
    await nextTick();
    expect(bodyElement('.success-msg').textContent).toContain('已提交');

    bodyElement('.btn-cancel').click();
    await nextTick();
    await wrapper.find('.fab').trigger('click');
    await nextTick();

    expect(document.body.querySelector('.success-msg')).toBeNull();
    wrapper.unmount();
  });

  it.each([null, 99])('falls back to session authorized campus without using a snapshot from branch %s', async (branchId) => {
    seedCampusHistory();
    const unregister = registerPageDiagnostics('students', () => ({ studentId: 81 }));
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { campuses: [2] } }));
    const wrapper = await openLauncher({ branchId, currentPageKey: 'students' });
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '分校未帶入時回報';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-submit').click();
    await flushPromises();

    expect(submitBugReport).toHaveBeenCalledWith(expect.objectContaining({ branch_id: 2 }), null);
    unregister();
    const info = JSON.parse(submitBugReport.mock.calls[0][0].client_info);
    expect(info.route).toEqual({ page: 'students', branchId: 2 });
    expect(info.pageSnapshot).toBeNull();
    expectNoCampusHistory(submitBugReport.mock.calls[0][0]);
    wrapper.unmount();
  });

  it('auto-retries submission with allowed campus when receiving campus_not_authorized 403', async () => {
    seedCampusHistory();
    const unregister = registerPageDiagnostics('students', () => ({ studentId: 81 }));
    const forbiddenErr = new Error('無法存取分校 #99');
    forbiddenErr.code = 'campus_not_authorized';
    forbiddenErr.allowed_campus_ids = [2];
    submitBugReport.mockRejectedValueOnce(forbiddenErr).mockResolvedValueOnce({ id: 88, status: 'open' });

    const wrapper = await openLauncher({ branchId: 99, currentPageKey: 'students' });
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '跨分校錯誤自動恢復';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-submit').click();
    await flushPromises();

    expect(submitBugReport).toHaveBeenCalledTimes(2);
    expect(submitBugReport.mock.calls[0][0].branch_id).toBe(99);
    expect(submitBugReport.mock.calls[1][0].branch_id).toBe(2);
    unregister();
    const [original, retried] = submitBugReport.mock.calls.map(([body]) => JSON.parse(body.client_info));
    expect(original.pageSnapshot).toEqual({ studentId: 81 });
    expect(original.recentApiFailures[0].path).toBe('/api/v1/students/81/guardians');
    expect(original.recentClicks[0].label).toBe('展開課程');
    expect(original.recentMessages[0].text).toBe('無法讀取第 81 筆');
    expectNoCampusHistory(submitBugReport.mock.calls[1][0]);
    expect(retried.pageSnapshot).toBeNull();
    expect(retried.route).toEqual({ page: 'students', branchId: 2 });
    expect(bodyElement('.submission-success').textContent).toContain('編號 #88');
    wrapper.unmount();
  });

  it('keeps a draft and its receipt check on the original page and campus when the background changes', async () => {
    const unregister = registerPageDiagnostics('students', () => ({ studentId: 81 }));
    const wrapper = await openLauncher({ currentPageKey: 'students', currentPageLabel: '學生管理', branchName: '新店' });
    try {
      const text = bodyElement('#bug-report-description');
      text.value = '原校這筆學生資料';
      text.dispatchEvent(new Event('input', { bubbles: true }));
      await nextTick();
      unregister();
      await wrapper.setProps({ branchId: 15, currentPageKey: 'attendance', currentPageLabel: '出缺勤', branchName: '大安' });
      expect(bodyElement('.context-info strong').textContent).toBe('新店 · 學生管理');
      submitBugReport.mockResolvedValueOnce(null);
      bodyElement('.btn-submit').click();
      await flushPromises();
      const [payload] = submitBugReport.mock.calls[0];
      expect(payload).toMatchObject({ branch_id: 9, page_key: 'students' });
      expect(JSON.parse(payload.client_info).pageSnapshot).toEqual({ studentId: 81 });
      expect(bodyElement('.context-info strong').textContent).toBe('新店 · 學生管理');
      expect(JSON.stringify(payload)).not.toContain('新店 · 學生管理');
      bodyElement('.receipt-check').click();
      await flushPromises();
      expect(fetchOpenReportsOnPage).toHaveBeenLastCalledWith(9, 'students', null);
      expect(fetchOpenReportsOnPage).not.toHaveBeenCalledWith(15, 'attendance', null);
      expect(submitBugReport).toHaveBeenCalledTimes(1);
    } finally {
      unregister();
      wrapper.unmount();
    }
  });

  function setReporter(id) {
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id, campuses: [9, 15] } }));
  }

  it('builds the diagnostic URL only from the opening app page', async () => {
    window.history.replaceState(null, '', '/private/path?app_page=students&private=hidden-value#unused');
    const wrapper = await sendDraft([]);
    try {
      const [payload] = submitBugReport.mock.calls[0];
      expect(payload.url).toBe(window.location.origin + '/?app_page=attendance');
      expect(JSON.stringify(payload)).not.toMatch(/private\/path|hidden-value|unused/);
    } finally {
      wrapper.unmount();
    }
  });

  it.each(['local', 'rejected'])('keeps a prefilled report in the composer on %s campus correction', async reason => {
    setReporter(1);
    if (reason === 'local') {
      localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 1, campuses: [15] } }));
    } else {
      submitBugReport.mockRejectedValueOnce(Object.assign(new Error('campus'), {
        code: 'campus_not_authorized', allowed_campus_ids: [15],
      }));
    }
    const wrapper = mount(BugReportLauncher, {
      props: { reporterId: '1', branchId: 9, currentPageKey: 'tuition-collect' },
    });
    try {
      const detail = { description: '合成帳款 123 元', relatedReference: 'course/81' };
      window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail }));
      await flushPromises();
      bodyElement('.btn-submit').click();
      await flushPromises();
      expect(submitBugReport.mock.calls.map(([p]) => p.branch_id)).toEqual(reason === 'local' ? [] : [9]);
      expect(bodyElement('.error-msg').textContent).toContain('未改送其他分校');
      expect(bodyElement('#bug-report-description').value).toBe(detail.description);
      expect(bodyElement('#bug-related-reference').value).toBe(detail.relatedReference);
      expect(bodyCount('.submission-success')).toBe(0);
    } finally {
      wrapper.unmount();
    }
  });

  it('does not move an attached screenshot to another campus after a rejection', async () => {
    setReporter(1);
    submitBugReport.mockRejectedValueOnce(Object.assign(new Error('campus'), {
      code: 'campus_not_authorized', allowed_campus_ids: [15],
    }));
    const wrapper = await sendDraft();
    try {
      expect(submitBugReport.mock.calls.map(([p]) => p.branch_id)).toEqual([9]);
      expect(bodyElement('.error-msg').textContent).toContain('未改送其他分校');
      expect(bodyCount('.att-preview')).toBe(1);
    } finally {
      wrapper.unmount();
    }
  });

  it.each([null, '{', JSON.stringify({ user: { id: 2 } }), 'clear'])(
    'observes the queued account change %s even if the original account returned before delivery',
    async newValue => {
      setReporter(1);
      let finish;
      vi.spyOn(diagnostics, 'getBuildSha').mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
      const wrapper = await sendDraft();
      try {
        window.dispatchEvent(new StorageEvent('storage', newValue === 'clear' ? {} : { key: 'alltrue_session', newValue }));
        finish('test-build');
        await flushPromises();
        expect(submitBugReport).not.toHaveBeenCalled();
        expect(bodyCount('.bug-report-dialog')).toBe(0);
        expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
      } finally {
        wrapper.unmount();
      }
    },
  );

  it('keeps a draft when another tab refreshes the same account', async () => {
    setReporter(1);
    const wrapper = await openLauncher({ reporterId: '1' });
    try {
      window.dispatchEvent(new StorageEvent('storage', {
        key: 'alltrue_session', newValue: JSON.stringify({ user: { id: '1' } }),
      }));
      await flushPromises();
      expect(bodyCount('.bug-report-dialog')).toBe(1);
    } finally {
      wrapper.unmount();
    }
  });

  it.each(['signout', 'switch', 'unmount'])('does not send an old draft after %s while waiting for build info', async reason => {
    setReporter(1);
    let finish;
    vi.spyOn(diagnostics, 'getBuildSha').mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    const wrapper = await sendDraft();
    try {
      expect(submitBugReport).not.toHaveBeenCalled();
      if (reason === 'switch') setReporter(2);
      if (reason === 'signout') localStorage.removeItem('alltrue_session');
      if (reason === 'unmount') wrapper.unmount();
      finish('test-build');
      await flushPromises();
      expect(submitBugReport).not.toHaveBeenCalled();
      expect(bodyCount('.att-preview')).toBe(0);
      expect(bodyCount('.submission-success')).toBe(0);
      expect(URL.revokeObjectURL).toHaveBeenCalledTimes(1);
    } finally {
      if (reason !== 'unmount') wrapper.unmount();
    }
  });

  it('blocks submission on a rejected opening lookup and resets with a fresh draft', async () => {
    fetchOpenReportsOnPage.mockRejectedValueOnce(roleDenial());
    const wrapper = await openLauncher();
    try {
      await flushPromises();
      expect(bodyElement('.error-msg').textContent).toContain('身分已失效');
      expect(bodyCount('.btn-submit')).toBe(0);
      expect(submitBugReport).not.toHaveBeenCalled();
      bodyElement('.btn-cancel').click();
      await flushPromises();
      await wrapper.find('.fab').trigger('click');
      await flushPromises();
      expect(bodyCount('.error-msg')).toBe(0);
      expect(bodyCount('.btn-submit')).toBe(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps a missing receipt uncertain when the lookup is refused, without another check or send', async () => {
    submitBugReport.mockResolvedValueOnce(null);
    const wrapper = await sendDraft();
    try {
      const check = bodyElement('.receipt-check');
      const send = bodyElement('.btn-submit');
      fetchOpenReportsOnPage.mockRejectedValueOnce(roleDenial());
      check.click();
      await flushPromises();
      expect(bodyElement('.error-msg').textContent).toContain('尚未確認');
      expect(bodyElement('.error-msg').textContent).toContain('身分已失效');
      expect(bodyElement('.error-msg').textContent).not.toContain('這次沒有送出');
      expect(bodyCount('.btn-submit')).toBe(0);
      expect(bodyCount('.att-preview')).toBe(1);
      expect(bodyElement('#bug-report-description').value).not.toBe('');
      check.click();
      send.click();
      await flushPromises();
      expect(fetchOpenReportsOnPage).toHaveBeenCalledTimes(2);
      expect(submitBugReport).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('honours an opening lookup denial that arrives while preparing a submit', async () => {
    let reject;
    let finish;
    fetchOpenReportsOnPage.mockReturnValueOnce(new Promise((_, fail) => { reject = fail; }));
    vi.spyOn(diagnostics, 'getBuildSha').mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    const wrapper = await sendDraft();
    try {
      reject(roleDenial());
      await flushPromises();
      finish('test-build');
      await flushPromises();
      expect(submitBugReport).not.toHaveBeenCalled();
      expect(bodyElement('.error-msg').textContent).toContain('身分已失效');
      expect(bodyCount('.btn-submit')).toBe(0);
    } finally {
      wrapper.unmount();
    }
  });

  it.each(['unknown', 'confirmed', 'campus'])('honours an in-flight %s result after a late role denial', async outcome => {
    let deny;
    let finish;
    fetchOpenReportsOnPage.mockReturnValueOnce(new Promise((_, fail) => { deny = fail; }));
    submitBugReport.mockReturnValueOnce(new Promise((resolve, reject) => {
      finish = () => {
        if (outcome === 'confirmed') return resolve({ id: 98 });
        if (outcome === 'campus') return reject(Object.assign(new Error(), { code: 'campus_not_authorized', allowed_campus_ids: [15] }));
        reject(Object.assign(new Error(), { code: 'report_unconfirmed' }));
      };
    }));
    const wrapper = await sendDraft([]);
    try {
      deny(roleDenial());
      await flushPromises();
      expect(bodyCount('.error-msg')).toBe(0);
      finish();
      await flushPromises();
      expect(submitBugReport).toHaveBeenCalledTimes(1);
      if (outcome === 'confirmed') {
        expect(bodyElement('.submission-success').textContent).toContain('#98');
        expect(bodyCount('.error-msg')).toBe(0);
      } else {
        expect(bodyElement('.error-msg').textContent).toContain(outcome === 'unknown' ? '尚未確認' : '沒有送出');
        expect(bodyCount('.btn-submit')).toBe(0);
      }
    } finally {
      wrapper.unmount();
    }
  });

  it.each(['offline', 'no-id', 'check-in-flight', 'success', 'new-draft'])(
    'honours a late role denial only for the open draft without a receipt (%s)', async outcome => {
      let deny;
      fetchOpenReportsOnPage.mockReturnValueOnce(new Promise((_, fail) => { deny = fail; }));
      if (outcome === 'offline') {
        submitBugReport.mockRejectedValueOnce(Object.assign(new Error(), { code: 'report_unconfirmed' }));
      } else {
        submitBugReport.mockResolvedValueOnce(outcome === 'success' ? { id: 98 } : {});
      }
      const wrapper = await sendDraft();
      try {
        let finishCheck;
        if (outcome === 'check-in-flight') {
          fetchOpenReportsOnPage.mockReturnValueOnce(new Promise(resolve => { finishCheck = resolve; }));
          bodyElement('.receipt-check').click();
          await nextTick();
        } else if (outcome === 'new-draft') {
          bodyElement('.btn-cancel').click();
          await nextTick();
          bodyElement('[data-testid="confirm-dialog-confirm"]').click();
          await flushPromises();
          await wrapper.find('.fab').trigger('click');
          await flushPromises();
        }
        deny(roleDenial());
        await flushPromises();
        finishCheck?.([{ id: 1, title: '舊的查詢' }]);
        await flushPromises();
        if (outcome === 'success' || outcome === 'new-draft') {
          expect(bodyCount('.error-msg')).toBe(0);
          if (outcome === 'success') expect(bodyElement('.submission-success').textContent).toContain('#98');
          else expect(bodyCount('.btn-submit')).toBe(1);
        } else {
          expect(bodyElement('.error-msg').textContent).toContain('身分已失效');
          expect(bodyElement('.error-msg').textContent).toContain('尚未確認');
          expect(bodyCount('.btn-submit')).toBe(0);
          expect(bodyCount('.att-preview')).toBe(1);
          expect(bodyCount('.open-on-page')).toBe(0);
        }
        expect(submitBugReport).toHaveBeenCalledTimes(1);
      } finally {
        wrapper.unmount();
      }
    },
  );

  function roleDenial() {
    return Object.assign(new Error('Forbidden'), { code: 'acting_context_denied' });
  }

  it('keeps the draft and explains how to recover when the acting role is refused', async () => {
    submitBugReport.mockRejectedValueOnce(roleDenial());
    const wrapper = await sendDraft();
    try {
      expect(bodyElement('.error-msg').textContent).toContain('這次沒有送出');
      expect(bodyElement('.error-msg').textContent).toContain('先複製回報內容');
      expect(bodyCount('.btn-submit')).toBe(0);
      expect(bodyElement('#bug-report-description').value).not.toBe('');
      expect(bodyCount('.att-preview')).toBe(1);
      expect(submitBugReport).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('does not retry a rejected campus or expose a late receipt under a new reporter', async () => {
    setReporter(1);
    let reject;
    submitBugReport.mockImplementationOnce(() => new Promise((_, fail) => { reject = fail; }));
    const wrapper = await sendDraft();
    try {
      expect(submitBugReport).toHaveBeenCalledTimes(1);
      setReporter(2);
      reject(Object.assign(new Error('campus'), { code: 'campus_not_authorized', allowed_campus_ids: [15] }));
      await flushPromises();
      expect(submitBugReport).toHaveBeenCalledTimes(1);
      expect(bodyCount('.submission-success')).toBe(0);
      expect(bodyCount('.att-preview')).toBe(0);
    } finally {
      wrapper.unmount();
    }
  });

  it('blocks opening an old account’s prefilled form when a different account is active', async () => {
    setReporter(2);
    const wrapper = await openLauncher({ reporterId: '1' });
    window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: { description: '舊頁資料' } }));
    await flushPromises();
    expect(bodyCount('.bug-report-dialog')).toBe(0);
    expect(fetchOpenReportsOnPage).not.toHaveBeenCalled();
    expect(submitBugReport).not.toHaveBeenCalled();
    await wrapper.setProps({ reporterId: '2' });
    await wrapper.find('.fab').trigger('click');
    expect(bodyElement('#bug-report-description').value).toBe('');
    expect(fetchOpenReportsOnPage).toHaveBeenCalledWith(9, 'attendance', '2');
    wrapper.unmount();
  });

  it('ignores an earlier success in a new draft even when the same account signs back in', async () => {
    setReporter(1);
    let finish;
    submitBugReport.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    const wrapper = await sendDraft();
    expect(submitBugReport.mock.calls[0][1]).toBe('1');
    setReporter(2);
    window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session' }));
    await flushPromises();
    expect(bodyCount('.bug-report-dialog')).toBe(0);
    setReporter(1);
    await wrapper.find('.fab').trigger('click');
    const text = bodyElement('#bug-report-description');
    text.value = '新的內容';
    text.dispatchEvent(new Event('input', { bubbles: true }));
    finish({ id: 77 });
    await flushPromises();
    expect(bodyElement('#bug-report-description').value).toBe('新的內容');
    expect(bodyCount('.submission-success')).toBe(0);
    expect(bodyCount('.att-preview')).toBe(0);
    expect(bodyElement('.btn-submit').disabled).toBe(false);
    wrapper.unmount();
  });

  it('checks and retries only the actual fallback campus, with the other campus’s data stripped', async () => {
    setReporter(1);
    const unregister = registerPageDiagnostics('attendance', () => ({ studentId: 81 }));
    const error = Object.assign(new Error('campus'), { code: 'campus_not_authorized', allowed_campus_ids: [15] });
    submitBugReport.mockRejectedValueOnce(error).mockResolvedValueOnce(null).mockResolvedValueOnce({ id: 88 });
    const wrapper = await sendDraft([]);
    try {
      await wrapper.setProps({ branchId: 15, currentPageKey: 'students' });
      bodyElement('.receipt-check').click();
      await flushPromises();
      expect(fetchOpenReportsOnPage).toHaveBeenLastCalledWith(15, 'attendance', '1');
      expect(submitBugReport).toHaveBeenCalledTimes(2);
      bodyElement('.btn-submit').click();
      await flushPromises();
      expect(submitBugReport.mock.calls.map(([p]) => p.branch_id)).toEqual([9, 15, 15]);
      for (const [payload] of submitBugReport.mock.calls.slice(1)) {
        expect(payload.url).toBe(window.location.origin + '/');
        expect(JSON.parse(payload.client_info)).toMatchObject({ pageSnapshot: null, route: { page: 'attendance', branchId: 15 } });
      }
      expect(bodyElement('.submission-success').textContent).toContain('#88');
    } finally {
      unregister();
      wrapper.unmount();
    }
  });

  it('returns from an untouched course link without a discard prompt and resets it for a general report', async () => {
    setReporter(1);
    const wrapper = mount(BugReportLauncher, { props: { reporterId: '1', branchId: 9, currentPageKey: 'course-mgmt' } });
    try {
      const relatedReference = window.location.origin + '/?app_page=course-mgmt&branch_id=9&student_id=7&course_id=89';
      const detail = { source: 'course-manager', relatedReference };
      window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail }));
      await flushPromises();
      expect(bodyElement('#bug-related-reference').value).toBe(relatedReference);
      expect(bodyElement('#bug-report-description-hint').textContent).toContain('已帶入這門課的連結');
      expect(bodyElement('.btn-submit').disabled).toBe(true);
      bodyElement('.btn-cancel').click();
      await flushPromises();
      expect(bodyCount('[role="alertdialog"]')).toBe(0);
      expect(bodyCount('.bug-report-dialog')).toBe(0);
      await wrapper.get('.fab').trigger('click');
      await flushPromises();
      expect(bodyElement('#bug-related-reference').value).toBe('');
      expect(bodyElement('#bug-report-description-hint').textContent).not.toContain('已帶入這門課的連結');
      expect(submitBugReport).not.toHaveBeenCalled();
    } finally { wrapper.unmount(); }
  });

  it.each([['course-manager', ''], ['course-manager', '補充資料'], ['other', null]])('preserves a changed or other reference (%s %s)', async (source, edit) => {
    setReporter(1);
    const wrapper = mount(BugReportLauncher, { props: { reporterId: '1', branchId: 9, currentPageKey: 'course-mgmt' } });
    try {
      const detail = { source, relatedReference: window.location.origin + '/?app_page=course-mgmt&branch_id=9&student_id=7&course_id=89' };
      window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail }));
      await flushPromises();
      if (edit !== null) {
        const field = bodyElement('#bug-related-reference');
        field.value = edit;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        expect(bodyElement('#bug-report-description-hint').textContent).not.toContain('已帶入這門課的連結');
      }
      bodyElement('.btn-cancel').click();
      await flushPromises();
      expect(bodyElement('[role="alertdialog"]').textContent).toContain('放棄這筆回報草稿？');
      expect(submitBugReport).not.toHaveBeenCalled();
    } finally { wrapper.unmount(); }
  });

  it('prompts confirmation when closing dirty form and aborts if user cancels', async () => {
    const wrapper = await openLauncher();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '未儲存的草稿';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-cancel').click();
    await nextTick();

    expect(bodyElement('[role="alertdialog"]').textContent).toContain('放棄這筆回報草稿？');
    bodyElement('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(bodyCount('[role="alertdialog"]')).toBe(0);
    expect(bodyElement('#bug-report-description').value).toBe('未儲存的草稿');

    bodyElement('.btn-cancel').click();
    await nextTick();
    bodyElement('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    expect(bodyCount('.bug-report-dialog')).toBe(0);
    wrapper.unmount();
  });

  it('displays readable submission error message on failure', async () => {
    submitBugReport.mockRejectedValueOnce(new Error('圖片不可超過 5MB；請填寫問題描述'));
    const wrapper = await openLauncher();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '失敗測試';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.btn-submit').click();
    await flushPromises();

    expect(bodyElement('.error-msg').textContent).toContain('提交失敗：圖片不可超過 5MB；請填寫問題描述');
    wrapper.unmount();
  });
});

describe('bug report composer accessibility', () => {
  it('associates visible field labels with stable controls', () => {
    expect(source).toContain('for="bug-report-title"');
    expect(source).toContain('id="bug-report-title"');
    expect(source).toContain('for="bug-report-description"');
    expect(source).toContain('id="bug-report-description"');
    expect(source).toContain('for="bug-file-input"');
    expect(source).toContain('for="bug-report-severity"');
    expect(source).toContain('id="bug-report-severity"');
  });

  it('gives the attachment trigger and submit feedback explicit semantics', () => {
    expect(source).toContain('aria-label="提供意見與建議"');
    expect(source).toContain('aria-label="新增截圖"');
    expect(source).toContain('不用判斷是不是問題');
    expect(source).toContain('class="success-msg" role="status" aria-live="polite"');
    expect(source).toContain('class="error-msg" role="alert"');
  });

  it('keeps feedback category radios compact so their labels remain readable', () => {
    expect(source).toMatch(/\.feedback-type-option input \{[\s\S]*?width: 18px;[\s\S]*?height: 18px;[\s\S]*?flex: 0 0 auto;[\s\S]*?padding: 0;/);
    expect(source).toMatch(/\.feedback-type-option span \{[\s\S]*?min-width: 0;/);
  });

  it('keeps the composer actions explicit non-submit buttons', async () => {
    const wrapper = await openLauncher();
    for (const button of [wrapper.get('.fab').element, bodyElement('.btn-cancel'), bodyElement('.btn-submit')]) {
      expect(button.tagName).toBe('BUTTON');
      expect(button.getAttribute('type')).toBe('button');
    }
    wrapper.unmount();
  });

  it('uses the design-system modal layer above phone bottom navigation', () => {
    const globalStyles = readFileSync(resolve(__dirname, '../../styles.css'), 'utf8');
    expect(globalStyles).toMatch(/--ds-z-modal:\s*12001/);
    expect(globalStyles).toMatch(/\.mobile-bottom-nav[\s\S]*?z-index:\s*10000/);
  });
});

describe('open reports on this page (F13)', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  it('offers to add to an unfinished report on the same page instead of sending a duplicate', async () => {
    fetchOpenReportsOnPage.mockResolvedValueOnce([{ id: 359, title: '9/26 顯示跨校忙碌', status: 'triaged' }]);
    const wrapper = await openLauncher({ currentPageKey: 'calendar' });
    await flushPromises();

    expect(fetchOpenReportsOnPage).toHaveBeenCalledWith(9, 'calendar', null);
    bodyElement('.open-on-page-link').click();
    await flushPromises();
    expect(wrapper.emitted('open-bugs')).toEqual([[359]]);
    wrapper.unmount();
  });

  it('opens the selected report only after confirming discard of the current draft', async () => {
    fetchOpenReportsOnPage.mockResolvedValueOnce([{ id: 359, title: '分校測試回報' }]);
    const wrapper = await openLauncher();
    await flushPromises();
    const textarea = bodyElement('#bug-report-description');
    textarea.value = '未儲存的草稿';
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    await nextTick();

    bodyElement('.open-on-page-link').click();
    await nextTick();
    bodyElement('[data-testid="confirm-dialog-cancel"]').click();
    await flushPromises();
    expect(wrapper.emitted('open-bugs')).toBeUndefined();
    expect(textarea.value).toBe('未儲存的草稿');

    bodyElement('.open-on-page-link').click();
    await nextTick();
    bodyElement('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    expect(wrapper.emitted('open-bugs')).toEqual([[359]]);
    expect(bodyCount('.bug-report-dialog')).toBe(0);
    wrapper.unmount();
  });

  it('ignores a slower answer from an earlier opening', async () => {
    let resolveOld;
    fetchOpenReportsOnPage
      .mockImplementationOnce(() => new Promise((r) => { resolveOld = r; }))
      .mockResolvedValueOnce([]);
    const wrapper = await openLauncher({ currentPageKey: 'calendar' });
    wrapper.vm.closeForm?.();
    await wrapper.setProps({ currentPageKey: 'students' });
    await wrapper.find('.fab').trigger('click');
    await flushPromises();
    resolveOld([{ id: 1, title: 'old page', status: 'triaged' }]);
    await flushPromises();
    expect(bodyCount('.open-on-page')).toBe(0);
    wrapper.unmount();
  });

  it('shows nothing when there is no unfinished report on the page', async () => {
    const wrapper = await openLauncher();
    await flushPromises();
    expect(bodyCount('.open-on-page')).toBe(0);
    wrapper.unmount();
  });
});
