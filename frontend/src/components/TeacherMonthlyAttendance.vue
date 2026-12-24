<template>
  <section class="tma" :aria-labelledby="titleId">
    <div class="tma-toolbar">
      <h3 :id="titleId" class="tw:m-0 tw:min-w-0 tw:text-tpl-list tw:font-bold tw:wrap-anywhere">{{ !loading && current ? `${current.teacher_name} · ${month} ${title}` : title }}</h3>
      <input ref="monthInput" v-model="month" type="month" class="tw:min-h-11 tw:min-w-0 tw:max-w-full tw:text-tpl-body" aria-label="選擇月份" :disabled="closing" />
      <select v-if="!loading && teachers.length > 1" v-model="teacherId" class="tw:min-h-11 tw:min-w-0 tw:max-w-full tw:text-tpl-body" aria-label="選擇老師">
        <option v-for="t in teachers" :key="t.teacher_id" :value="t.teacher_id">
          {{ t.teacher_name }}{{ issueSummary(t.totals) }}
        </option>
      </select>
      <label class="tma-check"><input v-model="onlyAnomaly" type="checkbox" /> 只看異常</label>
      <Button type="button" variant="outline" :class="control.row" :disabled="loading || !current" @click="print">列印</Button>
    </div>
    <div v-if="canClose && campusId && !loading && !error" class="tma-close" role="status">
      <template v-if="monthClose">
        <StatusBadge tone="success" class="tw:whitespace-normal tw:wrap-anywhere">本月已確認（{{ monthClose.closed_by }} {{ monthClose.closed_at.slice(0, 16) }}）</StatusBadge>
        <span class="tma-close-hint">已確認的月份不能補卡。</span>
        <Button type="button" ref="actionButton" variant="outline" :class="control.row" :disabled="closing" @click="openAction('reopen')">重新開啟</Button>
      </template>
      <template v-else>
        <span class="tma-close-hint">核對完這個月的出勤後按確認，之後要修改需先重新開啟並寫原因。</span>
        <Button type="button" ref="actionButton" :class="control.row" :disabled="closing" @click="openAction('close')">確認本月出勤</Button>
      </template>

    </div>

    <div v-if="loading" class="att-empty enterprise-empty enterprise-loading" role="status" aria-live="polite">載入中…</div>
    <div v-else-if="error" class="tw:grid tw:justify-items-start tw:gap-2">
      <p role="alert">{{ error }}</p>
      <Button type="button" variant="outline" :class="control.row" @click="load">重新載入月出勤表</Button>
    </div>
    <div v-else-if="!current" class="att-empty enterprise-empty" role="status">這個月沒有刷卡或排課紀錄</div>
    <template v-else>
      <StatStrip class="tw:mb-3" :aria-label="`${current.teacher_name} 本月合計`">
        <StatItem label="出勤天數" :value="current.totals.days_present" />
        <StatItem label="總工時（時）" :value="hours(current.totals.minutes).toFixed(2)" />
        <StatItem label="遲到" :value="current.totals.late_days" :tone="current.totals.late_days ? 'warning' : 'neutral'" />
        <StatItem label="有課未刷卡" :value="current.totals.missed_days" :tone="current.totals.missed_days ? 'danger' : 'neutral'" />
        <StatItem
          label="只刷一次（待補登）"
          :value="current.totals.anomaly_days"
          :tone="current.totals.anomaly_days ? 'warning' : 'neutral'"
        />
        <StatItem label="已修正" :value="current.totals.corrected_days" />
      </StatStrip>
      <p v-if="onlyAnomaly && !rows.length" role="status">這個月沒有異常紀錄</p>
      <div v-else>
        <table class="tma-table" :aria-label="`${current.teacher_name} ${month} 每日出勤`">
          <thead>
            <tr><th scope="col">日期</th><th scope="col">第一堂</th><th scope="col">狀態</th><th scope="col">跑校</th><th scope="col">上班</th><th scope="col">下班</th><th scope="col" class="tma-num">工時(時)</th><th scope="col">註記</th></tr>
          </thead>
          <tbody>
            <tr
              v-for="d in rows"
              :key="d.date"
              :class="{ 'tma-anomaly': isIssue(d), 'tma-weekend': isWeekend(d.date) && !isIssue(d), 'tma-empty': !d.sign_in && !isIssue(d) && !d.status }"
            >
              <td class="tma-date">{{ d.label }}</td>
              <td><span class="tma-field" aria-hidden="true">第一堂</span>{{ d.first_class ?? '—' }}</td>
              <td><span class="tma-field" aria-hidden="true">狀態</span>
                <div class="tma-notes">
                  <StatusBadge v-if="STATUS[d.status]" :tone="STATUS[d.status].tone">{{ statusLabel(d) }}</StatusBadge>
                  <StatusBadge v-if="d.original_late_minutes" class="tw:whitespace-normal">原本遲到 {{ d.original_late_minutes }} 分（已修正）</StatusBadge>
                </div>
              </td>
              <td><span class="tma-field" aria-hidden="true">跑校</span>{{ d.run_school ? '是' : '—' }}</td>
              <td><span class="tma-field" aria-hidden="true">上班</span>{{ d.sign_in ?? '—' }}</td>
              <td><span class="tma-field" aria-hidden="true">下班</span>{{ d.sign_out ?? '—' }}</td>
              <td class="tma-num"><span class="tma-field" aria-hidden="true">工時（時）</span>{{ d.minutes != null ? hours(d.minutes).toFixed(2) : '—' }}</td>
              <td class="tma-day-notes"><span class="tma-field" aria-hidden="true">註記</span>
                <div class="tma-notes">
                  <StatusBadge v-for="(n, i) in notes(d.note)" :key="i" :tone="noteTone(n)" class="tw:min-w-0 tw:whitespace-normal tw:wrap-anywhere">{{ n }}</StatusBadge>
                  <template v-for="c in corrections(d)" :key="c.swipe.id">
                    <StatusBadge v-if="c.badge" :tone="c.tone" class="tw:min-w-0 tw:rounded-2xl tw:whitespace-normal tw:wrap-anywhere">{{ c.badge }}</StatusBadge>
                    <Button v-if="c.canAsk" type="button" variant="outline" :class="[control.row, 'tma-ask']" @click="asking = { day: d, swipe: c.swipe }">申請更正{{ c.which }}</Button>
                  </template>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
    <TeacherCorrectionDialog v-if="requests" :day="asking?.day" :swipe="asking?.swipe" :same-scope="sameScope" @close="asking = null" @submitted="onAsked" @stale="asking = null; load()" />
    <AlertDialog :open="!!action" @update:open="!$event && !closing && (action = '')">
      <AlertDialogContent class="tw:max-h-[calc(100dvh-2rem)] tw:overflow-y-auto" @close-auto-focus="restoreActionFocus">
        <AlertDialogHeader>
          <AlertDialogTitle class="tw:text-tpl-list">{{ action === 'reopen' ? '重新開啟月出勤' : '確認本月出勤' }}</AlertDialogTitle>
          <AlertDialogDescription class="tw:text-tpl-body">
            {{ month }}・{{ getBranchName(campusId) }}（分校 {{ campusId }}）。{{ action === 'reopen' ? '重新開啟後可補卡，原因會留在紀錄中。' : '確認後，這個分校當月的老師出勤將不能補卡。' }}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <label v-if="action === 'reopen'" class="tw:grid tw:min-w-0 tw:gap-2 tw:text-tpl-body">
          重新開啟原因（必填）
          <textarea ref="reasonInput" v-model="reason" maxlength="500" rows="3" :disabled="closing" aria-required="true"
              :aria-invalid="reasonInvalid" :aria-describedby="closeError ? errorId : undefined"
            class="tw:w-full tw:min-w-0 tw:rounded-lg tw:border tw:border-input tw:p-2 tw:text-tpl-body" />
        </label>
        <p v-if="closeError" :id="errorId" role="alert" class="tw:wrap-anywhere tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">{{ closeError }}</p>
        <AlertDialogFooter>
          <AlertDialogCancel :class="control.row" :disabled="closing">取消</AlertDialogCancel>
          <Button type="button" :class="control.row" :disabled="closing" @click="postMonth">{{ closing ? '送出中…' : action === 'reopen' ? '重新開啟' : '確認出勤' }}</Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </section>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick, useId } from 'vue';
import { captureRequestScope } from '../lib/requestScope.js';
import { getBranchName } from '../lib/useBranches';
import { supabase } from '../supabase';
import {
  AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from './ui/alert-dialog';
import { Button } from './ui/button';
import { StatStrip, StatItem, StatusBadge } from './ui/page';
import { control } from './ui/page/tones.js';
import TeacherCorrectionDialog from './TeacherCorrectionDialog.vue';

const titleId = useId();
const errorId = useId();

const props = defineProps({
  campusId: { type: [Number, String], default: null },
  title: { type: String, default: '月出勤表' },
  canClose: { type: Boolean, default: false },
});

const now = new Date();
const month = ref(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`);
const teachers = ref([]);
const teacherId = ref(null);
const onlyAnomaly = ref(false);
const loading = ref(true);
const monthClose = ref(null);
const reportKey = computed(() => `${Number(props.campusId)}:${month.value}`);
const pendingReports = ref(new Set());
const closing = computed(() => pendingReports.value.has(reportKey.value));
let returnFocusKey = '';
let disposed = false;
const action = ref('');
const reason = ref('');
const reasonInput = ref(null);
const actionButton = ref(null);
const monthInput = ref(null);
const closeError = ref('');
const reasonInvalid = computed(() => !!closeError.value && action.value === 'reopen' && reason.value.trim().length < 2);
const error = ref('');

const current = computed(() => teachers.value.find(t => t.teacher_id === teacherId.value) ?? null);
const STATUS = {
  on_time: { label: '準時', tone: 'success' },
  late: { label: '遲到', tone: 'warning' },
  missed: { label: '有課未刷卡', tone: 'danger' },
  admin: { label: '行政出勤', tone: 'info' },
};
const statusLabel = d => (d.status === 'late' ? `遲到 ${d.late_minutes} 分` : STATUS[d.status].label);
const isIssue = d => d.anomaly || d.status === 'late' || d.status === 'missed';
const issueSummary = t => {
  const parts = [
    t.late_days && `遲到 ${t.late_days}`,
    t.missed_days && `缺卡 ${t.missed_days}`,
    t.anomaly_days && `只刷一次 ${t.anomaly_days}`,
  ].filter(Boolean);
  return parts.length ? `（${parts.join('、')}）` : '';
};
const rows = computed(() => (current.value?.days ?? []).filter(d => !onlyAnomaly.value || isIssue(d)));
const hours = m => Math.round(m / 60 * 100) / 100;
const notes = note => (note ? note.split('、') : []);
const noteTone = n => (n.startsWith('只刷一次') || n.startsWith('跨校未簽退') ? 'warning' : n === '上班中' ? 'success' : 'info');

// The server sends correction_requests only to a teacher reading their own month, so null = no 「申請更正」 here.
const requests = ref(null);
const closedCampusIds = ref([]);
const asking = ref(null); // { day, swipe }
let sameScope = () => false; // taken when the month is read, so a request never goes out for another account's list
function corrections(day) {
  if (!requests.value) return [];
  const swipes = day.swipes ?? [];
  return swipes.map(swipe => {
    const which = swipes.length > 1 ? ` ${swipe.sign_in}` : ''; // several punches that day: say which one
    const last = requests.value.filter(r => r.teacher_signin_id === swipe.id).pop(); // oldest first
    const pending = last?.status === 'pending';
    const badge = pending ? `更正申請中${which}` : last?.status === 'rejected' ? `更正被退回${which}：${last.decision_note}` : '';
    return { swipe, which, badge, tone: pending ? 'warning' : 'danger', canAsk: !pending && !closedCampusIds.value.includes(swipe.campus_id) };
  });
}
function onAsked(id) {
  asking.value = null;
  requests.value.push({ teacher_signin_id: id, status: 'pending' }); // no reload: the teacher keeps their place in the month
}
const isWeekend = date => [0, 6].includes(new Date(`${date}T00:00:00`).getDay());

let seq = 0;
async function load() {
  const my = ++seq;
  sameScope = captureRequestScope();
  const query = new URLSearchParams({ year_month: month.value });
  if (props.campusId) query.set('campus_id', String(props.campusId));
  closeError.value = '';
  loading.value = true;
  error.value = '';
  try {
    const { data: { session } } = await supabase.auth.getSession();
    const res = await fetch(`/api/v1/teacher-attendance/monthly?${query}`, {
      headers: { Authorization: `Bearer ${session?.access_token}`, Accept: 'application/json' },
    });
    if (!res.ok) throw new Error(String(res.status));
    const data = await res.json();
    if (my !== seq) return;
    if (!Array.isArray(data?.teachers) || !('month_close' in data)) throw new Error('Invalid monthly attendance response');
    teachers.value = data.teachers;
    monthClose.value = data.month_close ?? null;
    requests.value = Array.isArray(data.correction_requests) ? data.correction_requests : null;
    closedCampusIds.value = data.closed_campus_ids ?? [];
    if (!current.value) teacherId.value = teachers.value[0]?.teacher_id ?? null;
  } catch {
    if (my !== seq) return;
    teachers.value = [];
    error.value = '讀取失敗，請稍後再試';
  } finally {
    if (my === seq) loading.value = false;
  }
}

function openAction(next) {
  returnFocusKey = reportKey.value;
  reason.value = '';
  closeError.value = '';
  action.value = next;
}

function restoreActionFocus(event) {
  event.preventDefault();
  nextTick(() => {
    if (returnFocusKey === reportKey.value && !action.value && props.canClose) {
      (actionButton.value?.$el || monthInput.value)?.focus({ preventScroll: true });
    }
  });
}

async function postMonth() {
  if (!action.value) return;
  const reopen = action.value === 'reopen';
  const extra = reopen ? { reason: reason.value.trim() } : {};
  if (reopen && extra.reason.length < 2) {
    closeError.value = '請寫至少 2 個字的原因';
    reasonInput.value?.focus();
    return;
  }
  const path = reopen ? 'month-reopen' : 'month-close';
  if (closing.value || loading.value || error.value || !props.canClose || !props.campusId) return;
  const readVersion = seq;
  const target = { year_month: month.value, campus_id: Number(props.campusId) };
  const key = reportKey.value;
  pendingReports.value.add(key);
  closeError.value = '';
  try {
    const { data: { session } } = await supabase.auth.getSession();
    if (readVersion !== seq || !props.canClose || !action.value) return;
    const res = await fetch(`/api/v1/teacher-attendance/${path}`, {
      method: 'POST',
      headers: { Authorization: `Bearer ${session?.access_token}`, Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...target, ...extra }),
    });
    if (!res.ok) {
      const json = await res.json().catch(() => null);
      if (readVersion === seq) closeError.value = json?.message ?? '操作失敗，請稍後再試';
      return;
    }
    if (disposed || key !== reportKey.value || !props.canClose) return;
    // The write can finish after navigating away and back to this same report.
    const reload = load();
    const reloadVersion = seq;
    await reload;
    if (!disposed && seq === reloadVersion) action.value = '';
  } catch {
    if (readVersion === seq) closeError.value = '操作失敗，請稍後再試';
  } finally {
    pendingReports.value.delete(key);
  }
}

async function print() {
  onlyAnomaly.value = false; // 列印一定是整月完整紀錄（§30 副本）
  await nextTick();
  window.print();
}

watch([month, () => props.campusId], () => {
  returnFocusKey = '';
  action.value = '';
  asking.value = null;
  load();
}, { flush: 'sync' });
watch(() => props.canClose, allowed => { if (!allowed) action.value = ''; }, { flush: 'sync' });
onMounted(load);
defineExpose({ load });
onBeforeUnmount(() => { disposed = true; seq++; });
</script>

<style scoped>
.tma-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
.tma-toolbar h3 { flex: 1 0 100%; }
.tma-close { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
.tma-close-hint { color: var(--ds-text-tertiary); font-size: 0.8125rem; }
.tma-check { display: inline-flex; flex: 0 0 auto; gap: 4px; align-items: center; font-size: 0.875rem; }
.tma-table { width: 100%; border-collapse: collapse; }
.tma-table td, .tma-table th { white-space: normal; overflow-wrap: anywhere; }
.tma-field { display: none; }
.tma-check { min-height: 44px; }
@media screen and (max-width: 1023px) {
  .tma-toolbar { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .tma-toolbar h3, .tma-toolbar select, .tma-toolbar input[type=month] { grid-column: 1 / -1; }
  .tma-toolbar input[type=month] { width: 100%; }
  .tma-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
  .tma-table tbody { display: grid; gap: .75rem; }
  .tma-table tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); border: 1px solid var(--ds-hairline); }
  .tma-table td { min-width: 0; white-space: normal; overflow-wrap: anywhere; padding: .5rem; text-align: start; }
  .tma-table .tma-date, .tma-table .tma-day-notes { grid-column: 1 / -1; }
  .tma-date { font-weight: 700; }
  .tma-field { display: block; font-size: var(--tpl-text-caption); color: var(--ds-ink-secondary); }
}
.tma-num { text-align: right; font-variant-numeric: tabular-nums; }
.tma-notes { display: flex; gap: 4px; flex-wrap: wrap; }
.tma-anomaly td { background: var(--ds-warning-wash); }
.tma-anomaly td:first-child { box-shadow: inset 3px 0 0 var(--ds-warning); font-weight: 600; }
.tma-weekend td { background: var(--ds-surface-subtle); }
.tma-empty td { color: var(--ds-text-tertiary); }
@media print {
  .tma-toolbar select, .tma-toolbar input, .tma-toolbar button, .tma-check, .tma-ask { display: none; }
}
</style>
