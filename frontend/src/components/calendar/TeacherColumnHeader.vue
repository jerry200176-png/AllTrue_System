<template>
  <div data-private-clicks class="teacher-col-header" :class="{ 'tch-compact': compact }" :style="{ borderTopColor: color }">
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
    <PopoverRoot v-if="room" :key="room">
      <PopoverTrigger as-child>
        <button type="button" class="teacher-col-info teacher-room-trigger" :aria-label="`查看 ${name} 的完整教室名稱，${room}`">
          <span class="teacher-col-name" :title="name">{{ name }}</span>
          <span class="teacher-col-room" :title="room">{{ room }}</span>
        </button>
      </PopoverTrigger>
      <PopoverPortal>
        <PopoverContent side="top" align="start" :side-offset="8" :collision-padding="16"
          class="tw:z-[var(--ds-z-overlay)]">
          <div class="teacher-room-detail">
            <strong>{{ name }}</strong>
            <span>{{ room }}</span>
            <PopoverClose as-child>
              <Button type="button" size="sm" variant="outline" class="tw:min-h-11 tw:justify-self-end">關閉</Button>
            </PopoverClose>
          </div>
        </PopoverContent>
      </PopoverPortal>
    </PopoverRoot>
    <div v-else class="teacher-col-info">
      <div class="teacher-col-name" :title="name">{{ name }}</div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { PopoverClose, PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import { Button } from '@/components/ui/button';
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
.teacher-room-trigger {
  min-height: 44px;
  text-align: start;
  border: 0;
  background: transparent;
  padding: 0;
  cursor: pointer;
}
.teacher-room-trigger:focus-visible { outline: 2px solid var(--ds-cta); outline-offset: 2px; }
.teacher-room-trigger .teacher-col-room { text-decoration: underline dotted; text-underline-offset: 2px; }
.teacher-room-detail {
  display: grid;
  gap: 0.5rem;
  max-width: min(20rem, calc(100vw - 2rem));
  max-height: var(--reka-popover-content-available-height);
  overflow: auto;
  overflow-wrap: anywhere;
  color: var(--ds-ink);
  background: var(--ds-surface);
  border: 1px solid var(--ds-border);
  border-radius: var(--ds-radius-lg);
  padding: 0.875rem;
  font-size: var(--ds-font-size-lg);
  box-shadow: var(--ds-shadow-md);
}
.teacher-col-name, .teacher-col-room {
  display: block;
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
