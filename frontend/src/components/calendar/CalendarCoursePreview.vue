<script setup>
import { computed, ref, watch } from 'vue';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { courseCardTypeLabel } from '@/lib/calendarFormat.js';
import { getStudentCourseSubjectDisplayLabel } from '@/lib/studentCourseSubjectDisplay.js';

const props = defineProps({
  course: { type: Object, required: true },
  date: { type: String, required: true },
  previewDisabled: { type: Boolean, default: false },
});

const previewOpen = ref(false);
watch(() => props.previewDisabled, (disabled) => {
  if (disabled) previewOpen.value = false;
});

const timeRange = computed(() => [props.course.start_time, props.course.end_time]
  .filter(Boolean).map(time => String(time).slice(0, 5)).join('–'));
const courseDetails = computed(() => [
  getStudentCourseSubjectDisplayLabel(props.course),
  courseCardTypeLabel(props.course.class_type, false),
  props.course.teacher_name,
].filter(Boolean).join(' · '));
</script>

<template>
  <TooltipProvider :delay-duration="650" :skip-delay-duration="0" ignore-non-keyboard-focus>
    <Tooltip :open="previewOpen" :disabled="previewDisabled" @update:open="previewOpen = $event && !previewDisabled">
      <TooltipTrigger as-child>
        <slot />
      </TooltipTrigger>
      <TooltipContent
        v-if="!previewDisabled"
        side="top"
        :side-offset="10"
        :collision-padding="16"
        hide-when-detached
        class="tw:max-w-[min(22rem,calc(100vw_-_2rem))] tw:whitespace-normal tw:break-words tw:px-4 tw:py-3 tw:text-left tw:text-tpl-body tw:motion-reduce:animate-none"
        data-testid="calendar-course-preview"
      >
        <p class="tw:m-0 tw:text-tpl-list tw:font-semibold">{{ course.student_name || '學生' }}</p>
        <p class="tw:mt-1 tw:mb-0">{{ courseDetails }}</p>
        <p class="tw:mt-1 tw:mb-0 tw:tabular-nums">{{ date }} {{ timeRange }}</p>
      </TooltipContent>
    </Tooltip>
  </TooltipProvider>
</template>
