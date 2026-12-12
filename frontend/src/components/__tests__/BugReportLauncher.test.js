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
  submitBugReport: vi.fn(() => Promise.resolve({ id: 1 })),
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

    expect(submitBugReport).toHaveBeenCalledWith(expect.objectContaining({ files: [image] }));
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

    expect(submitBugReport).toHaveBeenCalledWith(expect.objectContaining({ branch_id: 2 }));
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

  it('keeps the composer actions explicit non-submit buttons', () => {
    expect(source).toMatch(/<button\s+type="button"\s+class="fab"/);
    expect(source).toMatch(/<button type="button" class="btn-cancel"/);
    expect(source).toMatch(/<button type="button" class="btn-submit"/);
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

    expect(fetchOpenReportsOnPage).toHaveBeenCalledWith(9, 'calendar');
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
