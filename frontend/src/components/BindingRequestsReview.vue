<script setup>
// PB-06 (#1442): parents' own binding requests. Clear ones can be approved together; the rest one at a time.
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { fetchBindingRequests, findStudentsByName, reviewBindingRequests } from '../lib/bindingsApi';
import { GRADES } from '../lib/constants.js';
import { Alert } from './ui/alert';
import {
  AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from './ui/alert-dialog';
import { Button } from './ui/button';
import { Checkbox } from './ui/checkbox';
import { control, SectionCard, SelectionBar, StatusBadge } from './ui/page';

const props = defineProps({ campusId: { type: Number, default: null } });
const emit = defineEmits(['approved']);

const BATCH_MAX = 50; // the server's own limit (BindingRequestService::REVIEW_CAP)
const RELATION = { mother: '媽媽', father: '爸爸', other: '其他家人' };
const CHECK = {
  phone_match: ['手機相符', 'success'],
  phone_new: ['還沒登記過手機', 'neutral'],
  phone_differs: ['手機和登記的不同', 'warning'],
  phone_shared: ['手機登記在別的學生', 'warning'],
  has_parent: ['已有其他家長綁定', 'warning'],
  same_name: ['有同名學生', 'warning'],
  not_found: ['找不到這位學生', 'warning'],
  removed_before: ['分校曾解除過這個 LINE', 'danger'],
  confirm_person: ['請先核對身分', 'danger'], // the server does not say why
};
const ASK_AGAIN = ['removed_before', 'confirm_person'];
const check = (row) => CHECK[row.check] || ['需要確認', 'warning'];
const field = 'tw:block tw:min-h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2.5 tw:text-tpl-body tw:text-foreground';

const rows = ref([]);
const loadError = ref(false);
const picked = ref(new Set());
const dialog = ref(null); // { batch: [rows] } or { row }
const studentId = ref('');
const found = ref(null);
const search = ref('');
const saving = ref(false);
const notice = ref(null); // { tone, text }
let seq = 0;
let searchSeq = 0;
onBeforeUnmount(() => { seq += 1; });

const ready = computed(() => rows.value.filter((r) => r.ready));
const clear = computed(() => ready.value.filter((r) => r.check === 'phone_match'));
const chosen = computed(() => ready.value.filter((r) => picked.value.has(r.id)));
const full = computed(() => chosen.value.length >= BATCH_MAX);
const options = computed(() => found.value ?? dialog.value?.row?.candidates ?? []);
const phone = (p) => String(p || '').replace(/^(\d{4})(\d{3})(\d{3})$/, '$1-$2-$3');
const about = (s) => [s.school, s.grade_id ? GRADES[s.grade_id - 1]?.label.replace(/ \(.*/, '') : ''].filter(Boolean).join('｜');

async function load() {
  const mine = ++seq;
  if (props.campusId == null) {
    rows.value = [];
    return;
  }
  try {
    const body = await fetchBindingRequests(props.campusId);
    if (mine !== seq) return;
    rows.value = body.data;
    loadError.value = false;
  } catch {
    if (mine !== seq) return;
    rows.value = [];
    loadError.value = true;
  }
  picked.value = new Set([...picked.value].filter((id) => rows.value.some((r) => r.id === id && r.ready)));
}

function toggle(id, on) {
  const next = new Set(picked.value);
  if (!on) next.delete(id);
  else if (!full.value) next.add(id);
  picked.value = next;
}
const pickAll = () => { picked.value = new Set(clear.value.slice(0, BATCH_MAX).map((r) => r.id)); };

function open(row) {
  found.value = null;
  search.value = '';
  studentId.value = row.candidates.length === 1 && !ASK_AGAIN.includes(row.check) ? row.candidates[0].id : '';
  dialog.value = { row };
}

async function find() {
  const target = dialog.value;
  const mine = ++searchSeq;
  const name = search.value.trim();
  if (!name) return;
  try {
    const list = await findStudentsByName(props.campusId, name);
    if (mine !== searchSeq || dialog.value !== target) return;
    found.value = list;
    studentId.value = list.length === 1 ? list[0].id : '';
  } catch {
    if (mine === searchSeq && dialog.value === target) notice.value = { tone: 'danger', text: '找學生時出錯，請再試一次。' };
  }
}

async function send(action) {
  const target = dialog.value;
  if (!target || saving.value) return;
  const campusId = props.campusId;
  saving.value = true;
  let keep = null;
  try {
    const items = target.batch
      ? target.batch.map((r) => ({ id: r.id, student_id: r.candidates[0].id, check: r.check }))
      : [{ id: target.row.id, ...(action === 'approve' ? { student_id: Number(studentId.value), check: target.row.check } : {}) }];
    const { results } = await reviewBindingRequests({ campusId, action, items, confirmed: !target.batch });
    if (campusId !== props.campusId) return;
    // The student picked by hand needs a closer look (this LINE was removed before): stay open and say so; approving again confirms it.
    if (target.row && ASK_AGAIN.includes(results[0]?.result)) {
      keep = { row: { ...target.row, check: results[0].result } };
      return;
    }
    // Decided rows (and their phone) leave the screen now, not when the list has been read again.
    const done = new Set(results.filter((r) => ['approved', 'rejected', 'gone'].includes(r.result)).map((r) => r.id));
    rows.value = rows.value.filter((r) => !done.has(r.id));
    picked.value = new Set([...picked.value].filter((id) => !done.has(id)));
    notice.value = summarize(results, target.batch ?? [target.row]);
    if (results.some((r) => r.result === 'approved')) emit('approved');
  } catch (e) {
    if (campusId !== props.campusId) return;
    notice.value = { tone: 'danger', text: e?.status === 403 ? '您沒有這間分校的審核權限。' : '不確定有沒有成功，已重新讀取清單，請看清單上還有沒有這筆。' };
  } finally {
    saving.value = false;
    if (dialog.value === target) dialog.value = keep;
    if (campusId === props.campusId && !keep) void load();
  }
}

function summarize(results, asked) {
  const n = (kind) => results.filter((r) => r.result === kind).length;
  const left = results.length - n('approved') - n('rejected');
  // LINE not answering is not proof the parent got nothing. Name and relationship only: the phone is gone once decided.
  const silent = results.filter((r) => ['approved', 'rejected'].includes(r.result) && !r.notified)
    .map(({ id }) => asked.find((r) => r.id === id)).filter(Boolean).map((r) => `${r.claimed_name}的${RELATION[r.relationship]}`);
  const text = [
    n('approved') && `已核准 ${n('approved')} 筆。`,
    n('rejected') && '已退回這筆申請。',
    left && `${left} 筆沒有處理，資料剛有變動，請重新確認。`,
    silent.length && `通知未確認，請聯絡：${silent.join('、')}。`,
  ].filter(Boolean).join('');
  return { tone: left || silent.length ? 'warning' : 'success', text };
}

watch(() => props.campusId, () => {
  rows.value = [];
  picked.value = new Set();
  dialog.value = null;
  notice.value = null;
  void load();
}, { immediate: true });
defineExpose({ load });
</script>

<template>
  <div v-if="rows.length || notice || loadError" class="tw:grid tw:min-w-0 tw:gap-3" data-testid="binding-requests" data-private-clicks>
    <Alert v-if="notice" :tone="notice.tone">{{ notice.text }}</Alert>
    <Alert v-if="loadError" tone="danger" title="讀不到家長的綁定申請">
      <Button type="button" variant="outline" :class="control.row" class="tw:mt-2" @click="load">重試</Button>
    </Alert>

    <SectionCard v-if="rows.length" aria-labelledby="binding-requests-title">
      <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:px-4 tw:py-3">
        <h3 id="binding-requests-title" class="tw:m-0 tw:text-tpl-list tw:font-bold">等您審核 <span class="tw:tabular-nums">{{ rows.length }}</span> 筆</h3>
        <Button v-if="clear.length > 1 && !chosen.length" type="button" variant="outline" :class="control.row" @click="pickAll">選取手機相符的 {{ Math.min(clear.length, BATCH_MAX) }} 筆</Button>
      </div>
      <SelectionBar v-if="chosen.length" label="核准綁定申請" :announce="`已選 ${chosen.length} 筆`">
        已選 {{ chosen.length }} 筆{{ full ? `，一次最多 ${BATCH_MAX} 筆` : '' }}
        <template #actions>
          <Button type="button" variant="outline" :class="control.row" @click="picked = new Set()">取消</Button>
          <Button type="button" :class="control.row" @click="dialog = { batch: chosen }">核准 {{ chosen.length }} 筆</Button>
        </template>
      </SelectionBar>

      <ul class="tw:m-0 tw:list-none tw:p-0">
        <li v-for="row in rows" :key="row.id" class="tw:flex tw:min-w-0 tw:items-center tw:gap-2 tw:border-t tw:border-border tw:px-4 tw:py-3">
          <label v-if="row.ready" class="tw:-ml-3 tw:grid tw:size-11 tw:shrink-0 tw:cursor-pointer tw:place-items-center">
            <Checkbox class="tw:size-5" :model-value="picked.has(row.id)" :disabled="full && !picked.has(row.id)" :aria-label="`選取 ${row.claimed_name} 的申請`" @update:model-value="(on) => toggle(row.id, on === true)" />
          </label>
          <span v-else class="tw:-ml-3 tw:w-11 tw:shrink-0" aria-hidden="true" />
          <div class="tw:grid tw:min-w-0 tw:flex-1 tw:gap-1 tw:md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_12rem] tw:md:items-center tw:md:gap-4">
            <div class="tw:min-w-0">
              <strong class="tw:text-tpl-list tw:[overflow-wrap:anywhere]">{{ row.claimed_name }}</strong>
              <span v-if="row.candidates.length === 1" class="tw:block tw:text-tpl-secondary">{{ about(row.candidates[0]) }}</span>
            </div>
            <span class="tw:tabular-nums">{{ RELATION[row.relationship] }}　{{ phone(row.phone) }}</span>
            <StatusBadge class="tw:justify-self-start" :tone="check(row)[1]">{{ check(row)[0] }}</StatusBadge>
          </div>
          <Button type="button" variant="outline" class="tw:shrink-0" :class="control.row" :aria-label="`審核 ${row.claimed_name} 的申請`" @click="open(row)">審核</Button>
        </li>
      </ul>
    </SectionCard>

    <AlertDialog :open="Boolean(dialog)" @update:open="(on) => { if (!on && !saving) dialog = null; }">
      <AlertDialogContent v-if="dialog" data-private-clicks class="tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0">
        <AlertDialogHeader class="tw:px-5 tw:pb-3 tw:pt-4">
          <AlertDialogTitle class="tw:text-tpl-unit">{{ dialog.batch ? `核准 ${dialog.batch.length} 筆綁定` : `${dialog.row.claimed_name} 的綁定申請` }}</AlertDialogTitle>
        </AlertDialogHeader>
        <div class="tw:min-h-0 tw:min-w-0 tw:space-y-3 tw:overflow-y-auto tw:px-5 tw:pb-4">
          <AlertDialogDescription class="tw:text-tpl-body tw:text-foreground">
            核准後，家長就能看到孩子的資料。請先確認{{ dialog.batch ? '這些' : '這' }}真的是家長本人的手機。
          </AlertDialogDescription>
          <ul v-if="dialog.batch" class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:border-y tw:border-border tw:p-0">
            <li v-for="r in dialog.batch" :key="r.id" class="tw:py-2">
              <strong>{{ r.claimed_name }}</strong>
              <span class="tw:block tw:tabular-nums">{{ RELATION[r.relationship] }}　{{ phone(r.phone) }}</span>
              <StatusBadge :tone="check(r)[1]">{{ check(r)[0] }}</StatusBadge>
            </li>
          </ul>
          <template v-else>
            <p class="tw:m-0 tw:tabular-nums">{{ RELATION[dialog.row.relationship] }}　<a :href="`tel:${dialog.row.phone}`" class="tw:font-semibold tw:text-foreground tw:underline">{{ phone(dialog.row.phone) }}</a></p>
            <StatusBadge role="status" :tone="check(dialog.row)[1]">{{ check(dialog.row)[0] }}</StatusBadge>
            <form v-if="!dialog.row.candidates.length" class="tw:flex tw:items-end tw:gap-2" @submit.prevent="find">
              <label class="tw:min-w-0 tw:flex-1 tw:font-semibold">找正確的學生<input v-model="search" type="search" :class="field" placeholder="輸入姓名" /></label>
              <Button type="submit" variant="outline" :class="control.row">搜尋</Button>
            </form>
            <p v-if="found && !found.length" class="tw:m-0" role="status">沒有找到，請換個名字再找。</p>
            <label v-if="options.length" class="tw:block tw:font-semibold">綁定到哪位學生
              <select v-model="studentId" :class="field">
                <option value="" disabled>請選擇</option>
                <option v-for="s in options" :key="s.id" :value="s.id">{{ [s.name, about(s)].filter(Boolean).join('｜') }}</option>
              </select>
            </label>
          </template>
        </div>
        <AlertDialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:p-4">
          <AlertDialogCancel :class="control.row" :disabled="saving">返回</AlertDialogCancel>
          <Button v-if="!dialog.batch" type="button" variant="outline" :class="control.row" :disabled="saving" @click="send('reject')">不核准</Button>
          <Button type="button" :class="control.row" :disabled="saving || (!dialog.batch && !studentId)" :aria-busy="saving || undefined" @click="send('approve')">{{ saving ? '處理中…' : '核准' }}</Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </div>
</template>
