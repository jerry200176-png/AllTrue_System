<template>
  <div class="teacher-col-header" :class="{ 'tch-compact': compact }" :style="{ borderTopColor: color }">
    <DropdownMenu v-if="editable">
      <DropdownMenuTrigger as-child>
        <button type="button" class="teacher-col-avatar teacher-col-avatar-btn" :style="{ background: color, color: textColor }" :aria-label="`更改 ${name} 的顏色`" title="更改顏色">{{ initial }}</button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" class="tw:w-auto tw:p-2">
        <div class="teacher-color-grid" role="group" :aria-label="`${name} 的顏色`">
          <button v-for="c in TEACHER_COLOR_CHOICES" :key="c" type="button" class="teacher-color-swatch" :class="{ current: c === color }"
            :style="{ background: c }" :aria-label="c" :aria-pressed="c === color" @click="$emit('pick', c)"></button>
        </div>
        <DropdownMenuItem class="tw:mt-1 tw:justify-center" @select="$emit('pick', null)">恢復自動顏色</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
    <div v-else aria-hidden="true" class="teacher-col-avatar" :style="{ background: color, color: textColor }">{{ initial }}</div>
    <div class="teacher-col-info">
      <div class="teacher-col-name" :title="name">{{ name }}</div>
      <div v-if="room" class="teacher-col-room" :title="room">{{ room }}</div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { TEACHER_COLOR_CHOICES } from '../../lib/teacherColor.js';

const props = defineProps({
  name: { type: String, default: '' },
  room: { type: String, default: '' },
  color: { type: String, default: '#90A4AE' },
  textColor: { type: String, default: 'var(--ds-on-brand)' },
  compact: { type: Boolean, default: false },
  editable: { type: Boolean, default: false }, // directors: the square opens the colour choices
});
defineEmits(['pick']);

const initial = computed(() => (props.name ? props.name.charAt(0) : ''));
</script>

<style scoped>
.teacher-col-header {
  height: var(--teacher-header-height, 64px);
  display: flex;
  align-items: center;
  gap: 0.375rem;
  padding: 0.25rem 0.5rem;
  background: var(--ds-canvas-soft);
  border-bottom: 1px solid var(--ds-border);
  border-top: 3px solid transparent;
  position: sticky;
  top: 0;
  z-index: 10;
}
.teacher-col-avatar {
  width: 1.75rem;
  height: 1.75rem;
  border-radius: 0.375rem;
  display: grid;
  place-items: center;
  flex-shrink: 0;
  font-size: var(--tpl-text-caption);
  font-weight: 700;
}
.teacher-col-info { min-width: 0; flex: 1; }
.teacher-col-name, .teacher-col-room {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.2;
}
.teacher-col-name { font-size: var(--tpl-text-body); font-weight: 700; color: var(--ds-ink); }
.teacher-col-room { font-size: var(--tpl-text-caption); color: var(--ds-ink-secondary); }
.tch-compact .teacher-col-avatar { width: 1.5rem; height: 1.5rem; }
.teacher-col-avatar-btn { border: 0; cursor: pointer; padding: 0; }
.teacher-col-avatar-btn:focus-visible { outline: 2px solid var(--ds-cta); outline-offset: 2px; }
.teacher-color-grid { display: grid; grid-template-columns: repeat(5, 2rem); gap: 0.375rem; }
.teacher-color-swatch { width: 2rem; height: 2rem; border-radius: 0.5rem; border: 2px solid transparent; cursor: pointer; }
.teacher-color-swatch.current { border-color: var(--ds-ink); }
.teacher-color-swatch:focus-visible { outline: 2px solid var(--ds-cta); outline-offset: 2px; }
</style>
