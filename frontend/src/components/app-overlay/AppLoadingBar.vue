<script setup>
import { ref, watch, onBeforeUnmount } from 'vue';
import { ProgressIndicator, ProgressRoot } from 'reka-ui';
import { pending, SHOW_DELAY_MS } from '@/lib/loadingBar';

// in-app #664: the 3px bar sat on the orange window title and nobody saw it. A spinner chip needs no fake progress.
const visible = ref(false);
let showTimer = null;

watch(pending, (n) => {
  if (n > 0) {
    if (!visible.value && !showTimer) {
      showTimer = setTimeout(() => { showTimer = null; visible.value = true; }, SHOW_DELAY_MS);
    }
  } else {
    clearTimeout(showTimer);
    showTimer = null;
    visible.value = false;
  }
}, { immediate: true }); // work tracked before the chip mounted still shows it (Codex P2)

onBeforeUnmount(() => clearTimeout(showTimer));
</script>

<template>
  <ProgressRoot
    v-if="visible"
    :model-value="null"
    class="app-loading-bar"
    data-slot="app-loading-bar"
    aria-label="載入中"
    aria-busy="true"
  >
    <ProgressIndicator class="app-loading-indicator" data-slot="app-loading-indicator" />
    <span aria-hidden="true">載入中</span>
  </ProgressRoot>
</template>

<style scoped>
.app-loading-bar {
  position: fixed;
  top: calc(env(safe-area-inset-top, 0px) + 12px);
  left: 50%;
  transform: translateX(-50%);
  z-index: 10000;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 14px 8px 10px;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-pill);
  background: var(--ds-canvas);
  color: var(--ds-ink);
  font-size: var(--ds-font-size-sm);
  box-shadow: var(--ds-shadow-2);
  pointer-events: none;
}
.app-loading-indicator {
  width: 18px;
  height: 18px;
  border: 3px solid var(--ds-primary-wash);
  border-top-color: var(--ds-primary);
  border-radius: var(--ds-radius-pill);
  animation: app-loading-spin 0.7s linear infinite;
}
@keyframes app-loading-spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) {
  .app-loading-indicator { animation-duration: 2.4s; }
}
</style>
