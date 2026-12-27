import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Page from '../../pages/BugReportsPage.vue';
import { addBugComment, fetchBugDetail, fetchBugReports, reporterVerifyBug } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({
  fetchBugReports: vi.fn(async () => ({ data: [] })),
  addBugComment: vi.fn(),
  fetchBugDetail: vi.fn(),
  reporterVerifyBug: vi.fn(),
  getToken: () => '',
}));
vi.mock('../../api', () => ({ getParentFeedbackUnreadCount: async () => 0 }));

const latest = () => fetchBugReports.mock.calls.at(-1)[1];
const waiting = { id: 3, status: 'resolved', reporter_user_id: 42, title: '課表顯示' };
const feed = { total: 4, current_page: 1, last_page: 1, data: [
  { id: 4, status: 'closed', logged_not_done: true, title: '新增篩選' },
  waiting,
  { id: 2, status: 'in_progress', title: '補課時段' },
  { id: 1, status: 'closed', title: '課堂列表' },
] };
let page;
afterEach(() => {
  page?.unmount();
  vi.useRealTimers();
  localStorage.clear();
  vi.resetAllMocks();
});

describe('feedback status selection', () => {
  it.each(['teacher', 'super_admin'])('keeps logged feedback selected when narrowing the list for %s', async (userRole) => {
    page = mount(Page, { props: { branchId: 1, userRole } });
    await flushPromises();
    const logged = page.findAll('button').find((b) => b.text() === '已記錄未做');
    await logged.trigger('click');
    expect(latest().status).toBe('logged');
    await page.get('#advanced-report-filters-toggle').trigger('click');
    await page.get('#report-filter-sort').setValue('created_at_asc');
    expect(latest()).toMatchObject({ status: 'logged', sort: 'created_at_asc' });
    vi.useFakeTimers();
    await page.get('#report-filter-keyword').setValue('教材');
    await vi.advanceTimersByTimeAsync(400);
    expect(latest()).toMatchObject({ status: 'logged', keyword: '教材' });
    expect(logged.attributes('aria-pressed')).toBe('true');
    const status = page.get('#report-filter-status');
    expect(status.element.value).toBe('logged');
    await status.setValue('closed');
    expect(latest().status).toBe('closed');
    expect(logged.attributes('aria-pressed')).toBe('false');
    await status.setValue('');
    expect(latest().status).toBeUndefined();
  });

  it.each(['director', 'teacher'])('shows verification as the next action for the %s without changing the filter', async (userRole) => {
    fetchBugReports.mockResolvedValueOnce(feed);
    page = mount(Page, { props: { branchId: 1, userRole } });
    await flushPromises();
    expect(page.get('#report-row-4').text()).toContain('已記錄，還沒做');
    expect(page.get('#report-row-2').text()).toContain('處理中');
    expect(page.get('#report-row-1').text()).toContain('已關閉');
    const badge = page.get('#report-row-3 [data-slot="status-badge"]');
    expect(badge.text()).toBe('待我確認');
    expect(badge.attributes('data-tone')).toBe('warning');
    await page.findAll('button').find((b) => b.text() === '待我確認').trigger('click');
    expect(latest().status).toBe('resolved');
    await page.get('#advanced-report-filters-toggle').trigger('click');
    expect(page.get('#report-filter-status option:checked').text()).toBe('待我確認');
  });

  it('names the reporter in the admin inbox without asking the admin to accept', async () => {
    fetchBugReports.mockResolvedValueOnce(feed);
    page = mount(Page, { props: { branchId: 1, userRole: 'super_admin' } });
    await flushPromises();
    expect(page.get('#report-row-3').text()).toContain('待回報者確認');
    expect(page.text()).not.toContain('待我確認');
  });

  it.each([{}, { data: null }, { data: {} }, { data: [null] }, { data: [{ id: 0 }] },
    { data: [waiting, waiting] }, { data: [{ id: 3 }] }, { data: [], total: 1 }])(
    'offers retry for an invalid inbox %j', async (invalid) => {
      fetchBugReports.mockResolvedValueOnce(invalid).mockResolvedValueOnce(feed);
      page = mount(Page, { props: { branchId: 1, userRole: 'director' } });
      await flushPromises();
      const alert = page.get('[data-guide="bugs-list"] [role="alert"]');
      expect(alert.text()).toContain('無法載入');
      expect(page.text()).not.toContain('目前沒有意見與建議');
      await alert.get('button').trigger('click');
      await flushPromises();
      expect(page.get('#report-row-3').text()).toContain('待我確認');
      expect(fetchBugReports).toHaveBeenCalledTimes(2);
    },
  );

  it('still recognizes an actual empty list', async () => {
    page = mount(Page, { props: { branchId: 1, userRole: 'director' } });
    await flushPromises();
    expect(page.text()).toContain('目前沒有意見與建議');
  });

  it('returns to page one once when the last matching report leaves a later page', async () => {
    fetchBugReports.mockResolvedValueOnce({ ...feed, total: 21, last_page: 2 })
      .mockResolvedValueOnce({ data: [], total: 20, current_page: 2, last_page: 1 })
      .mockResolvedValueOnce(feed);
    page = mount(Page, { props: { branchId: 1, userRole: 'director' } });
    await flushPromises();
    page.get('[data-guide="bugs-list"]').element.scrollIntoView = vi.fn();
    await page.get('button[aria-label="下一頁"]').trigger('click');
    await flushPromises();
    expect(fetchBugReports.mock.calls.map(call => call[3])).toEqual([1, 2, 1]);
    expect(page.get('#report-row-3').text()).toContain('待我確認');
  });

  async function openWaiting() {
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 42 } }));
    fetchBugReports.mockResolvedValueOnce(feed);
    fetchBugDetail.mockResolvedValueOnce(waiting);
    page = mount(Page, { props: { branchId: 1, userRole: 'director' } });
    await flushPromises();
    await page.get('#report-row-3').trigger('click');
    await flushPromises();
    return page.get('.detail-card');
  }

  it.each([
    ['確認已修好', 'confirmed', 'closed', '已關閉'],
    ['問題仍存在', 'reopened', 'in_progress', '處理中'],
  ])('accepts a matching result for %s just once', async (label, verdict, status, display) => {
    const panel = await openWaiting();
    reporterVerifyBug.mockResolvedValueOnce({ ok: true, new_status: status });
    const action = panel.findAll('button').find(b => b.text() === label);
    await Promise.all([action.trigger('click'), action.trigger('click')]);
    await flushPromises();
    expect(reporterVerifyBug.mock.calls).toEqual([[3, verdict, '', 1]]);
    expect(panel.get('.detail-grid').text()).toContain(display);
    expect(panel.text()).not.toContain('待我確認');
  });

  it.each([{}, { ok: true, new_status: 'in_progress' }, { ok: false, new_status: 'closed' }, null])(
    'offers a read without repeating verification after an uncertain result %j', async (reply) => {
      const panel = await openWaiting();
      if (reply === null) reporterVerifyBug.mockRejectedValueOnce(new Error('connection closed'));
      else reporterVerifyBug.mockResolvedValueOnce(reply);
      await panel.get('textarea').setValue('保留這筆的草稿');
      await panel.findAll('button').find(b => b.text() === '確認已修好').trigger('click');
      await flushPromises();
      expect(panel.text()).not.toContain('已確認問題修復');
      expect(panel.text()).not.toContain('確認已修好');
      expect(panel.get('[role="alert"]').text()).toContain('確認結果');
      expect(panel.get('[role="alert"] button').text()).toBe('重新讀取');
      fetchBugDetail.mockResolvedValueOnce({ ...waiting, status: 'closed' });
      await panel.get('[role="alert"] button').trigger('click');
      await flushPromises();
      expect(panel.get('.detail-grid').text()).toContain('已關閉');
      expect(panel.get('textarea').element.value).toBe('保留這筆的草稿');
      expect(reporterVerifyBug).toHaveBeenCalledTimes(1);
      expect(fetchBugDetail).toHaveBeenCalledTimes(2);
    },
  );

  it('rejects a different report before showing controls or marking the selected row read', async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 42 } }));
    fetchBugReports.mockResolvedValueOnce(feed);
    fetchBugDetail.mockResolvedValueOnce({ ...waiting, id: 1, title: '非本案' }).mockResolvedValueOnce({
      ...waiting, status_logs: [{ id: 1, to_status: 'resolved' }],
    });
    page = mount(Page, { props: { branchId: 1, userRole: 'director' } });
    await flushPromises();
    await page.get('#report-row-3').trigger('click');
    await flushPromises();
    const card = page.get('.detail-card');
    expect(card.get('[role="alert"]').text()).toContain('無法載入');
    expect(card.text()).not.toContain('非本案');
    expect(card.text()).not.toContain('確認已修好');
    expect(localStorage.getItem('alltrue_bug_read_times')).toBeNull();
    await card.get('[role="alert"] button').trigger('click');
    await flushPromises();
    expect(card.text()).toContain('問題仍存在');
    expect(card.text()).toContain('確認已修好');
    expect(card.get('.detail-grid').text()).toContain('待我確認');
    expect(card.text()).toContain('已解決');
    expect(fetchBugDetail.mock.calls).toEqual([[3], [3]]);
    expect(reporterVerifyBug).not.toHaveBeenCalled();
  });
});

async function openForStaff() {
  const report = { ...feed.data[2], comments: [], resolve_reply_outcomes: { confirm: '確認已修好', reopen: '問題仍存在' } };
  fetchBugReports.mockResolvedValue(feed);
  fetchBugDetail.mockImplementation(async id => ({ ...report, id }));
  page = mount(Page, { props: { branchId: 1, userRole: 'super_admin' } });
  await flushPromises();
  await page.get('#report-row-2').trigger('click');
  await flushPromises();
}
const draft = () => page.get('#report-comment-draft');
const submit = () => page.get('.comment-form button:not(#report-comment-complete)');

describe('staff resolution drafts', () => {
  it('keeps the exact legacy editor draft intact and rejects a misleading outcome', async () => {
    await openForStaff();
    await page.get('#report-status-next').setValue('resolved');
    const body = '已修好並上線：修正課表。請重新整理頁面後確認；若已正常，請按「確認已修好」；若仍有問題，請按「問題仍存在」並簡述，我們會再追。';
    await draft().setValue(body.replace('若已正常', '若未正常'));
    expect(submit().element.disabled).toBe(true);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    for (const partial of [body.split('；若已正常')[0], body.split('；若仍有問題')[0]]) {
      await draft().setValue(partial);
      expect(submit().element.disabled).toBe(true);
      await page.get('#report-comment-complete').trigger('click');
      expect(draft().element.value).toBe(body);
      expect(submit().element.disabled).toBe(false);
      expect(page.find('#report-comment-complete').exists()).toBe(false);
    }
    expect(addBugComment).not.toHaveBeenCalled();
    await submit().trigger('click');
    await flushPromises();
    expect(addBugComment.mock.calls).toEqual([[2, body, false]]);
  });

  it('keeps the issue footer last and submits the completed public draft only on request', async () => {
    await openForStaff();
    const text = '已修好並上線。請再試一次。';
    const footer = '\n\n詳情：https://github.com/example/team/issues/123';
    await draft().setValue(text + footer);
    await page.get('#report-status-next').setValue('resolved');
    const internal = page.get('.comment-form input[type="checkbox"]');
    await internal.setValue(true);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    expect(draft().element.value).toBe(text + footer);
    await internal.setValue(false);
    expect(submit().element.disabled).toBe(true);
    await page.get('#report-comment-complete').trigger('click');
    const result = text + '\n正常請按「確認已修好」。仍有問題請按「問題仍存在」。' + footer;
    expect(draft().element.value).toBe(result);
    expect(page.find('#report-comment-draft-hint').exists()).toBe(false);
    expect(submit().element.disabled).toBe(false);
    expect(addBugComment).not.toHaveBeenCalled();
    await submit().trigger('click');
    await flushPromises();
    expect(addBugComment.mock.calls).toEqual([[2, result, false]]);
  });

  it('keeps the explicit invitation and only adds the missing outcome on request', async () => {
    await openForStaff();
    const text = '課表已更新。請再試一次。正常時按「確認已修好」。';
    await draft().setValue(text);
    await page.get('#report-status-next').setValue('resolved');
    expect(draft().element.value).toBe(text);
    expect(submit().element.disabled).toBe(true);
    await page.get('#report-comment-complete').trigger('click');
    const result = draft().element.value;
    expect(result.startsWith(text)).toBe(true);
    expect(result.split('確認已修好')).toHaveLength(2);
    expect(result).toContain('問題仍存在');
    expect(result.split('請再試一次')).toHaveLength(2);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    expect(submit().element.disabled).toBe(false);
    expect(addBugComment).not.toHaveBeenCalled();
    await submit().trigger('click');
    await flushPromises();
    expect(addBugComment.mock.calls).toEqual([[2, result, false]]);
  });

  it.each([
    '請先不要測了。',
    '請再試一次。問題仍未解決。',
    '已修好並上線。請再試一次。抱歉，目前仍然無法使用。',
    '請再試一次。請先等工程師通知。',
    '等我們處理好再試。',
    '先不要再操作這個功能。',
    '請待我們確認再操作。',
    '今天的聯絡窗口是教務處。',
    '正常請按「確認已修好」，仍有問題請按「問題仍存在」。',
    '已修好並上線。功能已關閉，請重新整理頁面。正常請按「確認已修好」，仍有問題請按「問題仍存在」。',
    '已修好並上線。請再試一次。更正：剛剛發錯單，請忽略。正常請按「確認已修好」，仍有問題請按「問題仍存在」。',
  ])('does not append an invitation to an ambiguous update: %s', async text => {
    await openForStaff();
    await page.get('#report-status-next').setValue('resolved');
    await draft().setValue(text);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    expect(submit().element.disabled).toBe(true);
    expect(page.get('#report-comment-draft-hint').text()).toContain('依範本告訴對方現在可以重試');
    expect(page.get('#report-comment-draft-hint').text()).not.toContain('請再試一次');
    expect(draft().element.value).toBe(text);
    await page.get('#report-status-next').setValue('');
    expect(submit().element.disabled).toBe(false);
    expect(draft().element.value).toBe(text);
    expect(addBugComment).not.toHaveBeenCalled();
  });

  it('asks staff to revise a contradictory resolve reply before sending', async () => {
    await openForStaff();
    await page.get('#report-status-next').setValue('resolved');
    const outcomes = '正常請按「確認已修好」，仍有問題請按「問題仍存在」。';
    await draft().setValue(`已修好但尚未上線。請再試一次。${outcomes}`);
    expect(page.get('#report-comment-draft-hint').text()).toContain('請確認修正已上線');
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    expect(submit().element.disabled).toBe(true);
    expect(addBugComment).not.toHaveBeenCalled();

    const corrected = `已修好並上線。請主任有空時再試一次。${outcomes}`;
    await draft().setValue(corrected);
    expect(page.find('#report-comment-draft-hint').exists()).toBe(false);
    expect(submit().element.disabled).toBe(false);
    await submit().trigger('click');
    await flushPromises();
    expect(addBugComment.mock.calls).toEqual([[2, corrected, false]]);
  });

  it('keeps internal and progress replies separate and refuses an untouched public template', async () => {
    await openForStaff();
    await page.get('#report-status-next').setValue('resolved');
    expect(submit().element.disabled).toBe(true);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    await draft().setValue('請先查核紀錄。');
    await page.get('.comment-form input[type="checkbox"]').setValue(true);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
    await submit().trigger('click');
    await flushPromises();
    expect(addBugComment.mock.calls).toEqual([[2, '請先查核紀錄。', true]]);
    await page.get('#report-status-next').setValue('closed');
    await draft().setValue('已收到。');
    expect(submit().element.disabled).toBe(false);
    expect(page.find('#report-comment-complete').exists()).toBe(false);
  });

  it('submits once, preserves edits while pending, and allows an explicit retry after rejection', async () => {
    await openForStaff();
    let release;
    addBugComment.mockImplementationOnce(() => new Promise(r => { release = r; }));
    await draft().setValue('正在核對。');
    await Promise.all([submit().trigger('click'), submit().trigger('click')]);
    expect(submit().element.disabled).toBe(true);
    expect(addBugComment).toHaveBeenCalledTimes(1);
    await draft().setValue('下一段尚未完成。');
    release();
    await flushPromises();
    expect(draft().element.value).toBe('下一段尚未完成。');
    addBugComment.mockRejectedValueOnce(new Error('synthetic failure'));
    await submit().trigger('click');
    await flushPromises();
    expect(draft().element.value).toBe('下一段尚未完成。');
    expect(submit().element.disabled).toBe(false);
    expect(addBugComment).toHaveBeenCalledTimes(2);
  });

  it('keeps requests separate across reports and refuses another send on returning to the first', async () => {
    await openForStaff();
    let release;
    addBugComment.mockImplementationOnce(() => new Promise(r => { release = r; }));
    await draft().setValue('第一張。');
    await submit().trigger('click');
    await page.get('#report-row-3').trigger('click');
    await flushPromises();
    await draft().setValue('第二張。');
    expect(submit().element.disabled).toBe(false);
    await page.get('#report-row-2').trigger('click');
    await flushPromises();
    await draft().setValue('回來後的草稿。');
    expect(submit().element.disabled).toBe(true);
    release();
    await flushPromises();
    expect(draft().element.value).toBe('回來後的草稿。');
    expect(submit().element.disabled).toBe(false);
    expect(addBugComment).toHaveBeenCalledTimes(1);
  });
});
