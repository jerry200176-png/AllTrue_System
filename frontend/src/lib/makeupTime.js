const clock = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
const validTime = (value) => typeof value === 'string' && clock.test(value);

// Suggestions do not have IDs. Parent offers do. Both use Taipei dates and same-day HH:MM.
export function isMakeupTime(row) {
  if (typeof row?.date !== 'string' || !/^\d{4}-\d\d-\d\d$/.test(row.date)) return false;
  const date = new Date(row.date);
  return Number.isFinite(date.valueOf()) && date.toISOString().startsWith(row.date)
    && validTime(row.start_time) && validTime(row.end_time) && row.start_time < row.end_time;
}
