// @ts-check
/**
 * What the calendar must draw for one day, judged from the class sessions the acceptance served it (#5175, #5178).
 * A card exposes its identity in its aria-label: "{date} {start_time} {student} {subject}，點擊查看詳細資訊"
 * (SmartCalendar.vue getCourseAriaLabel). Matching on date + time + student keeps the check independent of the
 * subject wording and of the card layout (day view, week view, split slot).
 */
import { getSubjectLabel } from '../../src/lib/constants.js';
import { strictYmd } from './classSessionReadResponder.js';

const DEAD_STATUSES = ['cancelled', 'voided'];

const ymd = (value) => String(value ?? '').slice(0, 10);
const hm = (value) => String(value ?? '').slice(0, 5);
const field = (row, ...keys) => {
  for (const key of keys) if (row?.[key] !== undefined && row?.[key] !== null) return row[key];
  return null;
};

function identity(row) {
  return {
    date: ymd(field(row, 'session_date', 'SessionDate')),
    time: hm(field(row, 'start_time', 'StartTime')),
    student: String(field(row, 'student_name', 'studentName') ?? '').trim(),
    live: !DEAD_STATUSES.includes(String(field(row, 'status', 'Status') ?? '').toLowerCase()),
  };
}

const slot = row => [
  field(row, 'student_class_id', 'student_course_id', 'StudentClassID'),
  ymd(field(row, 'session_date', 'schedule_date', 'SessionDate')),
  hm(field(row, 'start_time', 'StartTime')),
].join('|');
const status = row => String(field(row, 'status', 'Status') ?? '').toLowerCase();

/** StudentClassController limits the result to 1000 per page. Do not follow server-supplied links. */
export async function readCalendarCourses(first, readPage, requiredIds) {
  const courses = new Map();
  const needed = new Set(requiredIds);
  for (let page = 1; page <= 5; page++) {
    const payload = page === 1 ? first : await readPage(page);
    if (payload?.current_page !== page || payload.last_page !== first.last_page
        || !Number.isSafeInteger(payload.last_page) || payload.last_page < page
        || !Array.isArray(payload.data) || payload.data.length > 1000) break;
    for (const course of payload.data) {
      if (!Number.isSafeInteger(course?.id) || course.id <= 0 || courses.has(course.id)) {
        throw new Error('Invalid or duplicated calendar course');
      }
      courses.set(course.id, course);
      needed.delete(course.id);
    }
    if (!needed.size) return courses;
    if (payload.last_page === page) break;
  }
  throw new Error('Calendar course evidence is incomplete');
}

/** Schedules have student_id but no student_name. Resolve the same student in the scoped contract. */
export function orphanCardIdentity(row, courses) {
  const course = courses.get(row.student_course_id);
  const student = String(course?.student_name ?? '').trim();
  const subject = String(getSubjectLabel(course?.subject || row.subject)).trim();
  const date = strictYmd(row.schedule_date);
  const time = hm(row.start_time);
  if (!course || !Number.isSafeInteger(row.student_id) || row.student_id <= 0 || course.student_id !== row.student_id
      || !student || !subject || !date || !/^([01]\d|2[0-3]):[0-5]\d$/.test(time)) {
    throw new Error('Missing or inconsistent reschedule card identity');
  }
  return { student, subject, prefix: date + ' ' + time };
}

/** Evaluated in the page. Return only a count, never card contents. */
export function countOrphanCards(cards, identity) {
  return cards.filter(card => {
    const label = card.getAttribute('aria-label') || '';
    // SmartCalendar optionally prefixes a teacher and appends class type and badges.
    if (!/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})? .+/.test(label)) {
      throw new Error('Incomplete calendar card identity');
    }
    const pair = ' ' + identity.student + ' ' + identity.subject;
    return label.startsWith(identity.prefix) && (label + ' ').replaceAll('，', ' ').includes(pair + ' ');
  }).length;
}

function isExhausted(row, courses) {
  const course = courses.get(row.student_class_id);
  const count = course?.sessions_purchased;
  const used = course?.usage_balance_diagnostic?.expected_used_sessions;
  return course?.payment_type === 'session' && (row.student_id == null || course.student_id === row.student_id)
    && Number.isSafeInteger(count) && count > 0 && Number.isSafeInteger(used) && used >= count;
}

/** #5178: a projection error must not change which reschedules have a persisted lesson. */
export function orphanReschedules(schedules, stored, served, today, courses = new Map()) {
  const remaining = new Map(stored.map(row => [row.id, row]));
  for (const row of served) {
    const match = remaining.get(row.id);
    if (!match || slot(row) !== slot(match) || status(row) !== status(match)) {
      throw new Error('Calendar projection is not backed by the stored class sessions');
    }
    remaining.delete(row.id);
  }
  // The projection may suppress future reservations once the contract is used up.
  for (const row of remaining.values()) {
    if (row.session_date <= today || !['scheduled', 'rescheduled'].includes(status(row)) || !isExhausted(row, courses)) {
      throw new Error('Stored class session missing from the calendar projection');
    }
  }
  const slots = new Set(stored.filter(row => !DEAD_STATUSES.includes(status(row))).map(slot));
  return schedules.filter(row => status(row) === 'scheduled' && row.original_schedule_id
    && row.student_course_id && !slots.has(slot(row)));
}

/** Sessions of `date`: live ones the calendar must draw, and every one (any status) a card may legitimately show. */
export function sessionsOfDay(rows, date) {
  const all = (Array.isArray(rows) ? rows : []).map(identity).filter((item) => item.date === date);
  return { live: all.filter((item) => item.live && item.student !== '' && item.time !== ''), all };
}

const labelMatches = (label, item) => label.startsWith(`${item.date} ${item.time}`) && label.includes(item.student);

/**
 * Compare drawn card labels with the sessions of the day.
 *  - matched: live sessions with a drawn card;
 *  - wrongDay: labels carrying a date other than `date` (the day view draws only the selected day);
 *  - phantom: labels of this day that match no served session of any status (informational, see drawsServedSessions).
 */
export function compareDrawnCards(labels, rows, date) {
  const { live, all } = sessionsOfDay(rows, date);
  const named = all.filter((item) => item.student !== '');
  const cards = (Array.isArray(labels) ? labels : []).map(String);
  const matched = live.filter((item) => cards.some((label) => labelMatches(label, item)));
  const wrongDay = cards.filter((label) => /^\d{4}-\d{2}-\d{2} /.test(label) && !label.startsWith(`${date} `));
  const phantom = cards.filter((label) => label.startsWith(`${date} `)
    && !named.some((item) => labelMatches(label, item)));
  return { expected: live.length, matched: matched.length, wrongDay, phantom };
}

/** One readable line for a failed poll. */
export function describeDrawnCards(result) {
  return `served live sessions=${result.expected}, drawn for them=${result.matched}, `
    + `cards of another day=${result.wrongDay.length}, cards with no served session=${result.phantom.length}`;
}

/**
 * True when the calendar draws the day correctly: at least one served session is drawn and no card of another day.
 * Cards with no served session that day (`phantom`) are not a failure: the calendar legitimately draws recurrence
 * cards from the contract weekday, schedule-only makeup/exception cards and cards at the contract slot time
 * (calendarOccurrenceMerge.js). They are reported as coverage only.
 */
export function drawsServedSessions(result) {
  return result.expected > 0 && result.matched > 0 && result.wrongDay.length === 0;
}
