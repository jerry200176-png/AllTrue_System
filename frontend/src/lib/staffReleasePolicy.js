/**
 * Elevated campus roles should see whatever we ship to directors/teachers — they do not maintain
 * a separate curated list in `audience` today (super_admin would otherwise see zero notes).
 * A `super_admin` audience marks a super-admin-only screen: elevated roles see it, directors/teachers do not.
 */
function roleMatchesNoteAudience(note, role) {
  if (role === 'parent') {
    return false;
  }
  const audiences = note.audiences || note.audience || [];
  if (!audiences?.length) {
    return true;
  }
  if (audiences.includes(role)) {
    return true;
  }
  const elevatedCampusStaff = ['super_admin', 'admin'];
  if (elevatedCampusStaff.includes(role)) {
    return audiences.some((a) => a === 'director' || a === 'teacher' || a === 'super_admin');
  }
  return false;
}

const IMPORTANCE_RANK = { action_required: 3, major: 2, digest: 1 };

export function compareStaffNotes(a, b) {
  const date = String(b.publishedAt || b.date || '').localeCompare(String(a.publishedAt || a.date || ''));
  if (date) return date;
  const importance = (IMPORTANCE_RANK[b.importance] || 0) - (IMPORTANCE_RANK[a.importance] || 0);
  return importance || String(b.id || '').localeCompare(String(a.id || ''));
}

export function staffNotesForRole(updates, role) {
  return updates.filter((note) => roleMatchesNoteAudience(note, role)).sort(compareStaffNotes);
}

/**
 * Seen state is one token per staff mode ({"director": "...", "teacher": "..."}),
 * so a director/teacher switching modes never re-opens a feed already dismissed.
 * A legacy plain-string value still counts as seen for any mode.
 */
function parseSeenTokens(stored) {
  if (!stored) return {};
  try {
    const parsed = JSON.parse(stored);
    if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) return parsed;
  } catch { /* legacy plain token */ }
  return { _legacy: String(stored) };
}

export function isReleaseTokenSeen(stored, role, token) {
  const seen = parseSeenTokens(stored);
  return seen[role] === token || seen._legacy === token;
}

export function addSeenReleaseToken(stored, role, token) {
  return JSON.stringify({ ...parseSeenTokens(stored), [role]: token });
}

/**
 * "Seen" token for the release nudge: newest version plus every note id that
 * shares it, so a second card published on the same day re-opens the nudge.
 */
export function releaseSeenToken(notes) {
  if (!notes || notes.length === 0) return '';
  const latest = notes[0].version;
  const ids = notes.filter((n) => n.version === latest).map((n) => n.id || '').sort().join(',');
  return ids ? `${latest}#${ids}` : latest;
}
