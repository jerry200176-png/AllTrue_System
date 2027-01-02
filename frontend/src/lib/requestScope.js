import { shallowRef, watch } from 'vue';
import { getSessionUserId, readStoredSession } from './authSessionIdentity.js';

// Keep the tab's campus revision in memory. app_branch is a shared preference,
// not the campus open in this tab. A → B → A must still invalidate A's requests.
const revision = shallowRef(0);
export function invalidateRequestScope() {
  revision.value += 1;
}

export function watchRequestScope(callback) {
  return watch(revision, callback, { flush: 'sync' });
}

export function pageOwner(session) {
  return { id: getSessionUserId(session), role: session?.user?.role };
}

export function storedPageOwner() {
  return pageOwner(readStoredSession());
}

export function changedPageOwner(owner, next) {
  return owner.id !== next.id || (owner.id != null && owner.role !== next.role);
}

// The browser may have updated localStorage without delivering the storage event yet.
// Keep no copy of the credential or profile for diagnostics or warnings.
export function captureRequestScope() {
  const start = revision.value;
  const owner = storedPageOwner();
  return () => start === revision.value && !changedPageOwner(owner, storedPageOwner());
}
