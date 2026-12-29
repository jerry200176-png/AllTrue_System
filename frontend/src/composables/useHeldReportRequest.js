import { onScopeDispose, watch } from 'vue';

const OPEN_REPORT = 'alltrue-open-bug-report';

// #6801: the report launcher loads on demand. A request made before it listens would
// disappear after the asking dialog has closed, so keep the latest one and send it once.
// `screen()` identifies the account, campus and page: a request never follows the user elsewhere.
export function useHeldReportRequest(screen) {
  let held = null;
  let listening = false;
  const hold = (event) => {
    if (listening || screen() == null) return;
    held = { target: event.target, detail: event.detail };
  };
  window.addEventListener(OPEN_REPORT, hold);
  // Also discard on a round trip (A → B → A) before the download resolves.
  watch(screen, () => { held = null; }, { flush: 'sync' });
  onScopeDispose(() => {
    held = null;
    window.removeEventListener(OPEN_REPORT, hold);
  });
  return {
    launcherReady() {
      listening = true;
      const request = held;
      held = null;
      if (!request) return;
      const target = request.target?.isConnected ? request.target : window;
      target.dispatchEvent(new CustomEvent(OPEN_REPORT, { detail: request.detail, bubbles: true }));
    },
    launcherGone() { listening = false; held = null; },
  };
}
