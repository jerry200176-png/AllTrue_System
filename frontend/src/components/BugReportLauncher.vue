<template>
  <div class="bug-launcher">
    <!-- Floating button -->
    <button
      type="button"
      class="fab"
      ref="fabButton"
      :class="{ dragging: fabDragging }"
      :style="fabStyle"
      @pointerdown="onFabPointerDown"
      @pointermove="onFabPointerMove"
      @pointerup="onFabPointerUp"
      @pointercancel="onFabPointerUp"
      @click="onFabClick"
      aria-label="提供意見與建議"
      title="意見與建議（可拖曳）"
    >
      <span class="material-symbols-outlined">rate_review</span>
    </button>

    <!-- Submit dialog -->
    <Dialog :open="showForm" @update:open="(open) => !open && requestCloseForm()">
      <DialogContent
        class="bug-report-dialog tw:max-h-[90dvh] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0 tw:sm:max-w-xl"
        :show-close-button="false"
        :aria-describedby="undefined"
        @interact-outside="onDialogInteractOutside"
        @open-auto-focus="focusComposer"
        @close-auto-focus="restoreComposerTrigger"
      >
        <DialogHeader class="tw:flex-row tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:px-4 tw:py-3 tw:text-start tw:sm:px-6">
          <DialogTitle class="tw:text-tpl-unit">意見與建議</DialogTitle>
          <Button
            type="button"
            variant="ghost"
            size="icon"
            class="tw:size-11 tw:shrink-0"
            aria-label="關閉回報視窗"
            :disabled="submitting"
            @click="requestCloseForm()"
          >
            <X aria-hidden="true" />
          </Button>
        </DialogHeader>
        <div class="bug-report-form" :inert="submitting || undefined" @paste="onPaste">
          <template v-if="!receipt">
            <div v-if="openOnPage.length" ref="recentReports" class="open-on-page" tabindex="-1" role="note">
              <p>本頁最近的回報（最多 3 筆），同一件事可直接留言補充。</p>
              <ul>
                <li v-for="r in openOnPage" :key="r.id">
                  <Button variant="link" type="button" class="open-on-page-link" @click="openExistingReport(r.id)">#{{ r.id }} {{ r.title }} → 查看回報</Button>
                </li>
              </ul>
            </div>

            <label for="bug-report-title">一句話說明 <span class="optional">（選填，自動帶入頁面）</span></label>
            <input id="bug-report-title" v-model="title" class="form-input" placeholder="簡述你想告訴我們的事" maxlength="200" />

            <fieldset class="feedback-type">
              <legend>想告訴我們什麼？</legend>
              <div class="feedback-type-options">
                <label
                  v-for="option in feedbackTypeOptions"
                  :key="option.value"
                  class="feedback-type-option"
                  :class="{ selected: feedbackType === option.value }"
                >
                  <input v-model="feedbackType" type="radio" name="feedback-type" :value="option.value" />
                  <span>
                    <strong>{{ option.label }}</strong>
                    <small>{{ option.description }}</small>
                  </span>
                </label>
              </div>
            </fieldset>

            <label for="bug-report-description">請告訴我們發生了什麼 <span class="required">*</span></label>
            <textarea id="bug-report-description" v-model="description" class="form-textarea" :placeholder="descriptionPlaceholder" rows="4" maxlength="5000" aria-required="true" aria-describedby="bug-report-description-hint"></textarea>
            <p id="bug-report-description-hint" class="description-hint">
              <template v-if="draft?.initialReference && relatedReference === draft.initialReference">已帶入這門課的連結，可在下方「相關資料」刪除。請勿填寫密碼。</template>
              <template v-else>不用判斷是不是問題，照你看到的情況寫就可以。若只在特定資料出現，再補充時間或資料編號。請勿填寫密碼。</template>
            </p>

            <div class="triage-context" aria-label="協助定位問題的補充資訊">
              <label for="bug-occurrence-at">發生時間 <span class="optional">（選填）</span></label>
              <input id="bug-occurrence-at" v-model="occurrenceAt" class="form-input" type="datetime-local" />

              <label for="bug-related-reference">相關資料 <span class="optional">（選填）</span></label>
              <input
                id="bug-related-reference"
                v-model="relatedReference"
                class="form-input"
                maxlength="300"
                autocomplete="off"
                placeholder="例如：學生／課程／課堂／發票編號"
              />
            </div>

            <label for="bug-file-input">截圖（選填，最多 {{ maxFiles }} 張，每張 ≤5MB）</label>
            <input
              ref="fileInputRef"
              type="file"
              id="bug-file-input"
              class="file-input sr-only"
              accept="image/jpeg,image/png,image/gif,image/webp"
              multiple
              @change="onFilesPicked"
            />
            <div
              class="attachment-dropzone"
              :class="{ 'is-dragging': attachmentDragging }"
              role="button"
              tabindex="0"
              aria-label="新增截圖"
              aria-controls="bug-file-input"
              @click="openFilePicker"
              @keydown.enter.prevent="openFilePicker"
              @keydown.space.prevent="openFilePicker"
              @dragenter.prevent="onDragEnter"
              @dragover.prevent="onDragOver"
              @dragleave.prevent="onDragLeave"
              @drop.prevent="onDrop"
            >
              <span class="material-symbols-outlined" aria-hidden="true">upload_file</span>
              <span><strong>{{ attachmentDragging ? '放開即可加入圖片' : '拖曳圖片到這裡' }}</strong></span>
              <span class="dropzone-or">或</span>
              <span class="dropzone-link">點此選取圖片</span>
              <small>也可以在這個視窗直接貼上截圖（Ctrl/Cmd + V）</small>
            </div>
            <div v-if="attachmentError" class="attachment-error" role="alert">{{ attachmentError }}</div>
            <div v-if="attachmentFiles.length" class="attachment-previews">
              <div v-for="(entry, i) in attachmentFiles" :key="entry.id" class="att-row">
                <img v-if="entry.previewUrl" :src="entry.previewUrl" :alt="entry.file.name || '已加入的圖片'" class="att-preview" />
                <span class="att-name">{{ entry.file.name }}</span>
                <button type="button" class="att-remove" :aria-label="`移除 ${entry.file.name || '圖片'}`" @click="removeAttachment(i)">移除</button>
              </div>
            </div>
            <div class="attachment-count" aria-live="polite">已加入 {{ attachmentFiles.length }} / {{ maxFiles }} 張</div>

            <label for="bug-report-severity">影響程度</label>
            <select id="bug-report-severity" v-model="severity" class="form-select">
              <option value="low">不影響工作</option>
              <option value="medium">有些不方便</option>
              <option value="high">影響目前工作</option>
              <option value="critical">目前無法繼續</option>
            </select>

            <div class="context-info">
              <span class="material-symbols-outlined" aria-hidden="true">info</span>
              回報來源 <strong>{{ draft?.screenLabel || '未指定頁面' }}</strong>
            </div>
          </template>

          <div v-if="receipt" class="success-msg" role="status" aria-live="polite">
            <div class="submission-success" :class="{ 'receipt-notice': receipt.notice }">
              <Info v-if="receipt.notice" class="tw:size-5" aria-hidden="true" />
              <CircleCheck v-else class="tw:size-5" aria-hidden="true" />
              <strong>{{ receipt.duplicate ? '已有相同回報' : '已提交' }}（編號 #{{ receipt.id }}）</strong>
              <p class="success-description">{{ receipt.notice || '你可以到「意見與建議」查看處理進度與後續回覆。' }}</p>
              <details v-if="receipt.notice && attachmentFiles.length" class="receipt-previews">
                <summary>關閉前查看這次選取的原圖</summary>
                <template v-for="(entry, i) in attachmentFiles" :key="entry.id">
                  <img v-if="entry.previewUrl" :src="entry.previewUrl" :alt="`本機原圖 ${i + 1}`" />
                  <span v-else>{{ entry.file.name }}</span>
                </template>
              </details>
              <Button ref="trackReportButton" type="button" class="btn-submit success-track-button" @click="openSubmittedReport">
                查看回報進度
              </Button>
            </div>
          </div>
        </div>
        <DialogFooter class="tw:min-w-0 tw:flex-col tw:border-t tw:bg-background tw:px-4 tw:py-3 tw:sm:flex-col tw:sm:px-6">
          <p v-if="draftMessage" class="error-msg" role="alert" :class="{ 'receipt-hint': pendingReceipt }">{{ draftMessage }}</p>
          <div class="tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
            <template v-if="receipt">
              <Button type="button" class="btn-cancel" variant="outline" @click="closeForm">關閉</Button>
            </template>
            <template v-else>
              <Button type="button" class="btn-cancel" variant="outline" :disabled="submitting" @click="requestCloseForm()">取消</Button>
              <Button v-if="!roleDenied" type="button" class="btn-submit tw:disabled:pointer-events-auto tw:disabled:cursor-not-allowed" :variant="canCheckReceipt ? 'outline' : 'default'" :disabled="!canSubmit || submitting || checkingReceipt" :aria-busy="submitting || undefined" @click="doSubmit">
                {{ submitting ? '提交中…' : pendingReceipt ? '重新送出' : '送出意見' }}
              </Button>
              <Button v-if="canCheckReceipt" type="button" class="btn-submit receipt-check" :disabled="checkingReceipt" @click="loadOpenOnPage(true)">
                {{ checkingReceipt ? '核對中…' : '核對本頁回報' }}
              </Button>
            </template>
          </div>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <ConfirmDialog
      v-model:open="confirmDiscard"
      title="放棄這筆回報草稿？"
      description="離開後，剛才填寫的內容和加入的圖片都不會保留。"
      cancel-label="繼續編輯"
      confirm-label="放棄草稿"
      destructive
      @confirm="finishClosingForm(pendingReportId)"
      @close-auto-focus="restoreDraftTrigger"
    />
  </div>
</template>

<script setup>
import { ref, shallowRef, computed, nextTick, watch, onMounted, onBeforeUnmount } from 'vue';
import { CircleCheck, Info, X } from '@lucide/vue';
import ConfirmDialog from '@/components/app-overlay/ConfirmDialog.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { submitBugReport, fetchOpenReportsOnPage } from '../lib/bugReportsApi';
import {
  extractImageFiles,
  extractTransferFiles,
  MAX_BUG_ATTACHMENTS,
  namePastedImage,
  validateBugAttachments,
} from '../lib/bugReportAttachments';
import { getSessionUserId, readStoredSession } from '../lib/authSessionIdentity';
import { useToast } from '../composables/useToast';
import { buildAppPageUrl } from '../lib/appNavigationHistory';
import { getPageSnapshot } from '../lib/pageDiagnostics';
import { fitClientInfo, getBuildSha, getRecentApiFailures, getRecentClicks, getRecentMessages } from '../lib/recentApiFailures';

const props = defineProps({
  reporterId: { type: String, default: null },
  // null is a non-teacher. An empty teacher list must never fall through to a cached or default campus.
  teacherCampusIds: { type: Array, default: null },
  teacherScopeLoading: { type: Boolean, default: false },
  teacherScopeFailed: { type: Boolean, default: false },
  branchId: { type: [Number, String], default: null },
  branchName: { type: String, default: '' },
  currentPageKey: { type: String, default: '' },
  currentPageLabel: { type: String, default: '' },
});

const showForm = ref(false);
const fabButton = ref(null);
const trackReportButton = ref(null);
const confirmDiscard = ref(false);
let pendingReportId = null;
let composerTrigger = null;
let draftTrigger = null;
const title = ref('');
const description = ref('');
const occurrenceAt = ref('');
const relatedReference = ref('');
const severity = ref('medium');
const submitting = ref(false);
const receipt = ref(null);
const submitError = ref('');
const roleDenied = ref(false);
const attachmentError = ref('');
const attachmentFiles = ref([]);
const feedbackType = ref('bug');
const fileInputRef = ref(null);
const maxFiles = MAX_BUG_ATTACHMENTS;
const attachmentDragging = ref(false);
let attachmentDragDepth = 0;
let attachmentSequence = 0;

const emit = defineEmits(['open-bugs', 'ready', 'gone']);

const feedbackTypeOptions = [
  { value: 'bug', label: '使用上有問題', description: '哪一步卡住、畫面不如預期' },
  { value: 'ux', label: '希望更好用', description: '哪個步驟希望更順手' },
  { value: 'feature', label: '想要新功能', description: '想新增什麼，能幫你完成哪件事' },
];

// #6189: an untitled report is named by its type and its first line, not the time it was sent.
function defaultTitle() {
  const type = feedbackTypeOptions.find((o) => o.value === feedbackType.value)?.label || '回報';
  const firstLine = description.value.trim().split(/\r?\n/)[0].slice(0, 40);
  return `[${type}] ${firstLine}`.slice(0, 200);
}

const descriptionPlaceholder = computed(() => ({
  bug: '例如：我在「出缺勤」按下儲存後，畫面沒有更新。',
  ux: '例如：我每天要重複找同一位學生，希望能更快找到。',
  feature: '例如：希望可以依月份查看每位老師的授課統計。',
}[feedbackType.value]));

// The launcher stays mounted during navigation. A report belongs to the screen that opened it.
const draft = shallowRef(null);
const toast = useToast();

function reportBranch(user, source) {
  if (props.teacherCampusIds !== null) {
    if (props.teacherScopeLoading) return null;
    return props.teacherCampusIds.includes(source) ? source : props.teacherCampusIds[0] ?? null;
  }
  const campuses = user?.campuses || user?.campus_ids || user?.branch_ids || [];
  const authorized = Array.isArray(campuses) ? campuses.map(Number).filter(Boolean) : [];
  if (authorized.length && !authorized.includes(source)) return authorized[0];
  return source || Number(localStorage.getItem('app_branch')) || 1;
}

function beginDraft(prefilled) {
  const session = readStoredSession();
  const reporter = getSessionUserId(session);
  if (props.reporterId && reporter !== props.reporterId) {
    toast.warning('登入帳號已變更，請重新整理後再回報。');
    return false;
  }
  const sourceBranch = Number(props.branchId);
  const branchId = reportBranch(session?.user, sourceBranch);
  if (!branchId) {
    if (props.teacherScopeFailed) {
      toast.warning('無法確認任教分校，請在頁面上方重新確認後再回報。');
      return false;
    }
    toast.warning(props.teacherScopeLoading
      ? '正在確認任教分校，請稍後再開啟回報。'
      : '目前沒有可回報的任教分校，請聯絡主任確認。');
    return false;
  }
  const page = props.currentPageKey;
  draft.value = {
    reporter, sourceBranch, page, prefilled,
    screenLabel: [props.branchName, props.currentPageLabel || page].filter(Boolean).join(' · '),
    branchId, teacher: props.teacherCampusIds !== null,
    pageUrl: new URL(buildAppPageUrl({ page }), window.location.origin),
    campusContext: {
      pageSnapshot: getPageSnapshot(page),
      recentApiFailures: getRecentApiFailures(),
      recentClicks: getRecentClicks(),
      recentMessages: getRecentMessages(),
    },
  };
  return true;
}

// Check both sides of every wait, including the automatic campus retry. Never retain the credential.
function currentDraft(context, observedReporter = context?.reporter) {
  if (!context || context !== draft.value) return false;
  if (context.reporter === observedReporter && context.reporter === getSessionUserId(readStoredSession())
    && (!props.reporterId || context.reporter === props.reporterId)) return true;
  closeForm();
  toast.warning('登入帳號已變更，請重新整理後再回報。');
  return false;
}

function onSessionChange(event) {
  if (!draft.value || (event.key !== 'alltrue_session' && event.key !== null)) return;
  if (event.storageArea && event.storageArea !== localStorage) return;
  // A logout or switch can already have been reversed by the time its event arrives.
  currentDraft(draft.value, getSessionUserId(readStoredSession(event.newValue)));
}

watch(() => props.reporterId, () => closeForm(), { flush: 'sync' });

function campusStillAllowed(context, branchId) {
  return context.teacher === (props.teacherCampusIds !== null)
    && (!context.teacher || (!props.teacherScopeLoading && props.teacherCampusIds.includes(branchId)));
}

watch([() => props.teacherCampusIds, () => props.teacherScopeLoading], () => {
  const context = draft.value;
  if (context && !receipt.value && !campusStillAllowed(context, pendingReceipt.value?.branchId || context.branchId)) {
    blockDeniedRole();
  }
}, { flush: 'sync' });

const canSubmit = computed(() => Boolean(!roleDenied.value && description.value.trim() && draft.value?.branchId));

const isDirty = computed(() => Boolean(
  title.value.trim() || description.value.trim() || occurrenceAt.value
  || relatedReference.value.trim() !== (draft.value?.initialReference ?? '')
  || attachmentFiles.value.length > 0 || feedbackType.value !== 'bug' || severity.value !== 'medium'
));

function requestCloseForm(reportId = null) {
  if (submitting.value) return;
  if (!receipt.value && isDirty.value) {
    pendingReportId = reportId;
    draftTrigger = document.activeElement;
    confirmDiscard.value = true;
    return;
  }
  finishClosingForm(reportId);
}

function finishClosingForm(reportId) {
  if (reportId != null && !currentDraft(draft.value)) return;
  closeForm();
  if (reportId != null) emit('open-bugs', reportId);
}

function onDialogInteractOutside(event) {
  if (submitting.value || isDirty.value || confirmDiscard.value) event.preventDefault();
}

function focusComposer(event) {
  event.preventDefault();
  event.target.focus({ preventScroll: true });
}

function restoreComposerTrigger(event) {
  event.preventDefault();
  const target = composerTrigger?.isConnected ? composerTrigger : fabButton.value;
  composerTrigger = null;
  target?.focus({ preventScroll: true });
}

function restoreDraftTrigger(event) {
  event.preventDefault();
  const target = draftTrigger;
  draftTrigger = null;
  if (showForm.value && target?.isConnected) target.focus({ preventScroll: true });
}

const FAB_SIZE = 52;
const FAB_MARGIN = 8;
const FAB_STORAGE_KEY = 'alltrue_bug_fab_pos';
const FAB_DRAG_THRESHOLD = 6;

const fabPos = ref({ x: 0, y: 0 });
const fabDragging = ref(false);
const fabSuppressClick = ref(false);
let fabPointerId = null;
let dragStartClient = { x: 0, y: 0 };
let dragStartPos = { x: 0, y: 0 };
let didDrag = false;

const fabStyle = computed(() => ({
  left: `${fabPos.value.x}px`,
  top: `${fabPos.value.y}px`,
  right: 'auto',
  bottom: 'auto',
}));

// clientWidth excludes the page scrollbar, so the FAB never sits on top of it.
function viewportWidth() {
  return document.documentElement.clientWidth || window.innerWidth;
}

function getBottomSafeInset() {
  // Mobile has bottom tab bar
  return window.innerWidth <= 768 ? 100 : 12;
}

function clampFabPos(x, y) {
  const maxX = viewportWidth() - FAB_SIZE - FAB_MARGIN;
  const maxY = window.innerHeight - FAB_SIZE - getBottomSafeInset();
  return {
    x: Math.min(Math.max(FAB_MARGIN, x), Math.max(FAB_MARGIN, maxX)),
    y: Math.min(Math.max(FAB_MARGIN, y), Math.max(FAB_MARGIN, maxY)),
  };
}

function snapFabToNearestEdge(x, y) {
  const p = clampFabPos(x, y);
  const maxX = viewportWidth() - FAB_SIZE - FAB_MARGIN;
  const maxY = window.innerHeight - FAB_SIZE - getBottomSafeInset();
  const cx = p.x + FAB_SIZE / 2;
  const cy = p.y + FAB_SIZE / 2;
  const dLeft = cx;
  const dRight = viewportWidth() - cx;
  const dTop = cy;
  const dBottom = window.innerHeight - cy;

  const min = Math.min(dLeft, dRight, dTop, dBottom);
  if (min === dLeft) return { x: FAB_MARGIN, y: p.y };
  if (min === dRight) return { x: maxX, y: p.y };
  if (min === dTop) return { x: p.x, y: FAB_MARGIN };
  return { x: p.x, y: maxY };
}

function saveFabPos() {
  try {
    localStorage.setItem(FAB_STORAGE_KEY, JSON.stringify(fabPos.value));
  } catch { /* ignore */ }
}

function loadFabPos() {
  try {
    const raw = localStorage.getItem(FAB_STORAGE_KEY);
    if (raw) {
      const p = JSON.parse(raw);
      if (typeof p.x === 'number' && typeof p.y === 'number') {
        return snapFabToNearestEdge(p.x, p.y);
      }
    }
  } catch { /* ignore */ }

  // Default: bottom-right but leave room for guide "?" button
  const defaultX = viewportWidth() - FAB_MARGIN - FAB_SIZE - 62;
  const defaultY = window.innerHeight - FAB_SIZE - getBottomSafeInset();
  return clampFabPos(defaultX, defaultY);
}

function onFabPointerDown(e) {
  if (e.pointerType === 'mouse' && e.button !== 0) return;
  fabPointerId = e.pointerId;
  didDrag = false;
  dragStartClient = { x: e.clientX, y: e.clientY };
  dragStartPos = { ...fabPos.value };
  fabDragging.value = true;
  e.currentTarget.setPointerCapture?.(e.pointerId);
}

function onFabPointerMove(e) {
  if (fabPointerId !== e.pointerId) return;
  const dx = e.clientX - dragStartClient.x;
  const dy = e.clientY - dragStartClient.y;
  if (Math.abs(dx) > FAB_DRAG_THRESHOLD || Math.abs(dy) > FAB_DRAG_THRESHOLD) {
    didDrag = true;
  }
  fabPos.value = clampFabPos(dragStartPos.x + dx, dragStartPos.y + dy);
}

function onFabPointerUp(e) {
  if (fabPointerId !== e.pointerId) return;
  try {
    e.currentTarget.releasePointerCapture?.(e.pointerId);
  } catch { /* ignore */ }
  fabPointerId = null;
  fabDragging.value = false;

  if (didDrag) {
    fabSuppressClick.value = true;
    fabPos.value = snapFabToNearestEdge(fabPos.value.x, fabPos.value.y);
    saveFabPos();
    didDrag = false;
  }
}

function onFabClick(e) {
  if (fabSuppressClick.value) {
    fabSuppressClick.value = false;
    e.preventDefault();
    e.stopPropagation();
    return;
  }
  openForm(e.currentTarget);
}

function onFilesPicked(e) {
  const input = e.target;
  const picked = input?.files ? Array.from(input.files) : [];
  input.value = '';
  addAttachments(picked);
}

function removeAttachment(index) {
  if (submitting.value || receipt.value) return;
  const entry = attachmentFiles.value[index];
  releasePreview(entry);
  attachmentFiles.value = attachmentFiles.value.filter((_, i) => i !== index);
  if (attachmentFiles.value.length <= maxFiles) {
    attachmentError.value = '';
  }
}

function openForm(trigger, prefilled = false) {
  if (submitting.value || showForm.value || !beginDraft(prefilled)) return;
  composerTrigger = trigger === document.body ? fabButton.value : trigger;
  showForm.value = true;
  submitError.value = '';
  clearReceipt();
  attachmentError.value = '';
  loadOpenOnPage();
}

// F13: show the reporter's own unfinished reports on this page so the same issue is added to, not re-sent.
const openOnPage = ref([]);
const recentReports = ref(null);
const pendingReceipt = ref(null);
const checkingReceipt = ref(false);
const canCheckReceipt = computed(() => Boolean(!roleDenied.value && pendingReceipt.value?.page && pendingReceipt.value.branchId));
const draftMessage = computed(() => {
  if (!roleDenied.value || receipt.value || submitting.value) return submitError.value;
  // A denied lookup says nothing about whether an earlier write was accepted.
  return pendingReceipt.value
    ? '操作身分已失效，尚未確認是否收到。請先複製回報內容，重新登入後到「意見與建議」核對，先別重送。'
    : '目前的操作身分已失效，這次沒有送出。請先複製回報內容，再重新登入。';
});

let openOnPageRequest = 0;

function clearOpenOnPage() {
  openOnPageRequest++;
  openOnPage.value = [];
  checkingReceipt.value = false;
}

function blockDeniedRole() {
  roleDenied.value = true;
  clearOpenOnPage();
}

function clearReceipt() {
  clearOpenOnPage();
  pendingReceipt.value = null;
  receipt.value = null;
}

function unconfirmed(attempt) {
  clearReceipt();
  pendingReceipt.value = attempt;
  submitError.value = '尚未確認是否收到。已保留草稿，請先核對回報。';
}

async function loadOpenOnPage(check = false) {
  if (check && (!canCheckReceipt.value || checkingReceipt.value || submitting.value)) return;
  const context = draft.value;
  if (!currentDraft(context)) return;
  const requestId = ++openOnPageRequest;
  const { branchId, page } = check ? pendingReceipt.value : context;
  openOnPage.value = [];
  if (!branchId || !page || !campusStillAllowed(context, branchId)) return;
  const activeDraft = () => showForm.value && !receipt.value && currentDraft(context);
  const current = () => requestId === openOnPageRequest && activeDraft();
  checkingReceipt.value = check;
  try {
    const rows = await fetchOpenReportsOnPage(branchId, page, context.reporter);
    if (!current()) return;
    openOnPage.value = rows;
    if (check) {
      submitError.value = rows.length
        ? '請比對本頁回報，這次沒有重送。'
        : '本頁沒有找到近期回報，仍無法確認。請到「意見與建議」核對。';
      await nextTick();
      if (current() && rows.length) recentReports.value?.focus();
    }
  } catch (error) {
    // A new lookup supersedes old rows, but a role denial still applies to this unconfirmed draft.
    if (error?.code === 'acting_context_denied' && activeDraft()) blockDeniedRole();
    else if (check && current()) submitError.value = '暫時無法核對。內容仍保留，沒有重送。';
  } finally {
    if (requestId === openOnPageRequest) checkingReceipt.value = false;
  }
}

function openExistingReport(bugId) {
  requestCloseForm(bugId);
}

function openFilePicker() {
  if (submitting.value || receipt.value) return;
  fileInputRef.value?.click();
}

function addAttachments(files, source = 'file') {
  if (submitting.value || receipt.value) return;
  const normalized = source === 'paste'
    ? Array.from(files || []).map((file) => namePastedImage(file)).filter(Boolean)
    : Array.from(files || []);
  if (!normalized.length) return;

  const { accepted, errors } = validateBugAttachments(normalized, attachmentFiles.value.length);
  attachmentError.value = errors.join('；');
  if (!accepted.length) return;

  const entries = accepted.map((file) => ({
    id: `attachment-${Date.now()}-${attachmentSequence++}`,
    file,
    previewUrl: createPreviewUrl(file),
  }));
  attachmentFiles.value = [...attachmentFiles.value, ...entries];
}

function createPreviewUrl(file) {
  if (typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') return '';
  return URL.createObjectURL(file);
}

function releasePreview(entry) {
  if (!entry?.previewUrl || typeof URL === 'undefined' || typeof URL.revokeObjectURL !== 'function') return;
  URL.revokeObjectURL(entry.previewUrl);
}

function clearAttachments() {
  attachmentFiles.value.forEach(releasePreview);
  attachmentFiles.value = [];
}

function closeForm() {
  draft.value = null;
  roleDenied.value = false;
  submitting.value = false;
  showForm.value = false;
  confirmDiscard.value = false;
  pendingReportId = null;
  clearAttachments();
  attachmentDragDepth = 0;
  attachmentDragging.value = false;
  title.value = '';
  description.value = '';
  occurrenceAt.value = '';
  relatedReference.value = '';
  clearReceipt();
  severity.value = 'medium';
  feedbackType.value = 'bug';
  submitError.value = '';
  attachmentError.value = '';
}

function openSubmittedReport() {
  if (!currentDraft(draft.value)) return;
  const bugId = receipt.value.id;
  closeForm();
  emit('open-bugs', bugId);
}

function onPaste(event) {
  const files = extractImageFiles(event.clipboardData);
  if (!files.length) return;
  event.preventDefault();
  addAttachments(files, 'paste');
}

function hasFilesInTransfer(dataTransfer) {
  return Array.from(dataTransfer?.types || []).includes('Files')
    || Array.from(dataTransfer?.items || []).some((item) => item?.kind === 'file');
}

function onDragEnter(event) {
  if (submitting.value || receipt.value) return;
  if (!hasFilesInTransfer(event.dataTransfer)) return;
  attachmentDragDepth += 1;
  attachmentDragging.value = true;
}

function onDragOver(event) {
  if (hasFilesInTransfer(event.dataTransfer)) {
    event.dataTransfer.dropEffect = 'copy';
  }
}

function onDragLeave(event) {
  if (!hasFilesInTransfer(event.dataTransfer)) return;
  attachmentDragDepth = Math.max(0, attachmentDragDepth - 1);
  if (attachmentDragDepth === 0) attachmentDragging.value = false;
}

function onDrop(event) {
  attachmentDragDepth = 0;
  attachmentDragging.value = false;
  addAttachments(extractTransferFiles(event.dataTransfer), 'drop');
}

function onWindowResize() {
  fabPos.value = snapFabToNearestEdge(fabPos.value.x, fabPos.value.y);
}

// in-app #446: other screens (e.g. the student ledger) open the form pre-filled with IDs for something staff cannot fix themselves.
function onOpenRequest(event) {
  if (showForm.value) return;
  if (props.currentPageKey === 'calendar' && event.target?.matches?.('[data-calendar-feedback]')) {
    openForm(event.target);
    return;
  }
  const d = event?.detail || {};
  openForm(document.activeElement, true);
  if (!draft.value) return;
  description.value = String(d.description || '').slice(0, 2000);
  relatedReference.value = String(d.relatedReference || '').slice(0, 300);
  if (d.source === 'course-manager' && draft.value.page === 'course-mgmt') {
    draft.value.initialReference = relatedReference.value;
  }
  feedbackType.value = 'bug';
}

onMounted(() => {
  fabPos.value = loadFabPos();
  window.addEventListener('storage', onSessionChange);
  window.addEventListener('resize', onWindowResize);
  window.addEventListener('alltrue-open-bug-report', onOpenRequest);
  emit('ready');
});

onBeforeUnmount(() => {
  draft.value = null;
  window.removeEventListener('storage', onSessionChange);
  window.removeEventListener('resize', onWindowResize);
  window.removeEventListener('alltrue-open-bug-report', onOpenRequest);
  emit('gone');
  clearAttachments();
});

function screenshotNotice(result, count) {
  if (!count) return '';
  const failed = result.attachment_errors;
  if (!Number.isInteger(failed) || failed < 0 || failed > count) return '無法確認截圖是否存好。請打開回報核對。';
  if (failed) return `有 ${failed} 張截圖未能確認。請查看回報，必要時留言補充。`;
  // A deduplicated POST may keep existing attachments and skip the entire new batch.
  if (result.duplicate) return '請核對原回報的截圖。這次選的圖片不一定有加入。';
  return '';
}

async function doSubmit() {
  if (!canSubmit.value || submitting.value || checkingReceipt.value || receipt.value) return;
  const context = draft.value;
  if (!currentDraft(context)) return;
  submitting.value = true;
  let attempt = null;
  submitError.value = '';

  try {
    const { sourceBranch, branchId: reportBranchId, page, pageUrl, campusContext } = context;
    const basePayload = {
      title: title.value.trim() || defaultTitle(),
      description: description.value.trim(),
      severity: severity.value,
      page_key: page,
      files: attachmentFiles.value.map(entry => entry.file),
    };
    const clientInfo = {
      userAgent: navigator.userAgent,
      screenSize: `${window.innerWidth}x${window.innerHeight}`,
      timestamp: new Date().toISOString(),
      timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone || null,
      occurrenceAt: occurrenceAt.value || null,
      relatedReference: (relatedReference.value.trim() || '').slice(0, 300) || null,
      feedbackType: feedbackType.value,
      buildSha: await getBuildSha(),
    };
    if (!currentDraft(context) || roleDenied.value) return;
    // The server may redirect a report to another campus. Never carry the old campus's record there.
    const submitForBranch = branchId => {
      if (!campusStillAllowed(context, branchId)) {
        blockDeniedRole();
        throw new Error('分校權限已變更，請重新確認。');
      }
      if (sourceBranch !== branchId && (context.prefilled || basePayload.files.length || clientInfo.relatedReference)) {
        throw new Error('這份回報含有原分校資料，未改送其他分校。已保留草稿，請確認原分校權限。');
      }
      attempt = { branchId, page };
      return submitBugReport({
        ...basePayload,
        branch_id: branchId,
        url: sourceBranch === branchId ? pageUrl.href : pageUrl.origin + '/',
        client_info: fitClientInfo({
          ...clientInfo,
          ...(sourceBranch === branchId ? campusContext : { pageSnapshot: null }),
          route: { page: page || null, branchId: branchId || null },
        }),
      }, context.reporter);
    };
    let result;
    try {
      result = await submitForBranch(pendingReceipt.value?.branchId || reportBranchId);
    } catch (err) {
      if (!currentDraft(context)) return;
      if (!roleDenied.value && err.code === 'campus_not_authorized' && Array.isArray(err.allowed_campus_ids) && err.allowed_campus_ids.length > 0) {
        result = await submitForBranch(Number(err.allowed_campus_ids[0]));
      } else {
        throw err;
      }
    }

    if (!currentDraft(context)) return;
    if (!Number.isSafeInteger(result?.id) || result.id <= 0) {
      unconfirmed(attempt);
      return;
    }
    clearReceipt();
    receipt.value = {
      id: result.id, duplicate: result.duplicate === true,
      notice: screenshotNotice(result, basePayload.files.length),
    };
    title.value = '';
    description.value = '';
    occurrenceAt.value = '';
    relatedReference.value = '';
    severity.value = 'medium';
    feedbackType.value = 'bug';
    if (!receipt.value.notice) clearAttachments();
    window.dispatchEvent(new CustomEvent('alltrue-refresh-badges'));
    nextTick(() => trackReportButton.value?.$el?.focus({ preventScroll: true }));
  } catch (e) {
    if (!currentDraft(context)) return;
    if (e?.code === 'report_unconfirmed') unconfirmed(attempt);
    else if (e?.code === 'acting_context_denied') blockDeniedRole();
    else submitError.value = '提交失敗：' + (e?.message || '請稍後再試');
  } finally {
    if (context === draft.value) submitting.value = false;
  }
}
</script>

<style scoped>
.fab {
  position: fixed; z-index: 900;
  width: 52px; height: 52px; border-radius: 50%;
  background: var(--primary); color: var(--ds-canvas); border: none;
  box-shadow: 0 4px 12px rgba(0,0,0,0.2);
  cursor: grab; touch-action: none;
  display: flex; align-items: center; justify-content: center;
  will-change: transform;
  transition: left 0.35s cubic-bezier(0.22, 1, 0.36, 1), top 0.35s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.2s;
}
.fab:hover { transform: scale(1.08); box-shadow: 0 6px 20px rgba(0,0,0,0.25); }
.fab.dragging { cursor: grabbing; transform: none; transition: none; }
.fab .material-symbols-outlined { font-size: 26px; }

.bug-report-form {
  min-width: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 12px 16px 16px;
  font-size: var(--tpl-text-body);
  line-height: 1.5;
}

label {
  display: block; margin-bottom: 4px; margin-top: 12px;
  font-size: var(--tpl-text-body); font-weight: 600;
}
.required { color: var(--danger); }
.optional { color: var(--ds-ink-mute); font-size: var(--tpl-text-caption); font-weight: normal; }
.form-input, .form-select, .form-textarea {
  box-sizing: border-box; min-width: 0; width: 100%; min-height: 44px;
  padding: 8px 12px; border: 1px solid var(--border);
  border-radius: 8px; font: inherit;
}
.form-textarea { resize: vertical; }
.open-on-page {
  margin: 0 0 12px;
  padding: 8px 12px;
  border: 1px solid var(--border);
  border-radius: 8px;
  font-size: var(--tpl-text-caption);
}
.open-on-page p { margin: 0 0 4px; }
.open-on-page ul { margin: 0; padding-left: 18px; }
.open-on-page-link {
  display: block; max-width: 100%; height: auto; white-space: normal;
  min-height: 44px;
  padding: 4px 0;
  border: 0;
  background: none;
  color: var(--ds-primary-text, inherit);
  font: inherit;
  text-align: left;
  overflow-wrap: anywhere;
  text-decoration: underline;
  cursor: pointer;
}
.feedback-type {
  min-width: 0;
  margin: 16px 0 0;
  padding: 0;
  border: 0;
}
.feedback-type legend {
  padding: 0;
  font-weight: 600;
}
.feedback-type-options {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
  margin-top: 6px;
}
.feedback-type-option {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  min-height: 70px;
  margin: 0;
  padding: 10px;
  border: 1px solid var(--border);
  border-radius: 8px;
  background: var(--card-bg);
  cursor: pointer;
}
.feedback-type-option.selected {
  border-color: var(--ds-primary);
  background: var(--ds-primary-wash);
}
.feedback-type-option input {
  width: 18px;
  height: 18px;
  flex: 0 0 auto;
  padding: 0;
  margin-top: 2px;
  accent-color: var(--ds-primary);
}
.feedback-type-option span {
  min-width: 0;
  display: grid;
  gap: 3px;
}
.feedback-type-option small {
  color: var(--ds-ink-mute);
  font-size: var(--tpl-text-caption);
  font-weight: 400;
  line-height: 1.4;
}
.description-hint {
  margin: 5px 0 0; color: var(--ds-ink-mute); font-size: var(--tpl-text-caption);
}
.triage-context {
  margin-top: 12px; padding: 2px 12px 10px; border: 1px solid var(--border);
  border-radius: 8px; background: var(--ds-canvas-soft);
}
.triage-context label:first-child { margin-top: 8px; }

.sr-only {
  position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
  overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0;
}
.attachment-dropzone {
  display: grid; justify-items: center; gap: 4px; padding: 16px 12px; margin-top: 6px;
  border: 1px dashed var(--ds-primary); border-radius: 8px;
  background: var(--ds-canvas-soft); color: var(--ds-ink-mute);
  cursor: pointer; text-align: center;
}
.attachment-dropzone:hover,
.attachment-dropzone:focus-visible,
.attachment-dropzone.is-dragging {
  border-color: var(--ds-primary-deep); background: var(--ds-primary-wash); outline: none;
}
.attachment-dropzone .material-symbols-outlined { font-size: 24px; color: var(--ds-primary-text); }
.dropzone-link { color: var(--ds-primary-text); font-weight: 600; }
.dropzone-or { color: var(--ds-ink-mute); }
.attachment-dropzone small { color: var(--ds-ink-mute); font-size: var(--tpl-text-caption); }
.attachment-error { margin-top: 6px; color: var(--danger); overflow-wrap: anywhere; }
.attachment-count {
  margin-top: 6px; color: var(--ds-ink-mute); font-size: var(--tpl-text-caption);
  text-align: right; font-variant-numeric: tabular-nums;
}
.attachment-previews { margin-top: 6px; font-size: var(--tpl-text-caption); }
.att-row {
  display: flex; align-items: center; justify-content: space-between; gap: 8px;
  padding: 4px 0; border-bottom: 1px solid var(--border);
}
.att-preview {
  width: 36px; height: 36px; object-fit: cover; flex-shrink: 0;
  border-radius: 6px; border: 1px solid var(--border);
}
.att-name { min-width: 0; overflow-wrap: anywhere; color: var(--text-light); }
.att-remove {
  flex-shrink: 0; min-width: 44px; min-height: 44px; padding: 4px 12px;
  font-size: var(--tpl-text-caption); border: 1px solid var(--border);
  border-radius: 6px; background: var(--card-bg); cursor: pointer;
}

.context-info {
  display: flex; align-items: center; gap: 6px; margin-top: 14px;
  padding: 8px 12px; background: var(--ds-canvas-soft); border-radius: 8px;
  font-size: var(--tpl-text-caption); color: var(--text-light);
}
.context-info .material-symbols-outlined { font-size: 18px; }
.context-info strong { min-width: 0; overflow-wrap: anywhere; }

.btn-cancel, .btn-submit {
  min-height: 44px;
  height: auto;
  font-size: var(--tpl-text-body);
  white-space: normal;
}

.success-msg {
  margin-top: 12px;
  color: var(--success); font-weight: 600;
}
.submission-success {
  display: flex; flex-direction: column; align-items: flex-start; gap: 8px;
  padding: 16px; margin-top: 4px; border: 1px solid var(--success);
  border-radius: 10px; background: var(--ds-success-wash, var(--card-bg));
}
.submission-success.receipt-notice {
  color: var(--text); border-color: var(--border); background: var(--ds-canvas-soft);
}
.receipt-previews { max-width: 100%; overflow-wrap: anywhere; }
.receipt-previews summary { min-height: 44px; padding-block: 10px; cursor: pointer; }
.receipt-previews img { display: block; max-width: 100%; height: auto; margin-bottom: 8px; }
.success-description { margin: 0; color: var(--text-light); }
.success-track-button { margin-top: 2px; }
.error-msg {
  max-height: 20dvh; overflow-y: auto; overflow-wrap: anywhere;
  color: var(--ds-danger-text); font-size: var(--tpl-text-caption);
}
.receipt-hint { color: var(--text); }

@media (min-width: 640px) {
  .bug-report-form { padding-inline: 24px; }
}

@media (max-width: 768px) {
  .fab { width: 48px; height: 48px; }
  .feedback-type-options { grid-template-columns: 1fr; }
  .feedback-type-option { min-height: 0; }
}

@media (max-width: 640px) {
  .form-input, .form-select, .form-textarea {
    /* Preserve the global iOS zoom floor while honoring the selected font size. */
    font-size: max(16px, var(--tpl-text-body)) !important;
  }
}
</style>
