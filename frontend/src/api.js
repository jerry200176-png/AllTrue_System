import { supabase } from './supabase';
import { trackedFetch as fetch } from './lib/loadingBar';
import { reportExpiredParentLogin } from './composables/useParentSession';

const API_BASE = (import.meta.env.VITE_API_BASE || '/api') + '/v1';

export class ParentApiError extends Error {
  constructor(message, status = 0, data = null) {
    super(message);
    this.name = 'ParentApiError';
    this.status = Number(status) || 0;
    this.data = data;
  }
}

// Pass the login for calls that use one: a 401 then means the server ended it. Sign-in calls pass none.
async function readParentResponse(res, fallback, token = '') {
  const data = await res.json().catch(() => ({}));
  if (res.status === 401 && token) reportExpiredParentLogin(token);
  if (!res.ok) throw new ParentApiError(data?.message || fallback, res.status, data);
  return data;
}

// --- Parent Portal (使用後端 /api/v1/parent/*) ---
export async function parentLogin(credentials) {
  const payload = { Phone: String(credentials.Phone || '').trim() };
  const sid = Number(credentials.StudentID);
  const name = String(credentials.Name || '').trim();
  if (sid > 0) payload.StudentID = sid;
  if (name) payload.Name = name;
  const res = await fetch(`${API_BASE}/parent/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await readParentResponse(res, '還沒登入成功，請再試一次');
  return { token: data.token, student: data.student, students: data.students || null, identityGroups: data.identity_groups || [] };
}

export async function getParentDashboard(token, { lrPage = 1, lrPerPage = 10, scope = 'all', campusId = null } = {}) {
  const params = new URLSearchParams({ lr_page: lrPage, lr_per_page: lrPerPage });
  if (scope) params.set('scope', scope);
  if (campusId) params.set('campus_id', campusId);
  const res = await fetch(`${API_BASE}/parent/dashboard?${params}`, {
    headers: { Authorization: `Bearer ${token}` },
  });
  const data = await readParentResponse(res, '資料暫時載入不了，請稍後再看');
  return data;
}

export async function parentLoginLine(accessToken, campusId = null) {
  const payload = { access_token: accessToken };
  if (campusId) payload.campus_id = Number(campusId);
  const res = await fetch(`${API_BASE}/parent/login-line`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await readParentResponse(res, 'LINE 還沒登入成功，請再試一次');
  return { token: data.token, student: data.student, students: data.students || null, identityGroups: data.identity_groups || [] };
}

export async function parentSwitchStudent(token, studentId) {
  const res = await fetch(`${API_BASE}/parent/switch-student`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ student_id: studentId }),
  });
  const data = await readParentResponse(res, '還沒切換成功，請再試一次', token);
  return data;
}

export async function parentRequestLeave(token, sessionId, { reason = '' } = {}) {
  const res = await fetch(`${API_BASE}/parent/sessions/${sessionId}/leave`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ reason: String(reason || '').trim() }),
  });
  const data = await readParentResponse(res, '請假還沒送出，請再試一次，或直接和分校聯絡', token);
  return data;
}

// 家長端：孩子某一週（週一到週日）的讀書任務，唯讀。weekStart 省略 = 本週。
export async function getParentStudyTasks(token, weekStart) {
  const q = weekStart ? `?week_start=${encodeURIComponent(weekStart)}` : '';
  const res = await fetch(`${API_BASE}/parent/study-tasks${q}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  return readParentResponse(res, '讀書任務暫時載入不了，請稍後再看', token);
}

// 家長端：孩子最近 3 次已關閉段考的分數和老師的話，唯讀。
export async function getParentExamResults(token) {
  const res = await fetch(`${API_BASE}/parent/exam-results`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  return readParentResponse(res, '段考成績暫時載入不了，請稍後再看', token);
}

// 家長端（#6225）：可以填分數的段考，和目前填了什麼。
export async function getParentExamReportable(token) {
  const res = await fetch(`${API_BASE}/parent/exam-reportable`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  return readParentResponse(res, '段考資料暫時載入不了，請稍後再看', token);
}

export async function reportParentExamScore(token, roundId, payload) {
  const res = await fetch(`${API_BASE}/parent/exam-rounds/${roundId}/self-report`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify(payload),
  });
  return readParentResponse(res, '分數沒有送出，請再試一次', token);
}

export async function getParentNotificationPreferences(token) {
  const res = await fetch(`${API_BASE}/parent/notification-preferences`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  const data = await readParentResponse(res, '通知設定暫時載入不了，請稍後再試', token);
  return data;
}

export async function setParentNotificationPreferences(token, { learningFeedbackPush }) {
  const res = await fetch(`${API_BASE}/parent/notification-preferences`, {
    method: 'PUT',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
    },
    body: JSON.stringify({ learning_feedback_push: !!learningFeedbackPush }),
  });
  const data = await readParentResponse(res, '通知設定還沒存好，請再試一次', token);
  return data;
}

export async function listExceptionWorkflows(token, { branchId, type, status, signal } = {}) {
  const params = new URLSearchParams();
  if (branchId) params.set('branch_id', String(branchId));
  if (type) params.set('type', String(type));
  if (status) params.set('status', String(status));
  const res = await fetch(`${API_BASE}/exception-workflows?${params}`, {
    signal,
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '無法取得補課案件');
  if (!Array.isArray(data?.data) || (data.meta?.count !== undefined && data.meta.count !== data.data.length)) {
    throw new Error('暫時無法核對請假案件，請重新整理。');
  }
  return data.data;
}

export async function getExceptionWorkflow(token, workflowId) {
  const res = await fetch(`${API_BASE}/exception-workflows/${workflowId}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '無法取得案件詳情');
  return data?.data || null;
}

export async function generateExceptionWorkflowCandidates(token, workflowId, { startDate, endDate, limit = 20 }) {
  const res = await fetch(`${API_BASE}/exception-workflows/${workflowId}/generate-candidates`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ start_date: startDate, end_date: endDate, limit }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '產生候選時段失敗');
  return data?.data || {};
}

export async function confirmExceptionWorkflowCandidate(token, workflowId, candidateId) {
  const res = await fetch(`${API_BASE}/exception-workflows/${workflowId}/confirm-candidate`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ candidate_id: candidateId }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '確認補課時段失敗');
  return data?.data || {};
}

export async function waiveExceptionWorkflow(token, workflowId, { reason = '' } = {}) {
  const res = await fetch(`${API_BASE}/exception-workflows/${workflowId}/waive`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ reason }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '標記不補課失敗');
  return data?.data || {};
}

export async function rejectExceptionWorkflow(token, workflowId, { reason }) {
  const res = await fetch(`${API_BASE}/exception-workflows/${workflowId}/reject`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ reason }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '退回請假申請失敗');
  return data?.data || {};
}

export async function upsertParentLearningRecordFeedback(token, learningRecordId, content) {
  const res = await fetch(`${API_BASE}/parent/learning-records/${learningRecordId}/feedback`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ content }),
  });
  const data = await readParentResponse(res, '留言還沒送出，請再試一次', token);
  return data.feedback;
}

// 家長端：取得某筆評量回饋（含老師/主任回覆串），同時標記家長已讀。
export async function getParentLearningRecordFeedback(token, learningRecordId) {
  const res = await fetch(`${API_BASE}/parent/learning-records/${learningRecordId}/feedback`, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
  });
  const data = await readParentResponse(res, '留言暫時載入不了，請稍後再看', token);
  return data.feedback;
}

// 家長端：對既有回饋追問（雙向對話）。
export async function parentReplyLearningRecordFeedback(token, learningRecordId, content) {
  const res = await fetch(`${API_BASE}/parent/learning-records/${learningRecordId}/feedback/reply`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ content }),
  });
  const data = await readParentResponse(res, '還沒送出，請再試一次', token);
  return data.reply;
}

// 員工端（老師/主任）：回覆家長回饋。
export async function replyLearningRecordFeedback(token, feedbackId, content) {
  const res = await fetch(`${API_BASE}/learning-record-feedbacks/${feedbackId}/reply`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ content }),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '回覆失敗');
  return data.reply;
}

// 員工端：取得某筆回饋的回覆串。
export async function getLearningRecordFeedbackReplies(token, feedbackId) {
  const res = await fetch(`${API_BASE}/learning-record-feedbacks/${feedbackId}/replies`, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '載入回覆失敗');
  return data?.data || [];
}

export async function submitParentFeedback(token, { category, content, rating }) {
  const res = await fetch(`${API_BASE}/parent/feedback`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
    body: JSON.stringify({ category, content, rating: rating || null }),
  });
  const data = await readParentResponse(res, '剛剛沒有送出，請再試一次', token);
  return data;
}

export async function getParentFeedbackList(token, { campusId, category, page = 1 } = {}) {
  const params = new URLSearchParams({ page });
  if (campusId) params.set('campus_id', campusId);
  if (category) params.set('category', category);
  const res = await fetch(`${API_BASE}/parent-feedback?${params}`, {
    headers: { Authorization: `Bearer ${token}` },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '載入失敗');
  return data;
}

export async function getParentFeedbackUnreadCount(token, campusId) {
  const params = campusId ? `?campus_id=${campusId}` : '';
  const res = await fetch(`${API_BASE}/parent-feedback/unread-count${params}`, {
    headers: { Authorization: `Bearer ${token}` },
  });
  const data = await res.json().catch(() => ({}));
  return data?.count ?? 0;
}

export async function markParentFeedbackRead(token, id) {
  const res = await fetch(`${API_BASE}/parent-feedback/${id}/mark-read`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${token}` },
  });
  if (!res.ok) throw new Error('標記失敗');
}

export async function getPaymentMessage(token, studentId) {
  const res = await fetch(`${API_BASE}/parent/payment-message/${studentId}`, {
    headers: { Authorization: `Bearer ${token}` },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '無法取得繳費訊息');
  return data;
}

// --- Students ---
export async function getStudents(filters = {}) {
  let query = supabase.from('students').select('*');
  if (filters.name) query = query.ilike('name', `%${filters.name}%`);
  // Add other filters as needed
  const { data, error } = await query;
  if (error) throw error;
  return data;
}

export async function createStudent(student) {
  const { data, error } = await supabase.from('students').insert([{
    name: student.name,
    phone: student.Phone, // Mapped from frontend 'Phone' to DB 'phone' if needed, but schema uses lowercase usually. Schema says 'phone'.
    remaining_lessons: 0,
    smart_rates: {}
  }]).select().single();

  if (error) throw error;
  return data;
}

export async function updateStudent(id, updates) {
  const { data, error } = await supabase.from('students').update(updates).eq('id', id).select();
  if (error) throw error;
  return data;
}

// --- Classes (Schedules) ---
export async function getStudentClasses(filters = {}) {
  let query = supabase.from('schedules').select('*');
  if (filters.student_id) query = query.eq('student_id', filters.student_id);
  if (filters.teacher_id) query = query.eq('teacher_id', filters.teacher_id);

  const { data, error } = await query;
  if (error) throw error;
  return data;
}

export async function createStudentClass(classData) {
  // Logic to determine rate from smart memory would go here or in a separate function before calling this.
  const { data, error } = await supabase.from('schedules').insert([{
    student_id: classData.StudentID,
    course_id: classData.SubjectID, // Assuming mapping
    teacher_id: classData.TeacherID,
    start_time: classData.StartDate, // Needs proper formatting
    end_time: classData.EndDate,
    class_type: classData.ClassType === 'regular' ? '1v1' : '1v2', // Simple mapping
    rate: 0, // Should be fetched
    status: 'scheduled'
  }]).select().single();

  if (error) throw error;
  return data;
}

// --- Attendance ---
async function getAuthToken() {
  const { data: { session } } = await supabase.auth.getSession();
  return session?.access_token;
}

export async function getAttendance(filters = {}) {
  const token = await getAuthToken();
  const params = new URLSearchParams(filters).toString();
  const response = await fetch(`/api/v1/attendance?${params}`, {
    headers: {
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`
    }
  });
  if (!response.ok) throw new Error('Failed to fetch attendance');
  return await response.json();
}

export async function createAttendance(form) {
  const token = await getAuthToken();
  const response = await fetch('/api/v1/attendance', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`
    },
    body: JSON.stringify(form)
  });
  if (!response.ok) throw new Error('Failed to create attendance');
  return await response.json();
}

// --- Learning Records ---
export async function getLearningRecords(filters = {}) {
  let query = supabase.from('evaluations').select('*, schedules(*)');
  if (filters.teacher_id) {
    // This is complex in Supabase syntax for nested filtering, usually done by filtered join.
    // query = query.eq('schedules.teacher_id', filters.teacher_id);
  }
  const { data, error } = await query;
  return data || [];
}

export async function createLearningRecord(form) {
  const { data, error } = await supabase.from('evaluations').insert([{
    schedule_id: form.ClassSessionID, // Assuming mapping
    content: form.Content,
    status: 'pending'
  }]).select().single();
  if (error) throw error;
  return data;
}

export async function updateLearningRecord(id, updates) {
  const { data, error } = await supabase.from('evaluations').update(updates).eq('id', id).select();
  if (error) throw error;
  return data;
}

export async function approveLearningRecord(id, context) {
  // This should ideally be a server-side function (RPC) to handle transaction (deduction).
  // For now, checking client-side.

  // 1. Update evaluation status
  const { error: evalError } = await supabase.from('evaluations').update({ status: 'approved', approved_at: new Date() }).eq('id', id);
  if (evalError) throw evalError;

  // 2. Deduct lesson (Tricky to do client side securely, but for prototype:)
  // Need to fetch schedule to get student_id
  // Then update student remaining_lessons
  return { success: true };
}

export function requestLearningRecordChanges(id, data = {}) {
  // Implementation for requesting changes
  return { success: true };
}

export function rejectLearningRecord(id, data = {}) {
  // Implementation for rejecting record
  return { success: true };
}


// --- Finance ---
export async function getInvoices(filters = {}) {
  const token = await getAuthToken();
  if (!token) {
    return { data: [], error: '請先登入' };
  }
  const params = new URLSearchParams();
  const sid = filters.student_id;
  if (sid != null && sid !== '' && Number.isFinite(Number(sid))) {
    params.set('student_id', String(Number(sid)));
  }
  if (filters.status) params.set('status', filters.status);
  if (filters.branch_id != null && filters.branch_id !== '') {
    params.set('branch_id', String(Number(filters.branch_id)));
  }
  const response = await fetch(`/api/v1/invoices?${params}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  let json = {};
  try {
    json = await response.json();
  } catch {
    json = {};
  }
  if (!response.ok) {
    return {
      data: [],
      error: json.message || json.error || `載入失敗（${response.status}）`,
    };
  }
  const rows = Array.isArray(json.data) ? json.data : (Array.isArray(json) ? json : []);
  return { data: rows, error: null, meta: json };
}

export async function createInvoice(data) {
  return { id: 'mock-invoice' };
}

export async function getTeacherPayroll(params) {
  return { teachers: [] };
}

// --- Alerts ---
export async function getTuitionAlerts() {
  return { low_balance: [], monthly_renewal: [] };
}

// --- Misc ---
export async function getLatestUnknownRfid() {
  return null;
}

export async function uploadExcel(type, file) {
  console.log('Upload not supported in Supabase frontend-only mode yet');
  return { success: false, message: 'Not implemented' };
}

export async function downloadExport(type) {
  console.log('Export not supported');
}

export async function getPendingSwipes() {
  const token = await getAuthToken();
  const response = await fetch('/api/v1/pending-swipes', {
    headers: {
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`
    }
  });
  if (!response.ok) throw new Error('Failed to fetch pending swipes');
  return await response.json();
}

export async function assignPendingSwipeStudent(id, studentId) {
  const token = await getAuthToken();
  const response = await fetch(`/api/v1/pending-swipes/${id}/assign-student`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`
    },
    body: JSON.stringify({ StudentID: studentId })
  });
  if (!response.ok) throw new Error('Failed to assign student');
  return await response.json();
}

export async function matchPendingSwipe(id, classSessionId) {
  const token = await getAuthToken();
  const response = await fetch(`/api/v1/pending-swipes/${id}/match`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`
    },
    body: JSON.stringify({ ClassSessionID: classSessionId })
  });
  if (!response.ok) throw new Error('Failed to match swipe');
  return await response.json();
}

export async function dismissPendingSwipe(id) {
  const token = await getAuthToken();
  const response = await fetch(`/api/v1/pending-swipes/${id}`, {
    method: 'DELETE',
    headers: {
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`
    }
  });
  if (!response.ok) throw new Error('Failed to dismiss swipe');
  return await response.json();
}

export async function getApiClients() {
  return [];
}

export async function createApiClient(data) {
  return { id: 'mock-key', api_key: 'mock-key-123' };
}

export async function revokeApiClient(id) {
  return { success: true };
}

export async function getCampuses() {
  return [];
}

async function admissionFetch(path, { token = '', method = 'GET', body } = {}) {
  const res = await fetch(API_BASE + path, {
    method,
    headers: {
      Accept: 'application/json',
      ...(body ? { 'Content-Type': 'application/json' } : {}),
      ...(token ? { Authorization: 'Bearer ' + token } : {}),
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '招生資料操作失敗');
  return data;
}

export async function getAdmissionBranches() {
  return admissionFetch('/branches');
}

export async function submitAdmissionInquiry(payload) {
  return admissionFetch('/admission-inquiries', { method: 'POST', body: payload });
}

export async function getAdmissionInquiries(token, branchId, status, page = 1, work = '') {
  const params = new URLSearchParams({ campus_id: String(branchId) });
  if (status) params.set('status', status);
  if (page > 1) params.set('page', String(page));
  if (work) params.set('work', work);
  return admissionFetch('/admission-inquiries?' + params.toString(), { token });
}

export async function getAdmissionInquiry(token, inquiryId) {
  return admissionFetch('/admission-inquiries/' + inquiryId, { token });
}

export async function admissionAction(token, inquiryId, action, payload = {}) {
  return admissionFetch('/admission-inquiries/' + inquiryId + '/' + action, { token, method: 'POST', body: payload });
}

// 試聽暫留 (in-app #575): director/super_admin only; the server scopes rows to the caller's campuses.
export async function getTrialHolds(token, from, to) {
  return (await admissionFetch('/trial-holds?' + new URLSearchParams({ from, to }).toString(), { token }))?.data || [];
}

export async function createTrialHold(token, payload) {
  return admissionFetch('/trial-holds', { token, method: 'POST', body: payload });
}

export async function cancelTrialHold(token, holdId) {
  return admissionFetch('/trial-holds/' + holdId + '/cancel', { token, method: 'POST' });
}

export async function getAdmissionTeachers(token, branchId) {
  const res = await fetch(API_BASE + '/teachers?branch_id=' + encodeURIComponent(branchId), {
    headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '老師資料載入失敗');
  return Array.isArray(data) ? data : (data?.data || data?.teachers || []);
}

export async function convertAdmissionTrial(token, trialCourseId, payload) {
  return admissionFetch('/student-classes/' + trialCourseId + '/convert-trial', { token, method: 'POST', body: payload });
}

// --- Nightly Reconcile (super_admin only) ---
export async function getReconcileLatest(token) {
  const res = await fetch('/api/v1/admin/reconcile/latest', {
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: 'application/json',
    },
  });
  if (res.status === 404) return null;
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '無法取得對帳報告');
  return data?.data ?? null;
}

/** One page of every mismatch row in the latest live report (#4044). */
export async function getReconcileRows(token, page = 1, perPage = 200) {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  const res = await fetch(`/api/v1/admin/reconcile/latest/rows?${query}`, {
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: 'application/json',
    },
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data?.message || '無法取得對帳明細');
  return { rows: Array.isArray(data?.data) ? data.data : [], meta: data?.meta || {} };
}

export async function createParentTelegramBindCode(token) {
  const res = await fetch(`${API_BASE}/parent/telegram-bind-code`, {
    method: 'POST',
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  return readParentResponse(res, '綁定碼還沒準備好，請再試一次', token);
}
