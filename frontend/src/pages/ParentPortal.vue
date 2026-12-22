<template>
  <div class="pp" data-guide="parent-portal-root">
    <Alert v-if="changedElsewhere" tone="info" title="這個分頁的登入已變更">
      <p class="tw:m-0 tw:mb-3 tw:text-tpl-body">重開後請確認孩子姓名。</p>
      <Button type="button" class="tw:min-h-11 tw:rounded-full tw:px-5 tw:shadow-none" @click="reopen">重新開啟家長入口</Button>
    </Alert>
    <!-- LIFF auto-login loading -->
    <Card v-else-if="liffLoading" class="tw:mx-auto tw:mt-10 tw:py-10 tw:shadow-none" role="status" aria-live="polite">
      <CardContent class="tw:flex tw:flex-col tw:items-center tw:gap-3 tw:px-5 tw:text-center">
        <Loader2 class="tw:size-8 tw:animate-spin tw:text-[var(--ds-success)] tw:motion-reduce:animate-none" aria-hidden="true" />
        <p class="tw:m-0 tw:text-tpl-body tw:font-medium tw:text-tpl-secondary">正在透過 LINE 驗證身分…</p>
      </CardContent>
    </Card>

    <!-- Login -->
    <ParentLoginCard
      v-else-if="!token"
      v-model:name="loginForm.Name"
      v-model:phone="loginForm.Phone"
      :auto-line-not-bound="autoLineNotBound"
      :auto-line-mode="autoLineMode"
      :liff-available="liffAvailable"
      :login-loading="loginLoading"
      :login-error="loginError"
      @login="login"
      @login-line="loginWithLine"
    />

    <!-- Skeleton loader while dashboard is loading (token exists but no data yet) -->
    <template v-if="token && !dashboard && !dashboardError && !liffLoading">
      <div class="tw:flex tw:flex-col tw:gap-4" aria-busy="true" aria-label="載入家長資料中">
        <Card class="pp-skeleton-card tw:gap-3 tw:py-5 tw:shadow-none">
          <CardContent class="tw:flex tw:flex-col tw:gap-3 tw:px-5">
            <Skeleton class="tw:h-7 tw:w-1/2 tw:rounded-lg" />
            <Skeleton class="tw:h-4 tw:w-2/3 tw:rounded-md" />
          </CardContent>
        </Card>
        <Card class="pp-skeleton-card tw:gap-3 tw:py-5 tw:shadow-none">
          <CardContent class="tw:flex tw:flex-col tw:gap-3 tw:px-5">
            <Skeleton class="tw:h-4 tw:w-1/4 tw:rounded-md" />
            <Skeleton class="tw:h-8 tw:w-3/4 tw:rounded-lg" />
            <Skeleton class="tw:h-12 tw:w-full tw:rounded-full" />
          </CardContent>
        </Card>
        <Card class="pp-skeleton-card tw:gap-3 tw:py-5 tw:shadow-none">
          <CardContent class="tw:flex tw:flex-col tw:gap-3 tw:px-5">
            <Skeleton class="tw:h-4 tw:w-1/3 tw:rounded-md" />
            <Skeleton class="tw:h-10 tw:w-1/2 tw:rounded-lg" />
            <Skeleton class="tw:h-12 tw:w-full tw:rounded-full" />
          </CardContent>
        </Card>
      </div>
      <Button type="button" variant="outline" class="tw:mt-4 tw:min-h-11 tw:rounded-full tw:px-5 tw:shadow-none" @click="logout">登出</Button>
    </template>

    <Alert v-if="token && dashboardError && !dashboard" tone="danger" title="資料暫時載入不了，請稍後再看">
      <p class="tw:m-0 tw:mb-3 tw:text-tpl-caption">{{ dashboardError }}</p>
      <div class="tw:flex tw:flex-wrap tw:gap-2">
        <Button type="button" class="tw:min-h-11 tw:rounded-full tw:px-5 tw:shadow-none" @click="retryDashboard">重新載入</Button>
        <Button type="button" variant="secondary" class="tw:min-h-11 tw:rounded-full tw:px-5 tw:shadow-none" @click="logout">登出</Button>
      </div>
    </Alert>

    <!-- ═══ Dashboard (logged in) ═══ -->
    <template v-if="token && dashboard">

      <!-- Shell header: who, where, settings (#4986) -->
      <Card class="tw:mb-4 tw:gap-0 tw:py-4 tw:shadow-none" data-guide="parent-student-card">
        <CardContent class="tw:flex tw:flex-col tw:gap-3 tw:px-5">
          <div class="tw:flex tw:items-center tw:justify-between tw:gap-3">
            <div class="tw:min-w-0 tw:flex-1">
              <h2 class="tw:m-0 tw:truncate tw:text-tpl-page tw:font-bold tw:tracking-tight tw:text-foreground">{{ dashboard.student?.name || '學生' }}</h2>
              <p v-if="dashboard.student?.grade || dashboard.student?.campus_name" class="tw:m-0 tw:mt-0.5 tw:[overflow-wrap:anywhere] tw:text-tpl-caption tw:text-tpl-secondary">
                {{ [dashboard.student?.grade, dashboard.student?.campus_name].filter(Boolean).join('・') }}
              </p>
            </div>
            <button
              type="button"
              class="pp-btn-logout tw:inline-flex tw:size-11 tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:transition-colors"
              :class="activeTab === 'settings' ? 'active tw:bg-primary tw:text-primary-foreground' : 'tw:bg-secondary tw:text-foreground tw:hover:bg-muted'"
              data-guide="parent-settings-button"
              aria-label="設定"
              :aria-pressed="activeTab === 'settings'"
              @click="activeTab = activeTab === 'settings' ? 'home' : 'settings'"
            >
              <Settings class="tw:size-5" aria-hidden="true" />
            </button>
          </div>

          <!-- Student Switcher (multi-child) -->
          <div v-if="students && students.length > 1" class="tw:border-t tw:border-border tw:pt-3" role="group" aria-labelledby="parent-student-switcher-label">
            <p id="parent-student-switcher-label" class="tw:m-0 tw:mb-2 tw:text-tpl-caption tw:text-tpl-secondary">切換學生</p>
            <div class="tw:flex tw:flex-wrap tw:gap-2">
              <button
                v-for="s in students"
                :key="s.id"
                type="button"
                class="pp-chip tw:inline-flex tw:min-h-11 tw:max-w-full tw:[overflow-wrap:anywhere] tw:cursor-pointer tw:items-center tw:rounded-full tw:border-0 tw:px-4 tw:text-tpl-caption tw:font-semibold tw:transition-colors tw:disabled:opacity-60"
                :class="s.id === dashboard.student?.id ? 'active tw:bg-primary tw:text-primary-foreground' : 'tw:bg-secondary tw:text-foreground tw:hover:bg-muted'"
                :aria-pressed="s.id === dashboard.student?.id"
                :disabled="switchingScope"
                @click="switchStudent(s.id)"
              >
                {{ s.name }}
              </button>
            </div>
            <p v-if="switchError" class="tw:m-0 tw:mt-2 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">{{ switchError }}</p>
          </div>

          <!-- Cross-campus scope selector -->
          <div v-if="showCampusScope" class="tw:border-t tw:border-border tw:pt-3" role="group" aria-labelledby="parent-campus-switcher-label">
            <label id="parent-campus-switcher-label" class="tw:mb-1.5 tw:block tw:text-tpl-caption tw:text-tpl-secondary" for="parent-campus-scope">分校範圍</label>
            <select
              id="parent-campus-scope"
              v-model="campusScope"
              class="pp-campus-select tw:min-h-11 tw:w-full tw:rounded-xl tw:border tw:border-border tw:bg-card tw:px-3 tw:text-tpl-body tw:text-foreground"
              :disabled="switchingScope"
              @change="switchCampusScope"
            >
              <option value="all">全部分校</option>
              <option v-for="enrollment in dashboard.enrollments" :key="enrollment.student_id" :value="String(enrollment.campus_id)">
                {{ enrollment.campus_name || `分校 ${enrollment.campus_id}` }}
              </option>
            </select>
            <p class="tw:m-0 tw:mt-1.5 tw:text-tpl-caption tw:text-tpl-secondary">課表與總覽可跨校查看；請假、回饋與帳單仍依指定分校處理。</p>
            <p v-if="dashboard.cross_campus_access === 'readonly'" class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary">目前為唯讀試點，請假與回饋操作暫未開放。</p>
          </div>
        </CardContent>
      </Card>

      <Alert v-if="dashboardError" tone="danger" title="資料暫時載入不了，請稍後再看" class="tw:mb-4">
        <p class="tw:m-0 tw:mb-3 tw:text-tpl-caption">{{ dashboardError }}</p>
        <Button type="button" class="tw:min-h-11 tw:rounded-full tw:px-5 tw:shadow-none" @click="retryDashboard">重新載入</Button>
      </Alert>

      <!-- ═══ Tab: 首頁（3 張卡） ═══ -->
      <div v-if="activeTab === 'home'" id="parent-panel-home" class="pp-tab-panel" role="tabpanel" aria-labelledby="parent-tab-home">
        <ParentHome :home="parentHome" @leave="startLeaveFromHome" @pay="gotoParentTarget('billing', 'home_pay')" @learning="gotoParentTarget('learning', 'home_feedback')" />
      </div>

      <!-- ═══ Tab: 學習（預設首頁） ═══ -->
      <template v-if="activeTab === 'learning'">
        <div id="parent-panel-learning" class="tw:flex tw:flex-col tw:gap-4" role="tabpanel" aria-labelledby="parent-tab-learning">

        <ParentLearningExtras v-if="dashboard.announcements?.length" section="top" :announcements="dashboard.announcements" />

        <!-- 這週的讀書任務（唯讀，#5269）：換孩子會換 token，元件跟著重載 -->
        <ParentStudyWeek :key="token" :token="token" />
        <ParentExamResults :key="`exam-${token}`" :token="token" />

        <!-- Learning Records — Apple Card -->
        <ParentLearningRecordsCard
          v-if="!switchingStudent && !switchingCampus"
          :all-learning-records="allLearningRecords"
          :learning-records-by-subject="learningRecordsBySubject"
          :visible-learning-record-groups="visibleLearningRecordGroups"
          :lr-total="lrTotal"
          :lr-has-more="lrHasMore"
          :lr-loading="lrLoading"
          :lr-error="lrError"
          v-model:lr-subject-filter="lrSubjectFilter"
          :lr-records-missing-feedback-count="lrRecordsMissingFeedbackCount"
          :expanded-records="expandedRecords"
          :cross-campus-actions-enabled="crossCampusActionsEnabled"
          :parent-feedback-starters="parentFeedbackStarters"
          :feedback-length="feedbackLength"
          :can-submit-feedback="canSubmitFeedback"
          :format-feedback-time="formatFeedbackTime"
          @panel-ready="revealPanel('records')"
          @jump-feedback="jumpToFirstFeedbackSlot"
          @toggle-record="toggleRecord"
          @feedback-box-open="onFeedbackBoxOpen"
          @append-starter="appendFeedbackStarter"
          @prepare-draft="prepareFeedbackDraft"
          @submit-feedback="submitFeedback"
          @load-thread="loadFeedbackThread"
          @submit-reply="submitParentReply"
          @load-more="loadMoreRecords"
          @goto-schedule="gotoParentTarget('schedule', 'learning_empty')"
        />

        <ParentLearningExtras
          section="bottom"
          :attendance-history="dashboard.attendance_history || []"
          :show-all-attendance="showAllAttendance"
          :cross-campus-actions-enabled="crossCampusActionsEnabled"
          :fb-categories="fbCategories"
          :fb-student="dashboard.student"
          :fb-switching="suggestionSwitching"
          v-model:fb-category="suggestion.category"
          v-model:fb-rating="suggestion.rating"
          v-model:fb-content="suggestion.content"
          :fb-submitting="suggestion.submitting"
          :fb-success="suggestion.success"
          :fb-error="suggestion.error"
          :fb-can-submit="fbCanSubmit"
          @panel-ready="revealPanel('attendance')"
          @show-all-attendance="showAllAttendance = true"
          @submit-voice="submitFeedbackForm"
        />

        </div>
      </template>
      <!-- ／學習 Tab -->

      <!-- ═══ Tab: 課表 ═══ -->
      <ParentScheduleTab
        v-if="activeTab === 'schedule'"
        @panel-ready="revealPanel('schedule')"
        :remaining-by-subject="dashboard.remaining_by_subject || {}"
        :upcoming-sessions="dashboard.upcoming_sessions || []"
        :classes="dashboard.classes || []"
        :lesson-views="lessonViews"
        :current-month-label="dashboard.current_month_label || '本月'"
        :can-request-leave="canRequestLeave"
        :leave-session-id="switchingScope ? null : leaveSessionId"
        v-model:leave-reason="leaveReason"
        :leave-submitting="leaveSubmitting"
        :leave-error="leaveError"
        :leave-success="switchingScope ? '' : leaveSuccess"
        :pending-makeups="dashboard.pending_makeups"
        :refreshing-makeups="refreshingMakeups"
        :token="makeupToken"
        @refresh-makeups="refreshMakeups"
        @open-leave="openLeaveBox"
        @close-leave="closeLeaveBox"
        @submit-leave="submitLeaveRequest"
        @expand-lessons="expandLessons"
        @open-attendance="openAttendanceTimeline"
        @makeup-picked="onMakeupPicked"
      />
      <!-- ／課表 Tab -->

      <!-- ═══ Tab: 帳務 ═══ -->
      <ParentBillingTab
        v-if="activeTab === 'billing'"
        :payment-alerts="dashboard.payment_alerts || []"
        :invoices="dashboard.invoices || []"
        :courses="dashboard.classes || []"
        :due="parentHome.due"
      />
      <!-- ／帳務 Tab -->

      <!-- ═══ Settings (⚙) ═══ -->
      <ParentSettingsTab
        v-if="activeTab === 'settings'"
        :student-name="dashboard.student?.name || ''"
        :line-linked="lineLinked"
        :notification-prefs-loading="notificationPrefsLoading"
        :notification-prefs-saving="notificationPrefsSaving"
        :notification-prefs-error="notificationPrefsError"
        :learning-feedback-push="learningFeedbackPush"
        :telegram-bind-available="Boolean(dashboard?.student?.telegram_bind_available)"
        :token="token"
        @toggle-feedback-push="onLearningFeedbackPushToggle"
        @logout="logout"
      />

      <!-- ═══ Bottom tab bar ═══ -->
      <SlidingIndicator class="pp-tab-bar" role="tablist" aria-label="家長入口分頁" :active="activeTab">
        <button id="parent-tab-home" type="button" role="tab" aria-controls="parent-panel-home" :aria-selected="activeTab === 'home'" :tabindex="activeTab === 'home' ? 0 : -1" :class="['pp-tab', { active: activeTab === 'home' }]" @click="activeTab = 'home'" @keydown="onParentTabKeydown($event, 'home')">
          <Home class="tw:size-5" aria-hidden="true" />
          首頁
        </button>
        <button id="parent-tab-schedule" type="button" role="tab" aria-controls="parent-panel-schedule" :aria-selected="activeTab === 'schedule'" :tabindex="activeTab === 'schedule' ? 0 : -1" :class="['pp-tab', { active: activeTab === 'schedule' }]" @click="activeTab = 'schedule'" @keydown="onParentTabKeydown($event, 'schedule')">
          <CalendarDays class="tw:size-5" aria-hidden="true" />
          課表
        </button>
        <button id="parent-tab-learning" type="button" role="tab" aria-controls="parent-panel-learning" :aria-selected="activeTab === 'learning'" :tabindex="activeTab === 'learning' ? 0 : -1" :class="['pp-tab', { active: activeTab === 'learning' }]" @click="activeTab = 'learning'" @keydown="onParentTabKeydown($event, 'learning')">
          <BookOpen class="tw:size-5" aria-hidden="true" />
          學習
          <span v-if="lrRecordsMissingFeedbackCount > 0" class="pp-tab-badge pp-tab-badge--soft" :title="`有 ${lrRecordsMissingFeedbackCount} 堂尚未留言`">{{ lrRecordsMissingFeedbackCount > 9 ? '9+' : lrRecordsMissingFeedbackCount }}</span>
        </button>
        <button id="parent-tab-billing" type="button" role="tab" aria-controls="parent-panel-billing" :aria-selected="activeTab === 'billing'" :tabindex="activeTab === 'billing' ? 0 : -1" :class="['pp-tab', { active: activeTab === 'billing' }]" @click="activeTab = 'billing'" @keydown="onParentTabKeydown($event, 'billing')">
          <ReceiptText class="tw:size-5" aria-hidden="true" />
          繳費
          <span v-if="billingBadgeCount > 0" class="pp-tab-badge">{{ billingBadgeCount }}</span>
        </button>
      </SlidingIndicator>

    </template>
  </div>
</template>

<script setup>
import { BookOpen, CalendarDays, Home, Loader2, ReceiptText, Settings } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref, computed, nextTick, watch } from 'vue';
import { recordsPerPage, useParentLearningPages } from '../composables/useParentLearningPages';
import { getParentDashboard, parentLogin, parentLoginLine, parentSwitchStudent, upsertParentLearningRecordFeedback, parentReplyLearningRecordFeedback, getParentLearningRecordFeedback, parentRequestLeave, getParentNotificationPreferences, setParentNotificationPreferences } from '../api';
import { trackParentPortalEvent } from '../lib/adoptionTelemetry';
import { useParentSession } from '../composables/useParentSession';
import { defineAsyncControl } from '../components/defineAsyncPage';
import ParentHome from '../components/parent/ParentHome.vue';
import ParentLoginCard from '../components/parent/ParentLoginCard.vue';
import ParentSettingsTab from '../components/parent/ParentSettingsTab.vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { SlidingIndicator } from '../components/motion';
import { useParentSuggestion } from '../composables/useParentSuggestion';
import { pickNextLesson, pickAmountDueForDashboard, pickLatestFeedback } from '../lib/parentHome';
import { lessonStatusLabel } from '../lib/parentLabels';
import { isSessionStartedOrPast, isLateLeave, canRequestParentLeave } from '../lib/parentLeavePolicy';
import { courseLessonView } from '../lib/parentCourseLessons';

// Keep login, home and settings (including logout) available without another download.
const ParentScheduleTab = defineAsyncControl(() => import('../components/parent/ParentScheduleTab.vue'), { panel: true });
const ParentBillingTab = defineAsyncControl(() => import('../components/parent/ParentBillingTab.vue'), { panel: true });
const ParentLearningRecordsCard = defineAsyncControl(() => import('../components/parent/ParentLearningRecordsCard.vue'), { panel: true });
const ParentLearningExtras = defineAsyncControl(() => import('../components/parent/ParentLearningExtras.vue'));
const ParentStudyWeek = defineAsyncControl(() => import('../components/parent/ParentStudyWeek.vue'));
const ParentExamResults = defineAsyncControl(() => import('../components/parent/ParentExamResults.vue'));

function resolveParentLiffId() {
  const q = new URLSearchParams(window.location.search);
  const fromQuery =
    q.get('parent_liff_id')
    || q.get('liff_id')
    || q.get('liff.id')
    || q.get('liffId');
  const trimmed = String(fromQuery || '').trim();
  if (trimmed) return trimmed;
  return String(import.meta.env.VITE_LINE_LIFF_ID || '').trim();
}

async function resolveParentLiffIdAsync() {
  const local = resolveParentLiffId();
  if (local) return local;
  try {
    const res = await fetch('/api/v1/parent/resolve-liff');
    if (res.ok) {
      const json = await res.json();
      if (json.liff_id) return json.liff_id;
    }
  } catch { /* ignore */ }
  return '';
}

// 多分校共用網域時，campus_id 才能定位正確的 LINE Login channel（LIFF）。
// 入口連結一律帶 campus_id，故優先用它解析，避免拿到別分校的 LIFF 導致 userId 對不上、自動登入失敗。
async function resolveParentLiffIdByCampus(campusId) {
  if (!campusId) return '';
  try {
    const res = await fetch('/api/v1/parent/resolve-liff?campus_id=' + encodeURIComponent(campusId));
    if (res.ok) {
      const json = await res.json();
      if (json.liff_id) return json.liff_id;
    }
  } catch { /* ignore */ }
  return '';
}

const props = defineProps({
  standalone: { type: Boolean, default: false },
});

const loginExpiredMessage = '登入已逾時，請重新登入';
const portal = useParentSession(resetParentView, () => { loginError.value = loginExpiredMessage; });
const { token, changedElsewhere, leave: logout } = portal;
const reopen = () => window.location.reload();
// campus_id from the URL (injected by LINE webhook portal link via ?campus_id=X)
const urlCampusId = new URLSearchParams(window.location.search).get('campus_id') || '';
const loginForm = ref({ Name: '', Phone: '' });
const loginError = ref('');
const loginLoading = ref(false);
const dashboard = ref(null);
const dashboardError = ref('');
const dashboardRequestSequence = ref(0);
const liffAvailable = ref(false);
const liffLoading = ref(false);
const autoLineMode = ref(false);
// LINE 自動登入「已嘗試但查無綁定」狀態：用來把登入卡的文案從「正在自動登入…」
// 切換為清楚的綁定/手動登入指引，避免家長卡在矛盾畫面（畫面同時顯示登入中＋錯誤）。
const autoLineNotBound = ref(false);
const lineLinked = computed(() => !!dashboard.value?.student?.line_linked);
const learningFeedbackPush = ref(true);
const notificationPrefsLoading = ref(false);
const notificationPrefsSaving = ref(false);
const notificationPrefsError = ref('');
const showAllAttendance = ref(false);
// in-app #418: one lesson-date view per course card (computed once per render).
const expandedLessonCourses = ref([]);
const lessonViews = computed(() => Object.fromEntries(
  (dashboard.value?.classes || []).map((c) => [c.id, courseLessonView(c, expandedLessonCourses.value.includes(c.id))]),
));
function expandLessons(courseId) {
  if (!expandedLessonCourses.value.includes(courseId)) expandedLessonCourses.value = [...expandedLessonCourses.value, courseId];
}
const activeTab = ref('home');
// nextTick alone can finish before a lazy tab is mounted. A later navigation
// invalidates the request, even when the family returns to the same tab.
let requestedPanel = null;
function openAttendanceTimeline() {
  activeTab.value = 'learning';
  // Records appear above attendance. Either download may finish first.
  requestedPanel = { tab: 'learning', waitingFor: new Set(['records', 'attendance']) };
}

async function revealPanel(part) {
  const request = requestedPanel;
  if (!request?.waitingFor.delete(part) || request.waitingFor.size) return;
  await nextTick();
  if (request !== requestedPanel || activeTab.value !== request.tab) return;
  requestedPanel = null;
  if (request.tab === 'learning') {
    document.getElementById('pp-attendance-section')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  } else {
    document.getElementById('parent-panel-schedule')?.scrollIntoView({ block: 'start' });
  }
}

const parentTabKeys = ['home', 'schedule', 'learning', 'billing'];
const leaveSessionId = ref(null);
const leaveReason = ref('');
const leaveSubmitting = ref(false);
const leaveError = ref('');
const leaveSuccess = ref('');

const progressSummary = computed(() => dashboard.value?.progress_summary || null);
// 首頁 3 cards (#4986 step 1): one fact once, from the existing dashboard payload.
const parentHome = computed(() => {
  const d = dashboard.value || {};
  const today = new Date().toLocaleDateString('sv', { timeZone: 'Asia/Taipei' });
  return {
    nextLesson: pickNextLesson(d.upcoming_sessions, today, { actionsEnabled: !switchingScope.value && !leaveSubmitting.value && crossCampusActionsEnabled.value }),
    due: pickAmountDueForDashboard(d),
    noPaymentRequired: d.amount_due_status === 'not_due',
    feedback: switchingStudent.value || switchingCampus.value ? null : pickLatestFeedback(allLearningRecords.value),
  };
});

function startLeaveFromHome(session) {
  activeTab.value = 'schedule';
  openLeaveBox(session);
  requestedPanel = { tab: 'schedule', waitingFor: new Set(['schedule']) };
}

async function gotoParentTarget(target, source = 'hub_card') {
  const resolved = parentTabKeys.includes(String(target)) ? String(target) : 'home';
  activeTab.value = resolved;
  trackParentPortalEvent(token.value, 'parent.progress_card_clicked', {
    card: source,
    target: resolved,
  });
}

function onParentTabKeydown(event, currentTab) {
  const { key } = event;
  const currentIndex = parentTabKeys.indexOf(currentTab);
  if (currentIndex < 0 || !['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(key)) return;

  event.preventDefault();
  const nextIndex = key === 'Home'
    ? 0
    : key === 'End'
      ? parentTabKeys.length - 1
      : (currentIndex + (key === 'ArrowRight' ? 1 : -1) + parentTabKeys.length) % parentTabKeys.length;
  const nextTab = parentTabKeys[nextIndex];
  activeTab.value = nextTab;
  nextTick(() => document.getElementById(`parent-tab-${nextTab}`)?.focus());
}

const billingBadgeCount = computed(() => {
  const due = parentHome.value.due;
  if (!due) return 0;
  return due.count || (due.review ? 0 : dashboard.value?.payment_alerts?.length || 0);
});

// ─── 家長建議回饋 ────────────────────────────────────────────────────
const fbCategories = [
  { key: 'teaching', label: '老師教學' },
  { key: 'schedule', label: '課程安排' },
  { key: 'system',   label: '系統功能' },
  { key: 'other',    label: '其他建議' },
];

// PRD-B 追加修正（2026-04-18 晚間）：家長端仍會看到舊版「相同 Phone」帶出的兄弟姊妹名單，
// 根因為 localStorage 的 parent_portal_students 舊快取未清。改用「伺服器回應為唯一來源」，
// 登入/dashboard/切換成功後 setStudents() 一律以最新回應覆寫；不再從 localStorage 初始化。
// 同時於 mount 時主動清除舊 key，確保所有舊版客戶端一上線即失效。
const studentsKey = 'parent_portal_students';
try { localStorage.removeItem(studentsKey); } catch (_) {}
const students = ref(null);
const campusScope = ref('all');
const appliedCampusScope = ref('all');
const switchingCampus = ref(false);
const switchingStudent = ref(false);
const switchingScope = computed(() => switchingStudent.value || switchingCampus.value);
// A campus response only lists that campus. Keep the way back to the full group.
const showCampusScope = computed(() => (dashboard.value?.enrollments?.length || 0) > 1
  || (appliedCampusScope.value !== 'all' && !!dashboard.value?.identity_group_id));

watch([activeTab, token, switchingStudent, switchingCampus, appliedCampusScope, () => dashboard.value?.student?.id], () => {
  requestedPanel = null;
}, { flush: 'sync' });

const setStudents = (list) => {
  const next = Array.isArray(list) && list.length > 1 ? list : null;
  students.value = next;
  try { localStorage.removeItem(studentsKey); } catch (_) {}
};

const {
  allLearningRecords, expandedRecords, lrSubjectFilter, lrHasMore, lrTotal, lrLoading, lrError,
  applyDashboard, loadMoreRecords, captureVisit,
} = useParentLearningPages({ token, dashboard, appliedCampusScope, switchingCampus, switchingStudent });

watch(token, () => {
  dashboardRequestSequence.value++;
  dashboard.value = null;
  switchingCampus.value = false;
  applyDashboard(null);
}, { flush: 'sync' });
onBeforeUnmount(() => { dashboardRequestSequence.value++; });

const recordSubjectKey = (record) => {
  const raw = record?.Subject ?? record?.subject ?? record?.SubjectName ?? '';
  const key = String(raw).trim();
  return key || '其他';
};

const learningRecordsBySubject = computed(() => {
  const groups = new Map();
  for (const record of allLearningRecords.value) {
    const key = recordSubjectKey(record);
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(record);
  }
  return Array.from(groups.entries()).sort((a, b) =>
    a[0].localeCompare(b[0], 'zh-Hant-TW')
  );
});

const visibleLearningRecordGroups = computed(() => {
  const all = learningRecordsBySubject.value;
  const f = String(lrSubjectFilter.value || '').trim();
  if (!f) return all;
  return all.filter(([subj]) => subj === f);
});

/** 已載入的評量中，尚未填「給老師的回饋」的堂數（用於 Tab 角標／引導） */
const lrRecordsMissingFeedbackCount = computed(
  () => {
    const serverCount = Number(progressSummary.value?.pending_actions?.find((item) => item?.key === 'feedback')?.count);
    return Number.isFinite(serverCount) ? Math.max(0, serverCount) : (allLearningRecords.value || []).filter((r) => !r.parent_feedback).length;
  }
);

/** 降低空白恐懼：一鍵帶入禮貌開頭（可再改寫）— 類似 Slack / Intercom quick replies */
const parentFeedbackStarters = [
  '謝謝老師這週的指導。',
  '孩子回家說這堂課內容大致跟得上。',
  '想請老師協助加強：',
  '作業量對孩子來說',
  '想約時間與老師電話／面談，請方便時回覆。',
];

const prepareFeedbackDraft = (record) => {
  if (record._feedbackDraft == null) record._feedbackDraft = record.parent_feedback?.content || '';
};
const feedbackLength = (record) => String(record._feedbackDraft ?? record.parent_feedback?.content ?? '').length;
const canSubmitFeedback = (record) => {
  const text = String(record._feedbackDraft ?? '').trim();
  return crossCampusActionsEnabled.value && text.length > 0 && text.length <= 500;
};
const formatFeedbackTime = (value) => {
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '';
  return `${d.getMonth() + 1}/${d.getDate()} ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
};
const submitFeedback = async (record) => {
  prepareFeedbackDraft(record);
  record._feedbackError = '';
  if (!canSubmitFeedback(record)) {
    record._feedbackError = '請輸入 1-500 字的回饋內容';
    return;
  }
  record._feedbackSaving = true;
  try {
    const id = record.id ?? record.ID;
    record.parent_feedback = await upsertParentLearningRecordFeedback(token.value, id, String(record._feedbackDraft).trim());
    record._feedbackDraft = record.parent_feedback?.content || '';
    trackParentPortalEvent(token.value, 'parent.learning_feedback_submitted', {
      record_id: id,
    });
  } catch (e) {
    record._feedbackError = e?.message || '暫時無法送出，請稍後再試';
  } finally {
    record._feedbackSaving = false;
  }
};

// 家長追問：在既有評量回饋上追加一則家長回覆，送出後重新取得對話串（同時清掉「有新回覆」紅點）。
const submitParentReply = async (record) => {
  const content = String(record._replyDraft || '').trim();
  record._replyError = '';
  record._replyRefreshError = '';
  if (!content) {
    record._replyError = '請輸入回覆內容';
    return;
  }
  if (content.length > 500) {
    record._replyError = '回覆最多 500 字，請縮短一點';
    return;
  }
  const id = record.id ?? record.ID;
  record._replySaving = true;
  try {
    const reply = await parentReplyLearningRecordFeedback(token.value, id, content);
    record._replyDraft = '';
    const optimisticReply = {
      id: reply?.id || `local-${Date.now()}`,
      author_role: 'parent',
      author_name: '我（家長）',
      content,
      created_at: reply?.created_at || new Date().toISOString(),
    };
    record.parent_feedback = {
      ...(record.parent_feedback || {}),
      replies: [...(record.parent_feedback?.replies || []), optimisticReply],
      has_unread_reply: false,
      updated_at: new Date().toISOString(),
    };
    try {
      const refreshed = await getParentLearningRecordFeedback(token.value, id);
      if (refreshed) record.parent_feedback = refreshed;
    } catch (refreshError) {
      record._replyRefreshError = `回覆已送出，最新對話還在更新：${refreshError?.message || '請稍後重試'}`;
    }
    trackParentPortalEvent(token.value, 'parent.learning_feedback_reply', { record_id: id });
  } catch (e) {
    record._replyError = e?.message || '暫時無法送出，請稍後再試';
  } finally {
    record._replySaving = false;
  }
};

// 家長點開回饋區塊：準備草稿並（若已有回饋）載入最新對話串、標記已讀。
const onFeedbackBoxOpen = (record) => {
  prepareFeedbackDraft(record);
  if (record.parent_feedback && !record._threadLoaded) {
    record._threadLoaded = true;
    loadFeedbackThread(record);
  }
};

// 家長展開對話時取得最新回覆並標記已讀（清除紅點）。
const loadFeedbackThread = async (record) => {
  const id = record.id ?? record.ID;
  if (id == null || !record.parent_feedback) return;
  record._threadError = '';
  record._threadLoading = true;
  try {
    const refreshed = await getParentLearningRecordFeedback(token.value, id);
    if (refreshed) record.parent_feedback = refreshed;
  } catch (e) {
    record._threadError = e?.message || '對話暫時無法載入，請稍後重試';
  } finally {
    record._threadLoading = false;
  }
};

const appendFeedbackStarter = (record, line) => {
  prepareFeedbackDraft(record);
  const cur = String(record._feedbackDraft || '').trim();
  record._feedbackDraft = cur ? `${cur}\n${line}` : line;
  trackParentPortalEvent(token.value, 'parent.learning_feedback_starter', { line_len: line.length });
};

const openFeedbackForRecord = async (record, source, isCurrent) => {
  const id = record.id ?? record.ID;
  if (id == null) return;
  expandedRecords.add(id);
  prepareFeedbackDraft(record);
  await nextTick();
  await new Promise((r) => setTimeout(r, 80));
  if (!isCurrent()) return;
  document.getElementById(`pp-fb-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  document.getElementById(`pp-fb-ta-${id}`)?.focus();
  trackParentPortalEvent(token.value, 'parent.learning_feedback_opened', { record_id: id, source });
};

let feedbackJump = 0;
watch(activeTab, () => { feedbackJump++; }, { flush: 'sync' });

const jumpToFirstFeedbackSlot = async (source = 'engage_strip') => {
  const visit = captureVisit();
  const jump = ++feedbackJump;
  const isCurrent = () => jump === feedbackJump && visit() && activeTab.value === 'learning';
  if (!isCurrent() || lrLoading.value) return;
  let list = allLearningRecords.value || [];
  let target = list.find((r) => !r.parent_feedback);
  // The dashboard is paginated. A pending feedback count may refer to a
  // record beyond the first page, so keep using the existing read-only
  // pagination path until an actionable record is present.
  while (!target && lrHasMore.value && !lrLoading.value) {
    const previousLength = list.length;
    if (!(await loadMoreRecords()) || !isCurrent()) return;
    list = allLearningRecords.value || [];
    target = list.find((r) => !r.parent_feedback);
    if (list.length === previousLength) break;
  }
  if (!target) target = list[0];
  if (!target) return;
  await openFeedbackForRecord(target, source, isCurrent);
};

const statusLabel = lessonStatusLabel;

const crossCampusActionsEnabled = computed(() => {
  const mode = dashboard.value?.cross_campus_access;
  return !dashboard.value?.identity_group_id || mode === 'actions';
});
const {
  draft: suggestion, switching: suggestionSwitching, canSubmit: fbCanSubmit, submit: submitFeedbackForm,
} = useParentSuggestion({
  token, dashboard, appliedCampusScope, switchingStudent, switchingCampus, crossCampusActionsEnabled,
});

const canRequestLeave = (session) => !switchingScope.value && canRequestParentLeave(session, crossCampusActionsEnabled.value);

const openLeaveBox = (session) => {
  if (switchingScope.value || leaveSubmitting.value) return;
  leaveSessionId.value = session?.id ?? null;
  leaveReason.value = '';
  leaveError.value = '';
  leaveSuccess.value = '';
};

const closeLeaveBox = () => {
  leaveSessionId.value = null;
  leaveReason.value = '';
  leaveError.value = '';
};

let leaveScope = 0;
const submitLeaveRequest = async (session) => {
  if (!session?.id || leaveSessionId.value !== session.id || leaveSubmitting.value || switchingScope.value) return;
  const scope = leaveScope;
  if (isSessionStartedOrPast(session)) {
    leaveError.value = '這堂課已經開始了，請直接和分校聯絡，由分校幫您處理。';
    return;
  }
  leaveSubmitting.value = true;
  leaveError.value = '';
  leaveSuccess.value = '';
  try {
    const isLate = isLateLeave(session);
    const result = await parentRequestLeave(token.value, session.id, { reason: leaveReason.value });
    if (scope !== leaveScope) return;
    session.Status = result?.session?.status || 'leave_requested';
    session.LeaveWorkflowStatus = 'open';
    session.LeaveWorkflowReason = null;
    leaveSuccess.value = result?.message || (isLate
      ? '臨時請假申請已送出。已超過一般請假期限，補課／扣堂處理需由分校主任確認。'
      : '請假申請已送出。');
    trackParentPortalEvent(token.value, 'parent.leave_submitted', {
      session_id: session.id,
      status: session.Status,
      is_late: isLate,
    });
    closeLeaveBox();
  } catch (e) {
    if (scope !== leaveScope) return;
    leaveError.value = e?.message || '請假還沒送出，請再試一次，或直接和分校聯絡';
  } finally {
    if (scope === leaveScope) leaveSubmitting.value = false;
  }
};

const makeupToken = computed(() => {
  if (switchingScope.value || !crossCampusActionsEnabled.value) return '';
  if (dashboard.value?.identity_group_id && dashboard.value.pending_makeups === undefined) return '';
  return token.value;
});

watch([token, appliedCampusScope, () => dashboard.value?.student?.id], () => {
  // The server may still finish the old request. Its outcome belongs to the previous view.
  leaveScope++;
  leaveSubmitting.value = false;
  closeLeaveBox();
  leaveSuccess.value = '';
}, { flush: 'sync' });

const refreshingMakeups = ref(false);
const refreshMakeups = async () => {
  if (refreshingMakeups.value) return;
  refreshingMakeups.value = true;
  try {
    await loadDashboard({ resetRecords: false });
  } finally {
    refreshingMakeups.value = false;
  }
};

const onMakeupPicked = async ({ leaveCaseId, slot }) => {
  const current = dashboard.value;
  if (!makeupToken.value || !current) return;
  // Keep a confirmed booking out of the picker even if the next dashboard read fails.
  if (Array.isArray(current.pending_makeups)) {
    current.pending_makeups = current.pending_makeups.filter(row => row.id !== leaveCaseId);
  }
  const lesson = current.upcoming_sessions?.find(row => row.LeaveWorkflowId === leaveCaseId);
  if (lesson) lesson.LeaveWorkflowStatus = 'confirmed';
  leaveSuccess.value = `已完成補課時段預約。${slot.date} ${slot.start_time}–${slot.end_time}`;
  await loadDashboard({ resetRecords: false });
};

const toggleRecord = (id) => {
  if (expandedRecords.has(id)) expandedRecords.delete(id);
  else expandedRecords.add(id);
};

const formatDateTime = (dt) => {
  if (!dt) return '';
  return dt.length > 16 ? dt.substring(0, 16).replace('T', ' ') : dt;
};

// ── LIFF deep-link tab parameter ─────────────────────────────────────
// Reads ?tab= from URL to support Flex Message LIFF endpoint deep-links:
//   /parent?tab=schedule   → 課表（排課異動通知）
//   /parent?tab=attendance → 出勤紀錄（簽到通知，會導向學習 tab 並捲動）
//   /parent?tab=billing    → 帳務（繳費通知）
const urlTabParam = new URLSearchParams(window.location.search).get('tab') || '';
let _urlTabApplied = false;

const applyTabFromUrl = (tab) => {
  if (!tab || _urlTabApplied) return;
  _urlTabApplied = true;
  // Clear the param from the URL bar without a page reload
  try {
    const url = new URL(window.location.href);
    url.searchParams.delete('tab');
    window.history.replaceState({}, '', url.toString());
  } catch (_) { /* ignore */ }

  const validTabs = ['learning', 'schedule', 'billing'];
  if (tab === 'attendance') {
    openAttendanceTimeline();
  } else if (validTabs.includes(tab)) {
    activeTab.value = tab;
  }
};

// Apply tab param once dashboard is loaded
watch(dashboard, (d) => {
  if (d && urlTabParam) applyTabFromUrl(urlTabParam);
});

const loadDashboard = async ({ resetRecords = true, campusScopeOverride = null, requestId = null, onLoginRequired } = {}) => {
  if (!token.value || !portal.current()) return false;
  const current = portal.capture();
  const activeRequestId = requestId || ++dashboardRequestSequence.value;
  const requestedScope = campusScopeOverride == null ? campusScope.value : String(campusScopeOverride);
  dashboardError.value = '';
  try {
    const campusId = requestedScope !== 'all' ? requestedScope : null;
    const data = await getParentDashboard(token.value, {
      lrPage: 1,
      lrPerPage: recordsPerPage,
      scope: requestedScope === 'all' ? 'all' : 'campus',
      campusId,
    });
    if (activeRequestId !== dashboardRequestSequence.value || !current()) return false;
    // A link to another campus must not briefly render the cached view.
    if (onLoginRequired && urlCampusId && String(data.student?.campus_id) !== String(urlCampusId)) {
      logout();
      onLoginRequired();
      return false;
    }
    applyDashboard(data, requestedScope, resetRecords);
    dashboard.value = data;
    appliedCampusScope.value = requestedScope;
    trackParentPortalEvent(token.value, 'parent.dashboard_opened', {
      student_id: data?.student?.id || null,
      pending_total: data?.progress_summary?.pending_total || 0,
    });
    // PRD-B hotfix：以後端為唯一真相，伺服器沒回 students 即表示本人無關聯學生；
    // 主動 null 覆寫以清除舊版本殘留的 localStorage 快取。
    setStudents(data.students || null);
    await loadNotificationPreferences();
    return activeRequestId === dashboardRequestSequence.value && current();
  } catch (e) {
    if (activeRequestId !== dashboardRequestSequence.value || !current()) return false;
    // An expired parent token is an expected path for a public entry URL;
    // clear it quietly and let the login screen render without a console error.
    const status = Number(e?.status || e?.response?.status || 0);
    const isUnauthorized = status === 401 || /unauthorized/i.test(String(e?.message || ''));
    if (isUnauthorized) {
      logout();
      loginError.value = loginExpiredMessage;
      onLoginRequired?.();
      return false;
    }
    console.warn('Dashboard load failed:', e);
    dashboardError.value = e?.message || '資料暫時無法載入，請稍後重試';
    return false;
  }
};

const retryDashboard = () => loadDashboard({ resetRecords: true });

let prefsRequest = 0;
const loadNotificationPreferences = async () => {
  if (!token.value || notificationPrefsSaving.value || !portal.current()) return;
  const current = portal.capture();
  const request = ++prefsRequest;
  notificationPrefsLoading.value = true;
  notificationPrefsError.value = '';
  try {
    const prefs = await getParentNotificationPreferences(token.value);
    if (current() && request === prefsRequest) learningFeedbackPush.value = !!prefs.learning_feedback_push;
  } catch (e) {
    if (current() && request === prefsRequest) notificationPrefsError.value = e?.message || '通知設定暫時載入不了，請稍後再試';
  } finally {
    if (current() && request === prefsRequest) notificationPrefsLoading.value = false;
  }
};

const onLearningFeedbackPushToggle = async (event) => {
  if (!token.value || !lineLinked.value || notificationPrefsLoading.value || notificationPrefsSaving.value || !portal.current()) return;
  const current = portal.capture();
  const next = !!event?.target?.checked;
  const prev = learningFeedbackPush.value;
  learningFeedbackPush.value = next;
  notificationPrefsSaving.value = true;
  notificationPrefsError.value = '';
  try {
    await setParentNotificationPreferences(token.value, { learningFeedbackPush: next });
  } catch (e) {
    if (!current()) return;
    learningFeedbackPush.value = prev;
    notificationPrefsError.value = e?.message || '通知設定還沒存好，請再試一次';
  } finally {
    if (current()) notificationPrefsSaving.value = false;
  }
};

async function openStudent(result) {
  if (!portal.enter(result.token)) return;
  setStudents(result.students || null);
  await loadDashboard();
}

const login = async () => {
  if (loginLoading.value || token.value || !portal.current()) return;
  const current = portal.capture();
  loginError.value = '';
  if (!loginForm.value.Name?.trim() || !loginForm.value.Phone?.trim()) {
    loginError.value = '請輸入學生姓名和手機號碼';
    return;
  }
  loginLoading.value = true;
  try {
    const result = await parentLogin(loginForm.value);
    if (current()) await openStudent(result);
  } catch (error) {
    if (!current()) return;
    loginError.value = error.message || '還沒登入成功，請再看一次學生姓名和手機號碼';
  } finally {
    if (current()) loginLoading.value = false;
  }
};

const loginWithLine = async () => {
  if (loginLoading.value || token.value || !portal.current()) return;
  const current = portal.capture();
  loginLoading.value = true;
  loginError.value = '';
  try {
    if (!window.liff) {
      loginError.value = '請從 LINE 應用程式開啟此頁面';
      return;
    }
    if (!window.liff.isLoggedIn()) {
      // User not logged in to LIFF — trigger LINE login
      window.liff.login();
      return;
    }
    const accessToken = window.liff.getAccessToken();
    if (!accessToken) {
      throw new Error('LINE 登入過期了，請再登入一次');
    }
    const result = await parentLoginLine(accessToken, urlCampusId || null);
    if (current()) await openStudent(result);
  } catch (e) {
    if (!current()) return;
    const msg = e.message || 'LINE 還沒登入成功，請再試一次';
    // 查無綁定（後端 404）：不要顯示紅字錯誤，改走清楚的綁定/手動登入指引。
    if (/尚未綁定|未綁定/.test(msg)) {
      autoLineNotBound.value = true;
      loginError.value = '';
    } else {
      loginError.value = msg;
    }
  } finally {
    if (current()) loginLoading.value = false;
  }
};

const switchError = ref('');

const switchStudent = async (studentId) => {
  if (switchingScope.value || !portal.current()) return;
  if (studentId === dashboard.value?.student?.id) return;
  const current = portal.capture();
  switchingStudent.value = true;
  switchError.value = '';
  try {
    const result = await parentSwitchStudent(token.value, studentId);
    // Entering the new token clears the previous child at once, so a failed read can never leave them on screen.
    if (current()) await openStudent(result);
  } catch (e) {
    if (!current()) return;
    switchError.value = e.message || '還沒切換成功，請再試一次';
  } finally {
    if (current()) switchingStudent.value = false;
  }
};

const switchCampusScope = async () => {
  if (!token.value || switchingScope.value || !portal.current()) return;
  const requestedScope = String(campusScope.value || 'all');
  const requestId = ++dashboardRequestSequence.value;
  switchingCampus.value = true;
  try {
    const loaded = await loadDashboard({ resetRecords: true, campusScopeOverride: requestedScope, requestId });
    if (!loaded && token.value && requestId === dashboardRequestSequence.value) {
      campusScope.value = appliedCampusScope.value;
    }
  } catch (e) {
    console.warn('Switch campus scope failed:', e);
  } finally {
    switchingCampus.value = false;
  }
};

function resetParentView() {
  dashboardRequestSequence.value++;
  dashboard.value = null;
  dashboardError.value = '';
  loginForm.value = { Name: '', Phone: '' };
  loginError.value = '';
  loginLoading.value = false;
  liffLoading.value = false;
  autoLineNotBound.value = false;
  notificationPrefsLoading.value = false;
  notificationPrefsSaving.value = false;
  notificationPrefsError.value = '';
  learningFeedbackPush.value = true;
  switchingStudent.value = false;
  switchingCampus.value = false;
  switchError.value = '';
  campusScope.value = 'all';
  appliedCampusScope.value = 'all';
  activeTab.value = 'home';
  setStudents(null);
  applyDashboard(null);
  expandedLessonCourses.value = [];
  showAllAttendance.value = false;
}

const loadLiffSdk = () => new Promise((resolve) => {
  if (window.liff) { resolve(); return; }
  const s = document.createElement('script');
  s.charset = 'utf-8';
  s.src = 'https://static.line-scdn.net/liff/edge/2/sdk.js';
  s.onload = resolve;
  s.onerror = resolve; // resolve anyway so caller can check window.liff
  document.head.appendChild(s);
});

onMounted(async () => {
  let current = portal.capture();
  if (token.value) {
    // Only expiry or an explicitly different campus may resume automatic login.
    await loadDashboard({ onLoginRequired: () => { current = portal.capture(); } });
    if (!current() || token.value) return;
  }

  const isLineInApp = /Line/i.test(navigator.userAgent);
  let liffId = resolveParentLiffId();

  // 共用網域多分校：campus_id 指定的分校 LIFF 為權威，覆蓋 build-time 預設，
  // 確保拿到「這位家長所屬分校」的 LINE Login channel，userId 才能對上綁定。
  if (urlCampusId) {
    const byCampus = await resolveParentLiffIdByCampus(urlCampusId);
    if (!current()) return;
    if (byCampus) liffId = byCampus;
  }

  if (!liffId && isLineInApp) {
    liffId = await resolveParentLiffIdAsync();
  }

  if (!current()) return;
  const hasLiffId = !!String(liffId).trim();

  if (hasLiffId) await loadLiffSdk();

  if (window.liff && hasLiffId && current() && !loginLoading.value) {
    liffLoading.value = true;
    try {
      try {
        await window.liff.init({ liffId });
      } catch (initErr) {
        const msg = initErr.message || '';
        if (!msg.includes('already initialized') && !msg.includes('INIT_FAILED')) {
          throw initErr;
        }
      }

      if (!current()) return;
      try {
        liffAvailable.value = typeof window.liff.isLoggedIn === 'function';
      } catch { liffAvailable.value = false; }
      autoLineMode.value = liffAvailable.value && (isLineInApp || window.liff.isInClient());

      if (autoLineMode.value && !dashboard.value) {
        if (window.liff.isLoggedIn()) {
          await loginWithLine();
        } else {
          window.liff.login();
          return;
        }
      }
    } catch (e) {
      if (!current()) return;
      liffAvailable.value = false;
      autoLineMode.value = false;
    } finally {
      if (current()) liffLoading.value = false;
    }
  }
});
</script>

<style scoped>
.pp {
  max-width: 520px;
  margin: 0 auto;
  padding: 12px 12px 96px;
  font-family: -apple-system, "SF Pro Text", "PingFang TC", "Noto Sans TC", sans-serif;
  color: var(--ds-ink);
  min-height: 100vh;
  min-height: 100dvh;
  background: var(--ds-canvas-soft);
}
.pp-btn-logout {
  min-width: 44px; min-height: 44px;
}
.pp-btn-logout:focus-visible,
.pp-chip:focus-visible,
.pp-campus-select:focus-visible {
  outline: 3px solid var(--ds-focus-ring);
  outline-offset: 2px;
}
.pp-tab-bar {
  position: fixed; left: 0; right: 0; bottom: 0; z-index: var(--ds-z-sticky, 10);
  display: flex; max-width: 520px; margin: 0 auto;
  background: var(--tpl-glass-bg, var(--ds-canvas));
  backdrop-filter: blur(18px);
  -webkit-backdrop-filter: blur(18px);
  border-top: 1px solid var(--tpl-line, var(--ds-border));
  padding-bottom: env(safe-area-inset-bottom);
}
.pp-tab {
  flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center;
  gap: 2px; padding: 8px 4px; min-height: 56px; min-width: 44px; background: none; border: none;
  cursor: pointer; font-size: var(--ds-font-size-xs); color: var(--ds-ink-mute); transition: color .2s, background .2s;
  position: relative;
}
.pp-tab:focus-visible {
  z-index: 1;
  outline: 3px solid var(--ds-focus-ring);
  outline-offset: -3px;
}
.pp-tab.active { color: var(--ds-ink); font-weight: 700; }
.pp-tab:not(.active):hover { background: var(--ds-canvas-soft); color: var(--ds-ink); }
.pp-tab-badge {
  position: absolute; top: 6px; right: calc(50% - 18px);
  background: var(--ds-danger); color: var(--ds-canvas); border-radius: var(--ds-radius-pill);
  font-size: var(--ds-font-size-2xs); padding: 1px 5px; font-weight: 700; min-width: 16px;
  text-align: center;
}
.pp-tab-badge--soft {
  background: var(--ds-ink-mute);
  color: var(--ds-canvas);
  font-weight: 800;
}
@media (min-width: 768px) {
  .pp { max-width: 560px; padding: 20px 16px 96px; }
  .pp-tab-bar { max-width: 560px; }
}
</style>
