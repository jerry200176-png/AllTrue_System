import { usePageLifetime } from './usePageLifetime';
import { onBeforeUnmount, onDeactivated, ref, watch } from 'vue';

// Promise-based replacement for window.confirm(): `await askConfirm({...})` resolves true/false.
// One <ConfirmDialogHost /> per page renders `confirmState`. A new ask cancels one still open.
export const confirmState = ref(null);

export function askConfirm(options) {
  const o = typeof options === 'string' ? { message: options } : (options || {});
  return new Promise((resolve) => {
    confirmState.value?.resolve(false);
    confirmState.value = {
      title: o.title || '確定要繼續嗎？',
      message: o.message || '',
      confirmLabel: o.confirmLabel || '確定',
      cancelLabel: o.cancelLabel || '取消',
      danger: !!o.danger,
      resolve,
    };
  });
}

export function settleConfirm(answer) {
  const s = confirmState.value;
  confirmState.value = null;
  s?.resolve(!!answer);
}

// Capture before the first await. A late response cannot open a prompt in a different page scope.
export function useScopedConfirm(scope) {
  const page = usePageLifetime();
  let version = 0;
  let owner = null;
  const cancel = () => {
    version += 1;
    if (owner && confirmState.value === owner) settleConfirm(false);
    owner = null;
  };
  watch(scope, cancel, { flush: 'sync' });
  onDeactivated(cancel);
  onBeforeUnmount(cancel);
  return () => {
    const current = version;
    const owns = () => page.active && current === version;
    async function ask(options) {
      if (!owns()) return false;
      const answer = askConfirm(options);
      const dialog = confirmState.value;
      owner = dialog;
      try { return (await answer) && owns(); }
      finally { if (owner === dialog) owner = null; }
    }
    return { ask, owns };
  };
}
