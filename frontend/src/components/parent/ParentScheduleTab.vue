<script setup>
import { computed } from 'vue';
import { CalendarCheck2, ChevronDown } from 'lucide-vue-next';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { onMounted } from 'vue';
import { Button } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { Textarea } from '@/components/ui/textarea';
import { Alert } from '@/components/ui/alert';
import { StatusBadge, toneText } from '@/components/ui/page';
import { isMonthlyPaymentType, remainingTone } from '../../lib/courseMoneyState';
import { isMakeupTime } from '../../lib/makeupTime';
import { courseTypeLabel, lessonStatusLabel } from '../../lib/parentLabels';
import { isLateLeave, isSessionStartedOrPast } from '../../lib/parentLeavePolicy';
import ParentPendingMakeups from './ParentPendingMakeups.vue';

const props = defineProps({
  remainingBySubject: { type: Object, default: () => ({}) },
  upcomingSessions: { type: Array, default: () => [] },
  pendingMakeups: { type: Array, default: undefined },
  refreshingMakeups: { type: Boolean, default: false },
  classes: { type: Array, default: () => [] },
  lessonViews: { type: Object, default: () => ({}) },
  currentMonthLabel: { type: String, default: '本月' },
  canRequestLeave: { type: Function, required: true },
  leaveSessionId: { type: [Number, String, null], default: null },
  leaveReason: { type: String, default: '' },
  leaveSubmitting: { type: Boolean, default: false },
  leaveError: { type: String, default: '' },
  leaveSuccess: { type: String, default: '' },
  token: { type: String, default: '' },
});

const emit = defineEmits([
  'panel-ready',
  'open-leave',
  'close-leave',
  'submit-leave',
  'update:leaveReason',
  'expand-lessons',
  'open-attendance',
  'makeup-picked',
  'refresh-makeups',
]);

onMounted(() => emit('panel-ready'));

const formatDay = (dateStr) => {
  if (!dateStr) return '';
  const parts = String(dateStr).split('-');
  return parts.length >= 3 ? `${parseInt(parts[1], 10)}/${parseInt(parts[2], 10)}` : String(dateStr);
};

const formatWeekday = (dateStr) => {
  if (!dateStr) return '';
  const d = new Date(`${dateStr}T00:00:00`);
  if (Number.isNaN(d.getTime())) return '';
  const names = ['日', '一', '二', '三', '四', '五', '六'];
  return `週${names[d.getDay()]}`;
};

const formatHM = (t) => String(t || '').substring(0, 5);

// During a staggered rollout only an absent field means the older dashboard.
const offers = computed(() => {
  if (!props.token) return [];
  const rows = props.pendingMakeups !== undefined ? props.pendingMakeups : props.upcomingSessions
    .filter(s => s.LeaveWorkflowStatus === 'parent_choosing' && s.LeaveWorkflowId)
    .map(s => ({
      id: Number(s.LeaveWorkflowId), subject: s.Subject, campus_name: s.campus_name,
      session_date: s.SessionDate, start_time: formatHM(s.StartTime), end_time: formatHM(s.EndTime),
    }));
  if (!Array.isArray(rows) || !rows.every(row => Number.isSafeInteger(row?.id) && row.id > 0
    && isMakeupTime({ date: row.session_date, start_time: row.start_time, end_time: row.end_time }))) return null;
  return new Set(rows.map(row => row.id)).size === rows.length ? rows : null;
});

const offeredIds = computed(() => new Set((offers.value || []).map(row => row.id)));

function scheduleLabel(session) {
  if (session.Status === 'leave_requested') {
    if (session.LeaveWorkflowStatus === 'confirmed') return '補課已預約';
    if (offeredIds.value.has(session.LeaveWorkflowId)) return '待選補課';
  }
  return lessonStatusLabel(session.Status);
}

const formatMoney = (v) => {
  const n = Number(v || 0);
  return Number.isFinite(n) ? n.toLocaleString('en-US') : '0';
};

const remainingEntries = () => Object.entries(props.remainingBySubject || {});

const remainingCountClass = (count) => {
  const tone = remainingTone(count);
  if (tone === 'empty') return toneText.danger;
  if (tone === 'low') return toneText.warning;
  return toneText.neutral;
};

const progressPercent = (c) => {
  const total = c.sessions_purchased || 1;
  const used = c.used_sessions || 0;
  return Math.min(100, Math.round((used / total) * 100));
};

const monthlyProgressPercent = (c) => {
  const target = c?.monthly_target || 0;
  const attended = c?.attended_this_month || 0;
  if (target <= 0) return 0;
  return Math.min(100, Math.round((attended / target) * 100));
};

const courseMonthLabel = (c) => c?.display_month_label || props.currentMonthLabel || '本月';

const courseSubtitle = (c) => [
  c.campus_name || null,
  isMonthlyPaymentType(c) ? courseTypeLabel('monthly') : null,
  c.is_package ? courseTypeLabel('package') : null,
  c.is_stopped ? (c.lifecycle_status_label || '課程已結束') : null,
].filter(Boolean).join('・');

const courseStatusBadge = (c) => {
  if (c.is_tutoring || c.payment_status === 'free') {
    return { tone: 'neutral', label: c.payment_status_label || '免費（不適用）' };
  }
  if (c.payment_status === 'waived') {
    return { tone: 'neutral', label: c.payment_status_label || '已確認不收' };
  }
  if (c.paid) {
    return { tone: 'success', label: c.payment_status_label || '已繳費' };
  }
  if (['partial', 'review_required'].includes(c.payment_status)) {
    return { tone: 'warning', label: c.payment_status_label || '待繳費' };
  }
  return { tone: 'warning', label: '待繳費' };
};

const sessionStatusTone = (status) => {
  const s = String(status || '').toLowerCase();
  if (s === 'attended' || s === 'completed') return 'success';
  if (s === 'leave_requested' || s === 'rescheduled') return 'warning';
  return 'neutral';
};
</script>

<template>
  <div id="parent-panel-schedule" class="tw:flex tw:flex-col tw:gap-4" role="tabpanel" aria-labelledby="parent-tab-schedule">
    <Alert v-if="leaveSuccess" tone="success" :title="leaveSuccess" />
    <ParentPendingMakeups v-if="token" :offers="offers" :token="token" :refreshing="refreshingMakeups"
      @picked="emit('makeup-picked', $event)" @refresh="emit('refresh-makeups')" />

    <!-- 剩餘堂數總覽：乾淨數字網格，無彩色框線 -->
    <Card v-if="remainingEntries().length" class="tw:gap-3 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-0">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">剩餘堂數</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <div class="tw:grid tw:grid-cols-[repeat(auto-fit,minmax(132px,1fr))] tw:gap-3">
          <div
            v-for="[subject, count] in remainingEntries()"
            :key="subject"
            class="tw:flex tw:flex-col tw:gap-0.5 tw:rounded-2xl tw:bg-muted/70 tw:px-4 tw:py-3"
          >
            <span class="tw:text-tpl-caption tw:text-tpl-secondary tw:break-words tw:leading-snug">{{ String(subject).replace('（共用）', '（多科）') }}</span>
            <span class="tw:text-tpl-unit tw:font-bold tw:tabular-nums" :class="remainingCountClass(count)">
              {{ count }}<span class="tw:ml-0.5 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">堂</span>
            </span>
          </div>
        </div>
      </CardContent>
    </Card>

    <!-- 近期課程 + 一鍵請假 -->
    <Card v-if="upcomingSessions.length > 0" class="tw:gap-0 tw:py-5 tw:shadow-none">
      <CardHeader class="tw:px-5 tw:pb-3">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">近期課程</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border tw:p-0">
          <li v-for="s in upcomingSessions" :key="s.id" class="tw:flex tw:flex-col tw:gap-3 tw:py-4 tw:first:pt-1 tw:last:pb-1">
            <div class="tw:flex tw:items-center tw:justify-between tw:gap-3">
              <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-3.5">
                <div class="tw:flex tw:min-w-14 tw:shrink-0 tw:flex-col tw:items-center tw:rounded-2xl tw:bg-muted tw:px-2 tw:py-2 tw:text-center">
                  <span class="tw:text-tpl-body tw:font-bold tw:leading-tight tw:tabular-nums tw:text-foreground">{{ formatDay(s.SessionDate) }}</span>
                  <span class="tw:text-tpl-caption tw:leading-tight tw:text-tpl-secondary">{{ formatWeekday(s.SessionDate) }}</span>
                </div>
                <div class="tw:min-w-0">
                  <p class="tw:m-0 tw:break-words tw:leading-snug tw:text-tpl-body tw:font-semibold tw:text-foreground">{{ s.Subject || '課程' }}</p>
                  <p class="tw:m-0 tw:mt-0.5 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
                    {{ formatHM(s.StartTime) }}–{{ formatHM(s.EndTime) }}<template v-if="s.campus_name">・{{ s.campus_name }}</template>
                  </p>
                  <p v-if="s.LeaveWorkflowStatus === 'rejected'" class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">
                    上次請假已退回{{ s.LeaveWorkflowReason ? `：${s.LeaveWorkflowReason}` : '' }}
                  </p>
                  <p v-else-if="s.LeaveWorkflowStatus === 'teacher_pending'" class="tw:m-0 tw:mt-1 tw:text-tpl-body tw:text-tpl-secondary">
                    請假已送出，待老師確認並提供補課時段
                  </p>
                  <p
                    v-if="!canRequestLeave(s) && isSessionStartedOrPast(s) && ['scheduled', 'rescheduled'].includes(String(s?.Status || '').toLowerCase())"
                    class="tw:m-0 tw:mt-1 tw:text-tpl-caption tw:text-tpl-secondary"
                  >
                    已超過開課時間，請聯絡分校
                  </p>
                </div>
              </div>

              <div class="tw:flex tw:shrink-0 tw:flex-col tw:items-end tw:gap-1.5">
                <Button
                  v-if="canRequestLeave(s)"
                  type="button"
                  :variant="isLateLeave(s) ? 'outline' : 'secondary'"
                  class="tw:min-h-11 tw:rounded-full tw:px-4 tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:shadow-none"
                  :class="isLateLeave(s) ? 'tw:border-[var(--ds-warning)] tw:bg-[var(--ds-warning-wash)] tw:text-[var(--ds-warning-text)]' : ''"
                  :disabled="leaveSubmitting"
                  @click="emit('open-leave', s)"
                >
                  {{ isLateLeave(s) ? '臨時請假' : '請假' }}
                </Button>
                <StatusBadge v-else :tone="sessionStatusTone(s.Status)">
                  {{ scheduleLabel(s) }}
                </StatusBadge>
              </div>
            </div>

            <!-- 內嵌請假表單 -->
            <div v-if="leaveSessionId === s.id" class="tw:flex tw:flex-col tw:gap-3 tw:rounded-2xl tw:bg-muted/80 tw:p-4">
              <Alert v-if="isLateLeave(s)" tone="warning" title="臨時請假提醒">
                <p class="tw:m-0 tw:text-tpl-caption">已超過一般請假期限（開課前 24 小時），補課／扣堂處理需由分校主任確認。</p>
              </Alert>
              <label :for="`pp-leave-reason-${s.id}`" class="tw:text-tpl-caption tw:font-semibold tw:text-foreground">
                {{ isLateLeave(s) ? '臨時請假原因' : '請假原因（選填）' }}
              </label>
              <Textarea
                :id="`pp-leave-reason-${s.id}`"
                :model-value="leaveReason"
                rows="2"
                maxlength="500"
                class="tw:bg-card tw:text-[length:var(--tpl-text-body)]"
                :placeholder="isLateLeave(s) ? '請說明請假原因，供主任審核' : '例如：身體不適、學校活動、臨時有事'"
                @update:model-value="(val) => emit('update:leaveReason', String(val ?? ''))"
              />
              <div class="tw:flex tw:items-center tw:gap-2">
                <Button
                  type="button"
                  class="tw:min-h-11 tw:flex-1 tw:rounded-full tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:shadow-none"
                  :disabled="leaveSubmitting"
                  @click="emit('submit-leave', s)"
                >
                  {{ leaveSubmitting ? '送出中…' : (isLateLeave(s) ? '送出臨時請假' : '送出請假') }}
                </Button>
                <Button
                  type="button"
                  variant="ghost"
                  class="tw:min-h-11 tw:rounded-full tw:px-4 tw:text-[length:var(--tpl-text-caption)] tw:font-semibold"
                  :disabled="leaveSubmitting"
                  @click="emit('close-leave')"
                >
                  取消
                </Button>
              </div>
              <p v-if="leaveError" class="tw:m-0 tw:text-tpl-caption tw:text-[var(--ds-danger-text)]" role="alert">{{ leaveError }}</p>
            </div>
          </li>
        </ul>
      </CardContent>
    </Card>

    <Card v-else class="tw:py-8 tw:shadow-none">
      <CardContent class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:text-center">
        <CalendarCheck2 class="tw:size-8 tw:text-tpl-secondary" aria-hidden="true" />
        <p class="tw:m-0 tw:text-tpl-body tw:font-medium tw:text-tpl-secondary">近期無安排課程</p>
      </CardContent>
    </Card>

    <!-- 進行中的課程 -->
    <Card v-if="classes.length > 0" class="tw:gap-0 tw:py-5 tw:shadow-none" data-guide="parent-classes-card">
      <CardHeader class="tw:px-5 tw:pb-3">
        <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">進行中的課程</CardTitle>
      </CardHeader>
      <CardContent class="tw:px-5">
        <div class="tw:flex tw:flex-col tw:divide-y tw:divide-border">
          <article v-for="c in classes" :key="c.id" class="tw:flex tw:flex-col tw:gap-3 tw:py-4 tw:first:pt-1 tw:last:pb-1">
            <div class="tw:flex tw:items-start tw:justify-between tw:gap-3">
              <div class="tw:min-w-0">
                <h4 class="tw:m-0 tw:text-tpl-body tw:font-bold tw:text-foreground">{{ c.subject || '課程' }}</h4>
                <p v-if="courseSubtitle(c)" class="tw:m-0 tw:mt-0.5 tw:text-tpl-caption tw:text-tpl-secondary">{{ courseSubtitle(c) }}</p>
              </div>
              <StatusBadge :tone="courseStatusBadge(c).tone">{{ courseStatusBadge(c).label }}</StatusBadge>
            </div>

            <!-- 堂數制 -->
            <template v-if="!isMonthlyPaymentType(c)">
              <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-3">
                <p class="tw:m-0 tw:text-tpl-page tw:font-bold tw:leading-none tw:tabular-nums" :class="remainingCountClass(c.remaining_sessions)">
                  {{ c.remaining_sessions ?? 0 }}<span class="tw:ml-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">堂剩餘</span>
                </p>
                <p class="tw:m-0 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
                  {{ c.is_package ? '方案已上' : '已上' }} {{ c.used_sessions ?? 0 }} / {{ c.is_package ? '方案共' : '購買' }} {{ c.sessions_purchased ?? 0 }}
                </p>
              </div>
              <Progress :model-value="progressPercent(c)" class="tw:h-1.5" />
              <p v-if="c.is_package" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">
                與其他科目合併計算（共 {{ c.package_total_sessions ?? 0 }} 堂），剩餘堂數一起使用。
              </p>

              <!-- in-app #418：這門課自己的上課日期 -->
              <details v-if="lessonViews[c.id]?.total" class="pp-lesson-dates tw:group tw:rounded-2xl tw:bg-muted/60 tw:px-4 tw:py-2.5">
                <summary class="tw:flex tw:min-h-11 tw:cursor-pointer tw:list-none tw:items-center tw:justify-between tw:gap-2 tw:text-tpl-caption tw:font-semibold tw:text-foreground">
                  <span>{{ lessonViews[c.id].summary }}</span>
                  <ChevronDown class="tw:size-4 tw:shrink-0 tw:text-tpl-secondary tw:transition-transform tw:group-open:rotate-180" aria-hidden="true" />
                </summary>
                <p class="tw:m-0 tw:pb-2 tw:text-tpl-caption tw:text-tpl-secondary">依點名與上課紀錄，與「已上」同一來源</p>
                <ol class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:divide-y tw:divide-border/70 tw:p-0">
                  <li v-for="row in lessonViews[c.id].rows" :key="row.key" class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-3 tw:gap-y-0.5 tw:py-2 tw:text-tpl-caption">
                    <span class="tw:font-semibold tw:tabular-nums tw:text-foreground">第 {{ row.number }} 堂</span>
                    <span class="tw:tabular-nums tw:text-foreground">{{ row.dateLabel }}</span>
                    <span v-if="row.time" class="tw:tabular-nums tw:text-tpl-secondary">{{ row.time }}</span>
                    <span v-if="row.note" class="tw:text-tpl-secondary">{{ row.note }}</span>
                  </li>
                </ol>
                <p v-if="lessonViews[c.id].overPurchasedNote" class="tw:m-0 tw:pt-2 tw:text-tpl-caption tw:text-[var(--ds-warning-text)]">
                  {{ lessonViews[c.id].overPurchasedNote }}
                </p>
                <div class="tw:mt-3 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                  <Button
                    v-if="lessonViews[c.id].hiddenCount > 0"
                    type="button"
                    variant="secondary"
                    class="tw:min-h-11 tw:rounded-full tw:px-4 tw:text-[length:var(--tpl-text-caption)] tw:shadow-none"
                    @click="emit('expand-lessons', c.id)"
                  >
                    顯示全部（共 {{ lessonViews[c.id].total }} 筆）
                  </Button>
                  <Button
                    type="button"
                    variant="ghost"
                    class="tw:min-h-11 tw:rounded-full tw:px-4 tw:text-[length:var(--tpl-text-caption)]"
                    @click="emit('open-attendance')"
                  >
                    完整出缺勤紀錄
                  </Button>
                </div>
              </details>
            </template>

            <!-- 月結制 -->
            <template v-else>
              <div class="tw:flex tw:items-baseline tw:justify-between tw:gap-3">
                <p class="tw:m-0 tw:text-tpl-page tw:font-bold tw:leading-none tw:tabular-nums tw:text-foreground">
                  {{ c.attended_this_month ?? 0 }}<span class="tw:ml-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary">{{ courseMonthLabel(c) }}已上</span>
                </p>
                <p v-if="(c.monthly_fee_estimate || 0) > 0" class="tw:m-0 tw:text-right">
                  <span class="tw:block tw:text-tpl-list tw:font-bold tw:tabular-nums tw:text-foreground">${{ formatMoney(c.monthly_fee_estimate) }}</span>
                  <span class="tw:block tw:text-tpl-caption tw:text-tpl-secondary">月費預估</span>
                </p>
              </div>
              <template v-if="(c.monthly_target || 0) > 0">
                <Progress :model-value="monthlyProgressPercent(c)" class="tw:h-1.5" />
                <p class="tw:m-0 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">
                  預定 {{ c.monthly_target }} 堂／月
                </p>
              </template>
            </template>
          </article>
        </div>
      </CardContent>
    </Card>
  </div>
</template>
