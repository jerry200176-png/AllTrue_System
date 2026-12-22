import { onBeforeUnmount, onMounted, ref } from 'vue';

const key = 'parent_portal_token';
const expiredEvent = 'parent-login-expired';

// The server refused this login (401). The view that owns it signs out; a report about any other login is ignored.
export const reportExpiredParentLogin = (value) => window.dispatchEvent(new CustomEvent(expiredEvent, { detail: value }));

// A mounted view owns one login at a time. A tab never adopts another tab's
// login implicitly. Even returning to the same stored value starts a new view.
export function useParentSession(clearView, onExpired) {
  const read = () => localStorage.getItem(key) || '';
  const token = ref(read());
  const changedElsewhere = ref(false);
  let revision = 0;
  let mounted = true;

  function replace(value) {
    revision++;
    token.value = value;
    clearView();
  }

  function detach() {
    changedElsewhere.value = true;
    replace('');
  }

  function current() {
    if (!mounted || changedElsewhere.value) return false;
    if (read() === token.value) return true;
    detach();
    return false;
  }

  function capture() {
    const owner = revision;
    return () => owner === revision && current();
  }

  function enter(value) {
    if (!current()) return false;
    if (typeof value !== 'string' || !value.trim()) throw new Error('請再試一次');
    localStorage.setItem(key, value);
    replace(value);
    return true;
  }

  function leave() {
    if (!current()) return;
    localStorage.removeItem(key);
    replace('');
  }

  function checkStorage(event) {
    if (event.key !== key && event.key !== null) return;
    if (event.storageArea && event.storageArea !== localStorage) return;
    if (!current()) return;
    // The value may already have changed back while this event was queued.
    if (event.key === null ? !!token.value : event.oldValue === token.value && event.newValue !== token.value) detach();
  }

  function checkExpired(event) {
    if (!event.detail || event.detail !== token.value) return;
    leave();
    onExpired?.();
  }

  onMounted(() => {
    window.addEventListener('storage', checkStorage);
    window.addEventListener(expiredEvent, checkExpired);
    window.addEventListener('pageshow', current);
    document.addEventListener('visibilitychange', current);
    current();
  });
  onBeforeUnmount(() => {
    mounted = false;
    window.removeEventListener('storage', checkStorage);
    window.removeEventListener(expiredEvent, checkExpired);
    window.removeEventListener('pageshow', current);
    document.removeEventListener('visibilitychange', current);
  });

  return { token, changedElsewhere, capture, enter, leave, current };
}
