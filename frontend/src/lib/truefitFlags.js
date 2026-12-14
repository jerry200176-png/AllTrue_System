import { ref } from 'vue';

/**
 * TrueFit feature gate — compile-time kill switch + authoritative backend campus/role confirmation.
 * Backend TRUEFIT_V1 + TRUEFIT_CAMPUS_IDS is the single source of truth; starts false (fail-closed).
 * Uses a monotonic sequence counter + AbortController so stale in-flight probes can never overwrite
 * a newer logout, user switch, or staff mode switch.
 */

const COMPILE_ENABLED = import.meta.env.VITE_TRUEFIT_V1 !== 'false';

const backendEnabled = ref(false);
let loadSeq = 0;
let activeController = null;

function abortActiveProbe() {
  if (activeController) {
    try {
      activeController.abort();
    } catch {
      // ignore abort errors
    }
    activeController = null;
  }
}

export function isTrueFitCompileEnabled() {
  return COMPILE_ENABLED;
}

export function isTrueFitFeatureEnabled() {
  return COMPILE_ENABLED && backendEnabled.value === true;
}

export async function loadTrueFitBackendFlag(token) {
  const seq = ++loadSeq;
  abortActiveProbe();

  if (!COMPILE_ENABLED || !token) {
    backendEnabled.value = false;
    return false;
  }

  const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  activeController = controller;

  try {
    const res = await fetch('/api/v1/truefit/today-sessions', {
      headers: {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
      },
      ...(controller ? { signal: controller.signal } : {}),
    });
    if (seq !== loadSeq) return backendEnabled.value;
    backendEnabled.value = res.ok;
    return backendEnabled.value;
  } catch {
    if (seq !== loadSeq) return backendEnabled.value;
    backendEnabled.value = false;
    return false;
  } finally {
    if (activeController === controller) {
      activeController = null;
    }
  }
}

export function resetTrueFitBackendFlag() {
  ++loadSeq;
  abortActiveProbe();
  backendEnabled.value = false;
}

export function resetTrueFitBackendFlagForTests() {
  resetTrueFitBackendFlag();
}
