// #4970 step 4b: date/column math for the per-student learning-plan Gantt.
// Every date is a date-only 'YYYY-MM-DD' string. Days are counted as whole UTC day numbers, so there is no
// timezone or DST drift (never `new Date('YYYY-MM-DD')` + local getters).
const YMD = /^(\d{4})-(\d{2})-(\d{2})/;
const DAY_MS = 86400000;

// The overview also reads archived plans. Only the chart needs current, schedulable units.
const validId = id => ['number', 'string'].includes(typeof id) && Number.isSafeInteger(Number(id)) && Number(id) > 0;
const belongsTo = (row, id) => row?.student_id == null || Number(row.student_id) === Number(id);
const uniqueBy = (rows, key) => new Set(rows.map(row => Number(row[key]))).size === rows.length;
const validDay = day => typeof day === 'string' && day.length === 10 && YMD.test(day) && addDays(day, 0) === day;
const validRange = (start, end) => validDay(start) && validDay(end) && start <= end;

export function profilePlans(body, studentId, campusId) {
  const rows = body?.data;
  return Array.isArray(rows) && rows.every(p => validId(p?.id) && belongsTo(p, studentId)
    && (p.campus_id == null || !campusId || Number(p.campus_id) === Number(campusId))
    && Array.isArray(p.units) && p.units.every(u => u && typeof u === 'object'))
    && uniqueBy(rows, 'id') ? rows : null;
}

export function currentPlans(body, studentId, campusId) {
  const rows = profilePlans(body, studentId, campusId);
  if (!rows || !uniqueBy(rows, 'student_class_id') || !rows.every(p =>
    ['draft', 'active'].includes(p.status) && validId(p.student_class_id) && validRange(p.plan_start, p.plan_end)
    && Number.isInteger(p.percent_done) && p.percent_done >= 0 && p.percent_done <= 100
    && Number.isInteger(p.units_behind) && p.units_behind >= 0 && p.units_behind <= p.units.length
    && uniqueBy(p.units, 'id') && p.units.every(u => validId(u.id) && (u.plan_id == null || Number(u.plan_id) === Number(p.id))
      && 'completed_at' in u && validRange(u.planned_start, u.planned_end)))) {
    throw new Error('學習計畫資料不完整，請重新載入');
  }
  return rows;
}

export function activeCourses(body, studentId) {
  const page = Array.isArray(body?.data) ? body : body?.data;
  const rows = Array.isArray(body) ? body : page?.data;
  if (!Array.isArray(rows) || (page?.total != null && Number(page.total) !== rows.length)
    || Number(page?.last_page) > 1 || !rows.every(c => validId(c?.id) && belongsTo(c, studentId)) || !uniqueBy(rows, 'id')) {
    throw new Error('課程資料不完整，請重新載入');
  }
  return rows.filter(c => c.status !== 'inactive');
}

/** Whole day number of a date string (UTC-based, DST free); NaN when not a date. */
export function dayNumber(ymd) {
  const m = YMD.exec(String(ymd ?? ''));
  return m ? Math.floor(Date.UTC(+m[1], +m[2] - 1, +m[3]) / DAY_MS) : NaN;
}

export function addDays(ymd, n) {
  // eslint-disable-next-line no-restricted-syntax -- formats a UTC day number back to a calendar date, not "now"
  return new Date((dayNumber(ymd) + n) * DAY_MS).toISOString().slice(0, 10);
}

/** '2026-12-01' -> '12/01' */
export function formatMd(ymd) {
  const m = YMD.exec(String(ymd ?? ''));
  return m ? `${m[2]}/${m[3]}` : '';
}

/**
 * Week columns from plan_start. Column i covers plan_start + 7i .. + 7i + 6; a plan shorter than a week has one
 * column. `months` groups consecutive columns by the month of the day the column starts on.
 */
export function buildTimeline(planStart, planEnd) {
  const first = dayNumber(planStart);
  const last = Math.max(dayNumber(planEnd), first);
  if (Number.isNaN(first)) return { start: planStart, weeks: 0, totalDays: 0, columns: [], months: [] };
  const totalDays = last - first + 1;
  const weeks = Math.ceil(totalDays / 7);
  const columns = [];
  const months = [];
  for (let i = 0; i < weeks; i += 1) {
    const date = addDays(planStart, i * 7);
    columns.push({ index: i, date, label: formatMd(date) });
    const month = Number(date.slice(5, 7));
    const tail = months[months.length - 1];
    if (tail && tail.month === month) tail.span += 1;
    else months.push({ month, label: `${month}月`, startColumn: i + 1, span: 1 });
  }
  return { start: planStart, weeks, totalDays, columns, months };
}

const weekOf = (timeline, ymd) => Math.min(Math.max(Math.floor((dayNumber(ymd) - dayNumber(timeline.start)) / 7), 0), timeline.weeks - 1);

/** CSS grid lines (1-based, end exclusive) of a unit bar; both ends are clamped into the plan range. */
export function barSpan(timeline, unit) {
  const a = weekOf(timeline, unit.planned_start);
  const b = Math.max(weekOf(timeline, unit.planned_end), a);
  return { colStart: a + 1, colEnd: b + 2 };
}

/** 0..100 position of a date across the whole chart, or null when it falls outside the plan range. */
export function markerPercent(timeline, ymd) {
  const off = dayNumber(ymd) - dayNumber(timeline.start);
  if (Number.isNaN(off) || off < 0 || off >= timeline.totalDays) return null;
  return ((off + 0.5) / (timeline.weeks * 7)) * 100;
}

export const STATE_LABELS = { done: '已完成', behind: '落後', in_progress: '進行中', upcoming: '未開始', unplaced: '未排到堂' };

/** done wins over behind: a unit ticked after its planned end is done, not behind. */
export function unitState(unit, today, unplaced = false) {
  if (unit.completed_at) return 'done';
  if (unplaced) return 'unplaced';
  const t = dayNumber(today);
  if (dayNumber(unit.planned_end) < t) return 'behind';
  if (dayNumber(unit.planned_start) <= t) return 'in_progress';
  return 'upcoming';
}

export function dateRangeText(unit, unplaced = false) {
  return `${unplaced ? '暫估日期 ' : ''}${formatMd(unit.planned_start)}–${formatMd(unit.planned_end)}`;
}

/** #6469: ids of unfinished automatic units with no lesson of their own (calendar fallback or overflow). */
export function unplacedUnitIds(plan) {
  const summary = plan?.schedule_summary;
  if (summary?.mode !== 'sessions' || !Array.isArray(summary.segments)) return new Set();
  const ids = new Set(summary.segments
    .filter((s) => s?.used_calendar_fallback || s?.shortfall_sessions > 0)
    .flatMap((s) => (Array.isArray(s.overflow_unit_ids) ? s.overflow_unit_ids.map(Number) : [])));
  return new Set((plan.units || []).filter((u) => ids.has(Number(u.id)) && !u.completed_at && !u.dates_manual).map((u) => u.id));
}

/** 「於 11/09 的課完成」 when the unit was ticked from a lesson evaluation (#4970 step 5); '' otherwise. */
export function lessonDoneText(unit) {
  const md = unit?.completed_session_id ? formatMd(unit.completed_on) : '';
  return md ? `於 ${md} 的課完成` : '';
}

/** Screen-reader sentence: 第 3 單元 xx：12/01–12/14，落後 */
export function unitAriaText(unit, index, today, unplaced = false) {
  return `第 ${index + 1} 單元 ${unit.title}：${dateRangeText(unit, unplaced)}，${STATE_LABELS[unitState(unit, today, unplaced)]}${unit.dates_manual ? '，手動排程' : ''}`;
}

export function summaryText(plan) {
  const exam = plan.next_exam;
  const examText = !exam ? '計畫期間內沒有後續段考'
    : exam.days_left === 0 ? `${exam.label} 就是今天` : `距離${exam.label}還有 ${exam.days_left} 天`;
  return { percent: `完成 ${plan.percent_done ?? 0}%`, behind: `落後 ${plan.units_behind ?? 0} 個單元`, exam: examText };
}

/** The API only returns next_exam, so that is the only exam marker; empty when it is outside the chart. */
export function examMarkers(timeline, plan) {
  const exam = plan.next_exam;
  const percent = exam ? markerPercent(timeline, exam.start_date) : null;
  return percent === null ? [] : [{ label: exam.label, date: exam.start_date, percent }];
}

const formatScoreNum = (n) => String(Math.round(Number(n) * 100) / 100);

/** #6225: Compact latest subject exam score summary for the learning-plan header badge. */
export function latestExamScoreText(latest) {
  if (!latest || !latest.round_title) return '';
  const suffix = latest.needs_check ? '・待核對' : '';
  if (latest.is_absent) return `最近段考：${latest.round_title} 缺考${suffix}`;
  if (latest.score == null || Number.isNaN(Number(latest.score))) return '';
  let deltaText = '';
  if (typeof latest.delta === 'number' && !Number.isNaN(latest.delta)) {
    const rounded = Math.round(latest.delta * 100) / 100;
    deltaText = rounded === 0 ? '（與上次持平）' : `（較上次 ${rounded > 0 ? `+${rounded}` : rounded}）`;
  }
  return `最近段考：${latest.round_title} ${formatScoreNum(latest.score)} 分${deltaText}${suffix}`;
}

/** #6469: Compact exam-countdown session summary badges for the learning-plan header. */
export function scheduleSummaryBadges(summary, today = '') {
  if (!summary || summary.mode !== 'sessions' || !Array.isArray(summary.segments)) {
    return { reviewText: '', shortfallText: '' };
  }
  const reviewSeg = summary.segments.find((s) => s?.review_reserved && formatMd(s.review_date) && s.review_date >= today);
  const reviewLabel = reviewSeg?.exam_label ? `${reviewSeg.exam_label}考前複習` : '考前複習';
  const reviewText = reviewSeg ? `${reviewLabel} ${formatMd(reviewSeg.review_date)}` : '';

  const shortfall = Number(summary.total_shortfall_sessions);
  let shortfallText = '';
  if (Number.isInteger(shortfall) && shortfall > 0) {
    const overflow = summary.segments
      .flatMap((s) => (Array.isArray(s?.overflow_units) ? s.overflow_units : []))
      .filter((t) => typeof t === 'string' && t.trim());
    const preview = overflow.length > 2
      ? `（${overflow.slice(0, 2).join('、')}等 ${overflow.length} 單元）`
      : overflow.length > 0 ? `（${overflow.join('、')}）` : '';
    shortfallText = `缺 ${shortfall} 堂${preview}`;
  }
  return { reviewText, shortfallText };
}
