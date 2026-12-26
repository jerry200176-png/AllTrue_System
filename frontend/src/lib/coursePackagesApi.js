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

// Keep the server's user-facing reason, adding only a validated slot from
// the first conflict. Other fields can concern another class or campus.
function packageConflict(data) {
  const first = Array.isArray(data?.conflicts) && data.conflicts[0];
  if (!first || typeof first !== 'object' || Array.isArray(first)) return null;
  const message = typeof data.message === 'string' && data.message.trim()
    ? data.message.trim() : '方案的排課時段有衝突。';
  const date = first.schedule_date ?? first.date;
  const validDate = typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date)
    && Number.isFinite(Date.parse(date)) && new Date(date).toISOString().startsWith(date);
  const clock = (v) => typeof v === 'string' && /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/.test(v) ? v.slice(0, 5) : '';
  const start = clock(first.start_time);
  const end = clock(first.end_time);
  const slot = [];
  if (validDate && !message.includes(date)) slot.push(date);
  if (start && !message.includes(start)) slot.push(end && end > start && !message.includes(end) ? start + '–' + end : start);
  const error = new Error([slot.join(' '), message].filter(Boolean).join(' · '));
  error.scheduleConflict = true;
  return error;
}

async function handleResponse(res, { packageCreation = false } = {}) {
  const data = await res.json().catch(() => ({}));
  if (packageCreation && res.status === 409) {
    const conflict = packageConflict(data);
    if (conflict) throw conflict;
  }
  if (!res.ok) throw new Error(data?.message || `HTTP ${res.status}`);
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
  return handleResponse(res, { packageCreation: true });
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

export async function rebalancePackage(id, dryRun) {
  const res = await fetch(`${API_BASE}/course-packages/${id}/rebalance`, {
    method: 'POST',
    headers: authHeaders(),
    body: JSON.stringify({ dry_run: !!dryRun }),
  });
  return handleResponse(res);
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
