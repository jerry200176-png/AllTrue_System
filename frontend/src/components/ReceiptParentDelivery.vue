<template>
  <div class="tw:flex tw:min-w-0 tw:max-w-full tw:flex-wrap tw:items-center tw:gap-2 tw:print:hidden"
    :class="{ 'tw:basis-full': message }">
    <Button type="button" :class="[control.row, 'tw:max-w-full tw:h-auto tw:min-h-11 tw:whitespace-normal tw:max-sm:px-2']"
      data-testid="receipt-send-line" :disabled="sending || !!message" :aria-busy="sending"
      :aria-describedby="message ? statusId : undefined" @click="confirming = true">
      <Send aria-hidden="true" class="tw:size-4 tw:max-sm:hidden" />
      {{ sending ? '傳送中…' : '傳收據給家長' }}
    </Button>
    <p :id="statusId" role="status" class="tw:m-0 tw:min-w-0 tw:text-tpl-body tw:tabular-nums tw:[overflow-wrap:anywhere] tw:empty:hidden tw:max-sm:order-last tw:max-sm:basis-full tw:sm:flex-1"
      :class="result?.success ? toneText.success : toneText.warning">{{ message }}</p>
    <Button v-if="!sending && (blocked || result?.refresh)" type="button" variant="outline"
      :class="[control.row, 'tw:max-sm:px-2']" data-testid="receipt-send-refresh" @click="$emit('refresh')">重新載入收據</Button>
    <ConfirmDialog v-model:open="confirming" title="傳收據給家長？" confirm-label="確認傳送"
      :description="description" @confirm="send" />
  </div>
</template>

<script>
// A modal can close and reopen while the same report is still being sent.
import { reactive } from 'vue';
const pending = reactive(new Set());
</script>

<script setup>
import { computed, onDeactivated, ref, useId } from 'vue';
import { Send } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { control, toneText } from '@/components/ui/page';
import ConfirmDialog from './app-overlay/ConfirmDialog.vue';
import { usePageLifetime } from '../composables/usePageLifetime.js';
import { authedFetch } from '../lib/authedFetch.js';
import { readStoredSession } from '../lib/authSessionIdentity.js';
import { formatAmount } from '../lib/billingDocumentView.js';
import { paymentReportReceiptUrl } from '../lib/paymentReportReceipt.js';

const props = defineProps({
  receipt: { type: Object, required: true },
  delivery: { type: Object, required: true },
});
defineEmits(['refresh']);

const visit = usePageLifetime();
const statusId = useId();
const confirming = ref(false);
onDeactivated(() => { confirming.value = false; });
const reportId = props.receipt.report_id;
const sending = computed(() => pending.has(reportId));
const result = ref(sending.value ? { message: '請重新載入收據，確認上次傳送狀態。', refresh: true } : null);
const blocked = computed(() => {
  const { eligible, recipient_count: count, snapshot, message, channels } = props.delivery;
  if (channels && (![channels.telegram, channels.line].every(n => Number.isSafeInteger(n) && n >= 0)
    || channels.telegram + channels.line !== count)) return '收件人數異常，請重新載入收據。';
  if (eligible !== true || !Number.isSafeInteger(count) || count < 1 || typeof snapshot !== 'string' || !snapshot.trim()) {
    return message || '目前無法傳送，請重新載入收據。';
  }
  return '';
});
const message = computed(() => sending.value ? '' : blocked.value || result.value?.message);
const description = computed(() => {
  const amount = formatAmount(props.receipt.content_snapshot.total_amount);
  const { recipient_count: count, channels } = props.delivery;
  const { telegram, line } = channels ?? { line: count };
  const recipients = [telegram && `Telegram ${telegram} 位`, line && `LINE ${line} 位`].filter(Boolean).join('、');
  return `將電子收據 ${props.receipt.receipt_number} 傳給 ${count} 位已驗證家長（${recipients}）。\n收據包含本次實收 ${amount} 和上課日期、時間，不含內部備註或照片。傳送後無法收回。`;
});

const unknown = '無法確認傳送結果，請先向家長核對，請勿重複傳送。';
function outcome(resp, body) {
  if (!resp.ok) {
    if (body.code === 'delivery_unknown' || (resp.status >= 500 && body.code !== 'delivery_unavailable')) return { message: unknown };
    return { message: body.message || '無法傳送，請重新載入收據。', refresh: true };
  }
  const { sent, total, uncertain } = body;
  if (total !== props.delivery.recipient_count || !Number.isSafeInteger(sent) || sent < 0 || sent > total
    || !Number.isSafeInteger(uncertain) || uncertain < 0 || sent + uncertain > total) return { message: unknown };
  const delivered = `已傳給 ${sent} 位家長`;
  if (uncertain) {
    const skipped = total - sent - uncertain;
    const failed = skipped ? `${skipped} 位未送出、` : '';
    return { message: `${delivered}，另有 ${failed}${uncertain} 位結果不明。請勿重複傳送。` };
  }
  if (sent < total) return { message: `${delivered}，另有 ${total - sent} 位未送出。請先核對，避免重複傳送。` };
  return { message: delivered + '。', success: true };
}

async function send() {
  if (sending.value || message.value || !visit.active) return;
  const token = readStoredSession()?.access_token;
  if (!token) { result.value = { message: '請先登入。' }; return; }
  pending.add(reportId);
  try {
    const resp = await authedFetch(`${paymentReportReceiptUrl(reportId)}/send-to-parents`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ snapshot: props.delivery.snapshot }),
    }, token, () => visit.active);
    const body = await resp.json();
    if (visit.active) result.value = outcome(resp, body);
  } catch {
    if (visit.active) result.value = { message: unknown };
  } finally {
    pending.delete(reportId);
  }
}
</script>
