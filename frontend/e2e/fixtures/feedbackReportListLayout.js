// @ts-check

/** @param {import('@playwright/test').Page} page */
export function installFeedbackReportListLayoutMock(page) {
  const reports = [
    { title: '附件內容顯示不全', status: 'in_progress' },
    { title: '上課提醒需要補充', status: 'resolved' },
  ].map(({ title, status }, index) => ({
    id: 101 + index, title, status, severity: 'medium', reporter_name: '測試人員',
    created_at: '2026-12-03T09:00:00Z', updated_at: '2026-12-03T10:00:00Z',
  }));
  return page.route('**/api/v1/bugs?**', route => route.fulfill({
    json: { data: reports, total: reports.length, current_page: 1, last_page: 1 },
  }));
}
