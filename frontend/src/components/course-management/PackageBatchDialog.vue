<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ChevronLeft, ChevronRight, X } from 'lucide-vue-next';
import FormDialog from '../app-overlay/FormDialog.vue';
import { Button } from '../ui/button';
import { Input } from '../ui/input';
import { formatLocalDate } from '../../lib/calendarDateUtils.js';
import { bookPackageDates, checkPackageDates, getPackage } from '../../lib/coursePackagesApi.js';
import { usePackageDatePainting } from '../../composables/usePackageDatePainting.js';

const props = defineProps({
  plan: { type: Object, required: true },
  courseId: { type: Number, required: true },
  firstDate: { type: String, default: '' },
});
const emit = defineEmits(['back', 'booked']);
const today = formatLocalDate(new Date());
const available = Math.max(0, Number(props.plan.manual_available_sessions) || 0);
const existing = props.plan.manual_group_slots || [];
const shared = [...new Map(existing.map(s => [s.date + s.start_time, s])).values()];
const limit = Math.min(available + shared.length, props.plan.manual_batch_limit);
const message = ref('');
const pkgForm = reactive({
  payment_type: 'session', class_type: props.plan.class_type, total_sessions: limit,
  subjects: props.plan.members.filter(m => !Number(m.stop) && m.scheduling_policy === 'manual_occurrence')
    .sort((a, b) => Number(Number(b.student_class_id) === props.courseId) - Number(Number(a.student_class_id) === props.courseId))
    .map(m => ({ ...m, start_time: m.start_time || '16:00', confirmed_dates: [], planned_dates: [], joins: {} })),
});
const {
  pkgActiveSubjectIdx: active, pkgQuickFill: quick, pkgTotalPlannedCount: count, pkgCurrentMonth,
  pkgCalendarCells: days, pkgMonthLabel: month, shiftPkgMonth, pkgCalendarCellLabel, onPkgDateClick,
  applyPkgQuickDraft, clearPkgPlannedDates, pkgAlternatingMode,
} = usePackageDatePainting({ pkgForm, toYmd: formatLocalDate, showPkgToast: text => { message.value = text; }, pkgSubjectLabel: s => s });
const subjects = pkgForm.subjects;
const multiple = subjects.length > 1;
const joinable = computed(() => shared.filter(s => !existing.some(own =>
  Number(own.student_class_id) === Number(subjects[active.value].student_class_id) && own.date === s.date && own.start_time === s.start_time)));
quick.pattern = multiple ? 'alternating' : 'weekly';
quick.count = Math.min(8, available || 1, limit);
quick.start_date = [today, props.firstDate || '', ...subjects.map(s => s.start_date || '')].sort().pop();
if (!available && joinable.value.length) {
  quick.start_date = joinable.value[0].date;
  subjects[0].start_time = joinable.value[0].start_time;
  quick.pattern = 'weekly';
}
pkgCurrentMonth.value = new Date(quick.start_date.slice(0, 7) + '-01T12:00:00');
watch(() => quick.pattern, pattern => { pkgAlternatingMode.value = pattern === 'alternating'; }, { immediate: true });
const rows = computed(() => subjects.flatMap((s, subjectIndex) => s.planned_dates.map(date => ({
  subjectIndex, date, start_time: s.start_time, student_class_id: s.student_class_id,
}))).sort((a, b) => a.date.localeCompare(b.date) || a.start_time.localeCompare(b.start_time)));
// An explicit join must never silently spend a credit if the original lesson moves or is cancelled.
for (const s of subjects) watch(() => s.planned_dates.slice(), dates => {
  for (const date of Object.keys(s.joins)) if (!dates.includes(date)) delete s.joins[date];
}, { flush: 'sync' });
const slots = computed(() => rows.value.map(({ subjectIndex, student_class_id, date, start_time }) => {
  const sibling = shared.find(s => s.date === date && s.start_time === start_time && Number(s.student_class_id) !== Number(student_class_id));
  const id = subjects[subjectIndex].joins[date] || sibling?.session_id;
  return { student_class_id, date, start_time, ...(id ? { join_session_id: id } : {}) };
}));
const saving = ref(false);
const preview = ref(null);
const checking = ref(false);
const reload = ref(0);
const errors = computed(() => new Map((preview.value?.conflicts || []).map(c => [c.index, c.message])));
const busyDays = computed(() => new Set((preview.value?.conflicts || []).map(c => c.date)));
const canSave = computed(() => !checking.value && !saving.value && preview.value?.can_book === true);
const canFill = computed(() => quick.start_date >= today && /^\d+$/.test(quick.count) && quick.count > 0 && quick.count <= limit && count.value < limit);
const rowList = ref(null);
const firstIssue = computed(() => preview.value?.conflicts?.[0]);
const issueLabel = { cross_campus: '老師跨校衝堂', student_conflict: '學生衝堂', schedule_conflict: '老師或教室衝堂',
  join_changed: '原時段已變動', draft_overlap: '草稿時段重疊', package_full: '超出可排堂數', invalid_slot: '請調整日期或時間' };
function showIssue() {
  const row = rowList.value?.querySelector('[data-needs-edit]');
  row?.focus({ preventScroll: true });
  row?.scrollIntoView({ block: 'center' });
}
const control = 'tw:min-h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2 tw:text-tpl-body';
let live = true;
onBeforeUnmount(() => { live = false; });

watch([slots, reload], ([dates], _, onCleanup) => {
  preview.value = null;
  message.value = '';
  checking.value = false;
  if (!dates.length) return;
  if (dates.length > props.plan.manual_batch_limit) {
    message.value = `一次最多排 ${props.plan.manual_batch_limit} 筆，請減少堂次。`;
    return;
  }
  if (dates.some(s => !s.start_time)) { message.value = '請選上課時間。'; return; }
  checking.value = true;
  const controller = new AbortController();
  const timer = setTimeout(async () => {
    try {
      const data = await checkPackageDates(props.plan.id, dates, controller.signal);
      if (controller.signal.aborted) return;
      if (data.can_book === true) {
        if (!/^[a-f0-9]{64}$/.test(data.preview_digest) || data.slot_count !== count.value
          || !Array.isArray(data.end_times) || data.end_times.length !== dates.length || data.conflicts?.length) throw new Error();
        const changed = subjects.filter(s => s.planned_dates.length && data.teacher_ids[s.student_class_id] !== Number(s.teacher_id));
        if (changed.length) {
          const latest = await getPackage(props.plan.id);
          if (controller.signal.aborted) return;
          for (const s of changed) {
            const m = latest.members.find(m => Number(m.student_class_id) === Number(s.student_class_id));
            if (data.teacher_ids[s.student_class_id] !== Number(m?.teacher_id)) throw new Error();
            Object.assign(s, { teacher_id: m.teacher_id, teacher_name: m.teacher_name });
          }
          message.value = changed.map(s => s.subject + '改由' + s.teacher_name + '上課').join('、');
          return;
        }
      } else if (!data.conflicts?.length) throw new Error();
      preview.value = data;
    } catch {
      if (!controller.signal.aborted) message.value = '無法檢查課表，已保留草稿。';
    } finally {
      if (!controller.signal.aborted) checking.value = false;
    }
  }, 220);
  onCleanup(() => { clearTimeout(timer); controller.abort(); });
}, { flush: 'sync' });

function remove(row) {
  const dates = subjects[row.subjectIndex].planned_dates;
  dates.splice(dates.indexOf(row.date), 1);
}
function switchSubject(row, target) {
  const next = subjects[target];
  if (next.planned_dates.includes(row.date)) return;
  const join = subjects[row.subjectIndex].joins[row.date];
  if (join) next.joins[row.date] = join;
  remove(row);
  next.planned_dates = [...next.planned_dates, row.date].sort();
}
function toggle(day) {
  message.value = '';
  if (pkgAlternatingMode.value && day.plannedIndices.length === 1) {
    active.value = day.plannedIndices[0];
  }
  onPkgDateClick(day);
}
function fill() {
  if (!canFill.value) return;
  message.value = '';
  applyPkgQuickDraft();
}
function chooseShared(input) {
  const s = subjects[active.value];
  const { date, start_time, session_id } = joinable.value[Number(input.value)];
  input.value = '';
  if (s.planned_dates.length && s.start_time !== start_time) {
    message.value = '同一科目請分批排不同時間。';
    return;
  }
  s.joins[date] = session_id;
  s.start_time = start_time;
  if (!s.planned_dates.includes(date)) s.planned_dates = [...s.planned_dates, date].sort();
  pkgCurrentMonth.value = new Date(date.slice(0, 7) + '-01T12:00:00');
}
async function book() {
  if (!canSave.value) return;
  saving.value = true;
  const digest = preview.value.preview_digest;
  const requested = slots.value;
  try {
    const receipt = await bookPackageDates(props.plan.id, requested, digest);
    if (!live) return;
    if (!receipt.can_book) {
      preview.value = receipt;
      message.value = receipt.message;
      return;
    }
    if (receipt.created_count !== requested.length && !(receipt.replayed && receipt.created_count === 0)) throw new Error();
    preview.value = null;
    emit('booked', { count: count.value, replayed: receipt.replayed });
  } catch {
    if (live) message.value = '尚未確認排課結果，請重試同一批日期。';
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <FormDialog open title="批次排課" :description="plan.name"
    :dirty="!!rows.length" :loading="saving" :submit-disabled="!canSave" :submit-label="count ? `確認排入 ${count} 堂` : '確認排課'"
    cancel-label="返回單堂" focus-title-on-open data-testid="package-batch-dialog"
    @update:open="open => { if (!open) emit('back'); }" @submit="book">
    <template #description>
      <span aria-live="polite">
        <Button v-if="firstIssue" type="button" variant="link" class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:p-0 tw:text-destructive tw:underline" @click="showIssue">
          {{ firstIssue.date.slice(5).replace('-', '/') }} {{ issueLabel[firstIssue.code] || '請調整時段' }} · 查看
        </Button>
        <template v-else-if="message">{{ message }}
          <Button v-if="rows.length && !canSave && !checking" type="button" variant="link" class="tw:min-h-11 tw:px-1" @click="reload++">重新核對</Button>
        </template>
        <template v-else>{{ plan.name }} · {{ checking ? '檢查衝堂中…' : preview?.can_book ? `確認後剩 ${preview.available_sessions} 堂` : `可排 ${available} 堂` }}</template>
      </span>
    </template>
    <p v-if="!limit" role="status">方案已排滿。取消一堂後就能改排其他科目。</p>
    <fieldset v-else :disabled="saving" class="tw:m-0 tw:grid tw:min-w-0 tw:gap-4 tw:border-0 tw:p-0 tw:text-tpl-body">
      <div v-if="joinable.length" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
        <label class="tw:w-full">加入已排時段
          <select :class="control" value="" :disabled="rows.length >= plan.manual_batch_limit" @change="chooseShared($event.target)">
            <option disabled value="">同時段共用一堂</option>
            <option v-for="(s, i) in joinable" :key="i" :value="i">{{ s.date }} {{ s.start_time }}</option>
          </select>
        </label>
      </div>
      <div class="tw:grid tw:grid-cols-[minmax(0,1fr)_4.5rem] tw:items-end tw:gap-2">
        <label class="tw:min-w-0">首堂日期
          <Input v-model="quick.start_date" type="date" class="tw:min-h-11 tw:min-w-0 tw:px-1 tw:text-tpl-body" />
        </label>
        <label>堂數
          <Input v-model="quick.count" type="text" inputmode="numeric" class="tw:min-h-11 tw:text-tpl-body" />
        </label>
        <select v-model="quick.pattern" aria-label="排課方式" :class="control">
          <option v-if="multiple" value="alternating">每週輪流</option>
          <option value="biweekly">隔週同一科</option>
          <option value="weekly">每週同一科</option>
        </select>
        <Button type="button" variant="outline" class="tw:min-h-11 tw:w-full tw:px-1 tw:text-tpl-body"
          :disabled="!canFill"
          @click="fill">排草稿</Button>
      </div>
      <div class="tw:grid tw:gap-2">
        <div class="tw:flex tw:flex-wrap tw:gap-2" role="group" aria-label="選擇科目">
          <Button v-for="(s, i) in subjects" :key="s.student_class_id" type="button" :variant="active === i ? 'default' : 'outline'"
            class="tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:text-tpl-body" :aria-pressed="active === i" @click="active = i">
            {{ s.subject }} {{ s.planned_dates.length }}
          </Button>
        </div>
        <label class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
          {{ subjects[active].subject }} · {{ subjects[active].teacher_name }}
          <Input v-model="subjects[active].start_time" type="time" aria-label="科目上課時間" class="tw:min-h-11 tw:w-auto tw:text-tpl-body" />
        </label>
      </div>
      <div>
        <div class="tw:flex tw:items-center tw:justify-between">
          <Button type="button" variant="ghost" class="tw:min-h-11 tw:min-w-11" aria-label="上個月" @click="shiftPkgMonth(-1)"><ChevronLeft aria-hidden="true" /></Button>
          <strong aria-live="polite">{{ month }}</strong>
          <Button type="button" variant="ghost" class="tw:min-h-11 tw:min-w-11" aria-label="下個月" @click="shiftPkgMonth(1)"><ChevronRight aria-hidden="true" /></Button>
        </div>
        <div class="tw:grid tw:grid-cols-7 tw:gap-y-1 tw:text-center">
          <span v-for="d in '一二三四五六日'" :key="d" class="tw:text-muted-foreground">{{ d }}</span>
          <Button v-for="day in days" :key="day.ymd" type="button" variant="ghost" :disabled="day.isPast || day.disabled"
            :aria-label="pkgCalendarCellLabel(day)" :aria-pressed="!!day.plannedIndices.length"
            class="tw:min-h-11 tw:min-w-0 tw:flex-col tw:gap-0 tw:px-0 tw:text-tpl-body"
            :class="busyDays.has(day.ymd) ? 'tw:bg-destructive tw:text-white' : day.plannedIndices.length
              ? 'tw:bg-primary tw:text-primary-foreground' : !day.inMonth ? 'tw:text-muted-foreground' : ''"
            @click="toggle(day)">
            {{ day.day }}<span v-if="day.plannedIndices.length" aria-hidden="true" class="tw:leading-none">{{ day.plannedIndices.length > 1 ? day.plannedIndices.length + '科' : subjects[day.plannedIndices[0]].subject?.slice(0, 1) }}</span>
          </Button>
        </div>
      </div>
      <div v-if="rows.length" ref="rowList" class="tw:grid tw:gap-2">
        <div class="tw:flex tw:items-center tw:justify-between">
          <strong>{{ errors.size ? `有 ${errors.size} 堂需要調整` : `草稿 ${count} 堂` }}</strong>
          <Button type="button" variant="ghost" class="tw:min-h-11 tw:text-tpl-body" @click="clearPkgPlannedDates">清空</Button>
        </div>
        <div v-for="(row, i) in rows" :key="row.student_class_id + ':' + row.date" class="tw:border-t tw:py-1"
          :data-needs-edit="errors.has(i) || undefined" :tabindex="errors.has(i) ? -1 : undefined">
          <div class="tw:flex tw:items-center tw:gap-2">
            <span>{{ row.date.slice(5).replace('-', '/') }}<br>{{ row.start_time }}{{ preview?.end_times?.[i] ? '–' + preview.end_times[i] : '' }}</span>
            <select v-if="multiple" :aria-label="`${row.date} 科目`" :value="row.subjectIndex" :class="[control, 'tw:flex-1']"
              @change="switchSubject(row, Number($event.target.value))">
              <option v-for="(s, j) in subjects" :key="s.student_class_id" :value="j"
                :disabled="j !== row.subjectIndex && s.planned_dates.includes(row.date)">{{ s.subject }}</option>
            </select>
            <span v-else class="tw:flex-1">{{ subjects[0].subject }}</span>
            <Button type="button" variant="ghost" class="tw:min-h-11 tw:min-w-11 tw:p-1" :aria-label="`移除 ${row.date} ${subjects[row.subjectIndex].subject}`" @click="remove(row)">
              <X aria-hidden="true" />
            </Button>
          </div>
          <div v-if="errors.has(i)" class="tw:text-destructive">{{ errors.get(i) }}</div>
        </div>
      </div>
    </fieldset>
  </FormDialog>
</template>
