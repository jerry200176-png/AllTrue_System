<template>
  <div class="tw:mb-2 tw:grid tw:min-w-0 tw:gap-1 tw:rounded-2xl tw:bg-[var(--ds-warning-wash)] tw:px-3 tw:py-2 tw:text-tpl-caption tw:text-[var(--ds-warning-text)]" data-testid="course-payment-review">
    <strong>{{ ENDED_REVIEW_LABEL }}</strong>
    <template v-if="reasons.length">
      <p v-for="reason in reasons" :key="reason.code" class="tw:m-0 tw:break-words">
        {{ reason.label }}。{{ reason.text }}
      </p>
    </template>
    <p v-else class="tw:m-0">請核對這門課的帳單期間與收款紀錄。</p>
    <button type="button" :class="[rowAction.secondary, 'tw:min-h-11 tw:justify-self-start']" @click="$emit('review')">
      到帳務中心查核
    </button>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { rowAction } from '@/components/ui/page';
import { ENDED_REVIEW_LABEL, reviewReasonFixes } from '../../lib/courseMoneyState.js';

const props = defineProps({ course: { type: Object, required: true } });
defineEmits(['review']);

const reasons = computed(() => reviewReasonFixes(props.course.monthly_payment?.review_reasons));
</script>
