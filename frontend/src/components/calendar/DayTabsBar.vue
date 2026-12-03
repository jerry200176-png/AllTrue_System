<script setup>
import { Button } from '@/components/ui/button';

defineProps({
  tabs: { type: Array, default: () => [] },
  activeIdx: { type: Number, default: -1 },
});
defineEmits(['select']);
</script>

<template>
  <div class="day-tabs-bar tw:flex tw:gap-1 tw:overflow-x-auto tw:p-1" role="group" aria-label="選擇課表日期">
    <Button
      v-for="(tab, idx) in tabs"
      :key="idx"
      type="button"
      :variant="activeIdx === idx ? 'default' : 'outline'"
      :aria-pressed="activeIdx === idx"
      :aria-current="tab.isToday ? 'date' : undefined"
      class="day-tab tw:h-auto tw:min-h-12 tw:min-w-11 tw:flex-col tw:justify-start tw:gap-0 tw:rounded-md tw:px-1 tw:py-1 tw:sm:min-w-20"
      :class="{ active: activeIdx === idx, 'day-tab-today': tab.isToday }"
      @click="$emit('select', idx)"
    >
      <span class="day-tab-name tw:text-tpl-caption tw:font-semibold">
        <span v-if="tab.isToday" class="day-tab-today-pill">今天</span>
        <template v-else>{{ tab.name }}</template>
      </span>
      <span class="day-tab-date tw:text-tpl-caption tw:tabular-nums">{{ tab.dateLabel }}</span>
      <span v-if="tab.count > 0" class="day-tab-badge tw:text-tpl-caption tw:tabular-nums">{{ tab.count }} 堂</span>
      <span v-if="tab.isToday" class="tw:sr-only">{{ tab.name }}</span>
    </Button>
  </div>
</template>
