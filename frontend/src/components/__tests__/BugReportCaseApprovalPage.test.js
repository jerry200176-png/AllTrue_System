// ABOUTME: Checks on which reports the inbox asks for a request waiting for head-office approval (#6913).
// ABOUTME: Only a super admin asks, never for a held report, and only for a closed one that is logged but not done.
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Page from '../../pages/BugReportsPage.vue';
import { fetchBugDetail, fetchBugReports, getLoggedReview } from '../../lib/bugReportsApi';

vi.mock('../../lib/bugReportsApi', () => ({
  fetchBugReports: vi.fn(), fetchBugDetail: vi.fn(), getLoggedReview: vi.fn(),
  approveCaseRequest: vi.fn(), approveLoggedReview: vi.fn(), addBugComment: vi.fn(), reporterVerifyBug: vi.fn(), getToken: () => '',
}));
vi.mock('../../api', () => ({ getParentFeedbackUnreadCount: async () => 0 }));

const waiting = {
  kind: 'debit_return', state: 'ready', request_id: 'request-9', commit_sha: 'b'.repeat(40), student: '合成學生', subject: '數學',
  plan: '合成方案', lesson_date: '2026-12-16', lesson_start: '19:00', lesson_end: '21:00',
  before: { used: 8, remaining: 0 }, after: { used: 7, remaining: 1 },
};
let page;
async function openReport(userRole, report) {
  const row = { id: 21, title: '堂數多扣', status: 'in_progress', ...report };
  fetchBugReports.mockResolvedValue({ total: 1, current_page: 1, last_page: 1, data: [row] });
  fetchBugDetail.mockResolvedValue({ ...row, description: '合成', comments: [], attachments: [], status_logs: [] });
  getLoggedReview.mockResolvedValue(waiting);
  page = mount(Page, { props: { branchId: 1, userRole }, attachTo: document.body });
  await flushPromises();
  await page.get('#report-row-21').trigger('click');
  await flushPromises();
  expect(page.get('.detail-card').text()).toContain('堂數多扣');
}
const card = () => page.find('form[aria-label="核准退回扣堂"]');
afterEach(() => { page?.unmount(); document.body.innerHTML = ''; localStorage.clear(); vi.resetAllMocks(); });

describe('where a waiting approval is offered', () => {
  it.each(['new', 'triaged', 'in_progress', 'resolved'])('asks and shows it on a %s report', async (status) => {
    await openReport('super_admin', { status });
    expect(getLoggedReview).toHaveBeenCalledExactlyOnceWith(21);
    expect(card().text()).toContain('8 → 7');
  });

  it('keeps the review of a closed report that is logged but not done', async () => {
    await openReport('super_admin', { status: 'closed', product_loop: { logged_not_done: true } });
    expect(getLoggedReview).toHaveBeenCalledTimes(1);
  });

  it.each([
    ['director', {}],
    ['teacher', {}],
    ['super_admin', { status: 'closed' }],
    ['super_admin', { safety_hold: true }],
  ])('asks nothing for %s on %o', async (userRole, report) => {
    await openReport(userRole, report);
    expect(getLoggedReview).not.toHaveBeenCalled();
    expect(card().exists()).toBe(false);
  });
});
