<template>
  <Dialog :open="show" @update:open="(isOpen) => { if (!isOpen) $emit('close'); }">
    <DialogContent
      data-testid="receipt-modal-panel"
      aria-label="電子收據"
      class="receipt-modal tw:max-h-[90dvh] tw:flex tw:flex-col tw:gap-0 tw:overflow-hidden tw:p-0 tw:sm:max-w-2xl tw:print:max-h-none tw:print:overflow-visible"
      @open-auto-focus="focusPanel"
      @close-auto-focus="giveFocusBack"
    >
      <DialogHeader class="tw:p-6 tw:pr-14 tw:pb-4 tw:text-left">
        <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">電子收據</DialogTitle>
        <DialogDescription class="tw:sr-only">複製或下載的圖片與這裡看到的完全一樣</DialogDescription>
      </DialogHeader>

      <div class="tw:flex tw:min-h-0 tw:flex-1 tw:flex-col tw:gap-4 tw:overflow-y-auto tw:px-6 tw:pb-4 tw:text-tpl-body tw:print:overflow-visible">
        <div v-if="loading" class="receipt-loading tw:flex tw:flex-col tw:gap-3" role="status" aria-label="載入中">
          <Skeleton class="tw:h-16 tw:w-full tw:rounded-2xl" />
          <Skeleton class="tw:h-40 tw:w-full tw:rounded-2xl" />
          <Skeleton class="tw:h-24 tw:w-full tw:rounded-2xl" />
        </div>

        <Alert v-else-if="error" tone="danger" class="receipt-error">
          <p class="tw:m-0 tw:text-tpl-body">{{ error }}</p>
          <Button type="button" variant="outline" :class="[control.row, 'tw:mt-3']" data-testid="receipt-retry" @click="retry">再試一次</Button>
        </Alert>

        <template v-else-if="receipt">
          <!-- Backfill notice legacy -->
          <Alert v-if="receipt.is_backfilled" tone="warning" class="receipt-backfill-notice">
            <p class="tw:m-0 tw:text-tpl-body">此收據由系統依舊繳費記錄補建，原始付款方式與日期可能不精確。</p>
          </Alert>

          <!-- Billing mode changed since issue (#934) -->
          <Alert v-if="receipt.billing_mode_changed" tone="warning" class="receipt-backfill-notice">
            <p class="tw:m-0 tw:text-tpl-body">此課程計費模式已變更，此收據可能已被取代，請以最新繳費紀錄為準。</p>
          </Alert>

          <!-- Voided banner -->
          <Alert v-if="receipt.status === 'voided'" tone="danger" class="receipt-voided-banner">
            <p class="tw:m-0 tw:font-semibold tw:text-tpl-body">此收據已作廢</p>
            <p v-if="receipt.void_reason" class="tw:m-0 tw:mt-1 tw:text-tpl-body">原因：{{ receipt.void_reason }}</p>
            <p class="tw:m-0 tw:mt-1 tw:text-tpl-body">作廢時間：{{ formatDateTime(receipt.voided_at) }}</p>
          </Alert>

          <div v-if="receipt.status !== 'voided'" class="tw:shrink-0 tw:break-words tw:md:hidden tw:print:hidden" data-testid="receipt-mobile-summary">
            <div class="tw:text-tpl-secondary tw:text-muted-foreground">{{ doc.ref_label }}</div>
            <div class="tw:flex tw:flex-wrap tw:justify-between tw:gap-x-2 tw:text-tpl-body">
              <strong>{{ snapshot.student_name }}</strong>
              <strong>本次實收 {{ doc.total }}</strong>
            </div>
          </div>
          <ReceiptLessonList :key="receipt.report_id" :lessons="snapshot.session_dates || []" />
          <!-- Receipt document preview: exactly what the image export captures. -->
          <div class="tw:text-tpl-secondary tw:text-muted-foreground tw:md:hidden tw:print:hidden">左右滑動可核對完整收據</div>
          <div role="region" aria-label="收據原尺寸預覽" tabindex="0" class="receipt-preview-wrap tw:flex tw:shrink-0 tw:justify-start tw:overflow-x-auto tw:rounded-2xl tw:bg-muted tw:p-4" :class="{ 'tw:opacity-70': receipt.status === 'voided' }">
            <BillingDocument ref="docRef" :doc="doc" class="receipt-document" />
          </div>

          <div v-if="snapshot.course_lifecycle_label || snapshot.first_session_note" class="receipt-ops tw:rounded-xl tw:bg-muted tw:px-4 tw:py-3 tw:text-tpl-body tw:text-muted-foreground tw:print:hidden" aria-label="帳務說明">
            <p v-if="snapshot.course_lifecycle_label" class="tw:m-0">課程狀態：{{ snapshot.course_lifecycle_label }}</p>
            <p v-if="snapshot.first_session_note" class="tw:m-0 tw:mt-1 tw:first:mt-0">
              第一堂課：{{ snapshot.first_session_display || '—' }}
              · {{ snapshot.first_session_note }}
            </p>
          </div>
        </template>
      </div>

      <Alert v-if="copyState === 'error' && receipt" tone="danger" class="receipt-copy-error tw:mx-6 tw:mb-4 tw:w-auto" role="status" data-testid="receipt-action-error">
        <p class="tw:m-0 tw:text-tpl-body">{{ copyError }}</p>
      </Alert>

      <!-- Actions -->
      <DialogFooter v-if="receipt && !loading && !error" class="receipt-actions tw:border-t tw:bg-background tw:p-4 tw:sm:px-6 tw:print:hidden"
        :class="{ 'tw:flex-row tw:flex-wrap tw:shrink-0 tw:max-h-[calc(90dvh-11rem)] tw:overflow-y-auto tw:max-sm:p-2 tw:max-sm:[&>button]:grow': parentDelivery }">
        <ReceiptParentDelivery v-if="parentDelivery" :key="receipt.report_id" :receipt="receipt" :delivery="parentDelivery" @refresh="retry" />
        <Button v-if="laterLabel" type="button" variant="outline" :class="control.row" data-testid="receipt-later" @click="$emit('close')">{{ laterLabel }}</Button>
        <Button type="button" variant="outline" :class="control.row" @click="printReceipt">
          <Printer aria-hidden="true" class="tw:size-4" />
          列印
        </Button>
        <Button type="button" variant="outline" :class="control.row" data-testid="download-receipt-image" :disabled="copyState === 'copying'" @click="downloadReceiptImage">
          <Download aria-hidden="true" class="tw:size-4" />
          下載圖片
        </Button>
        <Button type="button" variant="outline" :class="control.row" data-testid="copy-receipt-text" :disabled="copyState === 'copying'" @click="copyReceiptText">
          <Copy aria-hidden="true" class="tw:size-4" />
          {{ copyState === 'copied-text' ? '已複製文字' : '複製文字' }}
        </Button>
        <Button type="button" :variant="parentDelivery ? 'outline' : 'default'" :class="control.row" data-testid="copy-receipt-image" :disabled="copyState === 'copying'" @click="copyReceiptImage">
          <ImageIcon aria-hidden="true" class="tw:size-4" />
          {{ copyState === 'copied-image' ? '已複製圖片' : '複製圖片' }}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>

<script setup>
import { ref, computed, watch, nextTick } from 'vue';
import { Copy, Download, Image as ImageIcon, Printer } from '@lucide/vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
  Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { control } from '@/components/ui/page';
import {
  adaptPaymentReportReceipt,
  buildReceiptCopyText,
  paymentReportReceiptUrl,
  parsePositiveReportId,
} from '../lib/paymentReportReceipt.js';
import { receiptImageBlob } from '../lib/receiptImage.js';
import { receiptView } from '../lib/billingDocumentView.js';
import BillingDocument from './BillingDocument.vue';
import ReceiptParentDelivery from './ReceiptParentDelivery.vue';
import ReceiptLessonList from './ReceiptLessonList.vue';
import { usePageLifetime } from '../composables/usePageLifetime.js';
import { trackedFetch } from '../lib/loadingBar';

const props = defineProps({
  show: Boolean,
  // Where focus goes on close when the element that opened the receipt is gone
  // (the ledger reloads its cards right after 確認入帳, #398/#405).
  returnFocusTo: { type: Object, default: null },
  reportId: { type: Number, default: null },
  // Optional dismiss label for a receipt opened right after 確認入帳 (e.g. 稍後再開); the receipt stays in 收款紀錄.
  laterLabel: { type: String, default: '' },
});
defineEmits(['close']);

const loading = ref(false);
const error = ref('');
const receipt = ref(null);
const parentDelivery = ref(null);
const visit = usePageLifetime();
const docRef = ref(null);
const copyState = ref('idle');
const copyError = ref('');

const snapshot = computed(() => receipt.value?.content_snapshot || {});
const doc = computed(() => (receipt.value ? receiptView(receipt.value) : null));

function formatDateTime(dt) {
  if (!dt) return '—';
  try { return new Date(dt).toLocaleString('zh-TW'); } catch { return dt; }
}
function getToken() {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  return session?.access_token;
}

async function parseError(resp) {
  const body = await resp.json().catch(() => ({}));
  if (body.message) return new Error(body.message);
  if (resp.status === 403) return new Error('沒有權限查看此收據（可能跨分校）');
  if (resp.status === 404) return new Error('找不到這筆核帳紀錄，無法產生收據');
  if (resp.status === 422) return new Error('尚未核帳確認，無法產生收據');
  return new Error(`載入收據失敗（${resp.status}）`);
}

/** Hotfix (#1197): only GET payment-reports/{id}/receipt — never /api/v1/receipts*. */
async function loadReceipt(isCurrent, signal) {
  loading.value = true;
  error.value = '';
  receipt.value = null;
  const token = getToken();
  if (!token) { error.value = '請先登入'; loading.value = false; return; }

  const reportId = parsePositiveReportId(props.reportId);
  if (reportId == null) {
    error.value = '缺少核帳紀錄編號，無法開啟收據';
    loading.value = false;
    return;
  }

  try {
    const resp = await trackedFetch(paymentReportReceiptUrl(reportId), {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
      signal,
    });
    if (!isCurrent()) return;
    if (!resp.ok) throw await parseError(resp);
    const body = await resp.json();
    if (isCurrent()) {
      receipt.value = adaptPaymentReportReceipt(body, reportId);
      parentDelivery.value = body?.parent_delivery ?? null;
    }
  } catch (e) {
    if (isCurrent()) error.value = e.message || '載入收據失敗';
  } finally {
    if (isCurrent()) loading.value = false;
  }
}

function printReceipt() {
  if (!docRef.value) return;
  window.print();
}

async function copyReceiptImage() {
  if (!receipt.value) return;
  copyState.value = 'copying';
  copyError.value = '';
  try {
    if (typeof navigator.clipboard?.write !== 'function' || typeof window.ClipboardItem !== 'function') {
      throw new Error('image_clipboard_unsupported');
    }
    const blob = await receiptImageBlob({ source: docRef.value?.$el });
    await navigator.clipboard.write([new window.ClipboardItem({ 'image/png': blob })]);
    copyState.value = 'copied-image';
  } catch (error) {
    copyState.value = 'error';
    copyError.value = error.message === 'image_clipboard_unsupported'
      ? '此瀏覽器不支援直接複製圖片，請按「下載圖片」後再傳給家長。'
      : '複製圖片失敗，請按「下載圖片」後再傳給家長。';
  }
}

async function copyReceiptText() {
  if (!receipt.value) return;
  copyState.value = 'copying';
  copyError.value = '';
  const text = buildReceiptCopyText(snapshot.value, receipt.value.receipt_number);
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(text);
    } else {
      const textarea = document.createElement('textarea');
      textarea.value = text;
      textarea.setAttribute('readonly', '');
      textarea.style.position = 'fixed';
      textarea.style.opacity = '0';
      document.body.appendChild(textarea);
      textarea.select();
      if (!document.execCommand('copy')) throw new Error('copy_failed');
      textarea.remove();
    }
    copyState.value = 'copied-text';
  } catch {
    copyState.value = 'error';
    copyError.value = '複製文字失敗，請改用列印或手動選取收據內容。';
  }
}

async function downloadReceiptImage() {
  if (!receipt.value) return;
  copyState.value = 'copying';
  copyError.value = '';
  try {
    const blob = await receiptImageBlob({ source: docRef.value?.$el });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `電子收據-${receipt.value.receipt_number || 'receipt'}.png`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    copyState.value = 'downloaded';
  } catch {
    copyState.value = 'error';
    copyError.value = '下載圖片失敗，請改用列印或手動截圖。';
  }
}

// The receipt can open on top of another overlay (the ledger, #398/#405): take focus, keep Tab inside (Reka),
// close only this dialog on Escape, and give focus back when it closes.
let returnFocusEl = null;
let panelEl = null;
watch(() => props.show, (visible) => {
  if (visible) returnFocusEl = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;
}, { immediate: true });
function focusPanel(event) {
  event.preventDefault();
  panelEl = event.target;
  nextTick(() => event.target?.focus?.());
}
function giveFocusBack(event) {
  event.preventDefault();
  const opener = returnFocusEl;
  returnFocusEl = null;
  const target = opener && opener.isConnected ? opener : props.returnFocusTo;
  if (target && target.isConnected && typeof target.focus === 'function') target.focus();
}

// 再試一次 re-runs the same load through the watcher below.
const retryKey = ref(0);
// The retry button unmounts while loading; keep keyboard focus inside the dialog.
function retry() { retryKey.value += 1; nextTick(() => panelEl?.focus?.()); }

watch(() => [props.show, props.reportId, retryKey.value], async ([visible, reportId], _previous, onCleanup) => {
  let current = true;
  // Abort cannot invalidate a body already being parsed; cleanup also retires this selection.
  const controller = new AbortController();
  onCleanup(() => { current = false; controller.abort(); });
  parentDelivery.value = null;
  if (!visible) { receipt.value = null; loading.value = false; return; }
  const isCurrent = () => current && props.show && props.reportId === reportId && visit.active;
  copyState.value = 'idle';
  copyError.value = '';
  await loadReceipt(isCurrent, controller.signal);
}, { immediate: true });
</script>
