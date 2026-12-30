/** Trust decision card display helpers (in-app #200). Pure functions for testability. */

export function trustPeopleSlice(item, limit = 8) {
  const list = Array.isArray(item?.people) ? item.people : [];
  return list.slice(0, limit);
}

/** Routine to-dos: a lesson to book or a family to call. Nothing in the records is wrong. */
const ROUTINE_TODO_KEYS = new Set(['stranded_paid', 'dormant_hold']);

/**
 * What the card shows in place of a score (#6894): how many items wait, and a colour that is
 * red only when the coming week has no lessons at all. Routine to-dos alone stay in plain ink.
 */
export function trustCardSummary(center) {
  if (!Array.isArray(center?.decisions)) return null;
  const keys = center.decisions.map(item => item?.key);
  if (!keys.length) return { label: '沒有待處理', tone: 'ok' };
  const tone = keys.includes('calendar_empty_week') ? 'danger'
    : keys.every(key => ROUTINE_TODO_KEYS.has(key)) ? 'neutral' : 'warn';
  return { label: `${keys.length} 件待處理`, tone };
}

/** 「數學 · 剩 3 堂」 for a list row; a shared plan reads 「數學、英文共用 · 剩 3 堂」. No subject, no line. */
export function trustCourseLine(person) {
  const subject = String(person?.subject_name || '').trim();
  const left = Number(person?.remaining_sessions);
  return subject ? [person?.shared_plan ? `${subject}共用` : subject, left > 0 ? `剩 ${left} 堂` : ''].filter(Boolean).join(' · ') : '';
}

/**
 * One line per contract of one student on an item. Two separate contracts with the same subject and
 * balance are two lines; only a repeated contract id is dropped.
 */
export function trustCourseLines(item, studentId, limit = 20) {
  const seen = new Set();
  return trustPeopleSlice(item, limit)
    .filter(person => Number(person?.student_id) === Number(studentId))
    .filter((person) => {
      const id = Number(person?.student_class_id) || 0;
      if (id && seen.has(id)) return false;
      seen.add(id);
      return true;
    })
    .map(trustCourseLine)
    .filter(Boolean);
}

/** Unique student names for card headline. */
export function trustPeopleSummary(item) {
  const names = trustPeopleSlice(item)
    .map((p) => String(p?.student_name || '').trim())
    .filter(Boolean);
  return [...new Set(names)].slice(0, 5).join('、');
}

/** When one student dominates, put name in title so mobile directors see it without scrolling. */
export function trustDecisionTitle(item) {
  const summary = trustPeopleSummary(item);
  const people = trustPeopleSlice(item);
  if (!summary || !people.length) return item?.title || '';
  const studentIds = new Set(trustPeopleSlice(item, 20).map(person => Number(person?.student_id)).filter(Boolean));
  if (studentIds.size > 1) return item?.title || '';
  const uniqueNames = summary.split('、').filter(Boolean);
  if (uniqueNames.length !== 1) return item?.title || '';
  // Name the course only when every row is the same one; otherwise the rows name them.
  // Same 20 rows the list shows: a ninth row with another subject must not be titled as one course.
  const subjects = new Set(trustPeopleSlice(item, 20).map(person => String(person?.subject_name || '').trim()));
  const subject = subjects.size === 1 ? [...subjects][0] : '';
  const name = subject && ROUTINE_TODO_KEYS.has(item?.key) ? `${uniqueNames[0]}（${subject}）` : uniqueNames[0];
  const title = String(item?.title || '');
  if (title.includes(name)) return title;
  if (item?.key === 'calendar_duplicate') {
    const n = Number(item?.people_total || people.length) || people.length;
    // The preview is capped; only name the student when all n groups are theirs.
    const own = Number(people[0]?.student_slot_total);
    if (own && own !== n) return item?.title || '';
    return `${name}：${n} 組跨約重複堂`;
  }
  if (item?.key === 'dormant_hold') return `${name}：已付休眠要聯繫`;
  if (item?.key === 'ledger_divergent') return `${name}：剩餘堂數對不起來`;
  if (item?.key === 'stranded_paid') return `${name}：還有堂數，沒排未來的課`;
  return title;
}

/** Parse sessionStorage focus payload for duplicate-review deep-link. */
export function parseTrustFocus(raw, nowMs = Date.now(), maxAgeMs = 5 * 60 * 1000) {
  try {
    const focus = JSON.parse(raw);
    const ageMs = nowMs - Number(focus?.at || 0);
    if (ageMs < 0 || ageMs >= maxAgeMs) return null;
    if (focus?.decision_key && focus.decision_key !== 'calendar_duplicate') return null;
    const name = String(focus?.student_name || '').trim();
    const sid = Number(focus?.student_id) || 0;
    if (!name && sid <= 0) return null;
    return { studentName: name, studentId: sid, decisionKey: focus.decision_key || '' };
  } catch {
    return null;
  }
}

/** Filter duplicate-review groups by trust focus. */
export function filterGroupsByTrustFocus(groups, focus) {
  if (!focus) return groups;
  const name = String(focus.studentName || '').trim();
  const sid = Number(focus.studentId) || 0;
  if (!name && sid <= 0) return groups;
  return groups.filter((g) => sid > 0 ? Number(g.student_id) === sid : String(g.student_name || '').includes(name));
}

/**
 * One row per student with every distinct `why` the server sent (in-app 658: a duplicate chip
 * must say which date and time overlaps). Shows up to `maxLines`, then 「另 N 筆」, counted from the
 * server's per-student total (`student_slot_total`, taken before its payload cap) when present.
 */
export function trustStudentRows(item, limit = 20, maxLines = 3) {
  const rows = new Map();
  for (const person of trustPeopleSlice(item, limit)) {
    if (!person?.student_id || !String(person.student_name || '').trim()) continue;
    if (!rows.has(person.student_id)) rows.set(person.student_id, { person, whys: [] });
    const why = String(person.why || '').trim();
    const row = rows.get(person.student_id);
    if (why && !row.whys.includes(why)) row.whys.push(why);
  }
  return [...rows.values()].map(({ person, whys }) => {
    const shown = whys.slice(0, maxLines);
    const hidden = Math.max(whys.length, Number(person.student_slot_total) || 0) - shown.length;
    return { person, details: hidden > 0 ? [...shown, `另 ${hidden} 筆`] : shown };
  });
}
