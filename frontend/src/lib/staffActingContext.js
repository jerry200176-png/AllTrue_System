/**
 * Staff multi-role acting context (in-app #299 Phase B).
 * Client-stored acting_as is context only — server validates capability + campus scope.
 */
import { captureRequestScope } from './requestScope.js';
import { readStoredSession } from './authSessionIdentity.js';

export const ACTING_AS_STORAGE_KEY = 'alltrue_acting_as';
export const ACTING_AS_HEADER = 'X-Acting-As';
const VALID = new Set(['director', 'teacher']);
export function normalizeActingAs(value) {
  if (value == null || value === '') return null;
  const v = String(value).trim().toLowerCase();
  return VALID.has(v) ? v : null;
}
/**
 * Per-tab context (#2908 step 4): sessionStorage is the source of truth for this tab,
 * seeded from localStorage last-used on first read. Writes update both, so a switch in
 * tab A never changes tab B's requests. `tab === null` disables the per-tab layer.
 */
export function readActingAs(tab = globalThis.sessionStorage, last = globalThis.localStorage) {
  const own = tab ? readStoredActingAs(tab) : null;
  if (own) return own;
  const seeded = readStoredActingAs(last);
  if (seeded && tab) writeStoredActingAs(seeded, tab);
  return seeded;
}
export function writeActingAs(value, tab = globalThis.sessionStorage, last = globalThis.localStorage) {
  const next = writeStoredActingAs(value, last);
  if (tab) writeStoredActingAs(next, tab);
  return next;
}
export function readStoredActingAs(storage = globalThis.localStorage) {
  try {
    return normalizeActingAs(storage?.getItem?.(ACTING_AS_STORAGE_KEY));
  } catch {
    return null;
  }
}
export function writeStoredActingAs(value, storage = globalThis.localStorage) {
  const next = normalizeActingAs(value);
  try {
    if (!storage) return next;
    if (next == null) storage.removeItem(ACTING_AS_STORAGE_KEY);
    else storage.setItem(ACTING_AS_STORAGE_KEY, next);
  } catch {
    /* ignore quota / private mode */
  }
  return next;
}
/**
 * Prefer explicit dual-capability context; omit header when absent so shared APIs
 * can resolve without failing merely because acting_as is missing.
 */
export function actingAsHeaders(actingAs = readActingAs()) {
  const normalized = normalizeActingAs(actingAs);
  return normalized ? { [ACTING_AS_HEADER]: normalized } : {};
}
export function canSwitchStaffMode(capabilities) {
  if (!Array.isArray(capabilities)) return false;
  const caps = new Set(capabilities.map((c) => String(c).toLowerCase()));
  return caps.has('director') && caps.has('teacher');
}
/**
 * Route-implied context. Pure: only users holding both capabilities ever get a switch;
 * everyone else gets 'none' and keeps the existing (unchanged) route handling.
 * @returns {{action: 'none'|'switch', context?: string}}
 */
export function resolveRouteContext({ required, active, capabilities }) {
  const need = normalizeActingAs(required);
  if (!need || !canSwitchStaffMode(capabilities) || need === normalizeActingAs(active)) {
    return { action: 'none' };
  }
  return { action: 'switch', context: need };
}

/** Chip text such as 「主任 · 大安、信義」; campus part omitted when unknown. */
export function formatContextChipLabel(context, campusIds, nameById = {}) {
  const c = normalizeActingAs(context);
  if (!c) return '';
  const names = (Array.isArray(campusIds) ? campusIds : [])
    .map((id) => nameById[id]).filter(Boolean);
  return `${c === 'director' ? '主任' : '老師'}${names.length ? ` · ${names.join('、')}` : ''}`;
}

/**
 * Add the selected acting context to direct same-origin API calls too.
 * The query-builder client already does this itself, but several legacy
 * screens call fetch() directly. Keeping the bridge here prevents those
 * screens from silently reverting to the account's legacy User.type.
 */
export function installActingAsFetchBridge(target = globalThis, canSend = () => true) {
  if (!target?.fetch || target.__alltrueActingAsFetchBridge) return;
  const HeadersCtor = target.Headers || globalThis.Headers;
  if (typeof HeadersCtor !== 'function') return;
  const originalFetch = target.fetch.bind(target);
  target.fetch = (input, init = {}) => {
    let url;
    try {
      const rawUrl = typeof input === 'string' ? input : input?.url ?? input?.href;
      url = new URL(rawUrl || '', target.location?.href);
    } catch {
      return originalFetch(input, init);
    }
    const origin = target.location?.origin;
    const isApiRequest = origin && url.origin === origin
      && url.pathname.startsWith('/api/v1/')
      && !url.pathname.startsWith('/api/v1/auth/');
    if (!isApiRequest) return originalFetch(input, init);
    if (!canSend()) return Promise.reject(new DOMException('Page closed', 'AbortError'));
    const session = () => readStoredSession(target.localStorage?.getItem?.('alltrue_session') ?? null);
    const login = session();
    const actingAs = login && readActingAs(target.sessionStorage ?? null, target.localStorage);
    if (!actingAs) return originalFetch(input, init);
    const token = login.access_token;
    const headers = new HeadersCtor(input?.headers || undefined);
    new HeadersCtor(init?.headers || undefined).forEach((value, key) => headers.set(key, value));
    if (!headers.has(ACTING_AS_HEADER)) headers.set(ACTING_AS_HEADER, actingAs);
    const method = String(init?.method || input?.method || 'GET').toUpperCase();
    const current = captureRequestScope();
    const last = readStoredActingAs(target.localStorage);
    const pending = originalFetch(input, { ...init, headers });
    // Draft-scoped requests own their recovery. A late 403 must not clear a newer role or replay their body.
    if (init?.retryActingAs === false || typeof pending?.then !== 'function') return pending;
    // Stale context (e.g. capability revoked): backend answers 403 acting_context_denied.
    // Only the still-current role may be cleared. Only reads are safe to repeat.
    return pending.then(async (resp) => {
      if (resp?.status !== 403) return resp;
      const body = await resp.clone().text().catch(() => '');
      if (!body.includes('acting_context_denied') || !current() || !canSend() || session()?.access_token !== token
        || (headers.has('Authorization') && headers.get('Authorization') !== `Bearer ${token}`)
        || headers.get(ACTING_AS_HEADER) !== actingAs
        || readStoredActingAs(target.localStorage) !== last
        || (target.sessionStorage && readStoredActingAs(target.sessionStorage) !== actingAs)) return resp;
      writeActingAs(null, target.sessionStorage ?? null, target.localStorage);
      if (!['GET', 'HEAD'].includes(method)) return resp;
      // Only replay requests that can be re-sent: string/URL input and no stream body
      // (a Request object or ReadableStream body may already be consumed).
      const replayable = (typeof input === 'string' || (typeof URL === 'function' && input instanceof URL))
        && !(typeof ReadableStream === 'function' && init?.body instanceof ReadableStream);
      if (!replayable) return resp;
      headers.delete(ACTING_AS_HEADER);
      return originalFetch(input, { ...init, headers });
    });
  };
  target.__alltrueActingAsFetchBridge = true;
}
