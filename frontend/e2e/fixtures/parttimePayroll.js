export const teacher = {
  teacher_id: 701,
  teacher_name: '王老師',
  total_hours: 24,
  high_hours: 8,
  junior_hours: 6,
  elementary_hours: 10,
  tutoring_hours: 0,
  total_salary: 18500,
  session_count: 12,
  rule_source: 'branch_default',
};

const longTeacher = {
  ...teacher,
  teacher_name: '這是一個很長的兼職老師姓名用來驗證手機折行與展開操作仍然可達',
};

export const summary = {
  total_salary: 18500,
  total_hours: 24,
  teacher_count: 1,
  avg_hourly_rate: 770,
  lock_status: 'draft',
  anomaly_count: 0,
};

export const sessions = {
  sessions: [{
    learning_record_id: 9001,
    session_date: '2026-09-10',
    student_name: '測試學生甲',
    subject: '數學',
    level_key: 'junior',
    level_label: '國中',
    class_type: 'one_on_one',
    hours: 2,
    base_rate: 700,
    headcount_bonus: 0,
    effective_rate: 700,
    concurrency_bonus_amount: 0,
    session_salary: 1400,
  }],
  teacher: { total_salary: 18500, session_count: 12 },
  meta: { current_page: 1, last_page: 1 },
};

export async function installPayrollDirectorMock(page, campuses = [{ id: 1, name: '內湖分校', code: 'neihu' }]) {
  await page.route('**/api/v1/**', route => {
    const pathname = new URL(route.request().url()).pathname;
    if (pathname.endsWith('/me/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
    if (pathname.endsWith('/campuses') || pathname.endsWith('/branches')) return route.fulfill({ json: campuses });
    if (pathname.endsWith('/me')) {
      return route.fulfill({ json: {
        id: 9001, name: 'E2E Director', role: 'director', campuses: campuses.map(campus => campus.id), capabilities: [],
      } });
    }
    if (route.request().method() !== 'GET') return route.abort();
    return route.fulfill({ json: { data: [] } });
  });
}

export async function installParttimePayrollMock(page) {
  await page.addInitScript(() => { window.__parttimePayrollRetryAllowed = false; });
  // #4979: the 行政加給 add row loads the campus part-time teacher list (GET /teachers).
  await page.route('**/api/v1/teachers**', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: '[]' }));
  await page.route('**/api/v1/finance/parttime-payroll**', async (route) => {
    const request = route.request();
    const url = request.url();
    if (request.method() !== 'GET') throw new Error('Unexpected payroll write: ' + request.method() + ' ' + url);
    if (new URL(url).pathname.endsWith('/export')) {
      return route.fulfill({
        body: '老師,薪資\n王老師,18500',
        contentType: 'text/csv;charset=utf-8',
        headers: { 'Content-Disposition': 'attachment; filename="payroll-fixture.csv"' },
      });
    }
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (url.includes('/sessions')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(sessions) });
    if (url.includes('/rules')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ base_rates: { high: 700, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50, defaults: { base_rates: { high: 700, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50 } }) });
    if (url.includes('/teacher-rules')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ use_branch_default: true, base_rates: { high: 700, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50, history: [] }) });
    if (mode === 'loading') await new Promise((resolve) => setTimeout(resolve, 700));
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__parttimePayrollRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ error: '兼職薪資資料暫時無法載入' }) });
    }
    if (mode === 'layout') {
      const secondTeacher = { ...teacher, teacher_id: 702, teacher_name: '歐陽子安', total_hours: 12, total_salary: 9000 };
      return route.fulfill({ json: {
        summary: { ...summary, teacher_count: 2, total_hours: 36, total_salary: 27500 },
        teachers: [teacher, secondTeacher],
      } });
    }
    if (mode === 'empty') return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ summary, teachers: [] }) });
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ summary, teachers: mode === 'long' ? [longTeacher] : [teacher] }) });
  });
}
