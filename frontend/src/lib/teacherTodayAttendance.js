import { actingAsHeaders, readActingAs } from './staffActingContext';
import { ymdInTaipei } from './sessionDates.js';

let pending;

async function readToday(token, actingAs) {
  const base = import.meta.env.VITE_API_BASE || '/api';
  const response = await fetch(base + '/v1/me/today-attendance', {
    headers: { Authorization: 'Bearer ' + token, Accept: 'application/json', ...actingAsHeaders(actingAs) },
  });
  if (!response.ok) throw new Error('Teacher attendance unavailable');
  const data = await response.json();
  const projectedCount = data?.projected_count;
  if (data?.api_kind !== 'teacher_today_attendance' || data.date !== ymdInTaipei()
    || !Number.isSafeInteger(projectedCount) || projectedCount < 0 || !Array.isArray(data.data)) {
    throw new Error('Invalid teacher attendance response');
  }
  const ids = new Set();
  const rows = data.data.map(row => {
    if (!Number.isSafeInteger(row?.id) || row.id <= 0 || ids.has(row.id)
      || row.session_date !== data.date || row.status !== 'scheduled') {
      throw new Error('Invalid teacher attendance lesson');
    }
    ids.add(row.id);
    // The task sorter needs an unambiguous lesson key to order attendance before the assessment.
    return { ...row, class_session_id: row.id };
  });
  return { rows, projectedCount, total: rows.length + projectedCount };
}

// Share an overlapping home/sidebar request only. Never cache a completed student list.
export function fetchTeacherTodayAttendance(token, actingAs = readActingAs()) {
  if (!token) return Promise.reject(new Error('Missing teacher session'));
  const day = ymdInTaipei();
  if (pending?.token === token && pending.actingAs === actingAs && pending.day === day) return pending.request;

  const request = readToday(token, actingAs).finally(() => {
    if (pending?.request === request) pending = undefined;
  });
  pending = { token, actingAs, day, request };
  return request;
}
