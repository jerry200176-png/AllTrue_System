<template>
  <div class="form-group">
    <label :for="inputId">繳費日期（選填）</label>
    <input :id="inputId" :value="modelValue" type="date" :disabled="locked || unavailable"
      :aria-describedby="`${inputId}-hint`" @input="updateDate($event.target.value)" />
    <p :id="`${inputId}-hint`" class="field-hint" role="status">
      <template v-if="unavailable">請先確認課程狀態，再更正繳費日期。</template>
      <template v-else-if="locked">{{ lockMessage || `已有收款紀錄，不能直接改為${UNPAID}。請到帳務中心更正誤登收款，保留稽核紀錄。` }}</template>
      <template v-else-if="modelValue">儲存後將標示為{{ PAID }}；若尚未收款，請改為{{ UNPAID }}。</template>
      <template v-else>儲存後將標示為{{ UNPAID }}；尚未收款請保留空白。</template>
    </p>
    <button v-if="!unavailable && locked" type="button" class="ghost small" @click="$emit('open-billing')">前往帳務更正</button>
    <button v-else-if="!unavailable && modelValue" type="button" class="ghost small" @click="updateDate('')">改為{{ UNPAID }}（儲存後生效）</button>
  </div>
</template>

<script setup>
import { useId } from 'vue';
import { TUITION_STATUS_CONFIG } from '../lib/courseMoneyState.js';

const PAID = TUITION_STATUS_CONFIG.paid.label;
const UNPAID = TUITION_STATUS_CONFIG.unpaid.label;
const props = defineProps({
  modelValue: { type: String, default: '' },
  locked: { type: Boolean, default: false },
  lockMessage: { type: String, default: '' },
  unavailable: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue', 'open-billing']);
const inputId = `course-payment-date-${useId()}`;
function updateDate(value) {
  if (!props.locked && !props.unavailable) emit('update:modelValue', value);
}
</script>

<style scoped>
label { font-size: var(--tpl-text-body); }
input, button { min-height: 44px; max-width: 100%; }
input {
  min-width: 0;
  /* Match the course form while staying above the app's phone input-zoom floor. */
  font-size: var(--tpl-text-body) !important;
}
button { font-size: var(--tpl-text-caption); white-space: normal; }
.field-hint { color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); margin: 8px 0; }
</style>
