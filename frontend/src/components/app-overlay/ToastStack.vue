<script setup>
import { CircleCheck, CircleX, History, Info, TriangleAlert, X } from '@lucide/vue';
import { ToastClose, ToastDescription, ToastProvider, ToastRoot, ToastTitle, ToastViewport } from 'reka-ui';
import { Button } from '@/components/ui/button';
import { toastState, useToast } from '@/composables/useToast';

defineProps({ aboveMobileNav: Boolean });

const { dismiss } = useToast();
const icons = {
  success: CircleCheck,
  error: CircleX,
  warning: TriangleAlert,
  info: Info,
  undo: History,
};

async function runUndo(toast) {
  if (toast._undoing) return;
  toast._undoing = true;
  try { await toast.onUndo(); } finally { dismiss(toast.id); }
}

function runAction(toast) {
  try { toast.action.onClick?.(); } finally { dismiss(toast.id); }
}
</script>

<template>
  <ToastProvider label="操作通知" disable-swipe>
    <ToastRoot
      v-for="toast in toastState.toasts"
      :key="toast.id"
      open
      type="background"
      :duration="0"
      data-slot="app-toast"
      :data-tone="toast.variant"
      class="tw:border-border tw:bg-popover tw:text-popover-foreground tw:shadow-tpl-card"
      @update:open="(open) => { if (!open) dismiss(toast.id); }"
    >
      <component :is="icons[toast.variant] || Info" class="app-toast-icon tw:size-5" aria-hidden="true" />
      <div class="app-toast-copy">
        <ToastTitle v-if="toast.title" class="tw:text-tpl-body tw:font-semibold">{{ toast.title }}</ToastTitle>
        <ToastDescription v-if="toast.description" class="tw:text-tpl-caption tw:text-tpl-secondary">{{ toast.description }}</ToastDescription>
      </div>
      <div v-if="toast.onUndo || toast.action" class="app-toast-action">
        <Button
          v-if="toast.onUndo"
          type="button"
          variant="outline"
          class="tw:h-auto tw:min-h-11 tw:whitespace-normal tw:text-tpl-caption tw:text-foreground"
          :disabled="toast._undoing"
          @click="runUndo(toast)"
        >
          {{ toast._undoing ? '處理中…' : '復原' }}
        </Button>
        <Button
          v-else
          type="button"
          variant="outline"
          class="tw:h-auto tw:min-h-11 tw:whitespace-normal tw:text-tpl-caption tw:text-foreground"
          @click="runAction(toast)"
        >
          {{ toast.action.label }}
        </Button>
      </div>
      <ToastClose as-child>
        <Button type="button" variant="ghost" size="icon" class="app-toast-close tw:size-11 tw:text-foreground" aria-label="關閉通知">
          <X aria-hidden="true" />
        </Button>
      </ToastClose>
    </ToastRoot>

    <Teleport to="body">
      <ToastViewport
        label="操作通知（{hotkey}）"
        class="app-toast-stack"
        :class="{ 'app-toast-stack--mobile-nav': aboveMobileNav }"
      />
    </Teleport>
  </ToastProvider>
</template>

<style>
.app-toast-stack {
  position: fixed;
  inset-block-end: calc(16px + env(safe-area-inset-bottom, 0px));
  inset-inline-end: max(16px, env(safe-area-inset-right, 0px));
  /* Keep notifications above the existing learning and billing overlays while they migrate. */
  z-index: 20000;
  display: grid;
  gap: 8px;
  width: min(380px, calc(100vw - 32px));
  max-block-size: 65dvh;
  overflow: auto;
  overscroll-behavior: contain;
  margin: 0;
  padding: 2px;
  list-style: none;
  pointer-events: none;
}

[data-slot="app-toast"] {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: start;
  gap: 4px 8px;
  padding: 8px 8px 8px 12px;
  border: 1px solid;
  border-radius: var(--ui-radius);
  pointer-events: auto;
}

[data-slot="app-toast"]:focus-visible {
  outline: 2px solid var(--ui-ring);
  outline-offset: -2px;
}

.app-toast-icon { margin-block-start: 4px; color: var(--ds-ink-secondary); }
[data-tone="success"] .app-toast-icon { color: var(--ds-success); }
[data-tone="error"] .app-toast-icon { color: var(--ds-danger); }
[data-tone="warning"] .app-toast-icon { color: var(--ds-warning); }
.app-toast-copy { min-width: 0; padding-block: 2px; overflow-wrap: anywhere; white-space: pre-line; }
.app-toast-action { grid-row: 2; grid-column: 2 / -1; justify-self: end; max-width: 100%; }
.app-toast-close { grid-row: 1; grid-column: 3; }

@media (max-width: 640px) {
  .app-toast-stack {
    inset-inline-start: max(16px, env(safe-area-inset-left, 0px));
    width: auto;
  }

  .app-toast-stack--mobile-nav {
    inset-block-end: calc(64px + env(safe-area-inset-bottom, 0px));
  }
}
</style>
