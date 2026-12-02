<script setup>
import { Check, CheckCircle2 } from 'lucide-vue-next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { StatusBadge } from '@/components/ui/page';
import { moneyStatusLabel, outOfLessonsLabel } from '../../lib/parentLabels';

defineProps({
  paymentAlerts: { type: Array, default: () => [] },
  invoices: { type: Array, default: () => [] },
});

const formatMoney = (v) => {
  const n = Number(v || 0);
  return Number.isFinite(n) ? n.toLocaleString('en-US') : '0';
};

const isPaidInvoice = (inv) => inv?.Status === 'paid' || inv?.status === 'paid';
</script>

<template>
  <div id="parent-panel-billing" class="tw:flex tw:flex-col tw:gap-4" role="tabpanel" aria-labelledby="parent-tab-billing">
    <!-- 繳費提醒：溫和語氣、乾淨列表 -->
    <Card v-if="paymentAlerts.length > 0" class="tw:gap-0 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-3">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">繳費提醒</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
          <li v-for="alert in paymentAlerts" :key="alert.class_id" class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:py-3.5 tw:first:pt-1 tw:last:pb-1">
            <div class="tw:min-w-0">
              <p class="tw:m-0 tw:truncate tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ alert.subject || '課程' }}</p>
              <p class="tw:m-0 tw:mt-0.5 tw:text-tpl-caption tw:text-tpl-secondary">
                {{ alert.remaining_sessions <= 0 ? outOfLessonsLabel() : `剩餘 ${alert.remaining_sessions} 堂` }}
              </p>
            </div>
            <StatusBadge v-if="!alert.paid" tone="warning">待繳費</StatusBadge>
            <StatusBadge v-else-if="alert.remaining_sessions <= 0" tone="neutral">{{ outOfLessonsLabel() }}</StatusBadge>
          </li>
        </ul>
        <p class="tw:m-0 tw:mt-3 tw:border-t tw:border-border tw:pt-3 tw:text-tpl-caption tw:text-tpl-secondary">
          如需繳費，請聯絡補習班。
        </p>
      </CardContent>
    </Card>

    <Card v-else class="tw:py-8 tw:shadow-none">
      <CardContent class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:text-center">
        <CheckCircle2 class="tw:size-8 tw:text-[var(--ds-success)]" aria-hidden="true" />
        <p class="tw:m-0 tw:text-tpl-body tw:font-medium tw:text-foreground">目前無待繳費項目</p>
      </CardContent>
    </Card>

    <!-- 帳單紀錄 -->
    <Card v-if="invoices.length > 0" class="tw:gap-0 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-3">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">帳單紀錄</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
          <li v-for="inv in invoices" :key="inv.id" class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:py-3.5 tw:first:pt-1 tw:last:pb-1">
            <div class="tw:min-w-0">
              <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:tabular-nums tw:text-foreground">
                {{ inv.IssueDate || inv.issue_date || '—' }}
              </p>
              <p v-if="inv.campus_name || inv.reconciled_at" class="tw:m-0 tw:mt-0.5 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:text-tpl-caption tw:text-tpl-secondary">
                <span v-if="inv.campus_name">{{ inv.campus_name }}</span>
                <span v-if="inv.reconciled_at" class="tw:inline-flex tw:items-center tw:gap-1 tw:text-[var(--ds-success-text)]">
                  <Check class="tw:size-3.5" aria-hidden="true" />已確認
                </span>
              </p>
            </div>
            <div class="tw:flex tw:shrink-0 tw:flex-col tw:items-end tw:gap-1">
              <span class="tw:text-tpl-list tw:font-bold tw:tabular-nums tw:text-foreground">${{ formatMoney(inv.TotalAmount || inv.total_amount || 0) }}</span>
              <StatusBadge :tone="isPaidInvoice(inv) ? 'success' : 'warning'">
                {{ moneyStatusLabel(isPaidInvoice(inv) ? 'paid' : 'unpaid') }}
              </StatusBadge>
            </div>
          </li>
        </ul>
      </CardContent>
    </Card>
  </div>
</template>
