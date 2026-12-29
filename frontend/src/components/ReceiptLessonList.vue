<template>
  <details v-if="lessons.length" data-testid="receipt-lesson-list"
    :class="['tw:min-w-0 tw:shrink-0 tw:rounded-xl tw:bg-muted tw:px-3 tw:print:hidden', lessons.length <= 40 && 'tw:md:hidden']">
    <summary class="tw:cursor-pointer tw:py-3 tw:text-tpl-body tw:font-semibold">
      查看上課時間（{{ lessons.length }} 堂）
    </summary>
    <ol class="tw:m-0 tw:list-none tw:divide-y tw:p-0 tw:pb-2">
      <li v-for="(lesson, index) in lessons" :key="index" class="tw:py-2 tw:tabular-nums">
        <div class="tw:flex tw:flex-wrap tw:justify-between tw:gap-x-2 tw:text-tpl-secondary">
          <span>第{{ lesson.lesson || index + 1 }}堂 · {{ lesson.date || '日期未記錄' }}</span>
          <span v-if="lesson.expected" class="tw:font-semibold">預計</span>
        </div>
        <strong class="tw:text-tpl-body">{{ formatReceiptTime(lesson) }}</strong>
        <span v-if="lesson.subject" class="tw:break-words"> · {{ lesson.subject }}</span>
      </li>
    </ol>
  </details>
</template>

<script setup>
import { formatReceiptTime } from '../lib/paymentReportReceipt.js';
defineProps({ lessons: { type: Array, required: true } });
</script>
