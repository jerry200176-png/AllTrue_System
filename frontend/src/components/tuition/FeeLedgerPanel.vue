<script setup>
import { computed, ref, watch, onMounted, onScopeDispose } from 'vue';
import { Plus, Truck } from '@lucide/vue';
import { FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { SectionCard, StatusBadge, control, dataTable as t } from '@/components/ui/page';
import { authedFetch, getAccessToken } from '../../lib/authedFetch';
import { captureRequestScope, changedPageOwner, storedPageOwner } from '../../lib/requestScope';
import { useToast } from '../../composables/useToast';

// In-app #439: 代收代付 — book / material / sundry fees collected for others, and what was paid out.
// Its own ledger (/api/v1/fee-ledger): never a tuition bill, so course paid state and 學收 stay unchanged.
const props = defineProps({
  branchId: { type: [Number, String], default: null },
  students: { type: Array, default: () => [] },
});
const toast = useToast();

const money = (v) => 'NT$ ' + Number(v || 0).toLocaleString('zh-TW');
const pad = (n) => String(n).padStart(2, '0');
const today = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; };
const STATUS = { unpaid: '未收', paid: '已收', voided: '已作廢', active: '已付出' };
const STATUS_TONE = { unpaid: 'danger', paid: 'success', voided: 'neutral', active: 'neutral' };
const selectClass = 'tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-transparent tw:px-3 tw:text-base tw:outline-none tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const SUMMARY_COLS = [
  { key: 'charged', label: '應收' }, { key: 'collected', label: '已收' }, { key: 'outstanding', label: '未收' },
  { key: 'paid_out', label: '已付出' }, { key: 'balance', label: '結餘' },
];
// Stacked (under 1024px) a money figure is one full-width row: label left, value right. At desktop it is a table cell.
const stackMoney = 'tw:max-lg:col-span-2 tw:max-lg:block tw:max-lg:h-auto tw:max-lg:border-0 tw:max-lg:p-0';
const totalCell = 'tw:font-bold tw:text-foreground tw:text-[length:var(--tpl-text-body)] tw:bg-muted! tw:lg:h-14 tw:lg:border-0 tw:lg:px-4 tw:lg:py-2';
const pickBox = "tw:relative tw:size-5 tw:after:absolute tw:after:-inset-3 tw:after:content-['']";

const campusId = computed(() => (props.branchId == null || props.branchId === '' ? null : Number(props.branchId)));
const month = ref(today().slice(0, 7));
const unpaidOnly = ref(false);
const loading = ref(false);
const error = ref('');
const emptyLedger = () => ({ charges: [], payouts: [], summary: { rows: [], total: {} }, categories: {}, methods: {} });
const ledger = ref(emptyLedger());
let loadSeq = 0; // only the newest request may write; a slow reply for an old campus/filter is dropped
const owner = storedPageOwner();
let scope = captureRequestScope();
let disposed = false;
onScopeDispose(() => { disposed = true; });
function active() {
  if (disposed) return false;
  if (scope()) return true;
  if (changedPageOwner(owner, storedPageOwner())) disposed = true;
  return false;
}

async function api(path, valid, body, requestUuid) {
  const token = await getAccessToken();
  if (!valid()) return; // Never start a request on behalf of a previous view.
  if (!token) throw new Error('請重新登入');
  const init = body ? { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { headers: { Accept: 'application/json' } };
  if (requestUuid) init.headers['Idempotency-Key'] = requestUuid;
  const res = await authedFetch(`/api/v1/${path}`, init, token);
  const json = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(json?.message || `操作失敗（${res.status}）`);
  return json;
}

async function load() {
  const campus = campusId.value;
  if (campus == null || !active()) return;
  const seq = ++loadSeq;
  const valid = () => seq === loadSeq && active();
  loading.value = true;
  error.value = '';
  try {
    const q = new URLSearchParams({ campus_id: String(campus) });
    if (unpaidOnly.value) q.set('scope', 'unpaid'); else q.set('month', month.value);
    const data = await api(`fee-ledger?${q}`, valid);
    if (valid()) ledger.value = data;
  } catch (e) {
    if (valid()) error.value = e.message || '載入失敗';
  } finally {
    if (valid()) loading.value = false;
  }
}

const dialog = ref(null);
const form = ref({});
const saving = ref(false);
const saveError = ref('');
const studentQuery = ref('');
const picked = ref([]);
const shownStudents = computed(() => props.students.filter((s) => !studentQuery.value || String(s.name).includes(studentQuery.value.trim())));
const shownPicked = computed(() => shownStudents.value.filter((s) => picked.value.includes(s.id)).length);
const allShown = computed(() => shownStudents.value.length > 0 && shownPicked.value === shownStudents.value.length);
function toggleShown(on) {
  const ids = shownStudents.value.map((s) => s.id);
  picked.value = on ? [...new Set([...picked.value, ...ids])] : picked.value.filter((id) => !ids.includes(id));
}

function open(kind, row = null) {
  if (campusId.value == null || !active()) return;
  const date = today();
  form.value = { category: 'books', title: '', amount: null, date, method: 'cash', reason: '' };
  if (kind === 'charge') { picked.value = []; studentQuery.value = ''; }
  saveError.value = '';
  dialog.value = { kind, row, campusId: campusId.value, requestUuid: null };
}

const MAX_PICK = 200; // the API takes at most 200 students per request
const DIALOG_TITLES = { charge: '新增代收款', payout: '記一筆代付', pay: '登記收款', 'void-charge': '作廢代收款', 'void-payout': '作廢代付' };
const DIALOG_HINTS = {
  charge: '一次幫選好的學生各記一筆，不會動到學費帳單。',
  payout: '付給書商或廠商的錢，記在這裡就能和代收款對帳。',
  pay: '記下這筆代收款是哪天、用什麼方式收的。',
  'void-charge': '作廢後不會再算進對帳，紀錄會保留。',
  'void-payout': '作廢後不會再算進對帳，紀錄會保留。',
};
const SUBMIT_LABELS = { charge: '建立代收款', payout: '記下代付', pay: '登記收款', 'void-charge': '作廢', 'void-payout': '作廢' };
const dirty = computed(() => {
  const k = dialog.value?.kind;
  const f = form.value;
  if (k === 'charge') return Boolean(picked.value.length || f.title?.trim() || f.amount);
  if (k === 'payout') return Boolean(f.title?.trim() || f.amount);
  if (k === 'void-charge' || k === 'void-payout') return Boolean(f.reason?.trim());
  return false;
});
function toggleOne(id, on) {
  picked.value = on ? [...new Set([...picked.value, id])] : picked.value.filter((x) => x !== id);
}
const canSave = computed(() => {
  const f = form.value;
  const k = dialog.value?.kind;
  if (!k || dialog.value.campusId !== campusId.value) return false;
  if (k === 'charge') return picked.value.length > 0 && picked.value.length <= MAX_PICK && f.title.trim() && Number(f.amount) > 0;
  if (k === 'payout') return f.title.trim() && Number(f.amount) > 0 && f.date;
  if (k === 'pay') return Boolean(f.date && f.method);
  return Boolean(f.reason.trim());
});

async function save() {
  if (saving.value || !canSave.value || !active()) return;
  const current = dialog.value;
  const valid = () => current === dialog.value && active();
  const send = (path, body) => api(path, valid, body, current.requestUuid);
  const { kind, row } = current;
  const f = form.value;
  saving.value = true;
  saveError.value = '';
  try {
    if (kind === 'charge' || kind === 'payout') current.requestUuid ??= globalThis.crypto.randomUUID();
    if (kind === 'charge') {
      const out = await send('fee-charges', { campus_id: current.campusId, student_ids: [...picked.value], category: f.category, title: f.title, amount: Number(f.amount), charged_on: f.date });
      if (!valid()) return;
      toast.success(`已建立 ${out.charges.length} 筆代收款`);
    } else if (kind === 'payout') {
      await send('fee-payouts', { campus_id: current.campusId, category: f.category, title: f.title, amount: Number(f.amount), paid_on: f.date });
      if (!valid()) return;
      toast.success('已記下這筆代付');
    } else if (kind === 'pay') {
      await send(`fee-charges/${row.id}/pay`, { paid_on: f.date, method: f.method });
      if (!valid()) return;
      toast.success(`已收 ${row.student_name} ${money(row.amount)}`);
    } else {
      await send(`${kind === 'void-charge' ? 'fee-charges' : 'fee-payouts'}/${row.id}/void`, { reason: f.reason });
      if (!valid()) return;
      toast.success('已作廢');
    }
    dialog.value = null;
    await load();
  } catch (e) {
    if (valid()) saveError.value = e.message || '操作失敗，請稍後再試';
  } finally {
    if (valid()) saving.value = false;
  }
}

// A new dialog owns its own pending state, even if the old POST is still in flight.
watch(dialog, () => { saving.value = false; }, { flush: 'sync' });
watch(campusId, () => {
  ++loadSeq;
  loading.value = false;
  error.value = '';
  ledger.value = emptyLedger();
  dialog.value = null;
  form.value = {};
  saveError.value = '';
  picked.value = [];
  studentQuery.value = '';
  // The parent may update this panel in place. Only its original owner may start a new visit.
  if (changedPageOwner(owner, storedPageOwner())) disposed = true;
  if (disposed) return;
  scope = captureRequestScope();
  void load();
}, { flush: 'sync' });
watch([month, unpaidOnly], load);
onMounted(load);
defineExpose({ reload: load, loading });
</script>

<template>
  <div class="tw:flex tw:flex-col tw:gap-4" data-testid="fee-ledger">
    <p v-if="campusId == null" class="tw:px-5 tw:py-10 tw:text-center tw:text-tpl-body tw:text-tpl-secondary" role="status">
      請先選擇分校：代收代付是每間分校各自記帳，選好分校後就會顯示。
    </p>
    <template v-else>
      <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-3">
        <div class="tw:flex tw:items-center tw:gap-2">
          <Label for="fee-month" class="tw:text-tpl-body">月份</Label>
          <Input id="fee-month" v-model="month" type="month" :disabled="unpaidOnly" class="tw:h-11 tw:w-auto tw:text-tpl-body tw:tabular-nums" />
        </div>
        <Label class="tw:min-h-11 tw:cursor-pointer tw:gap-3 tw:text-tpl-body">
          <Checkbox v-model="unpaidOnly" :class="pickBox" data-testid="fee-unpaid-only" />
          只看還沒收的（所有月份）
        </Label>
        <div class="tw:flex tw:flex-wrap tw:gap-2 tw:sm:ml-auto">
          <Button variant="outline" :class="control.row" data-testid="fee-add-payout" @click="open('payout')"><Truck class="tw:size-4" aria-hidden="true" />記一筆代付</Button>
          <Button :class="control.row" data-testid="fee-add-charge" @click="open('charge')"><Plus class="tw:size-4" aria-hidden="true" />新增代收款</Button>
        </div>
      </div>

      <Alert v-if="error" tone="danger" title="載入失敗" class="tw:text-tpl-body">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
          <span class="tw:min-w-0 tw:flex-1">{{ error }}</span>
          <Button variant="outline" :class="control.row" @click="load">重新載入</Button>
        </div>
      </Alert>
      <div v-else-if="loading && !ledger.charges.length && !ledger.payouts.length" class="tw:flex tw:flex-col tw:gap-3" aria-busy="true" data-testid="fee-loading">
        <Skeleton v-for="n in 4" :key="n" class="tw:h-14 tw:w-full" />
      </div>

      <template v-else>
        <SectionCard v-if="!unpaidOnly && ledger.summary.rows.length" :title="`${month} 對帳`" data-testid="fee-summary">
          <Table :class="[t.table, t.stackTable]">
            <TableCaption class="tw:sr-only">{{ month }} 代收代付對帳</TableCaption>
            <TableHeader :class="t.stackHead">
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="[t.head, 'tw:pl-5']">類別</TableHead>
                <TableHead scope="col" :class="t.numHead">應收</TableHead>
                <TableHead scope="col" :class="t.numHead">已收</TableHead>
                <TableHead scope="col" :class="t.numHead">未收</TableHead>
                <TableHead scope="col" :class="t.numHead">已付出</TableHead>
                <TableHead scope="col" :class="[t.numHead, 'tw:pr-5']">結餘</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody :class="t.stackBody">
              <TableRow v-for="r in ledger.summary.rows" :key="r.category" :class="['tw:hover:bg-muted/60', t.stackRow]">
                <TableCell :class="[t.name, t.stackCell, t.stackWide, 'tw:pl-5']">{{ r.label }}</TableCell>
                <TableCell v-for="col in SUMMARY_COLS" :key="col.key" :class="[t.num, stackMoney, col.key === 'balance' && 'tw:pr-5', col.key === 'balance' && r.balance < 0 && 'tw:text-[var(--ds-danger-text)]']">
                  <span class="tw:flex tw:items-baseline tw:justify-between tw:gap-3 tw:lg:block"><span :class="t.stackLabel">{{ col.label }}</span><span>{{ money(r[col.key]) }}</span></span>
                </TableCell>
              </TableRow>
            </TableBody>
            <tfoot :class="t.stackBody">
              <tr :class="[t.stackRow, 'tw:max-lg:bg-muted']">
                <th scope="row" :class="[totalCell, t.stackCell, t.stackWide, 'tw:pl-5 tw:text-left']">合計</th>
                <td v-for="col in SUMMARY_COLS" :key="col.key" :class="[totalCell, stackMoney, 'tw:text-right tw:tabular-nums tw:whitespace-nowrap', col.key === 'balance' && 'tw:pr-5', col.key === 'balance' && ledger.summary.total.balance < 0 && 'tw:text-[var(--ds-danger-text)]']">
                  <span class="tw:flex tw:items-baseline tw:justify-between tw:gap-3 tw:lg:block"><span :class="t.stackLabel">{{ col.label }}</span><span>{{ money(ledger.summary.total[col.key]) }}</span></span>
                </td>
              </tr>
            </tfoot>
          </Table>
          <template #footer>結餘＝已收－已付出。負數表示先墊錢了。</template>
        </SectionCard>

        <SectionCard title="代收款" :count="ledger.charges.length" data-testid="fee-charges">
          <p v-if="!ledger.charges.length" class="tw:px-5 tw:pb-8 tw:pt-4 tw:text-center tw:text-tpl-body tw:text-tpl-secondary" role="status">
            {{ unpaidOnly ? '沒有還沒收的代收款。' : '這個月還沒有代收款。按「新增代收款」可以一次幫整班學生記一筆書籍費。' }}
          </p>
          <Table v-else :class="[t.table, t.stackTable]">
            <TableCaption class="tw:sr-only">代收款清單</TableCaption>
            <TableHeader :class="t.stackHead">
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="[t.head, 'tw:pl-5']">學生</TableHead>
                <TableHead scope="col" :class="t.head">類別・項目</TableHead>
                <TableHead scope="col" :class="t.numHead">金額</TableHead>
                <TableHead scope="col" :class="t.head">日期</TableHead>
                <TableHead scope="col" :class="t.head">狀態</TableHead>
                <TableHead scope="col" :class="[t.head, 'tw:pr-5']"><span class="tw:sr-only">操作</span></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody :class="t.stackBody">
              <TableRow v-for="c in ledger.charges" :key="c.id" :class="['tw:hover:bg-muted/60', t.stackRow]" :data-void="c.status === 'voided' || undefined">
                <TableCell :class="[t.name, t.stackCell, 'tw:pl-5', c.status === 'voided' && 'tw:text-tpl-secondary tw:line-through']"><span>{{ c.student_name }}</span></TableCell>
                <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:whitespace-normal']"><span :class="t.stackLabel">類別・項目</span>{{ c.category_label }}<span :class="t.sub">{{ c.title }}</span></TableCell>
                <TableCell :class="[t.num, t.stackCell, 'tw:max-lg:text-left']"><span :class="t.stackLabel">金額</span>{{ money(c.amount) }}</TableCell>
                <TableCell :class="[t.cell, t.stackCell, 'tw:tabular-nums tw:whitespace-nowrap']"><span :class="t.stackLabel">日期</span>{{ c.charged_on }}</TableCell>
                <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:whitespace-normal']">
                  <span :class="t.stackLabel">狀態</span>
                  <StatusBadge :tone="STATUS_TONE[c.status] || 'neutral'">{{ STATUS[c.status] }}</StatusBadge>
                  <span v-if="c.status === 'paid'" :class="t.sub">{{ c.paid_on }} {{ ledger.methods[c.paid_method] || '' }}</span>
                </TableCell>
                <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:pr-5']">
                  <div class="tw:flex tw:flex-wrap tw:gap-2 tw:lg:justify-end">
                    <Button v-if="c.status === 'unpaid'" :class="control.row" :aria-label="`收款：${c.student_name}`" @click="open('pay', c)">收款</Button>
                    <Button v-if="c.status !== 'voided'" variant="ghost" :class="control.row" :aria-label="`作廢：${c.student_name}`" @click="open('void-charge', c)">作廢</Button>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </SectionCard>

        <SectionCard v-if="!unpaidOnly" title="代付" :count="ledger.payouts.length" data-testid="fee-payouts">
          <p v-if="!ledger.payouts.length" class="tw:px-5 tw:pb-8 tw:pt-4 tw:text-center tw:text-tpl-body tw:text-tpl-secondary" role="status">
            這個月還沒有代付。付給書商或廠商的錢，記在這裡就能和代收款對帳。
          </p>
          <Table v-else :class="[t.table, t.stackTable]">
            <TableCaption class="tw:sr-only">代付清單</TableCaption>
            <TableHeader :class="t.stackHead">
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="[t.head, 'tw:pl-5']">項目</TableHead>
                <TableHead scope="col" :class="t.head">類別</TableHead>
                <TableHead scope="col" :class="t.numHead">金額</TableHead>
                <TableHead scope="col" :class="t.head">付款日</TableHead>
                <TableHead scope="col" :class="t.head">狀態</TableHead>
                <TableHead scope="col" :class="[t.head, 'tw:pr-5']"><span class="tw:sr-only">操作</span></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody :class="t.stackBody">
              <TableRow v-for="p in ledger.payouts" :key="p.id" :class="['tw:hover:bg-muted/60', t.stackRow]" :data-void="p.status === 'voided' || undefined">
                <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:pl-5 tw:font-semibold tw:whitespace-normal', p.status === 'voided' && 'tw:text-tpl-secondary tw:line-through']">{{ p.title }}</TableCell>
                <TableCell :class="[t.cell, t.stackCell]"><span :class="t.stackLabel">類別</span>{{ p.category_label }}</TableCell>
                <TableCell :class="[t.num, t.stackCell, 'tw:max-lg:text-left']"><span :class="t.stackLabel">金額</span>{{ money(p.amount) }}</TableCell>
                <TableCell :class="[t.cell, t.stackCell, 'tw:tabular-nums tw:whitespace-nowrap']"><span :class="t.stackLabel">付款日</span>{{ p.paid_on }}</TableCell>
                <TableCell :class="[t.cell, t.stackCell]"><span :class="t.stackLabel">狀態</span><StatusBadge :tone="STATUS_TONE[p.status] || 'neutral'">{{ STATUS[p.status] }}</StatusBadge></TableCell>
                <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:pr-5']">
                  <div class="tw:flex tw:lg:justify-end">
                    <Button v-if="p.status !== 'voided'" variant="ghost" :class="control.row" :aria-label="`作廢：${p.title}`" @click="open('void-payout', p)">作廢</Button>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </SectionCard>
      </template>
    </template>

    <FormDialog
      :key="campusId"
      :open="Boolean(dialog)"
      :title="dialog ? DIALOG_TITLES[dialog.kind] : '代收代付'"
      :description="dialog ? DIALOG_HINTS[dialog.kind] : ''"
      :submit-label="dialog ? SUBMIT_LABELS[dialog.kind] : '儲存'"
      :loading="saving"
      :submit-disabled="!canSave"
      :dirty="dirty"
      data-testid="fee-dialog"
      @update:open="(isOpen) => { if (!isOpen) dialog = null; }"
      @submit="save"
    >
      <div v-if="dialog" class="tw:flex tw:flex-col tw:gap-4">
        <template v-if="dialog.kind === 'charge' || dialog.kind === 'payout'">
          <div class="tw:flex tw:flex-col tw:gap-2">
            <Label for="fee-category">類別</Label>
            <select id="fee-category" v-model="form.category" :class="selectClass">
              <option v-for="(label, key) in ledger.categories" :key="key" :value="key">{{ label }}</option>
            </select>
          </div>
          <div class="tw:flex tw:flex-col tw:gap-2">
            <Label for="fee-title">項目名稱</Label>
            <Input id="fee-title" v-model="form.title" type="text" maxlength="60" class="tw:h-11" :placeholder="dialog.kind === 'charge' ? '例如：國二數學講義' : '例如：書商 10 月書款'" />
          </div>
          <div class="tw:grid tw:grid-cols-2 tw:gap-4 tw:max-[420px]:grid-cols-1">
            <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
              <Label for="fee-amount">{{ dialog.kind === 'charge' ? '每位學生金額' : '金額' }}</Label>
              <Input id="fee-amount" v-model="form.amount" type="number" min="1" step="1" inputmode="numeric" class="tw:h-11 tw:tabular-nums" />
            </div>
            <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
              <Label for="fee-date">{{ dialog.kind === 'charge' ? '日期' : '付款日' }}</Label>
              <Input id="fee-date" v-model="form.date" type="date" :max="today()" class="tw:h-11" />
            </div>
          </div>
        </template>

        <fieldset v-if="dialog.kind === 'charge'" class="tw:m-0 tw:flex tw:min-w-0 tw:flex-col tw:gap-3 tw:rounded-xl tw:border tw:border-border tw:p-3" data-testid="fee-students">
          <legend class="tw:px-1 tw:text-tpl-body tw:font-semibold">要收的學生（已選 {{ picked.length }} 位）</legend>
          <Input v-model="studentQuery" type="search" class="tw:h-11" placeholder="搜尋學生姓名…" aria-label="搜尋學生" />
          <Label class="tw:min-h-11 tw:cursor-pointer tw:gap-3">
            <Checkbox :model-value="allShown ? true : shownPicked > 0 ? 'indeterminate' : false" :disabled="!shownStudents.length" :class="pickBox" data-testid="fee-pick-all" @update:model-value="(v) => toggleShown(v === true)" />
            全選{{ studentQuery ? '搜尋結果' : '' }}（{{ shownStudents.length }} 位）
          </Label>
          <div class="tw:grid tw:max-h-60 tw:grid-cols-[repeat(auto-fill,minmax(9rem,1fr))] tw:gap-x-2 tw:overflow-y-auto" data-testid="fee-student-list">
            <Label v-for="s in shownStudents" :key="s.id" class="tw:min-h-11 tw:cursor-pointer tw:gap-3 tw:whitespace-nowrap">
              <Checkbox :model-value="picked.includes(s.id)" :class="pickBox" :aria-label="`選取 ${s.name}`" @update:model-value="(v) => toggleOne(s.id, v === true)" />
              {{ s.name }}
            </Label>
          </div>
          <p v-if="picked.length > MAX_PICK" class="tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]" role="alert">一次最多 {{ MAX_PICK }} 位，請分批建立。</p>
          <p v-else-if="picked.length && Number(form.amount) > 0" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary tw:tabular-nums">會建立 {{ picked.length }} 筆，共 {{ money(picked.length * Number(form.amount)) }}。</p>
        </fieldset>

        <template v-if="dialog.kind === 'pay'">
          <p class="tw:m-0 tw:text-tpl-body tw:font-semibold">{{ dialog.row.student_name }}・{{ dialog.row.title }}・<span class="tw:tabular-nums">{{ money(dialog.row.amount) }}</span></p>
          <div class="tw:grid tw:grid-cols-2 tw:gap-4 tw:max-[420px]:grid-cols-1">
            <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
              <Label for="fee-pay-date">收款日</Label>
              <Input id="fee-pay-date" v-model="form.date" type="date" :max="today()" class="tw:h-11" />
            </div>
            <div class="tw:flex tw:min-w-0 tw:flex-col tw:gap-2">
              <Label for="fee-pay-method">付款方式</Label>
              <select id="fee-pay-method" v-model="form.method" :class="selectClass">
                <option v-for="(label, key) in ledger.methods" :key="key" :value="key">{{ label }}</option>
              </select>
            </div>
          </div>
        </template>

        <template v-if="dialog.kind === 'void-charge' || dialog.kind === 'void-payout'">
          <p class="tw:m-0 tw:text-tpl-body tw:font-semibold">{{ dialog.row.student_name ? dialog.row.student_name + '・' : '' }}{{ dialog.row.title }}・<span class="tw:tabular-nums">{{ money(dialog.row.amount) }}</span></p>
          <div class="tw:flex tw:flex-col tw:gap-2">
            <Label for="fee-reason">原因（必填）</Label>
            <Input id="fee-reason" v-model="form.reason" type="text" maxlength="100" class="tw:h-11" placeholder="例如：登記錯學生" />
          </div>
        </template>

        <Alert v-if="saveError" tone="danger" data-testid="fee-save-error">{{ saveError }}</Alert>
      </div>
    </FormDialog>
  </div>
</template>
