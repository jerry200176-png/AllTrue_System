<template>
  <Button type="button" :class="control.row" @click="openSheet">線上填寫核對表</Button>
  <FormDialog
    :open="open" title="缺卡工時核對表" :description="description" submit-label="儲存新版" cancel-label="關閉"
    :dirty="dirty" :loading="saving" :submit-disabled="!canSave" @submit="save" @update:open="!$event && close()"
  >
    <div class="tw:grid tw:min-w-0 tw:gap-4">
      <div v-if="staff.length" class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="work-sheet-staff">員工</Label>
        <select
          id="work-sheet-staff" v-model.number="employee" :disabled="busy || dirty || !!preview || withdrawPrompt"
          class="tw:min-h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3"
          @change="loadEmployee"
        >
          <option disabled value="">選擇本分校員工</option>
          <option v-for="person in staff" :key="person.teacher_id" :value="person.teacher_id">
            {{ person.label }}{{ person.version ? ' · 共 ' + person.version + ' 版' : '' }}
          </option>
        </select>
      </div>
      <p v-else-if="!busy && !error" role="status" class="tw:flex tw:items-center tw:gap-2">
        <Users aria-hidden="true" class="tw:size-5 tw:shrink-0" />
        目前沒有可選的員工。請確認分校與員工名單。
      </p>
      <p v-if="reading" role="status" class="tw:flex tw:items-center tw:gap-2">
        <Loader2 aria-hidden="true" class="tw:size-4 tw:motion-safe:animate-spin" />
        正在讀取核對表…
      </p>
      <div v-if="error || (conflict && !preview)" ref="warning" role="alert" tabindex="-1" class="tw:grid tw:justify-items-start tw:gap-2 tw:text-[var(--ds-danger-text)]">
        <p v-if="error">{{ error }}</p>
        <template v-if="conflict && !preview && !selectionExpired">
          <p>已有其他人儲存第 {{ conflict }} 版。草稿只保留在這個視窗。請先核對新版並記下需要的內容，再關閉重開。</p>
          <Button type="button" variant="outline" :class="control.row" :disabled="busy" @click="inspect(conflict)">查看新版</Button>
        </template>
        <Button v-if="error && !ready" type="button" variant="outline" :class="control.row" :disabled="busy" @click="retry">重新載入</Button>
      </div>

      <template v-if="ready">
        <div class="tw:grid tw:min-w-0 tw:gap-2">
          <p v-if="shown" ref="revision" role="status" tabindex="-1" class="tw:wrap-anywhere tw:tabular-nums">
            <strong>{{ preview?.directorHistory ? '主任帳號舊表 · 唯讀 · ' : preview ? '唯讀 · ' : saved && !dirty ? '已儲存' : '' }}第 {{ shown.version }} 版{{ shown.withdrawn ? ' · 已撤回' : '' }}</strong>
            <span class="tw:text-tpl-secondary"> · {{ shown.saved_by || '經辦人員' }} · {{ shown.saved_at }}</span>
          </p>
          <p v-else class="tw:text-tpl-secondary">填寫缺卡當天的實際時間。一天有兩段班，可新增時段。</p>
          <p v-if="shown?.withdrawn && (preview || (!conflict && !selectionExpired))" class="tw:text-tpl-secondary">{{ preview ? '此版本沒有時段。' : '本月核對表已撤回。可查看前一版，或重新填寫後儲存。' }}</p>
          <div v-if="!selectionExpired && (preview || shown?.version > 1 || hasHistory)" class="tw:flex tw:flex-wrap tw:gap-2">
            <Button v-if="!preview && hasHistory" type="button" variant="outline" :class="control.row" :disabled="busy" @click="inspect(null, true)">查看主任帳號舊表</Button>
            <Button v-if="shown?.version > 1" type="button" variant="outline" :class="control.row" :disabled="busy" @click="inspect(shown.version - 1, preview?.directorHistory)">查看前一版</Button>
            <Button v-if="preview && (preview.directorHistory ? shown.version < preview.last : shown.version + 1 < latest)" type="button" variant="outline" :class="control.row" :disabled="busy" @click="inspect(shown.version + 1, preview.directorHistory)">查看下一版</Button>
            <Button v-if="preview" type="button" variant="outline" :class="control.row" :disabled="busy" @click="back">回到編輯</Button>
          </div>
        </div>
        <fieldset v-for="(row, i) in (preview?.entries || draft)" :key="(preview?.version ?? 'edit') + '-' + i"
          class="tw:m-0 tw:grid tw:min-w-0 tw:gap-3 tw:border-0 tw:border-t tw:border-solid tw:border-border tw:p-0 tw:pt-3"
        >
          <legend class="tw:pr-2 tw:font-semibold">時段 {{ i + 1 }}</legend>
          <div class="tw:grid tw:min-w-0 tw:grid-cols-2 tw:gap-3 tw:sm:grid-cols-[1.4fr_1fr_1fr]">
            <div class="tw:col-span-2 tw:grid tw:min-w-0 tw:gap-1 tw:sm:col-span-1">
              <Label :for="'work-date-' + i">日期</Label>
              <Input :id="'work-date-' + i" v-model="row.date" :readonly="locked" :min="month + '-01'" :max="monthEnd" type="date" required class="tw:min-h-11 tw:tabular-nums" />
            </div>
            <div v-for="(label, field) in times" :key="field" class="tw:grid tw:min-w-0 tw:gap-1">
              <Label :for="'work-' + field + '-' + i">{{ label }}</Label>
              <Input :id="'work-' + field + '-' + i" v-model="row[field]" :readonly="locked" type="time" required class="tw:min-h-11 tw:tabular-nums" />
            </div>
          </div>
          <div v-for="(label, field) in notes" :key="field" class="tw:grid tw:min-w-0 tw:gap-1">
            <Label :for="'work-' + field + '-' + i">{{ label }}</Label>
            <Textarea :id="'work-' + field + '-' + i" v-model="row[field]" :readonly="locked" :required="field === 'reason'"
              rows="2" maxlength="500" class="tw:min-h-14 tw:resize-y" />
          </div>
          <Button v-if="!preview && !selectionExpired && draft.length > 1" type="button" :disabled="busy" variant="ghost" :class="[control.row, 'tw:justify-self-end']" @click="draft.splice(i, 1)">移除時段 {{ i + 1 }}</Button>
        </fieldset>
        <Button v-if="!preview && !selectionExpired && draft.length < 124" type="button" variant="outline" :disabled="busy" :class="control.row" @click="add">新增時段</Button>
        <Button v-if="canWithdraw" type="button" variant="ghost" :class="control.row" @click="withdrawPrompt = true">撤回本月核對表</Button>
      </template>
    </div>
  </FormDialog>
  <ConfirmDialog
    v-model:open="withdrawPrompt" title="撤回這份核對表？"
    :description="withdrawalText" confirm-label="確認撤回" :loading="saving" @confirm="withdraw"
  />
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Loader2, Users } from '@lucide/vue';
import { authedFetch, getAccessToken } from '../lib/authedFetch.js';
import { captureRequestScope } from '../lib/requestScope.js';
import { ConfirmDialog, FormDialog } from './app-overlay';
import { Button } from './ui/button';
import { Input } from './ui/input';
import { Label } from './ui/label';
import { control } from './ui/page/tones.js';
import { Textarea } from './ui/textarea';

const props = defineProps({ campusId: { type: [String, Number], required: true }, month: { type: String, required: true } });
const times = { start: '上班', end: '下班' };
const notes = { reason: '缺卡原因', note: '行政核對備註（選填）' };
const warning = ref(null);
const revision = ref(null);
const empty = () => ({ date: '', start: '', end: '', reason: '', note: '' });
const open = ref(false);
const campus = ref('');
const staff = ref([]);
const employee = ref('');
const reading = ref(false);
const saving = ref(false);
const error = ref('');
const selectionExpired = ref(false);
const saved = ref(false);
const conflict = ref(0);
const withdrawPrompt = ref(false);
const ready = ref(false);
const original = ref(null);
const preview = ref(null);
const draft = ref([]);
const selected = computed(() => staff.value.find(person => person.teacher_id === employee.value));
const hasHistory = computed(() => selected.value?.has_director_history === true);
const shown = computed(() => preview.value || original.value);
const latest = computed(() => conflict.value || original.value?.version || 0);
const busy = computed(() => reading.value || saving.value);
const locked = computed(() => !!preview.value || busy.value || selectionExpired.value);
const baseline = computed(() => original.value?.entries.length ? original.value.entries : [empty()]);
const dirty = computed(() => ready.value && JSON.stringify(draft.value) !== JSON.stringify(baseline.value));
const canWithdraw = computed(() => !!original.value?.entries.length && !dirty.value && !locked.value && !conflict.value);
const withdrawalText = computed(() => {
  const name = selected.value?.label;
  return `${campus.value} · ${props.month} · ${name}。第 ${latest.value} 版會保留。另存一版標為已撤回，不會更動打卡或薪資。`;
});
const canSave = computed(() => dirty.value && !locked.value && !conflict.value);
const description = computed(() => [campus.value, props.month, '只供核對，不會更動打卡或薪資。'].filter(Boolean).join(' · '));
const monthEnd = computed(() => {
  const [year, month] = props.month.split('-').map(Number);
  return props.month + '-' + new Date(Date.UTC(year, month, 0)).getUTCDate();
});

// The save button stays visible on small screens even when the status is above the fold.
watch([error, conflict, saved, preview], () => {
  if (warning.value) warning.value.focus();
  else if (saved.value || preview.value) revision.value?.focus();
}, { flush: 'post' });

const url = '/api/v1/teacher-attendance/work-sheets';
const monthScope = () => ({ campus_id: Number(props.campusId), year_month: props.month });
const target = () => ({ ...monthScope(), teacher_id: employee.value });
let visit = 0;
let sameScope = () => false;
function resetEmployee() {
  ready.value = saved.value = withdrawPrompt.value = selectionExpired.value = false;
  original.value = preview.value = null;
  draft.value = [];
  conflict.value = 0;
  error.value = '';
}

function close() {
  visit++;
  open.value = reading.value = saving.value = false;
  staff.value = [];
  campus.value = employee.value = '';
  resetEmployee();
}
onBeforeUnmount(close);

function loginExpired() {
  selectionExpired.value = ready.value;
  preview.value = null;
  error.value = dirty.value
    ? '登入已失效。草稿只保留在這個視窗，請先記下內容再重新登入。'
    : '登入已失效。請重新登入後再開啟核對表。';
}

// The parent keys this component by campus, account, role and month. Also
// check the tab's session before sending and again after each async read.
async function request(path, payload, accept) {
  if (busy.value || !open.value) return;
  const here = visit;
  const current = () => here === visit && sameScope();
  const loading = payload ? saving : reading;
  loading.value = true;
  error.value = '';
  try {
    const token = await getAccessToken();
    if (!current()) return;
    if (!token) return loginExpired();
    const response = await authedFetch(url + path, {
      cache: 'no-store',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      ...(payload ? { method: 'POST', body: JSON.stringify(payload) } : {}),
    }, token, current);
    if (!current()) return;
    if (response.status === 401) return loginExpired();
    if (payload && (response.status === 403 || response.status === 404)) {
      selectionExpired.value = true;
      error.value = '這次沒有儲存。請先記下畫面上的內容，關閉核對表後確認分校，再重新選擇員工。';
      return;
    }
    const data = await response.json();
    if (!current()) return;
    if (payload && response.status === 409 && Number.isInteger(data.latest_version) && data.latest_version > 0) {
      selected.value.version = data.latest_version;
      conflict.value = data.latest_version;
      return;
    }
    if (!response.ok || data.campus_id !== Number(props.campusId) || data.year_month !== props.month) throw new Error();
    accept(data);
  } catch {
    if (current()) error.value = payload
      ? '無法確認是否已儲存。內容仍在，請核對後重試。'
      : '無法讀取核對表，請稍後再試。';
  } finally {
    if (here === visit) {
      loading.value = false;
      if (!sameScope()) close();
    }
  }
}

function openSheet() {
  sameScope = captureRequestScope();
  open.value = true;
  request('/staff?' + new URLSearchParams(monthScope()), null, data => {
    if (!Array.isArray(data.staff)) throw new Error();
    campus.value = data.campus_name;
    // Use only the existing roster key to tell namesakes apart.
    const names = data.staff.map(person => person.name?.trim() || '');
    const counts = new Map();
    for (const name of names) counts.set(name, (counts.get(name) || 0) + 1);
    staff.value = data.staff.map((person, i) => ({
      ...person,
      label: names[i] && counts.get(names[i]) === 1
        ? names[i] : (names[i] || '未填姓名') + ' · 系統編號 ' + person.teacher_id,
    }));
  });
}

function check(data, version, directorHistory = false) {
  if ((data.director_history === true) !== directorHistory || !data.sheet || data.teacher_id !== employee.value || !Number.isInteger(data.latest_version)
    || data.sheet?.version !== version || version < 1 || data.latest_version < version
    || !Array.isArray(data.sheet.entries)
    || (data.sheet.entries.length === 0) !== (data.sheet.withdrawn === true)) throw new Error();
}

function edit(data) {
  const person = selected.value;
  const blank = data.sheet === null && data.latest_version === 0 && data.teacher_id === employee.value;
  if (!blank || saving.value) check(data, data.latest_version);
  person.version = data.latest_version;
  original.value = data.sheet;
  draft.value = baseline.value.map(row => ({ ...row }));
  ready.value = true;
}

function loadEmployee() {
  resetEmployee();
  request('?' + new URLSearchParams(target()), null, edit);
}

function retry() {
  if (employee.value) loadEmployee();
  else openSheet();
}

function inspect(version, directorHistory = false) {
  const query = new URLSearchParams(target());
  if (version !== null) query.set('version', version);
  if (directorHistory) query.set('director_history', 1);
  request('?' + query, null, data => {
    check(data, version ?? data.latest_version, directorHistory);
    preview.value = { ...data.sheet, directorHistory, last: data.latest_version };
    if (directorHistory) return;
    selected.value.version = data.latest_version;
    if (data.latest_version > latest.value) conflict.value = data.latest_version;
  });
}

function back() {
  preview.value = null;
  error.value = '';
}

async function add() {
  draft.value.push(empty());
  await nextTick();
  document.getElementById('work-date-' + (draft.value.length - 1))?.focus();
}

function validate(entries) {
  const sorted = [...entries].sort((a, b) => (a.date + a.start).localeCompare(b.date + b.start));
  for (const [i, row] of sorted.entries()) {
    if (!row.date || !row.start || !row.end || !row.reason) return '請填日期、上下班時間和缺卡原因。';
    if (!row.date.startsWith(props.month + '-')) return '請選擇本月內的日期。';
    if (row.start >= row.end) return '下班時間要晚於當天的上班時間。';
    if (i && sorted[i - 1].date === row.date && sorted[i - 1].end > row.start) return '同一天的時段不可重疊。';
  }
  return '';
}

function save() {
  if (!canSave.value) return;
  saved.value = false;
  const entries = draft.value.map(row => ({ ...row, reason: row.reason.trim(), note: row.note.trim() }));
  error.value = validate(entries);
  if (error.value) return;
  submit({ entries });
}

function withdraw() {
  withdrawPrompt.value = false;
  if (!canWithdraw.value) return;
  saved.value = false;
  submit({ entries: [], withdraw: true });
}

function submit(change) {
  request('', { ...target(), base_version: latest.value, ...change }, data => {
    edit(data);
    saved.value = true;
  });
}
</script>
