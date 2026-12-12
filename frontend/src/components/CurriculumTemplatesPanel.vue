<template>
  <div class="ctp tw:flex tw:flex-col tw:gap-4">
    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
      <select v-model="filters.subject" aria-label="科目" :class="selectClass" @change="load">
        <option value="">全部科目</option>
        <option v-for="s in SUBJECTS" :key="s.value" :value="s.value">{{ s.label }}</option>
      </select>
      <select v-model="filters.grade" aria-label="年級" :class="selectClass" @change="load">
        <option value="">全部年級</option>
        <option v-for="g in GRADES" :key="g.value" :value="g.value">{{ g.label }}</option>
      </select>
      <select v-model="filters.status" aria-label="狀態" :class="selectClass" @change="load">
        <option value="">草稿與使用中</option>
        <option value="draft">草稿</option>
        <option value="active">使用中</option>
        <option value="archived">已封存</option>
      </select>
      <Button v-if="isDirector" :class="[control.page, 'tw:max-md:w-full', 'tw:md:ml-auto']" :disabled="saving" @click="startCreate">新增範本</Button>
    </div>
    <Alert v-if="error" tone="danger">{{ error }}</Alert>

    <SectionCard v-if="editor" class="ctp-editor" :title="editor.id ? (isDirector ? '編輯範本' : '範本內容') : '新增範本'">
      <fieldset :disabled="saving" class="tw:m-0 tw:flex tw:min-w-0 tw:flex-col tw:gap-4 tw:border-0 tw:px-4 tw:pb-4 tw:md:px-5">
        <div v-if="isDirector && !editor.id && catalogOptions.length" class="tw:flex tw:items-end tw:gap-3 tw:max-md:flex-col tw:max-md:items-stretch">
          <label :class="fieldLabel" class="tw:min-w-0 tw:flex-1">出版社目錄（選填）
            <select v-model="catalogKey" aria-label="從出版社目錄帶入" :class="selectField">
              <option value="">請選擇</option>
              <option v-for="c in catalogOptions" :key="c.key" :value="c.key">{{ c.label }}</option>
            </select>
          </label>
          <Button variant="outline" :class="control.page" :disabled="!catalogKey" @click="applyCatalog">帶入</Button>
        </div>
        <div class="tw:grid tw:grid-cols-1 tw:gap-3 tw:md:grid-cols-2">
          <label :class="fieldLabel">範本名稱
            <Input v-model.trim="editor.title" maxlength="120" :disabled="!isDirector" :class="field" placeholder="例如：七年級上學期數學" />
          </label>
          <label :class="fieldLabel">出版社（選填）
            <Input v-model.trim="editor.publisher" maxlength="40" :disabled="!isDirector" :class="field" />
          </label>
          <label :class="fieldLabel">科目
            <select v-model="editor.subject" :disabled="!isDirector || !!editor.id" :class="selectField">
              <option v-for="s in SUBJECTS" :key="s.value" :value="s.value">{{ s.label }}</option>
            </select>
          </label>
          <label :class="fieldLabel">年級
            <select v-model="editor.grade" :disabled="!isDirector || !!editor.id" :class="selectField">
              <option v-for="g in GRADES" :key="g.value" :value="g.value">{{ g.label }}</option>
            </select>
          </label>
          <label :class="fieldLabel">狀態
            <select v-model="editor.status" :disabled="!isDirector" :class="selectField">
              <option value="draft">草稿</option>
              <option value="active">使用中</option>
              <option value="archived" :disabled="!editor.id">已封存</option>
            </select>
          </label>
        </div>

        <div class="tw:flex tw:flex-col tw:gap-3">
          <h4 class="tw:m-0 tw:text-tpl-body tw:font-bold">單元<span class="tw:font-normal tw:text-tpl-secondary">（由上到下就是上課順序）</span></h4>
          <p v-if="isDirector && unitsReadOnly" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">已封存的範本不能改單元；要改請先把狀態改回草稿或使用中。</p>
          <p v-if="!editor.units.length" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">還沒有單元。</p>
          <ol v-if="editor.units.length" class="tw:m-0 tw:list-none tw:p-0">
            <li v-for="(u, i) in editor.units" :key="u.uid" class="ctp-unit tw:grid tw:grid-cols-[2rem_minmax(0,1fr)] tw:items-start tw:gap-x-2 tw:gap-y-2 tw:border-t tw:border-border tw:py-3">
              <span class="tw:flex tw:h-11 tw:items-center tw:text-tpl-caption tw:font-semibold tw:tabular-nums tw:text-tpl-secondary">{{ i + 1 }}</span>
              <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
                <Input v-model.trim="u.title" maxlength="120" :disabled="unitsReadOnly" :aria-label="`單元 ${i + 1} 名稱`" :class="field" placeholder="單元名稱" />
                <Input v-model.trim="u.note" maxlength="255" :disabled="unitsReadOnly" :aria-label="`單元 ${i + 1} 備註`" :class="field" placeholder="備註（選填）" />
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                  <select v-model="u.exam_sequence" :disabled="unitsReadOnly" :aria-label="`單元 ${i + 1} 對應段考`" :class="selectClass">
                    <option :value="null">不對應段考</option>
                    <option v-for="e in EXAMS" :key="e.seq" :value="e.seq">{{ e.label }}</option>
                  </select>
                  <template v-if="!unitsReadOnly">
                    <Button variant="outline" :class="control.row" :disabled="i === 0" :aria-label="`單元 ${i + 1} 上移`" @click="move(i, -1)">上移</Button>
                    <Button variant="outline" :class="control.row" :disabled="i === editor.units.length - 1" :aria-label="`單元 ${i + 1} 下移`" @click="move(i, 1)">下移</Button>
                    <Button variant="ghost" :class="control.row" :aria-label="`移除單元 ${i + 1}`" @click="confirm = { kind: 'unit', index: i, name: u.title || `單元 ${i + 1}` }">移除</Button>
                  </template>
                </div>
              </div>
            </li>
          </ol>
          <div v-if="!unitsReadOnly"><Button variant="outline" :class="control.row" @click="addUnit">加單元</Button></div>
        </div>

        <Alert v-if="formError" tone="danger">{{ formError }}</Alert>
        <div class="tw:flex tw:justify-end tw:gap-2 tw:max-md:flex-col">
          <Button variant="ghost" :class="control.page" :disabled="saving" @click="closeEditor">{{ isDirector ? '取消' : '關閉' }}</Button>
          <Button v-if="isDirector" :class="control.page" :disabled="saving" @click="save">儲存</Button>
        </div>
      </fieldset>
    </SectionCard>

    <SectionCard title="教材範本" :count="loading ? null : templates.length">
      <div v-if="loading" class="tw:flex tw:flex-col tw:gap-2 tw:px-4 tw:pb-4 tw:md:px-5" aria-busy="true">
        <Skeleton v-for="n in 3" :key="n" class="tw:h-18 tw:w-full tw:motion-reduce:animate-none" />
      </div>
      <div v-else-if="!error && !templates.length" class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:py-10 tw:text-center">
        <BookOpen :size="32" :stroke-width="1.5" class="tw:text-tpl-secondary" aria-hidden="true" />
        <p class="tw:m-0 tw:font-semibold">還沒有教材範本。</p>
        <p v-if="isDirector" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">按「新增範本」建立第一份。</p>
      </div>
      <ul v-else class="tw:m-0 tw:list-none tw:p-0">
        <li v-for="t in templates" :key="t.id" class="ctp-card tw:flex tw:min-h-18 tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-2 tw:border-t tw:border-border tw:px-4 tw:py-3 tw:md:px-5">
          <div class="tw:min-w-0 tw:flex-1 tw:basis-64">
            <p class="ctp-title tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-balance">{{ t.title }}</p>
            <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">
              <span class="tw:inline-block tw:whitespace-nowrap">{{ subjectLabel(t.subject) }}</span>・<span class="tw:inline-block tw:whitespace-nowrap">{{ gradeLabel(t.grade) }}</span>・<span class="tw:inline-block tw:whitespace-nowrap">{{ t.publisher || '未填出版社' }}</span>・<span class="tw:inline-block tw:whitespace-nowrap tw:tabular-nums">{{ t.units_count }} 個單元</span>
            </p>
          </div>
          <StatusBadge :tone="STATUS_TONES[t.status] || 'neutral'">{{ STATUS_LABELS[t.status] }}</StatusBadge>
          <div class="tw:flex tw:items-center tw:gap-2 tw:max-md:w-full">
            <button type="button" :class="[rowAction.secondary, 'tw:max-md:flex-1', 'tw:disabled:opacity-50']" :disabled="saving" @click="openEditor(t)">{{ isDirector ? '編輯' : '查看' }}</button>
            <button v-if="isDirector && t.status !== 'archived'" type="button" :class="[rowAction.secondary, 'tw:max-md:flex-1', 'tw:disabled:opacity-50']" :disabled="saving" @click="confirm = { kind: 'archive', template: t, name: t.title }">封存</button>
          </div>
        </li>
      </ul>
    </SectionCard>

    <ConfirmDialog
      :open="!!confirm"
      :title="dialog.title"
      :description="dialog.description"
      :confirm-label="dialog.action"
      destructive
      @update:open="closeConfirm"
      @confirm="runConfirm"
    />
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { BookOpen } from 'lucide-vue-next';
import { Alert } from './ui/alert';
import { Button } from './ui/button';
import { Input } from './ui/input';
import { SectionCard, StatusBadge, control, rowAction } from './ui/page';
import { GRADES, SUBJECTS } from '../lib/constants';
import { catalogFor, catalogUnits } from '../lib/curriculumCatalog';
import ConfirmDialog from './app-overlay/ConfirmDialog.vue';
import { Skeleton } from './ui/skeleton';
import { authedFetch } from '../lib/authedFetch';

const props = defineProps({
  branchId: { type: [Number, String], required: true },
  isDirector: { type: Boolean, default: false },
});

// Same control shapes as 各校段考日期 (SchoolExamPeriodsPanel): 48px pill selects, 44px fields.
const selectClass = 'tw:h-12 tw:w-auto tw:min-w-0 tw:rounded-full tw:border tw:bg-background tw:px-4 tw:text-tpl-body tw:max-md:flex-1 tw:max-md:basis-36';
const selectField = 'tw:h-11 tw:w-full tw:min-w-0 tw:rounded-xl tw:border tw:bg-background tw:px-3 tw:text-tpl-body';
const field = 'tw:h-11 tw:text-[length:var(--tpl-text-body)] tw:md:text-[length:var(--tpl-text-body)]';
const fieldLabel = 'tw:flex tw:min-w-0 tw:flex-col tw:gap-1 tw:text-tpl-caption tw:font-medium tw:text-tpl-secondary';
const EXAMS = [
  { seq: 1, label: '段考一' },
  { seq: 2, label: '段考二' },
  { seq: 3, label: '期末' },
];
const STATUS_LABELS = { draft: '草稿', active: '使用中', archived: '已封存' };
const STATUS_TONES = { draft: 'warning', active: 'success', archived: 'neutral' };
const subjectLabel = (v) => SUBJECTS.find((s) => s.value === v)?.label || v;
const gradeLabel = (v) => GRADES.find((g) => g.value === v)?.label.replace(/\s*\(.*\)$/, '') || v;

const filters = reactive({ subject: '', grade: '', status: '' });
const loading = ref(false);
const error = ref('');
const templates = ref([]);
const editor = ref(null);
const formError = ref('');
const saving = ref(false);
const confirm = ref(null);
const dialog = computed(() => {
  const c = confirm.value;
  if (c?.kind === 'catalog') return {
    title: '取代目前的範本內容？', action: '取代',
    description: `帶入「${c.name}」會取代名稱、出版社和所有單元，包含已填的段考設定。`,
  };
  if (c?.kind === 'archive') return {
    title: '封存這份範本？', action: '封存',
    description: `封存「${c.name}」後，預設清單不再顯示，可以在「已封存」找回。`,
  };
  return { title: '移除這個單元？', action: '移除', description: `「${c?.name}」要按「儲存」才會真的移除。` };
});
// Units cannot change while a template is archived (the API refuses it).
const unitsReadOnly = computed(() => !props.isDirector || (!!editor.value?.archivedAtOpen && editor.value.status === 'archived'));
let uid = 0;
const newUnit = (u = {}) => ({ uid: ++uid, title: u.title || '', exam_sequence: u.exam_sequence ?? null, note: u.note || '' });

async function api(path, options = {}) {
  const res = await authedFetch(`/api/v1${path}`, {
    ...options,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
  });
  const body = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(res.status === 403 ? '你沒有這間分校範本庫的權限' : body.message || `HTTP ${res.status}`);
  }
  return body;
}

let loadSeq = 0;
async function load() {
  const my = ++loadSeq;
  loading.value = true;
  error.value = '';
  const qs = new URLSearchParams({ campus_id: String(props.branchId) });
  for (const [k, v] of Object.entries(filters)) if (v) qs.set(k, v);
  try {
    const res = await api(`/curriculum-templates?${qs}`);
    if (my === loadSeq) templates.value = res.data || [];
  } catch (e) {
    if (my === loadSeq) {
      templates.value = [];
      error.value = e.message || '載入失敗';
    }
  } finally {
    if (my === loadSeq) loading.value = false;
  }
}

function closeEditor() {
  openSeq += 1; // a pending detail load must not reopen the editor
  editor.value = null;
}

function startCreate() {
  openSeq += 1;
  formError.value = '';
  catalogKey.value = '';
  editor.value = {
    id: null, title: '', publisher: '', status: 'draft', units: [],
    subject: filters.subject || SUBJECTS[0].value, grade: filters.grade || GRADES[0].value,
  };
}

// Publisher tables of contents for the subject and grade being created; picking one only fills the form.
const catalogOptions = computed(() => (editor.value ? catalogFor(editor.value.subject, editor.value.grade) : []));
const catalogKey = ref('');
watch(catalogOptions, () => {
  catalogKey.value = '';
  if (confirm.value?.kind === 'catalog') confirm.value = null;
});

function applyCatalog() {
  const c = catalogOptions.value.find((x) => x.key === catalogKey.value);
  const e = editor.value;
  if (!c || !e || e.id || !props.isDirector || saving.value) return;
  if (e.title.trim() || e.publisher.trim() || e.units.length) {
    confirm.value = { kind: 'catalog', name: c.label, key: c.key };
    return;
  }
  fillCatalog(c);
}

function fillCatalog(c) {
  editor.value.title = c.label;
  editor.value.publisher = c.publisher;
  editor.value.units = catalogUnits(c).map(newUnit);
}

let openSeq = 0; // a newer open, create or branch switch invalidates a pending detail load
async function openEditor(t) {
  const my = ++openSeq;
  formError.value = '';
  error.value = '';
  try {
    const { data } = await api(`/curriculum-templates/${t.id}`);
    if (my !== openSeq) return;
    editor.value = {
      id: data.id, title: data.title, publisher: data.publisher || '', status: data.status,
      subject: data.subject, grade: data.grade, archivedAtOpen: data.status === 'archived', units: (data.units || []).map(newUnit),
    };
  } catch (e) {
    if (my === openSeq) error.value = e.message || '載入失敗';
  }
}

function addUnit() {
  editor.value.units.push(newUnit());
}

function move(i, delta) {
  const list = editor.value.units;
  const j = i + delta;
  if (j < 0 || j >= list.length) return;
  [list[i], list[j]] = [list[j], list[i]];
}

async function save() {
  const e = editor.value;
  if (!e || saving.value) return;
  formError.value = '';
  // The shared Input does not apply v-model.trim, so trim here before validating and sending.
  e.title = (e.title || '').trim();
  e.publisher = (e.publisher || '').trim();
  for (const u of e.units) { u.title = (u.title || '').trim(); u.note = (u.note || '').trim(); }
  if (!e.title) {
    formError.value = '請填範本名稱';
    return;
  }
  if (e.units.some((u) => !u.title)) {
    formError.value = '單元名稱不能空白';
    return;
  }
  saving.value = true;
  try {
    const meta = { title: e.title, publisher: e.publisher || null, status: e.status };
    let id = e.id;
    const units = e.units.map((u) => ({ title: u.title, note: u.note || null, exam_sequence: u.exam_sequence }));
    const putUnits = () => api(`/curriculum-templates/${id}/units`, { method: 'PUT', body: JSON.stringify({ units }) });
    const patch = () => api(`/curriculum-templates/${id}`, { method: 'PATCH', body: JSON.stringify(meta) });
    if (id && e.status === 'archived') {
      // Archive last (units are refused once archived); an already-archived template only gets its meta saved.
      if (!e.archivedAtOpen) await putUnits();
      await patch();
    } else if (id) {
      await patch();
      await putUnits();
    } else {
      const res = await api('/curriculum-templates', {
        method: 'POST',
        body: JSON.stringify({ ...meta, campus_id: Number(props.branchId), subject: e.subject, grade: e.grade }),
      });
      id = res.data.id;
      e.id = id; // a retry after a failed units save must not create a second template
      await putUnits();
    }
    if (editor.value === e) editor.value = null; // only close the editor that started this save
    await load();
  } catch (err) {
    formError.value = err.message || '儲存失敗';
  } finally {
    saving.value = false;
  }
}

// The Action button closes the dialog and fires confirm in one click; clear after the click so runConfirm still sees it.
function closeConfirm(open) {
  if (!open) queueMicrotask(() => { confirm.value = null; });
}

function runConfirm() {
  const c = confirm.value;
  confirm.value = null;
  if (!c) return; // already closed
  if (c.kind === 'catalog') {
    const entry = catalogOptions.value.find((x) => x.key === c.key);
    if (entry && !editor.value.id && props.isDirector && !saving.value) fillCatalog(entry);
    return;
  }
  if (c.kind === 'unit') editor.value?.units.splice(c.index, 1);
  else archive(c.template);
}

async function archive(t) {
  error.value = '';
  try {
    await api(`/curriculum-templates/${t.id}/archive`, { method: 'POST' });
    if (editor.value?.id === t.id) editor.value = null;
    await load();
  } catch (e) {
    error.value = e.message || '封存失敗';
  }
}

onMounted(load);
watch(() => props.branchId, () => {
  confirm.value = null;
  openSeq += 1;
  editor.value = null;
  templates.value = []; // old-campus cards must never stay clickable; load() shows the skeleton
  load();
});
</script>

