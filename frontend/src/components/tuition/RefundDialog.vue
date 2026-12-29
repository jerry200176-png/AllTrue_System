<template>
  <FormDialog
    :open="open"
    title="退費"
    description="退費後這門課會結束，還沒上的課會取消。"
    submit-label="確認退費"
    size="sm"
    :loading="busy"
    :submit-disabled="locked || !preview || !!problem"
    :dirty="!locked && !!reason.trim()"
    data-testid="refund-dialog"
    @update:open="(isOpen) => { if (!isOpen) emit('close'); }"
    @submit="submit"
  >
    <div class="tw:flex tw:flex-col tw:gap-4">
      <template v-if="loadError">
        <Alert tone="danger" data-testid="refund-load-error">{{ loadError }}</Alert>
        <p v-if="correction" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty" data-testid="refund-correction-guidance">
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
          <Label for="refund-amount">退費金額（<template v-if="minimum > 1">至少 {{ money(minimum) }}，</template>最多 {{ money(preview.refundable) }}）</Label>
          <Input id="refund-amount" v-model="amount" type="number" inputmode="numeric" :min="minimum" :max="preview.refundable" :disabled="busy || locked" class="tw:h-11 tw:tabular-nums" data-testid="refund-amount" />
        </div>
        <div class="tw:grid tw:grid-cols-2 tw:gap-4 tw:max-[420px]:grid-cols-1">
          <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
            <Label for="refund-date">退費日期</Label>
            <Input id="refund-date" v-model="date" type="date" :max="today" :disabled="busy || locked" class="tw:h-11" data-testid="refund-date" />
          </div>
          <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
            <Label for="refund-method">退費方式</Label>
            <select id="refund-method" v-model="method" :disabled="busy || locked" class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-transparent tw:px-3 tw:text-base tw:md:text-sm tw:outline-none tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:disabled:opacity-50" data-testid="refund-method">
              <option value="cash">現金</option>
              <option value="transfer">匯款</option>
            </select>
          </div>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="refund-reason">原因（必填）</Label>
          <Textarea id="refund-reason" v-model="reason" :rows="2" :disabled="busy || locked" data-testid="refund-reason" />
        </div>
        <p v-if="problem" class="tw:m-0 tw:text-tpl-caption tw:text-destructive" data-testid="refund-problem">{{ problem }}</p>
      </template>
      <div v-if="submitError" ref="errorNotice">
        <Alert tone="danger" data-testid="refund-error">{{ submitError }}</Alert>
      </div>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed, onActivated, onDeactivated, ref, watch } from 'vue';
import { captureRequestScope } from '../../lib/requestScope.js';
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
const errorNotice = ref(null);
watch(submitError, message => {
  if (message) errorNotice.value?.scrollIntoView?.({ block: 'nearest' });
}, { flush: 'post' });
const busy = ref(false);
const locked = ref(false);
const correction = ref(false);
const minimum = computed(() => preview.value?.minimum_refund ?? 1);
const amount = ref(0);
const date = ref(today.value);
const method = ref('cash');
const reason = ref('');

const amountValue = computed(() => (amount.value === '' || amount.value === null ? NaN : Number(amount.value)));
const problem = computed(() => {
  if (!preview.value) return '';
  if (preview.value.refundable === 0) return '本次沒有可退金額。';
  if (!Number.isSafeInteger(amountValue.value) || amountValue.value <= 0) return '請填退費金額。';
  if (amountValue.value < minimum.value) return '本次需一併退回多收款項，至少 ' + money(minimum.value) + '。';
  if (amountValue.value > preview.value.refundable) return `退費金額不能超過 ${money(preview.value.refundable)}。`;
  if (!reason.value.trim()) return '請填退費原因。';
  return '';
});

async function readError(resp) {
  const body = await resp.json().catch(() => ({}));
  return humanizeApiErrorMessage(Object.values(body.errors || {}).flat()[0] || body.message || '退費失敗，請再試一次。');
}

function validPreview(data) {
  if (![data?.paid, data?.refundable, data?.used_lessons, data?.kept_remainder ?? 0]
    .every(n => Number.isSafeInteger(n) && n >= 0)) return false;
  if (!Number.isFinite(data.rate) || data.rate < 0 || data.refundable > data.paid) return false;
  const min = data.minimum_refund === undefined ? 1 : data.minimum_refund;
  return Number.isSafeInteger(min)
    && (data.refundable === 0 ? [0, 1].includes(min) : min >= 1 && min <= data.refundable);
}

const active = ref(true);
onDeactivated(() => {
  active.value = false;
  if (props.open) emit('close');
});
onActivated(() => { active.value = true; });

// Each visit owns its draft and its responses, including a second visit to the same course.
let visit;
function current(owner) {
  if (!owner || owner !== visit || !active.value || !props.open || owner.id !== props.courseId) return false;
  if (owner.inScope()) return true;
  preview.value = null;
  reason.value = submitError.value = '';
  loadError.value = '使用者或分校已變動，請關閉後重新查詢。';
  correction.value = false;
  return false;
}

watch([() => props.open, () => props.courseId, active], async ([isOpen, id, visible], _, cleanup) => {
  preview.value = null;
  busy.value = locked.value = correction.value = false;
  loadError.value = submitError.value = reason.value = '';
  amount.value = 0;
  method.value = 'cash';
  today.value = date.value = taipeiToday();
  if (!isOpen || !visible) return;
  if (!Number.isSafeInteger(id) || id <= 0) {
    loadError.value = '找不到課程，請重新開啟。';
    return;
  }
  const owner = { id, inScope: captureRequestScope() };
  visit = owner;
  const reader = new AbortController();
  cleanup(() => {
    if (visit === owner) visit = null;
    reader.abort();
  });
  try {
    const resp = await authedFetch('/api/v1/student-classes/' + id + '/refund/preview', {
      headers: { Accept: 'application/json' }, signal: reader.signal,
    }, undefined, () => current(owner));
    if (!current(owner)) return;
    if (!resp.ok) {
      const message = await readError(resp);
      if (!current(owner)) return;
      correction.value = resp.status === 422;
      loadError.value = message;
      return;
    }
    const data = await resp.json();
    if (!current(owner)) return;
    if (!validPreview(data)) {
      loadError.value = '可退金額待核對，請到帳務中心確認。';
      return;
    }
    preview.value = data;
    amount.value = data.refundable;
  } catch {
    if (current(owner)) loadError.value = '讀取失敗，請重新開啟退費畫面。';
  }
}, { immediate: true });

function hold() {
  locked.value = true;
  submitError.value = '退費結果尚未確認。請先在帳務中心核對收款紀錄，避免重複退費。';
}

async function submit() {
  const owner = visit;
  if (!current(owner) || !preview.value || problem.value || busy.value || locked.value) return;
  busy.value = true;
  submitError.value = '';
  const request = { amount: amountValue.value, method: method.value, date: date.value, reason: reason.value.trim() };
  try {
    // Guard the session lookup too. A write already sent must be allowed to finish.
    const resp = await authedFetch('/api/v1/student-classes/' + owner.id + '/refund', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(request),
    }, undefined, () => current(owner));
    if (!current(owner)) return;
    if (!resp.ok) {
      if (![400, 401, 403, 404, 422, 429].includes(resp.status)) return hold();
      const message = await readError(resp);
      if (current(owner)) submitError.value = message;
      return;
    }
    const result = await resp.json();
    if (!current(owner)) return;
    if (result?.amount !== request.amount || result.success === false || !Array.isArray(result.payment_ids)
      || !result.payment_ids.length || !result.payment_ids.every(id => Number.isSafeInteger(id) && id > 0)) return hold();
    locked.value = true;
    emit('done');
  } catch {
    if (current(owner)) hold();
  } finally {
    if (visit === owner) busy.value = false;
  }
}
</script>
