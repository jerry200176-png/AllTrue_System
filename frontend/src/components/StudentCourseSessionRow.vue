<script setup>
import { computed } from 'vue';
import { ChevronRight } from 'lucide-vue-next';
import { formatStudentCourseSessionDate, studentCourseSessionStatusLabel } from '../lib/studentCourseSessionDisplay.js';
import { isInternalCancelPlaceholder } from '../lib/sessionOccurrenceFilter.js';
import { normalizeNavigationId } from '../lib/workflowNavigationContext.js';

const props = defineProps({
  session: { type: Object, required: true },
  courseLabel: { type: String, default: '' },
  canOpen: { type: Boolean, default: false },
});
const emit = defineEmits(['open']);
const date = computed(() => formatStudentCourseSessionDate(props.session));
const status = computed(() => studentCourseSessionStatusLabel(props.session));
const sessionId = computed(() => !props.canOpen
  || props.session.isProjected
  || props.session.kind === 'projected'
  || isInternalCancelPlaceholder(props.session)
  ? null
  : normalizeNavigationId(props.session.id));
</script>

<template>
  <li>
    <component
      :is="sessionId ? 'button' : 'div'"
      :type="sessionId ? 'button' : undefined"
      :aria-label="sessionId ? `堂次操作：${[date, courseLabel, status].filter(Boolean).join('，')}` : undefined"
      class="tw:flex tw:w-full tw:items-center tw:gap-2 tw:rounded-md tw:border-0 tw:bg-muted tw:px-2.5 tw:py-1.5 tw:text-left"
      :class="sessionId ? 'tw:min-h-11 tw:hover:bg-accent tw:focus-visible:outline-offset-2' : 'tw:min-h-9'"
      @click="sessionId && emit('open', sessionId)"
    >
      <span class="student-course-dates__date tw:min-w-0 tw:flex-1 tw:text-tpl-caption tw:text-foreground tw:tabular-nums">{{ date }}</span>
      <span v-if="status" class="student-course-dates__status tw:shrink-0 tw:text-tpl-caption tw:text-tpl-secondary">{{ status }}</span>
      <ChevronRight v-if="sessionId" class="tw:size-4 tw:shrink-0 tw:text-tpl-secondary" aria-hidden="true" />
    </component>
  </li>
</template>
