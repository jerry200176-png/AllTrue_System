<script setup>
import { computed } from 'vue';
import { Button } from '../ui/button';
import { StatusBadge, control } from '../ui/page';

const props = defineProps({
  lesson: { type: Object, required: true },
  actionLabel: { type: String, required: true },
  compact: Boolean,
  openError: Boolean,
});
const emit = defineEmits(['open']);

const tones = {
  missing: 'warning',
  pending: 'warning',
  changes_requested: 'warning',
  approved: 'success',
  absent: 'danger',
  leave_requested: 'warning',
};
const canOpen = computed(() => !!props.lesson.recordId || !props.lesson.fillLocked);
</script>

<template>
  <li class="tw:grid tw:min-w-0 tw:gap-2 tw:border-t tw:border-border tw:px-4 tw:py-3" :class="{ 'tw:sm:grid-cols-[auto_minmax(0,1fr)_auto] tw:sm:items-center': !compact }">
    <p class="tw:text-tpl-caption tw:text-tpl-secondary tw:tabular-nums">{{ lesson.timeRange }}</p>
    <div class="tw:grid tw:min-w-0 tw:justify-items-start tw:gap-1">
      <p class="tw:[overflow-wrap:anywhere] tw:text-tpl-body tw:font-semibold">{{ lesson.studentName }}</p>
      <p class="tw:[overflow-wrap:anywhere] tw:text-tpl-caption tw:text-tpl-secondary">{{ lesson.subjectName }}</p>
      <StatusBadge :tone="tones[lesson.formStatus] || 'neutral'">{{ lesson.formStatusLabel }}</StatusBadge>
      <p v-if="!canOpen && lesson.fillLockReason" class="tw:text-tpl-caption tw:text-tpl-secondary">{{ lesson.fillLockReason }}</p>
    </div>
    <Button
      v-if="canOpen"
      type="button"
      :variant="lesson.recordId ? 'outline' : 'default'"
      :class="control.row"
      class="tw:justify-self-start tw:whitespace-normal"
      :aria-label="`${actionLabel}，${lesson.studentName}，${lesson.timeRange}`"
      @click="emit('open', $event)"
    >{{ actionLabel }}</Button>
    <p v-if="openError" role="alert" class="tw:col-span-full tw:text-tpl-caption tw:text-destructive">無法開啟這堂評量，請再試一次。</p>
  </li>
</template>
