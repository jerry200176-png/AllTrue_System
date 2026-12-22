export function reviewPageMatches(json, page, length) {
  if (!Array.isArray(json?.data) || json.current_page !== page) return false;
  if (!Number.isSafeInteger(json.last_page) || json.last_page < page) return false;
  if (!Number.isSafeInteger(json.total) || json.total < length) return false;
  if ((json.total > length) !== (json.last_page > page)) return false;
  if (json.per_page != null && (!Number.isSafeInteger(json.per_page) || json.per_page < 1
    || length !== Math.min(page * json.per_page, json.total)
    || json.last_page !== Math.max(1, Math.ceil(json.total / json.per_page)))) return false;
  return json.data.length > 0 || !(json.last_page > page);
}

const numericId = value => typeof value === 'number' || (typeof value === 'string' && /^-?[1-9]\d*$/.test(value))
  ? Number(value) : 0;
const validId = value => Number.isSafeInteger(value) && value > 0;

// AttendanceController appends single-day leave rows after paginating sign-ins.
export function recordPageComplete(json, date) {
  if (!Array.isArray(json?.data) || json.last_page !== 1) return false;
  const signed = new Set();
  const leaves = new Set();
  const seen = new Set();
  for (const row of json.data) {
    const id = numericId(row?.id);
    if (!Number.isSafeInteger(id) || !id || seen.has(id)) return false;
    seen.add(id);
    const lesson = numericId(row?.ClassSessionID);
    if (id > 0) {
      signed.add(lesson);
      continue;
    }
    if (!date || row.Status !== 'leave' || !validId(lesson) || id !== -lesson
      || String(row.SignInDT).slice(0, 10) !== date) return false;
    leaves.add(lesson);
  }
  return ![...leaves].some(id => signed.has(id)) && reviewPageMatches(json, 1, json.data.length - leaves.size);
}

function makeupLesson(row) {
  return {
    class_session_id: numericId(row?.class_session_id ?? row?.id),
    student_id: numericId(row?.student_id),
    student_class_id: numericId(row?.student_class_id),
    teacher_id: numericId(row?.teacher_id),
    session_date: String(row?.session_date || ''),
    start_time: String(row?.start_time || '').slice(0, 5),
    end_time: String(row?.end_time || '').slice(0, 5),
    student_name: row?.student_name || '',
    subject_name: row?.subject_name || '',
    subject_review_required: row?.subject_review_required === true,
    teacher_name: row?.teacher_name || '',
    session_status: String(row?.session_status || row?.status || '').toLowerCase(),
  };
}

export const makeupPageSize = 50;

// A successful mark removes a pending lesson, so a partially loaded page must be refilled.
export function nextMakeupPage(previous) {
  return previous ? Math.floor(previous.rows.length / previous.stride) + 1 : 1;
}

export function readMakeupPage(json, previous, start, end) {
  if (!Array.isArray(json?.data)) return null;
  const page = nextMakeupPage(previous);
  const retained = previous?.rows ?? [];
  const stride = json.per_page ?? previous?.stride ?? (json.data.length || makeupPageSize);
  if (previous && (json.total !== previous.total || stride !== previous.stride)) return null;
  const offset = (page - 1) * stride;
  if (!reviewPageMatches({ ...json, per_page: stride }, page, offset + json.data.length)) return null;
  const rows = json.data.map(makeupLesson);
  if (rows.some(row => !/^\d{4}-\d{2}-\d{2}$/.test(row.session_date) || row.session_date < start || row.session_date > end
    || !['scheduled', 'completed', 'attended', 'absent'].includes(row.session_status)
    || ![row.class_session_id, row.student_id, row.student_class_id].every(validId))) return null;

  // Keep each original row while a save is pending. Never attach a selection to changed data.
  const tail = retained.slice(offset);
  if (tail.some((row, index) => Object.keys(row).some(key => row[key] !== rows[index]?.[key]))) return null;
  const additions = rows.slice(tail.length);
  const combined = [...retained, ...additions];
  if (new Set(combined.map(row => row.class_session_id)).size !== combined.length) return null;
  const hasMore = page < json.last_page;
  return { rows: combined, additions, stride, total: json.total, hasMore, refilled: tail.length > 0 };
}
