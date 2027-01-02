// Mock-mode API (used only when no staging proxy is configured): login/session/branches/parent
// bills on top of the shared Playwright mocks. Fake data only.
import { installApiMocks, PARENT_DASHBOARD } from '../e2e/fixtures/ui-foundation/apiMocks.js';
export const ROLES = {
  director: { id: 9001, role: 'director', name: '示範主任' },
  teacher: { id: 9002, role: 'teacher', name: '示範老師' },
};
const CAMPUSES = [{ id: 1, name: '內湖分校', code: 'neihu' }, { id: 2, name: '東湖分校', code: 'donghu' }];
const PAGE_BY_APP_PAGE = {
  'teacher-home': 'teacher', 'course-mgmt': 'course', 'tuition-collect': 'tuition',
  calendar: 'calendar', attendance: 'attendance', students: 'students', teachers: 'teachers', learning: 'learning',
};
export const sessionFor = (key) => ({
  access_token: `preview-${key}-token`,
  token: `preview-${key}-token`,
  user: { ...ROLES[key], campuses: [1, 2], must_change_password: false },
});
const PARENT_PREVIEW = {
  ...PARENT_DASHBOARD,
  students: [{ id: 2000, name: '測試學生甲' }],
  invoices_available: true, amount_due: 6000, amount_due_status: 'unpaid', amount_due_count: 1, amount_due_date: null,
  invoices: [
    { id: 1, StudentClassID: 9401, IssueDate: '2026-11-01', TotalAmount: 6000, amount_due: 6000, amount_applied: 0, Status: 'unpaid', campus_name: '內湖分校' },
    { id: 2, StudentClassID: 9401, IssueDate: '2026-10-01', TotalAmount: 6000, amount_due: 0, amount_applied: 6000, Status: 'paid', campus_name: '內湖分校' },
  ],
  upcoming_sessions: [{ id: 6201, SessionDate: '2026-11-12', StartTime: '16:00', EndTime: '17:00', Status: 'scheduled', Subject: '數學' }],
  attendance_history: [{ id: 5001, date: '2026-11-05', time: '16:00–17:00', subject: '數學', teacher_name: '測試老師', Status: 'present', status_label: '出席' }],
};
const PARENT_STUDY_TASKS = [
  { id: 1, title: '預習第五單元（分數的乘法）', kind: 'preview', due_date: '2026-11-09', minutes: 30, done_at: '2026-11-09' },
  { id: 2, title: '數學習作第 12 到 14 頁', kind: 'homework', due_date: '2026-11-11', minutes: 45, done_at: '2026-11-11' },
  { id: 3, title: '訂正上次小考的錯題並請家人簽名', kind: 'correction', due_date: '2026-11-13', minutes: null, done_at: null },
  { id: 4, title: '複習第四單元', kind: 'review', due_date: '2026-11-13', minutes: 20, done_at: null },
  { id: 5, title: '英文單字第 3 回', kind: 'other', due_date: '2026-11-15', minutes: 15, done_at: null },
];
const PARENT_EXAM_RESULTS = [
  { id: 4, title: '115-1 第二次段考', exam_date: '2026-12-01', grade: 8, subjects: [
    { name: '數學', max_score: 100, score: 72, is_absent: false, parent_comment: null },
  ] },
  { id: 3, title: '114-2 第二次段考', exam_date: '2026-05-12', grade: 7, subjects: [
    { name: '國文', max_score: 100, score: 79, is_absent: false, parent_comment: null },
    { name: '數學', max_score: 120, score: 88, is_absent: false, parent_comment: null },
  ] },
  { id: 1, title: '115-1 第一次段考', exam_date: '2026-10-15', grade: 8, subjects: [
    { name: '國文', max_score: 100, score: 86, is_absent: false, parent_comment: '閱讀題進步很多。\n作文可以再多寫一段自己的想法。' },
    { name: '數學', max_score: 100, score: 72.5, is_absent: false, parent_comment: null },
    { name: '英文', max_score: 100, score: null, is_absent: true, parent_comment: '這次請假，下週會補做考卷。' },
  ] },
];
// #6225 填段考分數: one empty subject, one filled by the student, one with two different numbers. Kept in memory per page load.
const examCell = (score, source, pending) => ({
  score, is_absent: false, source, needs_check: pending != null,
  pending_score: pending ?? null, pending_is_absent: false, pending_source: pending != null ? 'parent' : null,
});
// 學習檔案 (成績 and 報告 tabs): two school years of 數學 and one lesson note.
const timelineScore = (id, date, title, grade, score, subject = '數學') => ({ type: 'exam_score', id, round_id: id, date, title, grade, subject, exam_subject: subject, score, max_score: 100, is_absent: false });
const STUDENT_TIMELINE = [
  { type: 'evaluation', id: 91, course_id: 30, date: '2026-12-05', subject: '數學', progress: '一元二次方程式應用題', approval_status: 'approved', session_status: 'attended', has_substantive_progress: true,
    stuck_points: '題目文字長的時候，找不到要假設哪個未知數', remedy: '先圈出已知和要求的，再畫線段圖', next_check: '獨立列出兩題應用題的式子' },
  timelineScore(82, '2026-12-01', '115-1 第二次段考', 8, 72), timelineScore(81, '2026-10-15', '115-1 第一次段考', 8, 65),
  timelineScore(83, '2026-12-01', '115-1 第二次段考', 8, 80, '英文'), timelineScore(80, '2026-05-12', '114-2 第二次段考', 7, 70),
];
const EXAM_SUBJECTS = [{ id: 21, name: '國文', max_score: 100 }, { id: 22, name: '數學', max_score: 100 }, { id: 23, name: '英文', max_score: 100 }];
const EXAM_CELLS = { 21: examCell(null, null), 22: examCell(72, 'student'), 23: examCell(81, 'student', 85) };
const EXAM_ROUND = { id: 2, title: '八上第二次段考', exam_date: '2026-12-01', status: 'published', grade_ids: [8], entry_deadline: null, subjects: EXAM_SUBJECTS };
const ASSISTANT_COURSES = [[5101, 2000, '測試學生甲', 1, '10:00', '12:00'], [5102, 2002, '王小明', 3, '16:00', '18:00']]
  .map(([id, student_id, student_name, day_of_week, start_time, end_time]) => ({ id, student_id, student_name, day_of_week, start_time, end_time,
    subject: 'Math', class_type: 'one_on_one', teacher_id: 3000, teacher_name: '測試老師', duration_hours: 2, status: 'active', stop: 0 }));
const ASSISTANT_TEACHERS = [[3000, '測試老師'], [3001, '陳示範'], [3002, '林示範']].map(([id, name]) => ({ id, name, username: name, status: 'active', branch_id: 1, branch_ids: [1, 2] }));
function assistantLessons(url) {
  const day = new Date(`${url.searchParams.get('start')}T12:00:00Z`);
  const end = new Date(`${url.searchParams.get('end')}T12:00:00Z`);
  const rows = [];
  for (; day <= end; day.setUTCDate(day.getUTCDate() + 1)) {
    for (const c of ASSISTANT_COURSES.filter((x) => x.day_of_week === day.getUTCDay())) {
      const session_date = day.toISOString().slice(0, 10);
      rows.push({ ...c, id: c.id * 100000 + Number(session_date.slice(2).replace(/-/g, '')) % 100000, student_class_id: c.id, session_date, status: 'scheduled', branch_id: 1 });
    }
  }
  return rows;
}
// Today's two lessons on the 點名 page (apiMocks.js), so 「測試學生乙 今天 到了」 finds one whatever today is.
function rollCallToday() {
  const session_date = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Taipei' }).format(new Date());
  return [[901, 801, 2000, '測試學生甲', '16:00', '17:00', 'Math'], [902, 802, 2001, '測試學生乙', '18:00', '19:00', 'English']]
    .map(([id, student_class_id, student_id, student_name, start_time, end_time, subject]) => ({ id, student_class_id, student_id, student_name, start_time, end_time, subject, session_date, teacher_name: '測試老師', status: 'scheduled', branch_id: 1 }));
}
const cache = new Map();
async function handlerFor(mode, page) {
  const key = `${mode}:${page}`;
  if (!cache.has(key)) {
    const hs = [];
    await installApiMocks({ route: (_g, h) => hs.push(h) }, mode, page);
    cache.set(key, hs[0]);
  }
  return cache.get(key);
}
// 假期加課: made-up students, on for 內湖分校 only. Decisions are kept in memory per page load.
const SEASON_ROWS = [
  ['測試甲生', '國三', '數學', '一對一', [['stuck', '二次函數頂點式還要老師提示', '2026-12-19'], ['exam', '五月會考', null]], ['2027-01-22 14:00 16:00', '2027-01-26 14:00 16:00', '2027-01-29 14:00 16:00']],
  ['測試乙生', '國二', '英文', '一對三', [['score', '段考 84 分降到 66 分', '2026-12-01']], ['2027-01-23 10:00 12:00 shared', '2027-01-30 10:00 12:00 shared']],
  ['測試歐陽丙', '高三', '物理', '一對一', [['overdue', '「電磁感應」原本 12/13 要上完，還沒上完', '2026-12-13']], ['2027-01-21 18:00 20:00', '2027-01-28 18:00 20:00']],
  ['測試丁生', '國一', '數學', '一對三', [['stuck', '一元一次方程式應用題列不出式子', '2026-12-24']], ['2027-01-25 16:00 18:00 booked', '2027-01-28 16:00 18:00']],
  ['測試戊生', '高二', '化學', '一對一', [['stuck', '莫耳濃度換算還不會自己做', '2026-12-22']], ['2027-01-27 18:00 20:00']],
  ['測試己生', '國一', '英文', '一對三', [['closure', '2/5（五）固定的課遇到過年停課', '2027-02-05']], ['2027-01-24 10:00 12:00 shared']],
].map(([student_name, grade_label, subject, class_type_label, reasons, slots], i) => {
  const at = slots.map((slot) => slot.split(' ')).map(([date, start_time, end_time, shared]) => ({ date, start_time, end_time, shared: shared === 'shared', booked: shared === 'booked' }));
  return {
    student_id: 2100 + i, student_name, grade_label, course_id: 9500 + i, subject, teacher_name: '測試老師', class_type_label, slots: at,
    reasons: reasons.map(([kind, text, on]) => ({ kind, text, on })),
    message: `家長您好，${student_name}最近的${subject}：${reasons[0][1]}。\n寒假想幫孩子加課：\n${at.map((x) => `${x.date.slice(5).replace('-', '/')} ${x.start_time}–${x.end_time}`).join('\n')}\n請問這些時間可以嗎？`,
    ...([{ open_lessons: 0, book: 'pull', book_via: 'add-session' }, { open_lessons: 0, book: 'renew', book_via: null }][i] ?? { open_lessons: i === 2 ? null : 4, book: 'open', book_via: 'manual-sessions' }),
    pulls: i ? [] : ['2027-03-30', '2027-03-26', '2027-03-23'].map((date) => ({ date, start_time: '18:00', subject })),
    only_closure: reasons.every(([kind]) => kind === 'closure'), decision: ['approved', 'skipped'][i - 3] ?? null, parent_answer: i === 3 ? 'yes' : null,
  };
});
/** @returns {Promise<{status:number, body:any}|null>} null = no mock (caller fails closed) */
export async function previewResponse(url, req) {
  const p = url.pathname.replace(/^\/api\/v1/, '');
  const auth = req.headers.get('Authorization') || '';
  const role = (/preview-(director|teacher)-token/.exec(auth) || [])[1] || 'director';
  const ok = (body) => ({ status: 200, body });
  if (p === '/auth/login') {
    const account = String((await req.clone().json().catch(() => ({}))).account || '').toLowerCase();
    return ok({ data: { session: sessionFor(account.includes('teacher') ? 'teacher' : 'director') } });
  }
  if (p === '/parent/login') return ok({ token: 'preview-parent-token', student: PARENT_PREVIEW.student, students: PARENT_PREVIEW.students, identity_groups: [] });
  if (p === '/me') return ok({ ...ROLES[role], campuses: [1, 2], must_change_password: false, capabilities: [], email: 'demo@example.invalid' });
  if (p === '/campuses' || p === '/branches') return ok(CAMPUSES);
  if (p.startsWith('/parent/dashboard')) return ok(PARENT_PREVIEW);
  if (p === '/parent/study-tasks') {
    const ws = url.searchParams.get('week_start') || '2026-11-09';
    return ok({ week_start: ws, week_end: ws, data: ws === '2026-11-09' ? PARENT_STUDY_TASKS : [] });
  }
  if (p === '/parent/exam-results') return ok({ data: PARENT_EXAM_RESULTS });
  if (p === '/parent/exam-reportable') return ok({ data: [{ ...EXAM_ROUND, subjects: EXAM_SUBJECTS.map((x) => ({ ...x, ...EXAM_CELLS[x.id] })) }] });
  if (p === `/parent/exam-rounds/${EXAM_ROUND.id}/self-report`) {
    const b = await req.clone().json();
    EXAM_CELLS[b.exam_round_subject_id] = { ...examCell(b.score, b.reporter), is_absent: b.is_absent };
    return ok({ status: 'created', message: '已送出，老師會收到通知。' });
  }
  if (/^\/students\/\d+\/learning-timeline$/.test(p)) return ok({ items: STUDENT_TIMELINE, coverage: { limit_per_source: 300, capped_sources: [] } });
  if (/^\/students\/\d+\/(learning-plans|exam-periods)$/.test(p)) return ok({ data: [] });
  // #6468 主任助理: one student whose Wednesday lesson matches the example sentences, on the home page and on the calendar.
  const appPage = new URLSearchParams(location.search).get('app_page') || '';
  if (role === 'director' && ['', 'director', 'calendar'].includes(appPage)) {
    if (p === '/teachers') return ok({ data: ASSISTANT_TEACHERS });
    if (p.startsWith('/teachers/')) {
      return ok({ busy_slots: [], teachers: url.searchParams.getAll('teacher_ids[]').map((id) => ({ teacher_id: Number(id), busy_slots: [] })) });
    }
    if (/^\/student-classes\/\d+\/add-session\/check$/.test(p)) return ok({ can_add: true, is_ended: false, conflict_type: 'none' }); // a read sent as POST
    if (p === '/schedule-chain') return ok({ enabled: true, notes_count: 0 });
    if (p === '/class-sessions/projection') return ok({ api_kind: 'projection', completeness: 'full', data: [...assistantLessons(url), ...(appPage === 'calendar' ? [] : rollCallToday())], by_class: {} });
    if (p === '/teacher-leaves/preview') { // a read sent as POST
      const { teacher_id, date_start, date_end } = await req.clone().json();
      const days = new URL(`?start=${date_start}&end=${date_end}`, url);
      return ok({ truncated: false, sessions: assistantLessons(days).filter((x) => x.teacher_id === Number(teacher_id)).map((x) => ({ ...x, class_session_id: x.id, subject_name: '數學' })) });
    }
    if (p === '/schedules/leave-successor-shift/preview') return ok({ applicable: false }); // a read sent as POST
    if (p === '/schedules/leave-cascade-preview') { // a read sent as POST
      const { schedule_date } = await req.clone().json();
      return ok({ policy: 'KEEP_FUTURE_DATES_APPEND_TAIL', leave_session_date: schedule_date, future_dates_unchanged: true, moves: [], vacated: [],
        append: null, extended_end_date: null, contract_end_date: null, next_billable_session: null });
    }
    if (p === '/class-sessions' && appPage === 'calendar') {
      const data = assistantLessons(url).filter((x) => [null, String(x.student_class_id)].includes(url.searchParams.get('student_class_id')));
      return ok({ data, total: data.length, current_page: 1, last_page: 1 });
    }
    if (p === '/students' && appPage === 'calendar') return ok({ data: ASSISTANT_COURSES.map((c) => ({ id: c.student_id, name: c.student_name })), total: 2, last_page: 1 });
    if (p === '/student-classes' && appPage === 'calendar') return ok({ data: ASSISTANT_COURSES, total: 2, last_page: 1 });
  }
  if (p === '/season-plan') {
    if (url.searchParams.get('branch_id') !== '1') return ok({ enabled: false });
    const count = (key) => SEASON_ROWS.filter((x) => (x.decision ?? (x.only_closure ? 'closure_only' : 'open')) === key).length;
    const season = { key: 'winter-2027', name: '寒假', starts_on: '2027-01-21', ends_on: '2027-02-10', closed_dates: ['2027-02-04'] };
    const counts = Object.fromEntries(['open', 'approved', 'skipped', 'closure_only'].map((key) => [key, count(key)]));
    return ok({ enabled: true, season, counts, ...(url.searchParams.get('summary') ? {} : { items: SEASON_ROWS }) });
  }
  if (p === '/season-plan/decision') {
    const { student_id, decision, parent_answer } = await req.clone().json();
    const { slots, message } = Object.assign(SEASON_ROWS.find((x) => x.student_id === student_id), { decision, parent_answer });
    return ok({ decision, parent_answer, slots, message });
  }
  if (p === '/exam-rounds') return ok({ data: [EXAM_ROUND] });
  if (p === `/exam-rounds/${EXAM_ROUND.id}/students`) {
    return ok({ data: [{
      student_id: 2000, student_name: '測試學生甲', filled_subject_count: 2, required_subject_count: 3, is_complete: false,
      scores: EXAM_SUBJECTS.map((x) => ({ exam_round_subject_id: x.id, parent_comment: null, edited: false, ...EXAM_CELLS[x.id] })),
    }] });
  }
  // Same endpoint serves different pages: pick the page-specific shared mock from ?app_page=.
  const page = PAGE_BY_APP_PAGE[new URLSearchParams(location.search).get('app_page') || ''] || '';
  const handler = await handlerFor(page ? 'normal' : 'dashboard', page);
  let out = null;
  const route = {
    request: () => ({ url: () => url.href, method: () => req.method, headers: () => Object.fromEntries(req.headers) }),
    fulfill: ({ status = 200, body = '' }) => { out = { status, body: body ? JSON.parse(body) : {} }; },
    unmocked: () => {},
  };
  await handler(route);
  return out;
}
