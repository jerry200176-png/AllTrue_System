import { trackedFetch as fetch } from './loadingBar.js';
const API_BASE = (import.meta.env.VITE_API_BASE || '/api') + '/v1';

function authHeaders() {
  const raw = localStorage.getItem('alltrue_session');
  if (!raw) return { 'Content-Type': 'application/json' };
  try {
    const parsed = JSON.parse(raw);
    const token = parsed?.access_token || parsed?.token || raw;
    return {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    };
  } catch {
    return {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${raw}`,
    };
  }
}

/**
 * "2027-01-06 17:00–19:00" of the first conflict, without the parts the message already says. Only a real date and
 * time are used: the other fields of a conflict can describe someone else's lesson.
 */
function conflictSlot(conflict, message) {
  const day = String(conflict?.schedule_date ?? conflict?.date ?? '');
  const parsed = /^\d{4}-\d{2}-\d{2}$/.test(day) ? new Date(`${day}T00:00:00Z`) : null;
  const realDay = parsed && !Number.isNaN(parsed.getTime()) && parsed.toISOString().startsWith(day);
  const clock = (value) => /^((?:[01]\d|2[0-3]):[0-5]\d)(?::[0-5]\d)?$/.exec(String(value ?? ''))?.[1] || '';
  const start = clock(conflict?.start_time);
  const end = clock(conflict?.end_time);
  return [
    realDay && !message.includes(day) ? day : '',
    start && !message.includes(start) ? (end > start ? `${start}–${end}` : start) : '',
  ].filter(Boolean).join(' ');
}

async function handleResponse(res) {
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw Object.assign(new Error(data?.message || `HTTP ${res.status}`), { status: res.status });
  return data;
}

export async function listPackages({ branchId, studentId, activeOnly } = {}) {
  const params = new URLSearchParams();
  if (branchId) params.set('branch_id', String(branchId));
  if (studentId) params.set('student_id', String(studentId));
  if (activeOnly) params.set('active_only', '1');
  const res = await fetch(`${API_BASE}/course-packages?${params}`, {
    headers: authHeaders(),
  });
  return handleResponse(res);
}

/**
 * Read-only safety check before offering a single-course → shared-package
 * conversion.  A positive result is only a preflight; it never mutates data.
 */
export async function previewSingleCoursePackageConversion(studentClassId) {
  const res = await fetch(`${API_BASE}/student-classes/${studentClassId}/package-conversion-preview`, {
    headers: authHeaders(),
  });
  return handleResponse(res);
}

export async function getPackageSessionHistory(id, memberId, forecast, signal) {
  const params = new URLSearchParams({ changes_for_member: String(memberId) });
  if (forecast) {
    params.set('preview_action', forecast.action);
    params.set('quantity', String(forecast.quantity));
  }
  const res = await fetch(`${API_BASE}/course-packages/${id}?${params}`, {
    headers: authHeaders(), cache: 'no-store', signal,
  });
  return handleResponse(res);
}

export async function getPackage(id) {
  const res = await fetch(`${API_BASE}/course-packages/${id}`, {
    headers: authHeaders(),
  });
  return handleResponse(res);
}

export async function checkPackageDates(id, sessions, signal) {
  const res = await fetch(`${API_BASE}/course-packages/${id}/manual-sessions/batch-check`, {
    method: 'POST', headers: authHeaders(), body: JSON.stringify({ sessions }), signal,
  });
  return handleResponse(res);
}

export async function bookPackageDates(id, sessions, previewDigest) {
  const res = await fetch(`${API_BASE}/course-packages/${id}/manual-sessions/batch`, {
    method: 'POST', headers: authHeaders(), body: JSON.stringify({ sessions, preview_digest: previewDigest }),
  });
  if (res.status === 409) {
    const data = await res.json().catch(() => ({}));
    return { can_book: false, conflicts: data.conflicts || [], message: data.message || '方案已變動，請重新核對。' };
  }
  return handleResponse(res);
}

export async function createMultiSubjectPackage(payload) {
  const res = await fetch(`${API_BASE}/course-packages/create-multi-subject`, {
    method: 'POST',
    headers: authHeaders(),
    body: JSON.stringify(payload),
  });
  if (res.status === 409) {
    const data = await res.clone().json().catch(() => null);
    if (Array.isArray(data?.conflicts) && data.conflicts.length > 0) {
      const message = String(data.message || '').trim() || '方案的上課時段有衝突。';
      throw Object.assign(new Error(message), { scheduleConflict: { slot: conflictSlot(data.conflicts[0], message) } });
    }
  }
  return handleResponse(res);
}

export async function updatePackage(id, payload) {
  const res = await fetch(`${API_BASE}/course-packages/${id}`, {
    method: 'PUT',
    headers: authHeaders(),
    body: JSON.stringify(payload),
  });
  return handleResponse(res);
}

export async function recomputePackage(id) {
  const res = await fetch(`${API_BASE}/course-packages/${id}/recompute`, {
    method: 'POST',
    headers: authHeaders(),
  });
  return handleResponse(res);
}

export async function rebalancePackage(id, dryRun, previewToken) {
  if (!dryRun && !previewToken) throw new Error('請重新預覽各科排課。');
  const res = await fetch(`${API_BASE}/course-packages/${id}/rebalance`, {
    method: 'POST',
    headers: authHeaders(),
    body: JSON.stringify({ dry_run: !!dryRun, ...(dryRun ? {} : { preview_token: previewToken }) }),
  });
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const error = new Error(data?.message || '無法取得排課結果，請重新預覽。');
    error.rejected = res.status >= 400 && res.status < 500 && res.status !== 408;
    throw error;
  }
  return data;
}

export async function bindCoursesToPackage(id, studentClassIds, dryRun = false) {
  const res = await fetch(`${API_BASE}/course-packages/${id}/bind-courses`, {
    method: 'POST',
    headers: authHeaders(),
    body: JSON.stringify({ student_class_ids: studentClassIds, dry_run: dryRun }),
  });
  return handleResponse(res);
}

export async function convertSingleCourseToPackage(studentClassId, payload) {
  const res = await fetch(`${API_BASE}/student-classes/${studentClassId}/convert-to-package`, {
    method: 'POST',
    headers: { ...authHeaders(), 'Idempotency-Key': `course-conversion-${studentClassId}` },
    body: JSON.stringify(payload),
  });
  return handleResponse(res);
}
