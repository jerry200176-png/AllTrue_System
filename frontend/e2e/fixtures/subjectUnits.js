const payload = {
  scope: { role: 'director', campus_ids: [1] },
  totals: {
    regular_subject_count: 7.5,
    tutoring_trial_subject_count: 1.5,
    payroll_subject_count: 9,
    final_payroll_subject_count: 1.13,
    regular_hours: 16,
    tutoring_trial_hours: 3,
    session_count: 12,
  },
  teacher_contributions: [
    { teacher_id: 701, teacher_name: '王老師', raw_subject_count: 6, payroll_subject_count: 0.75, campus_proportion_pct: 66.67 },
    { teacher_id: 702, teacher_name: '李老師', raw_subject_count: 3, payroll_subject_count: 0.38, campus_proportion_pct: 33.33 },
  ],
  days: [
    { date: '2026-09-10', regular_subject_count: 4, tutoring_trial_subject_count: 1, payroll_subject_count: 5, session_count: 7 },
    { date: '2026-09-11', regular_subject_count: 3.5, tutoring_trial_subject_count: 0.5, payroll_subject_count: 4, session_count: 5 },
  ],
  entries: [
    { teacher_id: 701, teacher_name: '王老師', date: '2026-09-10', campus_id: 1, campus_name: '內湖分校', subject_id: 11, subject_name: '國中數學', regular_subject_count: 1.5, tutoring_trial_subject_count: 0, payroll_subject_count: 1.5, session_count: 2 },
    { teacher_id: 701, teacher_name: '王老師', date: '2026-09-10', campus_id: 1, campus_name: '內湖分校', subject_id: 12, subject_name: '高中英文', regular_subject_count: 1.5, tutoring_trial_subject_count: 0.5, payroll_subject_count: 2, session_count: 3,
      lessons: [{ start_time: '14:00', student_name: '測試學生', class_type: 'tutoring', hours: 1, weighted: 0.5 }],
    },
    { teacher_id: 702, teacher_name: '李老師', date: '2026-09-11', campus_id: 1, campus_name: '內湖分校', subject_id: 13, subject_name: '國小自然', regular_subject_count: 1, tutoring_trial_subject_count: 0, payroll_subject_count: 1, session_count: 2 },
  ],
};

function emptyPayload(role = 'director') {
  return {
    scope: { role, campus_ids: [1] },
    totals: { regular_subject_count: 0, tutoring_trial_subject_count: 0, payroll_subject_count: 0, final_payroll_subject_count: 0, regular_hours: 0, tutoring_trial_hours: 0, session_count: 0 },
    teacher_contributions: [],
    days: [],
    entries: [],
  };
}

export async function installSubjectUnitsMock(page, { loadingResponse } = {}) {
  await page.addInitScript(() => { window.__subjectUnitsRetryAllowed = false; });
  await page.route('**/api/v1/branches', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify([{ id: 1, name: '內湖分校', code: 'neihu' }]),
  }));
  await page.route('**/api/v1/finance/subject-units/timeline**', async (route) => {
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (mode === 'loading') await loadingResponse;
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__subjectUnitsRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'subject units unavailable' }) });
    }
    if (mode === 'empty') return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(emptyPayload()) });
    if (mode === 'full-month') {
      const days = Array.from({ length: 31 }, (_, index) => ({
        ...payload.days[0],
        date: `2026-10-${String(index + 1).padStart(2, '0')}`,
      }));
      const entries = [
        { ...payload.entries[0], date: '2026-10-01' },
        { ...payload.entries[2], date: '2026-10-31' },
      ];
      return route.fulfill({ json: { ...payload, days, entries } });
    }
    const role = new URL(page.url()).searchParams.get('role') || 'director';
    if (role === 'teacher') {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ ...payload, scope: { role: 'teacher', campus_ids: [1] }, teacher_contributions: [payload.teacher_contributions[0]] }),
      });
    }
    if (mode === 'long') {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          ...payload,
          teacher_contributions: payload.teacher_contributions.map((teacher) => ({ ...teacher, teacher_name: '這是一個很長的老師姓名用來驗證手機明細卡片折行與操作仍然可達' })),
          entries: payload.entries.map((entry) => ({
            ...entry,
            teacher_name: '這是一個很長的老師姓名用來驗證手機明細卡片折行與操作仍然可達',
            campus_name: 'LongCampusNameWithAnUnbrokenWordThatMustWrapOnPortraitScreens',
            subject_name: '這是一個很長的科目名稱用來驗證手機版內容不會被裁切',
          })),
        }),
      });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(payload) });
  });
}
