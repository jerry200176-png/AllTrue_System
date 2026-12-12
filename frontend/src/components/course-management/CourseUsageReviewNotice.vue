<template>
  <div class="tw:mt-2 tw:grid tw:min-w-0 tw:gap-1 tw:rounded-2xl tw:bg-[var(--ds-danger-wash)] tw:px-3 tw:py-2 tw:text-tpl-body tw:text-[var(--ds-danger-text)]" data-testid="course-usage-review">
    <strong>堂數待對帳</strong>
    <p class="tw:m-0 tw:break-words">{{ usageBalanceWarningTitle(course) }}</p>
    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
      <button type="button" :class="[rowAction.secondary, 'tw:min-h-11']" data-testid="course-usage-review-sessions" @click.stop="$emit('sessions')">查看上課紀錄</button>
      <button type="button" :class="[rowAction.secondary, 'tw:min-h-11']" data-testid="course-usage-review-ledger" @click.stop="$emit('ledger')">查看學生帳務</button>
    </div>
  </div>
</template>

<script setup>
import { rowAction } from '@/components/ui/page';
import { usageBalanceWarningTitle } from '../../lib/courseRowWarnings.js';

defineProps({ course: { type: Object, required: true } });
defineEmits(['sessions', 'ledger']);
</script>
