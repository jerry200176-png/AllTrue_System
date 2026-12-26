import { captureRequestScope } from './requestScope';
import { trackedFetch as fetch } from './loadingBar.js';
// substituteApi.js — 前端呼叫 PRD 9c058f19 新增的代課相關端點。
//
// 每個 fetch 都帶 Authorization: Bearer <access_token>，錯誤時 throw Error 讓上層攔截。

function token() {
  try {
    const s = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
    return s?.access_token || '';
  } catch (e) {
    return '';
  }
}

async function call(method, path, payload, { withTrace = false } = {}) {
  const t = token();
  if (!t) throw new Error('尚未登入，請重新登入後再試');
  const opts = {
    method,
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${t}`,
    },
  };
  if (payload !== undefined && payload !== null) {
    opts.headers['Content-Type'] = 'application/json';
    opts.body = JSON.stringify(payload);
  }
  const res = await fetch(path, opts);
  const json = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(json?.message || res.statusText || '操作失敗');
    err.status = res.status;
    err.payload = json;
    throw err;
  }
  if (!withTrace) return json;
  return {
    ...json,
    diagnostic_trace_id: res.headers.get('X-Trace-Id') || null,
  };
}

export function fetchTeacherAvailability(teacherId, date, {
  excludeStudentId,
  classType,
  startTime,
  endTime,
  teachingCampusId,
  studentId,
} = {}) {
  const qs = new URLSearchParams({ date: String(date || '') });
  const sid = Number(excludeStudentId || 0);
  if (sid > 0) qs.set('exclude_student_id', String(sid));
  if (classType) qs.set('class_type', String(classType));
  if (startTime) qs.set('start_time', String(startTime));
  if (endTime) qs.set('end_time', String(endTime));
  const tcid = Number(teachingCampusId || 0);
  if (tcid > 0) {
    qs.set('teaching_campus_id', String(tcid));
    const stId = Number(studentId || excludeStudentId || 0);
    if (stId > 0) qs.set('student_id', String(stId));
  }
  return call('GET', `/api/v1/teachers/${encodeURIComponent(teacherId)}/availability?${qs}`, undefined, { withTrace: true });
}

/** #5061: busy slots for many teachers in one request (server caps 30 ids; ids outside the caller's campuses are dropped). */
export function fetchTeachersAvailability(teacherIds, date, options = {}) {
  const qs = new URLSearchParams({ date: String(date || '') });
  for (const id of teacherIds || []) qs.append('teacher_ids[]', String(id));
  if (Number(options.excludeStudentId) > 0) qs.set('exclude_student_id', String(options.excludeStudentId));
  if (options.classType) qs.set('class_type', options.classType);
  if (options.startTime) qs.set('start_time', options.startTime);
  if (options.endTime) qs.set('end_time', options.endTime);
  return call('GET', `/api/v1/teachers/availability?${qs}`);
}

// The same lesson can be changed twice inside one undo window.
export function substitutionUndo(sessionId, revision, refresh) {
  if (typeof revision !== 'string' || !revision) return undefined;
  const current = captureRequestScope();
  return async () => {
    if (!current()) throw new Error('帳號或分校已切換，請先重新載入課表');
    const receipt = await call('POST', `/api/v1/class-sessions/${encodeURIComponent(sessionId)}/substitute/undo`, {
      substitution_revision: revision,
    });
    if (!current() || Number(receipt?.class_session_id) !== Number(sessionId)
        || receipt?.substitution_revision !== revision) {
      throw new Error('未能確認復原結果，請重新載入課表');
    }
    await refresh(receipt);
  };
}

export function previewTeacherLeaves(payload) {
  return call('POST', '/api/v1/teacher-leaves/preview', payload);
}

export function batchSubstitute(payload) {
  return call('POST', '/api/v1/teacher-leaves/batch-substitute', payload);
}

export function recentSubstitutes({ branch_id } = {}) {
  const qs = new URLSearchParams();
  if (branch_id) qs.set('branch_id', String(branch_id));
  const suffix = qs.toString();
  return call('GET', `/api/v1/substitutes/recent${suffix ? `?${suffix}` : ''}`);
}

// Undo 時間窗設定（Gmail Undo Send 模式）
export function getUndoSetting() {
  return call('GET', '/api/v1/system/settings/substitute-undo');
}

// 僅 super_admin 可成功；value 必須為 5 / 10 / 20 / 30
export function setUndoSetting(undoWindowSeconds) {
  return call('PUT', '/api/v1/system/settings/substitute-undo', {
    undo_window_seconds: Number(undoWindowSeconds),
  });
}
