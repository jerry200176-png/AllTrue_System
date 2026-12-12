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
  invoices: [
    { id: 1, IssueDate: '2026-11-01', TotalAmount: 6000, Status: 'unpaid', campus_name: '內湖分校' },
    { id: 2, IssueDate: '2026-10-01', TotalAmount: 6000, Status: 'paid', campus_name: '內湖分校' },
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
const EXAM_SUBJECTS = [{ id: 21, name: '國文', max_score: 100 }, { id: 22, name: '數學', max_score: 100 }, { id: 23, name: '英文', max_score: 100 }];
const EXAM_CELLS = { 21: examCell(null, null), 22: examCell(72, 'student'), 23: examCell(81, 'student', 85) };
const EXAM_ROUND = { id: 2, title: '八上第二次段考', exam_date: '2026-12-01', status: 'published', grade_ids: [8], entry_deadline: null, subjects: EXAM_SUBJECTS };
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
