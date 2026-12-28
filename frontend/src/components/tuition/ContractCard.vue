<template>
  <article :class="['contract', 'tw:grid tw:gap-3 tw:rounded-2xl tw:border tw:border-solid tw:bg-card tw:p-4 tw:text-tpl-body tw:text-foreground', focused ? 'contract--focused tw:border-2 tw:border-primary' : 'tw:border-border']" :data-testid="`contract-card-${course.id}`">
    <!-- Step 5: one line when collapsed (科目・期間 | 剩幾堂 | 狀態 | 主按鈕 | ••• | ▸); the opened contract starts expanded. -->
    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-2" data-testid="contract-line">
      <h5 class="tw:m-0 tw:min-w-0 tw:flex-[1_1_10rem] tw:text-tpl-body tw:font-semibold">
        <button type="button" class="tw:inline-flex tw:min-h-11 tw:max-w-full tw:cursor-pointer tw:items-baseline tw:gap-1.5 tw:border-0 tw:bg-transparent tw:p-0 tw:text-left tw:font-[inherit] tw:text-[length:inherit] tw:text-inherit tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50" :aria-expanded="open" :aria-controls="open ? bodyId : undefined" :aria-describedby="packageCloseNoticeId || undefined" data-testid="contract-toggle" @click="open = !open">
          <span aria-hidden="true">{{ open ? '▾' : '▸' }}</span>{{ title }}
        </button>
      </h5>
      <span v-if="!open && !isMonthly && state === 'ready'" class="tw:whitespace-nowrap tw:text-tpl-body tw:text-tpl-secondary" data-testid="contract-left-line">{{ leftLabel }} {{ leftCount }} 堂</span>
      <StatusBadge v-if="packageCloseNoticeId && pill?.text !== '共用方案'" class="tw:whitespace-normal" data-testid="contract-shared-close-marker">共用方案</StatusBadge>
      <StatusBadge v-if="pill" :tone="pill.tone" :class="pill.tone === 'success' && QUIET" data-testid="contract-pill">{{ pill.text }}</StatusBadge>
      <Button type="button" v-if="primary === 'confirm'" :class="control.row" :disabled="busy" data-testid="contract-confirm" @click="openConfirm">確認入帳</Button>
      <Button type="button" v-else-if="primary === 'record'" variant="outline" :class="[control.row, 'tw:text-foreground']" data-testid="contract-record" @click="$emit('record', course)">登記這筆</Button>
      <Button type="button" v-else-if="primary === 'issue'" variant="outline" :class="[control.row, 'tw:text-foreground']" data-testid="contract-issue" @click="emit('issue', billDraft)">開帳單 {{ money(billDraft.amount) }}</Button>
      <ActionMenu v-if="menuGroups.length" :groups="menuGroups" :label="`${course.subject || '課程'} 的更多操作`" trigger-class="contract__more" @select="onMenu" />
    </div>
    <div v-if="rowActions?.settleBlockedReason && (!packageCloseNoticeId || rowActions.packageCloseReview)" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
      <p v-if="!packageCloseNoticeId" :id="`contract-package-close-${course.id}`" :class="warnClass" data-testid="contract-package-close">{{ rowActions.settleBlockedReason }}</p>
      <Button
        v-if="rowActions.packageCloseReview"
        type="button"
        variant="outline"
        :class="[control.row, 'tw:text-foreground']"
        :aria-describedby="packageCloseNoticeId || `contract-package-close-${course.id}`"
        data-testid="contract-package-close-review"
        @click="emit('row-action', 'packageCloseReview')"
      >{{ course.package_id ? '結束整個方案' : '回報給總部' }}</Button>
    </div>
    <p v-for="w in (open ? [] : warnings)" :key="w.testid" :class="warnClass" :data-testid="w.testid">{{ w.text }}</p>
    <p v-if="actionError" :class="errorClass" role="alert">{{ actionError }}</p>
    <!-- Dialog owner stays mounted while collapsed so the ••• items can open it. -->
    <LegacyPaidFlagActions v-show="open" v-if="legacyResolvable" ref="legacyRef" hide-buttons :course-id="Number(course.id)" :has-confirmed-report="hasConfirmedReport" :shared-package="Boolean(course.package_id) || course.in_package === true" @backfill="emit('legacy-backfill', course)" @resolved="emit('changed')" />

    <div v-if="open" :id="bodyId" class="tw:grid tw:gap-3" data-testid="contract-body">
    <header class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-3 tw:gap-y-1">
      <span v-if="courseRef" :class="[mutedClass, 'tw:tabular-nums']" data-testid="contract-ref">{{ courseRef }}</span>
      <span v-if="focused" class="tw:text-tpl-body tw:font-semibold tw:text-foreground" data-testid="contract-focused">你點開的這門課</span>
      <span :class="mutedClass">{{ modeLine }}</span>
    </header>

    <!-- Excel card: pay date + amount on top, remaining lessons as the big number (spec 2.3). -->
    <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3" data-testid="contract-excel">
      <div class="tw:grid tw:min-w-0 tw:gap-0.5 tw:text-pretty">
        <p v-if="legacyUnverified" class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary" data-testid="contract-legacy-unverified">{{ LEGACY_FLAG_UNVERIFIED_HELP }}</p>
        <p v-else-if="payLineText" class="tw:m-0 tw:text-tpl-body tw:font-semibold" data-testid="contract-last-payment">{{ payLineText }}</p>
        <!-- in-app #414 / #4155: contract Charge is not the bill total — show both, never reprice the bill -->
        <p v-if="contractCharge != null" :class="mutedClass" data-testid="contract-charge">合約金額 {{ money(contractCharge) }}</p>
        <p v-if="amountsLine" :class="mutedClass" data-testid="contract-amounts">{{ amountsLine }}</p>
      </div>
      <p v-if="memberLine" :class="mutedClass" data-testid="contract-package-members">{{ memberLine }}</p>
      <p v-if="!isMonthly && state === 'ready'" class="tw:m-0 tw:whitespace-nowrap tw:text-tpl-body" data-testid="contract-left">{{ leftLabel }} <strong class="tw:text-tpl-unit tw:tabular-nums">{{ leftCount }}</strong> 堂</p>
    </div>

    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1.5 tw:text-tpl-body" data-testid="contract-money">
      <span v-if="noObligation" :class="mutedClass">輔導課不用繳費</span>
      <span v-else-if="waived" :class="mutedClass" data-testid="contract-waived">{{ WAIVED_LABEL }}</span>
      <!-- F-3: a shared package is one obligation. A follower shows no 未繳 / 還沒開帳單 of its own, only where to pay. -->
      <span v-else-if="followerPointer" :class="mutedClass" data-testid="contract-shared-follower">{{ sharedLeadSubject ? `共用方案，請到「${sharedLeadSubject}」卡處理收款` : '共用方案，請到同方案另一張卡處理收款' }}</span>
      <span v-else-if="nothingTaught" :class="mutedClass" data-testid="contract-nothing-taught">沒有要收的費用</span>
      <span v-else-if="outstanding > 0">未繳 <strong class="due tw:tabular-nums tw:text-[var(--ds-danger-text)]">{{ money(outstanding) }}</strong></span>
      <span v-else-if="!course.paid && !fullyCollected" :class="mutedClass">還沒開帳單</span>
      <span v-else-if="!legacyUnverified">已收</span>
      <StatusBadge v-if="pendingReport" tone="warning" class="tw:whitespace-normal">待確認入帳 {{ money(pendingReport.amount) }}{{ pendingReport.date ? `（${shortDate(pendingReport.date)} 家長回報）` : '' }}</StatusBadge>
      <!-- #4765: taught lessons fall outside the contract dates; billing cannot price them, so no 登記這筆 / 繳費單 until the dates are fixed. -->
      <span v-if="outsideDates.length" :class="mutedClass" data-testid="contract-outside">{{ outsideText }}</span>
      <!-- #5703: the server will refuse 登記 (these lessons' month already has a bill); show its reason, offer no 登記這筆. -->
      <span v-if="recordBlock" :class="mutedClass" data-testid="contract-record-block">{{ recordBlock }}</span>
      <span v-if="slipReasonShown" :id="`contract-slip-reason-${course.id}`" :class="mutedClass" data-testid="contract-slip-reason">{{ slipState.reason }}</span>
    </div>

    <!-- #4115 / Founder Q2 = A + D3: display only. A different amount alone is no reason to void, so no void action here. -->
    <div v-if="rateNote" class="tw:grid tw:gap-1 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3 tw:text-tpl-body" data-testid="contract-rate-note">
      <p class="tw:m-0">開單時金額 {{ money(rateNote.issued) }} ／ 目前課程金額 {{ money(rateNote.current) }}</p>
      <p :class="mutedClass">帳單金額不會隨課程金額變動。</p>
    </div>

    <div class="tw:grid tw:gap-2 tw:rounded-2xl tw:bg-muted tw:px-4 tw:py-3">
      <template v-if="!editing">
        <p v-if="memo" class="tw:m-0 tw:whitespace-pre-wrap tw:text-tpl-body tw:[overflow-wrap:anywhere]" data-testid="contract-memo">{{ memo }}</p>
        <p v-else :class="mutedClass">沒有合約備註</p>
      </template>
      <template v-else>
        <Textarea v-model="draft" :rows="3" aria-label="合約備註" class="tw:bg-background tw:text-tpl-body tw:md:text-tpl-body" data-testid="contract-memo-input" />
        <div class="tw:flex tw:flex-wrap tw:gap-2">
          <Button type="button" :class="control.row" :disabled="saving" :aria-busy="saving || undefined" data-testid="contract-memo-save" @click="saveMemo">{{ saving ? '儲存中…' : '儲存' }}</Button>
          <Button type="button" variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="saving" @click="editing = false">取消</Button>
        </div>
      </template>
      <p v-if="memoError" :class="errorClass">{{ memoError }}</p>
    </div>

    <p v-if="state === 'loading'" :class="mutedClass">上課日載入中…</p>
    <p v-else-if="state === 'error'" :class="mutedClass">
      上課日載入失敗，金額不受影響。
      <Button type="button" variant="link" class="tw:h-auto tw:min-h-11 tw:px-2 tw:text-tpl-body tw:font-semibold" @click="load">重試</Button>
    </p>
    <template v-else>
      <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-pretty" data-testid="contract-summary">
        <!-- in-app #472: 共 = 已上 + 還沒上; leave / cancelled lessons are listed but never counted as lessons. -->
        <template v-if="poolLeft != null">這門課已上 {{ heldCount }}・已排 {{ upcomingCount }}</template><template v-else>共 {{ heldCount + upcomingCount }} 堂・已上 {{ heldCount }}・還沒上 {{ upcomingCount }}</template><template v-if="notCountedCount">・請假／取消 {{ notCountedCount }} 次（不算堂數）</template>
      </p>
      <section v-for="m in months" :key="m.key">
        <h6 class="tw:m-0 tw:mb-1 tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary">{{ m.label }}<span v-if="m.summary" data-testid="contract-month-summary">　{{ m.summary }}</span></h6>
        <p v-if="isMonthly && monthLineText(m.key)" :class="[mutedClass, 'tw:mb-1']" data-testid="contract-month-pay">{{ monthLineText(m.key) }}</p>
        <ol class="tw:m-0 tw:grid tw:list-none tw:p-0">
          <li v-for="s in m.sessions" :key="s.class_session_id" class="tw:flex tw:min-h-11 tw:flex-wrap tw:items-center tw:gap-x-3 tw:gap-y-1 tw:border-b tw:border-border tw:py-1.5 tw:text-tpl-body" data-testid="contract-session">
            <span class="tw:min-w-28 tw:tabular-nums">{{ formatSessionDate(s.date) }}</span>
            <span class="tw:min-w-12 tw:tabular-nums tw:text-tpl-secondary">{{ s.start_time || '' }}</span>
            <span v-if="s.numberText" class="tw:font-semibold tw:tabular-nums" data-testid="contract-session-no">{{ s.numberText }}</span>
            <StatusBadge :tone="SESSION_TONES[statusTone(s.status)]">{{ STATUS_ZH[s.status] || '' }}</StatusBadge>
            <StatusBadge v-if="!noObligation && !(s.payment === 'no_invoice' && !billable(s))" :tone="PAY_TONES[s.payment]" :class="s.payment === 'paid' && QUIET" data-testid="contract-session-pay">{{ PAYMENT_LABELS[s.payment] }}</StatusBadge>
          </li>
        </ol>
      </section>
      <p v-if="unscheduled > 0" :class="mutedClass" data-testid="contract-unscheduled">還有 {{ unscheduled }} 堂還沒排日期</p>
    </template>
    </div>
    <RefundDialog v-if="canRefund" :open="refundOpen" :course-id="Number(course.id)" @close="refundOpen = false" @done="refundOpen = false; emit('changed')" />
    <ConfirmDialog
      :open="confirmOpen"
      title="確認入帳？"
      :description="`確認收到 ${money(pendingReport?.amount)}？確認後算「已收」。金額不對請取消，改按「退回」。`"
      confirm-label="確認入帳"
      @update:open="(v) => { if (!v) confirmOpen = false; }"
      @confirm="submitConfirm"
    />
    <FormDialog
      :open="rejectOpen"
      title="退回這筆繳費回報"
      description="退回後這筆回到未繳，不是退款。"
      submit-label="退回這筆"
      size="sm"
      submit-testid="contract-reject-submit"
      :submit-disabled="!rejectReason.trim()"
      data-testid="contract-reject-dialog"
      @update:open="(v) => { if (!v) rejectOpen = false; }"
      @submit="submitReject"
    >
      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label :for="`contract-reject-reason-${course.id}`">退回原因（家長會看到）</Label>
        <Textarea :id="`contract-reject-reason-${course.id}`" v-model="rejectReason" :rows="3" data-testid="contract-reject-reason" />
      </div>
    </FormDialog>
  </article>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { authedFetch } from '../../lib/authedFetch.js';
import { humanizeApiErrorMessage } from '../../lib/humanizeApiErrorMessage.js';
import { ConfirmDialog, FormDialog } from '@/components/app-overlay';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import ActionMenu from '../ActionMenu.vue';
import { StatusBadge, control } from '@/components/ui/page';
import RefundDialog from './RefundDialog.vue';
import LegacyPaidFlagActions from './LegacyPaidFlagActions.vue';
import { confirmReport, rejectReport } from '../../lib/paymentActions.js';
import { STATUS_ZH, statusTone, formatSessionDate } from '../../lib/billingDocumentView.js';
import { formatCourseRef } from '../../lib/studentBillingRows.js';
import { AMOUNT_PENDING_REASON, slipAvailability } from '../../lib/billingDocState.js';
import { LEGACY_FLAG_UNVERIFIED_HELP, TUITION_STATUS_CONFIG, WAIVED_LABEL, canResolveLegacyPaidFlag, finiteOrNull, isWaivedContract } from '../../lib/courseMoneyState.js';

const props = defineProps({
  course: { type: Object, required: true },
  // In-app #396: the course the billing panel was opened from.
  focused: { type: Boolean, default: false },
  // In-app #425: director/super_admin, same gate as 帳務中心 canViewBillingDocs.
  canViewDocs: { type: Boolean, default: false },
  hasInvoiceDocuments: { type: Boolean, default: false },
  outstanding: { type: Number, default: 0 },
  pendingReport: { type: Object, default: null },
  // Most recent non-void payment on this contract: { date: 'YYYY-MM-DD', amount }, or { legacyUnverified: true }
  // when only legacy metadata (PayDate / Paid flag) says paid and no payment record exists, or { waived: true } (#4150),
  // or { fullDiscount: true } when a 全額折扣 renewal bill settles the term (#4656).
  lastPayment: { type: Object, default: null },
  // Ready next-period draft from the existing monthly-drafts endpoint (offers 開帳單 in place).
  billDraft: { type: Object, default: null },
  // Invoice totals for this contract { due, received, owed } (sums of API fields; null = no invoice yet).
  amounts: { type: Object, default: null },
  // Monthly mode: { 'YYYY-MM': { due, paidDate, paidAmount } } from this contract's invoices.
  monthLines: { type: Object, default: () => ({}) },
  // #3753: another member of the same shared package carries the payment action.
  sharedFollower: { type: Boolean, default: false },
  // Subject of the member card that actually carries the package's 確認入帳 / 登記這筆 action.
  sharedLeadSubject: { type: String, default: '' },
  // F-3: on the card that carries a shared package's payment, the other members' subjects (one card, one 未繳).
  sharedMemberSubjects: { type: Array, default: () => [] },
  // #4115: { invoiceId, issued, current } from issuedBillRateNote(); null hides the note.
  rateNote: { type: Object, default: null },
  // Director/super_admin: may resolve a legacy-flag-only contract (Founder GO 2026-10-21).
  canResolveLegacy: { type: Boolean, default: false },
  hasConfirmedReport: { type: Boolean, default: false },
  // F-2: the list row's 確認入帳 opens the drawer with this card's confirm dialog already asking (once).
  autoConfirm: { type: Boolean, default: false },
  autoReject: { type: Boolean, default: false }, // list 退回: ask for the reason straight away
  // F-5a1: { waive, void, settle } booleans the page derives from the same alert row and rules the old table used.
  rowActions: { type: Object, default: null },
  packageCloseNoticeId: { type: String, default: '' },
  // Remembered by the drawer so a reload keeps the card open.
  expanded: { type: Boolean, default: false },
});
const emit = defineEmits(['changed', 'record', 'issue', 'confirmed', 'slip', 'legacy-backfill', 'row-action', 'toggle', 'show-invoice-documents']);

// Billing redesign PRD v2 D16: whether the money for each lesson is in.
const PAYMENT_LABELS = { paid: '已收', partial: '繳了一部分', unpaid: '未繳', no_invoice: '還沒開帳單' };
const PAY_TONES = { paid: 'success', partial: 'warning', unpaid: 'danger' };
const SESSION_TONES = { done: 'success', warn: 'warning' };
// 已收 stays quiet (text + dot, no wash): StatusBadge has no quiet variant, so the wash and padding are dropped here.
const QUIET = 'tw:bg-transparent tw:px-0';
const mutedClass = 'tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:text-pretty';
const warnClass = 'tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-pretty tw:text-[var(--ds-warning-text)]';
const errorClass = 'tw:m-0 tw:text-tpl-body tw:text-pretty tw:text-[var(--ds-danger-text)]';
const HELD = ['attended', 'completed', 'late', 'absent'];
const UPCOMING = ['scheduled', 'rescheduled', 'expected'];
// A leave / cancelled lesson is not billable, so it never reads 還沒開帳單.
const billable = (s) => HELD.includes(s.status) || UPCOMING.includes(s.status);

const state = ref('loading');
const data = ref(null);
const memo = ref('');
const editing = ref(false);
const draft = ref('');
const saving = ref(false);
const memoError = ref('');

const sessions = computed(() => data.value?.sessions || []);
const unscheduled = computed(() => Number(data.value?.unscheduled_count || 0));
const heldCount = computed(() => sessions.value.filter((s) => HELD.includes(s.status)).length);
const upcomingCount = computed(() => sessions.value.filter((s) => UPCOMING.includes(s.status)).length + unscheduled.value);
// in-app #686: a shared-plan course has no count of its own; the server sends the plan's remaining lessons.
// null means "not a shared plan" (finiteOrNull would read it as 0); a real 0 means the plan is used up.
const poolLeft = computed(() => (data.value?.package_remaining_sessions == null ? null : finiteOrNull(data.value.package_remaining_sessions)));
const leftCount = computed(() => poolLeft.value ?? upcomingCount.value);
const leftLabel = computed(() => (poolLeft.value != null ? '共用方案剩' : '剩'));
const notCountedCount = computed(() => sessions.value.filter((s) => !billable(s)).length);

// in-app #457: a monthly contract whose bills are all paid (due > 0, nothing owed) and has no billable lesson left
// without a bill is collected, whatever the legacy Paid flag says; the server refuses 登記這筆 there (nothing owed).
const fullyCollected = computed(() => isMonthly.value && state.value === 'ready' && Number(props.amounts?.due) > 0
  && props.outstanding <= 0 && !sessions.value.some((s) => billable(s) && s.payment === 'no_invoice'));

const dateOnly = (d) => (d ? String(d).slice(0, 10).replaceAll('-', '/') : '');
// in-app #552: a 堂數制 contract's registered dates are a plan (lessons can be carried in from before, or run on
// after); once its lessons are known the title says when they really run, so it agrees with the list under it.
// A monthly contract is billed by its dates and keeps them.
const title = computed(() => {
  const c = data.value || props.course;
  const start = c.start_date ?? props.course.start_date;
  const end = c.end_date ?? props.course.end_date;
  const lessonDates = isMonthly.value ? [] : sessions.value.filter(billable).map((s) => String(s.date || '').slice(0, 10)).filter(Boolean).sort();
  const last = lessonDates[lessonDates.length - 1];
  // Lessons still to be put on the calendar: the last real day is not known yet, so the registered end stays if later.
  const to = !last ? end : (unscheduled.value && end && String(end).slice(0, 10) > last ? end : last);
  const range = [dateOnly(lessonDates[0] || start), dateOnly(to)].filter(Boolean).join('–');
  return range ? `${c.subject || '課程'}・${range}` : (c.subject || '課程');
});
// Founder 2026-10-15 (Q9=A, #3982): same 「課程 000123」 reference the tables show (plan D11 note).
const courseRef = computed(() => {
  const ref = formatCourseRef(props.course.id);
  return ref === formatCourseRef(null) ? '' : ref;
});
const modeLine = computed(() => ((data.value?.schedule_mode || props.course.schedule_mode) === 'date'
  ? '月結：每個月依當月上課日收費'
  : '堂數制：先買堂數，上一堂扣一堂'));

const isMonthly = computed(() => (data.value?.schedule_mode || props.course.schedule_mode) === 'date');
// 退費 (issue 4843) only for an open lesson-count contract with money in; the server re-checks everything.
const refundOpen = ref(false);
const canRefund = computed(() => !isMonthly.value && Number(props.amounts?.received) > 0 && !props.course.closed_reason && !props.course.stop);
// Server `current_contract_charge` only (AccountingController::currentContractCharge). It is null for a monthly contract
// or a package member, whose stored Charge is no contract price: in-app #432 showed a monthly Charge as 合約金額.
const contractCharge = computed(() => {
  if (noObligation.value) return null; // in-app #475: a tutoring course has no price to show
  const raw = props.course?.current_contract_charge;
  if (raw == null || raw === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) && n >= 0 ? n : null;
});
// in-app #500: a bill that is NT$0 all round is not a billing line. Tutoring / waived / full-discount cards already
// say why in the rows around it; anything else gets one short reason instead of a bare 應收 0・已收 0・未繳 0.
const amountsLine = computed(() => {
  const a = props.amounts;
  if (!a || followerPointer.value) return '';
  if (!a.due && !a.received && !a.owed) {
    if (nothingTaught.value) return '';
    return noObligation.value || waived.value || props.lastPayment?.fullDiscount || props.course.free_gift_settled === true || props.course.full_discount_settled === true ? '' : '金額未填';
  }
  const summary = `本合約帳單 應收 ${money(a.due)}・已收 ${money(a.received)}`;
  return repeatsUnpaidAmount.value ? summary : `${summary}・未繳 ${money(a.owed)}`;
});
const shortDate = (d) => { const p = String(d).slice(5, 10).split('-'); return p.length === 2 ? `${Number(p[0])}/${Number(p[1])}` : ''; };
// Same source as the printed receipt (confirmed receipts, then non-void invoice payments; never "fixed" here).
// #4150: legacy metadata alone is not a payment, so it reads 需核對, never 繳費日 (tutoring has nothing to collect).
// #4150 review: a waiver (server ContractMoneyState::isWaived; a real one keeps Paid=0) is terminal, so no unpaid controls.
const waived = computed(() => isWaivedContract(props.course));
const legacyUnverified = computed(() => props.lastPayment?.legacyUnverified === true && !noObligation.value);
// Same scope the server allows (PaymentReportController::legacyFlagRefusal): any contract flagged paid with no report
// waiting for review. An open bill is fine: the server collects against it and caps the amount by its balance.
// F-3: same condition the follower pointer always used.
const followerPointer = computed(() => props.sharedFollower && !noObligation.value && !waived.value
  && (props.outstanding > 0 || !props.course.paid || legacyUnverified.value));
const memberLine = computed(() => (props.sharedMemberSubjects.length && !props.sharedFollower
  ? `共用方案：和「${props.sharedMemberSubjects.join('」「')}」一起收款，這張卡處理全部。` : ''));
const legacyResolvable = computed(() => canResolveLegacyPaidFlag(props.course, {
  legacyUnverified: legacyUnverified.value, canResolveLegacy: props.canResolveLegacy,
  waived: waived.value, pendingReport: props.pendingReport, sharedFollower: props.sharedFollower,
}));
const payLineText = computed(() => {
  const p = props.lastPayment;
  if (noObligation.value) return ''; // in-app #475: the money row says 輔導課不用繳費; never 還沒繳費 on top
  if (p?.waived || waived.value) return WAIVED_LABEL; // #4150: a waiver is not a missing payment, and not 還沒繳費 either
  if (p?.fullDiscount) return '全額折扣，不用繳費'; // #4656
  if (nothingTaught.value) return '這份合約沒有上到課，不用繳費';
  if (!p?.date) return '還沒繳費';
  return p.amount == null ? `繳費日 ${dateOnly(p.date)}` : `繳費日 ${dateOnly(p.date)}　${money(p.amount)}`;
});
const monthLineText = (key) => {
  const m = props.monthLines?.[key];
  if (!m) return '';
  // Invoice totals belong to their service range, not necessarily this lesson-heading month.
  const start = String(m.periodStart || '').slice(0, 10);
  const end = String(m.periodEnd || '').slice(0, 10);
  const knownRange = /^\d{4}-\d{2}-\d{2}$/.test(start) && /^\d{4}-\d{2}-\d{2}$/.test(end) && start <= end;
  const scope = knownRange && start.slice(0, 7) === key && end.slice(0, 7) === key ? '應繳'
    : knownRange ? `帳單期間 ${dateOnly(start)}–${dateOnly(end)}，整張帳單合計` : '整張帳單合計';
  return `${scope} ${money(m.due)}${m.paidDate ? `　已收 ${shortDate(m.paidDate)} ${money(m.paidAmount)}` : ''}`;
};

// Month payment state from the per-lesson state the endpoint already returns (no money math here).
function monthPayState(list) {
  const pays = list.map((s) => s.payment);
  if (pays.every((p) => p === 'paid')) return '已收';
  if (pays.every((p) => p === 'no_invoice')) return '還沒開帳單';
  if (pays.every((p) => p === 'unpaid' || p === 'no_invoice')) return '未繳';
  return '繳了一部分';
}

// Excel-card numbering: only held/upcoming lessons count, same as the summary line.
const months = computed(() => {
  let n = 0;
  const groups = [];
  for (const s0 of sessions.value) {
    const key = String(s0.date).slice(0, 7);
    if (groups[groups.length - 1]?.key !== key) groups.push({ key, label: `${key.slice(0, 4)} 年 ${Number(key.slice(5, 7))} 月`, sessions: [], counted: 0 });
    const g = groups[groups.length - 1];
    const s = { ...s0, numberText: '' };
    if ([...HELD, ...UPCOMING].includes(s.status)) {
      n += 1;
      g.counted += 1;
      // G-011: a lesson can deduct more or less than 1 and the payload carries no deduction units, so rows show 第 n 堂 only.
      s.numberText = isMonthly.value ? `本月第 ${g.counted} 堂` : `第 ${n} 堂`;
    }
    g.sessions.push(s);
  }
  for (const g of groups) {
    const counted = g.sessions.filter((s) => s.numberText);
    g.summary = isMonthly.value && counted.length ? `${counted.length} 堂${noObligation.value ? '' : `・${monthPayState(counted)}`}` : '';
  }
  return groups;
});

async function load() {
  state.value = 'loading';
  try {
    const resp = await authedFetch(`/api/v1/accounting/contracts/${Number(props.course.id)}/sessions`, { headers: { Accept: 'application/json' } });
    if (!resp.ok) throw new Error(String(resp.status));
    data.value = await resp.json();
    memo.value = data.value.memo || '';
    state.value = 'ready';
  } catch {
    state.value = 'error';
  }
}

function startEdit() {
  draft.value = memo.value;
  memoError.value = '';
  editing.value = true;
}

async function saveMemo() {
  saving.value = true;
  memoError.value = '';
  try {
    // Memo-only PUT leaves payment status untouched (StudentClassPaidStatusTest::test_update_memo_only_does_not_touch_paid).
    const resp = await authedFetch(`/api/v1/student-classes/${Number(props.course.id)}`, {
      method: 'PUT',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ Memo: draft.value }),
    });
    const json = await resp.json().catch(() => ({}));
    if (!resp.ok) throw new Error(json.message || `儲存失敗（${resp.status}）`);
    memo.value = draft.value;
    editing.value = false;
    emit('changed');
  } catch (e) {
    memoError.value = humanizeApiErrorMessage(e.message || '儲存失敗');
  } finally {
    saving.value = false;
  }
}

const money = (v) => 'NT$ ' + Number(v || 0).toLocaleString('zh-TW');
// #4699: the ledger row says it up front (courses[].no_payment_obligation); the loaded course detail is the fallback.
const noObligation = computed(() => props.course.no_payment_obligation === true || data.value?.class_type === 'tutoring');
const busy = ref(false);
const actionError = ref('');
// In-app #425: 繳費單 uses the 帳務中心 rule (lib/billingDocState.js); the card only maps its state into a list row.
// Shown when it can open, or when the reason is something to act on (金額待確認); paid / reported / follower cards
// already say so on the card, so no disabled button there.
const slipRow = computed(() => ({
  id: props.course.id,
  amount_pending_confirmation: props.course.amount_pending_confirmation === true,
  legacy_paid_without_invoice: legacyUnverified.value && !props.amounts,
  payable_status: props.amounts ? 'invoiced' : 'unbilled',
  payment_status: props.pendingReport ? 'pending_report'
    : (props.outstanding > 0 || (!props.course.paid && !props.amounts)) ? 'unpaid' : 'paid',
}));
const slipState = computed(() => slipAvailability(slipRow.value, props.canViewDocs));
const outsideDates = computed(() => (Array.isArray(props.course.lessons_outside_contract) ? props.course.lessons_outside_contract : []));
const md = (d) => { const [, m, day] = String(d || '').slice(0, 10).split('-'); return m ? `${Number(m)}/${Number(day)}` : ''; };
const showSlip = computed(() => props.canViewDocs && !outsideDates.value.length && !props.sharedFollower && !noObligation.value && !waived.value
  && (slipState.value.ok || slipState.value.reason === AMOUNT_PENDING_REASON));

// PRD v2 D9/D20: step 2 (確認入帳 / 退回) happens right here, no tab switch.
// 確認入帳 books money in one click, so ask first; 取消 has the initial focus (ConfirmDialog; no undo: mistakes go through 撤銷收款).
const confirmOpen = ref(false);
function openConfirm() {
  confirmOpen.value = true;
}
function submitConfirm() {
  confirmOpen.value = false;
  decide('confirm');
}
const rejectOpen = ref(false);
const rejectReason = ref('');
function openReject() {
  rejectReason.value = '';
  rejectOpen.value = true;
}
function submitReject() {
  const reason = rejectReason.value.trim();
  if (!reason) return;
  rejectOpen.value = false;
  decide('reject', reason);
}
async function decide(action, note = '') {
  busy.value = true;
  actionError.value = '';
  const reportId = props.pendingReport.report_id;
  const res = action === 'reject' ? await rejectReport(reportId, note) : await confirmReport(reportId);
  busy.value = false;
  if (!res.ok) { actionError.value = res.message; return; }
  // #398/#405: a receipt exists only after confirmation (#1827), so only 確認入帳 hands the report on for the receipt step.
  if (action === 'confirm') emit('confirmed', reportId);
  emit('changed');
}

// ---- Step 5: collapsed one-liner. Expanded = everything the card always showed.
const open = ref(props.focused || props.expanded);
const bodyId = `contract-body-${props.course.id}`;
// The drawer remembers which cards are open, because an action reloads the ledger and remounts every card.
watch(open, (v) => emit('toggle', v));
const legacyRef = ref(null);
// in-app #556: a monthly contract is billed by the lessons held. With none held and none to come (leave or called-off
// lessons only), no bill, no payment and nothing waiting, there is nothing to collect: it is not a missing payment.
// An empty lesson list proves nothing (a legacy monthly contract can have a weekly slot and no lesson rows yet): the
// state needs lesson rows that are all leave or called off.
const nothingTaught = computed(() => isMonthly.value && state.value === 'ready' && sessions.value.length > 0 && heldCount.value === 0 && upcomingCount.value === 0
  && !(props.outstanding > 0) && !props.pendingReport && !props.billDraft && !props.lastPayment?.date
  && !(props.amounts?.due || props.amounts?.received || props.amounts?.owed));
// An ordinary unpaid card already shows this exact amount in its expanded money row.
const repeatsUnpaidAmount = computed(() => !props.pendingReport && !legacyUnverified.value && !noObligation.value && !waived.value
  && !followerPointer.value && !nothingTaught.value && props.outstanding > 0 && props.amounts?.owed === props.outstanding);
// The server's director-record refusal (RecordGate). A card that already reads paid does not repeat "已收齊" as a warning.
const recordBlock = computed(() => (!(props.outstanding > 0) && !(props.course.record_block?.code === 'course_already_paid' && (props.course.paid || fullyCollected.value))
  && !(props.course.record_block?.code === 'lessons_outside_contract' && outsideDates.value.length)
  && props.course.record_block?.message) || '');
const canRecord = computed(() => !recordBlock.value && !nothingTaught.value && !props.pendingReport && !followerPointer.value && !outsideDates.value.length && !legacyResolvable.value && !noObligation.value && !waived.value
  && (props.outstanding > 0 || (!props.course.paid && !fullyCollected.value)));
// Same two places the card used to offer 開帳單: nothing owed on an unpaid bill-less term, or a collected term with a ready renewal draft.
const canIssue = computed(() => !!props.billDraft && (fullyCollected.value
  || (!noObligation.value && !waived.value && !followerPointer.value && !(props.outstanding > 0) && !props.course.paid)));
// 登記這筆 leads when money is owed; an unbilled term with a ready draft leads with 開帳單 and keeps 登記這筆 in •••.
const primary = computed(() => (props.pendingReport ? 'confirm' : canRecord.value && (props.outstanding > 0 || !canIssue.value) ? 'record' : canIssue.value ? 'issue' : ''));
const pill = computed(() => {
  const C = TUITION_STATUS_CONFIG;
  if (props.pendingReport) return { text: `${C.pending_report.label} ${money(props.pendingReport.amount)}`, tone: 'warning' };
  if (noObligation.value) return { text: '輔導課' };
  if (waived.value) return { text: WAIVED_LABEL };
  if (followerPointer.value) return { text: '共用方案' };
  if (legacyUnverified.value) return { text: props.outstanding > 0 ? `需核對 ${money(props.outstanding)}` : '需核對', tone: 'warning' };
  if (props.outstanding > 0) {
    const text = open.value && repeatsUnpaidAmount.value ? C.unpaid.label : `${C.unpaid.label} ${money(props.outstanding)}`;
    return { text, tone: 'danger' };
  }
  if (nothingTaught.value) return { text: '不用繳費' };
  if (!props.course.paid && !fullyCollected.value) return { text: '還沒開帳單' };
  return { text: C.paid.label, tone: 'success' };
});
const outsideText = computed(() => `需核對：${outsideDates.value.map(md).join('、')} 的課不在合約日期（${[md(props.course.start_date), md(props.course.end_date)].join('–')}）內，請先改合約日期`);
const slipReasonShown = computed(() => showSlip.value && !slipState.value.ok);
// Warnings never hide: a collapsed card keeps them as one warning-tone line each.
const warnings = computed(() => [
  legacyUnverified.value && { testid: 'contract-legacy-unverified', text: LEGACY_FLAG_UNVERIFIED_HELP },
  outsideDates.value.length && { testid: 'contract-outside', text: outsideText.value },
  recordBlock.value && { testid: 'contract-record-block', text: recordBlock.value },
  slipReasonShown.value && { testid: 'contract-slip-reason', text: slipState.value.reason },
].filter(Boolean));
const menuGroups = computed(() => {
  const main = [
    props.pendingReport && { id: 'reject', label: '退回這筆', disabled: busy.value },
    canRecord.value && primary.value !== 'record' && { id: 'record', label: '登記這筆' },
    canIssue.value && primary.value !== 'issue' && { id: 'issue', label: `開帳單 ${money(props.billDraft.amount)}` },
    showSlip.value && { id: 'slip', label: '繳費單', disabled: !slipState.value.ok, reason: slipState.value.ok ? '' : slipState.value.reason },
    props.canViewDocs && props.hasInvoiceDocuments && { id: 'invoice-documents', label: '查看帳單與收據' },
    { id: 'memo', label: '改備註' },
  ].filter(Boolean);
  const ra = props.rowActions || {};
  const risky = [
    ra.waive && { id: 'waive', label: `改成「${WAIVED_LABEL}」`, danger: true, disabled: Boolean(ra.waiveBlock), reason: ra.waiveBlock || '' },
    ra.void && { id: 'void', label: '撤銷收款', danger: true },
    ra.settle && { id: 'settle', label: '結案（不續報）', danger: true },
    canRefund.value && { id: 'refund', label: '退費', danger: true },
    legacyResolvable.value && !props.hasConfirmedReport && { id: 'legacy-backfill', label: '已收過，補登收款', danger: true },
    legacyResolvable.value && !props.hasConfirmedReport && { id: 'legacy-clear', label: '其實沒收，改成未繳', danger: true },
  ].filter(Boolean);
  return [{ id: 'main', label: '', items: main }, ...(risky.length ? [{ id: 'risk', label: '', items: risky }] : [])];
});
function onMenu(id) {
  if (id === 'reject') openReject();
  else if (id === 'record') emit('record', props.course);
  else if (id === 'issue') emit('issue', props.billDraft);
  else if (id === 'slip') emit('slip', props.course);
  else if (id === 'invoice-documents') emit('show-invoice-documents');
  else if (id === 'memo') { open.value = true; startEdit(); }
  else if (['waive', 'void', 'settle'].includes(id)) emit('row-action', id);
  else if (id === 'refund') refundOpen.value = true;
  else if (id === 'legacy-backfill') legacyRef.value?.openBackfill();
  else if (id === 'legacy-clear') legacyRef.value?.openClear();
}

watch(() => props.course.id, load, { immediate: true });
onMounted(() => { if (props.pendingReport) { if (props.autoConfirm) openConfirm(); else if (props.autoReject) openReject(); } });
</script>
