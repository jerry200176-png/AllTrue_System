import { trackedFetch as fetch } from './loadingBar.js';
import { getSessionUserId, readStoredSession } from './authSessionIdentity.js';
import { MAX_BUG_ATTACHMENTS } from './bugReportAttachments';

const API = '/api/v1';
export const BUG_RATE_LIMIT_MESSAGE = '回報有點多，請稍後再送；急事請直接找主任。';

export function getToken(expectedReporter) {
  const session = readStoredSession();
  if (expectedReporter !== undefined && expectedReporter !== getSessionUserId(session)) {
    throw Object.assign(new Error('登入帳號已變更，請重新整理後再回報。'), { code: 'report_session_changed' });
  }
  return session?.access_token ?? null;
}

function headers(expectedReporter) {
  const h = { 'Accept': 'application/json', 'Content-Type': 'application/json' };
  const t = getToken(expectedReporter);
  if (t) h['Authorization'] = `Bearer ${t}`;
  return h;
}

async function json(res) {
  if (!res.ok) {
    const err = await res.json().catch(() => ({}));
    let msg = err.message;
    if (err.errors && typeof err.errors === 'object') {
      const details = Object.values(err.errors).flat().filter(Boolean).join('；');
      if (details) msg = details;
    }
    // 意見與建議 limit: always the Chinese line, never a framework English "Too Many Attempts." or a bare status.
    if (res.status === 429) msg = BUG_RATE_LIMIT_MESSAGE;
    const error = new Error(msg || `HTTP ${res.status}`);
    if (err.code) error.code = err.code;
    if (err.allowed_campus_ids) error.allowed_campus_ids = err.allowed_campus_ids;
    if (err.branch_id) error.branch_id = err.branch_id;
    throw error;
  }
  return res.json();
}

async function awaitReportRequest(ms, read) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), ms);
  try {
    return await read(controller.signal);
  } finally {
    clearTimeout(timer);
  }
}

/**
 * @param {object} data — branch_id, title, description, severity?, page_key?, url?, client_info?
 * @param {File[]} [data.files] — 截圖（jpeg/png/gif/webp），最多 5 張、每張 ≤5MB
 */
export async function submitBugReport(data, expectedReporter) {
  const { files = [], ...fields } = data;
  const t = getToken(expectedReporter);
  const h = { Accept: 'application/json' };
  if (t) h.Authorization = `Bearer ${t}`;

  let body;
  const safeFiles = Array.isArray(files)
    ? files.filter((f) => f instanceof File).slice(0, MAX_BUG_ATTACHMENTS)
    : [];

  if (safeFiles.length > 0) {
    const fd = new FormData();
    Object.entries(fields).forEach(([k, v]) => {
      if (v === undefined || v === null) return;
      fd.append(k, typeof v === 'string' ? v : String(v));
    });
    safeFiles.forEach((f) => fd.append('attachments[]', f));
    body = fd;
  } else {
    h['Content-Type'] = 'application/json';
    body = JSON.stringify(fields);
  }

  // A network/receipt failure can follow a committed report. Only an explicit rejection is final.
  return awaitReportRequest(90_000, async signal => {
    let res;
    try {
      res = await fetch(`${API}/bugs`, { method: 'POST', headers: h, body, signal, retryActingAs: false });
      if (res.ok) return await res.json();
      if (res.status !== 408 && res.status < 500) return json(res);
    } catch {
      // The response body may also have been cut off after a successful POST.
    }
    throw Object.assign(new Error('尚未確認是否收到回報'), { code: 'report_unconfirmed' });
  });
}

export { MAX_BUG_ATTACHMENTS };

export async function fetchBugReports(branchId, filters = {}, perPage = 20, page = 1) {
  const params = new URLSearchParams({ branch_id: branchId, per_page: perPage, page });
  if (filters.status) params.set('status', filters.status);
  if (filters.severity) params.set('severity', filters.severity);
  if (filters.reporter) params.set('reporter', filters.reporter);
  if (filters.keyword) params.set('keyword', filters.keyword);
  if (filters.date_from) params.set('date_from', filters.date_from);
  if (filters.date_to) params.set('date_to', filters.date_to);
  if (filters.sort) params.set('sort', filters.sort);
  const res = await fetch(`${API}/bugs?${params}`, { headers: headers() });
  return json(res);
}

/** F13: the reporter's own unfinished reports on this page (read-only; does not mark the inbox seen). */
export async function fetchOpenReportsOnPage(branchId, pageKey, expectedReporter) {
  const params = new URLSearchParams({ branch_id: branchId, page_key: pageKey });
  return awaitReportRequest(12_000, async signal => {
    const res = await globalThis.fetch(`${API}/bugs/open-on-page?${params}`, {
      headers: headers(expectedReporter), signal, retryActingAs: false,
    });
    const rows = (await json(res))?.data;
    if (!Array.isArray(rows) || rows.some(row => !Number.isSafeInteger(row?.id) || row.id <= 0)) {
      throw new Error('無法核對本頁回報');
    }
    return rows;
  });
}

export async function fetchBugDetail(bugId) {
  const res = await fetch(`${API}/bugs/${bugId}`, { headers: headers() });
  return json(res);
}

export async function addBugComment(bugId, body, isInternalNote = false) {
  const res = await fetch(`${API}/bugs/${bugId}/comments`, {
    method: 'POST',
    headers: headers(),
    body: JSON.stringify({ body, is_internal_note: isInternalNote }),
  });
  return json(res);
}

export async function getLoggedReview(bugId) {
  const res = await fetch(`${API}/pop/operations/inapp-logged-reviews/${bugId}`, { headers: headers(), cache: 'no-store' });
  return (await json(res)).data;
}

export async function approveLoggedReview(bugId, approval) {
  const res = await fetch(`${API}/pop/operations/inapp-logged-reviews/${bugId}/approvals`, {
    method: 'POST', headers: headers(), body: JSON.stringify(approval),
  });
  return (await json(res)).data;
}

export async function approveCaseRequest(requestId, approval) {
  const res = await fetch(`${API}/pop/operations/requests/${requestId}/approvals`, {
    method: 'POST', headers: headers(), body: JSON.stringify(approval),
  });
  return (await json(res)).data;
}

export async function updateBugStatus(bugId, status, note = null, evidence = {}) {
  const res = await fetch(`${API}/bugs/${bugId}/status`, {
    method: 'POST',
    headers: headers(),
    body: JSON.stringify({
      status,
      note,
      production_revision: evidence.production_revision || undefined,
      deploy_run_id: evidence.deploy_run_id || undefined,
      evidence_exception_reason: evidence.evidence_exception_reason || undefined,
      disposition: evidence.disposition || undefined,
      github_issue_url: evidence.github_issue_url || undefined,
      github_pr_url: evidence.github_pr_url || undefined,
      engineering_required: typeof evidence.engineering_required === 'boolean'
        ? evidence.engineering_required
        : undefined,
    }),
  });
  return json(res);
}

export async function updateBugCommentVisibility(bugId, commentId, isInternalNote) {
  const res = await fetch(`${API}/bugs/${bugId}/comments/${commentId}/visibility`, {
    method: 'PATCH',
    headers: headers(),
    body: JSON.stringify({ is_internal_note: isInternalNote }),
  });
  return json(res);
}

export async function reporterVerifyBug(bugId, verdict, note = '', branchId = null) {
  const params = new URLSearchParams();
  if (branchId != null && branchId !== '') {
    params.set('branch_id', String(branchId));
  }
  const qs = params.toString();
  const res = await fetch(`${API}/bugs/${bugId}/reporter-verify${qs ? `?${qs}` : ''}`, {
    method: 'POST',
    headers: headers(),
    body: JSON.stringify({ verdict, note: note || undefined }),
  });
  return json(res);
}
