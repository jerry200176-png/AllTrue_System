<template>
  <section class="tw:grid tw:gap-4 tw:text-tpl-body tw:text-foreground" data-testid="alloc" aria-labelledby="alloc-title">
    <header class="tw:grid tw:gap-1">
      <Button type="button" variant="ghost" :class="[control.row, 'tw:justify-self-start tw:px-0 tw:text-foreground']" data-testid="alloc-back" @click="$emit('close', accepted > 0)">← 回{{ studentName }}的帳務</Button>
      <h4 id="alloc-title" class="tw:m-0 tw:text-tpl-list tw:font-bold tw:text-balance">登記收款・{{ studentName }}</h4>
    </header>

    <!-- Step 1: fill in -->
    <form v-if="view === 'form'" class="tw:grid tw:gap-4" @submit.prevent="submit">
      <div class="tw:flex tw:flex-wrap tw:gap-x-4 tw:gap-y-3">
        <label :class="fieldLabel">繳費日期
          <Input v-model="form.payment_date" type="date" :max="today" required :class="inputClass" data-testid="alloc-date" />
        </label>
        <fieldset class="tw:m-0 tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-x-4 tw:border-0 tw:p-0">
          <legend class="tw:float-left tw:mr-2 tw:p-0 tw:text-tpl-body tw:text-tpl-secondary">方式</legend>
          <label :class="radioLabel"><input v-model="form.payment_method" type="radio" value="transfer" class="tw:size-5 tw:accent-foreground" /> 匯款</label>
          <label :class="radioLabel"><input v-model="form.payment_method" type="radio" value="cash" class="tw:size-5 tw:accent-foreground" /> 現金</label>
        </fieldset>
        <label v-if="form.payment_method === 'transfer'" :class="fieldLabel">帳號後 5 碼（選填）
          <Input v-model="form.account_last5" inputmode="numeric" maxlength="5" pattern="[0-9]*" :class="[inputClass, 'tw:tabular-nums']" data-testid="alloc-last5" />
        </label>
      </div>

      <label v-if="payable.length > 1" :class="fieldLabel">實收總額（選填，從最舊的合約開始分配）
        <Input :model-value="form.total" type="number" inputmode="numeric" min="0" step="1" :class="[inputClass, 'tw:tabular-nums']" data-testid="alloc-total" @update:model-value="onTotalInput" />
      </label>

      <div class="tw:divide-y tw:divide-border tw:rounded-2xl tw:border tw:border-solid tw:border-border" role="group" aria-label="每份合約這次收多少">
        <div v-for="c in payable" :key="c.id" class="tw:grid tw:grid-cols-1 tw:items-end tw:gap-x-3 tw:gap-y-2 tw:px-4 tw:py-3 tw:min-[769px]:grid-cols-[minmax(0,1fr)_9rem]" :data-testid="`alloc-row-${c.id}`">
          <div class="tw:grid tw:min-w-0 tw:min-[769px]:col-span-2">
            <strong class="tw:font-semibold tw:text-pretty">{{ c.subject || '課程' }}</strong>
            <span class="tw:text-tpl-body tw:text-tpl-secondary tw:tabular-nums">{{ period(c) }}</span>
          </div>
          <div class="tw:grid tw:justify-items-start tw:tabular-nums">
            <span class="tw:text-tpl-body tw:text-tpl-secondary">未繳</span>
            <span :class="[c.owed > 0 ? 'tw:font-semibold' : 'tw:text-tpl-secondary', 'tw:whitespace-nowrap']">{{ c.owed > 0 ? money(c.owed) : '還沒開帳單' }}</span>
          </div>
          <label class="tw:grid tw:gap-1">
            <span class="tw:text-tpl-body tw:text-tpl-secondary">這次收</span>
            <Input v-model="amounts[c.id]" type="number" inputmode="numeric" min="0" step="1" :aria-label="`${c.subject || '課程'} 這次收多少`" :aria-invalid="!!errors[c.id]" :class="[inputClass, 'tw:text-right tw:tabular-nums']" :data-testid="`alloc-amount-${c.id}`" />
          </label>
          <p v-if="errors[c.id]" :class="[errorClass, 'tw:min-[769px]:col-span-2']" role="alert" :data-testid="`alloc-error-${c.id}`">{{ errors[c.id] }}</p>
        </div>
      </div>

      <p v-if="totalError" :class="errorClass" role="alert" data-testid="alloc-total-error">{{ totalError }}</p>

      <label :class="fieldLabel">備註（選填）
        <Input v-model="form.note" maxlength="500" :class="inputClass" data-testid="alloc-note" />
      </label>

      <p class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary">送出就算已收。</p>
      <Alert v-if="submitError" tone="danger" class="tw:text-tpl-body" data-testid="alloc-submit-error">{{ submitError }}</Alert>

      <footer :class="footerClass">
        <span class="tw:mr-auto tw:text-tpl-body" data-testid="alloc-sum">合計 <strong class="tw:text-tpl-unit tw:tabular-nums">{{ money(total) }}</strong></span>
        <Button type="button" variant="outline" :class="control.page" @click="$emit('close')">取消</Button>
        <Button type="submit" :class="control.page" :disabled="!canSubmit" :aria-busy="submitting" data-testid="alloc-submit">{{ submitting ? '登記中…' : '登記收款' }}</Button>
      </footer>
    </form>

    <!-- Step 2: per-contract result (the batch is not all-or-nothing) -->
    <div v-else class="tw:grid tw:gap-4" data-testid="alloc-result">
      <p class="tw:m-0 tw:font-bold" role="status" data-testid="alloc-verdict">{{ verdict }}</p>
      <ul class="tw:m-0 tw:grid tw:list-none tw:divide-y tw:divide-border tw:rounded-2xl tw:border tw:border-solid tw:border-border tw:p-0">
        <li v-for="r in results" :key="r.id" :class="['tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1 tw:px-4 tw:py-3', r.ok ? toneText.success : toneText.danger]" :data-testid="`alloc-result-${r.id}`">
          <span v-if="r.ok">{{ r.subject }} 已收 {{ money(r.amount) }}</span>
          <span v-else>{{ r.subject }} 沒有登記：{{ r.message }}</span>
        </li>
      </ul>
      <footer :class="footerClass">
        <Button v-if="failed.length && accepted" type="button" variant="outline" :class="control.page" :disabled="submitting" :aria-busy="submitting" data-testid="alloc-retry" @click="retryFailed">{{ submitting ? '重新送出中…' : '再試一次（只送沒登記的）' }}</Button>
        <Button v-if="failed.length && !accepted" type="button" variant="outline" :class="control.page" data-testid="alloc-edit" @click="view = 'form'">回去修改</Button>
        <Button v-if="accepted" type="button" :class="control.page" data-testid="alloc-done" @click="$emit('done')">完成</Button>
      </footer>
    </div>
  </section>
</template>

<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { computed, reactive, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Alert } from '@/components/ui/alert';
import { control, toneText } from '@/components/ui/page';
import { newKey, recordPaymentBatch } from '../../lib/paymentActions.js';
import { humanizeApiErrorMessage } from '../../lib/humanizeApiErrorMessage.js';
import { formatDate } from '../../lib/billingDocumentView.js';

// PRD v2 D18/D19: one amount box per contract, the oldest filled first, never above what is owed.
// Sends the existing director-record-batch request; no money rule lives here beyond the default allocation.
const props = defineProps({
  studentName: { type: String, default: '學生' },
  // Oldest first: { id, subject, start_date, end_date, owed, invoice_id }
  contracts: { type: Array, default: () => [] },
  // Called after a 現在確認入帳 succeeds, even if the drawer was closed or moved on in the meantime.
  onConfirmed: { type: Function, default: null },
});
defineEmits(['close', 'done']);

// Shared class strings. The footer sticks to the bottom of the ledger drawer and cancels its padding (22px sides, 32px bottom; 16px on phones).
const fieldLabel = 'tw:grid tw:gap-1 tw:text-tpl-body tw:text-tpl-secondary';
const inputClass = 'tw:h-11 tw:bg-background tw:text-tpl-body tw:md:text-tpl-body';
const radioLabel = 'tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-1.5 tw:whitespace-nowrap tw:text-tpl-body tw:text-foreground';
const errorClass = 'tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]';
const footerClass = 'tw:sticky tw:-bottom-4 tw:z-2 tw:-mx-4 tw:-mb-4 tw:flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:bg-[var(--surface,var(--ds-canvas))] tw:px-4 tw:pt-3 tw:pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] tw:min-[769px]:-bottom-8 tw:min-[769px]:-mx-[22px] tw:min-[769px]:-mb-8 tw:min-[769px]:px-[22px]';

const today = ymdInTaipei();
const money = (v) => 'NT$ ' + Number(v || 0).toLocaleString('zh-TW');
const period = (c) => [c.start_date, c.end_date].filter(Boolean).map(formatDate).join('–');

const payable = computed(() => props.contracts);
const form = reactive({ payment_date: today, payment_method: 'transfer', account_last5: '', note: '', total: '' });
const amounts = reactive({});
// Default: the oldest contract that has something owed gets its full balance.
const firstOwing = payable.value.find((c) => c.owed > 0);
payable.value.forEach((c) => { amounts[c.id] = c === firstOwing ? String(c.owed) : ''; });

const view = ref('form');
const submitting = ref(false);
const submitError = ref('');
const results = ref([]);
const entryBody = ref(null);
const key = newKey(); // one key per opened form

const num = (v) => (v === '' || v == null ? 0 : Number(v));
const errors = computed(() => Object.fromEntries(payable.value.map((c) => {
  const n = num(amounts[c.id]);
  if (!Number.isFinite(n) || n < 0 || !Number.isInteger(n)) return [c.id, '請填 0 以上的整數'];
  if (c.owed > 0 && n > c.owed) return [c.id, `超過這份合約未繳的 ${money(c.owed)}，請改成 ${c.owed.toLocaleString('zh-TW')} 以下`];
  return [c.id, ''];
}).filter(([, e]) => e)));
const total = computed(() => payable.value.reduce((t, c) => t + (errors.value[c.id] ? 0 : num(amounts[c.id])), 0));

// 實收總額 redistributes oldest-first; anything above the combined balance is refused (D19).
const totalError = ref('');
function onTotalInput(v) {
  form.total = v;
  applyTotal();
}
function applyTotal() {
  totalError.value = '';
  if (form.total === '' || form.total == null) return;
  let left = num(form.total);
  for (const c of payable.value) {
    const take = c.owed > 0 ? Math.min(c.owed, left) : 0;
    amounts[c.id] = take > 0 ? String(take) : '';
    left -= take;
  }
  if (left > 0) {
    const all = payable.value.reduce((t, c) => t + c.owed, 0);
    totalError.value = `超過全部合約未繳的合計 ${money(all)}，請改成 ${all.toLocaleString('zh-TW')} 以下`;
  }
}

const canSubmit = computed(() => !submitting.value && !!form.payment_date && form.payment_date <= today
  && total.value > 0 && !Object.keys(errors.value).length && !totalError.value);

function buildEntries(ids) {
  return payable.value.filter((c) => (!ids || ids.includes(c.id)) && num(amounts[c.id]) > 0).map((c) => ({
    student_class_id: c.id,
    amount: num(amounts[c.id]),
    ...(c.invoice_id ? { invoice_id: c.invoice_id } : { expected_unbilled_amount: num(c.owed) }),
    ...(form.payment_method === 'transfer' && form.account_last5 ? { account_last5: form.account_last5 } : {}),
  }));
}

const reasonOf = (r) => (r.http_status < 300 ? '已登記，還沒入帳。請到這份合約按「確認入帳」' // a server that did not post it
  : r.code === 'pending_report_exists'
  ? '已有待確認入帳的回報，請先確認或退回'
  : humanizeApiErrorMessage(r.message || '登記失敗'));

async function send(entries) {
  submitting.value = true;
  submitError.value = '';
  try {
    entryBody.value = {
      payment_date: form.payment_date,
      payment_method: form.payment_method,
      ...(form.note.trim() ? { note: form.note.trim() } : {}),
      entries,
      // #6124 item 2: the server records and posts each contract; the key makes a resend of this form safe.
      post: true,
      idempotency_key: key,
    };
    const res = await recordPaymentBatch(entryBody.value);
    const list = Array.isArray(res.data?.results) ? res.data.results : null;
    if (!res.ok && !list) { submitError.value = res.message || '登記失敗，請稍後再試'; return false; }
    const byClass = new Map((list || []).map((r) => [Number(r.student_class_id), r]));
    const next = entries.map((e) => {
      const c = payable.value.find((x) => x.id === e.student_class_id);
      const r = byClass.get(Number(e.student_class_id));
      const ok = Boolean(r) && r.http_status < 300 && r.status === 'confirmed';
      return { id: e.student_class_id, subject: c?.subject || '課程', amount: e.amount, ok, message: ok ? '' : reasonOf(r || {}), report_id: ok ? r.report_id : null };
    });
    // keep earlier successes when retrying only the failed rows
    const kept = results.value.filter((r) => r.ok && !next.some((n) => n.id === r.id));
    results.value = [...kept, ...next];
    view.value = 'result';
    // A plain callback, not emit(): Vue drops emits from an unmounted component, and the drawer may have closed meanwhile.
    if (next.some((r) => r.ok)) props.onConfirmed?.();
    return true;
  } catch {
    submitError.value = '連線失敗，請稍後再試';
    return false;
  } finally {
    submitting.value = false;
  }
}

function submit() {
  if (!canSubmit.value) return;
  results.value = [];
  return send(buildEntries());
}
function retryFailed() {
  const ids = results.value.filter((r) => !r.ok).map((r) => r.id);
  return send(buildEntries(ids));
}

const accepted = computed(() => results.value.filter((r) => r.ok).length);
const failed = computed(() => results.value.filter((r) => !r.ok));
const verdict = computed(() => {
  if (!failed.value.length) return `已收 ${accepted.value} 份合約。`;
  if (!accepted.value) return '都沒有登記成功，沒有任何金額被記下。';
  return `只有部分成功：${accepted.value} 份已收、${failed.value.length} 份沒有登記。`;
});
</script>
