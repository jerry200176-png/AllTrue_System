<script setup>
import { computed } from 'vue';
import { Check, CheckCircle2 } from 'lucide-vue-next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { StatusBadge } from '@/components/ui/page';
import { moneyStatusLabel } from '../../lib/parentLabels';
import { invoiceMoney, isEstimateBill } from '../../lib/parentHome';

const props = defineProps({
  paymentAlerts: { type: Array, default: () => [] },
  invoices: { type: Array, default: () => [] },
  // Share the home card’s dashboard balance.
  due: { type: Object, default: null },
  courses: { type: Array, default: () => [] },
});

const formatMoney = (v) => {
  const n = Number(v || 0);
  return Number.isFinite(n) ? n.toLocaleString('en-US') : '0';
};

const subjects = computed(() => {
  const map = new Map();
  [...props.courses, ...props.paymentAlerts].forEach((c) => {
    const id = Number(c?.id ?? c?.class_id);
    if (id && c?.subject && !map.has(id)) map.set(id, c.subject);
  });
  return map;
});

// A shared bill files its lines under several courses: name every subject on it, not only the header course.
const courseIds = (inv) => [inv.StudentClassID ?? inv.student_class_id, ...(inv.items || []).map((it) => it?.StudentClassID)].map(Number).filter(Boolean);
const billSubject = (inv) => {
  const names = [...new Set(courseIds(inv).map((id) => subjects.value.get(id)).filter(Boolean))];
  return names.length ? names.join('、') : '課程';
};

// Parent report 2026-12-06: two bills dated 12-01 and one dated 12-03 read as a double charge. Each row says which
// month's fee it is (monthly bills carry billing_period) and when it is due; a per-lesson bill keeps its issue date.
const thisYear = new Date().getFullYear();
const monthLabel = (period) => {
  const m = /^(\d{4})-(\d{2})$/.exec(String(period || ''));
  if (!m) return '';
  const month = `${Number(m[2])} 月學費`;
  return Number(m[1]) === thisYear ? month : `${m[1]} 年 ${month}`;
};
const shortDate = (v) => {
  const m = /^\d{4}-(\d{2})-(\d{2})/.exec(String(v || ''));
  return m ? `${Number(m[1])}/${Number(m[2])}` : '';
};

// Founder 2026-12-06: the renewal bill is an estimate until the month is counted; it is not part of 目前還要繳.
const estimateLabel = (period) => {
  const m = /^(\d{4})-(\d{2})$/.exec(String(period || ''));
  return `${m ? `${Number(m[2])} 月` : ''}預估學費，月底依實際上課結算`;
};

const bills = computed(() => props.invoices.map((inv) => ({
  id: inv.id,
  subject: billSubject(inv),
  month: isEstimateBill(inv) ? estimateLabel(inv.billing_period) : monthLabel(inv.billing_period),
  dueBy: shortDate(inv.DueDate || inv.due_date),
  date: String(inv.IssueDate || inv.issue_date || '').slice(0, 10),
  campus: inv.campus_name || '',
  confirmed: !!inv.reconciled_at,
  ...invoiceMoney(inv),
})));

// The courses the school asks to be paid, named plainly. Not "no bill yet": a used-up or shared-bill course may
// have its bill outside this list (#5938 review), so the line never claims anything about bills.
const showPaymentInfo = computed(() => props.due && (!props.due.review || props.due.count > 0));
const toPay = computed(() => {
  if (!showPaymentInfo.value) return [];
  const pending = new Set(props.invoices.flatMap((inv, index) =>
    bills.value[index].status === 'review_required' ? courseIds(inv) : []));
  return [...new Set(props.paymentAlerts.filter((a) => !pending.has(Number(a.class_id))).map((a) => a.subject || '課程'))];
});

const toneOf = { paid: 'success', partial: 'warning', unpaid: 'warning', review_required: 'neutral', estimate: 'neutral' };
</script>

<template>
  <div id="parent-panel-billing" class="tw:flex tw:flex-col tw:gap-4" role="tabpanel" aria-labelledby="parent-tab-billing">
    <!-- 第一屏只回答一件事：現在還要繳多少 -->
    <Card class="tw:py-6 tw:shadow-none" data-testid="parent-billing-summary">
      <CardContent class="tw:flex tw:flex-col tw:gap-1 tw:px-5">
        <template v-if="due && due.amount != null">
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">目前還要繳</p>
          <p class="tw:m-0 tw:text-tpl-page tw:font-bold tw:tabular-nums tw:text-[var(--ds-warning-text)]">${{ formatMoney(due.amount) }}</p>
          <p v-if="due.dueDateLabel" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">繳費期限 {{ due.dueDateLabel }}</p>
        </template>
        <p v-else-if="due?.review" class="tw:m-0 tw:text-tpl-list tw:font-bold tw:text-foreground">帳務確認中</p>
        <template v-else-if="due">
          <p class="tw:m-0 tw:text-tpl-list tw:font-bold tw:text-foreground">有課程要繳費</p>
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">金額由補習班確認中，確認後會顯示在這裡。</p>
        </template>
        <div v-else class="tw:flex tw:items-center tw:gap-2">
          <CheckCircle2 class="tw:size-6 tw:shrink-0 tw:text-[var(--ds-success)]" aria-hidden="true" />
          <p class="tw:m-0 tw:text-tpl-list tw:font-bold tw:text-foreground">目前不用繳費</p>
        </div>
        <p v-if="toPay.length" class="tw:m-0 tw:mt-2 tw:text-tpl-caption tw:text-tpl-secondary" data-testid="parent-billing-courses">
          要繳費的課程：{{ toPay.join('、') }}
        </p>
        <p v-if="showPaymentInfo" class="tw:m-0 tw:mt-2 tw:border-t tw:border-border tw:pt-3 tw:text-tpl-caption tw:text-tpl-secondary">
          如需繳費，請聯絡補習班。
        </p>
      </CardContent>
    </Card>

    <!-- 帳單紀錄：每一張寫清楚哪一科、帳單多少、已繳多少、還要繳多少 -->
    <Card v-if="bills.length > 0" class="tw:gap-0 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-3">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">帳單紀錄</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
          <li v-for="bill in bills" :key="bill.id" class="tw:flex tw:items-start tw:justify-between tw:gap-3 tw:py-3.5 tw:first:pt-1 tw:last:pb-1" data-testid="parent-bill-row">
            <div class="tw:min-w-0">
              <p class="tw:m-0 tw:truncate tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ bill.subject }}</p>
              <p class="tw:m-0 tw:mt-0.5 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
                <span v-if="bill.month" class="tw:font-medium tw:text-foreground">{{ bill.month }}</span>
                <span v-else>開單 {{ bill.date || '—' }}</span>
                <span v-if="bill.dueBy && bill.due > 0">繳費期限 {{ bill.dueBy }}</span>
                <span v-if="bill.campus">{{ bill.campus }}</span>
                <span v-if="bill.confirmed && bill.status !== 'review_required'" class="tw:inline-flex tw:items-center tw:gap-1 tw:text-[var(--ds-success-text)]">
                  <Check class="tw:size-3.5" aria-hidden="true" />已確認
                </span>
              </p>
              <p v-if="bill.status !== 'review_required'" class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
                {{ bill.status === 'estimate' ? '預估' : '帳單' }} ${{ formatMoney(bill.total) }}<template v-if="bill.status === 'partial'"> · 已繳 ${{ formatMoney(bill.paid) }}</template>
              </p>
            </div>
            <div class="tw:flex tw:shrink-0 tw:flex-col tw:items-end tw:gap-1">
              <span v-if="bill.due > 0" class="tw:text-tpl-list tw:font-bold tw:tabular-nums tw:text-foreground">還要繳 ${{ formatMoney(bill.due) }}</span>
              <StatusBadge :tone="toneOf[bill.status]">{{ moneyStatusLabel(bill.status) }}</StatusBadge>
            </div>
          </li>
        </ul>
      </CardContent>
    </Card>
  </div>
</template>
