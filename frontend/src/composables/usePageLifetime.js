import { hasInjectionContext, inject, onScopeDispose, provide } from 'vue';
import { getSessionUserId, readStoredSession } from '../lib/authSessionIdentity';

const pageScope = Symbol('page scope');

export function providePageScope(revision) {
  provide(pageScope, revision);
}

// An access-token refresh does not move a page. Never retain the token in this check.
export function storedPageOwner() {
  const stored = readStoredSession();
  return { id: getSessionUserId(stored), role: stored?.user?.role };
}

export function changedPageOwner(owner, next) {
  return Boolean(owner.id && (owner.id !== next.id || (owner.role && next.role && owner.role !== next.role)));
}

// Cached pages may finish a read while another page is open. Don't start more
// work for an old identity, even before Vue unmounts it or a storage event runs.
// Leave requests already sent, especially writes, to finish normally.
export function usePageLifetime() {
  const revision = hasInjectionContext() ? inject(pageScope, null) : null;
  const generation = revision?.value;
  const owner = storedPageOwner();
  let disposed = false;
  onScopeDispose(() => { disposed = true; }, true);

  function active() {
    if (disposed || generation !== revision?.value) return false;
    if (changedPageOwner(owner, storedPageOwner())) disposed = true;
    return !disposed;
  }

  return {
    get active() { return active(); },
    alert(message) { if (active()) window.alert(message); },
    confirm(message) { return active() && window.confirm(message); },
    guardFetch(fetcher = fetch) {
      return (...args) => {
        if (!active()) return Promise.reject(new DOMException('Page closed', 'AbortError'));
        return fetcher(...args);
      };
    },
  };
}
