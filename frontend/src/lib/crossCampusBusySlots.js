/**
 * Pure helpers for the calendar's cross-campus availability hint.
 *
 * The availability endpoint is already permission-checked and returns only
 * metadata.  These helpers intentionally keep this feature presentation-only:
 * they filter to another campus and report interval overlap without changing
 * scheduling or conflict decisions.
 */

function toMinutes(value) {
  const match = String(value ?? '').trim().match(/^(\d{1,2}):(\d{2})/);
  if (!match) return null;
  const hours = Number(match[1]);
  const minutes = Number(match[2]);
  if (!Number.isInteger(hours) || !Number.isInteger(minutes) || hours < 0 || hours > 23 || minutes > 59) {
    return null;
  }
  return hours * 60 + minutes;
}

export function normalizeCrossCampusBusySlots(slots, currentCampusId) {
  const campus = Number(currentCampusId);
  if (!Number.isInteger(campus) || campus <= 0 || !Array.isArray(slots)) return [];

  return slots
    .map((slot) => {
      const start = toMinutes(slot?.start_time);
      const end = toMinutes(slot?.end_time);
      const slotCampus = Number(slot?.campus_id);
      if (!Number.isInteger(slotCampus) || slotCampus <= 0 || slotCampus === campus) return null;
      if (start == null || end == null || end <= start) return null;
      // in-app #515: capacity is irrelevant here. A group class with a free seat at another campus still
      // has the teacher on site there (same rule as slotOccupancy's other-campus conflict).
      return { start, end, campusId: slotCampus };
    })
    .filter(Boolean)
    .sort((a, b) => a.start - b.start || a.end - b.end || a.campusId - b.campusId);
}

export function hasCrossCampusBusySlot(slots, hour) {
  const start = Number(hour) * 60;
  if (!Number.isInteger(start) || start < 0) return false;
  const end = start + 60;
  return (Array.isArray(slots) ? slots : []).some((slot) => slot.start < end && slot.end > start);
}


/** Server cap on one batch availability request (SubstituteController::AVAILABILITY_BATCH_MAX). */
export const AVAILABILITY_BATCH_MAX = 30;

/**
 * #5061: the day view's cross-campus hints for every teacher column with one batch request (per 30 ids) instead of
 * one request per teacher. Advisory like before: a teacher the server drops, or a failed request, gets no hint.
 */
export async function loadCrossCampusBusyByTeacher(teacherIds, date, currentCampusId, fetchBatch) {
  const ids = (teacherIds || []).map(Number).filter((id) => id > 0);
  const byTeacher = Object.fromEntries(ids.map((id) => [String(id), []]));
  for (let i = 0; i < ids.length; i += AVAILABILITY_BATCH_MAX) {
    try {
      const response = await fetchBatch(ids.slice(i, i + AVAILABILITY_BATCH_MAX), date);
      for (const entry of Array.isArray(response?.teachers) ? response.teachers : []) {
        const key = String(entry?.teacher_id);
        if (key in byTeacher) byTeacher[key] = normalizeCrossCampusBusySlots(entry?.busy_slots, currentCampusId);
      }
    } catch {
      // Availability is advisory; a failed request must not alter the existing calendar or booking behavior.
    }
  }
  return byTeacher;
}
