import { staffUpdates } from './staffUpdates.generated.js';
import { listActiveParentUpdates } from './parentReleaseNotes.js';
import { releaseSeenToken, staffNotesForRole } from './staffReleasePolicy.js';

export { allParentUpdates, listActiveParentUpdates, parentReleaseNoteTeaser } from './parentReleaseNotes.js';
export { releaseSeenToken, isReleaseTokenSeen, addSeenReleaseToken } from './staffReleasePolicy.js';

/**
 * Staff in-app「版本更新」— explicit approved copy from docs/STAFF_UPDATES.yml only.
 * Engineering CHANGELOG drafts live in changelogDraft.generated.js and are never auto-published.
 */
export const releaseNotes = staffUpdates;
export const allStaffUpdates = staffUpdates;

/** Published notes for the audience, newest first. */
export function notesForRole(role) {
  return role === 'parent' ? listActiveParentUpdates() : staffNotesForRole(staffUpdates, role);
}

export function latestReleaseVersionForRole(role) {
  return releaseSeenToken(notesForRole(role));
}
