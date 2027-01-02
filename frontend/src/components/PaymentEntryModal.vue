<template>
  <Dialog :open="show" @update:open="(isOpen) => { if (!isOpen) requestClose(); }">
    <component
      :is="sheet ? SheetContent : DialogContent"
      v-bind="shellProps"
      data-testid="payment-entry"
      :class="sheet
        ? 'tw:w-full tw:gap-0 tw:p-0 tw:sm:max-w-md'
        : 'tw:max-h-[90dvh] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0 tw:sm:max-w-md'"
    >
      <form class="tw:contents" @submit.prevent="submit">
        <DialogHeader class="tw:p-6 tw:pr-14 tw:pb-4 tw:text-left">
          <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">{{ sheet ? formTitle : '登記收款' }}</DialogTitle>
          <DialogDescription class="tw:text-tpl-body tw:text-tpl-secondary"><span class="tw:font-semibold tw:whitespace-nowrap tw:text-foreground">{{ row?.student_name }}</span>・<span class="tw:inline-block">{{ row?.subject }}</span></DialogDescription>
        </DialogHeader>

        <div class="tw:flex tw:min-h-0 tw:flex-1 tw:flex-col tw:gap-4 tw:overflow-y-auto tw:px-6 tw:pb-4 tw:text-tpl-body">
          <dl class="pe-info tw:m-0 tw:divide-y tw:divide-border tw:rounded-2xl tw:border tw:border-solid tw:border-border">
            <template v-if="monthlyQuote">
              <div :class="factClass"><dt :class="factLabel">期別</dt><dd :class="factValue">{{ monthlyQuote.period }}</dd></div>
              <div v-if="monthlyQuote.amount !== null" :class="factClass"><dt :class="factLabel">送出時應收</dt><dd :class="factValue">NT$ {{ monthlyQuote.amount.toLocaleString('zh-TW') }}</dd></div>
            </template>
            <template v-else>
              <div v-if="row?.billing_period" :class="factClass"><dt :class="factLabel">期別</dt><dd :class="factValue">{{ row.billing_period }}<small v-if="periodRange" class="pe-period-range tw:ml-1 tw:inline-block tw:whitespace-nowrap tw:text-tpl-body tw:font-normal tw:text-tpl-secondary">（{{ periodRange }}）</small></dd></div>
              <div v-if="row?.payable_status !== 'unbilled'" :class="factClass"><dt :class="factLabel">{{ row?.payable_status === 'invoiced' ? '帳單應繳' : '應繳' }}</dt><dd :class="factValue">NT$ {{ Number(row?.payable_amount ?? 0).toLocaleString('zh-TW') }}</dd></div>
              <div v-else :class="factClass"><dt :class="factLabel">應繳</dt><dd :class="[factValue, 'tw:text-[var(--ds-warning-text)]']">還沒開帳單</dd></div>
              <div v-if="row?.estimated_amount != null" :class="factClass"><dt :class="factLabel">估算</dt><dd :class="[factValue, 'tw:font-normal tw:text-tpl-secondary']">NT$ {{ Number(row.estimated_amount).toLocaleString('zh-TW') }}</dd></div>
            </template>
          </dl>

          <div :class="fieldClass">
            <Label for="pe-date" :class="labelClass">繳費日期 <span class="tw:text-[var(--ds-danger-text)]" aria-hidden="true">*</span></Label>
            <Input id="pe-date" v-model="form.payment_date" type="date" required :max="today" :class="inputClass" />
          </div>

          <fieldset :class="[fieldClass, 'tw:m-0 tw:min-w-0 tw:border-0 tw:p-0']">
            <legend :class="[labelClass, 'tw:mb-2 tw:p-0']">繳費方式 <span class="tw:text-[var(--ds-danger-text)]" aria-hidden="true">*</span></legend>
            <div class="tw:grid tw:grid-cols-2 tw:gap-2">
              <label :class="[methodClass, form.payment_method === 'transfer' ? 'tw:border-foreground tw:bg-secondary tw:font-semibold' : 'tw:border-border']">
                <input v-model="form.payment_method" type="radio" value="transfer" class="tw:sr-only" />
                <Landmark aria-hidden="true" class="tw:size-5" />匯款
              </label>
              <label :class="[methodClass, form.payment_method === 'cash' ? 'tw:border-foreground tw:bg-secondary tw:font-semibold' : 'tw:border-border']">
                <input v-model="form.payment_method" type="radio" value="cash" class="tw:sr-only" />
                <Banknote aria-hidden="true" class="tw:size-5" />現金
              </label>
            </div>
          </fieldset>

          <div v-if="form.payment_method === 'transfer'" :class="fieldClass">
            <Label for="pe-last5" :class="labelClass">帳號後5碼（選填）</Label>
            <Input id="pe-last5" v-model="form.account_last5" type="text" maxlength="5" inputmode="numeric" pattern="[0-9]*" placeholder="例如 45688" autocomplete="off" :class="[inputClass, 'tw:tabular-nums']" />
          </div>

          <div :class="fieldClass">
            <Label for="pe-amount" :class="labelClass">繳費金額 <span class="tw:text-[var(--ds-danger-text)]" aria-hidden="true">*</span></Label>
            <div class="tw:relative">
              <span class="tw:pointer-events-none tw:absolute tw:top-1/2 tw:left-3 tw:-translate-y-1/2 tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary" aria-hidden="true">NT$</span>
              <Input id="pe-amount" v-model.number="form.amount" type="number" required min="0" max="999999" step="1" :class="[inputClass, 'tw:pl-14 tw:tabular-nums']" />
            </div>
            <Alert v-if="receiptMismatch" tone="warning" class="tw:text-tpl-body" data-testid="pe-amount-mismatch">
              <p class="tw:m-0 tw:text-pretty">{{ receiptMismatch }}</p>
              <label :class="checkClass">
                <input v-model="amountAcknowledged" type="checkbox" :class="checkboxClass" data-testid="pe-amount-ack" />
                {{ monthlyQuote ? '我已核對這筆付款的月份' : '我已核對本次登記金額' }}
              </label>
            </Alert>
            <label v-if="isZeroCharge && !legacyBackfill" :class="checkClass">
              <input v-model="form.free_gift" type="checkbox" :class="checkboxClass" data-testid="pe-free-gift" />
              <span class="tw:text-pretty">這期是「{{ FREE_GIFT_LABEL }}」：登錄一張 NT$ 0 帳單（不是收款）</span>
            </label>
            <p v-if="legacyNoObligation" :class="hintClass" data-testid="pe-legacy-zero-hint">{{ LEGACY_ZERO_FEE_HELP }}</p>
            <p v-if="isZeroCharge && !legacyBackfill" :class="hintClass">沒填費用不算免費。免費才勾，要收費請先到課程管理設定。</p>
          </div>

          <Alert tone="info" class="tw:text-tpl-body" data-testid="pe-workflow-hint">
            <span v-if="legacyBackfill" class="tw:text-pretty" data-testid="pe-legacy-hint">送出即入帳，不需要再確認：會建立已確認的收款紀錄（沒有帳單時一併開帳單）。收齊時維持已收；少於帳單未收額時，剩下的會列為未繳。</span>
            <span v-else-if="form.free_gift" class="tw:text-pretty">送出後直接留下一張 NT$ 0「{{ FREE_GIFT_LABEL }}」帳單，不是收款，不需要確認入帳。</span>
            <span v-else>送出就算已收。</span>
          </Alert>

          <div :class="fieldClass">
            <Label for="pe-note" :class="labelClass">備註（選填）</Label>
            <Textarea id="pe-note" v-model="form.note" :rows="2" placeholder="選填…" class="tw:bg-background tw:text-tpl-body tw:md:text-tpl-body" />
          </div>

          <Alert v-if="submitError" tone="danger" class="pe-error tw:text-tpl-body">{{ submitError }}</Alert>
          <Button v-if="correctableInvoiceId" type="button" variant="outline" :class="[control.row, 'tw:self-start']" data-testid="pe-correct-bill" @click="correctOpen = true">更正帳單</Button>
        </div>

        <DialogFooter class="pe-actions tw:flex-row tw:flex-wrap tw:border-t tw:bg-background tw:p-4 tw:pb-[calc(1rem+env(safe-area-inset-bottom,0px))] tw:sm:px-6">
          <Button type="button" variant="outline" :class="[control.page, 'tw:min-w-0 tw:flex-1 tw:sm:flex-none']" :disabled="submitting" @click="requestClose">取消</Button>
          <Button v-if="nextOffer && !legacyBackfill" type="button" variant="outline" :class="[control.page, 'tw:min-w-0 tw:flex-2 tw:sm:flex-none']" :disabled="saveDisabled" data-testid="pe-save-next" @click="submit(true)">儲存並看下一筆未繳</Button>
          <Button type="submit" :class="[control.page, 'tw:order-first tw:basis-full tw:sm:order-none tw:sm:basis-auto']" :disabled="saveDisabled" :aria-busy="submitting || undefined">
            {{ submitting ? '處理中…' : (form.free_gift ? `登錄${FREE_GIFT_LABEL}帳單` : '登記收款') }}
          </Button>
        </DialogFooter>
      </form>
    </component>
  </Dialog>
  <BillCorrectionDialog :open="correctOpen" :invoice-id="correctableInvoiceId" @update:open="(o) => { correctOpen = o; }" @corrected="onBillCorrected" @changed="emit('conflict', {})" />
</template>

<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { ref, reactive, watch, computed } from 'vue';
import { Banknote, Landmark } from '@lucide/vue';
import BillCorrectionDialog from './BillCorrectionDialog.vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SheetContent } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { control } from '@/components/ui/page';
import { captureRequestScope } from '../lib/requestScope.js';
import { backfillLegacyPayment, newKey, recordPayment } from '../lib/paymentActions.js';
import { FREE_GIFT_LABEL, REPORT_STATUS_LABELS } from '../lib/courseMoneyState.js';

const props = defineProps({
  show: { type: Boolean, default: false },
  row: { type: Object, default: null },
  // 'legacy-backfill' (Founder GO 2026-10-21): 已收過，補登收款 for a course flagged paid with no payment record.
  // Same form; the server records and confirms in one step (director-record legacy_flag_backfill).
  mode: { type: String, default: 'record' },
  // 'right' renders the same form in AtDialog's right-side sheet (the list stays visible); default is the centered modal.
  placement: { type: String, default: 'center' },
  // Billing v3: offer 「儲存並看下一筆未繳」 beside 登記收款 (Teachworks Charge & View Next Unpaid). The owner decides what "next" is.
  nextOffer: { type: Boolean, default: false },
});
const sheet = computed(() => props.placement === 'right');
// 'right' docks the form as a side sheet; the default is the centred dialog. Both share one body and the same focus trap, Esc and scroll lock.
const shellProps = computed(() => (sheet.value ? { side: 'right', closeButtonAttrs: { class: 'tw:min-h-0 tw:border-0 tw:bg-transparent tw:p-3.5 tw:-m-3.5 tw:shadow-none' } } : {}));
const factClass = 'tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-4 tw:gap-y-1 tw:px-4 tw:py-3';
const factLabel = 'tw:text-tpl-body tw:text-tpl-secondary';
const factValue = 'tw:m-0 tw:text-right tw:font-semibold tw:tabular-nums';
const fieldClass = 'tw:grid tw:gap-2';
const labelClass = 'tw:text-tpl-body tw:font-semibold tw:text-foreground';
const inputClass = 'tw:h-11 tw:bg-background tw:text-tpl-body tw:md:text-tpl-body';
const methodClass = 'tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:justify-center tw:gap-2 tw:rounded-full tw:border tw:border-solid tw:px-4 tw:text-tpl-body tw:text-foreground tw:has-[:focus-visible]:ring-3 tw:has-[:focus-visible]:ring-ring/50';
const checkClass = 'tw:mt-2 tw:flex tw:min-h-11 tw:cursor-pointer tw:items-start tw:gap-2 tw:text-tpl-body';
const checkboxClass = 'tw:mt-0.5 tw:size-5 tw:shrink-0 tw:accent-foreground';
const hintClass = 'tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty';
const LEGACY_ZERO_FEE_HELP = '這門課費用是 0，無須繳費，不需要補登收款，也不需要改成未繳。若這門課其實要收費，請先到課程管理設定費用，再回來補登。';
const BILLING_MONTH = /^\d{4}-(0[1-9]|1[0-2])$/;
const periodRange = computed(() => (props.row?.billing_period_start && props.row?.billing_period_end ? `${props.row.billing_period_start.replaceAll("-", "/")}–${props.row.billing_period_end.replaceAll("-", "/")}` : ""));
const legacyBackfill = computed(() => props.mode === 'legacy-backfill');
const formTitle = computed(() => (legacyBackfill.value ? '補登收款' : '登記收款'));
// One key per opened form, kept across failed submits: a retry after a lost response replays instead of paying twice.
const idempotencyKey = ref('');

const emit = defineEmits(['close', 'confirmed', 'pending', 'conflict']);

// Esc, backdrop, ×, 取消 and the page leaving all go through here: a save in flight is never abandoned (its result must reach the list).
function requestClose() { if (!submitting.value) emit('close'); }

const today = computed(() => ymdInTaipei());

const form = reactive({
  payment_date: '',
  payment_method: 'transfer',
  account_last5: '',
  amount: 0,
  note: '',
  free_gift: false,
});

const submitting = ref(false);
const submitError = ref('');
const monthlyQuote = ref(null);
const targetInvoiceId = computed(() => props.row?.payable_invoice_id ?? props.row?.invoice_id);
const saveDisabled = computed(() => {
  const quote = monthlyQuote.value;
  if (submitting.value || !quote) return submitting.value;
  if (quote.amount === null) return true;
  return quote.amount === 0 ? !form.free_gift : Number(form.amount) !== quote.amount;
});
watch([() => props.show, () => props.row?.id, targetInvoiceId, () => props.mode, () => form.payment_date], () => {
  if (!monthlyQuote.value) return;
  monthlyQuote.value = null;
  submitError.value = '';
});
const correctableInvoiceId = ref(null); // the refusal's pointer to the bill a director may correct (只有開放更正的分校才會有)
const correctOpen = ref(false);
function onBillCorrected() {
  correctableInvoiceId.value = null;
  submitError.value = '';
  emit('conflict', {}); // the parent rereads the authoritative ledger
  emit('close'); // the form still points at the voided bill: the director reopens it on the replacement
}
const isZeroCharge = computed(() => Number(props.row?.charge ?? 0) === 0);
// Zero charge or missing rate metadata alone cannot establish that a contract has no payment obligation.
const legacyNoObligation = computed(() => legacyBackfill.value && isZeroCharge.value
  && props.row?.current_contract_rate_positive === false
  && Number(props.row?.payable_outstanding ?? props.row?.payable_amount ?? props.row?.estimated_amount ?? 0) <= 0);

// Compare only amounts the current row actually supplies; an absent amount is not NT$0.
const amountComparison = computed(() => {
  const unbilled = props.row?.payable_status === 'unbilled';
  const raw = unbilled
    ? (props.row?.estimated_amount ?? props.row?.payable_outstanding ?? props.row?.payable_amount)
    : (props.row?.payable_outstanding ?? props.row?.payable_amount);
  if (!['number', 'string'].includes(typeof raw) || String(raw).trim() === '') return null;
  const amount = Number(raw);
  return Number.isFinite(amount) && amount >= 0 ? { amount, unbilled } : null;
});
const amountAcknowledged = ref(false);
const receiptMismatch = computed(() => {
  const entered = Number(form.amount);
  const quote = monthlyQuote.value;
  if (quote) {
    if (quote.amount === 0 || entered !== quote.amount || !quote.previousPeriod || quote.previousPeriod === quote.period) return '';
    return `應收期別從 ${quote.previousPeriod} 更新為 ${quote.period}，請核對這筆付款的月份。`;
  }
  const comparison = amountComparison.value;
  if (!comparison || form.amount === '' || form.amount == null || !Number.isFinite(entered)
    || entered <= 0 || entered === comparison.amount) return '';
  const money = value => `NT$ ${Number(value).toLocaleString('zh-TW')}`;
  const label = comparison.unbilled ? '目前估算（還沒開帳單）' : '帳單未收餘額';
  const difference = entered - comparison.amount;
  const consequence = comparison.unbilled
    ? '估算不是已開帳單，請核對本期費用與本次登記金額。'
    : difference < 0 ? '若這是部分收款，剩餘金額仍會列為未繳。'
    : '請核對帳單與本次登記金額；帳單有誤請走帳務更正，系統仍會檢查金額。';
  return `本次輸入 ${money(entered)}，${label} ${money(comparison.amount)}，${difference < 0 ? '少' : '多'} ${money(Math.abs(difference))}。${consequence}請勿為了讓金額相同而改小實收金額。`;
});
watch([
  () => props.show,
  () => props.row?.id,
  targetInvoiceId,
  () => props.mode,
  () => form.amount,
  () => amountComparison.value?.amount,
  () => amountComparison.value?.unbilled,
], () => { amountAcknowledged.value = false; }, { flush: 'sync' });

watch(() => props.show, (val) => {
  if (val && props.row) {
    form.payment_date = today.value;
    form.payment_method = 'transfer';
    form.account_last5 = '';
    // 補登收款 with no bill yet prefills the contract amount (editable); the server caps it by any open bill.
    form.amount = legacyBackfill.value && props.row.payable_status === 'unbilled'
      ? (Number(props.row.charge) || '')
      : props.row.payable_status === 'unbilled'
      ? ''
      : (props.row.payable_outstanding ?? props.row.payable_amount ?? '');
    form.note = '';
    form.free_gift = false;
    submitError.value = '';
    correctableInvoiceId.value = null;
    idempotencyKey.value = newKey(); // one key per opened form: a resend of the same press cannot record twice
  }
});


// The server may have received the money even if the UI has already moved to another bill.
let formVersion = 0;
watch([() => props.show, () => props.row?.id, targetInvoiceId, () => props.mode], () => { formVersion++; }, { flush: 'sync' });

async function submit(andNext = false) {
  if (saveDisabled.value) return;
  andNext = andNext === true; // the form's submit event also lands here
  submitError.value = '';
  correctableInvoiceId.value = null;

  const amount = Number(form.amount);
  if (!form.payment_date || form.amount === '' || form.amount == null || !Number.isFinite(amount) || amount < 0) {
    submitError.value = '請填寫繳費日期與金額，金額不可小於 0';
    return;
  }
  // #3875: NT$0 is never a report on a course that charges; only free courses settle at 0.
  if (amount === 0 && !isZeroCharge.value) {
    submitError.value = '金額要大於 0。';
    return;
  }
  // #3991 (Founder 2026-10-13): a missing or 0 fee is never free by itself; NT$0 needs the explicit 免費／贈送 mark.
  // in-app #511: 補登 cannot take NT$0 or 免費／贈送 (the server refuses both), so say what to do instead of asking for a hidden box.
  if (amount === 0 && legacyBackfill.value) {
    submitError.value = legacyNoObligation.value ? LEGACY_ZERO_FEE_HELP : '金額要大於 0，請填實際收到的金額。';
    return;
  }
  if (amount === 0 && !form.free_gift) {
    submitError.value = `金額為 0 時請勾選「${FREE_GIFT_LABEL}」；若這門課要收費，請先到課程管理設定費用。`;
    return;
  }
  if (form.free_gift && amount !== 0) {
    submitError.value = `勾選「${FREE_GIFT_LABEL}」時金額必須是 0。`;
    return;
  }

  if (receiptMismatch.value && !amountAcknowledged.value) {
    submitError.value = monthlyQuote.value
      ? '請先核對這筆付款的月份並勾選確認。'
      : '登記金額與目前顯示的金額不同，請先核對並勾選確認。';
    return;
  }

  const row = props.row;
  const version = formVersion;
  const sameOwner = captureRequestScope();
  const current = () => props.show && formVersion === version && sameOwner();
  submitting.value = true;
  try {
    const body = {
      student_class_id: row.id,
      payment_date: form.payment_date,
      payment_method: form.payment_method,
      amount,
    };
    if (form.free_gift) {
      body.free_gift = true;
    }
    // Pay the bill whose outstanding prefilled the amount (payable_invoice_id), not a display invoice_id (#3875, #3888).
    const invoiceId = targetInvoiceId.value;
    if (invoiceId) { // the backfill pays the bill shown too (#4367), so the server cannot pick another
      body.invoice_id = invoiceId;
    }
    const unbilledRecord = !invoiceId && !legacyBackfill.value && !form.free_gift && row.payable_status === 'unbilled';
    if (unbilledRecord && Number.isInteger(amountComparison.value?.amount)) {
      body.expected_unbilled_amount = amountComparison.value.amount;
    }
    const shownPeriod = monthlyQuote.value?.period ?? row.billing_period;
    if (unbilledRecord && BILLING_MONTH.test(shownPeriod)) {
      body.billing_period = shownPeriod;
    }
    if (form.payment_method === 'transfer' && form.account_last5) {
      body.account_last5 = form.account_last5;
    }
    if (form.note.trim()) {
      body.note = form.note.trim();
    }

    // #6124 item 2 (Founder 2026-12-09): the director's own record is posted by the server in the same request.
    const res = legacyBackfill.value
      ? await backfillLegacyPayment({ ...body, idempotency_key: idempotencyKey.value })
      : await recordPayment(form.free_gift ? body : { ...body, post: true, idempotency_key: idempotencyKey.value });
    if (!current()) return;
    if (!res.ok) {
      if (unbilledRecord && ['monthly_amount_stale', 'monthly_period_changed'].includes(res.code)) {
        // The rejection is a quote for this attempt, which may have used a different payment date.
        if (props.show && props.row?.id === row.id && !targetInvoiceId.value && !legacyBackfill.value && form.payment_date === body.payment_date) {
          const { billing_period: period, expected_amount: expected } = res.data ?? {};
          if (BILLING_MONTH.test(period)) {
            const amount = Number.isInteger(expected) && expected >= 0 ? expected : null;
            monthlyQuote.value = { period, amount, previousPeriod: body.billing_period };
            amountAcknowledged.value = false;
          }
          submitError.value = res.message || '登錄失敗';
        }
        emit('conflict', res.data);
        return;
      }
      if (res.code === 'pending_report_exists') {
        submitError.value = `這門課已有${REPORT_STATUS_LABELS.pending}的回報。請先「確認入帳」或「退回」，再登記。`;
        // Refresh authoritative owner data without closing or resetting the entered amount.
        emit('conflict', res.data);
        return;
      }
      if (res.code === 'amount_exceeds_outstanding') {
        const expected = res.data?.expected_amount;
        const detail = expected != null && expected !== '' && Number.isFinite(Number(expected))
          ? `目前帳單未收餘額為 NT$${Number(expected).toLocaleString('zh-TW')}。`
          : (res.message ? `${res.message}。` : '');
        correctableInvoiceId.value = res.data?.correctable_invoice_id ?? null;
        submitError.value = `${detail}這筆金額超過帳單未收餘額。請先核對實收款項與應繳金額，不要為了送出而改小實收金額。帳單金額有誤，請先核對約定費用並走帳務更正流程；款項屬於其他帳單，請分別登記。尚未完成核對前，請勿確認入帳。`;
        emit('conflict', res.data);
        return;
      }
      throw new Error(res.message);
    }

    const result = res.data;
    emit('confirmed', andNext ? { ...result, save_and_next: true } : result);
  } catch (e) {
    if (current()) submitError.value = e.message || '登錄失敗';
  } finally {
    submitting.value = false;
  }
}
</script>
