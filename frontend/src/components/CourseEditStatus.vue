<script setup>
import { computed } from 'vue';
import { toneText } from '@/components/ui/page';
import { courseStoredBreakdown } from '../lib/coursePricing.js';

const props = defineProps({
  course: { type: Object, default: null },
  error: { type: String, default: '' },
  blockedReason: { type: String, default: '' },
});
const breakdown = computed(() => courseStoredBreakdown(props.course));
</script>

<template>
  <div v-if="breakdown || error || blockedReason" class="tw:flex tw:shrink-0 tw:flex-col tw:gap-1 tw:border-t tw:border-border tw:px-4 tw:py-2 tw:sm:px-6">
    <p v-if="breakdown" data-testid="course-edit-breakdown" class="tw:text-tpl-body tw:tabular-nums tw:text-foreground">{{ breakdown }}</p>
    <p v-if="error" role="alert" data-testid="course-edit-error" :class="toneText.danger">{{ error }}</p>
    <p v-else-if="blockedReason" role="status" data-testid="course-edit-blocked" class="tw:text-tpl-caption tw:text-tpl-secondary">{{ blockedReason }}</p>
  </div>
</template>
