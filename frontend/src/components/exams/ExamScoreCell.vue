<template>
  <div class="score-cell tw:flex tw:min-w-36 tw:flex-wrap tw:items-center tw:gap-1.5 tw:text-tpl-body tw:max-md:min-w-0 tw:md:text-[length:var(--ds-font-size-lg)]">
    <p v-if="!editable" class="score-cell__ro tw:m-0 tw:grid">
      <strong>{{ isAbsent ? '缺考' : (score ?? '—') }}</strong>
      <small class="tw:text-tpl-caption tw:text-tpl-secondary tw:md:text-[length:var(--ds-font-size-lg)]">已截止，請找主任更正</small>
    </p>
    <template v-else>
      <input
        class="score-cell__input exam-score-input tw:h-11 tw:w-20 tw:rounded-lg tw:border tw:border-input tw:bg-card tw:px-2 tw:text-[length:inherit] tw:tabular-nums tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:disabled:opacity-40"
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
      <label class="score-cell__absent tw:m-0 tw:inline-flex tw:min-h-11 tw:items-center tw:gap-1 tw:text-[length:inherit]">
        <input type="checkbox" class="tw:size-5 tw:shrink-0 tw:accent-[var(--ds-ink)]" :checked="isAbsent" :disabled="cleared" @change="emit('change', { score: null, is_absent: $event.target.checked })" />
        缺考
      </label>
      <button type="button" :class="['score-cell__btn', actionClass]" :disabled="cleared || (score == null && !isAbsent)" @click="emit('clear')">清除</button>
    </template>
    <button v-if="edited || check || reported" type="button" class="score-cell__edited" :class="rowAction.warning" @click="emit('history')">{{ reported ? `${WHO[source]}填的` : edited ? '改過' : '紀錄' }}</button>
    <!-- #6225: two people gave different numbers. Picking one is a normal edit; the row's 儲存 settles it. -->
    <div v-if="check" role="group" :aria-label="`${label} 兩個分數不同`" class="score-cell__check tw:flex tw:basis-full tw:flex-wrap tw:items-center tw:gap-1.5" data-testid="exam-score-check">
      <span class="score-cell__diff tw:basis-full tw:text-tpl-caption tw:text-[var(--ds-warning-text)]">分數不同</span>
      <template v-if="editable">
        <button v-for="(o, i) in options" :key="i" type="button" :class="['score-cell__btn', actionClass, pressedClass]" :aria-pressed="picked(o)" @click="emit('change', { score: o.score, is_absent: o.is_absent })">{{ o.text }}</button>
      </template>
      <span v-else>{{ options.map((o) => o.text).join('、') }}</span>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { rowAction } from '@/components/ui/page';

// Hairline pill actions (44px); a picked choice turns into the ink pill. Native buttons stay: tests and the row save hook on them.
const actionClass = [rowAction.secondary, 'tw:disabled:cursor-not-allowed tw:disabled:opacity-40'];
const pressedClass = 'tw:aria-pressed:bg-primary tw:aria-pressed:text-primary-foreground';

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
