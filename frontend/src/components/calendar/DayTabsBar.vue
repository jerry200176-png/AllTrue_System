<script setup>
import { Button } from '@/components/ui/button';

defineProps({
  tabs: { type: Array, default: () => [] },
  activeIdx: { type: Number, default: -1 },
});
defineEmits(['select']);
</script>

<template>
  <!-- Founder 2026-12-04: two quiet lines per day and no box around each; the only filled tab is the day on screen. -->
  <div class="day-tabs-bar tw:flex tw:flex-wrap tw:gap-0.5 tw:px-1 tw:py-1 tw:sm:gap-1 tw:sm:px-2" role="group" aria-label="選擇課表日期">
    <Button
      v-for="(tab, idx) in tabs"
      :key="idx"
      type="button"
      :variant="activeIdx === idx ? 'default' : 'ghost'"
      :aria-pressed="activeIdx === idx"
      :aria-current="tab.isToday ? 'date' : undefined"
      class="day-tab tw:h-auto tw:min-h-11 tw:min-w-11 tw:flex-1 tw:basis-11 tw:flex-col tw:justify-center tw:gap-0 tw:rounded-lg tw:px-0 tw:py-1 tw:sm:min-w-20 tw:sm:flex-none tw:sm:px-2"
      :class="{ active: activeIdx === idx, 'day-tab-today': tab.isToday }"
      @click="$emit('select', idx)"
    >
      <span class="day-tab-name tw:text-tpl-caption tw:font-semibold">
        <span v-if="tab.isToday" class="day-tab-today-pill" :class="activeIdx === idx ? '' : 'tw:text-primary'">今天</span>
        <template v-else>{{ tab.name }}</template>
      </span>
      <span class="tw:flex tw:items-baseline tw:gap-1 tw:text-tpl-caption tw:font-normal tw:tabular-nums" :class="activeIdx === idx ? '' : 'tw:text-muted-foreground'">
        <span class="day-tab-date">{{ tab.dateLabel }}</span>
        <span v-if="tab.count > 0" class="day-tab-badge tw:sr-only tw:sm:not-sr-only">{{ tab.count }} 堂</span>
      </span>
      <span v-if="tab.isToday" class="tw:sr-only">{{ tab.name }}</span>
    </Button>
  </div>
</template>
