import { trackedFetch as fetch } from './loadingBar.js';
import { GRADES } from './constants.js';
const API = '/api/v1';

function getToken() {
  try {
    const raw = localStorage.getItem('alltrue_session');
    if (!raw) return null;
    const s = JSON.parse(raw);
    return s?.access_token ?? null;
  } catch { return null; }
}

function headers() {
  const h = { Accept: 'application/json', 'Content-Type': 'application/json' };
  const t = getToken();
  if (t) h.Authorization = `Bearer ${t}`;
  return h;
}

async function parse(res) {
  const payload = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(payload?.message || `HTTP ${res.status}`);
    err.status = res.status;
    err.payload = payload;
    throw err;
  }
  return payload;
}

/**
 * LINE 綁定（StudentLineBinding）管理與健康度 API。
 *
 * 契約對齊後端 W31 TODO：
 *  - P1-2 `GET /api/v1/bindings`、`GET /api/v1/bindings/stats`、`DELETE /api/v1/bindings/{id}`
 *  - P2-2 `GET /api/v1/bindings/conflicts`、`POST /api/v1/bindings/conflicts/{id}/resolve`
 *  - P3-1 `GET /api/v1/bindings/metrics`
 *
 * 後端端點尚未合併 main 時，fetch 會回 404/500 → 頁面以 error state 呈現（見各頁）。
 */

/* ── P1-2：Binding 管理 ───────────────────────────────────────── */

/**
 * 分頁綁定清單。
 * @param {object} opts { campusId, studentName, dateRange, page, perPage }
 * @returns {Promise<{ data: Array, meta?: object }>}
 */
export async function fetchBindings({ campusId, studentName, status, dateRange, page = 1, perPage = 20 } = {}) {
  const params = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  if (campusId) params.set('campus_id', String(campusId));
  if (studentName) params.set('student_name', studentName);
  if (status) params.set('status', status);
  if (dateRange) params.set('date_range', dateRange);
  const res = await fetch(`${API}/bindings?${params}`, { headers: headers() });
  return parse(res);
}

/** 綁定率統計（全校／單一分校）。@returns {Promise<object>} */
export async function fetchBindingStats({ campusId } = {}) {
  const params = new URLSearchParams();
  if (campusId) params.set('campus_id', String(campusId));
  const qs = params.toString() ? `?${params}` : '';
  const res = await fetch(`${API}/bindings/stats${qs}`, { headers: headers() });
  return parse(res);
}

/** 解除綁定（限 director / super_admin）。 */
export async function unbindBinding(id) {
  const res = await fetch(`${API}/bindings/${id}`, { method: 'DELETE', headers: headers() });
  const receipt = await parse(res);
  if (receipt?.status !== 'deleted' || String(receipt.binding_id) !== String(id)) {
    throw new Error('無法核對解除綁定的回覆');
  }
  return receipt;
}

/* ── PB-06（#1442）：家長自己送出的綁定申請 ───────────────────── */

export async function fetchBindingRequests(campusId) {
  const body = await parse(await fetch(`${API}/binding-requests?campus_id=${campusId}`, { headers: headers() }));
  if (!Array.isArray(body?.data)) throw new Error('Invalid binding requests');
  return body;
}

/** 首頁待辦用的筆數。 */
export async function fetchBindingRequestCount(campusId, signal) {
  return parse(await fetch(`${API}/binding-requests/pending-count?campus_id=${campusId}`, { headers: headers(), signal }));
}

/** confirmed＝這一筆已由人確認過，只能一次一筆。 */
export async function reviewBindingRequests({ campusId, action, items, confirmed = false }) {
  const body = await parse(await fetch(`${API}/binding-requests/review`, {
    method: 'POST', headers: headers(), body: JSON.stringify({ campus_id: campusId, action, items, confirmed }),
  }));
  if (!Array.isArray(body?.results)) throw new Error('Invalid review receipt');
  return body;
}

export async function findStudentsByName(campusId, name) {
  const params = new URLSearchParams({ campus_id: String(campusId), name__ilike: name, per_page: '20' });
  const body = await parse(await fetch(`${API}/students?${params}`, { headers: headers() }));
  const rows = Array.isArray(body) ? body : body?.data;
  if (!Array.isArray(rows)) throw new Error('Invalid student list');
  return rows.map((s) => ({ id: Number(s.id), name: s.name, school: s.school || '', grade_id: GRADES.findIndex((g) => g.value === s.grade) + 1 }));
}

/* ── P2-2：衝突審查 ───────────────────────────────────────────── */

/** 衝突清單。@returns {Promise<{ conflicts: Array }>} */
export async function fetchBindingConflicts({ campusId } = {}) {
  const params = new URLSearchParams();
  if (campusId) params.set('campus_id', String(campusId));
  const qs = params.toString() ? `?${params}` : '';
  const res = await fetch(`${API}/bindings/conflicts${qs}`, { headers: headers() });
  return parse(res);
}

/**
 * 解決衝突。action=keep（僅 super_admin）保留 bindingId、撤除其餘跨校綁定；
 * action=delete 只解除 bindingId。
 * @param {number|string} conflictId
 * @param {number|string} bindingId
 * @param {'keep'|'delete'} action
 */
export async function resolveBindingConflict(conflictId, bindingId, action = 'keep') {
  const res = await fetch(`${API}/bindings/conflicts/${conflictId}/resolve`, {
    method: 'POST',
    headers: headers(),
    body: JSON.stringify({ action, binding_id: bindingId }),
  });
  return parse(res);
}

/* ── P3-1：綁定健康度監控 ─────────────────────────────────────── */

/**
 * 查詢權限範圍內的綁定筆數、跨分校衝突與近期嘗試結果。
 * @returns {Promise<object>}
 */
export async function fetchBindingMetrics({ campusId } = {}) {
  const params = new URLSearchParams();
  if (campusId) params.set('campus_id', String(campusId));
  const qs = params.toString() ? `?${params}` : '';
  const res = await fetch(`${API}/bindings/metrics${qs}`, { headers: headers() });
  return parse(res);
}
