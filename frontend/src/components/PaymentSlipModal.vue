<template>
  <Dialog :open="show && active" @update:open="(isOpen) => { if (!isOpen) $emit('close'); }">
    <DialogContent
      data-testid="slip-modal-panel"
      aria-label="繳費單"
      class="tw:max-h-[90dvh] tw:flex tw:flex-col tw:gap-0 tw:overflow-y-auto tw:p-0 tw:sm:max-w-2xl tw:max-sm:[&_.slip-preview-wrap]:p-0"
      @open-auto-focus="focusPanel"
      @close-auto-focus="giveFocusBack"
    >
      <DialogHeader class="tw:p-4 tw:pr-12 tw:pb-3 tw:text-left tw:sm:p-6 tw:sm:pr-14 tw:sm:pb-4">
        <DialogTitle class="tw:text-tpl-list tw:font-bold tw:text-balance">繳費單預覽</DialogTitle>
        <DialogDescription class="tw:sr-only">下載的圖片與這裡看到的完全一樣</DialogDescription>
        <LineBindingEntry
          v-if="raw && !error && !loading"
          :name="raw.student_name || '學生'"
          :bound="lineBound"
          :can-issue="canIssuePairing"
          :disabled="sending || exporting"
          @issue="openPairing"
        />
      </DialogHeader>

      <div class="tw:flex tw:min-h-0 tw:flex-1 tw:flex-col tw:gap-4 tw:overflow-y-auto tw:px-4 tw:pb-4 tw:text-tpl-body tw:sm:px-6">
        <div v-if="loading" class="tw:flex tw:flex-col tw:gap-3" data-testid="slip-loading" role="status" aria-label="載入中">
          <Skeleton class="tw:h-16 tw:w-full tw:rounded-2xl" />
          <Skeleton class="tw:h-40 tw:w-full tw:rounded-2xl" />
          <Skeleton class="tw:h-24 tw:w-full tw:rounded-2xl" />
        </div>

        <Alert v-else-if="error" tone="danger" class="slip-error">
          <p class="tw:m-0 tw:text-tpl-body">{{ error }}</p>
          <Button type="button" variant="outline" :class="[control.row, 'tw:mt-3']" @click="load(lastTarget)">再試一次</Button>
        </Alert>

        <template v-else-if="doc">
          <p class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:sm:hidden">左右滑動可查看完整繳費單</p>
          <div class="slip-preview-wrap tw:flex tw:shrink-0 tw:justify-start tw:overflow-x-auto tw:rounded-2xl tw:bg-muted tw:p-4">
            <!-- What you see here is exactly the exported PNG. -->
            <BillingDocument ref="docRef" :doc="doc" />
          </div>
        </template>
      </div>

      <div v-if="doc && !loading && !error && (invalidChannels || directSend) && !sentNotice && !deliveryPending"
        class="tw:shrink-0 tw:border-t tw:bg-background tw:px-4 tw:py-2 tw:sm:px-6">
        <p v-if="invalidChannels" :id="summaryId" class="tw:m-0 tw:text-tpl-body">收件人數異常，請重新載入繳費單。</p>
        <p v-else :id="summaryId" ref="summary" data-testid="slip-send-summary"
          class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:[overflow-wrap:anywhere]">
          {{ doc.student_name }} {{ doc.amount_label }} <strong class="tw:whitespace-nowrap">{{ formatAmount(doc.amount) }}</strong>。
          傳給 {{ recipientCount(raw) }} 位已驗證家長（{{ deliveryChannels(raw) }}）。傳送後無法收回。
        </p>
      </div>

      <Alert v-if="(actionError || deliveryPending) && doc" tone="danger" class="tw:mx-6 tw:mb-4 tw:w-auto" data-testid="slip-action-error">
        <p class="tw:m-0 tw:text-tpl-body">{{ deliveryPending || actionError }}</p>
      </Alert>

      <Alert v-if="doc && (sharedEstimate || notBound)" tone="warning" class="tw:mx-4 tw:mb-3 tw:w-auto tw:sm:mx-6"
        :data-testid="sharedEstimate ? 'slip-estimate' : 'slip-not-bound'">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
          <p v-if="sharedEstimate" class="tw:m-0 tw:flex-1 tw:basis-56 tw:text-tpl-body">這筆共用課還沒開帳單。請到帳務中心核對並傳送正式帳單。</p>
          <p v-else class="tw:m-0 tw:flex-1 tw:basis-56 tw:text-tpl-body">目前沒有已驗證且可接收學費通知的家長。請核對本校的家長綁定與通知設定{{ canIssuePairing ? '，或先按「產生綁定 QR」。' : '。' }}</p>
          <Button v-if="sharedEstimate && reviewBilling" type="button" :class="control.row" data-testid="slip-review-billing" @click="reviewBilling()">帳務中心</Button>
          <Button type="button" variant="outline" :class="control.row" data-testid="slip-refresh"
            :disabled="sending || exporting || copying" @click="refreshEligibility">重新查詢</Button>
        </div>
      </Alert>
      <Alert v-else-if="recipientNote && doc" tone="info" class="tw:mx-4 tw:mb-3 tw:w-auto tw:sm:mx-6" data-testid="slip-checked">
        <p class="tw:m-0 tw:text-tpl-body">{{ recipientNote }}</p>
      </Alert>

      <Alert v-if="sentNotice && doc" tone="success" class="tw:mx-6 tw:mb-4 tw:w-auto" data-testid="slip-sent-notice">
        <p class="tw:m-0 tw:text-tpl-body">{{ sentNotice }}</p>
      </Alert>

      <DialogFooter v-if="doc && !loading && !error" class="slip-actions tw:shrink-0 tw:max-md:grid tw:max-md:grid-cols-2 tw:max-md:[&>button]:px-1 tw:max-md:[&>button]:whitespace-normal tw:border-t tw:bg-background tw:p-4 tw:sm:px-6">
        <!-- Keep the action visible and explain when a refresh is required. -->
        <Button type="button" :variant="directSend ? 'default' : 'outline'" :class="control.row" data-testid="slip-send-line"
          :aria-describedby="(invalidChannels || directSend) && !sentNotice && !deliveryPending ? summaryId : undefined"
          :disabled="sending || exporting || sharedEstimate || notBound || invalidChannels || !!sentNotice || !!deliveryPending" @click="sendToParents">
          <Send aria-hidden="true" class="tw:size-4" />
          {{ sending ? '傳送中…' : deliveryPending ? '待核對' : sentNotice ? '已處理' : '傳給家長' }}
        </Button>
        <!-- in-app #553: the same content as text, for pasting into a message. -->
        <Button type="button" variant="outline" :class="control.row" data-testid="slip-copy-text" :disabled="sending" @click="copyText">
          <FileText aria-hidden="true" class="tw:size-4" />
          {{ { done: '已複製文字', failed: '複製失敗，請再試一次' }[textCopy] || '複製文字' }}
        </Button>
        <Button type="button" variant="outline" :class="control.row" :disabled="copying || exporting || sending" @click="copyToClipboard">
          <Copy aria-hidden="true" class="tw:size-4" />
          {{ copying ? '已複製' : '複製圖片' }}
        </Button>
        <Button type="button" :variant="directSend ? 'outline' : 'default'" :class="control.row" data-testid="slip-download" :disabled="exporting || sending" @click="downloadPng">
          <Download aria-hidden="true" class="tw:size-4" />
          下載圖片
        </Button>
      </DialogFooter>
      <LinePairingDialog v-if="pairingStudent" :student="pairingStudent" @close="closePairing" />
    </DialogContent>
  </Dialog>
</template>

<script setup>
import { ref, computed, watch, nextTick, effectScope, onBeforeUnmount, onActivated, onDeactivated } from 'vue';
import LineBindingEntry from './LineBindingEntry.vue';
import LinePairingDialog from './LinePairingDialog.vue';
import { Copy, Download, FileText, Send } from '@lucide/vue';
import BillingDocument from './BillingDocument.vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
  Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { control } from '@/components/ui/page';
import { useSlipDeliveryPreview } from '../composables/useSlipDeliveryPreview.js';
import { formatAmount, paymentSlipView, slipPlainText } from '../lib/billingDocumentView.js';
import { loadSlipData, sendSlipToParents, recipientCount, deliveryChannels } from '../lib/slipData.js';
import { captureRequestScope, changedPageOwner, storedPageOwner, watchRequestScope } from '../lib/requestScope.js';
import { usePageLifetime } from '../composables/usePageLifetime.js';
import { useScopedConfirm } from '../composables/useConfirmDialog';

const owner = storedPageOwner();
let previewScope;
let previewLifetime = { active: false };
const props = defineProps({
  show: Boolean,
  invoiceId: { type: Number, default: null },
  studentClassId: { type: Number, default: null },
  reviewBilling: { type: Function, default: null },
  // Where focus goes on close when the opener is gone (same as ReceiptModal).
  returnFocusTo: { type: Object, default: null },
});
const emit = defineEmits(['close']);
const active = ref(true);

const loading = ref(false);
const error = ref('');
const raw = ref(null);
const confirmForSlip = useScopedConfirm(raw);
const doc = computed(() => (raw.value ? paymentSlipView(raw.value) : null));
const sharedEstimate = computed(() => !raw.value?.invoice_id && raw.value?.package_id > 0 && !(raw.value?.payable_invoice_id > 0));
const recipientNote = ref('');
const docRef = ref(null);
const copying = ref(false);
const textCopy = ref('');
const exporting = ref(false);

// Nested-dialog behaviour (the slip can open over the ledger, in-app #425): take focus, keep Tab inside (Reka),
// close only this dialog on Escape, give focus back on close.
const actionError = ref('');
// #6425
const sending = ref(false);
const sentNotice = ref('');
const deliveryPending = ref('');
const notBound = ref(false);
const pairingStudent = ref(null);
const lineBound = computed(() => {
  const count = raw.value?.parent_line_bound;
  return Number.isSafeInteger(count) && count >= 0 ? count > 0 : null;
});
const canIssuePairing = computed(() => {
  const entry = raw.value?.line_pairing_student;
  return lineBound.value === false && [entry?.id, entry?.branch_id].every((n) => Number.isSafeInteger(n) && n > 0);
});
function openPairing() {
  if (!previewLifetime.active || !currentScope() || !props.show || !canIssuePairing.value || sending.value || exporting.value || pairingStudent.value) return;
  const { line_pairing_student: entry, student_name: name, campus_name } = raw.value;
  pairingStudent.value = { id: entry.id, branch_id: entry.branch_id, name, campus_name };
}
function closePairing() {
  if (!pairingStudent.value) return;
  pairingStudent.value = null;
  if (props.show) void load();
}
let returnFocusEl = null;
let panelEl = null;

const { summaryId, summary, invalidChannels, directSend } = useSlipDeliveryPreview(raw, sharedEstimate, notBound);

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

// ─── Export (modern-screenshot, MIT) ─────────────────────────────
async function renderBlob(options = {}, pageLifetime = previewLifetime) {
  const slip = raw.value;
  const { domToBlob } = await import('modern-screenshot');
  if (!pageLifetime.active || !slip || slip !== raw.value) throw new Error('繳費單已變更');
  // font: false — the slip uses system fonts, nothing to embed.
  const blob = await domToBlob(docRef.value.$el, { scale: 2, backgroundColor: '#ffffff', type: 'image/png', font: false, ...options });
  if (!pageLifetime.active || slip !== raw.value) throw new Error('繳費單已變更');
  return blob;
}
// LINE shows a picture only up to 1MB: JPEG, and a smaller one when a long slip is still too big.
const LINE_IMAGE_MAX_BYTES = 1000 * 1000;
async function renderLineImage(pageLifetime) {
  await document.fonts?.ready;
  for (const scale of [2, 1.5, 1]) {
    const blob = await renderBlob({ type: 'image/jpeg', quality: 0.85, scale }, pageLifetime);
    if (blob && blob.size <= LINE_IMAGE_MAX_BYTES) return blob;
  }
  throw new Error('繳費單圖片太大，無法直接傳送。請改用下載圖片。');
}

async function warmUp(pageLifetime) {
  // Fonts and the logo must be ready before capture; the first capture on
  // iOS Safari can come out blank, so render once up front and discard it.
  await document.fonts?.ready;
  await docRef.value?.$el?.querySelector('img')?.decode?.().catch(() => {});
  await renderBlob({}, pageLifetime).catch(() => {});
}

// A warm-up still running for the previous bill must not free the buttons of the one now loading (#6537).
let loadSeq = 0;
let lastTarget;
let currentScope = () => false;
function invalidate() {
  previewScope?.stop();
  pairingStudent.value = null;
  ++loadSeq;
  raw.value = null;
  loading.value = false;
  copying.value = false;
  textCopy.value = '';
}
async function load(target = { invoiceId: props.invoiceId, studentClassId: props.studentClassId }) {
  const pageLifetime = previewLifetime;
  if (!pageLifetime.active) return;
  if (!target.invoiceId && !target.studentClassId) {
    ++loadSeq;
    raw.value = null;
    return;
  }
  const seq = ++loadSeq;
  raw.value = null;
  copying.value = false;
  textCopy.value = '';
  lastTarget = target;
  currentScope = captureRequestScope();
  loading.value = true;
  error.value = '';
  actionError.value = '';
  sentNotice.value = '';
  deliveryPending.value = '';
  notBound.value = false;
  recipientNote.value = '';
  sending.value = false;
  try {
    const data = await loadSlipData(target);
    if (!pageLifetime.active) return;
    if (seq !== loadSeq) return;
    if (!currentScope()) throw new Error('使用者或分校已變動，請重新開啟。');
    raw.value = data;
    notBound.value = recipientCount(data) === 0;
    loading.value = false;
    await nextTick();
    if (!pageLifetime.active) return;
    if (seq !== loadSeq) return;
    exporting.value = true;
    await warmUp(pageLifetime);
  } catch (e) {
    if (!pageLifetime.active) return;
    if (seq !== loadSeq) return;
    error.value = e.message || '載入失敗';
    loading.value = false;
  } finally {
    if (seq === loadSeq) exporting.value = false;
    // The retry button unmounts while loading; keep keyboard focus inside the dialog.
    if (seq === loadSeq && props.show) nextTick(() => {
      if (pageLifetime.active && seq === loadSeq) panelEl?.focus?.();
    });
  }
}
function closePreview() {
  invalidate();
  if (props.show) emit('close');
}
onBeforeUnmount(invalidate);
// KeepAlive retains the owner's props, and the portal can outlive its page.
// Close the dialog now. An owner that retains it must get a fresh preview on return.
onDeactivated(() => {
  active.value = false;
  closePreview();
});
onActivated(() => { active.value = true; });
watchRequestScope(closePreview);
watch([() => active.value, () => props.show, () => props.invoiceId, () => props.studentClassId], ([isActive, visible]) => {
  invalidate();
  if (!isActive || !visible || changedPageOwner(owner, storedPageOwner())) return;
  // A new preview can belong to a different campus even while this modal stays mounted.
  previewScope = effectScope();
  previewLifetime = previewScope.run(usePageLifetime);
  void load();
}, { immediate: true });

async function downloadPng() {
  const lifetime = previewLifetime;
  const slip = raw.value;
  const isCurrent = () => lifetime.active && slip === raw.value && currentScope();
  if (!isCurrent() || !docRef.value || sending.value) return;
  actionError.value = '';
  exporting.value = true;
  try {
    const blob = await renderBlob({}, lifetime);
    if (!isCurrent()) return;
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.download = doc.value.filename;
    link.href = url;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch {
    if (isCurrent()) actionError.value = '圖片產生失敗，請再試一次';
  } finally {
    if (isCurrent()) exporting.value = false;
  }
}

const SLIP_MONEY_FIELDS = ['status', 'total_amount', 'paid_amount', 'remaining'];
function showRecipientCount(slip) {
  notBound.value = recipientCount(slip) === 0;
  recipientNote.value = recipientCount(slip) > 0
    ? `本校已驗證家長有 ${recipientCount(slip)} 位。請核對繳費單，尚未傳送。`
    : '';
}

// Refresh only the preview, including its current amount and binding count. A send always needs another click.
async function refreshEligibility() {
  if (!props.show || !raw.value || sending.value || exporting.value || copying.value) return;
  const expected = loadSeq + 1;
  await load(slipTarget(raw.value));
  if (props.show && loadSeq === expected && raw.value) showRecipientCount(raw.value);
}

function showChanged(fresh, message = '這張繳費單的金額剛剛有變動，畫面已更新。請確認後再按一次傳送。') {
  copying.value = false;
  textCopy.value = '';
  raw.value = fresh;
  notBound.value = recipientCount(fresh) === 0;
  sending.value = false; // sendToParents' finally only frees the button for the slip it started on
  actionError.value = message;
}
// The slip on screen, as the server knows it: its bill when it has one, else its course.
const slipTarget = (slip) => (slip.invoice_id ? { invoiceId: slip.invoice_id } : { studentClassId: slip.student_class_id });
function checkPreview(slip, fresh, recipientsChanged = false) {
  if (fresh?.send_snapshot !== slip.send_snapshot || SLIP_MONEY_FIELDS.some((key) => fresh?.[key] !== slip[key])) {
    showChanged(fresh);
    return false;
  }
  if (recipientsChanged || fresh?.recipient_snapshot !== slip.recipient_snapshot
    || fresh?.delivery_channels?.telegram !== slip.delivery_channels?.telegram || fresh?.delivery_channels?.line !== slip.delivery_channels?.line
    || recipientCount(fresh) !== recipientCount(slip) || recipientCount(fresh) === 0) {
    showChanged(fresh, '');
    showRecipientCount(fresh);
    return false;
  }
  return true;
}
async function sendToParents() {
  if (sentNotice.value || invalidChannels.value || exporting.value) return;
  // The bill on screen now. If the dialog moves to another bill while we ask, draw or send, stop: the picture of one
  // student's slip must never go out under another bill's id, and a late reply must not be shown on the next bill.
  const pageLifetime = previewLifetime;
  const slip = raw.value;
  if (!pageLifetime.active || !slip || sending.value || pairingStudent.value || deliveryPending.value) return;
  if (!currentScope()) {
    actionError.value = '使用者或分校已變動，請重新開啟。';
    return;
  }
  // The server counted the parents who can receive it when it built the slip: say why before asking or drawing.
  if (sharedEstimate.value || notBound.value || recipientCount(slip) === 0) return;
  const recipients = recipientCount(slip) > 0 ? `${recipientCount(slip)} 位已驗證的家長` : '已綁定的家長';
  // The preview replaces the confirmation dialog only while its recipient summary is on this page.
  const ask = directSend.value ? () => summary.value?.isConnected === true : confirmForSlip().ask;
  if (!await ask({ title: '傳給家長？', message: `會把這張繳費單傳給${recipients}（${deliveryChannels(slip)}）。傳出後收不回。`, confirmLabel: '傳送' })) return;
  if (!pageLifetime.active || raw.value !== slip || sending.value || exporting.value || deliveryPending.value || !currentScope()) return;
  sending.value = true;
  actionError.value = '';
  recipientNote.value = '';
  sentNotice.value = '';
  try {
    // The picture shows the bill as loaded when the dialog opened; the server writes the text from the bill as it is now.
    // A part-payment registered in between would make the two disagree, so look again and stop if the amounts moved (#6537).
    // #6573: the server also compares the snapshot it gave with the slip as it is when the send arrives (see catch).
    // #6573: a course that already has a bill is sent as that bill. Show the bill's own slip first, so the picture,
    // the check and the text all come from one payload.
    if (!slip.invoice_id && slip.payable_invoice_id > 0) {
      const bill = await loadSlipData({ invoiceId: slip.payable_invoice_id });
      if (pageLifetime.active && raw.value === slip && currentScope()) showChanged(bill, '這門課已經開了帳單，畫面已換成那張帳單。請確認後再按一次傳送。');
      return;
    }
    const fresh = await loadSlipData(slipTarget(slip));
    if (!pageLifetime.active || raw.value !== slip || !currentScope() || !checkPreview(slip, fresh)) return;
    const image = await renderLineImage(pageLifetime);
    if (!pageLifetime.active || raw.value !== slip || !currentScope()) return;
    const body = await sendSlipToParents(slip, image);
    if (!pageLifetime.active || raw.value !== slip || !currentScope()) return;
    if ((recipientCount(slip) != null && body?.total !== recipientCount(slip)) || !Number.isInteger(body?.sent)
      || !Number.isInteger(body.total) || body.sent < 1 || body.sent > body.total) {
      deliveryPending.value = '無法確認傳送結果，請先與家長核對，避免重複傳送。';
      return;
    }
    sentNotice.value = body.sent < body.total
      ? `已傳給 ${body.sent} 位家長，另有 ${body.total - body.sent} 位未確認，請先核對。`
      : `已傳給 ${body.sent} 位家長。`;
  } catch (e) {
    if (!pageLifetime.active || raw.value !== slip || !currentScope()) return;
    if (e.code === 'delivery_unknown') {
      deliveryPending.value = e.message;
      return;
    }
    if (e.code === 'no_verified_campus_parent') {
      notBound.value = true;
      return;
    }
    if (e.code === 'slip_changed' || e.code === 'slip_recipients_changed') {
      const fresh = await loadSlipData(slipTarget(slip)).catch(() => null);
      if (pageLifetime.active && raw.value === slip && currentScope() && fresh && !checkPreview(slip, fresh, e.code === 'slip_recipients_changed')) return;
    }
    if (raw.value === slip) actionError.value = e.message || '傳送失敗，請再試一次';
  } finally {
    if (raw.value === slip) sending.value = false;
  }
}

async function copyText() {
  const slip = raw.value;
  if (!previewLifetime.active || !slip || sending.value || !currentScope()) return;
  try {
    await navigator.clipboard.writeText(slipPlainText(doc.value));
    if (raw.value !== slip) return;
    textCopy.value = 'done';
  } catch {
    if (raw.value !== slip) return;
    textCopy.value = 'failed';
  }
  setTimeout(() => { if (raw.value === slip) textCopy.value = ''; }, 2000);
}

async function copyToClipboard() {
  const lifetime = previewLifetime;
  const slip = raw.value;
  if (!lifetime.active || !docRef.value || !slip || sending.value || !currentScope()) return;
  actionError.value = '';
  const blobPromise = renderBlob({}, lifetime);
  blobPromise.catch(() => {});
  try {
    // Pass the promise straight in: Safari only allows clipboard writes
    // started synchronously inside the click.
    await navigator.clipboard.write([new ClipboardItem({ 'image/png': blobPromise })]);
    if (raw.value !== slip) return;
    copying.value = true;
    setTimeout(() => { if (raw.value === slip) copying.value = false; }, 2000);
  } catch {
    if (raw.value === slip) actionError.value = '複製失敗，請使用下載功能';
  }
}
</script>

<style scoped>
/* Auto margins centre a fitting document but become zero on overflow.
   justify-content:center made the left half unreachable on phones (#548). */
.slip-preview-wrap :deep(.slip) {
  margin-inline: auto;
}
</style>
