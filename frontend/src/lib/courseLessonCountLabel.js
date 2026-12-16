// The list already carries one session_review entry per calendar month. Only the held
// lesson evidence is relevant here. The billed amount, entitlement and projected dates are not.
export function monthlyReviewCount(review) {
  if (!Array.isArray(review)) return null;
  const months = new Set();
  const seen = new Set();
  for (const entry of review) {
    const month = entry?.calendar_month;
    if (typeof month !== 'string' || !/^\d{4}-(0[1-9]|1[0-2])$/.test(month) || months.has(month)) return null;
    months.add(month);
    if (!Array.isArray(entry.sessions) || entry.completed_sessions !== entry.sessions.length) return null;
    const days = new Date(Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5)), 0)).getUTCDate();
    for (const lesson of entry.sessions) {
      const id = lesson?.session_id;
      const day = lesson?.date;
      if (!Number.isSafeInteger(id) || id < 1 || seen.has(id)) return null;
      if (typeof day !== 'string' || !day.startsWith(month + '-') || !/^\d{2}$/.test(day.slice(8))
          || Number(day.slice(8)) < 1 || Number(day.slice(8)) > days) return null;
      seen.add(id);
    }
  }
  return seen.size;
}

/**
 * 堂數 column text, per billing mode (課程查找 C-PR5): count mode shows what is left (剩 N 堂),
 * monthly shows what has been taught (已上 N 堂), so a monthly row never sits under a 「剩餘」 header.
 */
export function courseLessonCountLabel({ isSession, remaining, completed }) {
  if (isSession) return remaining == null ? '—' : `剩 ${remaining} 堂`;
  return Number.isSafeInteger(completed) && completed >= 0 ? `已上 ${completed} 堂` : '出席待確認';
}
