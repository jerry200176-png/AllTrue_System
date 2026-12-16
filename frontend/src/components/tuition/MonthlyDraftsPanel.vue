<script setup>
import { computed, ref, watch, onMounted } from 'vue';
import { CircleCheck } from '@lucide/vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { FilterChip, SectionCard, SelectionBar, control, dataTable as t, toneText } from '@/components/ui/page';
import ConfirmDialog from '../app-overlay/ConfirmDialog.vue';
import { authedFetch, getAccessToken } from '../../lib/authedFetch';
import { useMonthlyRenewal } from '../../composables/course-management/useMonthlyRenewal';
import { useSelection } from '../../composables/useSelection';

// 本月待開帳單: system proposes next-period bills, director confirms.
// Confirm reuses the existing renew-monthly request (useMonthlyRenewal.submit).
const props = defineProps({ branchId: { type: [Number, String], default: null } });

const money = (v) => (v == null || isNaN(v) ? '—' : 'NT$ ' + Number(v).toLocaleString('zh-TW'));
const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const todayYmd = () => ymd(new Date());
const monthOf = (offset) => {
  const d = new Date();
  return ymd(new Date(d.getFullYear(), d.getMonth() + offset, 1)).slice(0, 7);
};

const monthOffset = ref(0);
const loading = ref(false);
const error = ref('');
const items = ref([]);
const confirmOpen = ref(false);
const running = ref(false);
const results = ref({}); // student_class_id -> { ok, message }

const { submit } = useMonthlyRenewal({
  form: ref({}), warnings: ref([]), previewRequestId: ref(0),
  isModalOpen: () => false, currentCourseId: () => null,
});

const ready = computed(() => items.value.filter((r) => r.status === 'ready'));
const blocked = computed(() => items.value.filter((r) => r.status === 'blocked'));
// 帳務重整 §3: 補開 is HQ's job, so the row opens the in-app report prefilled with its IDs.
const askHq = (r) => window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', { detail: {
  description: `月結草稿「需補開」：這門課缺上一期帳單，需要總部補開。${r.blocker_message || ''}`,
  relatedReference: `學生ID ${r.student_id || '-'} / 課程ID ${r.student_class_id}`,
} }));
const lapsed = computed(() => items.value.filter((r) => r.status === 'lapsed_no_lessons'));
const isPast = (r) => !r.proposed_end_date || r.proposed_end_date <= todayYmd();
// Past-period rows can't be opened here, so select-all skips them and the header can still read "all".
const checkBox = "tw:relative tw:size-5 tw:after:absolute tw:after:-inset-3.5 tw:after:content-['']";
const selection = useSelection(ready, { key: 'student_class_id', canSelect: (r) => !isPast(r) });
const pickedRows = computed(() => ready.value.filter((r) => selection.keys.includes(r.student_class_id)));
const pickedTotal = computed(() => pickedRows.value.reduce((s, r) => s + Number(r.amount || 0), 0));

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const token = await getAccessToken();
    if (!token) throw new Error('請重新登入');
    const params = new URLSearchParams({ month: monthOf(monthOffset.value) });
    if (props.branchId != null && props.branchId !== '') params.set('branch_id', String(props.branchId));
    const res = await authedFetch(`/api/v1/accounting/monthly-drafts?${params}`, { headers: { Accept: 'application/json' } }, token);
    const json = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(json?.message || `載入失敗（${res.status}）`);
    items.value = json.data || [];
    selection.clear();
  } catch (e) {
    error.value = e.message || '載入失敗';
  } finally {
    loading.value = false;
  }
}

async function confirmRows(rows) {
  running.value = true;
  for (const r of rows) {
    try {
      const out = await submit({ id: r.student_class_id }, r.proposed_end_date);
      results.value[r.student_class_id] = out.status === 'ok'
        ? { ok: true, message: '已開立' }
        : { ok: false, message: out.message || '請重新登入後再試' };
    } catch {
      results.value[r.student_class_id] = { ok: false, message: '連線失敗，請稍後再試' };
    }
  }
  running.value = false;
  confirmOpen.value = false;
  const failed = { ...results.value };
  await load();
  results.value = failed; // keep per-row outcome visible after refresh
}

watch([monthOffset, () => props.branchId], load);
onMounted(load);
defineExpose({ reload: load, loading });
</script>

<template>
  <div class="mdp tw:mt-4 tw:flex tw:flex-col tw:gap-4">
    <div class="mdp__bar tw:flex tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-2">
      <div class="mdp__months tw:flex tw:gap-2" role="group" aria-label="月份">
        <FilterChip :active="monthOffset === 0" @click="monthOffset = 0">本月</FilterChip>
        <FilterChip :active="monthOffset === 1" @click="monthOffset = 1">下個月</FilterChip>
      </div>
      <p :class="[t.sub, 'mdp__hint tw:m-0 tw:text-pretty']">下一期帳單已備好，核對後開立。</p>
    </div>

    <Alert v-if="error" tone="danger" title="載入失敗" class="tw:text-tpl-body">
      <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
        <span class="tw:min-w-0 tw:flex-1">{{ error }}</span>
        <Button variant="outline" :class="control.row" @click="load">重新載入</Button>
      </div>
    </Alert>
    <SectionCard v-else-if="loading && !items.length" title="本期帳單" data-testid="mdp-loading">
      <div class="tw:flex tw:flex-col tw:gap-3 tw:px-5 tw:pb-5" aria-busy="true" role="status" aria-label="載入中">
        <Skeleton v-for="n in 3" :key="n" class="tw:h-14 tw:w-full" />
      </div>
    </SectionCard>
    <SectionCard v-else-if="!items.length" title="本期帳單">
      <div class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:px-5 tw:pb-8 tw:pt-4 tw:text-center" role="status">
        <CircleCheck class="tw:size-6 tw:text-tpl-secondary" aria-hidden="true" />
        <p class="tw:m-0 tw:text-tpl-body tw:font-semibold">沒有要開的帳單</p>
      </div>
    </SectionCard>

    <template v-else>
      <SectionCard v-if="ready.length" title="可開立" :count="ready.length" aria-label="可開立">
        <SelectionBar v-if="pickedRows.length" :announce="`已選 ${pickedRows.length} 筆`" data-testid="mdp-bulk">
          已選 {{ pickedRows.length }} 筆<span class="tw:font-normal tw:text-tpl-secondary">，共 <strong class="tw:font-semibold tw:whitespace-nowrap tw:text-foreground tw:tabular-nums">{{ money(pickedTotal) }}</strong></span>
          <template #actions>
            <Button variant="ghost" :class="control.row" :disabled="running" @click="selection.clear()">取消選取</Button>
            <Button :class="control.row" :disabled="running" @click="confirmOpen = true">確認開立 {{ pickedRows.length }} 筆（共 {{ money(pickedTotal) }}）</Button>
          </template>
        </SelectionBar>
        <label v-if="!selection.empty" class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-3 tw:border-b tw:border-border tw:bg-muted tw:px-4 tw:text-tpl-body tw:font-semibold tw:text-tpl-secondary tw:lg:hidden" data-testid="mdp-select-all-stacked">
          <Checkbox
            :model-value="selection.all ? true : selection.mixed ? 'indeterminate' : false"
            :class="checkBox"
            aria-label="全選可開立的帳單"
            @update:model-value="(v) => selection.toggleAll(v === true)"
          />全選可開立的帳單
        </label>
        <Table :class="[t.table, t.stackTable]">
          <TableCaption class="tw:sr-only">可開立的下一期帳單</TableCaption>
          <TableHeader :class="t.stackHead">
            <TableRow class="tw:hover:bg-transparent">
              <TableHead scope="col" :class="[t.head, 'tw:w-12 tw:pr-0 tw:pl-4 tw:md:pl-5']">
                <Checkbox
                  class="tw:max-lg:hidden"
                  :model-value="selection.all ? true : selection.mixed ? 'indeterminate' : false"
                  :class="checkBox"
                  aria-label="全選可開立的帳單"
                  :disabled="selection.empty"
                  @update:model-value="(v) => selection.toggleAll(v === true)"
                />
              </TableHead>
              <TableHead scope="col" :class="t.head">學生・科目</TableHead>
              <TableHead scope="col" :class="t.head">新一期期間</TableHead>
              <TableHead scope="col" :class="t.numHead">堂數</TableHead>
              <TableHead scope="col" :class="t.numHead">金額</TableHead>
              <TableHead scope="col" :class="t.head">繳費期限</TableHead>
              <TableHead scope="col" :class="[t.head, 'tw:pr-4 tw:md:pr-5']"><span class="tw:sr-only">操作</span></TableHead>
            </TableRow>
          </TableHeader>
          <TableBody :class="t.stackBody">
            <TableRow v-for="r in ready" :key="r.student_class_id" :data-testid="`mdp-row-${r.student_class_id}`" :class="['tw:hover:bg-muted/60', t.stackRow]">
              <TableCell :class="[t.cell, t.stackCell, t.stackBeside, 'tw:w-12 tw:pr-0 tw:pl-4 tw:md:pl-5 tw:max-lg:w-auto']">
                <Checkbox
                  :model-value="selection.has(r.student_class_id)"
                  :disabled="isPast(r)"
                  :class="checkBox"
                  :aria-label="`選取 ${r.student_name}`"
                  @update:model-value="(v) => selection.toggle(r.student_class_id, v === true)"
                />
              </TableCell>
              <TableCell :class="[t.name, t.stackCell, 'tw:whitespace-normal tw:max-lg:col-start-1 tw:max-lg:row-start-1']">
                <span class="tw:block tw:whitespace-nowrap">{{ r.student_name }}</span>
                <span :class="[t.sub, 'tw:font-normal']"><span :class="t.fact">{{ r.subject }}</span></span>
              </TableCell>
              <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:whitespace-normal']">
                <span :class="t.stackLabel">新一期期間</span>
                <span :class="[t.fact, 'tw:tabular-nums']">{{ r.proposed_start_date }} ~ {{ r.proposed_end_date }}</span>
              </TableCell>
              <TableCell :class="[t.num, t.stackCell, 'tw:max-lg:text-left']">
                <span :class="t.stackLabel">堂數</span>{{ r.period_sessions }}
              </TableCell>
              <TableCell :class="[t.num, t.stackCell, 'tw:max-lg:text-left']">
                <span :class="t.stackLabel">金額</span>{{ money(r.amount) }}
              </TableCell>
              <TableCell :class="[t.cell, t.stackCell, 'tw:tabular-nums tw:whitespace-nowrap']">
                <span :class="t.stackLabel">繳費期限</span>
                <template v-if="r.due_date">{{ r.due_date }}</template><span v-else class="tw:text-tpl-secondary">—</span>
              </TableCell>
              <TableCell :class="[t.cell, t.stackCell, t.stackWide, 'tw:pr-4 tw:md:pr-5 tw:lg:text-right']">
                <span v-if="results[r.student_class_id]" :class="['tw:text-tpl-body tw:font-semibold', results[r.student_class_id].ok ? toneText.success : toneText.danger]" role="status">{{ results[r.student_class_id].message }}</span>
                <span v-else-if="isPast(r)" :class="[t.sub, 'tw:text-pretty']">這一期已過，不能開立</span>
                <Button v-else variant="outline" :class="[control.row, 'tw:text-foreground']" :disabled="running" :aria-label="`確認開立：${r.student_name}`" @click="confirmRows([r])">確認開立</Button>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
      </SectionCard>

      <SectionCard v-if="blocked.length" title="需補開" :count="blocked.length" aria-label="需補開">
        <p :class="[t.sub, 'mdp__hint tw:m-0 tw:px-5 tw:pb-3 tw:text-pretty']">這幾筆缺上一期帳單，按「回報給總部」請總部補開。</p>
        <ul class="tw:m-0 tw:list-none tw:p-0">
          <li v-for="r in blocked" :key="r.student_class_id" class="tw:flex tw:min-h-18 tw:flex-wrap tw:items-center tw:justify-between tw:gap-x-4 tw:gap-y-2 tw:border-t tw:border-border tw:px-4 tw:py-3 tw:md:px-5">
            <span class="tw:min-w-0 tw:flex-1">
              <span class="tw:block tw:text-tpl-body tw:font-semibold"><span class="tw:whitespace-nowrap">{{ r.student_name }}</span>　<span :class="t.fact">{{ r.subject }}</span></span>
              <span :class="[t.sub, 'tw:text-pretty']">{{ r.blocker_message }}</span>
            </span>
            <Button variant="outline" :class="[control.row, 'tw:text-foreground']" :data-testid="`mdp-ask-hq-${r.student_class_id}`" :aria-label="`回報給總部：${r.student_name}`" @click="askHq(r)">回報給總部</Button>
          </li>
        </ul>
      </SectionCard>

      <SectionCard v-if="lapsed.length" title="已到期、沒有上課" :count="lapsed.length" aria-label="已到期沒有上課">
        <p :class="[t.sub, 'mdp__hint tw:m-0 tw:px-5 tw:pb-3 tw:text-pretty']">這些課已到期但沒上課。不再上的話，到課程管理結案。</p>
        <ul class="tw:m-0 tw:list-none tw:p-0">
          <li v-for="r in lapsed" :key="r.student_class_id" class="tw:min-h-18 tw:border-t tw:border-border tw:px-4 tw:py-3 tw:md:px-5">
            <span class="tw:block tw:text-tpl-body tw:font-semibold"><span class="tw:whitespace-nowrap">{{ r.student_name }}</span>　<span :class="t.fact">{{ r.subject }}</span></span>
            <span :class="[t.sub, 'tw:tabular-nums']">到 {{ r.current_end_date }}</span>
          </li>
        </ul>
      </SectionCard>
    </template>

    <ConfirmDialog
      :open="confirmOpen"
      title="確認開立帳單？"
      :description="`即將開立 ${pickedRows.length} 筆帳單，共 ${money(pickedTotal)}。`"
      confirm-label="確定開立"
      :loading="running"
      @update:open="(v) => { if (!running) confirmOpen = v; }"
      @confirm="confirmRows(pickedRows)"
    />
  </div>
</template>
