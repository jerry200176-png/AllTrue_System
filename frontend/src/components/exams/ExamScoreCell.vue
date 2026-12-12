<template>
  <div class="score-cell tw:text-tpl-body tw:md:text-[length:var(--ds-font-size-lg)]">
    <p v-if="!editable" class="score-cell__ro">
      <strong>{{ isAbsent ? '缺考' : (score ?? '—') }}</strong>
      <small class="tw:text-tpl-caption tw:md:text-[length:var(--ds-font-size-lg)]">已截止，請找主任更正</small>
    </p>
    <template v-else>
      <input
        class="score-cell__input exam-score-input tw:text-[length:inherit]"
        type="number"
        inputmode="decimal"
        min="0"
        :max="max"
        step="0.5"
        :disabled="isAbsent || cleared"
        :value="cleared ? '' : (score ?? '')"
        :aria-label="`${label} 分數`"
        @change="emit('change', { score: $event.target.value === '' ? null : Number($event.target.value), is_absent: false })"
      />
      <label class="score-cell__absent">
        <input type="checkbox" :checked="isAbsent" :disabled="cleared" @change="emit('change', { score: null, is_absent: $event.target.checked })" />
        缺考
      </label>
      <button type="button" class="score-cell__btn" :disabled="cleared || (score == null && !isAbsent)" @click="emit('clear')">清除</button>
    </template>
    <button v-if="edited" type="button" class="score-cell__edited" @click="emit('history')">改過</button>
    <small v-if="reported" class="score-cell__note tw:text-tpl-caption">{{ WHO[source] }}填的</small>
    <!-- #6225: two people gave different numbers. Picking one is a normal edit; the row's 儲存 settles it. -->
    <div v-if="check" role="group" :aria-label="`${label} 兩個分數不同`" class="score-cell__check" data-testid="exam-score-check">
      <small class="tw:text-tpl-caption">分數不同，選一個再儲存</small>
      <template v-if="editable">
        <button v-for="(o, i) in options" :key="i" type="button" class="score-cell__btn" :aria-pressed="picked(o)" @click="emit('change', { score: o.score, is_absent: o.is_absent })">{{ o.text }}</button>
      </template>
      <span v-else>{{ options.map((o) => o.text).join('、') }}</span>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  score: { type: Number, default: null },
  isAbsent: { type: Boolean, default: false },
  cleared: { type: Boolean, default: false },
  max: { type: Number, default: 100 },
  editable: { type: Boolean, default: true },
  edited: { type: Boolean, default: false },
  label: { type: String, default: '' },
  source: { type: String, default: '' },
  // { options: [{ score, is_absent, source }, ...], picked: a choice is already drafted }. Null = nothing to settle.
  check: { type: Object, default: null },
});
const WHO = { teacher: '老師', parent: '家長', student: '學生' };
const reported = computed(() => !props.check && !props.cleared && (props.source === 'parent' || props.source === 'student'));
const options = computed(() => (props.check?.options || []).map((o) => ({ ...o, text: `${WHO[o.source] || ''} ${o.is_absent ? '缺考' : o.score}` })));
const picked = (o) => props.check.picked && o.is_absent === props.isAbsent && (o.is_absent || o.score === props.score);
const emit = defineEmits(['change', 'clear', 'history']);
</script>

<style scoped>
.score-cell { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; min-width: 9rem; }
.score-cell__input { width: 5rem; min-height: 44px; padding: 6px 8px; }
.score-cell__absent { display: inline-flex; align-items: center; gap: 4px; margin: 0; min-height: 44px; }
.score-cell__absent input { width: 20px; height: 20px; margin: 0; display: inline; }
.score-cell__btn, .score-cell__edited {
  min-height: 44px; min-width: 44px; padding: 0 12px; border-radius: var(--ds-radius-pill); cursor: pointer;
  border: 1px solid var(--ds-ink); background: transparent; color: var(--ds-ink);
}
.score-cell__absent, .score-cell__btn, .score-cell__edited, .score-cell__ro { font-size: inherit; }
.score-cell__edited { border-color: var(--ds-brand-amber); color: var(--ds-ink); }
.score-cell__btn[aria-pressed='true'] { background: var(--ds-ink); color: var(--ds-canvas); }
.score-cell__check { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; flex-basis: 100%; }
.score-cell__check small { flex-basis: 100%; color: var(--ds-warning-text); }
.score-cell__note { color: var(--text-light); }
.score-cell__btn:disabled { opacity: 0.4; cursor: not-allowed; }
.score-cell__ro { margin: 0; display: grid; }
.score-cell__ro small { color: var(--text-light); }
@media (width < 48rem) {
  .score-cell { min-width: 0; }
}
</style>
