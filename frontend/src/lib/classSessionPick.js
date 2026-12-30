/**
 * Pick the best ClassSession row when multiple sessions exist on the same date.
 * Used by substitute flow so makeup / rescheduled slots are not confused with the original slot.
 */

export const SESSION_STATUS_PRIORITY = {
  attended: 0,
  completed: 0,
  late: 0,
  absent: 0,
  scheduled: 1,
  leave: 2,
  leave_adjusted: 2,
  excused: 2,
  cancelled: 3,
};

export function normalizeTimeTo30(timeStr) {
  const raw = String(timeStr || '').trim();
  if (!raw) return '';
  const parts = raw.split(':');
  const h = Number(parts[0]);
  const m = Number(parts[1] ?? 0);
  if (!Number.isFinite(h)) return '';
  const mins = h * 60 + (Number.isFinite(m) ? m : 0);
  const rounded = Math.round(mins / 30) * 30;
  const rh = Math.floor(rounded / 60) % 24;
  const rm = rounded % 60;
  return `${String(rh).padStart(2, '0')}:${String(rm).padStart(2, '0')}`;
}

function timeToMinutes(hhmm) {
  const raw = String(hhmm || '').trim();
  if (!raw) return null;
  const parts = raw.split(':');
  const h = Number(parts[0]);
  const m = Number(parts[1] ?? 0);
  if (!Number.isFinite(h) || !Number.isFinite(m)) return null;
  return h * 60 + m;
}

export function pickBestSessionRow(candidates) {
  if (!candidates?.length) return null;
  if (candidates.length === 1) return candidates[0];
  return candidates.slice().sort((a, b) => {
    const pa = SESSION_STATUS_PRIORITY[String(a.status || '').toLowerCase()] ?? 2;
    const pb = SESSION_STATUS_PRIORITY[String(b.status || '').toLowerCase()] ?? 2;
    if (pa !== pb) return pa - pb;
    return (Number(b.id) || 0) - (Number(a.id) || 0);
  })[0];
}

/**
 * Resolve which ClassSession row a given (date, optional time hint) refers to.
 * Same-date exact-time match wins; otherwise falls back to the best same-date
 * row so a session whose actual time deviates from a course's default/contract
 * start_time (e.g. #211 逐堂手動排課 with a user-chosen time) is still found —
 * mirrors how Google Calendar keys an instance's identity off its date/series
 * position rather than its current displayed time, so a moved/off-template
 * occurrence doesn't become unresolvable (see #224 / #1041).
 * @param {Array<{id:number, session_date?:string, SessionDate?:string, start_time?:string, status?:string}>} sessions
 * @param {string} dateYmd
 * @param {string} [startTimeHint] HH:mm from the calendar cell / modal
 * @returns {object|null} the matched session row, or null
 */
export function resolveSessionRowForCell(sessions, dateYmd, startTimeHint) {
  const targetYmd = String(dateYmd || '').slice(0, 10);
  if (!targetYmd || !Array.isArray(sessions) || !sessions.length) return null;

  const sameDateRows = sessions.filter((r) => {
    const d = String(r.session_date || r.SessionDate || '').slice(0, 10);
    return d === targetYmd;
  });
  if (!sameDateRows.length) return null;

  const hint = normalizeTimeTo30(startTimeHint || '');
  if (hint) {
    const exact = sameDateRows.filter(
      (r) => normalizeTimeTo30(r.start_time || r.StartTime || '') === hint
    );
    if (exact.length) return pickBestSessionRow(exact);

    // in-app #239: a course can have more than one ClassSession on the same
    // date (R39). With no exact-time match, do not silently fall back to
    // "any row on this date" by status/id alone -- that can target a
    // different occurrence than the cell the caller is acting on, so a
    // substitute/reschedule write "succeeds" against the wrong ClassSession
    // while the cell the director is looking at never changes. Mirror the
    // Google Calendar identity model: prefer the same-date row whose time is
    // closest to the hint before falling back to status/id.
    if (sameDateRows.length > 1) {
      const hintMinutes = timeToMinutes(hint);
      let bestDelta = Infinity;
      let nearest = [];
      for (const row of sameDateRows) {
        const rowMinutes = timeToMinutes(normalizeTimeTo30(row.start_time || row.StartTime || ''));
        if (rowMinutes == null) continue;
        const delta = Math.abs(rowMinutes - hintMinutes);
        if (delta < bestDelta) {
          bestDelta = delta;
          nearest = [row];
        } else if (delta === bestDelta) {
          nearest.push(row);
        }
      }
      if (nearest.length) return pickBestSessionRow(nearest);
    }
  }

  return pickBestSessionRow(sameDateRows);
}

/**
 * in-app #690: the lesson an action in the calendar edit window writes to is the one the user clicked.
 * Re-resolving from the contract's default start time picked the other lesson of the day when two lessons
 * sat equally far from it (15:00 and 17:00 around 16:00) and cancelled a lesson that was already taught.
 * A remembered lesson that is no longer on that date (moved or removed by a refresh) resolves to nothing: the caller
 * must make the user reopen the lesson. The time guess is only for windows opened without a clicked lesson.
 * @param {Array<object>} sessions lessons of one contract
 * @param {number|string|null} clickedId id remembered at click time
 * @param {string} dateYmd
 * @param {string} [startTimeHint]
 * @param {boolean} [fromCell] the window was opened from a calendar cell, which carries the lesson's own id: no id then
 *   means the cell has no lesson row, and nothing may be guessed in its place
 * @returns {object|null}
 */
export function resolveClickedSessionRow(sessions, clickedId, dateYmd, startTimeHint, fromCell = false) {
  if (clickedId == null) return fromCell ? null : resolveSessionRowForCell(sessions, dateYmd, startTimeHint);
  const targetYmd = String(dateYmd || '').slice(0, 10);
  if (!targetYmd || !Array.isArray(sessions)) return null;
  return sessions.find((r) => String(r.id) === String(clickedId)
    && String(r.session_date || r.SessionDate || '').slice(0, 10) === targetYmd) ?? null;
}

/**
 * Exact non-cancelled lesson id for a calendar cell (same date + normalized start time); null when unmaterialized.
 * Used by day-view teacher columns where raw courses do not go through mergeWeekCalendarOccurrences().
 */
export function exactSessionIdForCell(sessions, dateYmd, startTime) {
  const targetYmd = String(dateYmd || '').slice(0, 10);
  const targetTime = normalizeTimeTo30(startTime || '');
  if (!targetYmd || !targetTime || !Array.isArray(sessions) || !sessions.length) return null;
  const exact = sessions.filter((r) =>
    String(r.session_date || r.SessionDate || '').slice(0, 10) === targetYmd
    && normalizeTimeTo30(r.start_time || r.StartTime || '') === targetTime
    && !['cancelled', 'voided'].includes(String(r.status || r.Status || '').toLowerCase())
  );
  return exact.length ? pickBestSessionRow(exact)?.id ?? null : null;
}

/** What the confirm showed about a lesson: enough to see it was moved, retimed, reassigned or marked since. */
export function lessonSnapshot(row, fallbackCourseId = null) {
  if (!row?.id) return null;
  const hm = (v) => String(v || '').slice(0, 5);
  const rawCourseId = row.student_class_id ?? row.StudentClassID ?? fallbackCourseId;
  const courseId = rawCourseId != null && rawCourseId !== '' && Number.isFinite(Number(rawCourseId)) && Number(rawCourseId) > 0
    ? Number(rawCourseId)
    : null;
  return {
    id: row.id,
    session_date: String(row.session_date || row.SessionDate || '').slice(0, 10),
    start_time: hm(row.start_time || row.StartTime),
    end_time: hm(row.end_time || row.EndTime),
    status: String(row.status || 'scheduled').toLowerCase(),
    ...(courseId != null ? { student_class_id: courseId } : {}),
  };
}

/** The lesson shown in the confirm is still the one about to be written: same id, contract, date, time and status. */
export function sameLessonAsConfirmed(row, confirmed, fallbackCourseId = null) {
  const now = lessonSnapshot(row, fallbackCourseId);
  const prev = lessonSnapshot(confirmed, fallbackCourseId);
  return !!now && !!prev?.id && String(now.id) === String(prev.id)
    && ['session_date', 'start_time', 'end_time', 'status', 'student_class_id'].every((k) => now[k] === prev[k]);
}

/** in-app #690: names the lesson a cancel will hit, so a wrong target is visible before the click. */
export function cancelTargetLabel(row) {
  if (!row) return '';
  const hm = (v) => String(v || '').slice(0, 5);
  const md = String(row.session_date || row.SessionDate || '').slice(5, 10).replace('-', '/');
  const time = [hm(row.start_time || row.StartTime), hm(row.end_time || row.EndTime)].filter(Boolean).join('–');
  const taught = ['attended', 'late', 'completed'].includes(String(row.status || '').toLowerCase());
  return [md, time].filter(Boolean).join(' ') + (taught ? '（已點名）' : '');
}

/**
 * @param {Array<{id:number, session_date?:string, SessionDate?:string, start_time?:string, status?:string}>} sessions
 * @param {string} dateYmd
 * @param {string} [startTimeHint] HH:mm from the calendar cell / modal
 * @returns {number|null}
 */
export function resolveSessionIdForSubstitute(sessions, dateYmd, startTimeHint) {
  const hit = resolveSessionRowForCell(sessions, dateYmd, startTimeHint);
  return hit?.id != null ? Number(hit.id) : null;
}

/**
 * Collapse duplicate ClassSession rows for the same student on the same date/time slot.
 * Overlapping renewal courses can materialize two sessions at one slot; teacher week
 * view and overdue lists must show one row (in-app #185 / #173 family).
 * @param {Array<{id?:number, student_id?:number, student_name?:string, session_date?:string, start_time?:string, status?:string, learning_record_status?:string}>} sessions
 */
export function dedupeSessionsByStudentSlot(sessions = []) {
  const bestByKey = new Map();
  // Rows that cannot be resolved to a (student, date, slot) key are NEVER dropped —
  // a display de-dupe must not silently lose sessions. Collapsing applies only to
  // confirmed same-student/same-slot duplicates; everything else passes through.
  // Guards the in-app #188 regression where a row missing start_time/student would
  // vanish from the teacher week view via an early `continue`.
  const passthrough = [];
  const scoreRow = (row) => {
    const st = String(row?.status || '').toLowerCase();
    const attended = ['attended', 'completed', 'late', 'absent'].includes(st) ? 100 : 0;
    const lr = String(row?.learningRecordStatus ?? row?.learning_record_status ?? '').toLowerCase();
    const lrScore = lr === 'approved' ? 10 : lr === 'pending' ? 5 : 0;
    const materialized = row?.isProjected ? 0 : 2;
    return attended + lrScore + materialized + (Number(row?.id) || 0) / 1e6;
  };

  for (const row of sessions) {
    // fetchClassSessions returns SessionViewModel camelCase fields, while a few
    // legacy callers still pass raw API rows. Support both contracts so a
    // renewal-overlap pair cannot render as two evaluation cards (#236).
    const rawStudentId = row?.studentId ?? row?.student_id;
    const sid = rawStudentId != null ? `sid:${rawStudentId}` : '';
    const name = String(row?.studentName ?? row?.student_name ?? '').trim().toLowerCase();
    const studentKey = sid || (name ? `name:${name}` : '');
    const date = String(row?.date ?? row?.session_date ?? '').slice(0, 10);
    const start = normalizeTimeTo30(row?.startTime ?? row?.start_time ?? '');
    const key = studentKey && date && start ? `${studentKey}|${date}|${start}` : '';
    if (!key) {
      passthrough.push(row);
      continue;
    }
    const prev = bestByKey.get(key);
    if (!prev || scoreRow(row) >= scoreRow(prev)) {
      bestByKey.set(key, row);
    }
  }

  return [...bestByKey.values(), ...passthrough];
}
