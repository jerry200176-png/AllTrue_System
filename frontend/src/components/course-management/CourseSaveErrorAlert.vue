<template>
  <Alert v-if="error" tone="danger" title="儲存失敗" class="tw:mb-3.5">
    <div class="tw:space-y-1">
      <p class="tw:m-0">{{ error.message }}</p>
      <p v-if="error.details" class="tw:m-0 tw:text-sm">{{ error.details }}</p>
      <p v-if="hint" class="tw:m-0 tw:text-sm" data-testid="save-error-next-step">{{ hint }}</p>
      <p v-if="error.nextStep === 'course_transfer'" class="tw:m-0 tw:text-sm" data-testid="save-error-transfer-scope">
        轉課只帶入科目、老師與時段；你修改的備註、教室、班型、單價與其他帳務設定不會儲存，需另外處理。
      </p>
      <p v-if="notCarried" class="tw:m-0 tw:text-sm" data-testid="save-error-not-carried">
        注意：轉課不會套用你改的{{ notCarried }}，新合約沿用剩餘堂數。
      </p>
      <p v-if="error.transferPrefill?.blocked_reason" class="tw:m-0 tw:text-sm" data-testid="save-error-transfer-blocked">
        {{ error.transferPrefill.blocked_reason }}
      </p>
      <div v-if="(canAdjust || canOpen(error.nextStep)) && !error.transferPrefill?.blocked_reason" class="tw:pt-1">
        <Button
          type="button"
          size="sm"
          class="tw:min-h-11"
          data-testid="save-error-action"
          @click="canAdjust ? adjustLessons() : $emit('action', error.nextStep)"
        >
          {{ actionLabel }}
        </Button>
      </div>
    </div>
  </Alert>
</template>

<script setup>
// One next step per refused 課程設定 save (in-app #409): the same next-step map
// (courseEditability.js) the editability panel uses; the parent opens it through
// openEditabilityAction().
import { computed, inject, ref } from 'vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { editabilityActionLabel, editabilityNextStepLabel } from '../../lib/courseEditability.js';
import { formatTransferStartDate } from '../../lib/courseTransferPrefill.js';

const props = defineProps({
  // { message, details?, nextStep?, transferPrefill? }
  error: { type: Object, default: null },
  canOpen: { type: Function, default: () => false },
});
defineEmits(['action']);
// #6779: inside the course drawer a refused lesson count opens 合約／堂次調整 directly.
const adjustLessons = inject('adjustLessons', ref(null));
const canAdjust = computed(() => Boolean(adjustLessons.value) && props.error?.nextStep === 'contract_adjustment');

const transferDate = computed(() => (
  props.error?.nextStep === 'course_transfer' ? formatTransferStartDate(props.error?.transferPrefill?.start_date) : ''
));
const hint = computed(() => editabilityNextStepLabel(props.error?.nextStep));
const notCarried = computed(() => (props.error?.transferPrefill?.not_carried || []).join('、'));
const actionLabel = computed(() => {
  const label = editabilityActionLabel(props.error?.nextStep);
  return transferDate.value ? `${label}（${transferDate.value} 起生效）` : label;
});
</script>
