<template>
  <Dialog :open="open" @update:open="(v) => emit('update:open', v)">
    <DialogContent class="tw:sm:max-w-md tw:gap-4" data-testid="about-dev-team">
      <DialogHeader>
        <DialogTitle>關於開發團隊</DialogTitle>
        <DialogDescription class="tw:text-sm tw:text-muted-foreground">
          全真校務系統是全真自行研發、自己維護的系統。
        </DialogDescription>
      </DialogHeader>
      <dl class="tw:m-0 tw:space-y-3 tw:text-sm tw:text-foreground">
        <div v-for="row in ABOUT_DEV_TEAM" :key="row.label">
          <dt class="tw:font-semibold">{{ row.label }}</dt>
          <dd class="tw:m-0 tw:mt-0.5 tw:leading-relaxed tw:text-muted-foreground">{{ row.text }}</dd>
        </div>
      </dl>
    </DialogContent>
  </Dialog>
</template>

<script setup>
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

defineProps({ open: { type: Boolean, default: false } });
const emit = defineEmits(['update:open']);
</script>

<script>
// Wording approved by the founder (2026-12-23). The advisers agreed to be named; keep titles as they gave them.
export const ABOUT_DEV_TEAM = [
  { label: '主要開發者', text: 'Google Developer Group（GDG）成員，一年以上系統開發經驗，使用 Python、C++、SQL。' },
  { label: '技術顧問', text: '劉宇陽 副教授（臺北市立大學 學習與媒材設計學系）、鄭先生（台安醫院 資訊人員）。' },
  { label: '開發方式', text: '採用 Anthropic Claude、OpenAI GPT、Google Gemini 等目前世界最先進的 AI 大模型協助開發。每一項修改都要通過自動檢查和覆核後才上線。' },
  { label: '開發中', text: '自行研發的 AI 主任與 AI 學生學習管家。' },
];
</script>
