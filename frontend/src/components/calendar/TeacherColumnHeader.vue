<template>
  <div class="teacher-col-header" :class="{ 'tch-compact': compact }" :style="{ borderTopColor: color }">
    <div aria-hidden="true" class="teacher-col-avatar" :style="{ background: color, color: textColor }">{{ initial }}</div>
    <div class="teacher-col-info">
      <div class="teacher-col-name" :title="name">{{ name }}</div>
      <div v-if="room" class="teacher-col-room" :title="room">{{ room }}</div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  name: { type: String, default: '' },
  room: { type: String, default: '' },
  color: { type: String, default: '#90A4AE' },
  textColor: { type: String, default: 'var(--ds-on-brand)' },
  compact: { type: Boolean, default: false },
});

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
</style>
