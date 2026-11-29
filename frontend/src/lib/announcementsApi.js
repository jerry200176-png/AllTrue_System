import { trackedFetch as fetch } from './loadingBar.js';

const API = '/api/v1';
export const TITLE_MAX = 100; // Announcements.Title is varchar(100)
export const CONTENT_MAX = 2000;

function headers() {
  const h = { Accept: 'application/json', 'Content-Type': 'application/json' };
  try {
    const t = JSON.parse(localStorage.getItem('alltrue_session') || 'null')?.access_token;
    if (t) h.Authorization = `Bearer ${t}`;
  } catch { /* no session */ }
  return h;
}

async function call(path, method = 'GET', body) {
  const res = await fetch(`${API}${path}`, { method, headers: headers(), body: body ? JSON.stringify(body) : undefined });
  const payload = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(payload?.message || `HTTP ${res.status}`);
    err.status = res.status;
    throw err;
  }
  return payload;
}

/** Plain-Chinese problems with the form; empty object = ok. `canAllCampuses` is true for super_admin only. */
export function validateAnnouncement(form, { canAllCampuses = false } = {}) {
  const errors = {};
  const title = String(form.title || '').trim();
  const content = String(form.content || '').trim();
  if (!title) errors.title = '請填標題。';
  else if (title.length > TITLE_MAX) errors.title = `標題最多 ${TITLE_MAX} 字。`;
  if (!content) errors.content = '請填內容。';
  else if (content.length > CONTENT_MAX) errors.content = `內容最多 ${CONTENT_MAX} 字。`;
  if (!form.campusId && !canAllCampuses) errors.campusId = '請選擇分校。';
  return errors;
}

export function announcementPayload(form) {
  return {
    title: String(form.title || '').trim(),
    content: String(form.content || '').trim(),
    campus_id: form.campusId ? Number(form.campusId) : null,
    student_id: form.studentId ? Number(form.studentId) : null,
  };
}

export const fetchAnnouncements = () => call('/announcements');
export const createAnnouncement = (form) => call('/announcements', 'POST', announcementPayload(form));
export const updateAnnouncement = (id, form) => call(`/announcements/${id}`, 'PUT', announcementPayload(form));
export const deactivateAnnouncement = (id) => call(`/announcements/${id}/deactivate`, 'POST');
export const activateAnnouncement = (id) => call(`/announcements/${id}/activate`, 'POST');
export const searchAnnouncementStudents = (q, campusId) =>
  call(`/announcements/students?q=${encodeURIComponent(q)}${campusId ? `&campus_id=${campusId}` : ''}`);
