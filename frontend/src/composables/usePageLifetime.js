import { onScopeDispose } from 'vue';

// Cached pages may finish a read while another tab is open. A destroyed page must
// not start another request (including a fallback or the next page of a list).
// Leave requests already sent, especially writes, to finish normally.
export function usePageLifetime() {
  let disposed = false;
  onScopeDispose(() => { disposed = true; }, true);

  return {
    get active() { return !disposed; },
    guardFetch(fetcher = fetch) {
      return (...args) => {
        if (disposed) throw new DOMException('Page closed', 'AbortError');
        return fetcher(...args);
      };
    },
  };
}
