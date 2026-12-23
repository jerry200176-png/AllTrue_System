<template>
  <div class="th-page tw:px-[calc(var(--ds-space-4)-10px)] tw:md:px-0">
    <PageHeader
      title="教學工作台"
      context="查看今日待辦與本週跨分校課表。"
      class="tw:mb-4"
      data-guide="teacher-home-header"
    >
      <template v-if="weekHours?.hours != null" #context>
        <span class="tw:text-tpl-body tw:text-foreground" data-testid="teacher-week-hours">本週已上 <strong>{{ weekHours.hours }}</strong> 小時（{{ weekHours.lessons }} 堂，以已點名為準）</span>
      </template>
      <template #actions>
        <Button type="button" variant="outline" :class="control.pageIcon" aria-label="重新整理" title="重新整理"
          :disabled="refreshing" :aria-busy="refreshing || undefined" @click="refreshAll">
          <RefreshCw aria-hidden="true" :class="{ 'tw:motion-safe:animate-spin': refreshing }" />
        </Button>
      </template>
    </PageHeader>

    <!-- Single source of truth for today's work. Secondary metrics stay below the fold. -->
    <section
      id="teacher-work-queue"
      class="th-work-queue card"
      data-guide="teacher-home-today"
      aria-labelledby="teacher-work-queue-title"
    >
      <div class="th-work-queue__header">
        <div class="tw:min-w-0">
          <h3 id="teacher-work-queue-title" ref="workQueueTitle" tabindex="-1" class="tw:m-0 tw:text-tpl-list tw:font-bold">今天要完成</h3>
          <p class="th-work-queue__description">依照期限與影響排序；完成後會從清單移除。</p>
        </div>
        <span class="th-work-queue__count" aria-live="polite">{{ teacherTasksLoading ? '載入中…' : (teacherTasksError ? '待確認' : (teacherTasksProgressive ? `至少 ${teacherTaskCount} 項` : `${teacherTaskCount} 項`)) }}</span>
      </div>

      <div v-if="teacherTasksLoading" class="th-work-queue__list" role="status" aria-label="今日工作載入中" aria-busy="true">
        <Skeleton v-for="i in 3" :key="i" class="tw:h-18 tw:motion-reduce:animate-none" aria-hidden="true" />
      </div>
      <Alert v-else-if="teacherTasksError" tone="danger" title="今天的工作清單尚未完整載入" class="tw:mt-3 tw:text-tpl-body">
        <p v-if="!onlyLeaveFailed" class="tw:mt-1 tw:text-tpl-body">重新整理今日待辦，確認是否還有點名或評量。</p>
        <Button type="button" variant="outline" :class="control.row" class="tw:mt-2"
          :disabled="refreshing || (onlyLeaveFailed && leaveCard?.loadingPending)" @click="retryTeacherWorkQueue">
          {{ refreshing ? '整理中…' : (onlyLeaveFailed ? '重新載入請假待辦' : '重新整理') }}
        </Button>
      </Alert>
      <div v-else-if="teacherTasks.length === 0" class="tw:mt-3 tw:grid tw:justify-items-start tw:gap-2">
        <p role="status" class="tw:m-0 tw:text-tpl-body tw:font-semibold">今天沒有待完成工作</p>
        <Button type="button" variant="outline" :class="control.row" @click="scrollToWeekSchedule">查看本週課表</Button>
      </div>
      <div v-else class="th-work-queue__list">
        <Alert v-if="teacherTasksProgressive" title="已載入的工作可以先處理" class="tw:text-tpl-body">
          <p class="tw:mt-1 tw:text-tpl-body">其他待辦仍在整理，項目與順序可能變動。</p>
        </Alert>
        <Alert v-if="teacherTasksPartialError" tone="warning" title="部分待辦尚未載入" class="tw:text-tpl-body">
          <p class="tw:mt-1 tw:text-tpl-body">{{ teacherTasksPartialError }}其他工作仍可繼續處理。</p>
        </Alert>
        <article
          class="th-next-action"
          data-guide="teacher-next-action"
          aria-labelledby="teacher-next-action-title"
        >
          <div class="th-next-action__marker" aria-hidden="true">
            <span class="material-symbols-outlined">arrow_forward</span>
          </div>
          <div class="th-next-action__content">
            <p class="th-next-action__eyebrow">{{ teacherTasksProgressive ? '已載入，可先做' : '現在先做' }}</p>
            <div class="th-next-action__title-row">
              <span class="th-work-task__type">{{ teacherTaskTypeLabel(teacherTasks[0].type) }}</span>
              <h4 id="teacher-next-action-title">{{ teacherTasks[0].title }}</h4>
            </div>
            <p class="th-next-action__summary">{{ teacherTasks[0].summary }}</p>
            <small v-if="teacherTasks[0].type !== 'leave'">期限：{{ teacherTasks[0].dueAt || '今天' }}</small>
          </div>
          <Button type="button" variant="default" :class="control.row" class="th-next-action__cta" @click="openTeacherTask(teacherTasks[0])">
            {{ teacherTasks[0].actionLabel }}
          </Button>
        </article>

        <details v-if="!teacherTasksProgressive" class="th-priority-disclosure tw:group">
          <AttendanceDisclosureSummary title="查看排序規則" />
          <section class="th-priority-rules-panel" aria-labelledby="th-priority-rules-title">
            <h4 id="th-priority-rules-title">今天的處理順序</h4>
            <ol class="th-priority-rules">
              <li class="th-priority-rules__item">
                <strong>先處理需修改或逾期</strong>
                <span>先排除會影響後續工作的項目。</span>
              </li>
              <li class="th-priority-rules__item">
                <strong>再處理今天尚未完成</strong>
                <span>包含點名、學習評量和請假確認。</span>
              </li>
              <li class="th-priority-rules__item">
                <strong>最後查看家長回覆</strong>
                <span>需要回覆的訊息會保留在工作列。</span>
              </li>
            </ol>
          </section>
        </details>

        <div v-if="teacherTasks.length > 1" class="th-work-queue__remaining" data-guide="teacher-secondary-actions">
          <p class="th-work-queue__remaining-label">{{ teacherTasksProgressive ? '其他已載入工作' : '接著處理' }}</p>
          <article v-for="task in teacherTasks.slice(1)" :key="task.id" class="th-work-task">
            <div class="th-work-task__main">
              <div class="th-work-task__title-row">
                <span class="th-work-task__type">{{ teacherTaskTypeLabel(task.type) }}</span>
                <strong>{{ task.title }}</strong>
              </div>
              <p>{{ task.summary }}</p>
              <small v-if="task.type !== 'leave'">期限：{{ task.dueAt || '今天' }}</small>
            </div>
            <Button type="button" variant="ghost" :class="control.row" class="th-work-task__cta" @click="openTeacherTask(task)">
              {{ task.actionLabel }}
            </Button>
          </article>
        </div>
      </div>
    </section>
    <TeacherLeaveConfirmCard ref="leaveCard" :key="`${props.userId}:${props.branchId}`" />
    <!-- Clock-in Status Card (sibling button below: never nest a button inside the card button) -->
    <div class="th-clockin-wrap">
    <button
      type="button"
      class="th-clockin-card card"
      data-guide="teacher-home-clockin"
      aria-describedby="teacher-clockin-status"
      :class="clockinCardClass"
      @click="goAttendance"
    >
      <span class="th-clockin-header">
        <span class="th-clockin-icon-wrap" aria-hidden="true">
          <Fingerprint class="tw:size-5" />
        </span>
        <span class="th-clockin-title-group">
          <span id="teacher-clockin-title" class="th-clockin-title">今日打卡狀態</span>
          <span id="teacher-clockin-status" class="th-clockin-badge" :class="clockinBadgeClass" aria-live="polite">{{ clockinBadgeLabel }}</span>
        </span>
        <ChevronRight class="th-clockin-arrow" aria-hidden="true" />
      </span>
      <span class="th-clockin-chips" v-if="!clockinLoading && !clockinError">
        <span class="th-clockin-chip">
          <span class="th-chip-label">簽到</span>
          <span class="th-chip-val" v-if="clockinRecord.sign_in_dt">
            {{ formatTime(clockinRecord.sign_in_dt) }}
          </span>
          <span class="th-chip-val th-chip-empty" v-else>—</span>
        </span>
        <span class="th-clockin-chip">
          <span class="th-chip-label">簽退</span>
          <span class="th-chip-val" v-if="clockinRecord.sign_out_dt">
            {{ formatTime(clockinRecord.sign_out_dt) }}
          </span>
          <span class="th-chip-val th-chip-warn" v-else-if="clockinRecord.sign_in_dt">未簽退</span>
          <span class="th-chip-val th-chip-empty" v-else>—</span>
        </span>
      </span>
      <span class="th-clockin-chips" v-else-if="clockinLoading" aria-hidden="true">
        <span v-for="item in 2" :key="item" class="tw:h-15 tw:flex-1 tw:rounded-md tw:bg-primary/10 tw:motion-safe:animate-pulse" />
      </span>

      <span v-else class="th-clockin-hint">打卡狀態無法載入，請稍後重新整理。</span>

      <span class="th-clockin-hint" v-if="!clockinLoading && !clockinError && clockinRecord.first_class_start_time">
        <Clock3 class="tw:size-4 tw:shrink-0" aria-hidden="true" />
        <span>第一堂課：{{ clockinRecord.first_class_start_time }}</span>
      </span>
    </button>
    <Alert v-if="clockinPunchError" tone="danger" :title="clockinPunchError" class="tw:mb-3 tw:text-tpl-body" />
    <Button
      v-if="canWebClock"
      type="button"
      :class="control.row"
      class="tw:mb-3 tw:w-full"
      :disabled="clockinPunching"
      @click="askClock"
    >
      {{ clockinOpen ? '下班打卡' : '上班打卡' }}
    </Button>
    <!-- #6558：按下先確認，免得手滑就打卡。取消不送出任何東西。 -->
    <AlertDialog :open="Boolean(clockConfirm)" @update:open="open => { if (!open) clockConfirm = null; }">
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle class="tw:text-tpl-unit">確認{{ clockConfirm?.intent === 'out' ? '下班' : '上班' }}打卡？</AlertDialogTitle>
        </AlertDialogHeader>
        <AlertDialogDescription class="tw:text-tpl-body">
          現在 {{ clockConfirm?.at }}，會記在你目前選的分校。實際時間以系統收到的時間為準。
        </AlertDialogDescription>
        <AlertDialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2">
          <AlertDialogCancel :class="control.row">取消</AlertDialogCancel>
          <Button type="button" :class="control.row" data-testid="clock-confirm" @click="confirmClock">
            確認{{ clockConfirm?.intent === 'out' ? '下班' : '上班' }}
          </Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
    </div>

    <details :class="surface.card" class="tw:group tw:mb-3 tw:min-w-0">
      <AttendanceDisclosureSummary title="我的本月打卡紀錄" />
      <div class="tw:px-4 tw:pt-2 tw:pb-3">
        <TeacherMonthlyAttendance title="我的月出勤表" />
      </div>
    </details>

    <!-- Keep the warm brand moment after the operational queue so it cannot hide
      the first action. The illustration remains decorative and the copy remains
      available as real text and a keyboard-focusable link. -->
    <section class="th-companion" data-guide="teacher-home-companion" aria-labelledby="teacher-companion-title">
      <div class="th-companion__copy">
        <p class="th-companion__eyebrow">今天的節奏</p>
        <h3 id="teacher-companion-title">{{ teacherTasksLoading ? '先準備今天的課務' : (teacherTasksError ? '今天的工作需要重新整理' : (teacherTasksProgressive ? '已載入的工作可先處理' : (teacherTasks.length ? '先完成最重要的一件事' : '今天的課務完成了'))) }}</h3>
        <p class="th-companion__description">
          {{ teacherTasksLoading ? '正在整理今天的任務，等一下就會顯示。' : (teacherTasksError ? '部分工作資料暫時無法載入，請重新整理後再開始處理。' : (teacherTasksProgressive ? `目前至少有 ${teacherTaskCount} 項工作，其他待辦仍在整理。` : (teacherTasks.length ? `還有 ${teacherTaskCount} 項工作，完成一項就更接近下課。` : '可以放心查看本週課表，準備下一堂課。'))) }}
        </p>
        <button v-if="teacherTasksError" type="button" class="th-companion__action" :disabled="refreshing" @click="refreshAll">
          <span>{{ refreshing ? '重新整理中…' : '重新整理今日任務' }}</span>
          <span class="material-symbols-outlined" aria-hidden="true">refresh</span>
        </button>
        <a v-else class="th-companion__action" href="#teacher-work-queue-title" @click="focusTeacherWorkQueue">
          <span>{{ teacherTasks.length || teacherTasksLoading ? '查看今日任務' : '查看今日摘要' }}</span>
          <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span>
        </a>
      </div>
      <div class="th-companion__art" aria-hidden="true">
        <span class="th-companion__spark th-companion__spark--one">✦</span>
        <span class="th-companion__spark th-companion__spark--two">✦</span>
        <img :src="learningCompanionUrl" alt="" width="180" height="198" fetchpriority="high" />
      </div>
    </section>

    <div v-if="streakChipVisible" class="th-secondary-motivation" aria-label="工作進度與品牌資訊">
      <span v-if="streakChipVisible" class="th-streak-chip" role="status">
        <span class="material-symbols-outlined th-streak-icon" aria-hidden="true">local_fire_department</span>
        連續使用 <strong>{{ streakCurrent }}</strong> 天
        <span v-if="streakLongest > streakCurrent" class="th-streak-longest">（累積最高 {{ streakLongest }}）</span>
      </span>
    </div>


    <!-- B. Weekly Schedule (merged across all branches) -->
    <section class="th-week card" data-guide="teacher-home-week" aria-labelledby="teacher-week-title">
      <div class="th-week-header">
        <h3 id="teacher-week-title" ref="weekTitle" class="th-section-title" tabindex="-1">
          <span class="material-symbols-outlined th-section-icon" aria-hidden="true">date_range</span>
          本週課表
          <span class="th-week-badge" v-if="allBranchNames.length > 1">{{ allBranchNames.length }} 校合併</span>
        </h3>
        <div class="th-week-nav">
          <Button type="button" variant="ghost" :class="control.pageIcon" @click="weekOffset--" title="上一週" aria-label="上一週">
            <ChevronLeft aria-hidden="true" />
          </Button>
          <span class="th-week-label">{{ weekLabel }}</span>
          <Button type="button" variant="ghost" :class="control.pageIcon" @click="weekOffset++" title="下一週" aria-label="下一週">
            <ChevronRight aria-hidden="true" />
          </Button>
        </div>
      </div>
      <Alert v-if="weekLoadError" :tone="weekLoadedOnce ? 'info' : 'danger'" :title="weekLoadError" class="tw:my-3 tw:text-tpl-body">
        <p v-if="weekLoadedOnce" class="tw:mt-1 tw:text-tpl-body">仍顯示這週上次成功載入的課表。</p>
        <Button type="button" variant="outline" :class="control.row" class="tw:mt-2" @click="retryWeekSchedule">重試</Button>
      </Alert>

      <div v-if="loadingWeek && !weekLoadedOnce" class="tw:grid tw:gap-2 tw:py-3" role="status" aria-label="課表載入中" aria-busy="true">
        <Skeleton v-for="i in 3" :key="i" class="tw:h-11 tw:motion-reduce:animate-none" aria-hidden="true" />
      </div>
      <div v-else-if="weekLoadedOnce" class="th-days" :aria-busy="loadingWeek ? 'true' : 'false'">
        <details
          v-for="day in weekDays"
          :key="day.date"
          class="th-day"
          :class="{ 'th-day-today': day.isToday }"
          :open="day.isToday"
        >
          <summary class="th-day-summary">
            <span class="th-day-dot" :class="{ 'th-day-dot-today': day.isToday }"></span>
            <span class="th-day-label">{{ day.label }}</span>
            <span class="th-day-short-date">{{ day.shortDate }}</span>
            <span v-if="day.isToday" class="th-today-tag">今天</span>
            <span class="th-day-count">{{ day.events.length }} 堂</span>
          </summary>
          <div v-if="day.events.length === 0" class="th-day-empty">無排課</div>
          <div v-else class="th-day-events">
            <div
              v-for="ev in day.events"
              :key="ev.key"
              class="th-event"
              :class="{
                'th-report-retry': failedReportId === ev.id,
                'th-event-done': ev.status === 'attended' || ev.formStatus === 'approved',
                'th-event-leave': ev.formStatus === 'leave',
              }"
            >
              <div class="th-event-time">
                <span>{{ ev.startTime }}</span><span class="th-event-time-separator">–</span><span>{{ ev.endTime }}</span>
              </div>
              <button
                type="button"
                class="th-event-details"
                @click="openCourseDetails(ev)"
              >
                <span class="tw:sr-only">查看課程詳情</span>
                <span class="th-event-info">
                  <span class="th-event-student">{{ ev.studentName }}</span>
                  <span class="th-event-meta">
                    <span class="th-event-subject">{{ ev.subject }}</span>
                    <span v-if="campusIdFrom(ev.branchId)" class="th-branch-chip" :style="{ '--campus-color': branchColor(ev.branchId) }">{{ branchShortName(ev.branchId) }}</span>
                    <span v-if="ev.formStatus && ev.formStatus !== 'missing'" :class="['th-form-chip', `th-form-${ev.formStatus}`]">{{ formStatusLabel(ev.formStatus) }}</span>
                  </span>
                </span>
                <ChevronRight class="th-event-details-icon" aria-hidden="true" />
              </button>
              <div class="th-event-actions">
                <Button
                  v-if="!ev.isProjected && (ev.formStatus === 'missing' || ev.formStatus === 'changes_requested')"
                  type="button"
                  class="th-fill-btn"
                  :class="control.row"
                  variant="outline"
                  @click="goFillRecord(ev)"
                  title="填寫評量"
                  :aria-label="ev.formStatus === 'changes_requested' ? '開啟需修改的評量' : '開啟待填評量'"
                >
                  <FilePenLine aria-hidden="true" />
                  <span class="th-event-action-label">評量</span>
                </Button>
                <Button
                  v-else-if="!ev.isProjected && ev.formStatus === 'pending'"
                  type="button"
                  class="th-fill-btn"
                  :class="control.row"
                  variant="outline"
                  @click="goFillRecord(ev)"
                  title="查看已送出評量"
                  aria-label="查看評量，已送出、等待主任核准"
                >
                  查看評量
                </Button>
                <CircleCheck v-else-if="ev.formStatus === 'approved'" class="th-check-icon" aria-hidden="true" />
                <Button
                  v-if="!ev.isProjected"
                  type="button"
                  class="th-report-btn"
                  :class="[control.row, { 'th-report-btn--active': activeReportMap[ev.id] }]"
                  variant="ghost"
                  :aria-label="reportButtonLabel(ev.id)"
                  :title="reportButtonLabel(ev.id)"
                  :aria-busy="(reportFetching && reportModalSession?.sessionId === ev.id) || undefined"
                  @click.stop="openReport(ev, $event)"
                >
                  <LoaderCircle v-if="reportFetching && reportModalSession?.sessionId === ev.id" class="tw:motion-safe:animate-spin" aria-hidden="true" />
                  <Flag v-else aria-hidden="true" />
                  <span class="th-event-action-label">{{ failedReportId === ev.id ? '重試' : activeReportMap[ev.id] ? '查看' : '回報' }}</span>
                </Button>
                <span v-else class="th-form-chip th-form-pending">待建立堂次</span>
              </div>
              <p v-if="failedReportId === ev.id" role="alert" class="th-event-feedback tw:m-0 tw:text-tpl-caption">無法查詢此堂回報，請再點旗標重試。</p>
            </div>
          </div>
        </details>
      </div>
    </section>

  </div>

  <ReportDiscrepancyModal
    v-if="reportModalOpen"
    :branch-id="reportModalSession?.branchId"
    :class-session-id="reportModalSession?.sessionId"
    :session-context="reportModalSession"
    :return-focus="reportTrigger"
    :existing="reportModalExisting"
    @close="reportModalOpen = false"
    @submitted="handleReportSubmitted"
    @withdrawn="handleReportWithdrawn"
  />
</template>

<script setup>
import { ref, shallowReactive, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { ChevronLeft, ChevronRight, CircleCheck, Clock3, FilePenLine, Fingerprint, Flag, LoaderCircle, RefreshCw } from 'lucide-vue-next';
import learningCompanionUrl from '../assets/alltrue-learning-companion.png';
import { supabase } from '../supabase';
import { branches, campusIdFrom, getBranchName } from '../lib/useBranches';
import { fetchClassSessions, fetchClassSessionsProjection } from '../lib/classSessionsApi';
import { quietly } from '../lib/loadingBar.js';
import { resolveLearningSessionState } from '../lib/sessionConsistency.js';
import { dedupeSessionsByStudentSlot } from '../lib/classSessionPick';
import ReportDiscrepancyModal from '../components/ReportDiscrepancyModal.vue';
import TeacherLeaveConfirmCard from '../components/TeacherLeaveConfirmCard.vue';
import TeacherMonthlyAttendance from '../components/TeacherMonthlyAttendance.vue';
import AttendanceDisclosureSummary from '../components/AttendanceDisclosureSummary.vue';
import { Alert } from '@/components/ui/alert';
import {
  AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { PageHeader, control, surface } from '@/components/ui/page';
import { Skeleton } from '@/components/ui/skeleton';
import { fetchActiveForSession } from '../lib/scheduleDiscrepanciesApi.js';
import { trackAdoptionEvent } from '../lib/adoptionTelemetry';
import { buildTeacherTasks, countTeacherTasks } from '../lib/teacherDailyWorkflow.js';
import { fetchTeacherTodayAttendance } from '../lib/teacherTodayAttendance.js';
import { teacherWorkQueuePhase } from '../lib/teacherWorkQueuePresentation.js';
import {
  readTeacherStreak,
  isTeacherStreakDisplayEnabled,
  TEACHER_STREAK_REFRESH_EVENT,
} from '../lib/teacherLoginStreak';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  userId: { type: [Number, String], default: null },
  userRole: { type: String, default: '' },
  teacherBranchIds: { type: Array, default: () => [] },
  unreadFeedbackCount: { type: Number, default: 0 },
  feedbackQueueEpoch: { type: Number, default: 0 },
});

const emit = defineEmits(['navigate', 'navigate-learning', 'navigate-exam']);

const getToken = async () => {
  const { data: { session } } = await supabase.auth.getSession();
  return session?.access_token;
};

const refreshing = ref(false);
const streakCurrent = ref(0);
const streakLongest = ref(0);
const streakDisplayOn = ref(false);
const streakChipVisible = computed(() => streakDisplayOn.value && streakCurrent.value > 0);

function refreshTeacherStreakUi() {
  streakDisplayOn.value = isTeacherStreakDisplayEnabled();
  const s = readTeacherStreak();
  streakCurrent.value = s?.current ?? 0;
  streakLongest.value = s?.longest ?? 0;
}

// ── Teacher clock-in status ──
const clockinLoading = ref(true);
const clockinError = ref(false);
const clockinRecord  = ref({});
let clockinLoadSequence = 0;

const clockinBadgeClass = computed(() => {
  if (clockinLoading.value || clockinError.value) return 'th-badge-warn';
  const s = clockinRecord.value.status;
  if ((s === 'normal' || s === 'late') && !clockinRecord.value.sign_in_dt) return 'th-badge-warn';
  if (!s || s === 'no_record') return 'th-badge-warn';
  if (s === 'normal') return 'th-badge-ok';
  if (s === 'late')   return 'th-badge-late';
  return 'th-badge-warn';
});

const clockinBadgeLabel = computed(() => {
  if (clockinLoading.value) return '確認中';
  if (clockinError.value) return '無法確認';
  const { status: s, sign_in_dt: signedIn, sign_out_dt: signedOut } = clockinRecord.value;
  if (s === 'no_record' && !signedIn && !signedOut) return '尚未打卡';
  if ((s === 'normal' || s === 'late') && !signedIn) return '待確認';
  if (s === 'normal') return signedOut ? '已完成' : '上班中';
  if (s === 'late')   return '遲到';
  return '待確認';
});

// Card-level status class: controls left border colour
const clockinCardClass = computed(() => {
  if (clockinLoading.value || clockinError.value) return 'th-ckin-empty';
  const s = clockinRecord.value.status;
  if ((s === 'normal' || s === 'late') && !clockinRecord.value.sign_in_dt) return 'th-ckin-empty';
  if (!s || s === 'no_record') return 'th-ckin-empty';
  if (s === 'late')   return 'th-ckin-late';
  if (s === 'normal') return clockinRecord.value.sign_out_dt ? 'th-ckin-done' : 'th-ckin-working';
  return 'th-ckin-empty';
});

// 手機打卡：只在 web_clock_campus_ids 含目前分校時出現（後端同一份規則）。
// ponytail: no offline queue — a failed punch shows an error and the teacher retries; add a queue only if poor networks keep failing.
const clockinPunching = ref(false);
const clockinPunchError = ref(''); // 空字串 = 沒有錯誤
const canWebClock = computed(() => !clockinLoading.value && !clockinError.value
  && (clockinRecord.value.web_clock_campus_ids || []).includes(Number(props.branchId)));
// 「下班」只對在這間分校開著的那筆；在別的分校上班中 → 這裡是「上班」（後端會先把那邊簽退）。
const clockinOpen = computed(() => !!clockinRecord.value.sign_in_dt && !clockinRecord.value.sign_out_dt
  && Number(clockinRecord.value.sign_in_campus_id ?? props.branchId) === Number(props.branchId));

// #6558：確認視窗。按下時就把「做什麼、哪個分校」定住；送出用定住的值，不再讀當下畫面。
const clockConfirm = ref(null); // { intent: 'in' | 'out', campusId, at: 'HH:MM' } | null
function askClock() {
  if (clockinPunching.value || !canWebClock.value) return;
  const now = new Date();
  clockConfirm.value = {
    intent: clockinOpen.value ? 'out' : 'in',
    campusId: Number(props.branchId),
    at: `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`,
  };
}
function confirmClock() {
  const confirmed = clockConfirm.value;
  clockConfirm.value = null;
  if (confirmed) webClock(confirmed.intent, confirmed.campusId);
}
// 視窗開著時，分校、上下班狀態、日期或可不可以打卡只要變了，就關掉重新確認，不送出舊的意思。
watch(
  [() => props.branchId, clockinOpen, canWebClock, () => clockinRecord.value.date],
  () => { clockConfirm.value = null; },
);

async function webClock(intent, campusId) {
  if (clockinPunching.value) return;
  clockinPunching.value = true;
  clockinPunchError.value = '';
  try {
    const token = await getToken();
    const res = await fetch('/api/v1/teacher-attendance/clock', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ campus_id: campusId, intent }),
    });
    if (res.status === 409) {
      // 卡片是舊的（例如剛在別的分校刷卡）：再按也沒用，顯示原因並重新讀狀態。
      clockinPunchError.value = (await res.json().catch(() => ({}))).message || '目前不能打卡，請重新整理';
      fetchClockinStatus();
      return;
    }
    if (!res.ok) throw new Error('clock failed');
    // 回應就是今日狀態（含 already_in / already_out）：直接更新卡片，不再多打一次 today。
    const body = await res.json();
    if (!body || typeof body !== 'object' || !body.status) throw new Error('invalid clock response');
    clockinLoadSequence++;
    clockinError.value = false;
    clockinRecord.value = body;
  } catch {
    clockinPunchError.value = '打卡沒有成功，請再按一次';
  } finally {
    clockinPunching.value = false;
  }
}

async function fetchClockinStatus() {
  const sequence = ++clockinLoadSequence;
  clockinLoading.value = true;
  clockinError.value = false;
  try {
    const token = await getToken();
    const res = await fetch('/api/v1/teacher-attendance/today', {
      headers: { Authorization: `Bearer ${token}` },
    });
    if (!res.ok) throw new Error('clock-in status unavailable');
    const record = await res.json();
    if (!record || typeof record !== 'object' || Array.isArray(record)
      || (!record.status && !record.sign_in_dt && !record.sign_out_dt)) {
      throw new Error('invalid clock-in status');
    }
    if (sequence !== clockinLoadSequence) return;
    clockinRecord.value = record;
  } catch {
    if (sequence !== clockinLoadSequence) return;
    clockinRecord.value = {};
    clockinError.value = true;
  } finally {
    if (sequence === clockinLoadSequence) clockinLoading.value = false;
  }
}

function formatTime(dt) {
  if (!dt) return '';
  return dt.length >= 16 ? dt.slice(11, 16) : dt;
}

// ── Report discrepancy modal ──
const reportModalOpen = ref(false);
const reportTrigger = ref(null);
const reportModalSession = ref(null); // { sessionId, date, time, subject, student, branchId }
const reportModalExisting = ref(null);
const activeReportMap = ref({});      // { [sessionId]: discrepancy | null }
const reportFetching = ref(false);
let reportRequest = 0;
let reportScope = 0;
const failedReportId = ref(null);
const awaitingReplyCount = ref(0);
const awaitingReplyLoading = ref(false);
const awaitingReplyLoadError = ref('');

// ── Today's pending attendance ──
const loadingAttendance = ref(true);
const pendingAttendance = ref([]);
const projectedAttendanceCount = ref(0);
let attendanceLoadSequence = 0;
const attendanceLoadError = ref('');

function localTodayYmd() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

async function fetchPendingAttendance() {
  const sequence = ++attendanceLoadSequence;
  loadingAttendance.value = true;
  attendanceLoadError.value = '';
  try {
    const token = await getToken();
    if (sequence !== attendanceLoadSequence) return;
    const { rows, projectedCount } = await fetchTeacherTodayAttendance(token);
    if (sequence !== attendanceLoadSequence) return;
    pendingAttendance.value = rows;
    projectedAttendanceCount.value = projectedCount;
  } catch {
    if (sequence !== attendanceLoadSequence) return;
    pendingAttendance.value = [];
    projectedAttendanceCount.value = 0;
    attendanceLoadError.value = '今日點名資料暫時無法載入';
  } finally {
    if (sequence === attendanceLoadSequence) loadingAttendance.value = false;
  }
}

async function fetchAwaitingReplyCount() {
  awaitingReplyLoading.value = true;
  awaitingReplyLoadError.value = '';
  try {
    const token = await getToken();
    if (!token) {
      awaitingReplyLoadError.value = '家長回覆資料暫時無法載入';
      return;
    }
    const res = await fetch('/api/v1/me/awaiting-reply-count', {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    });
    if (!res.ok) {
      awaitingReplyCount.value = 0;
      awaitingReplyLoadError.value = '家長回覆資料暫時無法載入';
      return;
    }
    const json = await res.json().catch(() => ({}));
    awaitingReplyCount.value = Number(json?.awaiting_reply_count || 0);
  } catch {
    awaitingReplyCount.value = 0;
    awaitingReplyLoadError.value = '家長回覆資料暫時無法載入';
  } finally {
    awaitingReplyLoading.value = false;
  }
}

// #6460: own taught hours this week. A side fact: a failed load shows nothing rather than an error.
const weekHours = ref(null);
async function fetchWeekHours() {
  try {
    const token = await getToken();
    if (!token) return;
    const res = await fetch('/api/v1/me/week-hours', { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
    weekHours.value = res.ok ? await res.json() : null;
  } catch {
    weekHours.value = null;
  }
}

// ── Pending exam grades (published rounds with incomplete students) ──
const pendingExams = ref([]);
const pendingExamsLoadError = ref('');
let pendingExamsLoadSequence = 0;

async function fetchPendingExams() {
  const requestSequence = ++pendingExamsLoadSequence;
  pendingExamsLoadError.value = '';
  try {
    const token = await getToken();
    if (!token) {
      pendingExamsLoadError.value = '段考待登資料暫時無法載入';
      return;
    }
    const res = await fetch('/api/v1/me/exam-pending-summary', {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    });
    if (requestSequence !== pendingExamsLoadSequence) return;
    if (!res.ok) {
      pendingExams.value = [];
      pendingExamsLoadError.value = '段考待登資料暫時無法載入';
      return;
    }
    const json = await res.json().catch(() => ({}));
    pendingExams.value = Array.isArray(json?.data?.rounds) ? json.data.rounds : [];
  } catch {
    if (requestSequence !== pendingExamsLoadSequence) return;
    pendingExams.value = [];
    pendingExamsLoadError.value = '段考待登資料暫時無法載入';
  }
}

// ── Overdue learning records (past 7 days, attended but missing) ──
const loadingOverdue = ref(false);
const overdueRecords = ref([]);
const overdueLoadError = ref('');
let overdueLoadSequence = 0;

async function fetchOverdueLearning() {
  const requestSequence = ++overdueLoadSequence;
  loadingOverdue.value = true;
  overdueLoadError.value = '';
  try {
    const token = await getToken();
    if (!token) {
      overdueLoadError.value = '補填提醒資料暫時無法載入';
      return;
    }

    const today = new Date();
    const sevenDaysAgo = new Date(today);
    sevenDaysAgo.setDate(today.getDate() - 7);
    const yesterday = new Date(today);
    yesterday.setDate(today.getDate() - 1);
    const startStr = formatDateUtil(sevenDaysAgo);
    const endStr = formatDateUtil(yesterday);

    const branchIds = props.teacherBranchIds.length > 0
      ? props.teacherBranchIds.map(Number).filter(id => id > 0)
      : (props.branchId ? [Number(props.branchId)] : []);

    let allItems = [];

    if (branchIds.length === 0) {
      const result = await fetchClassSessions({ token, start: startStr, end: endStr, perPage: 200 });
      allItems = result.items || [];
    } else {
      const results = await Promise.allSettled(
        branchIds.map(bid =>
          fetchClassSessions({ token, branchId: bid, start: startStr, end: endStr, perPage: 200 })
        )
      );
      if (results.every(result => result.status === 'rejected')) {
        throw new Error('all branch overdue requests failed');
      }
      const seenIds = new Set();
      results.forEach(r => {
        if (r.status === 'fulfilled') {
          for (const item of (r.value.items || [])) {
            if (!seenIds.has(item.id)) {
              seenIds.add(item.id);
              allItems.push(item);
            }
          }
        }
      });
    }

    allItems = dedupeSessionsByStudentSlot(allItems);

    const missing = allItems.filter(s => {
      const st = String(s.status || '').toLowerCase();
      const lr = String(s.learningRecordStatus || 'missing').toLowerCase();
      return st === 'attended' && lr === 'missing';
    });

    missing.sort((a, b) => b.date.localeCompare(a.date) || b.startTime.localeCompare(a.startTime));
    if (requestSequence !== overdueLoadSequence) return;
    overdueRecords.value = missing;
  } catch {
    if (requestSequence !== overdueLoadSequence) return;
    overdueLoadError.value = '補填提醒資料暫時無法載入';
  } finally {
    if (requestSequence === overdueLoadSequence) loadingOverdue.value = false;
  }
}

function formatDateUtil(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

// ── Weekly schedule (merged across ALL teacher branches) ──
const weekOffset = ref(0);
const todayStr = ref(localTodayYmd());
const weekTitle = ref(null);
const weekStates = shallowReactive(new Map());
const pendingWeeks = new Map();
const initialWeekState = { sessions: null, loading: true, error: '', checkedAt: 0 };
const teacherScheduleScope = computed(() => JSON.stringify([props.userId, [...props.teacherBranchIds].sort()]));
const WEEK_STALE_MS = 60000;

const dayNames = ['日', '一', '二', '三', '四', '五', '六'];

function getWeekRange(offset) {
  const d = new Date(`${todayStr.value}T12:00:00`);
  const day = d.getDay();
  const monday = new Date(d);
  monday.setDate(d.getDate() - ((day + 6) % 7) + offset * 7);
  monday.setHours(0, 0, 0, 0);
  const sunday = new Date(monday);
  sunday.setDate(sunday.getDate() + 6);
  const start = formatDate(monday);
  return { monday, sunday, start, end: formatDate(sunday), key: `${teacherScheduleScope.value}:${start}` };
}

function formatDate(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

const selectedWeek = computed(() => getWeekRange(weekOffset.value));
const currentWeek = computed(() => getWeekRange(0));
const selectedWeekState = computed(() => weekStates.get(selectedWeek.value.key) || initialWeekState);
const currentWeekState = computed(() => weekStates.get(currentWeek.value.key) || initialWeekState);
const loadingWeek = computed(() => selectedWeekState.value.loading);
const weekLoadedOnce = computed(() => selectedWeekState.value.sessions !== null);
const weekLoadError = computed(() => selectedWeekState.value.error);
const weekLabel = computed(() => {
  const { monday, sunday } = selectedWeek.value;
  return `${monday.getMonth() + 1}/${monday.getDate()} – ${sunday.getMonth() + 1}/${sunday.getDate()}`;
});

const allBranchNames = computed(() => {
  const ids = props.teacherBranchIds;
  if (!ids || ids.length === 0) return [];
  return ids.map(id => getBranchName(Number(id))).filter(Boolean);
});

function readWeekSchedule({ key, start: startStr, end: endStr }) {
  const existing = pendingWeeks.get(key);
  if (existing) return existing.promise;

  const previous = weekStates.get(key) || initialWeekState;
  const pending = {};
  pendingWeeks.set(key, pending);
  weekStates.set(key, { ...previous, loading: true, error: '' });

  const isCurrent = () => pendingWeeks.get(key) === pending
    && (key === selectedWeek.value.key || key === currentWeek.value.key);
  pending.promise = (async () => {
    try {
      const token = await getToken();
      if (!isCurrent()) return;
      if (!token) throw new Error('Missing teacher schedule token');

      // The API scopes the teacher's projection across authorized campuses. A branch filter would hide valid classes (#941).
      const result = await fetchClassSessionsProjection({ token, start: startStr, end: endStr });
      if (!isCurrent()) return;
      const sessions = dedupeSessionsByStudentSlot(result.items || []);
      sessions.sort((a, b) => (
        a.date.localeCompare(b.date) || a.startTime.localeCompare(b.startTime) || (a.branchId || 0) - (b.branchId || 0)
      ));
      weekStates.set(key, { sessions, loading: false, error: '', checkedAt: Date.now() });
    } catch {
      if (isCurrent()) {
        weekStates.set(key, { ...previous, loading: false, error: '無法載入課表，請稍後重試', checkedAt: Date.now() });
      }
    } finally {
      if (pendingWeeks.get(key) === pending) pendingWeeks.delete(key);
    }
  })();
  return pending.promise;
}

function loadWeekSchedule() {
  return readWeekSchedule(selectedWeek.value);
}

function loadWorkbenchWeeks() {
  return Promise.all([loadWeekSchedule(), readWeekSchedule(currentWeek.value)]);
}

function retryWeekSchedule() {
  weekTitle.value?.focus();
  return loadWeekSchedule();
}

watch(
  [() => selectedWeek.value.key, () => currentWeek.value.key],
  ([selected, current], [previousSelected, previousCurrent]) => {
    for (const key of weekStates.keys()) {
      if (key === selected || key === current) continue;
      weekStates.delete(key);
      pendingWeeks.delete(key);
    }
    if (selected !== previousSelected) loadWeekSchedule();
    if (current !== previousCurrent && current !== selected) readWeekSchedule(currentWeek.value);
  },
);

function eventsOnDate(sessions, dateStr) {
  return (sessions || [])
    .filter(s => s.date === dateStr && String(s.status || '').toLowerCase() !== 'cancelled')
    .map(s => {
      const status = String(s.status || '').toLowerCase();
      const isLeave = status === 'leave' || status === 'leave_adjusted' || status === 'excused';
      // 請假待審核：與出缺勤管理／課表與評量同一認定，不列入今日待填（in-app bug 194）
      const isLeaveRequested = status === 'leave_requested';
      return {
        key: `${s.studentClassId}-${s.date}-${s.startTime}-${campusIdFrom(s.branchId) || 'none'}`,
        id: s.id,
        classSessionId: s.id,
        studentId: s.studentId,
        studentClassId: s.studentClassId,
        studentName: s.studentName || '—',
        subject: s.subjectName || s.subject || (s.teacherName ? `${s.teacherName}` : '—'),
        classId: s.studentClassId,
        date: s.date || dateStr,
        sessionDate: s.date || dateStr,
        startTime: s.startTime || '—',
        endTime: s.endTime || '',
        branchId: campusIdFrom(s.branchId),
        status: s.status,
        formStatus: isLeave
          ? 'leave'
          : (isLeaveRequested
            ? 'leave_requested'
            : resolveLearningSessionState({
              sessionStatus: status,
              learningRecordStatus: s.learningRecordStatus,
              learningRecordBodyFilled: !!s.learningRecordBodyFilled,
              sessionStarted: true,
            }).formStatus),
        recordId: s.learningRecordId || null,
        isProjected: !!s.isProjected,
      };
    });
}

const weekDays = computed(() => {
  const days = [];
  const { monday } = selectedWeek.value;
  for (let i = 0; i < 7; i++) {
    const d = new Date(monday);
    d.setDate(monday.getDate() + i);
    const dateStr = formatDate(d);
    days.push({
      date: dateStr,
      label: `週${dayNames[d.getDay()]}`,
      shortDate: `${d.getMonth() + 1}/${d.getDate()}`,
      isToday: dateStr === todayStr.value,
      events: eventsOnDate(selectedWeekState.value.sessions, dateStr),
    });
  }
  return days;
});

const todayPendingEvents = computed(() => eventsOnDate(currentWeekState.value.sessions, todayStr.value)
  .filter(ev => ev.formStatus === 'missing' || ev.formStatus === 'changes_requested')
  .sort((a, b) => (a.startTime || '').localeCompare(b.startTime || '')));

const leaveCard = ref(null);
const teacherTasks = computed(() => buildTeacherTasks({
  pendingLeaveCount: leaveCard.value?.count,
  pendingAttendance: pendingAttendance.value,
  projectedAttendanceCount: projectedAttendanceCount.value,
  pendingLearning: todayPendingEvents.value,
  overdueLearning: overdueRecords.value,
  awaitingReplies: [{ count: Math.max(Number(props.unreadFeedbackCount || 0), Number(awaitingReplyCount.value || 0)) }],
  pendingExams: pendingExams.value,
}));
const teacherTaskCount = computed(() => countTeacherTasks(teacherTasks.value));

// Attendance and the current week's projection are critical task sources: if either fails,
// fail closed to avoid a false all-clear state. Overdue reminders and reply
// counts are supplemental; when another known task exists, surface their
// failure without hiding actionable attendance or assessment work.
const teacherTasksCriticalError = computed(() => (
  attendanceLoadError.value
  || currentWeekState.value.error
));
const teacherTasksHasNonFeedbackWork = computed(() => teacherTasks.value.some((task) => task.type !== 'feedback'));
const teacherTasksError = computed(() => (
  teacherTasksCriticalError.value
  || (leaveCard.value?.pendingError && teacherTasks.value.length === 0)
  || (overdueLoadError.value && teacherTasks.value.length === 0)
  || (awaitingReplyLoadError.value && !teacherTasksHasNonFeedbackWork.value)
));
const teacherTasksPhase = computed(() => teacherWorkQueuePhase({
  criticalLoading: loadingAttendance.value || (currentWeekState.value.loading && currentWeekState.value.sessions === null),
  supplementalLoading: loadingOverdue.value || awaitingReplyLoading.value || leaveCard.value?.loadingPending,
  hasError: !!teacherTasksError.value,
  taskCount: teacherTasks.value.length,
}));
const teacherTasksLoading = computed(() => teacherTasksPhase.value === 'loading');
const teacherTasksProgressive = computed(() => teacherTasksPhase.value === 'partial');
const teacherTasksPartialError = computed(() => {
  if (teacherTasksCriticalError.value || teacherTasks.value.length === 0) return '';

  const messages = [];
  if (leaveCard.value?.pendingError) messages.push('請在請假卡片重新載入待辦');
  if (overdueLoadError.value) messages.push(overdueLoadError.value);
  if (awaitingReplyLoadError.value && teacherTasksHasNonFeedbackWork.value) {
    messages.push(awaitingReplyLoadError.value);
  }
  if (pendingExamsLoadError.value) messages.push(pendingExamsLoadError.value);
  return messages.length > 0 ? `${messages.join('。')}。` : '';
});

function teacherTaskTypeLabel(type) {
  return ({ attendance: '出缺勤', learning: '學習評量', feedback: '家長回饋', leave: '請假', exam: '段考成績' }[type] || '待辦');
}

const workQueueTitle = ref(null);

function focusTeacherWorkQueue(event) {
  event.preventDefault();
  const target = workQueueTitle.value;
  target?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  target?.focus({ preventScroll: true });
}

const onlyLeaveFailed = computed(() => !!leaveCard.value?.pendingError
  && !teacherTasksCriticalError.value && !overdueLoadError.value
  && !awaitingReplyLoadError.value && !pendingExamsLoadError.value);

function retryTeacherWorkQueue() {
  workQueueTitle.value?.focus();
  if (onlyLeaveFailed.value) return leaveCard.value.refresh();
  return refreshAll();
}

function openTeacherTask(task) {
  if (!task) return;
  if (task.type === 'attendance') {
    goAttendance();
    return;
  }
  if (task.type === 'leave') {
    leaveCard.value?.focusCases();
    return;
  }
  if (task.type === 'feedback') {
    goParentMessages();
    return;
  }
  if (task.type === 'exam') {
    const row = task.source || {};
    emit('navigate-exam', {
      examRoundId: row.exam_round_id ?? row.id ?? task.target?.examRoundId ?? null,
      campusId: row.campus_id ?? row.campusId ?? null,
    });
    return;
  }
  if (task.type === 'learning') {
    const row = task.source || {};
    goFillRecord({
      branchId: row.teaching_campus_id ?? row.teachingCampusId ?? row.branch_id ?? row.branchId,
      recordId: row.learning_record_id ?? row.record_id ?? row.recordId ?? null,
      classSessionId: row.class_session_id ?? row.session_id ?? row.id,
      sessionDate: row.session_date ?? row.date,
    });
  }
}

function scrollToWeekSchedule() {
  document.querySelector('[data-guide="teacher-home-week"]')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// ── Branch colors and short names ──
const BRANCH_COLORS = [
  'rgba(230, 81, 0, 0.85)',
  'rgba(21, 101, 192, 0.85)',
  'rgba(46, 125, 50, 0.85)',
  'rgba(142, 36, 170, 0.85)',
  'rgba(0, 121, 107, 0.85)',
  'rgba(198, 40, 40, 0.85)',
  'rgba(245, 127, 23, 0.85)',
  'rgba(55, 71, 79, 0.85)',
];

function branchColor(branchId) {
  const idx = branches.value.findIndex(b => b.id === Number(branchId));
  return BRANCH_COLORS[idx >= 0 ? idx % BRANCH_COLORS.length : 0];
}

function branchShortName(branchId) {
  if (campusIdFrom(branchId) == null) return '';
  const name = getBranchName(branchId);
  return name.replace(/分校$/, '').replace(/校區$/, '');
}

function formStatusLabel(status) {
  // pending = submitted, awaiting director — keep visible so teachers are not told「沒資料」(issue 3760).
  const map = { pending: '已送出待審', approved: '已核准', rejected: '退回', changes_requested: '需修改', missing: '', substituted: '代課', leave: '請假', leave_requested: '請假(待審)' };
  return map[status] || status;
}

// ── Navigation ──
function goAttendance() {
  emit('navigate', 'attendance');
}

function goParentMessages() {
  emit('navigate-learning', { listOnly: true, focus: 'awaiting_reply' });
}

function goFillRecord(ev) {
  if (ev.branchId && Number(ev.branchId) !== Number(props.branchId)) {
    localStorage.setItem('app_branch', String(ev.branchId));
  }
  emit('navigate-learning', {
    branchId: ev.branchId || null,
    recordId: ev.recordId || null,
    classSessionId: ev.classSessionId || null,
    sessionDate: ev.sessionDate || null,
  });
}

function openCourseDetails(ev) {
  if (!ev?.id) return;
  goFillRecord(ev);
}

// ── Lifecycle ──
async function refreshAll() {
  if (refreshing.value) return;
  refreshing.value = true;
  todayStr.value = localTodayYmd();
  try {
    await Promise.all([
      leaveCard.value?.refresh?.(),
      fetchPendingAttendance(),
      fetchAwaitingReplyCount(),
      fetchOverdueLearning(),
      fetchPendingExams(),
      fetchWeekHours(),
      loadWorkbenchWeeks(),
      fetchClockinStatus(),
    ]);
  } finally {
    refreshing.value = false;
  }
}

let pollTimer = null;
const POLL_INTERVAL = 60000;

function startPolling() {
  stopPolling();
  pollTimer = setInterval(() => {
    if (document.visibilityState === 'visible') {
      const date = localTodayYmd();
      if (date !== todayStr.value) {
        todayStr.value = date;
        quietly(loadWorkbenchWeeks);
      }
      quietly(fetchPendingAttendance, fetchOverdueLearning, fetchAwaitingReplyCount, fetchPendingExams, fetchClockinStatus);
    }
  }, POLL_INTERVAL);
}

function stopPolling() {
  if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
}

function onVisibilityChange() {
  if (document.visibilityState === 'visible') {
    todayStr.value = localTodayYmd();
    refreshTeacherStreakUi();
    fetchPendingAttendance();
    fetchAwaitingReplyCount();
    fetchOverdueLearning();
    fetchPendingExams();
    fetchClockinStatus();
    const now = Date.now();
    // Today’s tasks use the current week even when the teacher is browsing another week.
    const current = currentWeekState.value;
    if (current.error || now - current.checkedAt >= WEEK_STALE_MS) {
      readWeekSchedule(currentWeek.value);
    }
    if (selectedWeek.value.key !== currentWeek.value.key && now - selectedWeekState.value.checkedAt >= WEEK_STALE_MS) {
      loadWeekSchedule();
    }
  }
}

watch(
  () => props.feedbackQueueEpoch,
  (epoch, prev) => {
    if (epoch !== prev) {
      fetchAwaitingReplyCount();
    }
  },
);

// ── Report discrepancy helpers ──
watch([() => selectedWeek.value.key, () => props.branchId], () => {
  reportScope++;
  reportRequest++;
  reportFetching.value = false;
  reportModalOpen.value = false;
  reportModalSession.value = null;
  failedReportId.value = null;
  activeReportMap.value = {};
}, { flush: 'sync' });

async function refreshActiveReport(sessionId) {
  const scope = reportScope;
  try {
    const result = await fetchActiveForSession(sessionId);
    if (scope !== reportScope) return false;
    activeReportMap.value = { ...activeReportMap.value, [sessionId]: result?.discrepancy ?? null };
    return true;
  } catch {
    return false;
  }
}

function reportButtonLabel(sessionId) {
  if (failedReportId.value === sessionId) return '重試查詢回報';
  return activeReportMap.value[sessionId] ? '查看課表回報' : '回報課表有誤';
}

async function openReport(ev, event) {
  const request = ++reportRequest;
  reportTrigger.value = event?.currentTarget;
  const sessionId = ev.id;
  reportModalSession.value = {
    sessionId,
    date: ev.date,
    time: `${ev.startTime}~${ev.endTime}`,
    subject: ev.subject,
    student: ev.studentName,
    branchId: ev.branchId,
  };

  failedReportId.value = null;
  reportFetching.value = true;
  const loaded = await refreshActiveReport(sessionId);
  if (request !== reportRequest) return;
  reportFetching.value = false;
  if (!loaded) {
    failedReportId.value = sessionId;
    return;
  }
  reportModalExisting.value = activeReportMap.value[sessionId] ?? null;
  reportModalOpen.value = true;
}

function handleReportSubmitted() {
  const sessionId = reportModalSession.value?.sessionId;
  reportModalOpen.value = false;
  if (sessionId) refreshActiveReport(sessionId);
}

function handleReportWithdrawn() {
  const sessionId = reportModalSession.value?.sessionId;
  reportModalOpen.value = false;
  if (sessionId) refreshActiveReport(sessionId);
}

function onTeacherStreakRefreshEvent() {
  refreshTeacherStreakUi();
}

onMounted(() => {
  refreshTeacherStreakUi();
  trackAdoptionEvent('dashboard_opened', props.branchId, { role: 'teacher', page: 'teacher-home' });
  Promise.all([
    fetchPendingAttendance(),
    fetchOverdueLearning(),
    fetchPendingExams(),
    fetchWeekHours(),
    loadWorkbenchWeeks(),
    fetchAwaitingReplyCount(),
    fetchClockinStatus(),
  ]);
  startPolling();
  document.addEventListener('visibilitychange', onVisibilityChange);
  window.addEventListener(TEACHER_STREAK_REFRESH_EVENT, onTeacherStreakRefreshEvent);
});

watch([() => props.userId, () => props.branchId], () => {
  pendingAttendance.value = [];
  projectedAttendanceCount.value = 0;
  fetchPendingAttendance();
  fetchOverdueLearning();
  fetchPendingExams();
});
watch(() => props.teacherBranchIds, () => {
  // The login payload can name only the current campus while /me later
  // hydrates the full teacher campus list. The week keys update separately.
  fetchOverdueLearning();
}, { deep: true });
onBeforeUnmount(() => {
  attendanceLoadSequence++;
  clockinLoadSequence++;
  overdueLoadSequence++;
  pendingWeeks.clear();
  stopPolling();
  document.removeEventListener('visibilitychange', onVisibilityChange);
  window.removeEventListener(TEACHER_STREAK_REFRESH_EVENT, onTeacherStreakRefreshEvent);
});
</script>

<style scoped>
.th-work-queue {
  margin-top: 14px;
  padding: 20px;
  border: 1px solid var(--ds-hairline);
  background: var(--ds-canvas);
}

.th-work-queue__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  padding-bottom: 14px;
  border-bottom: 1px solid var(--ds-hairline);
}

.th-work-queue__description { margin: 5px 0 0; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); }
.th-work-queue__count { flex: 0 0 auto; color: var(--ds-ink); font-size: var(--tpl-text-list); font-variant-numeric: tabular-nums; font-weight: 700; white-space: nowrap; }
.th-priority-disclosure { margin: 12px 0 4px; border-top: 1px solid var(--ds-hairline); border-bottom: 1px solid var(--ds-hairline); }
.th-priority-rules-panel { margin: 12px 0 4px; padding: 14px 16px; border: 1px solid var(--ds-hairline); border-radius: 12px; background: var(--ds-canvas-soft); }
.th-priority-rules-panel h4 { margin: 0 0 8px; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); font-weight: 700; }
.th-priority-rules { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 8px; }
.th-priority-rules__item { display: flex; flex-direction: column; gap: 2px; padding: 8px 10px; border-radius: 8px; background: var(--ds-canvas); }
.th-priority-rules__item strong { color: var(--ds-ink); font-size: var(--tpl-text-body); }
.th-priority-rules__item span { color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); }
.th-work-queue__list { display: grid; gap: 8px; padding-top: 12px; }
.th-next-action {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 14px;
  min-width: 0;
  padding: 16px;
  border: 1px solid var(--ds-primary-soft);
  border-radius: 12px;
  background: var(--ds-primary-wash);
}
.th-next-action__marker {
  display: grid;
  width: 36px;
  height: 36px;
  place-items: center;
  border-radius: 50%;
  background: var(--ds-primary);
  color: var(--ds-canvas);
}
.th-next-action__marker .material-symbols-outlined { font-size: 20px; }
.th-next-action__content { min-width: 0; }
.th-next-action__eyebrow { margin: 0 0 4px; color: var(--ds-primary-text); font-size: var(--tpl-text-caption); font-weight: 700; }
.th-next-action__title-row { display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px; }
.th-next-action__title-row h4 { margin: 0; color: var(--ds-ink); font-size: var(--tpl-text-list); }
.th-next-action__summary { margin: 5px 0 0; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); line-height: 1.45; overflow-wrap: anywhere; }
.th-next-action__content small { display: block; margin-top: 5px; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); font-variant-numeric: tabular-nums; }
.th-next-action__cta { flex: 0 0 auto; min-width: 104px; min-height: var(--ds-control-height-touch, 44px); }
.th-work-queue__remaining { display: grid; gap: 0; padding-top: 4px; }
.th-work-queue__remaining-label { margin: 4px 0 0; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); font-weight: 700; }
.th-work-task { display: flex; align-items: center; justify-content: space-between; gap: 16px; min-width: 0; padding: 14px 0; border-bottom: 1px solid var(--ds-hairline); }
.th-work-task:last-child { border-bottom: 0; }
.th-work-task__main { min-width: 0; }
.th-work-task__title-row { display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px; }
.th-work-task__title-row strong { color: var(--ds-ink); font-size: var(--tpl-text-body); }
.th-work-task__type { color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); font-weight: 700; }
.th-work-task__main p { margin: 5px 0 0; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); line-height: 1.45; overflow-wrap: anywhere; }
.th-work-task__main small { display: block; margin-top: 5px; color: var(--ds-ink-secondary); font-size: var(--tpl-text-caption); font-variant-numeric: tabular-nums; }
.th-work-task__cta { flex: 0 0 auto; min-width: 104px; min-height: var(--ds-control-height-touch, 44px); }
@media (max-width: 640px) {
  .th-work-queue { padding: 16px; }
  .th-work-queue__header { gap: 10px; }
  .th-work-queue__description { max-width: 260px; }
  .th-next-action { grid-template-columns: auto minmax(0, 1fr); align-items: start; gap: 10px 12px; }
  .th-next-action__cta { grid-column: 1 / -1; width: 100%; }
  .th-work-task { align-items: stretch; flex-direction: column; gap: 10px; }
  .th-work-task__cta { width: 100%; }
}

/* ──────── Page Layout ──────── */
.th-page { max-width: 720px; margin: 0 auto; padding-bottom: 80px; }

/* Brand moment: a contained illustration surface keeps ops data calm while
   giving the daily workflow the warmth and emotional feedback of a learning
   product. The image is decorative; the copy and link carry the meaning. */
.th-companion {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  min-height: 164px;
  margin-bottom: 12px;
  padding: 24px 22px 20px 24px;
  overflow: hidden;
  border: 1px solid color-mix(in srgb, var(--ds-primary) 24%, var(--ds-hairline));
  border-radius: 20px;
  background: linear-gradient(112deg, var(--ds-primary-wash) 0%, var(--ds-canvas) 58%, color-mix(in srgb, var(--ds-primary-soft) 18%, var(--ds-canvas)) 100%);
  box-shadow: 0 8px 22px color-mix(in srgb, var(--ds-cta) 12%, transparent);
}
.th-companion::after {
  position: absolute;
  right: 86px;
  bottom: -50px;
  width: 150px;
  height: 150px;
  content: '';
  border-radius: 50%;
  background: color-mix(in srgb, var(--ds-primary-soft) 24%, transparent);
}
.th-companion__copy { position: relative; z-index: 1; min-width: 0; }
.th-companion__eyebrow {
  margin: 0 0 5px;
  color: var(--ds-primary-text);
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.08em;
}
.th-companion h3 {
  margin: 0;
  color: var(--ds-ink);
  font-size: clamp(19px, 3vw, 24px);
  font-weight: 800;
  letter-spacing: -0.03em;
}
.th-companion__description {
  max-width: 34ch;
  margin: 7px 0 14px;
  color: var(--ds-ink-secondary);
  font-size: 13px;
  line-height: 1.55;
}
.th-companion__action {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--ds-cta);
  font-family: inherit;
  font-size: 13px;
  font-weight: 800;
  text-decoration: none;
  cursor: pointer;
  min-height: var(--ds-control-height-touch, 44px);
  padding: 8px 0;
}
.th-companion__action:hover { color: var(--ds-cta-hover); text-decoration: underline; }
.th-companion__action:disabled { cursor: wait; opacity: 0.65; }
.th-companion__action:focus-visible { outline: 3px solid var(--ds-focus-ring); outline-offset: 4px; border-radius: 6px; }
.th-companion__action .material-symbols-outlined { font-size: 18px; }
.th-companion__art {
  position: relative;
  z-index: 1;
  display: flex;
  align-items: flex-end;
  justify-content: center;
  align-self: stretch;
  flex: 0 0 164px;
  margin: -16px -8px -20px 0;
}
.th-companion__art img {
  display: block;
  width: 150px;
  height: 164px;
  object-fit: contain;
  object-position: center bottom;
  filter: drop-shadow(0 8px 5px rgba(94, 46, 14, 0.14));
}
.th-companion__spark { position: absolute; color: var(--ds-brand-orange); font-size: 18px; line-height: 1; }
.th-companion__spark--one { top: 24px; right: 24px; }
.th-companion__spark--two { top: 54px; left: 14px; color: var(--ds-primary-soft); font-size: 13px; }

[data-theme="dark"] .th-companion {
  border-color: color-mix(in srgb, var(--ds-primary) 40%, var(--ds-hairline));
  background: linear-gradient(112deg, color-mix(in srgb, var(--ds-primary-deep) 28%, var(--ds-canvas)) 0%, var(--ds-canvas) 62%, color-mix(in srgb, var(--ds-primary) 18%, var(--ds-canvas)) 100%);
}

@media (max-width: 480px) {
  .th-companion { min-height: 146px; padding: 22px 14px 18px 16px; gap: 6px; border-radius: 18px; }
  .th-companion__description { margin-bottom: 11px; max-width: 28ch; }
  .th-companion__art { flex-basis: 116px; margin-right: -12px; }
  .th-companion__art img { width: 116px; height: 136px; }
  .th-companion__spark--one { top: 28px; right: 8px; }
  .th-companion__spark--two { left: 0; }
}

.th-streak-chip {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  margin: 6px 0 0;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 13px;
  color: var(--text);
  background: color-mix(in srgb, var(--ds-primary) 12%, transparent);
  border: 1px solid color-mix(in srgb, var(--ds-primary) 25%, transparent);
}
.th-streak-icon {
  font-size: 16px;
  vertical-align: -3px;
  color: var(--ds-primary-text);
}
.th-streak-longest {
  opacity: 0.75;
  font-size: 12px;
}

.th-secondary-motivation {
  display: grid;
  gap: 8px;
  margin-top: 12px;
}
.th-secondary-motivation .th-streak-chip { margin: 0; }

/* ──────── Section Titles ──────── */
.th-section-title {
  display: flex; align-items: center; flex-wrap: wrap; gap: 6px;
  font-size: var(--tpl-text-list); line-height: 1.3; font-weight: 700; color: var(--text); margin: 0;
}
.th-section-icon { font-size: 20px; color: var(--ds-primary-text); }
/* ──────── B. Weekly Schedule ──────── */
.th-week { min-width: 0; padding: 20px; }
.th-week-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-bottom: 8px; }
.th-week-nav { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 4px; min-width: 0; }
.th-week-label { font-size: var(--tpl-text-body); font-weight: 600; color: var(--text); text-align: center; font-variant-numeric: tabular-nums; }
.th-week-badge {
  font-size: var(--tpl-text-caption); font-weight: 600; padding: 2px 8px; border-radius: 10px;
  background: var(--ds-warning-wash); color: var(--ds-warning-text);
}

/* Day accordion */
.th-days { display: flex; flex-direction: column; gap: 2px; }
.th-day { border-radius: 10px; }
.th-day-summary {
  position: sticky; top: 0; z-index: 2;
  display: flex; align-items: center; flex-wrap: wrap; gap: 8px; padding: 10px 12px;
  cursor: pointer; user-select: none; min-height: var(--ds-control-height-touch, 44px); font-size: var(--tpl-text-body); font-weight: 600;
  color: var(--text); list-style: none; border-radius: 10px;
  background: var(--card-bg);
  transition: background 0.15s;
}
.th-day-summary:hover { background: rgba(0,0,0,0.03); }
[data-theme="dark"] .th-day-summary:hover { background: rgba(255,255,255,0.04); }
.th-day-summary::-webkit-details-marker { display: none; }

.th-day-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--border); flex-shrink: 0; }
.th-day-dot-today { background: var(--accent); box-shadow: 0 0 0 3px rgba(245,124,0,0.25); }
.th-day-label { min-width: 36px; }
.th-day-short-date { color: var(--text-light); font-weight: 500; }
.th-today-tag {
  font-size: var(--tpl-text-caption); font-weight: 700; padding: 1px 7px; border-radius: 6px;
  background: var(--ds-warning-wash); color: var(--ds-warning-text);
}
.th-day-count { margin-left: auto; font-size: var(--tpl-text-caption); color: var(--text-light); font-weight: 500; }

.th-day-today { background: rgba(245,124,0,0.04); }
[data-theme="dark"] .th-day-today { background: rgba(245,124,0,0.06); }

.th-day-empty { padding: 8px 20px; font-size: var(--tpl-text-caption); color: var(--text-light); }

/* Event row */
.th-day-events { padding: 0 4px 8px; }
.th-event {
  display: flex; align-items: center; gap: 12px;
  min-width: 0; padding: 10px; border-radius: 10px; margin-bottom: 4px;
  border: 1px solid transparent; transition: var(--transition);
}
.th-report-retry { flex-wrap: wrap; }
.th-event:hover { background: rgba(0,0,0,0.02); border-color: var(--border); }
[data-theme="dark"] .th-event:hover { background: rgba(255,255,255,0.03); }

.th-event-time {
  display: grid; flex-shrink: 0;
  font-size: var(--tpl-text-caption); font-weight: 600; color: var(--text-light);
  min-width: var(--ds-control-height-touch, 44px); text-align: center; line-height: 1.4;
  font-variant-numeric: tabular-nums;
}
.th-event-time-separator, .th-event-action-label { display: none; }
.th-event-info { flex: 1; min-width: 0; }
.th-event-details {
  display: flex; align-items: center; gap: 8px; flex: 1; min-width: 0;
  min-height: var(--ds-control-height-touch, 44px); padding: 4px 0;
  border: 0; color: inherit; background: transparent; font: inherit;
  text-align: start; cursor: pointer;
}
.th-event-details:hover .th-event-student { text-decoration: underline; }
.th-event-details:focus-visible { outline: 3px solid var(--ds-focus-ring); outline-offset: 3px; border-radius: 6px; }
.th-event-details-icon { flex: 0 0 auto; color: var(--text-light); width: 18px; height: 18px; }
.th-event-student { display: block; font-size: var(--tpl-text-body); line-height: 1.5; font-weight: 700; color: var(--text); overflow-wrap: anywhere; }
.th-event-meta { display: flex; align-items: center; gap: 6px; margin-top: 2px; flex-wrap: wrap; }
.th-event-subject { font-size: var(--tpl-text-caption); color: var(--text-light); overflow-wrap: anywhere; }

.th-branch-chip, .th-form-chip {
  font-size: var(--tpl-text-caption); line-height: 1.4; font-weight: 600;
  padding: 1px 7px; border-radius: 6px; min-width: 0; overflow-wrap: anywhere;
}
.th-branch-chip {
  background: var(--ds-canvas-soft); color: var(--text);
}
.th-branch-chip::before {
  content: '';
  display: inline-block;
  inline-size: 6px;
  block-size: 6px;
  margin-inline-end: 4px;
  border-radius: 50%;
  vertical-align: 0.1em;
  background: var(--campus-color);
}
.th-form-pending, .th-form-leave, .th-form-leave_requested { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.th-form-approved { background: var(--ds-success-wash); color: var(--ds-success-text); }
.th-form-changes_requested, .th-form-rejected { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.th-form-substituted { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); }

.th-event-done { background: var(--ds-canvas-soft); }
.th-event-leave {
  border-color: color-mix(in srgb, var(--ds-warning) 50%, var(--ds-hairline));
  background: linear-gradient(90deg, rgba(249,115,22,0.10), transparent 55%);
}

.th-event-actions { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 4px; }
.th-fill-btn, .th-report-btn { min-width: var(--ds-control-height-touch, 44px); padding-inline: 10px; }
.th-report-btn--active { color: var(--ds-danger-text); }
.th-report-btn--active:hover { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.th-check-icon { color: var(--ds-success-text); width: 22px; height: 22px; flex-shrink: 0; }
.th-event-feedback { flex-basis: 100%; color: var(--ds-danger-text); }

/* ──────── Responsive ──────── */
@media (max-width: 480px) {
  .th-page { padding-bottom: 100px; }
  .th-week { padding: 14px; }
  .th-week-nav { width: 100%; }
  .th-event { display: grid; grid-template-columns: minmax(0, 1fr); gap: 6px; border-color: var(--ds-hairline); }
  .th-event-time { display: flex; flex-wrap: wrap; gap: 4px; }
  .th-event-time-separator, .th-event-action-label { display: inline; }
}

/* ──────── Clock-in Card ──────── */
.th-clockin-card {
  display: flex; flex-direction: column; gap: 10px;
  padding: 14px 16px; cursor: pointer; min-height: 72px;
  border: 1px solid var(--border); border-radius: 12px;
  width: 100%; text-align: left; font: inherit; color: var(--text); background: var(--card-bg);
  transition: background 0.15s, transform 0.1s;
  margin-bottom: 12px;
}
.th-clockin-card:hover  { background: var(--ds-canvas-soft); }
@media (prefers-reduced-motion: no-preference) {
  .th-clockin-card:active { transform: scale(0.99); }
}
.th-clockin-card:focus-visible { outline: 3px solid var(--ds-focus-ring); outline-offset: 2px; }

/* Status: full-border tint (status text stays in the card header) */
.th-ckin-working { border-color: color-mix(in srgb, var(--ds-primary) 50%, var(--ds-hairline)); }
.th-ckin-done    { border-color: color-mix(in srgb, var(--ds-success) 50%, var(--ds-hairline)); }
.th-ckin-late    { border-color: color-mix(in srgb, var(--ds-danger) 50%, var(--ds-hairline)); }

/* Header row */
.th-clockin-header {
  display: flex; align-items: center; gap: 10px;
}
.th-clockin-icon-wrap {
  width: 40px; height: 40px; border-radius: 10px; flex-shrink: 0;
  display: flex; align-items: center; justify-content: center;
  background: var(--ds-canvas-soft); color: var(--ds-ink-mute);
}
.th-ckin-working .th-clockin-icon-wrap { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.th-ckin-done .th-clockin-icon-wrap { background: var(--ds-success-wash); color: var(--ds-success-text); }
.th-ckin-late .th-clockin-icon-wrap { background: var(--ds-danger-wash); color: var(--ds-danger-text); }

.th-clockin-title-group {
  flex: 1; min-width: 0;
  display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
}
.th-clockin-title  { font-weight: 700; font-size: var(--tpl-text-body); line-height: 1.4; }
.th-clockin-arrow  { color: var(--text-light); width: 20px; height: 20px; flex-shrink: 0; margin-inline-start: auto; }

.th-clockin-badge {
  padding: 2px 8px; border-radius: 20px; font-size: var(--tpl-text-caption); line-height: 1.4; font-weight: 600;
}
.th-badge-ok   { background: var(--ds-success-wash); color: var(--ds-success-text); }
.th-badge-warn { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.th-badge-late { background: var(--ds-danger-wash); color: var(--ds-danger-text); }

/* Two chips row */
.th-clockin-chips {
  display: flex; gap: 8px;
}
.th-clockin-chip {
  flex: 1; min-width: 0;
  display: flex; flex-direction: column; gap: 3px;
  padding: 10px 12px; border-radius: 10px; min-height: 44px;
  border: 1px solid var(--ds-hairline); background: var(--ds-canvas);
}
.th-chip-label { font-size: var(--tpl-text-caption); color: var(--text-light); font-weight: 500; }
.th-chip-val   { font-size: var(--tpl-text-list); line-height: 1.3; font-weight: 700; color: var(--text); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.th-chip-empty { color: var(--text-light); font-weight: 400; }
.th-chip-warn  { color: var(--ds-warning-text); font-size: var(--tpl-text-body); font-weight: 600; }

/* Hint row */
.th-clockin-hint {
  font-size: var(--tpl-text-caption); line-height: 1.4; color: var(--text-light);
  display: flex; align-items: center; gap: 4px;
}
</style>
