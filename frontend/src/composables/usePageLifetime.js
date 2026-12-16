import { onScopeDispose } from 'vue';
import { captureRequestScope } from '../lib/requestScope';

// KeepAlive deactivation alone preserves a draft. A changed account, role,
// campus (including A → B → A) or unmount permanently retires this visit.
// Never cancel or retry a write already dispatched.
export function usePageLifetime() {
  const current = captureRequestScope();
  let disposed = false;
  onScopeDispose(() => { disposed = true; }, true);
  function active() {
    if (!disposed && !current()) disposed = true;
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
