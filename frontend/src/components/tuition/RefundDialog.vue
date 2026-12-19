<template>
  <FormDialog
    :open="open"
    title="退費"
    description="退費後這門課會結束，還沒上的課會取消。"
    submit-label="確認退費"
    size="sm"
    :loading="busy"
    :submit-disabled="!preview || !!problem"
    :dirty="!!reason.trim()"
    data-testid="refund-dialog"
    @update:open="(isOpen) => { if (!isOpen) emit('close'); }"
    @submit="submit"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <template v-if="loadError">
        <Alert tone="danger" data-testid="refund-load-error">{{ loadError }}</Alert>
        <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty" data-testid="refund-correction-guidance">
          若是收款金額輸入錯誤，請回到帳務中心的「收款紀錄」。核對原收據後，在該筆收款點「撤銷」。
        </p>
      </template>
      <div v-else-if="!preview" class="tw:flex tw:flex-col tw:gap-3" aria-busy="true" data-testid="refund-loading">
        <Skeleton class="tw:h-14 tw:w-full" />
        <Skeleton class="tw:h-11 tw:w-full" />
        <Skeleton class="tw:h-11 tw:w-full" />
      </div>
      <template v-else>
        <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:max-sm:grid-cols-1 tw:gap-x-4 tw:gap-y-3">
          <div class="tw:min-w-0" data-testid="refund-paid">
            <dt class="tw:text-tpl-caption tw:text-tpl-secondary">已繳</dt>
            <dd class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:tabular-nums tw:whitespace-nowrap">{{ money(preview.paid) }}</dd>
          </div>
          <div class="tw:min-w-0" data-testid="refund-suggested">
            <dt class="tw:text-tpl-caption tw:text-tpl-secondary">建議退</dt>
            <dd class="tw:m-0 tw:text-tpl-body tw:font-bold tw:tabular-nums tw:whitespace-nowrap">{{ money(preview.refundable) }}</dd>
          </div>
        </dl>
        <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary" data-testid="refund-used">已上 {{ preview.used_lessons }} 堂，每堂 {{ money(preview.rate) }}<template v-if="preview.kept_remainder">；跨科轉用留下的 {{ money(preview.kept_remainder) }} 不退</template></p>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="refund-amount">退費金額（最多 {{ money(preview.refundable) }}）</Label>
          <Input id="refund-amount" v-model="amount" type="number" inputmode="numeric" min="1" :max="preview.refundable" :disabled="busy" class="tw:h-11 tw:tabular-nums" data-testid="refund-amount" />
        </div>
        <div class="tw:grid tw:grid-cols-2 tw:gap-4 tw:max-[420px]:grid-cols-1">
          <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
            <Label for="refund-date">退費日期</Label>
            <Input id="refund-date" v-model="date" type="date" :max="today" :disabled="busy" class="tw:h-11" data-testid="refund-date" />
          </div>
          <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
            <Label for="refund-method">退費方式</Label>
            <select id="refund-method" v-model="method" :disabled="busy" class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-transparent tw:px-3 tw:text-base tw:md:text-sm tw:outline-none tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:disabled:opacity-50" data-testid="refund-method">
              <option value="cash">現金</option>
              <option value="transfer">匯款</option>
            </select>
          </div>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="refund-reason">原因（必填）</Label>
          <Textarea id="refund-reason" v-model="reason" :rows="2" :disabled="busy" data-testid="refund-reason" />
        </div>
        <p v-if="problem" class="tw:m-0 tw:text-tpl-caption tw:text-destructive" data-testid="refund-problem">{{ problem }}</p>
      </template>
      <Alert v-if="submitError" tone="danger" data-testid="refund-error">{{ submitError }}</Alert>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { authedFetch } from '../../lib/authedFetch.js';
import { humanizeApiErrorMessage } from '../../lib/humanizeApiErrorMessage.js';
import { FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';

const props = defineProps({ open: { type: Boolean, default: false }, courseId: { type: Number, required: true } });
const emit = defineEmits(['close', 'done']);

const money = (n) => `NT$${Number(n || 0).toLocaleString()}`;
// The server's day is Taipei's, so the default and the max are too (not UTC).
const taipeiToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Taipei' }).format(new Date());
const today = ref(taipeiToday());
const preview = ref(null);
const loadError = ref('');
const submitError = ref('');
const busy = ref(false);
const amount = ref(0);
const date = ref(today.value);
const method = ref('cash');
const reason = ref('');

const amountValue = computed(() => (amount.value === '' || amount.value === null ? NaN : Number(amount.value)));
const problem = computed(() => {
  if (!preview.value) return '';
  if (!Number.isInteger(amountValue.value) || amountValue.value <= 0) return '請填退費金額。';
  if (amountValue.value > preview.value.refundable) return `退費金額不能超過 ${money(preview.value.refundable)}。`;
  if (!reason.value.trim()) return '請填退費原因。';
  return '';
});

async function readError(resp) {
  const body = await resp.json().catch(() => ({}));
  return humanizeApiErrorMessage(Object.values(body.errors || {}).flat()[0] || body.message || '退費失敗，請再試一次。');
}

watch(() => props.open, async (isOpen) => {
  if (!isOpen) return;
  preview.value = null;
  today.value = date.value = taipeiToday();
  loadError.value = submitError.value = reason.value = '';
  try {
    const resp = await authedFetch(`/api/v1/student-classes/${props.courseId}/refund/preview`, { headers: { Accept: 'application/json' } });
    if (!resp.ok) throw new Error(await readError(resp));
    preview.value = await resp.json();
    amount.value = preview.value.refundable;
  } catch (e) {
    loadError.value = e.message || '讀取失敗，請再試一次。';
  }
}, { immediate: true });

async function submit() {
  if (!preview.value || problem.value || busy.value) return;
  busy.value = true;
  submitError.value = '';
  try {
    const resp = await authedFetch(`/api/v1/student-classes/${props.courseId}/refund`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ amount: amountValue.value, method: method.value, date: date.value, reason: reason.value.trim() }),
    });
    if (!resp.ok) throw new Error(await readError(resp));
    emit('done');
  } catch (e) {
    submitError.value = e.message || '退費失敗，請再試一次。';
  } finally {
    busy.value = false;
  }
}
</script>
