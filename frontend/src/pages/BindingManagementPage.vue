<template>
  <div class="bmp-page tw:min-w-0" :class="pageShell">
    <div class="tw:grid tw:min-w-0 tw:gap-2 tw:md:gap-4">
      <PageHeader title="家長 LINE 綁定" :context="headerDescription" />

      <div role="search" aria-label="綁定篩選" class="tw:grid tw:min-w-0 tw:grid-cols-2 tw:items-end tw:gap-2 tw:sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
        <div class="tw:col-span-2 tw:flex tw:min-w-0 tw:items-end tw:gap-2 tw:sm:col-span-1">
          <div class="tw:grid tw:min-w-0 tw:flex-1 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
            <label for="bmp-search">搜尋學生姓名</label>
            <input
              id="bmp-search"
              ref="searchField"
              v-model="filters.studentName"
              type="search"
              :class="filterField"
              placeholder="輸入姓名…"
              @input="onSearchInput"
            />
          </div>
          <Button type="button" variant="outline" size="icon" :class="control.pageIcon" aria-label="重新整理" @click="refresh">
            <RefreshCw class="tw:size-5" aria-hidden="true" />
          </Button>
        </div>
        <div class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          <label for="bmp-campus">分校</label>
          <select
            id="bmp-campus"
            v-model="filters.campusId"
            :class="filterField"
            :disabled="campusFilterLocked"
            @change="page = 1; refresh()"
          >
            <option value="">{{ campusFilterLocked && activeCampusId != null ? getBranchName(activeCampusId) : '全部（限權限）' }}</option>
            <option v-for="b in allBranches" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
        </div>
        <div class="tw:grid tw:min-w-0 tw:gap-1 tw:text-tpl-caption tw:font-semibold">
          <label for="bmp-status">狀態</label>
          <select id="bmp-status" v-model="filters.status" :class="filterField" @change="page = 1; load()">
            <option value="">全部</option>
            <option value="verified">已驗證</option>
            <option value="unverified">未驗證</option>
            <option v-if="isSuperAdmin" value="campus_mismatch">分校不符（轉校舊綁定）</option>
          </select>
        </div>
      </div>

      <div class="tw:grid tw:min-w-0 tw:grid-cols-2 tw:items-start tw:gap-x-2">
        <details class="tw:min-w-0 tw:text-tpl-caption tw:text-tpl-secondary tw:[&[open]]:col-span-2 tw:md:[&[open]]:col-span-1" data-guide="binding-stats">
          <summary :class="disclosure">綁定率 <span class="tw:ml-1 tw:tabular-nums">{{ bindingRateLabel }}</span></summary>
          <StatStrip aria-label="LINE 綁定統計" class="tw:mb-2 tw:lg:grid-cols-2 tw:lg:grid-flow-row">
            <StatItem label="已綁定 LINE" :value="displayBoundCount" />
            <StatItem label="綁定率" :value="bindingRateLabel" :sub="stats ? `${stats.bound_count}/${stats.student_total}` : ''" />
            <StatItem label="未驗證綁定" :value="displayUnverifiedCount" sub="待家長完成驗證" />
            <StatItem label="總活躍學生" :value="displayStudentTotal" sub="含未綁定" />
            <StatItem v-if="isSuperAdmin && Number(stats?.campus_mismatch_count || 0) > 0" label="分校不符舊綁定" :value="stats.campus_mismatch_count" sub="學生已轉校，僅超級管理員可見" />
          </StatStrip>
        </details>

        <!-- 主任處理家長綁定問題的對照表；訊息文字對應 LineWebhookController 的回覆。 -->
        <details class="tw:min-w-0 tw:text-tpl-caption tw:text-tpl-secondary tw:[&[open]]:col-span-2 tw:md:[&[open]]:col-span-1" data-testid="binding-guide">
          <summary :class="disclosure">家長綁不上怎麼辦</summary>
          <p class="tw:my-2">家長加入分校 LINE 官方帳號，傳「綁定 學生姓名 家長手機」，例：綁定 王小明 0912345678。</p>
          <dl class="tw:m-0 tw:border-t tw:border-border tw:[&>div]:border-b tw:[&>div]:border-border tw:[&>div]:py-2 tw:[&_dt]:font-semibold tw:[&_dt]:text-foreground tw:[&_dd]:mx-0 tw:[&_dd]:mt-0.5 tw:[&_dd]:leading-normal">
            <div>
              <dt>家長沒有收到任何回覆</dt>
              <dd>先搜尋學生，核對家長帳號是否已驗證。不要為了測試而解除綁定。若仍查不到，請確認是本分校的 LINE 官方帳號，並提供傳送時間，無須提供電話。</dd>
              <dd v-if="activeCampusId && stats?.recent_line_replies" class="tw:mt-2">
                <strong>本分校近 24 小時的回覆紀錄</strong>
                <p v-if="!stats.recent_line_replies.length" class="tw:m-0">尚無紀錄，無法確認是否收到指令。請管理員到「家長 LINE 通知設定」核對分校 Webhook 網址。</p>
                <template v-else>
                  <p class="tw:m-0">最近三筆，包含本分校其他家庭。只顯示 LINE 處理結果，無法判定個別家長是否收到或綁定成功。</p>
                  <ul class="tw:m-0 tw:list-none tw:p-0">
                    <li v-for="(reply, i) in stats.recent_line_replies" :key="i" class="tw:py-1">
                      <time :datetime="reply.at" class="tw:font-semibold tw:tabular-nums">{{ replyTime(reply.at) }}</time>
                      {{ replyOutcomes[reply.outcome] || replyOutcomes.unknown }}
                    </li>
                  </ul>
                </template>
              </dd>
            </div>
            <div><dt>家長收到「找不到相符的資料」</dt><dd>為保護學生資料，這句不會說明是姓名還是手機不符，也不會說學生在不在系統裡。到「學生管理」逐項核對：學生姓名和家長輸入的是否一致；家長手機有沒有登記、和家長輸入的是否一致（沒登記就補上；登記錯了，請回報超級管理員更正）。改好後請家長再傳一次。都對還是失敗：先確認學生現在在哪個分校上課。分校登錯（例如轉校後沒改），請回報超級管理員更正學生的分校，改好後再請家長傳一次；確定在別的分校上課，才請家長改用該分校的 LINE 官方帳號。</dd></div>
            <div><dt>同一學生在兩個分校都有綁定</dt><dd>記下學生姓名與兩個分校，回報超級管理員處理。</dd></div>
            <div><dt>家長換了手機號碼</dt><dd>請回報超級管理員更新家長手機。LINE 帳號沒變的話，現有綁定照常有效，不用解除或重綁；之後重新綁定或其他家長綁定都要用新號碼。</dd></div>
            <div><dt>家長換了 LINE 帳號</dt><dd>請回報超級管理員處理舊帳號，不要自己在下方清單解除；處理好後再請家長用新帳號綁定。</dd></div>
          </dl>
        </details>
      </div>
    </div>

    <BindingRequestsReview ref="requestsReview" :campus-id="reviewCampusId" @approved="refreshBindings" />

    <SectionCard v-if="loading" role="status" aria-label="載入中" class="tw:grid tw:gap-3 tw:p-4">
      <Skeleton v-for="row in 4" :key="row" class="tw:h-11 tw:motion-reduce:animate-none" aria-hidden="true" />
    </SectionCard>
    <Alert v-else-if="loadError" tone="danger" title="無法載入綁定資料">
      <p class="tw:mt-1 tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ loadError }}</p>
      <Button type="button" variant="outline" :class="control.row" class="tw:mt-2" @click="refresh">重試</Button>
    </Alert>
    <SectionCard v-else-if="list.length === 0" class="tw:px-4 tw:py-6">
      <h3 class="tw:m-0 tw:text-tpl-list tw:font-bold">沒有符合條件的綁定</h3>
      <p class="tw:mt-1 tw:text-tpl-body tw:text-tpl-secondary">可調整搜尋或篩選條件。尚未有學生綁定 LINE 時，清單也會是空的。</p>
    </SectionCard>

    <SectionCard v-else :aria-labelledby="listHeading" data-guide="binding-table">
      <h3 :id="listHeading" class="tw:m-0 tw:px-4 tw:py-3 tw:text-tpl-list tw:font-bold tw:max-md:sr-only">
        綁定清單 <span class="tw:text-tpl-caption tw:font-semibold tw:tabular-nums tw:text-tpl-secondary">{{ list.length }} 筆</span>
      </h3>
      <div class="bmp-desktop-table tw:hidden tw:md:block">
        <Table class="bmp-table" :class="dataTable.table">
          <TableHeader>
            <TableRow>
              <TableHead :class="dataTable.head">學生</TableHead>
              <TableHead :class="dataTable.head">LINE ID</TableHead>
              <TableHead :class="dataTable.head">分校</TableHead>
              <TableHead :class="dataTable.head">綁定時間</TableHead>
              <TableHead :class="dataTable.head">狀態</TableHead>
              <TableHead :class="dataTable.numHead">操作</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow v-for="row in list" :key="row.id">
              <TableCell :class="dataTable.name"><strong>{{ row.student_name || `#${row.student_id}` }}</strong></TableCell>
              <TableCell :class="dataTable.cell"><code :class="maskedId">{{ row.line_user_id_masked || '—' }}</code></TableCell>
              <TableCell :class="dataTable.cell" class="tw:whitespace-normal">
                <span>{{ row.campus_name || `#${row.campus_id}` }}</span>
                <span v-if="row.campus_mismatch" class="tw:block tw:text-tpl-caption tw:text-destructive">舊綁定分校：{{ row.binding_campus_name || (row.binding_campus_id != null ? `#${row.binding_campus_id}` : '未指定分校') }}（已轉校）</span>
              </TableCell>
              <TableCell :class="dataTable.cell" class="tw:whitespace-normal tw:tabular-nums">{{ formatDateTime(row.bound_at) }}</TableCell>
              <TableCell :class="dataTable.cell">
                <StatusBadge :tone="isVerified(row) ? 'success' : 'warning'">{{ isVerified(row) ? '已驗證' : '未驗證' }}</StatusBadge>
              </TableCell>
              <TableCell :class="dataTable.num">
                <Button
                  type="button"
                  variant="outline"
                  size="icon"
                  class="tw:size-11 tw:min-w-11 tw:shadow-none"
                  :aria-label="`解除 ${row.student_name || `#${row.student_id}`} 的綁定`"
                  :disabled="isUnbindPending(row)"
                  @click="openUnbindDialog(row, $event)"
                >
                  <Link2Off aria-hidden="true" />
                </Button>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
      </div>

      <div class="bmp-mobile-list tw:md:hidden">
        <article v-for="row in list" :key="row.id" class="bmp-mobile-card tw:grid tw:min-w-0 tw:gap-3 tw:border-t tw:border-border tw:p-4 tw:first:border-t-0">
          <div class="tw:flex tw:min-w-0 tw:items-start tw:justify-between tw:gap-2">
            <strong class="tw:min-w-0 tw:text-tpl-list tw:[overflow-wrap:anywhere]">{{ row.student_name || `#${row.student_id}` }}</strong>
            <StatusBadge class="tw:shrink-0" :tone="isVerified(row) ? 'success' : 'warning'">{{ isVerified(row) ? '已驗證' : '未驗證' }}</StatusBadge>
          </div>
          <dl class="tw:m-0 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-3 tw:gap-y-1 tw:text-tpl-caption tw:[&_dt]:font-semibold tw:[&_dd]:m-0 tw:[&_dd]:text-tpl-secondary tw:[&_dd]:[overflow-wrap:anywhere]">
            <dt>LINE ID</dt><dd><code :class="maskedId">{{ row.line_user_id_masked || '—' }}</code></dd>
            <dt>分校</dt><dd>{{ row.campus_name || `#${row.campus_id}` }}<span v-if="row.campus_mismatch" class="tw:block tw:text-destructive">舊綁定分校：{{ row.binding_campus_name || (row.binding_campus_id != null ? `#${row.binding_campus_id}` : '未指定分校') }}（已轉校）</span></dd>
            <dt>綁定時間</dt><dd class="tw:tabular-nums">{{ formatDateTime(row.bound_at) }}</dd>
          </dl>
          <Button
            class="bmp-mobile-card__action tw:w-full"
            type="button"
            variant="outline"
            :class="control.row"
            :disabled="isUnbindPending(row)"
            @click="openUnbindDialog(row, $event)"
          >
            <Link2Off aria-hidden="true" />
            解除此筆綁定
          </Button>
        </article>
      </div>

      <template v-if="pagination.lastPage > 1" #footer>
        <nav aria-label="綁定清單分頁" class="bmp-pagination tw:flex tw:w-full tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:md:justify-end">
          <Button type="button" variant="outline" :class="control.row" :disabled="page <= 1" @click="changePage(page - 1)">上一頁</Button>
          <span class="bmp-page-info tw:tabular-nums">第 {{ page }} / {{ pagination.lastPage }} 頁（共 {{ pagination.total }} 筆）</span>
          <Button type="button" variant="outline" :class="control.row" :disabled="page >= pagination.lastPage" @click="changePage(page + 1)">下一頁</Button>
        </nav>
      </template>
    </SectionCard>

    <AlertDialog :open="Boolean(unbindTarget)" @update:open="open => { if (!open) closeUnbindDialog(); }">
      <AlertDialogContent
        class="tw:max-h-[calc(100dvh-2rem)] tw:grid-rows-[auto_minmax(0,1fr)_auto] tw:gap-0 tw:overflow-hidden tw:p-0"
        @close-auto-focus="restoreUnbindFocus"
      >
        <AlertDialogHeader class="tw:px-5 tw:pb-3 tw:pt-4">
          <AlertDialogTitle class="tw:text-tpl-unit">解除 LINE 綁定</AlertDialogTitle>
        </AlertDialogHeader>
        <div class="tw:min-h-0 tw:min-w-0 tw:space-y-3 tw:overflow-y-auto tw:px-5 tw:pb-4">
          <AlertDialogDescription class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">
            確定要解除學生 <strong>{{ unbindTarget?.student_name || `#${unbindTarget?.student_id}` }}</strong>
            的 LINE 綁定嗎？解除後家長將無法再收到該學生的學習通知連結。
          </AlertDialogDescription>
          <dl class="tw:m-0 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-3 tw:gap-y-1 tw:text-tpl-caption">
            <dt>分校</dt><dd class="tw:m-0 tw:[overflow-wrap:anywhere]">{{ unbindTarget?.campus_name || `#${unbindTarget?.campus_id}` }}<span v-if="unbindTarget?.campus_mismatch" class="tw:block tw:text-destructive">舊綁定分校：{{ unbindTarget?.binding_campus_name || (unbindTarget?.binding_campus_id != null ? `#${unbindTarget?.binding_campus_id}` : '未指定分校') }}（已轉校）</span></dd>
            <dt>LINE ID</dt><dd class="tw:m-0 tw:[overflow-wrap:anywhere]">{{ unbindTarget?.line_user_id_masked || '—' }}</dd>
          </dl>
          <Alert v-if="unbindError" tone="danger" class="tw:[overflow-wrap:anywhere]">{{ unbindError }}</Alert>
        </div>
        <AlertDialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:p-4">
          <Button v-if="unbindNeedsCheck" type="button" :class="control.row" @click="closeUnbindDialog">重新查詢清單</Button>
          <AlertDialogCancel v-else :class="control.row" :disabled="unbinding">取消</AlertDialogCancel>
          <Button
            v-if="!unbindNeedsCheck"
            type="button"
            variant="destructive"
            :class="control.row"
            :disabled="unbinding"
            :aria-busy="unbinding || undefined"
            @click="confirmUnbind"
          >確認解除</Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </div>
</template>

<script>
import { reactive, shallowRef } from 'vue';

// A quick return to the directory can remount it before a request settles.
const pendingUnbindIds = reactive(new Set());
const completedUnbind = shallowRef(null);
</script>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, useId, watch } from 'vue';
import { Link2Off, RefreshCw } from 'lucide-vue-next';
import { branches, getBranchName } from '../lib/useBranches';
import {
  fetchBindings,
  fetchBindingStats,
  unbindBinding,
} from '../lib/bindingsApi';
import BindingRequestsReview from '../components/BindingRequestsReview.vue';
import { Alert } from '../components/ui/alert';
import {
  AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '../components/ui/alert-dialog';
import { Button } from '../components/ui/button';
import { control, dataTable, pageShell, PageHeader, SectionCard, StatItem, StatStrip, StatusBadge } from '../components/ui/page';
import { Skeleton } from '../components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../components/ui/table';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  userRole: { type: String, default: 'director' },
  initialStudentName: { type: String, default: '' },
});
const emit = defineEmits(['clear-initial-student']);

const isSuperAdmin = computed(() => props.userRole === 'super_admin');
const campusFilterLocked = computed(() => !isSuperAdmin.value && props.branchId != null);
const allBranches = computed(() => branches.value);
const filterField = 'tw:block tw:min-h-11 tw:min-w-0 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-2.5 tw:text-tpl-body tw:font-normal tw:text-foreground tw:focus-visible:border-ring tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50 tw:disabled:bg-muted';

const disclosure = 'tw:min-h-11 tw:cursor-pointer tw:rounded-md tw:py-2 tw:font-semibold tw:text-foreground tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const maskedId = 'tw:font-mono tw:text-tpl-caption tw:text-tpl-secondary';
const listHeading = useId();

const loading = ref(false);
const loadError = ref('');
const list = ref([]);
const stats = ref(null);
const page = ref(1);
const perPage = 20;
const pagination = ref({ lastPage: 1, total: 0 });
const unbindTarget = ref(null);
const unbindTrigger = ref(null);
const searchField = ref(null);
const requestsReview = ref(null);
const unbinding = ref(false);
const unbindError = ref('');
const unbindNeedsCheck = ref(false);
const replyOutcomes = {
  interrupted: '已收到指令，系統處理中斷。請回報傳送時間',
  accepted: 'LINE 已受理',
  rejected: 'LINE 拒收，請管理員檢查 LINE 設定',
  unknown: '無法確認 LINE 是否受理，請先查綁定清單',
  limited: 'LINE 暫時限制回覆，請稍後再查',
  unconfigured: '請管理員檢查本分校 LINE 設定',
  missing_reply: '這則訊息無法回覆，請核對傳送時間',
};
const replyClock = new Intl.DateTimeFormat('zh-TW', {
  timeZone: 'Asia/Taipei', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
});
const replyTime = value => Number.isFinite(Date.parse(value)) ? replyClock.format(new Date(value)) : '時間待確認';
let bindingPageMounted = true;
onBeforeUnmount(() => { bindingPageMounted = false; });

const filters = ref({ studentName: '', campusId: '', status: '' });
let searchTimer = null;
// #4076: rapid campus switches leave overlapping list/stats requests in flight;
// only the latest generation may write into list/stats (or clear loading).
let listRequestSeq = 0;
let statsRequestSeq = 0;

const activeCampusId = computed(() => {
  if (filters.value.campusId) return Number(filters.value.campusId);
  if (!isSuperAdmin.value && props.branchId != null && props.branchId !== '') return Number(props.branchId);
  return null;
});

// Requests are reviewed one campus at a time: on 「全部」 use the campus chosen in the top bar, never hide them.
const reviewCampusId = computed(() => activeCampusId.value ?? (Number(props.branchId) || null));

// No campus selected (a super admin on 「全部（限權限）」) means no campus_id
// is sent and the list and stats cover every permitted campus (#3945).
const headerDescription = computed(() => (activeCampusId.value == null
  ? '查家長是否已綁定。顯示你有權限的所有分校。'
  : '查家長是否已綁定。只顯示所選分校。'));
const displayBoundCount = computed(() => stats.value?.bound_count ?? '—');
const displayUnverifiedCount = computed(() => stats.value?.unverified_bound_count ?? '—');
const displayStudentTotal = computed(() => stats.value?.student_total ?? '—');
const bindingRateLabel = computed(() => {
  if (!stats.value || !stats.value.student_total) return '—';
  const rate = (stats.value.bound_count / stats.value.student_total) * 100;
  return `${rate.toFixed(1)}%`;
});
function isVerified(row) {
  return Boolean(row.verified_at || row.status === 'verified');
}

function formatDateTime(s) {
  if (!s) return '—';
  try {
    const d = new Date(s);
    if (Number.isNaN(d.getTime())) return String(s);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  } catch { return String(s); }
}

/* ── 資料載入 ── */
async function loadStats() {
  const seq = ++statsRequestSeq;
  stats.value = null; // never show another scope's numbers if this load fails
  try {
    const next = await fetchBindingStats({ campusId: activeCampusId.value });
    if (seq !== statsRequestSeq) return;
    stats.value = next;
  } catch { /* 統計卡失敗不阻擋列表 */ }
}

async function load() {
  const seq = ++listRequestSeq;
  loading.value = true;
  loadError.value = '';
  try {
    const data = await fetchBindings({
      campusId: activeCampusId.value,
      studentName: filters.value.studentName || undefined,
      status: filters.value.status || undefined,
      page: page.value,
      perPage,
    });
    if (seq !== listRequestSeq) return;
    const rows = Array.isArray(data?.data) ? data.data : (Array.isArray(data) ? data : []);
    list.value = rows;
    const meta = data?.meta || data?.pagination || {};
    pagination.value = {
      lastPage: Number(meta.last_page || data.last_page || 1),
      total: Number(meta.total || data.total || rows.length),
    };
    if (page.value > pagination.value.lastPage) {
      page.value = pagination.value.lastPage || 1;
    }
  } catch (e) {
    if (seq !== listRequestSeq) return;
    list.value = [];
    loadError.value = e?.status === 404 || e?.status >= 500
      ? '目前無法讀取綁定清單，請重試。'
      : (e?.payload?.message || e?.message || '無法載入綁定清單');
  } finally {
    if (seq === listRequestSeq) loading.value = false;
  }
}

function refreshBindings() { load(); loadStats(); }
function refresh() { refreshBindings(); requestsReview.value?.load(); }

function onSearchInput() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => { page.value = 1; load(); }, 350);
}

function changePage(p) {
  if (p < 1) return;
  page.value = p;
  load();
}

/* ── 解除綁定 ── */
function isUnbindPending(row) {
  return unbinding.value || pendingUnbindIds.has(String(row.id));
}
function openUnbindDialog(row, event) {
  if (loading.value || loadError.value || isUnbindPending(row)) return;
  unbindTrigger.value = event.currentTarget;
  unbindTarget.value = { ...row, viewedCampusId: activeCampusId.value };
  unbindError.value = '';
}
function closeUnbindDialog() {
  if (unbinding.value || !unbindTarget.value) return;
  unbindTarget.value = null;
  if (unbindNeedsCheck.value) {
    unbindNeedsCheck.value = false;
    refresh();
  }
}
function restoreUnbindFocus(event) {
  event.preventDefault();
  const trigger = unbindTrigger.value;
  (trigger?.isConnected && !trigger.disabled ? trigger : searchField.value)?.focus();
}
async function confirmUnbind() {
  const target = unbindTarget.value;
  if (!target || unbindNeedsCheck.value || isUnbindPending(target) || target.viewedCampusId !== activeCampusId.value) return;
  const id = String(target.id);
  pendingUnbindIds.add(id);
  unbinding.value = true;
  unbindError.value = '';
  try {
    await unbindBinding(target.id);
    if (unbindTarget.value === target) unbindTarget.value = null;
    completedUnbind.value = {
      id,
      campusId: Number(target.campus_id),
      bindingCampusId: target.binding_campus_id != null ? Number(target.binding_campus_id) : null,
    };
  } catch (e) {
    if (bindingPageMounted && unbindTarget.value === target) {
      // Only a definite validation refusal is safe to correct and retry in this dialog.
      unbindNeedsCheck.value = e?.status !== 422;
      unbindError.value = e?.status === 422 ? e?.payload?.message || '資料不符，請重新核對綁定。'
        : [401, 403].includes(e?.status) ? '目前無法解除，請確認登入狀態和分校權限。'
          : e?.status === 404 ? '原綁定已變更，請重新查詢清單。'
            : '還無法確認是否已解除。請先重新查詢清單，核對學生、分校和家長帳號，避免重複操作。';
    }
  } finally {
    pendingUnbindIds.delete(id);
    unbinding.value = false;
  }
}

watch(completedUnbind, ({ id, campusId, bindingCampusId }) => {
  if (activeCampusId.value !== null && activeCampusId.value !== campusId && activeCampusId.value !== bindingCampusId) return;
  list.value = list.value.filter((row) => String(row.id) !== id);
  // A pending list response can include the binding that was just removed.
  if (loading.value || list.value.length === 0) void load();
  void loadStats();
}, { flush: 'sync' });

watch(activeCampusId, () => {
  unbindNeedsCheck.value = false;
  unbindTarget.value = null;
  unbindTrigger.value = null;
  unbindError.value = '';
}, { flush: 'sync' });

watch(() => props.branchId, () => {
  page.value = 1;
  refresh();
});

watch(
  () => props.initialStudentName,
  (name) => {
    const trimmed = String(name || '').trim();
    if (!trimmed) return;
    filters.value.studentName = trimmed.slice(0, 40);
    page.value = 1;
    load();
    emit('clear-initial-student');
  },
  { immediate: true },
);

onMounted(() => { load(); loadStats(); });
</script>
