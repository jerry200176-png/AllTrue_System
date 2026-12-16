// Past lessons that clash with another campus are saved anyway (#5588); the server sends the reminder in the
// X-Schedule-Warnings header (URL-encoded, one message per line) and every successful write shows it here.
import { captureRequestScope } from './requestScope.js';
import { useToast } from '../composables/useToast';

export const SCHEDULE_WARNINGS_HEADER = 'X-Schedule-Warnings';

export function scheduleWarningsFrom(res) {
  try {
    const raw = res?.ok ? res.headers?.get?.(SCHEDULE_WARNINGS_HEADER) : null;
    return raw ? decodeURIComponent(raw).split('\n').filter(Boolean) : [];
  } catch {
    return [];
  }
}

let installed = false;

export function installScheduleWarnings(target = typeof window === 'undefined' ? null : window, show = (m) => useToast().warning(m, { duration: 12000 })) {
  if (installed || typeof target?.fetch !== 'function') return;
  installed = true;
  const orig = target.fetch.bind(target);
  target.fetch = async (input, init) => {
    const current = captureRequestScope();
    const res = await orig(input, init);
    const warnings = scheduleWarningsFrom(res);
    if (warnings.length && current()) warnings.forEach(show);
    return res;
  };
}
