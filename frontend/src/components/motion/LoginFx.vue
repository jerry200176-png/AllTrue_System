<script setup>
/*
 * Login background: the CSS aurora is always the base (and the fallback); on capable devices the silk shader
 * (Vue Bits Silk, raw WebGL, ./fx/SilkBackground.vue) loads lazily on top.
 * Falls back to the aurora when: prefers-reduced-motion, navigator.deviceMemory < 4, Save-Data, no WebGL, the
 * context is lost, or the effect chunk fails. The effect starts on idle so typing and the 登入 button are never delayed.
 */
import { defineAsyncComponent, defineComponent, onBeforeUnmount, onMounted, ref } from 'vue';
import { markOptionalAssetFailure } from '../../lib/pageAssetRecovery';
import AuroraBackground from './AuroraBackground.vue';
import { fxAllowed } from './fx/fxGate';

const props = defineProps({
  loadSilk: {
    type: Function,
    default: () => import('./fx/SilkBackground.vue'),
  },
});

const EmptyFallback = defineComponent({ name: 'LoginFxEmptyFallback', render: () => null });
const active = ref(false);
let idleHandle = null;
let timeoutHandle = null;

// #5848: SilkBackground is purely decorative; if its CSS/JS chunk fails to preload (e.g. stale tab
// after deploy or transient network drop), silently fall back to AuroraBackground instead of throwing.
const Silk = defineAsyncComponent({
  loader: async () => {
    try {
      return await props.loadSilk();
    } catch (error) {
      markOptionalAssetFailure(error);
      active.value = false;
      return EmptyFallback;
    }
  },
});

onMounted(() => {
  if (!fxAllowed({ needsWebGL: true })) return;
  const start = () => {
    idleHandle = null;
    timeoutHandle = null;
    active.value = true;
  };
  if (window.requestIdleCallback) {
    idleHandle = window.requestIdleCallback(start, { timeout: 600 });
  } else {
    timeoutHandle = setTimeout(start, 300);
  }
});

onBeforeUnmount(() => {
  if (idleHandle !== null && window.cancelIdleCallback) {
    window.cancelIdleCallback(idleHandle);
    idleHandle = null;
  }
  if (timeoutHandle !== null) {
    clearTimeout(timeoutHandle);
    timeoutHandle = null;
  }
});
</script>

<template>
  <AuroraBackground />
  <Silk v-if="active" @fail="active = false" />
</template>
