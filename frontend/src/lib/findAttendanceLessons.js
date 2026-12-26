// #6671 — Search the same fields people can see. Never read the free-text notes or send the search anywhere.
const normalize = value => String(value ?? '').normalize('NFKC').trim().toLowerCase();
const clock = value => normalize(value).slice(0, 5).replace(/^0(?=\d:)/, '');
const range = /^(\d{1,2}(?::\d{2})?)[~–—至-](\d{1,2}(?::\d{2})?)$/;
const toTime = value => clock(value.includes(':') ? value : value + ':00');

export function findAttendanceLessons(rows, text) {
  const input = normalize(text).replace(/\s*([~–—至-])\s*/g, '$1');
  if (!input) return rows;
  const terms = input.split(/\s+/).map(term => {
    const times = range.exec(term);
    if (times) {
      const start = toTime(times[1]);
      const end = toTime(times[2]);
      return row => clock(row.start_time) === start && clock(row.end_time) === end;
    }
    if (/^\d{1,2}(:\d{2})?$/.test(term)) {
      const at = toTime(term);
      return row => clock(row.start_time) === at;
    }
    return row => [row.student_name, row.teacher_name, row.subject_name].some(value => normalize(value).includes(term));
  });
  return rows.filter(row => terms.every(match => match(row)));
}
