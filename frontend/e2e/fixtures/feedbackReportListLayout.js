// @ts-check

const reports = [
  { title: '附件內容顯示不全', status: 'in_progress' },
  { title: '上課提醒需要補充', status: 'resolved' },
].map(({ title, status }, index) => ({
  id: 101 + index, title, status, severity: 'medium', reporter_name: '測試人員',
  created_at: '2026-12-03T09:00:00Z', updated_at: '2026-12-03T10:00:00Z',
}));

/** @param {import('@playwright/test').Page} page */
export function installFeedbackReportListLayoutMock(page) {
  return page.route('**/api/v1/bugs?**', route => route.fulfill({
    json: { data: reports, total: reports.length, current_page: 1, last_page: 1 },
  }));
}

/** @param {import('@playwright/test').Page} page */
export async function installFeedbackReportDetailLayoutMock(page) {
  await installFeedbackReportListLayoutMock(page);
  await page.route('**/api/v1/bugs/101', route => route.fulfill({ json: {
    ...reports[0],
    description: '在手機開啟回報時，附圖下方的說明被裁切。希望能看完說明後繼續回覆。',
    comments: [{
      id: 201, author_name: '測試人員', created_at: '2026-12-03T10:00:00Z',
      body: '已收到，會確認附圖與說明的直向版面。', is_internal_note: false,
    }],
    attachments: [],
    status_logs: [],
  } }));
}
