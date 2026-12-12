// @ts-check
/**
 * Local answers for the class-session reads that readOnlyAppGuard blocks (#5175).
 *
 * GET /api/v1/class-sessions and /api/v1/class-sessions/projection create ClassSession rows
 * when the window is one day (ClassSessionController::authorizeAndMaterializeClassSessionIndex:
 * the three autoMaterialize*ForRange methods return unless start === end). The director
 * dashboard sends exactly that one-day read on every login, so the guard aborts both paths.
 *
 * A production acceptance spec installs this responder after the guard. Every browser GET/HEAD
 * to the two paths is then answered in the browser and never sent:
 *  - the list path gets an empty list (no acceptance check reads it);
 *  - the projection path gets the rows the spec loaded itself, or an empty projection.
 * Anything else that matches (another method, an encoded spelling) falls back to the guard,
 * which aborts and records it.
 *
 * The spec may read the projection and stored list directly only for a bounded window
 * of two or more days, which the controller never materializes (locked by
 * ClassSessionsMultiDayReadDoesNotMaterializeTest).
 */
import { isKnownStatefulRead } from './readOnlyAppGuard.js';

export const CLASS_SESSION_LIST_PATH = '/api/v1/class-sessions';
export const CLASS_SESSION_PROJECTION_PATH = '/api/v1/class-sessions/projection';
const DEFAULT_LIST_PER_PAGE = 1000;

/** The value when it is a real calendar date written YYYY-MM-DD, else ''. */
export function strictYmd(value) {
  const text = typeof value === 'string' ? value : '';
  if (!/^\d{4}-\d{2}-\d{2}$/.test(text)) return '';
  const date = new Date(`${text}T00:00:00Z`);
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === text ? text : '';
}

/** True when both bounds are plain dates and end is after start: a window the controller never materializes. */
export function isNonMaterializingWindow(start, end) {
  const from = strictYmd(start);
  const to = strictYmd(end);
  return from !== '' && to !== '' && from < to;
}

export function boundedSessionQuery({ branchId, start, end }) {
  if (!Number.isSafeInteger(branchId) || branchId <= 0) {
    throw new Error('projection read needs a positive branch id');
  }
  if (!isNonMaterializingWindow(start, end)) {
    throw new Error('projection read needs a YYYY-MM-DD window that spans two or more days: '
      + 'a one-day window makes the server create class sessions');
  }
  if (Date.parse(end) - Date.parse(start) > 120 * 86_400_000) throw new Error('calendar window exceeds 120 days');
  return new URLSearchParams({ branch_id: String(branchId), start, end });
}

export function nonMaterializingProjectionPath(window) {
  return `${CLASS_SESSION_PROJECTION_PATH}?${boundedSessionQuery(window)}`;
}

/** Read only the validated projection on the app origin and refuse any redirect. */
export async function readBoundedProjection(request, appOrigin, window, token) {
  const path = nonMaterializingProjectionPath(window);
  const response = await request.get(new URL(appOrigin).origin + path, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    maxRedirects: 0,
  });
  if (!response.ok()) throw new Error(`bounded calendar projection returned HTTP ${response.status()}`);
  return response.json();
}

/** #5178: paginate the stored list independently. Never accept projection, aliases or a partial window as evidence. */
export async function readBoundedMaterialized(request, appOrigin, window, token) {
  const query = boundedSessionQuery(window);
  query.set('per_page', '2000');
  const rows = [];
  const ids = new Set();
  let total;
  let pageSize;
  for (let page = 1; page <= 8; page++) {
    query.set('page', String(page));
    const response = await request.get(new URL(appOrigin).origin + CLASS_SESSION_LIST_PATH + '?' + query, {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' }, maxRedirects: 0,
    });
    if (!response.ok()) throw new Error(`bounded materialized list returned HTTP ${response.status()}`);
    const { materialized: part } = await response.json();
    if (page === 1) {
      total = part?.total;
      pageSize = part?.per_page;
    }
    if (!Number.isSafeInteger(total) || total < 0 || total > 15000 || !Number.isSafeInteger(pageSize)
        || pageSize <= 0 || pageSize > 2000 || part?.current_page !== page || part.total !== total
        || part.per_page !== pageSize || part.last_page !== Math.max(1, Math.ceil(total / pageSize))
        || part.last_page > 8 || !Array.isArray(part.data) || part.data.length !== Math.min(pageSize, total - rows.length)) {
      throw new Error('incomplete materialized class-session list');
    }
    for (const row of part.data) {
      const date = strictYmd(row?.session_date);
      if (!date || date < window.start || date > window.end || !Number.isSafeInteger(row.id) || row.id <= 0
          || (row.teaching_campus_id != null && row.teaching_campus_id !== window.branchId)
          || ids.has(row.id) || !Number.isSafeInteger(row.student_class_id) || row.student_class_id <= 0) {
        throw new Error('invalid or duplicated materialized class session');
      }
      ids.add(row.id);
      rows.push(row);
    }
    if (page === part.last_page) return rows;
  }
  throw new Error('materialized class-session page limit exceeded');
}

/** 'list' or 'projection' for a plain GET/HEAD to the app origin, else null (the guard decides). */
export function classSessionReadKind(appOrigin, method, url) {
  const verb = String(method || '').toUpperCase();
  if (!isKnownStatefulRead(appOrigin, verb, url)) return null;
  const path = new URL(String(url)).pathname;
  if (path === CLASS_SESSION_LIST_PATH) return 'list';
  if (path === CLASS_SESSION_PROJECTION_PATH) return 'projection';
  return null;
}

function rowDate(row) {
  return String(row?.session_date ?? row?.SessionDate ?? '').slice(0, 10);
}

function requestedBranch(searchParams) {
  return Number(searchParams.get('branch_id') || searchParams.get('campus_id') || 0);
}

/**
 * Validate what the spec loaded: { branchId, start, end, payload } where payload is the
 * projection response for exactly that campus and window.
 */
export function projectionSource({ branchId, start, end, payload }) {
  if (!Number.isSafeInteger(branchId) || branchId <= 0) throw new Error('projection source needs a positive branch id');
  if (!isNonMaterializingWindow(start, end)) throw new Error('projection source needs a multi-day window');
  if (payload?.api_kind !== 'projection' || payload?.completeness !== 'full' || !Array.isArray(payload?.data)
      || payload.current_page != null || payload.last_page != null) {
    throw new Error('projection source is not a complete projection response');
  }
  const byClass = payload.by_class && typeof payload.by_class === 'object' && !Array.isArray(payload.by_class)
    ? payload.by_class : {};
  return { branchId, start, end, rows: payload.data, byClass };
}

/** Rows of the source the request may see: same campus, inside both the request and the source window. */
function visibleRows(rows, searchParams, source) {
  const start = String(searchParams.get('start') || '').slice(0, 10);
  const end = String(searchParams.get('end') || '').slice(0, 10);
  return rows.filter((row) => {
    const date = rowDate(row);
    return date >= source.start && date <= source.end && (!start || date >= start) && (!end || date <= end);
  });
}

/** JSON body for one local answer. `source` comes from projectionSource(), or null for none. */
export function localClassSessionBody(kind, searchParams, source = null) {
  if (kind === 'list') {
    const perPage = Number(searchParams.get('per_page')) > 0 ? Number(searchParams.get('per_page')) : DEFAULT_LIST_PER_PAGE;
    const page = { data: [], by_class: {}, current_page: 1, last_page: 1, per_page: perPage, total: 0 };
    return { materialized: { ...page }, projected: { by_class: {} }, ...page };
  }
  if (kind !== 'projection') throw new Error(`unknown class-session read kind: ${kind}`);
  const served = source && requestedBranch(searchParams) === source.branchId;
  const data = served ? visibleRows(source.rows, searchParams, source) : [];
  const byClass = {};
  if (served) {
    for (const [classId, rows] of Object.entries(source.byClass)) {
      const kept = visibleRows(Array.isArray(rows) ? rows : [], searchParams, source);
      if (kept.length > 0) byClass[classId] = kept;
    }
  }
  // The calendar reads data and by_class only (classSessionsApi fetchClassSessionsProjection).
  return { api_kind: 'projection', completeness: 'full', total: data.length, data, by_class: byClass, projected: { by_class: {} } };
}

/**
 * Install after installReadOnlyAppGuard on the same context. Returns:
 *  - answered: one { kind, method, start, end, rows } per local answer (no row content);
 *  - completedProjectionPaths: canonical paths backed by validated API responses served locally;
 *  - serveProjection(source): rows for later projection reads (see projectionSource).
 * An optional projectionRead reads the exact requested multi-day window for its campus. Its
 * callback only receives the validated window. The browser request is still fulfilled locally.
 */
export async function installLocalClassSessionReads(context, appOrigin, { projectionRead = null } = {}) {
  const answered = [];
  const completedProjectionPaths = [];
  let source = null;
  await context.route((url) => isKnownStatefulRead(appOrigin, 'GET', url), async (route) => {
    const request = route.request();
    const method = request.method().toUpperCase();
    const kind = classSessionReadKind(appOrigin, method, request.url());
    if (!kind) {
      await route.fallback();
      return;
    }
    const { searchParams } = new URL(request.url());
    const start = searchParams.get('start');
    const end = searchParams.get('end');
    let requestSource = source;
    let projectionPath = null;
    if (kind === 'projection' && method === 'GET' && projectionRead
        && searchParams.get('branch_id') === String(projectionRead.branchId)
        && [...searchParams].length === 3 && isNonMaterializingWindow(start, end)) {
      const window = { branchId: projectionRead.branchId, start, end };
      projectionPath = nonMaterializingProjectionPath(window);
      const payload = await projectionRead.read(window);
      requestSource = projectionSource({ ...window, payload });
    }
    const body = localClassSessionBody(kind, searchParams, requestSource);
    answered.push({
      kind,
      method,
      start: String(searchParams.get('start') || '').slice(0, 10),
      end: String(searchParams.get('end') || '').slice(0, 10),
      rows: body.data.length,
    });
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: method === 'HEAD' ? '' : JSON.stringify(body),
    });
    if (projectionPath) completedProjectionPaths.push(projectionPath);
  });
  return {
    answered,
    completedProjectionPaths,
    serveProjection(next) {
      source = projectionSource(next);
    },
  };
}
