/** Mixed occupancy (#1889): remaining = capacity(incoming type) − unique students. */
import { classTypeLabel } from './calendarFormat.js';

export const TEACHER_SLOT_ABSOLUTE_MAX = 3;

export const CLASS_CAPACITY = {
  one_on_one: 1,
  one_on_two: 2,
  one_on_three: 3,
  tutoring: 1,
  trial: 1,
};

/** Backend availability remaining uses tutoring=4; calendar badge uses 1. */
export const AVAILABILITY_CLASS_CAPACITY = {
  one_on_one: 1,
  one_on_two: 2,
  one_on_three: 3,
  tutoring: 4,
  trial: 1,
};

export function capacityForClassType(type) {
  return CLASS_CAPACITY[String(type || '')] ?? 1;
}

export function availabilityCapacityForClassType(type) {
  return AVAILABILITY_CLASS_CAPACITY[String(type || '')] ?? 1;
}

export function uniqueStudentCount(courses = []) {
  const keys = new Set();
  for (const course of courses) {
    const studentId = Number(course?.student_id || course?.StudentID || 0);
    if (studentId > 0) {
      keys.add(`s:${studentId}`);
      continue;
    }
    const rowId = course?.id ?? course?.ID ?? '';
    keys.add(rowId !== '' ? `c:${rowId}` : `row:${keys.size}`);
  }
  return keys.size;
}

export function displayMaxForClassTypes(types = []) {
  const list = (types || []).map((type) => String(type || ''));
  if (list.includes('one_on_one')) return 1;
  if (list.includes('one_on_three')) return TEACHER_SLOT_ABSOLUTE_MAX;
  if (list.includes('one_on_two')) return 2;
  return TEACHER_SLOT_ABSOLUTE_MAX;
}

export function occupancyBadge({ courses = [] } = {}) {
  const count = uniqueStudentCount(courses);
  if (count === 0) {
    return {
      count: 0,
      max: TEACHER_SLOT_ABSOLUTE_MAX,
      color: '#10b981',
      label: '',
      tooltip: '',
    };
  }
  const types = courses.map((course) => String(course.class_type || ''));
  // in-app #426: a trial targeting one_on_three makes the slot one-on-three, same as the guard.
  const max = isOneOnThreeSlot(courses) ? TEACHER_SLOT_ABSOLUTE_MAX : displayMaxForClassTypes(types);
  const remaining = Math.max(0, max - count);
  const full = count >= max;
  const color = full ? '#ef4444' : remaining === 1 ? '#f59e0b' : '#10b981';
  const status = full ? '已滿' : `可再收 ${remaining} 位`;
  const parts = [];
  for (const type of ['one_on_one', 'one_on_two', 'one_on_three']) {
    if (!types.includes(type)) continue;
    const rem = Math.max(0, capacityForClassType(type) - count);
    const label = classTypeLabel(type);
    parts.push(rem === 0 ? `${label}已滿` : `${label}可再收 ${rem}`);
  }
  const detail = parts.length ? `：${parts.join('，')}` : '';
  // in-app #426 (Founder 1a): trials are seats; say how many of the total are trials.
  const trialCount = uniqueStudentCount(courses.filter((course) => String(course.class_type || '') === 'trial'));
  const trialNote = trialCount > 0 ? `（含試聽 ${trialCount} 位）` : '';
  return {
    count,
    max,
    color,
    label: `${count}/${max}`,
    tooltip: `本分校 ${count} 位${trialNote}（上限 ${max} 位，${status}）${detail}`,
    remaining,
  };
}

/**
 * in-app #426: a slot is one-on-three when a booking is a one_on_three course or a trial
 * whose trial_target_class_type is one_on_three, and no booking is one_on_one.
 * Mirrors ScheduleGuardService::isOneOnThreeSlot().
 */
function spanBounds(span) {
  const start = String(span?.start_time ?? span?.startTime ?? span?.start ?? '');
  const end = String(span?.end_time ?? span?.endTime ?? span?.end ?? '');
  const seconds = (value) => {
    const match = value.match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/);
    if (!match) return null;
    const hour = Number(match[1]);
    const minute = Number(match[2]);
    const second = match[3] === undefined ? 0 : Number(match[3]);
    return hour <= 23 && minute <= 59 && second <= 59
      ? (hour * 60 + minute) * 60 + second
      : null;
  };
  const startSeconds = seconds(start);
  const endSeconds = seconds(end);
  return startSeconds != null && endSeconds != null && endSeconds > startSeconds
    ? { start: startSeconds, end: endSeconds }
    : null;
}

export function isOneOnThreeSlot(bookings = [], requestedSpan = null) {
  const requested = requestedSpan == null ? null : spanBounds(requestedSpan);
  let oneOnThree = false;
  for (const booking of bookings || []) {
    const type = String(booking?.class_type || '');
    if (type === 'one_on_one') return false;
    const establishesOneOnThree = type === 'one_on_three'
      || (type === 'trial' && String(booking?.trial_target_class_type || '') === 'one_on_three');
    if (!establishesOneOnThree) continue;
    if (requested) {
      const bookingSpan = spanBounds(booking);
      if (!bookingSpan || bookingSpan.start > requested.start || bookingSpan.end < requested.end) continue;
    } else if (requestedSpan != null) {
      continue;
    }
    if (establishesOneOnThree) {
      oneOnThree = true;
    }
  }
  return oneOnThree;
}

export function incomingClassConflict({
  incomingType,
  incomingTrialTarget = null,
  overlappingCourses = [],
  requestedSpan = null,
} = {}) {
  const unique = uniqueStudentCount(overlappingCourses);
  const types = overlappingCourses.map((course) => String(course.class_type || ''));
  const newMax = Math.min(capacityForClassType(incomingType), TEACHER_SLOT_ABSOLUTE_MAX);

  if (incomingType === 'trial') {
    // in-app #426 (Founder 1a + trial target): in a one-on-three slot trials take real
    // seats and several may join while the total stays within 3. Mirrors ScheduleGuardService.
    const incoming = {
      class_type: 'trial',
      trial_target_class_type: incomingTrialTarget,
      ...(requestedSpan == null ? {} : {
        start_time: requestedSpan?.start_time ?? requestedSpan?.startTime ?? requestedSpan?.start,
        end_time: requestedSpan?.end_time ?? requestedSpan?.endTime ?? requestedSpan?.end,
      }),
    };
    if (isOneOnThreeSlot([...overlappingCourses, incoming], requestedSpan)) {
      const full = unique >= TEACHER_SLOT_ABSOLUTE_MAX;
      return {
        blocked: full,
        reason: full ? 'absolute' : '',
        unique,
        newMax: TEACHER_SLOT_ABSOLUTE_MAX,
      };
    }
    const trialCount = uniqueStudentCount(
      overlappingCourses.filter((course) => String(course.class_type || '') === 'trial'),
    );
    return {
      blocked: trialCount >= 1,
      reason: trialCount >= 1 ? 'trial' : '',
      unique,
      newMax: 1,
    };
  }

  if (types.includes('one_on_one')) {
    return { blocked: true, reason: 'one_on_one', unique, newMax };
  }
  if (unique >= TEACHER_SLOT_ABSOLUTE_MAX) {
    return { blocked: true, reason: 'absolute', unique, newMax };
  }
  if (unique >= newMax) {
    return { blocked: true, reason: 'incoming_full', unique, newMax };
  }
  return { blocked: false, reason: '', unique, newMax };
}

export function uniqueOccupantsFromBusySlots(slots = [], requestedStart = '', requestedEnd = '') {
  // #4368: each busy row is one student's lesson; `occupant` (response-local) names that student. Count distinct
  // occupants of the rows overlapping the requested span, as the write guard does. Rows without it: derive per row.
  if (slots.length && slots.every((slot) => slot?.occupant !== undefined)) {
    const inSpan = requestedStart && requestedEnd
      ? slots.filter((slot) => timesOverlap(slot.start_time, slot.end_time, requestedStart, requestedEnd))
      : slots;
    return new Set(inSpan.map((slot) => slot.occupant)).size;
  }
  let unique = 0;
  for (const slot of slots) {
    const cap = availabilityCapacityForClassType(slot?.class_type);
    const remaining = slot?.remaining_capacity === undefined ? 0 : Number(slot.remaining_capacity);
    unique = Math.max(unique, Math.max(0, cap - remaining));
  }
  return unique;
}

function hhmm(value) {
  return String(value || '').slice(0, 5);
}

export function timesOverlap(aStart, aEnd, bStart, bEnd) {
  const aS = hhmm(aStart);
  const aE = hhmm(aEnd);
  const bS = hhmm(bStart);
  const bE = hhmm(bEnd);
  if (!aS || !aE || !bS || !bE) return false;
  return aS < bE && bS < aE;
}

function ymd(value) {
  const match = String(value || '').match(/^\d{4}-\d{2}-\d{2}/);
  return match ? match[0] : '';
}

function dateRangesOverlap(a, b) {
  const aStart = ymd(a?.conflict_start_date ?? a?.start_date ?? a?.first_class_date ?? a?.StartDate);
  const aEnd = ymd(a?.conflict_end_date ?? a?.end_date ?? a?.EndDate);
  const bStart = ymd(b?.conflict_start_date ?? b?.start_date ?? b?.first_class_date ?? b?.StartDate);
  const bEnd = ymd(b?.conflict_end_date ?? b?.end_date ?? b?.EndDate);

  // Legacy rows may not expose a date range. Keep the historical conservative
  // behavior for those rows; once either side has a complete range, use it to
  // avoid flagging renewals whose actual periods do not intersect.
  if (!aStart || !aEnd || !bStart || !bEnd) return true;
  return aStart <= bEnd && bStart <= aEnd;
}

function occupiesTeacherSlot(course) {
  const status = String(course?.status || '').toLowerCase();
  const stop = Number(course?.Stop ?? course?.stop ?? 0);
  return status !== 'inactive' && stop !== 1;
}

/**
 * #2007/#2006: flag courses that silently double-book the same teacher slot —
 * typically a renewal that left the old course open (root cause of #2006).
 * Course-management keeps paused rows visible for staff follow-up, so filter
 * explicit status=inactive / Stop=1 rows before checking teacher+day+time.
 * Returns a Set of course ids (both sides of every conflicting pair).
 */
export function coursesWithSlotConflicts(courses = []) {
  const conflicted = new Set();
  const list = (Array.isArray(courses) ? courses : []).filter(occupiesTeacherSlot);
  for (let i = 0; i < list.length; i++) {
    for (let j = i + 1; j < list.length; j++) {
      const a = list[i];
      const b = list[j];
      const teacherA = a?.teacher_id ?? a?.TeacherID;
      const teacherB = b?.teacher_id ?? b?.TeacherID;
      if (!teacherA || !teacherB || String(teacherA) !== String(teacherB)) continue;

      const daysA = (a?.days_of_week?.length ? a.days_of_week : [a?.day_of_week])
        .filter((d) => d != null).map(Number);
      const daysB = (b?.days_of_week?.length ? b.days_of_week : [b?.day_of_week])
        .filter((d) => d != null).map(Number);
      if (!daysA.some((d) => daysB.includes(d))) continue;

      if (!timesOverlap(a?.start_time, a?.end_time, b?.start_time, b?.end_time)) continue;
      if (!dateRangesOverlap(a, b)) continue;

      const idA = a?.id ?? a?.ID;
      const idB = b?.id ?? b?.ID;
      if (idA != null) conflicted.add(idA);
      if (idB != null) conflicted.add(idB);
    }
  }
  return conflicted;
}

export function pickerSlotConflict({
  overlappingSlots = [],
  coveredClassType = '',
  sessionCampusId = 0,
  branchNameMap = {},
  requestedStart = '',
  requestedEnd = '',
} = {}) {
  if (!overlappingSlots.length) {
    return { conflict: false, capacityWarn: false, conflictTooltip: '', conflictCampusId: 0, otherCampusConflict: false };
  }

  const unique = uniqueOccupantsFromBusySlots(overlappingSlots, requestedStart, requestedEnd);
  const hasOneOnOne = overlappingSlots.some(
    (slot) => String(slot.class_type || '') === 'one_on_one',
  );
  const covered = String(coveredClassType || '');
  let remaining;
  if (covered) {
    // #4368: server-classified (guard rule) one-on-three slot lets a trial take a real seat, only when that slot spans
    // the whole requested trial (ScheduleGuardService::isOneOnThreeSlot with $span); no span given = no lift.
    const reqS = hhmm(requestedStart);
    const reqE = hhmm(requestedEnd);
    const trialInOneOnThree = covered === 'trial' && Boolean(reqS && reqE) && overlappingSlots.some((slot) => (
      slot.one_on_three && hhmm(slot.start_time) <= reqS && hhmm(slot.end_time) >= reqE
    ));
    const coveredCap = trialInOneOnThree
      ? TEACHER_SLOT_ABSOLUTE_MAX
      : Math.min(availabilityCapacityForClassType(covered), TEACHER_SLOT_ABSOLUTE_MAX);
    remaining = hasOneOnOne && covered !== 'trial' ? 0 : Math.max(0, coveredCap - unique);
  } else {
    remaining = Math.max(0, ...overlappingSlots.map((slot) => (
      slot.remaining_capacity === undefined ? 0 : Number(slot.remaining_capacity)
    )));
  }

  const sessionCampus = Number(sessionCampusId || 0);
  const other = overlappingSlots.find((slot) => {
    const campusId = Number(slot.campus_id || 0);
    return campusId > 0 && sessionCampus > 0 && campusId !== sessionCampus
      && !(slot.same_site_campus_ids || []).map(Number).includes(sessionCampus);
  });
  // Backend substitute rejects any other-campus overlap regardless of capacity.
  const conflict = Boolean(other) || remaining <= 0 || unique >= TEACHER_SLOT_ABSOLUTE_MAX;
  const capacityWarn = !conflict && unique > 0;
  const local = overlappingSlots.find((slot) => Number(slot.campus_id || 0) > 0) || overlappingSlots[0];
  const conflictCampusId = Number((conflict && (other || local)?.campus_id) || 0);
  let conflictTooltip = '';
  if (conflict) {
    if (other) {
      const name = branchNameMap[other.campus_id] || `分校#${other.campus_id}`;
      conflictTooltip = `於其他分校（${name}）已有課`;
    } else {
      conflictTooltip = '本分校此時段已滿';
    }
  }

  return { conflict, capacityWarn, conflictTooltip, conflictCampusId, otherCampusConflict: conflict && Boolean(other) };
}
