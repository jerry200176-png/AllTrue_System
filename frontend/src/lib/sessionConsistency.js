import { FINAL_LEAVE_STATUSES, LEAVE_STATUSES, SESSION_STATUS_LABELS } from './sessionStatus.js';

export const NON_FILLABLE_LEARNING_STATUSES = new Set([
  'absent',
  ...LEAVE_STATUSES,
  'cancelled',
]);

export function buildTeacherClassParams({ branchId, perPage = 200 } = {}) {
  const params = new URLSearchParams({ per_page: String(perPage) });
  const bid = Number(branchId || 0);
  if (bid > 0) params.set('branch_id', String(bid));
  return params;
}

export function learningSessionStatusLabel(status) {
  const s = String(status || '').toLowerCase();
  if (s === 'approved') return '已審';
  if (s === 'pending') return '待審';
  if (s === 'changes_requested') return '待修改';
  if (s === 'rejected') return '已退回';
  if (s === 'absent') return '缺席';
  if (LEAVE_STATUSES.has(s) && s !== 'leave_requested') return '請假';
  if (s === 'leave_requested') return '請假(待審)';
  if (s === 'cancelled') return '取消';
  if (s === 'substituted') return '代課';
  return '未填';
}

/**
 * class-sessions coalesce null LR status to the literal string "missing".
 * That string is truthy, so `learningRecordStatus || recordStatus` never
 * falls back to a LearningRecords list row — teacher schedule stays 「未填」
 * after a successful submit while the director queue shows pending.
 */
export function normalizeLearningRecordStatus(status) {
  const s = String(status || '').toLowerCase().trim();
  if (!s || s === 'missing') return '';
  return s;
}

export function resolveLearningSessionState({
  sessionStatus,
  learningRecordStatus,
  recordStatus,
  recordHasBody = false,
  learningRecordBodyFilled = false,
  isSubstituted = false,
  sessionStarted = false,
} = {}) {
  const normalizedSessionStatus = String(sessionStatus || '').toLowerCase();
  let apiStatus = normalizeLearningRecordStatus(learningRecordStatus);
  let listStatus = normalizeLearningRecordStatus(recordStatus);
  // Backfill creates empty Status=pending drafts. Those must not win over
  // class-sessions "missing" and look like a teacher already submitted.
  if (!apiStatus && listStatus === 'pending' && !recordHasBody) {
    listStatus = '';
  }
  const apiBodyFilled = !!learningRecordBodyFilled;
  if (apiStatus === 'pending' && !apiBodyFilled && !recordHasBody) {
    apiStatus = '';
  }
  const baseStatus = apiStatus || listStatus || 'missing';
  let formStatus = baseStatus;

  if (normalizedSessionStatus === 'absent') formStatus = 'absent';
  if (LEAVE_STATUSES.has(normalizedSessionStatus) && normalizedSessionStatus !== 'leave_requested') formStatus = 'leave';
  // 請假申請待審核（in-app #194 / GitHub #1099）：出缺勤管理與課表與評量必須同一認定
  // ——顯示「請假(待審)」、暫不需填評量；若審核退回，堂次回 scheduled 後自動恢復未填。
  if (normalizedSessionStatus === 'leave_requested') formStatus = 'leave_requested';
  if (normalizedSessionStatus === 'cancelled') formStatus = 'cancelled';
  if (isSubstituted) formStatus = 'substituted';

  const isNonFillable = NON_FILLABLE_LEARNING_STATUSES.has(formStatus) || isSubstituted;
  const fillLocked = isNonFillable || !sessionStarted;
  let fillLockReason = '';
  if (formStatus === 'absent') fillLockReason = '此堂已標記缺席，無需填寫評量';
  else if (formStatus === 'leave') fillLockReason = '此堂已請假，無需填寫評量';
  else if (formStatus === 'leave_requested') fillLockReason = '請假申請審核中，暫不需填寫評量';
  else if (formStatus === 'cancelled') fillLockReason = '此堂已取消，無需填寫評量';
  else if (isSubstituted) fillLockReason = '此堂已由代課老師處理';
  else if (fillLocked) fillLockReason = '上課開始後開放填寫';

  return {
    formStatus,
    label: learningSessionStatusLabel(formStatus),
    fillLocked,
    fillLockReason,
    recordIdAllowed: !isNonFillable,
    isAbsent: formStatus === 'absent',
    isLeave: formStatus === 'leave',
    isCancelled: formStatus === 'cancelled',
  };
}

export function attendanceSessionStatusLabel(status) {
  const s = String(status || '').toLowerCase();
  if (s === 'attended' || s === 'present') return '到班';
  if (s === 'late') return '遲到';
  if (s === 'absent') return '缺席';
  if (LEAVE_STATUSES.has(s) && s !== 'leave_requested') return '請假';
  if (s === 'leave_requested') return '請假(待審)';
  if (s === 'cancelled') return '取消';
  return '已處理';
}

const ATTENDED_LIKE_STATUSES = ['attended', 'present', 'late'];

function normalizeSessionRow(row) {
  const status = String(row?.status || row?.Status || '').toLowerCase();
  const rawNote = String(row?.note || row?.Note || '').trim();
  // A leave-deferral provenance note (e.g. "請假自動順延") lives on the session for
  // its whole lifetime; once the student actually attends it becomes contradictory.
  // Only surface the note marker for non-attended states. (#555)
  const statusNote = ATTENDED_LIKE_STATUSES.includes(status) ? '' : rawNote;
  return {
    class_session_id: Number(row?.id || 0),
    student_id: Number(row?.student_id || row?.StudentID || 0),
    student_class_id: Number(row?.student_class_id || row?.StudentClassID || 0),
    course_stop: Number(row?.course_stop ?? row?.Stop ?? 0) === 1 ? 1 : 0,
    course_session_count: Number(row?.course_session_count ?? row?.SessionCount ?? 0),
    teacher_id: Number(row?.teacher_id || row?.TeacherID || 0),
    branch_id: Number(row?.branch_id || row?.CampusID || 0),
    session_date: String(row?.session_date || row?.SessionDate || '').slice(0, 10),
    start_time: String(row?.start_time || row?.StartTime || '').slice(0, 5),
    end_time: String(row?.end_time || row?.EndTime || '').slice(0, 5),
    student_name: row?.student_name || '',
    subject_name: row?.subject_name || '',
    subject_review_required: row?.subject_review_required === true,
    teacher_name: row?.teacher_name || '',
    status,
    status_label: attendanceSessionStatusLabel(status),
    status_note: statusNote,
  };
}

/**
 * Prefer active course (Stop=0), then real contract (SessionCount>0) over ghost shell,
 * then newer StudentClassID.
 * Aligns attendance pending list with TeacherHome student-slot collapse
 * (2026-07-18 Xindian duplicate pending rows / R20 / #189 family).
 */
export function attendanceSlotPreference(row) {
  const stop = Number(row?.course_stop ?? 0) === 1 ? 0 : 1_000_000_000;
  const sessionCount = Number(row?.course_session_count ?? 0);
  const substance = sessionCount > 0 ? 1_000_000 : 0;
  const scId = Number(row?.student_class_id || 0);
  const csId = Number(row?.class_session_id || row?.id || 0);
  return stop + substance + scId + csId / 1e9;
}

function studentSlotKey(row) {
  const studentId = Number(row?.student_id || row?.StudentID || 0);
  const date = String(row?.session_date || row?.SessionDate || '').slice(0, 10);
  const start = String(row?.start_time || row?.StartTime || '').slice(0, 5);
  if (!(studentId > 0 && date && start)) return '';
  return `${studentId}|${date}|${start}`;
}

function keepPreferredSlot(map, key, candidate) {
  const prev = map.get(key);
  if (!prev || attendanceSlotPreference(candidate) >= attendanceSlotPreference(prev)) {
    map.set(key, candidate);
  }
}

// The leave flow issues a date receipt. Ordinary marks identify the lesson and its status.
export function matchesAttendanceReceipt(receipt, lesson, status) {
  if (status === 'leave') {
    return !!lesson.session_date && receipt?.leave_session_date === lesson.session_date && receipt?.status_label === '請假';
  }
  const id = lesson.class_session_id;
  return Number.isSafeInteger(id) && id > 0 && receipt?.Status === status
    && (receipt.ClassSessionID === id || receipt.ClassSessionID === String(id));
}

export function classifyAttendanceSessionRows(rows = []) {
  const totalBest = new Map();
  const pendingBest = new Map();
  const statusBest = new Map();
  let incomplete = false;

  for (const row of rows) {
    const status = String(row?.status || row?.Status || '').toLowerCase();
    if (['cancelled', ...FINAL_LEAVE_STATUSES].includes(status)) continue;
    const key = studentSlotKey(row);
    if (!key) continue;
    keepPreferredSlot(totalBest, key, normalizeSessionRow(row));
  }

  for (const row of rows) {
    const normalized = normalizeSessionRow(row);
    const key = studentSlotKey(normalized);
    if (!key || !(normalized.class_session_id > 0 && normalized.student_id > 0 && normalized.student_class_id > 0)) {
      if (normalized.status !== 'cancelled' && !FINAL_LEAVE_STATUSES.has(normalized.status)) incomplete = true;
      continue;
    }
    if (!Object.hasOwn(SESSION_STATUS_LABELS, normalized.status)
      && !['present', 'rescheduled', 'suspended', 'trial', 'trial_absent', 'tutoring_attend', 'tutoring_absent', 'duty'].includes(normalized.status)) {
      incomplete = true;
    }
    if (normalized.status === 'scheduled') {
      keepPreferredSlot(pendingBest, key, normalized);
      continue;
    }
    // leave_requested（請假待審）必須顯示在狀態列表，否則學生會從出缺勤管理整個消失，
    // 與課表與評量認定不一致（in-app #194 / GitHub #1099）。
    if (['absent', 'attended', 'late', 'present', ...LEAVE_STATUSES].includes(normalized.status)) {
      keepPreferredSlot(statusBest, key, normalized);
    }
  }

  const byStart = (a, b) => (a.start_time || '').localeCompare(b.start_time || '');
  return {
    incomplete,
    totalCount: totalBest.size,
    pending: [...pendingBest.values()].sort(byStart),
    statusRows: [...statusBest.values()].sort(byStart),
  };
}
