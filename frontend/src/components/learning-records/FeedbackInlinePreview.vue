<template>
  <div v-if="open" class="lr-feedback-inline-preview" @click.stop>
    <div class="lr-feedback-inline-preview__content">{{ previewContent }}</div>
    <div class="lr-feedback-inline-preview__time">{{ formattedTime }}</div>
    <Button
      type="button"
      variant="outline"
      :class="[control.row, 'lr-feedback-inline-preview__reply-btn']"
      @click="$emit('reply', record, $event.currentTarget)"
    >回覆家長</Button>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { formatParentFeedbackTime } from '../../lib/parentFeedbackFormat';
import { Button } from '../ui/button';
import { control } from '../ui/page';

const props = defineProps({
  record: { type: Object, required: true },
  open: { type: Boolean, default: false },
});
defineEmits(['reply']);

const previewContent = computed(() => {
  const content = props.record?.parent_feedback?.content || '';
  return content.length > 100 ? `${content.slice(0, 100)}…` : content;
});

const formattedTime = computed(() => formatParentFeedbackTime(props.record?.parent_feedback?.updated_at));
</script>

<style scoped>
.lr-feedback-inline-preview {
  margin-top: 8px;
  padding: 8px 12px;
  background: var(--ds-warning-wash);
  border-radius: var(--ds-radius-md);
}
.lr-feedback-inline-preview__content {
  color: var(--ds-ink);
  font-size: var(--tpl-text-body);
  line-height: 1.5;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.lr-feedback-inline-preview__time {
  margin-top: 4px;
  color: var(--ds-ink-secondary);
  font-size: var(--tpl-text-caption);
}
.lr-feedback-inline-preview__reply-btn { margin-top: 8px; }
</style>
