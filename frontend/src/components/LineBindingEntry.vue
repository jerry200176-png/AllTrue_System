<template>
  <div data-testid="line-binding-entry" class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:font-normal">
    <StatusBadge :tone="bound === true ? 'success' : 'neutral'" data-testid="line-binding-state">
      {{ bound === true ? 'LINE 已綁定' : bound === false ? 'LINE 未綁定' : 'LINE 待確認' }}
    </StatusBadge>
    <button
      v-if="bound === false && canIssue"
      type="button"
      :class="rowAction.secondary"
      :aria-label="`為${name}產生 LINE 綁定 QR`"
      data-testid="line-binding-issue"
      :disabled="disabled"
      @keydown.stop
      @click.stop="$emit('issue')"
    >產生綁定 QR</button>
  </div>
</template>

<script setup>
import { StatusBadge, rowAction } from '@/components/ui/page';
defineProps({
  bound: { type: Boolean, default: null },
  canIssue: Boolean,
  name: { type: String, required: true },
  disabled: Boolean,
});
defineEmits(['issue']);
</script>
