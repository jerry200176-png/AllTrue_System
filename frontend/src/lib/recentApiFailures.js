// Tiny local "Sentry User Feedback" context: remember the last few failed
// /api/ calls so a bug report can say which request broke. Never reads request bodies
// or auth headers; query strings are dropped (may carry PII). From a 4xx JSON answer it keeps only
// the machine `code` and the masked `message` the screen showed, so triage does not have to ask the reporter.
import { captureRequestScope, invalidateRequestScope } from './requestScope.js';

const MAX = 5;
const failures = [];
let installed = false;

function record(input, init, status, headers) {
  try {
    const raw = typeof input === 'string' ? input : input?.url || String(input);
    const path = new URL(raw, window.location.href).pathname;
    if (!path.startsWith('/api/')) return;
    const method = String(init?.method || input?.method || 'GET').toUpperCase();
    const entry = {
      method,
      path,
      status,
      at: new Date().toISOString(),
      requestId: headers?.get?.('X-Request-Id') || null,
    };
    failures.push(entry);
    if (failures.length > MAX) failures.shift();
    return entry;
  } catch { return null; /* recording must never break a request */ }
}

// The server's own words for a refused request (422 and friends). Reads a clone, so the caller's body is untouched.
async function attachReason(entry, res) {
  try {
    if (!entry || res.status < 400 || res.status >= 500 || res.status === 401) return;
    if (!String(res.headers?.get?.('Content-Type') || '').includes('json')) return;
    const body = await res.clone().json();
    const code = typeof body?.code === 'string' ? body.code.replace(/[^A-Za-z0-9_.-]/g, '').slice(0, 60) : '';
    // Only 422 (a refused operation) keeps its sentence: other 4xx texts can name another account (409 duplicate login).
    const message = res.status === 422 && typeof body?.message === 'string' ? cleanText(body.message, 120) : '';
    if (code) entry.code = code;
    if (message) entry.message = message;
  } catch { /* no reason is fine */ }
}

export function installFetchRecorder() {
  if (installed || typeof window === 'undefined' || typeof window.fetch !== 'function') return;
  installed = true;
  const orig = window.fetch.bind(window);
  window.fetch = async (input, init) => {
    // A request may fail after sign-out or a campus switch, even after switching back.
    const current = captureRequestScope();
    try {
      const res = await orig(input, init);
      if (!res.ok && current()) attachReason(record(input, init, res.status, res.headers), res);
      return res;
    } catch (err) {
      if (current()) record(input, init, 0, null);
      throw err;
    }
  };
}

// F15 (Sentry/Bugsnag-style breadcrumbs): the last buttons the user pressed and the last messages they saw,
// so a report answers "which button / what went wrong" without asking the reporter.
// Labels only (no input values); runs of 4+ digits are masked; clicks inside the report dialog are skipped.
const MAX_CLICKS = 15;
const MAX_MESSAGES = 5;
const clicks = [];
const messages = [];
let uiInstalled = false;

function cleanText(text, max) { return String(text || '').replace(/\s+/g, ' ').trim().replace(/\d{4,}/g, '#').slice(0, max); }

export function recordUserMessage(kind, text) {
  // Only problems the user hit: error/warning toasts. Info/success toasts can echo sensitive values.
  if (kind !== 'error' && kind !== 'warning') return;
  const t = cleanText(text, 120);
  if (!t) return;
  messages.push({ kind, text: t, at: new Date().toISOString() });
  if (messages.length > MAX_MESSAGES) messages.shift();
}

export function installUiRecorder() {
  if (uiInstalled || typeof document === 'undefined') return;
  uiInstalled = true;
  document.addEventListener('click', (event) => {
    try {
      const el = event.target?.closest?.('button, a, [role="button"], [role="tab"], [role="menuitem"], [role="option"], summary');
      if (!el || el.closest('.bug-launcher, .bug-report-dialog, [data-private-clicks]')) return;
      const label = cleanText(el.getAttribute('aria-label') || el.innerText || el.textContent || el.getAttribute('title'), 30);
      if (!label) return;
      clicks.push({ label, at: new Date().toISOString() });
      if (clicks.length > MAX_CLICKS) clicks.shift();
    } catch { /* recording must never break a click */ }
  }, true);
  // alert()/confirm() are deliberately NOT recorded: some show secrets (e.g. a reset temporary password).
}

export function getRecentClicks() {
  return clicks.map((c) => ({ ...c }));
}

export function getRecentMessages() {
  return messages.map((m) => ({ ...m }));
}

/** Forget breadcrumbs at identity/campus boundaries so the next user's report never carries them. */
export function clearUiBreadcrumbs() {
  invalidateRequestScope();
  clicks.length = 0;
  messages.length = 0;
  failures.length = 0; // failures now carry the server's message: never let them cross a sign-out or campus switch
}

export const resetUiRecorderForTest = clearUiBreadcrumbs;

export function getRecentApiFailures() {
  return failures.map((f) => ({ ...f }));
}

export function resetRecentApiFailuresForTest() {
  failures.length = 0;
}

let buildShaPromise = null;
/** build_sha from /version.json, fetched once; null on any error. */
export function getBuildSha() {
  if (!buildShaPromise) {
    const controller = new AbortController();
    // Optional diagnostics must not hold the submit button indefinitely.
    const timer = setTimeout(() => controller.abort(), 1800);
    buildShaPromise = fetch('/version.json', { cache: 'no-store', signal: controller.signal })
      .then((r) => (r.ok ? r.json() : null))
      .then((j) => (typeof j?.build_sha === 'string' ? j.build_sha : null))
      .catch(() => null)
      .finally(() => clearTimeout(timer));
  }
  return buildShaPromise;
}

export const CLIENT_INFO_MAX = 3800;

/** JSON.stringify(info) that always parses and fits: shed pageSnapshot, then clicks, messages, failures oldest-first, then relatedReference. */
export function fitClientInfo(info, max = CLIENT_INFO_MAX) {
  const o = {
    ...info,
    recentApiFailures: [...(info.recentApiFailures || [])],
    recentClicks: [...(info.recentClicks || [])],
    recentMessages: [...(info.recentMessages || [])],
  };
  let s = JSON.stringify(o);
  if (s.length > max && o.pageSnapshot) {
    o.pageSnapshot = null; // page diagnostic extra: shed first, before clicks, messages, failures and the reporter's own text
    s = JSON.stringify(o);
  }
  for (const key of ['recentClicks', 'recentMessages', 'recentApiFailures']) {
    while (s.length > max && o[key].length) {
      o[key].shift();
      s = JSON.stringify(o);
    }
  }
  if (s.length > max) {
    o.relatedReference = null;
    s = JSON.stringify(o);
  }
  return s;
}
