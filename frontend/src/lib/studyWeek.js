// issue 5269 step 2: date and grouping helpers for the teacher's weekly study plan.
// Dates are date-only 'YYYY-MM-DD' strings; day math reuses learningPlanGantt (UTC day numbers, no local-time parsing).
import { addDays, formatMd } from './learningPlanGantt';
import { getWeekRange } from './calendarPrint.js';

const WEEKDAYS = ['一', '二', '三', '四', '五', '六', '日'];

// Same values as StudentStudyTask::KINDS on the server.
export const KIND_OPTIONS = Object.freeze([
  { value: 'preview', label: '預習' },
  { value: 'homework', label: '作業' },
  { value: 'review', label: '複習' },
  { value: 'correction', label: '訂正' },
  { value: 'other', label: '其他' },
]);
export const KIND_LABELS = Object.freeze(Object.fromEntries(KIND_OPTIONS.map((k) => [k.value, k.label])));

// Monday to Sunday of any day: calendarPrint's getWeekRange (UTC parse of a date-only string), not a second implementation.
export const weekStartOf = (ymd) => getWeekRange(ymd).start;
export const weekDays = (start) => Array.from({ length: 7 }, (_, i) => addDays(start, i));
const weekdayIndex = (ymd) => weekDays(weekStartOf(ymd)).indexOf(ymd);
export const dayLabel = (ymd) => `週${WEEKDAYS[weekdayIndex(ymd)]} ${formatMd(ymd)}`;
export const weekRangeText = (start) => `${formatMd(start)} – ${formatMd(addDays(start, 6))}`;

/** { 'YYYY-MM-DD': task[] } with a key for every day of the week; tasks of other days are ignored. */
export function groupByDay(tasks, days) {
  const out = Object.fromEntries(days.map((d) => [d, []]));
  for (const t of tasks) if (out[t.due_date]) out[t.due_date].push(t);
  return out;
}

// The staff API returns a timestamp; a missing or malformed status cannot count as a finished task.
export function isStudentTask(row, studentId, days) {
  if (!Number.isSafeInteger(row?.id) || row.id < 1 || row.student_id !== Number(studentId)
    || !days.includes(row.due_date) || typeof row.title !== 'string' || !row.title.trim()) return false;
  const time = row.done_at;
  return time === null || (typeof time === 'string' && /^\d{4}-\d\d-\d\d[ T]/.test(time)
    && Number.isFinite(Date.parse(time.replace(' ', 'T'))) && addDays(time.slice(0, 10), 0) === time.slice(0, 10));
}

export function studentWeekList(body, studentId, days) {
  const rows = body?.data;
  if (!Array.isArray(rows) || (body.has_more !== undefined && typeof body.has_more !== 'boolean')
    || (body.has_more && !rows.length) || rows.some((t) => !isStudentTask(t, studentId, days))
    || new Set(rows.map((t) => t.id)).size !== rows.length) throw new Error('Invalid study week');
  // Older API versions silently cap the response at 500.
  return { rows, partial: body.has_more ?? rows.length >= 500 };
}

/** StudentStudyTaskBulkController returns newly created, unfinished tasks and a count of duplicates. */
export function copiedWeek(body, studentId, days, priorIds) {
  const { rows, partial } = studentWeekList(body, studentId, days);
  const skipped = body.skipped;
  if (partial || !Number.isSafeInteger(skipped) || skipped < 0 || rows.length + skipped > 100
    || rows.some(t => t.done_at !== null || priorIds.has(t.id))) throw new Error('Invalid copied week');
  const message = rows.length ? `已複製上週的 ${rows.length} 個任務${skipped ? `，另有 ${skipped} 個這週已經有了` : ''}`
    : skipped ? '上週的任務這週都已經有了，沒有新增' : '上週沒有任務可以複製';
  return { rows, message };
}

/** A correct total alone cannot tell the teacher whether the selected students were covered. */
export function appliedToClassmates(result, selected) {
  const remaining = new Set(selected);
  const counts = { created: 0, skipped: 0, refused: 0 };
  if (!remaining.size || remaining.size !== selected.length || !Array.isArray(result?.results)) throw new Error('Missing classmate results');
  for (const row of result.results) {
    if (!Number.isSafeInteger(row?.student_id) || !remaining.delete(row.student_id)
      || typeof row.status !== 'string' || !Object.hasOwn(counts, row.status)) throw new Error('Invalid classmate result');
    counts[row.status]++;
  }
  if (remaining.size || Object.keys(counts).some(k => counts[k] !== result[k])) throw new Error('Invalid classmate totals');
  const parts = [`已套用到 ${counts.created} 位`];
  if (counts.skipped) parts.push(`${counts.skipped} 位本來就有這個任務`);
  if (counts.refused) parts.push(`${counts.refused} 位無法套用`);
  return parts.join('，');
}

/** Units of active plans whose date range touches the week, each tagged with its plan title. */
export function unitsInWeek(plans, start) {
  const end = addDays(start, 6);
  return plans.filter((p) => p.status === 'active')
    .flatMap((p) => (p.units || []).filter((u) => u.planned_start <= end && u.planned_end >= start).map((u) => ({ ...u, plan_title: p.title })));
}

// issue 5269 step 3 (progress strip): three measures from data the page already has. Each returns { status, ... }:
// 'ok' carries the numbers; any other status is a reason to show 「—」 (never a 0% that only means "no data").

/** Tasks done / total of the shown week. No tasks = nothing to measure (not 0%). */
export function weekTaskProgress(tasks) {
  const total = tasks.length;
  if (!total) return { status: 'none' };
  const done = tasks.filter((t) => t.done_at).length;
  return { status: 'ok', done, total, percent: Math.round((done * 100) / total) };
}

/**
 * Plan progress from the plan API's own `percent_done` / `units_behind`. Plans without units are skipped (the API answers 0 for
 * them, which would be a fake 0%). Count completions directly for multiple plans to avoid rounding twice.
 */
export function planProgress(plans) {
  const real = plans.filter((p) => p.status === 'active' && (p.units || []).length > 0);
  if (!real.length) return { status: plans.some((p) => p.status === 'active') ? 'no-units' : 'none' };
  if (real.some(p => !Number.isInteger(p.percent_done) || p.percent_done < 0 || p.percent_done > 100
      || !Number.isInteger(p.units_behind) || p.units_behind < 0 || p.units_behind > p.units.length)) {
    return { status: 'unavailable' };
  }
  const units = real.flatMap(p => p.units);
  let percent = real[0].percent_done;
  if (real.length > 1) {
    percent = units.every(u => u.completed_at !== undefined)
      ? Math.round(100 * units.filter(u => u.completed_at !== null).length / units.length)
      : Math.round(real.reduce((n, p) => n + p.percent_done * p.units.length, 0) / units.length);
  }
  const behind = real.reduce((n, p) => n + p.units_behind, 0);
  return { status: 'ok', percent, behind, plans: real.length };
}

/**
 * Attendance of the month of `today` from the already loaded learning-timeline items (the profile's own source).
 * The timeline keeps only the newest N rows per source: when a capped source may have cut into the month, say so instead of guessing.
 */
export function attendanceThisMonth(items, today, cappedSources = [], subject = '') {
  if (!Array.isArray(items)) return { status: 'unavailable' };
  const monthStart = `${today.slice(0, 7)}-01`;
  const month = items.filter((i) => (!subject || i.subject === subject)
    && i.session_status !== 'cancelled' && i.date >= monthStart && i.date <= today);
  // On a mixed-version deployment, do not guess from translated labels or publish a partial rate.
  if (month.some((i) => i.attendance && i.attended !== null && typeof i.attended !== 'boolean')) return { status: 'unavailable' };
  const mine = month.filter((i) => typeof i.attended === 'boolean');
  // Each capped source keeps only its newest rows: it may have cut into the month only if its OLDEST kept row is already inside the month.
  const oldestOf = (type) => items.filter((i) => i.type === type).reduce((min, i) => (i.date < min ? i.date : min), '9999-12-31');
  if (['evaluation', 'attendance'].some((type) => cappedSources.includes(type) && oldestOf(type) >= monthStart)) return { status: 'partial' };
  if (!mine.length) return { status: 'none' };
  const came = mine.filter((i) => i.attended).length;
  return { status: 'ok', came, total: mine.length, percent: Math.round((came * 100) / mine.length) };
}
