<script setup>
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ChevronDown } from 'lucide-vue-next';
import { fetchAllPages } from '../../lib/pagedFetchAll';
import { fetchCalendarCoursesAndSchedulesParallel, fetchCalendarStudentClassesApi, fetchCalendarSchedulesApi } from '../../lib/calendarCourseLoad';
import { fetchClassSessionsProjection } from '../../lib/classSessionsApi';
import { getRange, buildDayGrid, projectPrintRows, filterPrintRows, summarizeRows, chunkPrintRows, serializePrintableRows, printPageStyle } from '../../lib/calendarPrint';
import { adoptionErrorType, trackAdoptionEvent } from '../../lib/adoptionTelemetry.js';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Alert } from '@/components/ui/alert';

const props = defineProps({
  open: Boolean,
  branchId: [String, Number],
  branchName: { type: String, default: '' },
  rooms: { type: Array, default: () => [] },
  pinnedRooms: { type: Array, default: () => [] },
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
    const projected = projectPrintRows({ courses: result.courses.list, schedules: result.schedules.list, sessions,
      rooms: props.rooms, pinnedRooms: props.pinnedRooms, teachers: props.teachers, range: selectedRange });
    // Reject a malformed response before it can reach the preview or the browser's own print command.
    serializePrintableRows(projected);
    allRows.value = projected;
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
function restoreFocus() { nextTick(() => opener.value?.focus?.()); }
function close() { requestToken.value += 1; cleanupPrint(); emit('close'); restoreFocus(); }
function cleanupPrint() {
  if (printFallbackTimer) { window.clearTimeout(printFallbackTimer); printFallbackTimer = null; }
  document.body.classList.remove('calendar-print-active');
  if (printStyle) { printStyle.remove(); printStyle = null; }
  window.removeEventListener('afterprint', onAfterPrint);
}
async function printReport() {
  if (!canPrint.value) return;
  serializePrintableRows(rows.value);
  cleanupPrint();
  printStyle = document.createElement('style');
  printStyle.dataset.calendarPrintPage = 'true';
  printStyle.textContent = printPageStyle(orientation.value);
  document.head.appendChild(printStyle);
  document.body.classList.add('calendar-print-active');
  await nextTick();
  window.addEventListener('afterprint', onAfterPrint, { once: true });
  try {
    window.print();
    trackPrintEvent('calendar_print_requested', 'success');
  } finally {
    // Some browsers do not emit afterprint when the dialog is cancelled.
    printFallbackTimer = window.setTimeout(cleanupPrint, 120000);
  }
}
function onAfterPrint() { cleanupPrint(); }
// Esc, the X and outside click reach close() through Dialog's update:open (focus trap and aria come from Reka).
const fieldClass = 'tw:h-11 tw:w-full tw:rounded-lg tw:border tw:border-input tw:bg-background tw:px-3 tw:text-[length:var(--tpl-text-body)]';
const selectClass = `${fieldClass} tw:appearance-none tw:pe-9 tw:focus-visible:outline-2 tw:focus-visible:outline-ring`;
const selectIconClass = 'tw:pointer-events-none tw:absolute tw:end-3 tw:top-1/2 tw:size-4 tw:-translate-y-1/2 tw:text-tpl-secondary';
const labelClass = 'tw:grid tw:gap-1 tw:text-[length:var(--tpl-text-caption)] tw:font-semibold tw:text-tpl-secondary';
watch(() => props.open, (open) => {
  if (open) { opener.value = document.activeElement; load(); }
  else { cleanupPrint(); restoreFocus(); }
});
watch(period, (value) => { if (value === 'day') orientation.value = 'landscape'; });
watch([period, currentDate], () => { if (props.open) load(); });
onBeforeUnmount(cleanupPrint);
</script>

<template>
  <Dialog :open="open" @update:open="(value) => { if (!value) close(); }">
    <DialogContent
      data-calendar-print-dialog
      class="calendar-print-dialog tw:grid-cols-[minmax(0,1fr)] tw:max-h-[90dvh] tw:gap-0 tw:overflow-y-auto tw:p-0 tw:sm:max-w-6xl"
      :show-close-button="false"
      aria-labelledby="calendar-print-title"
      aria-describedby="calendar-print-description"
      @close-auto-focus="(event) => event.preventDefault()"
    >
      <div class="calendar-print-dialog__panel tw:min-w-0 tw:p-4 tw:sm:p-6" :style="printPalette">
        <header class="calendar-print-controls tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
          <DialogHeader class="tw:min-w-0 tw:flex-1 tw:gap-1 tw:text-left">
            <DialogTitle id="calendar-print-title" class="tw:text-tpl-list tw:leading-snug tw:text-balance">列印課表</DialogTitle>
            <DialogDescription id="calendar-print-description" class="tw:text-tpl-caption tw:text-pretty">主任人工核對用；僅顯示目前帳號可見的資料。</DialogDescription>
          </DialogHeader>
          <div class="calendar-print-actions tw:flex tw:w-full tw:gap-2 tw:sm:w-auto">
            <Button type="button" variant="outline" class="tw:h-11 tw:flex-1 tw:sm:flex-none" @click="close">取消</Button>
            <Button type="button" class="tw:h-11 tw:flex-1 tw:sm:flex-none" :disabled="!canPrint" @click="printReport">列印／另存 PDF</Button>
          </div>
        </header>
        <section class="calendar-print-toolbar tw:mt-4 tw:grid tw:grid-cols-2 tw:gap-3 tw:border-y tw:border-border tw:py-4 tw:md:grid-cols-3 tw:lg:grid-cols-6" aria-label="列印設定">
          <label :class="labelClass">
            範圍
            <span class="tw:relative tw:block">
              <select v-model="period" :class="selectClass"><option value="day">當日</option><option value="week">本週</option><option value="month">當月</option></select>
              <ChevronDown :class="selectIconClass" aria-hidden="true" />
            </span>
          </label>
          <label :class="labelClass">日期<Input v-model="currentDate" type="date" :class="fieldClass" /></label>
          <label :class="labelClass">
            方向
            <span class="tw:relative tw:block">
              <select v-model="orientation" :class="selectClass"><option value="landscape">橫向</option><option value="portrait">直向</option></select>
              <ChevronDown :class="selectIconClass" aria-hidden="true" />
            </span>
          </label>
          <label :class="labelClass">老師<Input v-model="filters.teacher" type="search" placeholder="全部老師" :class="fieldClass" /></label>
          <label :class="labelClass">教室<Input v-model="filters.room" type="search" placeholder="全部教室" :class="fieldClass" /></label>
          <label :class="labelClass">學生<Input v-model="filters.student" type="search" placeholder="搜尋學生" :class="fieldClass" /></label>
          <fieldset class="calendar-print-statuses tw:col-span-2 tw:m-0 tw:flex tw:min-w-0 tw:flex-wrap tw:gap-x-4 tw:gap-y-1 tw:border-0 tw:p-0 tw:md:col-span-3 tw:lg:col-span-4">
            <legend class="tw:mb-1 tw:text-tpl-caption tw:font-semibold tw:text-tpl-secondary">狀態／異動（預設全選）</legend>
            <label v-for="status in statusOptions" :key="status" class="tw:inline-flex tw:min-h-11 tw:items-center tw:gap-2 tw:text-tpl-body"><input v-model="filters.statuses" type="checkbox" :value="status" class="tw:size-5 tw:accent-[var(--ds-cta)]" />{{ status }}</label>
          </fieldset>
          <div class="tw:col-span-2 tw:flex tw:items-end tw:gap-2 tw:md:col-span-3 tw:lg:col-span-2 tw:lg:justify-end">
            <Button type="button" variant="outline" class="tw:h-11 tw:flex-1 tw:lg:flex-none" @click="load">重新載入</Button>
            <Button type="button" variant="outline" class="tw:h-11 tw:flex-1 tw:lg:flex-none" @click="clearFilters">清除篩選</Button>
          </div>
        </section>
        <div v-if="loading" class="calendar-print-state tw:mt-4 tw:text-tpl-body tw:text-tpl-secondary" role="status">正在準備{{ periodLabel }}課表…</div>
        <Alert v-else-if="error" tone="danger" class="calendar-print-state tw:mt-4" role="alert">{{ error }} <Button type="button" variant="outline" class="tw:ml-2 tw:h-11" @click="load">重試</Button></Alert>
        <div v-else-if="!allRows.length" class="calendar-print-state tw:mt-4 tw:text-tpl-body tw:text-tpl-secondary">此範圍沒有可列印的課程。</div>
        <div v-else-if="!rows.length" class="calendar-print-state tw:mt-4 tw:text-tpl-body tw:text-tpl-secondary">沒有符合篩選的課程。<Button type="button" variant="outline" class="tw:ml-2 tw:h-11" @click="clearFilters">清除篩選</Button></div>
        <section v-else aria-label="課表預覽" tabindex="0" class="calendar-print-preview tw:focus-visible:outline-2 tw:focus-visible:-outline-offset-2 tw:focus-visible:outline-ring">
          <div v-for="sheet in sheets" :key="sheet.page" class="calendar-print-sheet">
            <div class="calendar-print-sheet__header"><strong>{{ branchName || `分校 #${branchId}` }}｜課表核對</strong><span>{{ isDay ? `${range.start} ${summary.days[0]?.weekday || ''}` : `${range.start} ～ ${range.end}` }}｜{{ activeFilterText }}</span><span>內部人工核對用｜生成：{{ new Date().toLocaleString('zh-TW') }}<template v-if="!isDay">｜第 {{ sheet.page }} / {{ sheet.pages }} 頁</template></span></div>
            <section v-if="sheet.kind === 'day'" class="calendar-print-day"><table><thead><tr><th>時間</th><th v-for="col in dayGrid.columns" :key="col">{{ col }}</th></tr></thead><tbody><tr v-for="slot in dayGrid.slots" :key="slot.label"><th>{{ slot.label }}</th><td v-for="(cell, i) in slot.cells" :key="i"><div v-for="row in cell" :key="row.occurrenceKey" class="calendar-print-card"><b>{{ row.startTime }}–{{ row.endTime }}</b> {{ row.studentName }}<small>{{ row.subjectName }}／{{ dayGrid.by === '老師' ? row.roomLabel : row.effectiveTeacherName }}<template v-if="row.statusLabel !== '已排課' || row.markers.length">｜{{ [row.statusLabel !== '已排課' && row.statusLabel, ...row.markers].filter(Boolean).join('、') }}</template></small></div></td></tr></tbody></table></section>
            <section v-else-if="sheet.kind === 'summary'" class="calendar-print-summary"><h3>{{ period === 'week' ? '週總覽' : '月總覽' }}</h3><div class="calendar-print-days"><article v-for="day in summary.days" :key="day.date"><b>{{ day.date }} {{ day.weekday }}</b><span>{{ day.count }} 堂</span><small>{{ day.exceptions.length ? day.exceptions.join('、') : '無異常' }}</small></article></div><p>明細合計：{{ summary.total }} 堂</p></section>
            <section v-else><h3>{{ sheet.date }} {{ sheet.continuation ? '（續）' : '' }}</h3><table><thead><tr><th>日期／星期</th><th>時間</th><th>學生</th><th>科目／班型</th><th>教師</th><th>教室</th><th>狀態／異動</th></tr></thead><tbody><tr v-for="row in sheet.rows" :key="row.occurrenceKey"><td>{{ row.date }} {{ row.weekday }}</td><td>{{ row.startTime }}–{{ row.endTime }}</td><td>{{ row.studentName }}</td><td>{{ row.subjectName }}／{{ row.classTypeLabel }}</td><td>{{ row.effectiveTeacherName }}<span v-if="row.markers.includes('代課')">（代課）</span></td><td>{{ row.roomLabel }}</td><td>{{ row.statusLabel }}<span v-if="row.markers.length">／{{ row.markers.join('、') }}</span></td></tr></tbody></table></section>
            <footer>本課表含學生姓名，僅供校內核對；列印後請妥善保管。</footer>
          </div>
        </section>
      </div>
    </DialogContent>
  </Dialog>
</template>

<style>
/* Preview sheets mimic the printed paper, so their sizes are print sizes, not screen type tokens. */
.calendar-print-dialog__panel { --calendar-print-canvas: white; --calendar-print-ink: color-mix(in srgb, black 88%, white); --calendar-print-muted: color-mix(in srgb, black 65%, white); --calendar-print-border: color-mix(in srgb, black 28%, white); color: var(--calendar-print-ink); }
.calendar-print-preview { margin-top: 18px; min-width: 0; overflow-x: auto; }
.calendar-print-sheet { background: var(--calendar-print-canvas); padding: 18px 0; break-after: page; page-break-after: always; }
.calendar-print-sheet:last-child { break-after: auto; page-break-after: auto; }
.calendar-print-sheet__header { display: grid; gap: 3px; font-size: 12px; margin-bottom: 10px; }
.calendar-print-days { display: grid; grid-template-columns: repeat(7, 1fr); gap: 6px; }
.calendar-print-days article { border: 1px solid var(--calendar-print-border); padding: 7px; min-height: 65px; display: grid; gap: 3px; }
.calendar-print-days span { font-weight: 700; } .calendar-print-days small { color: var(--calendar-print-muted); }
.calendar-print-sheet table { width: 100%; border-collapse: collapse; font-size: 11px; }
.calendar-print-sheet th, .calendar-print-sheet td { border: 1px solid var(--calendar-print-border); padding: 5px; text-align: left; vertical-align: top; }
/* Paper stays paper-wide; a phone scrolls the sheet, not the page, and names never wrap inside a cell. */
.calendar-print-sheet table, .calendar-print-days { min-width: 720px; }
.calendar-print-sheet thead { display: table-header-group; } .calendar-print-sheet tr { break-inside: avoid; page-break-inside: avoid; }
.calendar-print-day table { table-layout: fixed; }
.calendar-print-day tr { break-inside: avoid; }
.calendar-print-day th:first-child { width: 48px; }
.calendar-print-card { border: 1px solid var(--calendar-print-border); border-radius: var(--ds-radius-sm); padding: 2px 4px; margin-bottom: 3px; line-height: 1.3; break-inside: avoid; }
.calendar-print-card small { display: block; color: var(--calendar-print-muted); }
.calendar-print-sheet footer { margin-top: 12px; font-size: 11px; color: var(--calendar-print-muted); }
/* In the utilities layer on purpose: the Tailwind utilities on the dialog are !important and layered, so an unlayered !important rule would lose. */
@layer utilities {
@media print {
  body.calendar-print-active > *:not([data-calendar-print-dialog]) { display: none !important; }
  body.calendar-print-active { overflow: visible !important; height: auto !important; padding-right: 0 !important; margin-right: 0 !important; }
  body.calendar-print-active [data-calendar-print-dialog] { position: static !important; inset: auto !important; transform: none !important; translate: none !important; animation: none !important; max-width: none !important; max-height: none !important; width: auto !important; overflow: visible !important; border: 0 !important; border-radius: 0 !important; box-shadow: none !important; padding: 0 !important; background: white !important; display: block !important; }
  body.calendar-print-active .calendar-print-dialog__panel { padding: 0 !important; }
  body.calendar-print-active .calendar-print-preview { overflow: visible !important; }
  body.calendar-print-active .calendar-print-sheet table, body.calendar-print-active .calendar-print-days { min-width: 0 !important; }
  body.calendar-print-active .calendar-print-controls, body.calendar-print-active .calendar-print-toolbar, body.calendar-print-active .calendar-print-state { display: none !important; }
}
}
</style>
