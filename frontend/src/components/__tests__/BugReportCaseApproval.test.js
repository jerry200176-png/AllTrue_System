// ABOUTME: Checks that head office can read and approve a waiting case request inside its report (#6913).
// ABOUTME: Expired, changed or someone else's requests must never show an approve button.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import Review from '../BugReportLoggedReview.vue';
import { approveCaseRequest, approveLoggedReview, getLoggedReview } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({ getLoggedReview: vi.fn(), approveLoggedReview: vi.fn(), approveCaseRequest: vi.fn() }));
const ids = { state: 'ready', request_id: 'request-9', commit_sha: 'b'.repeat(40) };
const reply = { ...ids, kind: 'public_reply', reissue: true, public_reply: '已修好並上線。請再試一次。', approve_before: '2026-12-30T21:05:00+08:00' };
const debit = {
  ...ids, kind: 'debit_return', student: '合成學生', subject: '數學', plan: '合成方案', lesson_date: '2026-12-16',
  lesson_start: '19:00', lesson_end: '21:00', before: { used: 8, remaining: 0 }, after: { used: 7, remaining: 1 },
};
const cut = {
  ...ids, kind: 'package_total_cut', student: '合成學生', plan: '合成方案', used: 55, before: { total: 90, remaining: 35 }, after: { total: 72, remaining: 17 },
  lessons: [{ subject: '國文', date: '2027-08-27', start: '17:00', end: '19:00' }, { subject: '數學', date: '2027-09-03', start: '17:00', end: '19:00' }],
};
const date = {
  ...ids, kind: 'lesson_date', student: '合成學生', subject: '數學', evaluations: 1,
  before: { date: '2027-01-06', start: '18:00', end: '20:00', used: 3, remaining: null },
  after: { date: '2026-12-23', start: '18:00', end: '20:00', used: 3, remaining: null },
};
let wrapper;
async function open(data, selfFiled = false) {
  getLoggedReview.mockResolvedValueOnce(data);
  wrapper = mount(Review, { props: { bugId: 21, selfFiled }, attachTo: document.body });
  await flushPromises();
  return wrapper;
}
const dialog = action => document.querySelector(`[data-testid="confirm-dialog-${action}"]`);
async function submit(reference = 'founder-go-case-6913') {
  await wrapper.get('input').setValue(reference);
  await wrapper.get('form').trigger('submit');
  await flushPromises();
}
beforeEach(() => { vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'], now: new Date('2026-12-30T21:00:00+08:00') }); });
afterEach(() => { vi.useRealTimers(); wrapper?.unmount(); document.body.innerHTML = ''; vi.resetAllMocks(); });

describe('waiting case request on a report', () => {
  it('shows which lesson and both counts, then approves that request once', async () => {
    const w = await open(debit);
    const text = w.text().replace(/\s+/g, ' ');
    for (const part of ['退回一堂方案扣堂', '合成學生', '數學', '合成方案', '2026/12/16 19:00–21:00', '8 → 7', '0 → 1', '課程堂數不變']) expect(text).toContain(part);
    for (const hidden of ['request-9', ids.commit_sha, 'debit_return', '預演']) expect(text).not.toContain(hidden);
    approveCaseRequest.mockResolvedValueOnce({ request_id: 'request-9', status: 'approved' });
    await submit();
    expect(approveCaseRequest).not.toHaveBeenCalled();
    dialog('confirm').click(); dialog('confirm')?.click();
    await flushPromises();
    expect(approveCaseRequest).toHaveBeenCalledExactlyOnceWith('request-9', { commit_sha: ids.commit_sha, approval_reference: 'founder-go-case-6913' });
    expect(approveLoggedReview).not.toHaveBeenCalled();
    expect(w.get('[role="status"]').text()).toBe('已核准。系統會再核對一次，資料沒變才會退回。');
  });

  it('shows both plan totals and every lesson a cut cancels, then approves that request once', async () => {
    const w = await open(cut);
    const text = w.text().replace(/\s+/g, ' ');
    for (const part of ['調降方案總堂數', '合成學生', '合成方案', '90 → 72', '35 → 17', '已用 55 堂不變', '取消的課2 堂', '2027/08/27 17:00–19:00 國文', '2027/09/03 17:00–19:00 數學']) expect(text).toContain(part);
    expect(text).not.toContain('已取消的課');
    approveCaseRequest.mockResolvedValueOnce({ request_id: 'request-9', status: 'approved' });
    await submit();
    expect(approveCaseRequest).not.toHaveBeenCalled();
    dialog('confirm').click();
    await flushPromises();
    expect(approveCaseRequest).toHaveBeenCalledExactlyOnceWith('request-9', { commit_sha: ids.commit_sha, approval_reference: 'founder-go-case-6913' });
    expect(w.get('[role="status"]').text()).toBe('已核准。系統會再核對一次，資料沒變才會調降。');
  });

  it('offers a cut that cancels no lesson', async () => {
    const w = await open({ ...cut, lessons: [] });
    expect(w.find('form').exists()).toBe(true);
    expect(w.text()).toContain('沒有已排的課會取消');
  });

  it('shows both times, the unchanged counts and what is left to do, then approves the correction', async () => {
    const w = await open(date);
    const text = w.text().replace(/\s+/g, ' ');
    for (const part of ['更正上課日期', '合成學生 · 數學', '2027/01/06 18:00–20:00', '2026/12/23 18:00–20:00', '3 → 3', '未記錄 → 未記錄', '1 份', '待補點名']) expect(text).toContain(part);
    for (const hidden of ['request-9', ids.commit_sha, 'lesson_date', '預演', 'null']) expect(text).not.toContain(hidden);
    approveCaseRequest.mockResolvedValueOnce({ request_id: 'request-9', status: 'approved' });
    await submit();
    dialog('confirm').click();
    await flushPromises();
    expect(approveCaseRequest).toHaveBeenCalledExactlyOnceWith('request-9', { commit_sha: ids.commit_sha, approval_reference: 'founder-go-case-6913' });
    expect(w.get('[role="status"]').text()).toBe('已核准。系統會再核對一次，資料沒變才會更正。');
  });

  it.each([['student', ''], ['evaluations', undefined], ['before', { ...date.before, date: '' }], ['after', undefined]])('offers no approval for a correction with an unreadable %s', async (key, value) => {
    const w = await open({ ...date, [key]: value });
    expect(w.find('form').exists()).toBe(false);
    expect(w.get('[role="alert"]').text()).toContain('無法確認草稿狀態');
  });

  it('shows the whole reply and its deadline, and warns that it cannot be taken back', async () => {
    const w = await open(reply, true);
    expect(w.text()).toContain(reply.public_reply);
    expect(w.text()).toContain('請在 21:05 前核准');
    await submit();
    expect(document.body.textContent).toContain('送出後無法收回');
    dialog('cancel').click();
    await flushPromises();
    expect(approveCaseRequest).not.toHaveBeenCalled();
  });

  it('withdraws an open reply form and its confirmation when the deadline passes', async () => {
    const w = await open(reply);
    await submit();
    expect(dialog('confirm')).not.toBeNull();
    await vi.advanceTimersByTimeAsync(5 * 60 * 1000 - 1);
    expect(w.find('form').exists()).toBe(true);
    await vi.advanceTimersByTimeAsync(1);
    expect(w.find('form').exists()).toBe(false);
    expect(dialog('confirm')).toBeNull();
    expect(w.text()).toContain('要重新準備後才能核准');
    expect(approveCaseRequest).not.toHaveBeenCalled();
  });

  it.each(['before asking', 'while confirming'])('sends nothing when the computer slept past the deadline %s', async (when) => {
    const w = await open(reply);
    if (when === 'while confirming') await submit();
    vi.setSystemTime(new Date('2026-12-30T21:05:00+08:00')); // the clock moved, the timer did not run
    if (when === 'while confirming') dialog('confirm').click(); else await submit();
    await flushPromises();
    expect(dialog('confirm')).toBeNull();
    expect(approveCaseRequest).not.toHaveBeenCalled();
    expect(w.text()).toContain('要重新準備後才能核准');
  });

  it('keeps an approval that was sent in time, and a debit return has no deadline', async () => {
    const w = await open(reply);
    let finish;
    approveCaseRequest.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    await submit(); dialog('confirm').click(); await flushPromises();
    await vi.advanceTimersByTimeAsync(10 * 60 * 1000);
    finish({ request_id: 'request-9', status: 'approved' }); await flushPromises();
    expect(w.get('[role="status"]').text()).toBe('已核准，等待系統送出回覆。');
    w.unmount();
    const other = await open(debit);
    await vi.advanceTimersByTimeAsync(60 * 60 * 1000);
    expect(other.find('form').exists()).toBe(true);
  });

  it.each([
    [{ kind: 'public_reply', state: 'stale' }, '要重新準備後才能核准'],
    [{ kind: 'debit_return', state: 'stale' }, '要重新準備後才能核准'],
    [{ kind: 'package_total_cut', state: 'stale' }, '要重新準備後才能核准'],
    [{ kind: 'public_reply', state: 'other_approver' }, '要由另一位總部管理員核准'],
  ])('explains %o without an approve button', async (data, message) => {
    const w = await open(data);
    expect(w.text()).toContain(message);
    expect(w.find('form').exists()).toBe(false);
    expect(w.find('button').exists()).toBe(false);
  });

  it.each([
    { ...debit, before: undefined }, { ...debit, student: null }, { ...reply, public_reply: ' ' }, { ...reply, approve_before: 'soon' }, { ...reply, request_id: '' },
    { ...ids, kind: 'something_else' }, { ...debit, state: 'unknown' },
    { ...cut, lessons: undefined }, { ...cut, lessons: [{ subject: '數學', date: '2027-09-03', start: '17:00' }] }, { ...cut, used: null }, { ...cut, plan: '' },
  ])('refuses to offer an incomplete request %#', async (data) => {
    const w = await open(data);
    expect(w.find('form').exists()).toBe(false);
    expect(w.get('[role="alert"]').text()).toContain('重新核對');
  });

  it('needs a written basis and reads again after a refused approval', async () => {
    const w = await open(debit);
    await submit('同意');
    expect(dialog('confirm')).toBeNull();
    expect(w.text()).toContain('founder-go-');
    approveCaseRequest.mockRejectedValueOnce(new Error('409'));
    await submit(); dialog('confirm').click(); await flushPromises();
    expect(w.find('form').exists()).toBe(false);
    getLoggedReview.mockResolvedValueOnce({ kind: 'debit_return', state: 'stale' });
    await w.get('button').trigger('click'); await flushPromises();
    expect(w.text()).toContain('要重新準備後才能核准');
  });
});
