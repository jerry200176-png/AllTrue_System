// @ts-check
export const TEACHER_WORKBENCH_NAMES = ['歐陽子安', '范姜宜蓁'];

/** @param {import('@playwright/test').Page} page */
export async function installTeacherWorkbenchLayoutMock(page) {
  await page.addInitScript(() => sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token'));
  // Same local date the page uses (localTodayYmd); a Taipei date breaks 00:00–08:00 Taipei on UTC runners.
  const today = await page.evaluate(() => new Date().toLocaleDateString('sv-SE'));
  const sessions = TEACHER_WORKBENCH_NAMES.map((student_name, index) => ({
    id: index + 101, class_session_id: index + 101, student_id: index + 51,
    student_class_id: index + 201, student_name, branch_id: 1, subject_name: '數學',
    session_date: today, start_time: '09:00', end_time: '10:00', status: 'scheduled',
    learning_record_status: 'missing',
  }));
  await page.route('**/api/v1/**', async route => {
    const endpoint = new URL(route.request().url()).pathname;
    const json = value => route.fulfill({ json: value });
    if (endpoint.endsWith('/me')) return json({ id: 9001, role: 'teacher', name: '測試老師', campuses: [1], must_change_password: false });
    if (endpoint.endsWith('/branches')) return json({ data: [{ id: 1, name: '測試分校' }] });
    if (endpoint.endsWith('/class-sessions/projection')) return json({ api_kind: 'projection', completeness: 'full', data: sessions, by_class: {} });
    if (endpoint.endsWith('/me/today-attendance')) {
      const date = await page.evaluate(() => new Date().toLocaleDateString('sv-SE', { timeZone: 'Asia/Taipei' }));
      return json({ api_kind: 'teacher_today_attendance', date, projected_count: 0,
        data: sessions.map(row => ({ ...row, session_date: date })) });
    }
    if (endpoint.endsWith('/class-sessions')) return json({ data: sessions, total: sessions.length });
    if (endpoint.endsWith('/me/learning-pending-summary')) return json({ total: sessions.length });
    if (endpoint.endsWith('/me/awaiting-reply-count')) return json({ awaiting_reply_count: 0 });
    if (endpoint.endsWith('/me/week-hours')) return json({ from: today, to: today, hours: 6.5, lessons: 4 });
    if (endpoint.endsWith('/teacher-attendance/today')) {
      return json({ status: 'normal', sign_in_dt: `${today} 08:40:00`, first_class_start_time: '09:00' });
    }
    return json({ data: [] });
  });
}
