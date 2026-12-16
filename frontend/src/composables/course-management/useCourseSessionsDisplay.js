import { ref } from 'vue';
import {
  fetchSessionDates as defaultFetchSessionDates,
  materializedSessionsOnly,
  mergeSessionsByCourse,
  mergeSessionViewModels,
  patchSessionViewModel,
  sessionDatesFromViewModels,
  sessionViewModelFromClassSessionsRow,
  sessionViewModelFromEnsureProjected,
  sessionViewModelKey,
  sessionViewModelPatchFromApi,
  sortSessionViewModels,
} from '../../lib/classSessionsApi';
import { describeSessionAttendanceSource } from '../../lib/attendanceSourceDisplay';
import {
  filterDisplayableSessions,
  filterEffectiveSessions,
  filterVisibleCancelledSessions,
  rowOccupiesPurchasedQuota as rowOccupiesPurchasedQuotaShared,
} from '../../lib/sessionOccurrenceFilter';
import {
  buildSessionPlanningStatus,
  canMaterializeProjectedSession,
  planningStatusToLegacyWarning,
} from '../../lib/sessionPlanningStatus';
import { FINAL_LEAVE_STATUSES, LEAVE_STATUSES } from '../../lib/sessionStatus';
import { isPackageMember, isSessionPayment, ownRemainingSessions, poolRemainingSessions, purchasedSessions } from '../../lib/courseMoneyState.js';
const ATTENDED_SESSION_STATUSES = new Set(['completed', 'attended', 'late']);
const SESSION_DISPLAY_CONSUMED = new Set(['completed', 'absent']);
const UPCOMING_NON_LESSON_STATUSES = new Set(['leave', 'leave_adjusted', 'excused']);

// In-app #571: lesson chip filter. Groups come from the chip's own state class, so a chip and its filter never disagree.
export const SESSION_CHIP_FILTERS = [
  { value: 'all', label: '全部' },
  { value: 'done', label: '已上' },
  { value: 'upcoming', label: '未上' },
  { value: 'leave', label: '請假／缺席' },
];
const SESSION_CHIP_GROUP_BY_CLASS = { completed: 'done', absent: 'leave', leave: 'leave', 'leave-requested': 'leave', cancelled: 'cancelled' };
export const sessionChipGroup = (stateClass) => SESSION_CHIP_GROUP_BY_CLASS[stateClass] || 'upcoming';

export function useCourseSessionsDisplay({
  sessionsByCourse,
  completedSessionDatesByCourse,
  fetchClassSessionsFn,
  fetchSessionDatesFn = defaultFetchSessionDates,
  supabase,
  branchId,
  courseListRevision = () => 0,
}) {
  const expandedDates = ref(new Set());

  // Individual date reads also run after an edit or a cache miss. A campus round trip
  // can return to the same name while this is still the earlier list's response.
  function captureListScope() {
    const campus = branchId.value ?? branchId;
    const revision = courseListRevision();
    return () => (branchId.value ?? branchId) === campus && courseListRevision() === revision;
  }

  function rememberSessionDates(cid, rows) {
    sessionsByCourse.value = mergeSessionsByCourse(sessionsByCourse.value, { [cid]: rows });

    const dates = [...new Set(
      materializedSessionsOnly(rows)
        .filter((row) => ATTENDED_SESSION_STATUSES.has(String(row?.status || '').toLowerCase()))
        .map((row) => row.date)
        .filter(Boolean)
    )].sort();
    completedSessionDatesByCourse.value = { ...completedSessionDatesByCourse.value, [cid]: dates };
  }

  async function ensureCompletedSessionDatesLoaded(course) {
    const cid = String(course?.id ?? '');
    if (!cid) return;
    const isCurrent = captureListScope();

    try {
      const { data: { session: sess } } = await supabase.auth.getSession();
      if (!isCurrent()) return;
      const token = sess?.access_token;
      if (!token) return;

      const { byClass } = await fetchClassSessionsFn({
        token,
        branchId: branchId.value ?? branchId,
        studentClassId: cid,
        perPage: 2000,
        excludeHistoryFuture: true,
      });
      if (!isCurrent()) return;
      const rows = Array.isArray(byClass?.[cid]) ? byClass[cid] : [];
      rememberSessionDates(cid, rows);
    } catch (_) {}
  }

  // Reload a single course's ClassSessions from the server and MERGE into the
  // local cache (preserving every other course). Unlike loadClassSessionsForCourses,
  // which replaces the whole cache, this is safe to call mid-interaction. Used when
  // a chip references a real session that is missing from the cache (duplicate /
  // overlapping sessions, or a stale load) so the session-edit modal can resolve it
  // instead of dead-ending on "資料尚未載入". See #942 (in-app #177).
  async function reloadCourseSessions(course) {
    const cid = String(course?.id ?? course?.ID ?? '');
    if (!cid) return false;
    const isCurrent = captureListScope();
    try {
      const { data: { session: sess } } = await supabase.auth.getSession();
      if (!isCurrent()) return false;
      const token = sess?.access_token;
      if (!token) return false;
      const { byClass } = await fetchClassSessionsFn({
        token,
        branchId: branchId.value ?? branchId,
        studentClassId: cid,
        perPage: 2000,
        excludeHistoryFuture: true,
      });
      if (!isCurrent()) return false;
      const rows = Array.isArray(byClass?.[cid]) ? byClass[cid] : [];
      sessionsByCourse.value = mergeSessionsByCourse(sessionsByCourse.value, { [cid]: rows });
      return true;
    } catch (_) {
      return false;
    }
  }

  async function loadClassSessionsForCourses(courseRows = [], token = '', isCurrent = () => true) {
    const rows = Array.isArray(courseRows) ? courseRows : [];
    const ids = rows.map((c) => Number(c?.id || c?.ID || 0)).filter((id) => id > 0);
    const bid = branchId.value ?? branchId;
    if (!bid || ids.length === 0 || !token) {
      if (isCurrent()) sessionsByCourse.value = {};
      return;
    }
    try {
      const now = new Date();
      const rangeStart = new Date(now.getFullYear(), now.getMonth() - 2, 1);
      const rangeEnd = new Date(now.getFullYear(), now.getMonth() + 2, 0);
      rows.forEach((course) => {
        const startRaw = course?.start_date || course?.StartDate || '';
        const startDate = startRaw ? new Date(`${String(startRaw).slice(0, 10)}T12:00:00`) : null;
        if (startDate && !Number.isNaN(startDate.getTime()) && startDate < rangeStart) {
          rangeStart.setTime(startDate.getTime());
        }
        const endRaw = course?.end_date || course?.EndDate || '';
        const endDate = endRaw ? new Date(`${String(endRaw).slice(0, 10)}T12:00:00`) : null;
        if (endDate && !Number.isNaN(endDate.getTime()) && endDate > rangeEnd) {
          rangeEnd.setTime(endDate.getTime());
        }
      });
      const start = `${rangeStart.getFullYear()}-${String(rangeStart.getMonth() + 1).padStart(2, '0')}-01`;
      const end = `${rangeEnd.getFullYear()}-${String(rangeEnd.getMonth() + 1).padStart(2, '0')}-${String(rangeEnd.getDate()).padStart(2, '0')}`;
      const { byClass } = await fetchClassSessionsFn({
        token,
        branchId: bid,
        studentClassIds: ids,
        start,
        end,
        perPage: 2000,
        excludeHistoryFuture: true,
      });
      if (isCurrent()) sessionsByCourse.value = byClass || {};
      return true;
    } catch (_) {
      if (isCurrent()) sessionsByCourse.value = {};
      return false;
    }
  }

  async function loadEffectiveSessionDates(courseRows = [], token = '', isCurrent = () => true) {
    const rows = Array.isArray(courseRows) ? courseRows : [];
    const bid = branchId.value ?? branchId;
    if (!bid || rows.length === 0 || !token) return false;

    const payloadCourses = rows
      .map((c) => ({
        id: Number(c?.id || c?.ID || 0),
        first_class_date: c?.first_class_date || null,
        sessions_purchased: Number(c?.sessions_purchased ?? c?.SessionCount ?? 0) || 0,
        days_of_week: Array.isArray(c?.days_of_week) && c.days_of_week.length
          ? c.days_of_week.map((d) => Number(d)).filter((d) => d >= 1 && d <= 7)
          : ((Number(c?.day_of_week || 0) >= 1 && Number(c?.day_of_week || 0) <= 7) ? [Number(c.day_of_week)] : []),
      }))
      .filter((c) => c.id > 0);

    if (payloadCourses.length === 0) return false;

    try {
      const now = new Date();
      const rangeStart = new Date(now.getFullYear(), now.getMonth() - 2, 1);
      const rangeEnd = new Date(now.getFullYear(), now.getMonth() + 2, 0);
      rows.forEach((course) => {
        const startRaw = course?.start_date || course?.StartDate || '';
        const startDate = startRaw ? new Date(`${String(startRaw).slice(0, 10)}T12:00:00`) : null;
        if (startDate && !Number.isNaN(startDate.getTime()) && startDate < rangeStart) {
          rangeStart.setTime(startDate.getTime());
        }
        const endRaw = course?.end_date || course?.EndDate || '';
        const endDate = endRaw ? new Date(`${String(endRaw).slice(0, 10)}T12:00:00`) : null;
        if (endDate && !Number.isNaN(endDate.getTime()) && endDate > rangeEnd) {
          rangeEnd.setTime(endDate.getTime());
        }
      });
      const start = `${rangeStart.getFullYear()}-${String(rangeStart.getMonth() + 1).padStart(2, '0')}-01`;
      const end = `${rangeEnd.getFullYear()}-${String(rangeEnd.getMonth() + 1).padStart(2, '0')}-${String(rangeEnd.getDate()).padStart(2, '0')}`;

      const { byClass } = await fetchSessionDatesFn({
        token,
        branchId: bid,
        rangeStart: start,
        rangeEnd: end,
        courses: payloadCourses,
      });
      if (isCurrent()) sessionsByCourse.value = mergeSessionsByCourse(sessionsByCourse.value, byClass || {});
      return true;
    } catch (_) { return false; }
  }

  const toggleDates = (c, load = ensureCompletedSessionDatesLoaded) => {
    const s = new Set(expandedDates.value);
    let pending;
    if (s.has(c.id)) s.delete(c.id);
    else {
      s.add(c.id);
      pending = load(c).catch(() => {});
    }
    expandedDates.value = s;
    return pending;
  };

  const sessionRowKey = sessionViewModelKey;

  const getCourseSessions = (course) => {
    const key = String(course?.id ?? '');
    const rows = sessionsByCourse.value[key];
    return Array.isArray(rows) ? rows : [];
  };

  const getCourseSessionRows = (course) => materializedSessionsOnly(getCourseSessions(course));

  const sessionUnits = (course) => {
    const rows = getCourseSessions(course);
    return sortSessionViewModels(filterEffectiveSessions(rows));
  };

  /** Default chip grid: effective sessions only (no cancelled / internal placeholders). */
  const primarySessionUnits = (course) => sessionUnits(course);

  /** Bounded upcoming projection for dense course-list rows. */
  const upcomingSessionPreview = (course, options = {}) => {
    const todayYmd = String(options?.todayYmd || '').slice(0, 10);
    if (!course || !/^\d{4}-\d{2}-\d{2}$/.test(todayYmd)) {
      return { visible: [], total: 0, overflow: 0 };
    }
    const requestedLimit = Number(options?.limit ?? 3);
    const limit = Number.isFinite(requestedLimit) ? Math.max(1, Math.floor(requestedLimit)) : 3;
    const upcoming = primarySessionUnits(course).filter((unit) => {
      const status = String(unit?.status || '').toLowerCase();
      return !UPCOMING_NON_LESSON_STATUSES.has(status)
        && String(unit?.date || '').slice(0, 10) >= todayYmd;
    });
    return {
      visible: upcoming.slice(0, limit),
      total: upcoming.length,
      overflow: Math.max(0, upcoming.length - limit),
    };
  };

  const allSessionUnits = (course) => sortSessionViewModels(
    filterDisplayableSessions(getCourseSessions(course))
  );

  const cancelledSessionCount = (course) =>
    filterVisibleCancelledSessions(getCourseSessionRows(course)).length;

  const movedOrCancelledUnits = (course) => sortSessionViewModels(
    filterVisibleCancelledSessions(getCourseSessionRows(course))
  );

  const sessions = (course) => sessionDatesFromViewModels(sessionUnits(course));

  const getSessionRowsForDate = (course, dateYmd) => {
    const target = String(dateYmd || '').slice(0, 10);
    if (!target) return [];
    return getCourseSessionRows(course).filter((row) => row.date === target);
  };

  const getSessionRowById = (course, sessionId) => {
    const id = Number(sessionId);
    if (!id) return null;
    return getCourseSessionRows(course).find((r) => Number(r?.id) === id) || null;
  };

  const isContractException = (row) => !!row?.isContractException;

  // Exceptions still occupy purchased quota (see schedule-occurrence: charge rescheduled against quota).
  const rowOccupiesPurchasedQuota = (row) => rowOccupiesPurchasedQuotaShared(row, { exceptionsOccupyQuota: true });

  // Builds the quota index once per course; the returned checker is O(1) per row.
  const makeOverQuotaChecker = (course, units = sessionUnits(course)) => {
    // 月結課程沒有「購買堂數上限」的概念——後端 StudentClassController 對每門課都會把
    // sessions_purchased 設成 SessionCount（即使是月結課），所以不能只看 purchased>0，
    // 一定要先確認這是堂數制（isSessionMode）才適用超排判斷，否則月結課會被錯誤標記超排。
    if (isPackageMember(course) || !isSessionMode(course)) return () => false;
    const purchased = getPurchasedSessions(course);
    if (purchased <= 0) return () => false;

    // First quota-occupying unit wins (same as the old linear scan): index by id and by date|startTime.
    const firstById = new Map();
    const firstProjected = new Map();
    let quotaIndex = 0;
    for (const unit of units) {
      if (!rowOccupiesPurchasedQuota(unit)) continue;
      quotaIndex += 1;
      if (unit.id && !firstById.has(unit.id)) firstById.set(unit.id, quotaIndex);
      if (unit.isProjected) {
        const k = `${unit.date}|${unit.startTime}`;
        if (!firstProjected.has(k)) firstProjected.set(k, quotaIndex);
      }
    }
    return (row) => {
      if (!row || !rowOccupiesPurchasedQuota(row)) return false;
      const byId = row.id ? firstById.get(row.id) : undefined;
      const byProj = firstProjected.get(`${row.date}|${row.startTime}`);
      const hit = Math.min(byId ?? Infinity, byProj ?? Infinity);
      return hit !== Infinity && hit > purchased;
    };
  };

  const isOverQuotaSession = (course, row) => makeOverQuotaChecker(course)(row);

  const formatAttendanceTooltipTime = (value) => {
    if (!value) return '';
    const text = String(value);
    if (text.includes('T')) {
      const d = new Date(text);
      if (!Number.isNaN(d.getTime())) {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        const hh = String(d.getHours()).padStart(2, '0');
        const mm = String(d.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${day} ${hh}:${mm}`;
      }
    }
    return text.replace('T', ' ').slice(0, 16);
  };

  const getSessionDisplayRow = (course, dateYmd, sessionId) => {
    if (sessionId) {
      const exact = getSessionRowById(course, sessionId);
      if (exact) return exact;
    }
    const rows = getSessionRowsForDate(course, dateYmd);
    if (!rows.length) return null;
    if (rows.length === 1) return rows[0];
    const priority = ['completed', 'attended', 'late', 'absent', 'scheduled', 'excused', 'leave_adjusted', 'leave', 'cancelled'];
    const sorted = [...rows].sort((a, b) => {
      const aStatus = String(a?.status || '').toLowerCase();
      const bStatus = String(b?.status || '').toLowerCase();
      return priority.indexOf(aStatus) - priority.indexOf(bStatus);
    });
    return sorted[0] || null;
  };

  const getCompletedSessionCount = (course) => {
    const units = primarySessionUnits(course);
    if (units.length > 0) {
      return units.filter((unit) => {
        const status = String(unit?.status || '').toLowerCase();
        if (ATTENDED_SESSION_STATUSES.has(status)) return true;
        return getSessionStateLabel(course, unit.date, unit.id) === '已上';
      }).length;
    }
    const key = String(course?.id ?? '');
    const dates = completedSessionDatesByCourse.value[key];
    return Array.isArray(dates) ? dates.length : 0;
  };

  const getCourseCompletedDates = (course) => {
    const rows = getCourseSessionRows(course);
    if (rows.length > 0) {
      const dates = rows
        .filter((row) => ATTENDED_SESSION_STATUSES.has(String(row?.status || '').toLowerCase()))
        .map((row) => row.date)
        .filter(Boolean);
      return [...new Set(dates)].sort();
    }
    const dates = completedSessionDatesByCourse.value[String(course?.id ?? '')];
    return Array.isArray(dates) ? dates : [];
  };

  const isCompletedDate = (course, dateYmd) => getCourseCompletedDates(course).includes(String(dateYmd || ''));

  // One lookup context per course rows array (rebuilt when the rows array or quota inputs change),
  // so per-row state calls in long lists stay O(1) instead of rescanning and re-sorting.
  const stateContextCache = new WeakMap();
  const stateContext = (course) => {
    const raw = getCourseSessions(course);
    const sig = [course?.PackageID, isSessionMode(course), getPurchasedSessions(course), raw.length,
      completedSessionDatesByCourse.value[String(course?.id ?? '')]];
    const hit = stateContextCache.get(raw);
    if (hit && hit.sig.every((v, i) => v === sig[i])) return hit.ctx;
    const units = sessionUnits(course);
    const rowById = new Map();
    const rowsByDate = new Map();
    for (const r of getCourseSessionRows(course)) {
      const rid = Number(r?.id);
      if (rid && !rowById.has(rid)) rowById.set(rid, r);
      if (!rowsByDate.has(r.date)) rowsByDate.set(r.date, []);
      rowsByDate.get(r.date).push(r);
    }
    const ctx = { units, rowById, rowsByDate, completedDates: new Set(getCourseCompletedDates(course)), isOver: makeOverQuotaChecker(course, units) };
    stateContextCache.set(raw, { sig, ctx });
    return ctx;
  };

  // ctx (optional): prebuilt { rowById, rowsByDate, completedDates, isOver } so bulk callers avoid per-call scans.
  const getSessionState = (course, dateYmd, sessionId, ctx) => {
    const rowsFor = (d) => (ctx ? ctx.rowsByDate.get(String(d || '').slice(0, 10)) || [] : getSessionRowsForDate(course, d));
    const isOver = ctx ? ctx.isOver : (row) => isOverQuotaSession(course, row);
    let rows;
    if (sessionId) {
      const exact = ctx ? ctx.rowById.get(Number(sessionId)) : getSessionRowById(course, sessionId);
      rows = exact ? [exact] : rowsFor(dateYmd);
    } else {
      rows = rowsFor(dateYmd);
    }
    if (!rows.length) {
      const done = ctx ? ctx.completedDates.has(String(dateYmd || '')) : isCompletedDate(course, dateYmd);
      return done ? { label: '已上', className: 'completed' } : null;
    }
    const statuses = new Set(rows.map((row) => String(row?.status || '').toLowerCase()).filter(Boolean));
    if ([...statuses].some((status) => ATTENDED_SESSION_STATUSES.has(status))) return { label: '已上', className: 'completed' };
    if (statuses.has('absent')) return { label: '缺席', className: 'absent' };
    if (statuses.has('leave_adjusted')) return { label: '補請假', className: 'leave' };
    if (statuses.has('leave_requested')) return { label: '請假待審', className: 'leave-requested' };
    if (statuses.has('excused') || statuses.has('leave')) return { label: '請假', className: 'leave' };
    if (statuses.has('cancelled')) return { label: '取消', className: 'cancelled' };
    if (rows.some((row) => isContractException(row))) return { label: '例外堂', className: 'exception' };
    if (rows.some((row) => isOver(row))) return { label: '超排', className: 'over-quota' };
    if ((statuses.has('scheduled') || statuses.has('rescheduled')) && isSessionMode(course)
      && !isPackageMember(course) && getRawRemainingSessions(course) === 0) {
      return { label: '預排', className: 'scheduled-capacity-full' };
    }
    if (statuses.has('scheduled')) return null;
    return null;
  };

  // One pass over sessionUnits -> 第N堂 lookup (first match wins, like the old per-call scan).
  const getSessionNumberMap = (course) => {
    const byId = new Map();
    const byDate = new Map();
    let num = 0;
    const ctx = stateContext(course);
    const { units, rowById, isOver } = ctx;
    for (const u of units) {
      const row = u.id ? rowById.get(Number(u.id)) || u : u;
      const state = getSessionState(course, u.date, u.id || undefined, ctx);
      const isLeave = state && LEAVE_STATUSES.has(state.className);
      // Projected chips are a read-model expansion (RFC 5545 virtual instance /
      // Google Calendar tentative / Open edX never-published draft). They must
      // not consume 第N堂. Same skip set as LearningRecord session_number plus
      // isProjected (backend numbers only materialized ClassSession rows).
      const skipNumber = !!(u.isProjected || row?.isProjected)
        || !rowOccupiesPurchasedQuota(row)
        || isLeave
        || isOver(row);
      const value = skipNumber ? null : num + 1;
      if (u.id && !byId.has(u.id)) byId.set(u.id, value);
      if (!byDate.has(u.date)) byDate.set(u.date, value);
      if (!skipNumber) num++;
    }
    return { byId, byDate };
  };

  const getSessionNumber = (course, dateYmd, sessionId) => {
    const { byId, byDate } = getSessionNumberMap(course);
    return (sessionId ? byId.get(Number(sessionId)) : byDate.get(dateYmd)) ?? null;
  };

  const countNonLeaveSessions = (course) => {
    let count = 0;
    for (const u of sessionUnits(course)) {
      const row = u.id ? getSessionRowById(course, u.id) || u : u;
      const state = getSessionState(course, u.date, u.id || undefined);
      if (!state || (!LEAVE_STATUSES.has(state.className) && !isOverQuotaSession(course, row))) count++;
    }
    return count;
  };

  const effectiveSessionCount = (course) => {
    const rows = getCourseSessionRows(course);
    if (!rows.length && isPackageMember(course)) return countNonLeaveSessions(course);
    return rows.filter(rowOccupiesPurchasedQuota).length;
  };

  const leaveSessionCount = (course) =>
    getCourseSessionRows(course).filter((row) => LEAVE_STATUSES.has(String(row?.status || '').toLowerCase())).length;

  const getSessionPlanningStatus = (course, { sessionLoadFailed = false } = {}) => {
    const rows = getCourseSessionRows(course);
    return buildSessionPlanningStatus({
      course,
      effectiveCount: effectiveSessionCount(course),
      leaveCount: leaveSessionCount(course),
      sessionLoadFailed,
      hasAnySessionRows: rows.length > 0,
      hasProjectedDates: getCourseSessions(course).some((row) => row.isProjected),
    });
  };

  /** @deprecated Prefer getSessionPlanningStatus — kept for transitional callers. */
  const sessionCountWarning = (course) => {
    const status = getSessionPlanningStatus(course);
    return planningStatusToLegacyWarning(status);
  };

  const countUpcomingNonLeaveSessions = (course) => {
    let count = 0;
    for (const u of sessionUnits(course)) {
      const row = u.id ? getSessionRowById(course, u.id) || u : u;
      const state = getSessionState(course, u.date, u.id || undefined);
      if (state && LEAVE_STATUSES.has(state.className)) continue;
      if (isContractException(row) || isOverQuotaSession(course, row)) continue;
      if (state && SESSION_DISPLAY_CONSUMED.has(state.className)) continue;
      count++;
    }
    return count;
  };

  const getSessionStateLabel = (course, dateYmd, sessionId) => getSessionState(course, dateYmd, sessionId, stateContext(course))?.label || '';
  const getSessionStateClass = (course, dateYmd, sessionId) => getSessionState(course, dateYmd, sessionId, stateContext(course))?.className || '';

  const getSessionTooltip = (course, dateYmd, sessionId) => {
    const row = getSessionDisplayRow(course, dateYmd, sessionId);
    const stateLabel = getSessionStateLabel(course, dateYmd, sessionId) || '未上';
    if (!row) return `狀態：${stateLabel}`;
    const lines = [
      `狀態：${stateLabel}`,
      `時段：${row.startTime}-${row.endTime}`,
    ];
    if (isContractException(row) && stateLabel !== '例外堂') lines.push('類型：例外堂');
    if (row?.beforeContractStart) lines.push('合約期間外：這堂課的日期早於合約開始日，已歸到這份合約');
    const attendanceTime = formatAttendanceTooltipTime(row?.attendanceSignInAt);
    if (attendanceTime) lines.push(`點名時間：${attendanceTime}`);
    const source = describeSessionAttendanceSource(row);
    if (source?.kind === 'attendance') lines.push(`點名來源：${source.label}`);
    if (source?.kind === 'system') lines.push(`建立來源：${source.label}`);
    if (!attendanceTime && source?.kind !== 'attendance' && row?.teacherName) {
      lines.push(`授課老師：${row.teacherName}`);
    }
    return lines.join('\n');
  };

  const displaySessions = (course) => sessions(course);

  const isSessionMode = isSessionPayment;

  const getPurchasedSessions = purchasedSessions;

  const getRawRemainingSessions = ownRemainingSessions;

  const getUsedSessions = (course) => {
    const purchased = getPurchasedSessions(course);
    const remaining = getRawRemainingSessions(course);
    if (remaining != null) return Math.max(0, purchased - remaining);
    const used = course?.sessions_used ?? course?.UsedSessions;
    if (Number.isFinite(Number(used))) return Math.max(0, Number(used));
    return Math.max(0, getCompletedSessionCount(course));
  };

  const displayRemainingSessions = (course) => {
    if (!isSessionMode(course)) return null;
    if (isPackageMember(course)) {
      return Math.max(0, poolRemainingSessions(course, { pascalAlias: false }) ?? 0);
    }
    const purchased = getPurchasedSessions(course);
    const rows = getCourseSessionRows(course);
    const apiRem = getRawRemainingSessions(course);
    if (apiRem != null && Number.isFinite(Number(apiRem))) return Math.max(0, Number(apiRem));
    if (rows.length > 0) {
      const fromList = Math.max(0, countUpcomingNonLeaveSessions(course));
      return Math.min(purchased, fromList);
    }
    const fromRows = getCompletedSessionCount(course);
    return Math.max(0, purchased - Math.min(purchased, fromRows));
  };

  function replaceSessionsForCourse(courseId, rows = []) {
    const key = String(courseId || '');
    if (!key) return;
    sessionsByCourse.value = {
      ...sessionsByCourse.value,
      [key]: sortSessionViewModels(Array.isArray(rows) ? rows : []),
    };
  }

  function updateLocalSessionRow(courseId, sessionData) {
    const key = String(courseId || '');
    if (!key || !sessionData) return;

    const patchId = Number(sessionData.id || 0);
    if (!patchId) return;

    const vm = sessionData.date
      ? sessionData
      : (sessionViewModelFromEnsureProjected(sessionData)
        || sessionViewModelFromClassSessionsRow(sessionData));

    const rows = Array.isArray(sessionsByCourse.value[key]) ? [...sessionsByCourse.value[key]] : [];
    const leaveStatuses = new Set(['leave', 'leave_adjusted', 'cancelled']);
    const overlayKeys = [
      'status', 'date', 'startTime', 'endTime',
      'teacherId', 'teacherName',
      'learningRecordStatus', 'attendanceSignInAt',
    ];

    const overlay = vm || sessionViewModelPatchFromApi(sessionData);
    if (!overlay) return;

    let changed = false;
    for (let i = 0; i < rows.length; i++) {
      if (rows[i].id !== patchId) continue;
      const updated = { ...rows[i] };
      for (const k of overlayKeys) {
        if (Object.prototype.hasOwnProperty.call(overlay, k) && overlay[k] !== undefined) {
          updated[k] = overlay[k];
        }
      }
      if (overlay.status !== undefined && leaveStatuses.has(overlay.status)) {
        updated.learningRecordStatus = null;
        updated.attendanceSignInAt = null;
      }
      rows[i] = patchSessionViewModel(updated, { isProjected: false, kind: 'materialized' });
      changed = true;
    }

    if (!changed && vm?.date) {
      rows.push(patchSessionViewModel(vm, { isProjected: false, kind: 'materialized' }));
      changed = true;
    }

    if (changed) {
      sessionsByCourse.value = {
        ...sessionsByCourse.value,
        [key]: mergeSessionViewModels(rows, []),
      };
    }
  }

  const filteredSessionUnits = (course, filter) => {
    const units = primarySessionUnits(course);
    if (!filter || filter === 'all') return units;
    return units.filter((u) => sessionChipGroup(getSessionStateClass(course, (u.date || '').slice(0, 10), u.id)) === filter);
  };

  return {
    expandedDates,
    toggleDates,
    rememberSessionDates,
    sessions,
    sessionUnits,
    primarySessionUnits,
    filteredSessionUnits,
    upcomingSessionPreview,
    allSessionUnits,
    cancelledSessionCount,
    movedOrCancelledUnits,
    sessionRowKey,
    getSessionNumber,
    getSessionNumberMap,
    countNonLeaveSessions,
    effectiveSessionCount,
    leaveSessionCount,
    getSessionPlanningStatus,
    sessionCountWarning,
    canMaterializeProjectedSession,
    getCourseSessionRows,
    getSessionRowsForDate,
    getSessionRowById,
    getSessionDisplayRow,
    getSessionState,
    getSessionStateLabel,
    getSessionStateClass,
    getSessionTooltip,
    getCourseCompletedDates,
    getCompletedSessionCount,
    isCompletedDate,
    displaySessions,
    isSessionMode,
    getPurchasedSessions,
    getRawRemainingSessions,
    getUsedSessions,
    displayRemainingSessions,
    formatAttendanceTooltipTime,
    updateLocalSessionRow,
    replaceSessionsForCourse,
    ensureCompletedSessionDatesLoaded,
    reloadCourseSessions,
    loadClassSessionsForCourses,
    loadEffectiveSessionDates,
    LEAVE_STATUSES,
    ATTENDED_SESSION_STATUSES,
  };
}
