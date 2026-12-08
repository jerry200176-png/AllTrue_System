import { parentUpdates } from './parentUpdates.generated.js';

/** Explicit parent copy from docs/PARENT_UPDATES.yml — never staff CHANGELOG / STAFF_UPDATES. */
export const allParentUpdates = parentUpdates;

function toIsoDateLocal(d) {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

/**
 * Active parent projections for ParentPortal.
 * @param {{ now?: Date, limit?: number }} [opts]
 */
export function listActiveParentUpdates(opts = {}) {
  const now = opts.now instanceof Date ? opts.now : new Date();
  const today = toIsoDateLocal(now);
  const limit = Number.isFinite(opts.limit) ? opts.limit : 2;
  const active = (allParentUpdates || []).filter((u) => {
    if (!u?.summary || !u?.title || !u?.details) return false;
    if (u.publishedAt && String(u.publishedAt) > today) return false;
    if (u.expiresAt && String(u.expiresAt) < today) return false;
    return true;
  });
  return active.slice(0, Math.max(0, limit));
}

/**
 * One short line for parent mobile UI.
 * Uses projection summary only — never staff CHANGELOG summary/items.
 */
export function parentReleaseNoteTeaser(note, maxLen = 80) {
  if (!note) return '';
  const text = String(note.summary || '').trim();
  if (!text) return '';
  if (text.length <= maxLen) return text;
  return `${text.slice(0, maxLen - 1)}…`;
}
