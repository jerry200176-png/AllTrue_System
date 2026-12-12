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

async function handleResponse(res) {
  const data = await res.json().catch(() => ({}));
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
