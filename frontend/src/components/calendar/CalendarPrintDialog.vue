<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { fetchAllPages } from '../../lib/pagedFetchAll';
import { fetchCalendarCoursesAndSchedulesParallel, fetchCalendarStudentClassesApi, fetchCalendarSchedulesApi } from '../../lib/calendarCourseLoad';
import { fetchClassSessionsProjection } from '../../lib/classSessionsApi';
import { getRange, buildDayGrid, projectPrintRows, filterPrintRows, summarizeRows, chunkPrintRows, serializePrintableRows, printPageStyle } from '../../lib/calendarPrint';
import { adoptionErrorType, trackAdoptionEvent } from '../../lib/adoptionTelemetry.js';

const props = defineProps({
  open: Boolean,
  branchId: [String, Number],
  branchName: { type: String, default: '' },
  rooms: { type: Array, default: () => [] },
  teachers: { type: Array, default: () => [] },
  initialDate: { type: String, default: '' },
});
const emit = defineEmits(['close']);
const period = ref('week');
const orientation = ref('landscape');
const currentDate = ref(props.initialDate || ymdInTaipei());
const loading = ref(false);
const error = ref('');
const allRows = ref([]);
const statusOptions = ['請假', '補課', '代課', '調課', '已取消'];
const defaultFilters = () => ({ teacher: '', room: '', student: '', statuses: [...statusOptions] });
const filters = ref(defaultFilters());
const requestToken = ref(0);
const opener = ref(null);
let printStyle = null;
let printFallbackTimer = null;
const printPalette = {
  '--calendar-print-canvas': 'white',
  '--calendar-print-ink': 'color-mix(in srgb, black 88%, white)',
  '--calendar-print-muted': 'color-mix(in srgb, black 65%, white)',
  '--calendar-print-border': 'color-mix(in srgb, black 28%, white)',
};

const range = computed(() => getRange(period.value, currentDate.value));
const rows = computed(() => filterPrintRows(allRows.value, filters.value));
const summary = computed(() => summarizeRows(rows.value, range.value, period.value));
const isDay = computed(() => period.value === 'day');
const dayGrid = computed(() => buildDayGrid(rows.value, filters.value));
const sheets = computed(() => (isDay.value ? [{ kind: 'day', page: 1, pages: 1 }] : chunkPrintRows(rows.value, orientation.value)));
const periodLabel = computed(() => ({ day: '當日', week: '本週', month: '當月' })[period.value]);
const activeFilterText = computed(() => {
  const values = [filters.value.teacher && `老師：${filters.value.teacher}`, filters.value.room && `教室：${filters.value.room}`, filters.value.student && `學生：${filters.value.student}`, filters.value.statuses.length < statusOptions.length && `狀態：${filters.value.statuses.join('、') || '無'}`].filter(Boolean);
  return values.length ? values.join('／') : '全部可見資料';
});
const canPrint = computed(() => !loading.value && !error.value && rows.value.length > 0 && allRows.value.length > 0);
function rowCountBucket(count) {
  if (count <= 0) return '0';
  if (count <= 25) return '1-25';
  if (count <= 100) return '26-100';
  if (count <= 500) return '101-500';
  return '500+';
}
function trackPrintEvent(event, result, rowCount = rows.value.length) {
  void trackAdoptionEvent(event, props.branchId, {
    mode: period.value,
    range_start: range.value.start,
    range_end: range.value.end,
    orientation: orientation.value,
    row_count_bucket: rowCountBucket(rowCount),
    result,
  });
}

function sessionToken() {
  try { return JSON.parse(localStorage.getItem('alltrue_session') || '{}')?.access_token || ''; } catch { return ''; }
}

async function load() {
  const token = ++requestToken.value;
  loading.value = true; error.value = ''; allRows.value = [];
  const selectedRange = range.value;
  try {
    const auth = sessionToken();
    if (!auth || !props.branchId) throw new Error('目前帳號無法讀取此分校課表。');
    const baseUrl = import.meta.env.VITE_API_BASE || '/api';
    const result = await fetchCalendarCoursesAndSchedulesParallel({
      fetchCourses: () => fetchCalendarStudentClassesApi({ baseUrl, token: auth, branchId: props.branchId, isTeacher: false, schedStart: selectedRange.start, schedEnd: selectedRange.end, fetchAllPages }),
      fetchSchedules: () => fetchCalendarSchedulesApi({ baseUrl, token: auth, branchId: props.branchId, isTeacher: false, schedStart: selectedRange.start, schedEnd: selectedRange.end }),
    });
    const projection = await fetchClassSessionsProjection({ token: auth, branchId: props.branchId, start: selectedRange.start, end: selectedRange.end });
    if (token !== requestToken.value || !props.open) return;
    if (!result.courses.apiSucceeded || !result.schedules.apiSucceeded) throw new Error('課表資料不完整，請重試。');
    if (result.schedules.list.length >= 5000) throw new Error('資料量過大，請縮小範圍或聯絡管理員。');
    const sessions = Object.values(projection.byClass || {}).flat();
    allRows.value = projectPrintRows({ courses: result.courses.list, schedules: result.schedules.list, sessions, rooms: props.rooms, teachers: props.teachers, range: selectedRange });
    trackPrintEvent('calendar_print_preview_opened', 'success', allRows.value.length);
  } catch (cause) {
    if (token === requestToken.value) {
      error.value = cause?.message || '課表資料暫時無法載入，請重試。';
      trackPrintEvent('calendar_print_failed', adoptionErrorType(cause), 0);
    }
  } finally {
    if (token === requestToken.value) loading.value = false;
  }
}

function clearFilters() { filters.value = defaultFilters(); }
function restoreFocus(event) {
  if (!opener.value?.isConnected) return;
  event.preventDefault();
  opener.value.focus();
}
function cleanupPrint() {
  if (printFallbackTimer) { window.clearTimeout(printFallbackTimer); printFallbackTimer = null; }
  document.body.classList.remove('calendar-print-active');
  if (printStyle) { printStyle.remove(); printStyle = null; }
  window.removeEventListener('afterprint', cleanupPrint);
}
function preparePrint() {
  if (!props.open || !canPrint.value) return;
  serializePrintableRows(rows.value);
  cleanupPrint();
  printStyle = document.createElement('style');
  printStyle.dataset.calendarPrintPage = 'true';
  printStyle.textContent = printPageStyle(orientation.value);
  document.head.appendChild(printStyle);
  document.body.classList.add('calendar-print-active');
  window.addEventListener('afterprint', cleanupPrint, { once: true });
  // Some browsers do not emit afterprint when the dialog is cancelled.
  printFallbackTimer = window.setTimeout(cleanupPrint, 120000);
}
async function printReport() {
  if (!canPrint.value) return;
  preparePrint();
  await nextTick();
  if (!props.open || !printStyle) return;
  try {
    window.print();
    trackPrintEvent('calendar_print_requested', 'success');
  } catch (cause) {
    cleanupPrint();
    throw cause;
  }
}
watch(() => props.open, (open) => {
  if (open) {
    opener.value = document.activeElement;
    window.addEventListener('beforeprint', preparePrint);
    load();
  } else {
    requestToken.value += 1;
    window.removeEventListener('beforeprint', preparePrint);
    cleanupPrint();
  }
});
watch(period, (value) => { if (value === 'day') orientation.value = 'landscape'; });
watch([period, currentDate], () => { if (props.open) load(); });
onBeforeUnmount(() => {
  window.removeEventListener('beforeprint', preparePrint);
  cleanupPrint();
});
</script>

<template>
  <Dialog :open="open" @update:open="(value) => { if (!value) emit('close'); }">
    <DialogContent
      data-calendar-print-dialog
      class="calendar-print-dialog tw:gap-0 tw:p-0 tw:sm:max-w-[min(80rem,calc(100%-2rem))] tw:print:static tw:print:block tw:print:max-w-none tw:print:translate-none tw:print:overflow-visible tw:print:rounded-none tw:print:border-0 tw:print:shadow-none"
      :show-close-button="false"
      @interact-outside.prevent
      @close-auto-focus="restoreFocus"
    >
      <div class="calendar-print-dialog__panel" :style="printPalette">
        <DialogHeader class="tw:border-b tw:p-4 tw:text-left tw:print:hidden">
          <DialogTitle>列印課表</DialogTitle>
          <DialogDescription>主任人工核對用；僅顯示目前帳號可見的資料。</DialogDescription>
        </DialogHeader>
        <div class="calendar-print-body">
          <section class="calendar-print-toolbar" aria-label="列印設定">
            <div class="calendar-print-field">
              <label for="calendar-print-period">範圍</label>
              <select id="calendar-print-period" v-model="period">
                <option value="day">當日</option><option value="week">本週</option><option value="month">當月</option>
              </select>
            </div>
            <div class="calendar-print-field">
              <label for="calendar-print-date">日期</label>
              <input id="calendar-print-date" v-model="currentDate" type="date" />
            </div>
            <div class="calendar-print-field">
              <label for="calendar-print-orientation">方向</label>
              <select id="calendar-print-orientation" v-model="orientation">
                <option value="landscape">橫向</option><option value="portrait">直向</option>
              </select>
            </div>
            <div class="calendar-print-field">
              <label for="calendar-print-teacher">老師</label>
              <input id="calendar-print-teacher" v-model="filters.teacher" type="search" placeholder="全部老師" />
            </div>
            <div class="calendar-print-field">
              <label for="calendar-print-room">教室</label>
              <input id="calendar-print-room" v-model="filters.room" type="search" placeholder="全部教室" />
            </div>
            <div class="calendar-print-field">
              <label for="calendar-print-student">學生</label>
              <input id="calendar-print-student" v-model="filters.student" type="search" placeholder="搜尋學生" />
            </div>
            <fieldset class="calendar-print-statuses"><legend>狀態／異動（預設全選）</legend><label v-for="status in statusOptions" :key="status"><input v-model="filters.statuses" type="checkbox" :value="status" />{{ status }}</label></fieldset>
            <Button type="button" variant="outline" class="tw:min-h-11" @click="load">重新載入</Button>
            <Button type="button" variant="outline" class="tw:min-h-11" @click="clearFilters">清除篩選</Button>
          </section>
          <p v-if="loading" class="calendar-print-state">正在準備{{ periodLabel }}課表…</p>
          <div v-else-if="error" class="calendar-print-state" role="alert">{{ error }} <Button type="button" variant="outline" class="tw:min-h-11" @click="load">重試</Button></div>
          <div v-else-if="!allRows.length" class="calendar-print-state">此範圍沒有可列印的課程。</div>
          <div v-else-if="!rows.length" class="calendar-print-state">沒有符合篩選的課程。<Button type="button" variant="outline" class="tw:min-h-11" @click="clearFilters">清除篩選</Button></div>
          <section v-else class="calendar-print-preview" aria-label="課表預覽" tabindex="0">
            <div v-for="sheet in sheets" :key="sheet.page" class="calendar-print-sheet">
              <div class="calendar-print-sheet__header"><strong>{{ branchName || `分校 #${branchId}` }}｜課表核對</strong><span>{{ isDay ? `${range.start} ${summary.days[0]?.weekday || ''}` : `${range.start} ～ ${range.end}` }}｜{{ activeFilterText }}</span><span>內部人工核對用｜生成：{{ new Date().toLocaleString('zh-TW') }}<template v-if="!isDay">｜第 {{ sheet.page }} / {{ sheet.pages }} 頁</template></span></div>
              <section v-if="sheet.kind === 'day'" class="calendar-print-day"><table><thead><tr><th>時間</th><th v-for="col in dayGrid.columns" :key="col">{{ col }}</th></tr></thead><tbody><tr v-for="slot in dayGrid.slots" :key="slot.label"><th>{{ slot.label }}</th><td v-for="(cell, i) in slot.cells" :key="i"><div v-for="row in cell" :key="row.occurrenceKey" class="calendar-print-card"><b>{{ row.startTime }}–{{ row.endTime }}</b> {{ row.studentName }}<small>{{ row.subjectName }}／{{ dayGrid.by === '老師' ? row.roomLabel : row.effectiveTeacherName }}<template v-if="row.statusLabel !== '已排課' || row.markers.length">｜{{ [row.statusLabel !== '已排課' && row.statusLabel, ...row.markers].filter(Boolean).join('、') }}</template></small></div></td></tr></tbody></table></section>
              <section v-else-if="sheet.kind === 'summary'" class="calendar-print-summary"><h3>{{ period === 'week' ? '週總覽' : '月總覽' }}</h3><div class="calendar-print-days"><article v-for="day in summary.days" :key="day.date"><b>{{ day.date }} {{ day.weekday }}</b><span>{{ day.count }} 堂</span><small>{{ day.exceptions.length ? day.exceptions.join('、') : '無異常' }}</small></article></div><p>明細合計：{{ summary.total }} 堂</p></section>
              <section v-else><h3>{{ sheet.date }} {{ sheet.continuation ? '（續）' : '' }}</h3><table><thead><tr><th>日期／星期</th><th>時間</th><th>學生</th><th>科目／班型</th><th>教師</th><th>教室</th><th>狀態／異動</th></tr></thead><tbody><tr v-for="row in sheet.rows" :key="row.occurrenceKey"><td>{{ row.date }} {{ row.weekday }}</td><td>{{ row.startTime }}–{{ row.endTime }}</td><td>{{ row.studentName }}</td><td>{{ row.subjectName }}／{{ row.classTypeLabel }}</td><td>{{ row.effectiveTeacherName }}<span v-if="row.markers.includes('代課')">（代課）</span></td><td>{{ row.roomLabel }}</td><td>{{ row.statusLabel }}<span v-if="row.markers.length">／{{ row.markers.join('、') }}</span></td></tr></tbody></table></section>
              <footer>本課表含學生姓名，僅供校內核對；列印後請妥善保管。</footer>
            </div>
          </section>
        </div>
        <DialogFooter class="calendar-print-actions tw:border-t tw:p-4 tw:print:hidden">
          <Button type="button" variant="outline" class="tw:min-h-11" @click="emit('close')">取消</Button>
          <Button type="button" class="tw:min-h-11" :disabled="!canPrint" @click="printReport">列印／另存 PDF</Button>
        </DialogFooter>
      </div>
    </DialogContent>
  </Dialog>
</template>

<style>
.calendar-print-dialog {
  max-height: calc(100dvh - 2rem);
  grid-template-rows: minmax(0, 1fr);
  overflow: hidden;
}
.calendar-print-dialog__panel { display: grid; min-height: 0; grid-template-rows: auto minmax(0, 1fr) auto; }
.calendar-print-body { min-height: 0; min-width: 0; overflow-y: auto; padding-inline: 1rem; }
.calendar-print-toolbar {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  gap: .75rem;
  padding-block: 1rem;
  border-bottom: 1px solid var(--ds-hairline);
}
.calendar-print-field { display: grid; gap: .25rem; min-width: 0; font-size: var(--tpl-text-caption); }
.calendar-print-field :is(input, select) {
  width: 100%;
  min-width: 0;
  min-height: var(--ds-control-height-touch, 44px);
  padding: .375rem .5rem;
  border: 1px solid var(--border);
  border-radius: var(--ds-radius-sm);
  background: var(--card-bg);
  color: var(--text);
  font-size: var(--tpl-text-body);
}
.calendar-print-statuses {
  grid-column: 1 / -1;
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  gap: .5rem;
  padding-inline: .5rem;
  margin: 0;
  border: 1px solid var(--ds-hairline);
  border-radius: var(--ds-radius-sm);
}
.calendar-print-statuses legend, .calendar-print-statuses label { font-size: var(--tpl-text-caption); }
.calendar-print-statuses label { display: inline-flex; gap: .25rem; align-items: center; min-height: 44px; min-width: 44px; }
.calendar-print-state { padding-block: 1rem; }
.calendar-print-preview { margin-block: 1rem; overflow: auto; color: var(--calendar-print-ink); }
.calendar-print-sheet { background: var(--calendar-print-canvas); padding: 18px 0; break-after: page; page-break-after: always; }
.calendar-print-sheet:last-child { break-after: auto; page-break-after: auto; }
.calendar-print-sheet__header { display: grid; gap: 3px; font-size: 12px; margin-bottom: 10px; }
.calendar-print-days { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 6rem), 1fr)); gap: 6px; }
.calendar-print-days article { border: 1px solid var(--calendar-print-border); padding: 7px; min-height: 65px; display: grid; gap: 3px; }
.calendar-print-days span { font-weight: 700; } .calendar-print-days small { color: var(--calendar-print-muted); }
.calendar-print-sheet table { width: 100%; min-width: 36rem; border-collapse: collapse; font-size: 11px; }
.calendar-print-sheet th, .calendar-print-sheet td { border: 1px solid var(--calendar-print-border); padding: 5px; text-align: left; vertical-align: top; }
.calendar-print-sheet thead { display: table-header-group; } .calendar-print-sheet tr { break-inside: avoid; page-break-inside: avoid; }
.calendar-print-day table { table-layout: fixed; }
.calendar-print-day tr { break-inside: avoid; }
.calendar-print-day th:first-child { width: 48px; }
.calendar-print-card { border: 1px solid var(--calendar-print-border); border-radius: var(--ds-radius-sm); padding: 2px 4px; margin-bottom: 3px; line-height: 1.3; break-inside: avoid; }
.calendar-print-card small { display: block; color: var(--calendar-print-muted); }
.calendar-print-sheet footer { margin-top: 12px; font-size: 11px; color: var(--calendar-print-muted); }
@media print {
  body:is(.calendar-print-active, :has(> .calendar-print-dialog)) { overflow: visible !important; }
  body:is(.calendar-print-active, :has(> .calendar-print-dialog)) > *:not(.calendar-print-dialog) { display: none !important; }
  .calendar-print-dialog {
    transform: none;
    animation: none;
    max-height: none;
    padding: 0;
    background: white;
  }
  :is(.calendar-print-dialog__panel, .calendar-print-body) {
    display: block;
    overflow: visible;
  }
  :is(.calendar-print-body, .calendar-print-preview) { padding: 0; margin: 0; overflow: visible; }
  :is(.calendar-print-toolbar, .calendar-print-state) {
    display: none !important;
  }
  .calendar-print-sheet table { min-width: 0; }
  .calendar-print-days { grid-template-columns: repeat(7, 1fr); }
}
</style>
