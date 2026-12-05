<template>
  <div class="bmp-page tw:min-w-0 tw:px-[calc(var(--ds-space-4)-10px)] tw:md:px-0">
    <PageHeader title="家長 LINE 綁定" :context="headerDescription" class="tw:mb-3" />

    <div role="search" aria-label="綁定篩選" class="tw:mb-3 tw:grid tw:min-w-0 tw:grid-cols-2 tw:items-end tw:gap-2 tw:sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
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
        </select>
      </div>
    </div>

    <div class="tw:mb-3 tw:grid tw:min-w-0 tw:grid-cols-2 tw:items-start tw:gap-x-2">
      <details class="bmp-disclosure tw:text-tpl-caption tw:[&[open]]:col-span-2 tw:md:[&[open]]:col-span-1" data-guide="binding-stats">
        <summary>綁定率 <span class="tw:ml-1 tw:tabular-nums">{{ bindingRateLabel }}</span></summary>
        <StatStrip aria-label="LINE 綁定統計" class="tw:mb-2 tw:lg:grid-cols-2 tw:lg:grid-flow-row">
          <StatItem label="已綁定 LINE" :value="displayBoundCount" />
          <StatItem label="綁定率" :value="bindingRateLabel" :sub="stats ? `${stats.bound_count}/${stats.student_total}` : ''" />
          <StatItem label="未驗證綁定" :value="displayUnverifiedCount" sub="待家長完成驗證" />
          <StatItem label="總活躍學生" :value="displayStudentTotal" sub="含未綁定" />
        </StatStrip>
      </details>

      <!-- 主任處理家長綁定問題的對照表；訊息文字對應 LineWebhookController 的回覆。 -->
      <details class="bmp-disclosure bmp-guide tw:text-tpl-caption tw:[&[open]]:col-span-2 tw:md:[&[open]]:col-span-1" data-testid="binding-guide">
        <summary>家長綁不上怎麼辦</summary>
        <p>家長加入分校 LINE 官方帳號，傳「綁定 學生姓名 家長手機」，例：綁定 王小明 0912345678。</p>
        <dl>
          <div><dt>家長收到「找不到相符的資料」</dt><dd>為保護學生資料，這句不會說明是姓名還是手機不符，也不會說學生在不在系統裡。到「學生管理」逐項核對：學生姓名和家長輸入的是否一致；家長手機有沒有登記、和家長輸入的是否一致（沒登記就補上；登記錯了，請回報超級管理員更正）。改好後請家長再傳一次。都對還是失敗：先確認學生現在在哪個分校上課。分校登錯（例如轉校後沒改），請回報超級管理員更正學生的分校，改好後再請家長傳一次；確定在別的分校上課，才請家長改用該分校的 LINE 官方帳號。</dd></div>
          <div><dt>同一學生在兩個分校都有綁定</dt><dd>記下學生姓名與兩個分校，回報超級管理員處理。</dd></div>
          <div><dt>家長換了手機號碼</dt><dd>請回報超級管理員更新家長手機。LINE 帳號沒變的話，現有綁定照常有效，不用解除或重綁；之後重新綁定或其他家長綁定都要用新號碼。</dd></div>
          <div><dt>家長換了 LINE 帳號</dt><dd>請回報超級管理員處理舊帳號，不要自己在下方清單解除；處理好後再請家長用新帳號綁定。</dd></div>
        </dl>
      </details>
    </div>

    <!-- 狀態區塊 -->
    <AtSkeleton v-if="loading" rows="4" />
    <div v-else-if="loadError" class="bmp-state">
      <AtInlineAlert tone="danger" title="無法載入綁定資料">
        <p>{{ loadError }}</p>
        <template #action>
          <AtButton shape="rect" size="sm" variant="ghost" @click="refresh">重試</AtButton>
        </template>
      </AtInlineAlert>
    </div>
    <AtEmpty
      v-else-if="list.length === 0"
      icon="link_off"
      title="沒有符合條件的綁定"
      description="調整搜尋或篩選條件後再試；尚未有任何學生綁定 LINE 時也會顯示此狀態。"
    />

    <!-- 同一筆綁定資料：桌面保留表格，窄螢幕改為可掃讀的作業卡片。 -->
    <div v-else>
      <p class="tw:mb-2 tw:text-tpl-caption tw:tabular-nums tw:text-tpl-secondary">列表 {{ list.length }} 筆</p>
      <div class="bmp-table-wrap bmp-desktop-table">
        <table class="bmp-table" data-guide="binding-table">
        <thead>
          <tr>
            <th style="width:110px">學生</th>
            <th>LINE ID</th>
            <th style="width:90px">分校</th>
            <th style="width:120px">綁定時間</th>
            <th style="width:100px">狀態</th>
            <th style="width:96px; text-align:right">操作</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in list" :key="row.id">
            <td>
              <div class="bmp-student">
                <span class="bmp-avatar">{{ (row.student_name || '?')[0] }}</span>
                <strong>{{ row.student_name || `#${row.student_id}` }}</strong>
              </div>
            </td>
            <td>
              <code class="bmp-line-id">{{ row.line_user_id_masked || '—' }}</code>
            </td>
            <td>{{ row.campus_name || `#${row.campus_id}` }}</td>
            <td class="bmp-tabular">{{ formatDateTime(row.bound_at) }}</td>
            <td>
              <AtBadge :tone="isVerified(row) ? 'success' : 'warning'" :label="isVerified(row) ? '已驗證' : '未驗證'" />
            </td>
            <td style="text-align:right">
              <AtIconButton
                icon="link_off"
                :label="`解除 ${row.student_name || ''} 的綁定`"
                variant="danger"
                :disabled="isUnbindPending(row)"
                @click="openUnbindDialog(row, $event)"
              />
            </td>
          </tr>
        </tbody>
        </table>
      </div>

      <div class="bmp-mobile-list" aria-label="LINE 綁定清單">
        <article v-for="row in list" :key="row.id" class="bmp-mobile-card">
          <div class="bmp-mobile-card__head">
            <div class="bmp-student">
              <span class="bmp-avatar">{{ (row.student_name || '?')[0] }}</span>
              <strong>{{ row.student_name || `#${row.student_id}` }}</strong>
            </div>
            <AtBadge :tone="isVerified(row) ? 'success' : 'warning'" :label="isVerified(row) ? '已驗證' : '未驗證'" />
          </div>
          <dl class="bmp-mobile-details">
            <div><dt>LINE ID</dt><dd><code class="bmp-line-id">{{ row.line_user_id_masked || '—' }}</code></dd></div>
            <div><dt>分校</dt><dd>{{ row.campus_name || `#${row.campus_id}` }}</dd></div>
            <div><dt>綁定時間</dt><dd class="bmp-tabular">{{ formatDateTime(row.bound_at) }}</dd></div>
          </dl>
          <AtButton
            class="bmp-mobile-card__action"
            shape="rect"
            variant="danger"
            icon="link_off"
            :disabled="isUnbindPending(row)"
            @click="openUnbindDialog(row, $event)"
          >解除此筆綁定</AtButton>
        </article>
      </div>

      <!-- 分頁在兩種版面共用，避免窄螢幕遺失後續資料。 -->
      <div v-if="pagination.lastPage > 1" class="bmp-pagination">
        <AtButton shape="rect" size="sm" variant="ghost" :disabled="page <= 1" @click="changePage(page - 1)">上一頁</AtButton>
        <span class="bmp-page-info">第 {{ page }} / {{ pagination.lastPage }} 頁（共 {{ pagination.total }} 筆）</span>
        <AtButton shape="rect" size="sm" variant="ghost" :disabled="page >= pagination.lastPage" @click="changePage(page + 1)">下一頁</AtButton>
      </div>
    </div>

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
            <dt>分校</dt><dd class="tw:m-0 tw:[overflow-wrap:anywhere]">{{ unbindTarget?.campus_name || `#${unbindTarget?.campus_id}` }}</dd>
            <dt>LINE ID</dt><dd class="tw:m-0 tw:[overflow-wrap:anywhere]">{{ unbindTarget?.line_user_id_masked || '—' }}</dd>
          </dl>
          <Alert v-if="unbindError" tone="danger" class="tw:[overflow-wrap:anywhere]">{{ unbindError }}</Alert>
        </div>
        <AlertDialogFooter class="tw:flex-row tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-border tw:p-4">
          <AlertDialogCancel :class="control.row" :disabled="unbinding">取消</AlertDialogCancel>
          <Button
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
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { RefreshCw } from 'lucide-vue-next';
import { branches, getBranchName } from '../lib/useBranches';
import {
  fetchBindings,
  fetchBindingStats,
  unbindBinding,
} from '../lib/bindingsApi';
import { Alert } from '../components/ui/alert';
import {
  AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '../components/ui/alert-dialog';
import { Button } from '../components/ui/button';
import { control, PageHeader, StatItem, StatStrip } from '../components/ui/page';
import AtButton from '../components/design-system/AtButton.vue';
import AtSkeleton from '../components/design-system/AtSkeleton.vue';
import AtEmpty from '../components/design-system/AtEmpty.vue';
import AtInlineAlert from '../components/design-system/AtInlineAlert.vue';
import AtBadge from '../components/design-system/AtBadge.vue';
import AtIconButton from '../components/design-system/AtIconButton.vue';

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
const unbinding = ref(false);
const unbindError = ref('');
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
    const msg = e?.payload?.message || e?.message || '無法載入綁定清單';
    loadError.value = (e?.status === 404 || e?.status === 500)
      ? `後端綁定 API 尚未上線（HTTP ${e.status}）。此頁依賴 W31 P1-2 端點，合併後即可使用。`
      : msg;
  } finally {
    if (seq === listRequestSeq) loading.value = false;
  }
}

function refresh() { load(); loadStats(); }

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
  if (unbinding.value) return;
  unbindTarget.value = null;
}
function restoreUnbindFocus(event) {
  event.preventDefault();
  const trigger = unbindTrigger.value;
  (trigger?.isConnected && !trigger.disabled ? trigger : searchField.value)?.focus();
}
async function confirmUnbind() {
  const target = unbindTarget.value;
  if (!target || isUnbindPending(target) || target.viewedCampusId !== activeCampusId.value) return;
  const id = String(target.id);
  pendingUnbindIds.add(id);
  unbinding.value = true;
  unbindError.value = '';
  try {
    await unbindBinding(target.id);
    if (unbindTarget.value === target) unbindTarget.value = null;
    completedUnbind.value = { id, campusId: Number(target.campus_id) };
  } catch (e) {
    if (bindingPageMounted && unbindTarget.value === target) {
      unbindError.value = e?.payload?.message || e?.message || '解除綁定失敗，請稍後再試';
    }
  } finally {
    pendingUnbindIds.delete(id);
    unbinding.value = false;
  }
}

watch(completedUnbind, ({ id, campusId }) => {
  if (activeCampusId.value !== null && activeCampusId.value !== campusId) return;
  list.value = list.value.filter((row) => String(row.id) !== id);
  // A pending list response can include the binding that was just removed.
  if (loading.value || list.value.length === 0) void load();
  void loadStats();
}, { flush: 'sync' });

watch(activeCampusId, () => {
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

<style scoped>
.bmp-page {
  max-width: 1180px;
  margin: 0 auto;
}

.bmp-state {
  padding: var(--ds-space-4) 0;
}

.bmp-table-wrap {
  background: var(--ds-surface-1);
  border: var(--ds-border-width) solid var(--ds-hairline);
  border-radius: var(--ds-radius-lg);
  overflow-x: auto;
}

.bmp-mobile-list { display: none; }

.bmp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--ds-font-size-base);
}

.bmp-table th {
  text-align: left;
  font-size: var(--ds-font-size-xs);
  font-weight: var(--ds-font-weight-semibold);
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--ds-ink-mute);
  padding: var(--ds-space-3);
  border-bottom: var(--ds-border-width) solid var(--ds-hairline);
  white-space: nowrap;
}

.bmp-table td {
  padding: var(--ds-space-3);
  border-bottom: var(--ds-border-width) solid var(--ds-hairline);
  color: var(--ds-ink);
  vertical-align: middle;
}

.bmp-table tbody tr:hover {
  background: var(--ds-canvas-soft);
}

.bmp-student {
  display: flex;
  align-items: center;
  gap: var(--ds-space-2);
}

.bmp-avatar {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: var(--ds-primary-wash);
  color: var(--ds-primary-text);
  font-weight: var(--ds-font-weight-bold);
  font-size: var(--ds-font-size-sm);
  flex-shrink: 0;
}

.bmp-line-id {
  font-family: 'Courier New', monospace;
  font-size: var(--ds-font-size-sm);
  color: var(--ds-ink-secondary);
  background: var(--ds-surface-0);
  padding: 2px 6px;
  border-radius: var(--ds-radius-sm);
}

.bmp-tabular {
  font-variant-numeric: tabular-nums;
  color: var(--ds-ink-secondary);
  white-space: nowrap;
}

.bmp-pagination {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--ds-space-3);
  padding: var(--ds-space-3);
  flex-wrap: wrap;
}

.bmp-page-info {
  font-size: var(--ds-font-size-sm);
  color: var(--ds-ink-mute);
  font-variant-numeric: tabular-nums;
}

.bmp-mobile-card {
  padding: var(--ds-space-4);
  border: var(--ds-border-width) solid var(--ds-hairline);
  border-radius: var(--ds-radius-lg);
  background: var(--ds-surface-1);
}

.bmp-mobile-card + .bmp-mobile-card { margin-top: var(--ds-space-3); }
.bmp-mobile-card__head { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--ds-space-3); }
.bmp-mobile-details { display: grid; gap: var(--ds-space-2); margin: var(--ds-space-4) 0; }
.bmp-mobile-details > div { display: grid; grid-template-columns: 92px minmax(0, 1fr); gap: var(--ds-space-2); align-items: start; }
.bmp-mobile-details dt { color: var(--ds-ink-mute); font-size: var(--ds-font-size-sm); font-weight: var(--ds-font-weight-semibold); }
.bmp-mobile-details dd { min-width: 0; margin: 0; overflow-wrap: anywhere; color: var(--ds-ink-secondary); }
.bmp-mobile-card__action { width: 100%; min-height: var(--ds-control-height-touch, 44px); }
.bmp-page :deep(.at-btn),
.bmp-page :deep(.at-icon-btn) { min-height: var(--ds-control-height-touch, 44px); }
.bmp-page :deep(.at-icon-btn) { min-width: var(--ds-control-height-touch, 44px); }

.bmp-disclosure {
  min-width: 0;
  color: var(--ds-text-secondary);
}

.bmp-disclosure summary {
  box-sizing: border-box;
  min-height: var(--ds-control-height-touch, 44px);
  padding-block: var(--ds-space-2);
  cursor: pointer;
  font-weight: var(--ds-font-weight-semibold);
  color: var(--ds-text-primary);
}

.bmp-disclosure summary:focus-visible {
  outline: 2px solid var(--ds-primary);
  outline-offset: -2px;
}

.bmp-guide p { margin: var(--ds-space-2) 0; }
.bmp-guide dl { margin: 0; border-top: 1px solid var(--ds-border); }
.bmp-guide dl > div { padding: var(--ds-space-2) 0; border-bottom: 1px solid var(--ds-border); }
.bmp-guide dt { font-weight: var(--ds-font-weight-semibold); color: var(--ds-text-primary); }
.bmp-guide dd { margin: 2px 0 0; line-height: 1.5; }

@media (max-width: 640px) {
  .bmp-desktop-table { display: none; }
  .bmp-mobile-list { display: block; }
  .bmp-pagination { justify-content: space-between; }
}
</style>
