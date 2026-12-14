import { ref } from 'vue';

/**
 * TrueFit feature gate — compile-time kill switch + authoritative backend campus/role confirmation.
 * Backend TRUEFIT_V1 + TRUEFIT_CAMPUS_IDS is the single source of truth; starts false (fail-closed).
 */

const COMPILE_ENABLED = import.meta.env.VITE_TRUEFIT_V1 !== 'false';

const backendEnabled = ref(false);

export function isTrueFitCompileEnabled() {
  return COMPILE_ENABLED;
}

export function isTrueFitFeatureEnabled() {
  return COMPILE_ENABLED && backendEnabled.value === true;
}

export async function loadTrueFitBackendFlag(token) {
  if (!COMPILE_ENABLED || !token) {
    backendEnabled.value = false;
    return false;
  }
  try {
    const res = await fetch('/api/v1/truefit/today-sessions', {
      headers: {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
      },
    });
    backendEnabled.value = res.ok;
    return backendEnabled.value;
  } catch {
    backendEnabled.value = false;
    return false;
  }
}

export function resetTrueFitBackendFlag() {
  backendEnabled.value = false;
}

export function resetTrueFitBackendFlagForTests() {
  backendEnabled.value = false;
}
