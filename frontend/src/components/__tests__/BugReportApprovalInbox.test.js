// ABOUTME: Checks that the report inbox shows each report's number and one place listing what waits for head-office approval (#6933).
// ABOUTME: Covers the number on rows and the detail title, searching by number, the waiting filter with its count, and its empty state.
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Page from '../../pages/BugReportsPage.vue';
import { approveCaseRequest, fetchBugDetail, fetchBugReports, getLoggedReview } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({
  fetchBugReports: vi.fn(), fetchBugDetail: vi.fn(), getLoggedReview: vi.fn(),
  approveCaseRequest: vi.fn(), approveLoggedReview: vi.fn(), addBugComment: vi.fn(), reporterVerifyBug: vi.fn(), getToken: () => '',
}));
vi.mock('../../api', () => ({ getParentFeedbackUnreadCount: async () => 0 }));

const waitingRow = { id: 687, title: '堂數多扣', status: 'in_progress', awaiting_approval: true };
const plainRow = { id: 21, title: '排課頁面空白', status: 'new', awaiting_approval: false };
const list = (rows, count) => ({ total: rows.length, current_page: 1, last_page: 1, data: rows, awaiting_approval_count: count });
let page;
async function open(userRole, rows = [waitingRow, plainRow], count = 1) {
  fetchBugReports.mockResolvedValue(list(rows, userRole === 'super_admin' ? count : undefined));
  page = mount(Page, { props: { branchId: 1, userRole }, attachTo: document.body });
  await flushPromises();
}
const waitingFilter = () => page.find('[data-testid="awaiting-approval-filter"]');
const lastFilters = () => fetchBugReports.mock.calls.at(-1)[1];
afterEach(() => { page?.unmount(); document.body.innerHTML = ''; localStorage.clear(); vi.resetAllMocks(); vi.useRealTimers(); });

describe('report number', () => {
  it('shows the number on every row and on the detail title', async () => {
    await open('director');
    expect(page.get('#report-row-687').text()).toContain('#687');
    expect(page.get('#report-row-21').text()).toContain('#21');
    fetchBugDetail.mockResolvedValue({ ...waitingRow, description: '合成', comments: [], attachments: [], status_logs: [] });
    await page.get('#report-row-687').trigger('click');
    await flushPromises();
    expect(page.get('.detail-card [data-testid="report-number"]').text()).toBe('回報編號 #687');
    expect(page.get('.detail-card h3').text()).toBe('堂數多扣');
  });

  it.each(['687', '#687'])('searches %s across every status', async (keyword) => {
    vi.useFakeTimers();
    await open('super_admin');
    expect(lastFilters().status).toBe('new,triaged,in_progress');
    await page.get('#report-filter-keyword').setValue(keyword);
    vi.advanceTimersByTime(400);
    await flushPromises();
    expect(lastFilters()).toEqual({ keyword });
  });

  it('keeps the status filter for a search by words', async () => {
    vi.useFakeTimers();
    await open('super_admin');
    await page.get('#report-filter-keyword').setValue('堂數 687');
    vi.advanceTimersByTime(400);
    await flushPromises();
    expect(lastFilters()).toEqual({ status: 'new,triaged,in_progress', keyword: '堂數 687' });
  });
});

describe('reports waiting for head-office approval', () => {
  it('offers one filter with the count and marks the waiting rows', async () => {
    await open('super_admin');
    expect(waitingFilter().text()).toContain('待我核准');
    expect(waitingFilter().text()).toContain('1 筆');
    // On a phone the four status filters must stay on one row, so this is not a fifth one.
    expect(page.findAll('[aria-label="意見與建議狀態篩選"] button')).toHaveLength(4);
    expect(page.get('#report-row-687').text()).toContain('待我核准');
    expect(page.get('#report-row-21').text()).not.toContain('待我核准');

    await waitingFilter().trigger('click');
    await flushPromises();
    expect(lastFilters()).toEqual({ status: 'awaiting_approval' });
    expect(waitingFilter().attributes('aria-pressed')).toBe('true');
    await waitingFilter().trigger('click');
    await flushPromises();
    expect(lastFilters()).toEqual({ status: 'new,triaged,in_progress' });
  });

  it('opens the approval card from the row and refreshes the list once approved', async () => {
    await open('super_admin');
    fetchBugDetail.mockResolvedValue({ ...waitingRow, description: '合成', comments: [], attachments: [], status_logs: [] });
    getLoggedReview.mockResolvedValue({
      kind: 'debit_return', state: 'ready', request_id: 'request-9', commit_sha: 'b'.repeat(40), student: '合成學生', subject: '數學',
      plan: '合成方案', lesson_date: '2026-12-16', lesson_start: '19:00', lesson_end: '21:00',
      before: { used: 8, remaining: 0 }, after: { used: 7, remaining: 1 },
    });
    approveCaseRequest.mockResolvedValue({ status: 'approved', request_id: 'request-9' });
    await page.get('#report-row-687').trigger('click');
    await flushPromises();
    const card = page.get('form[aria-label="核准退回扣堂"]');
    await card.get('input').setValue('founder-go-test');
    await card.trigger('submit');
    await flushPromises();
    fetchBugReports.mockClear();
    fetchBugReports.mockResolvedValue(list([plainRow], 0));
    document.querySelector('[data-testid="confirm-dialog-confirm"]').click();
    await flushPromises();
    expect(fetchBugReports).toHaveBeenCalledTimes(1);
    expect(waitingFilter().exists()).toBe(false);
  });

  it('says so when nothing waits', async () => {
    await open('super_admin', [plainRow], 0);
    expect(waitingFilter().exists()).toBe(false);
    fetchBugReports.mockResolvedValue(list([], 0));
    await page.get('#report-filter-status').setValue('awaiting_approval');
    await flushPromises();
    expect(lastFilters()).toEqual({ status: 'awaiting_approval' });
    expect(page.get('[aria-label="回報列表"]').text()).toContain('目前沒有等你核准的回報');
    expect(waitingFilter().attributes('aria-pressed')).toBe('true');
  });

  it.each(['director', 'teacher'])('is not offered to a %s', async (userRole) => {
    await open(userRole, [{ ...waitingRow, awaiting_approval: undefined }]);
    expect(waitingFilter().exists()).toBe(false);
    expect(page.find('#report-filter-status option[value="awaiting_approval"]').exists()).toBe(false);
    expect(page.get('#report-row-687').text()).not.toContain('待我核准');
  });
});
