<template>
  <Dialog :open="true" @update:open="requestClose">
    <DialogContent
      :show-close-button="false"
      class="tw:max-h-[calc(100dvh-env(safe-area-inset-top)-env(safe-area-inset-bottom)-2rem)] tw:overflow-y-auto tw:sm:max-w-lg"
      @close-auto-focus="restoreTrigger"
    >
      <DialogHeader class="tw:grid tw:grid-cols-[minmax(0,1fr)_auto] tw:items-start tw:gap-3 tw:text-left">
        <div class="tw:min-w-0">
          <DialogTitle class="tw:text-tpl-unit">匯出學習評量圖</DialogTitle>
          <DialogDescription class="tw:mt-2 tw:text-tpl-caption tw:text-tpl-secondary">
              選擇日期區間後，為每位學生產出一張已核准評量的報告圖片。
          </DialogDescription>
            <p v-if="scopeLabel" class="tw:mt-2 tw:text-tpl-caption tw:[overflow-wrap:anywhere]">
              匯出範圍：{{ scopeLabel }}
            </p>
        </div>
        <DialogClose as-child>
          <Button type="button" variant="ghost" class="tw:size-11 tw:p-0" aria-label="關閉">
            <X aria-hidden="true" />
          </Button>
        </DialogClose>
      </DialogHeader>

      <form class="tw:grid tw:min-w-0 tw:gap-4" novalidate @submit.prevent="executeExport">
        <div class="tw:grid tw:grid-cols-1 tw:gap-3 tw:sm:grid-cols-2">
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <label :for="startId" class="tw:text-tpl-caption tw:text-tpl-secondary">開始日期</label>
            <Input :id="startId" v-model="exportForm.startDate" type="date" :disabled="loading" class="tw:h-11 tw:text-tpl-body tw:md:text-tpl-body" required />
          </div>
          <div class="tw:grid tw:min-w-0 tw:gap-1">
            <label :for="endId" class="tw:text-tpl-caption tw:text-tpl-secondary">結束日期</label>
            <Input :id="endId" v-model="exportForm.endDate" type="date" :disabled="loading" class="tw:h-11 tw:text-tpl-body tw:md:text-tpl-body" required />
          </div>
        </div>

        <Alert v-if="errorMessage" tone="danger" ref="errorNotice" tabindex="-1">
          <p class="tw:text-tpl-body">{{ errorMessage }}</p>
        </Alert>
        <div v-else-if="loading" class="tw:grid tw:gap-2">
          <progress :value="exportForm.progressTotal ? exportForm.progressCompleted : undefined" :max="exportForm.progressTotal || 1" aria-label="匯出進度" class="tw:w-full tw:accent-primary" />
          <p role="status" class="tw:text-tpl-caption tw:text-tpl-secondary tw:[overflow-wrap:anywhere]">
            <template v-if="exportForm.progressTotal">
              正在匯出 {{ exportForm.progressCurrent }}（{{ exportForm.progressCompleted }}/{{ exportForm.progressTotal }}）…
            </template>
            <template v-else>正在查詢已核准評量…</template>
          </p>
        </div>
        <Alert v-else-if="exportForm.status === 'done'" :tone="exportForm.errorNames.length ? 'warning' : 'success'">
          <p v-if="exportForm.errorNames.length === 0" class="tw:text-tpl-body">全部匯出完成！共 {{ exportForm.progressCompleted }} 位學生。</p>
          <p v-else class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">匯出完成，但 {{ exportForm.errorNames.join('、') }} 匯出失敗。</p>
        </Alert>
        <Alert v-else-if="exportForm.status === 'empty'">
          <p class="tw:text-tpl-body">此日期區間內沒有評量資料。</p>
        </Alert>

        <DialogFooter class="tw:flex-col tw:border-t tw:pt-3">
          <DialogClose as-child>
            <Button type="button" variant="outline" :class="control.row">{{ exportForm.status === 'done' ? '完成' : '取消' }}</Button>
          </DialogClose>
          <Button type="submit" :class="control.row" :disabled="loading" :aria-busy="loading || undefined">
            {{ loading ? '匯出中…' : exportForm.status === 'done' ? '重新匯出' : '開始匯出' }}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>

<script setup>
// Export-cards modal of LearningRecordsPage. Mounted with v-if, so each open starts from a fresh form.
import { trackedFetch as fetch } from '../../lib/loadingBar';
import { computed, nextTick, onBeforeUnmount, reactive, ref, useId, watch } from 'vue';
import { X } from 'lucide-vue-next';
import { supabase } from '../../supabase';
import { exportStudentCards } from '../../lib/learningRecordExport';
import { applyLearningStudent, matchesLearningStudent } from '../../lib/learningRecordStudent';
import { formatLocalDate, localTodayYmd } from '../../lib/learningRecordDate';
import { Alert } from '../ui/alert';
import { Button } from '../ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../ui/dialog';
import { Input } from '../ui/input';
import { control } from '../ui/page';

const props = defineProps({
  branchId: [Number, String],
  studentName: { type: String, default: '' },
  studentId: { type: Number, default: null },
  studentClassIds: { type: Array, default: () => [] },
  studentLabel: { type: String, default: '' },
  returnFocus: Object,
});
const emit = defineEmits(['close']);

const getToken = async () => {
  const { data: { session } } = await supabase.auth.getSession();
  return session?.access_token;
};

const monthStart = (() => {
  const d = new Date();
  d.setDate(1);
  return formatLocalDate(d);
})();

const exportForm = reactive({
  startDate: monthStart,
  endDate: localTodayYmd(),
  status: 'idle', // idle | loading | done | empty
  progressCompleted: 0,
  progressTotal: 0,
  progressCurrent: '',
  errorNames: [],
});

const startId = useId();
const endId = useId();
const loading = computed(() => exportForm.status === 'loading');
const scopeLabel = computed(() => [
  props.studentClassIds.length ? props.studentLabel || '目前選定的課程' : '',
  props.studentId ? `只匯出「${props.studentName}」` : props.studentName ? `符合姓名「${props.studentName}」` : '',
].filter(Boolean).join(' · '));
const errorMessage = ref('');
const errorNotice = ref(null);
let exportRequest = null;
onBeforeUnmount(() => exportRequest?.abort());

watch(() => [exportForm.startDate, exportForm.endDate], () => {
  if (loading.value) return;
  errorMessage.value = '';
  exportForm.status = 'idle';
});

function requestClose(open) {
  if (open) return;
  exportRequest?.abort();
  emit('close');
}

function restoreTrigger(event) {
  if (!props.returnFocus?.isConnected) return;
  event.preventDefault();
  props.returnFocus.focus({ preventScroll: true });
}

async function showError(message) {
  exportForm.status = 'idle';
  errorMessage.value = message;
  await nextTick();
  errorNotice.value?.$el?.focus();
}

const executeExport = async () => {
  if (loading.value) return;
  const { startDate, endDate } = exportForm;
  if (!startDate || !endDate) return showError('請選擇開始與結束日期。');
  if (startDate > endDate) return showError('結束日期不得早於開始日期。');
  errorMessage.value = '';
  exportForm.status = 'loading';
  exportForm.progressCompleted = 0;
  exportForm.progressTotal = 0;
  exportForm.progressCurrent = '';
  exportForm.errorNames = [];
  const controller = new AbortController();
  exportRequest = controller;
  const { signal } = controller;
  const { branchId, studentId, studentName, studentClassIds } = props;

  try {
    const token = await getToken();
    if (signal.aborted) return;
    if (!token) return showError('請重新登入後再匯出。');

    const params = new URLSearchParams();
    if (branchId) params.set('branch_id', branchId);
    applyLearningStudent(params, studentId, studentName);
    if (studentClassIds.length) params.set('student_class_ids', studentClassIds.join(','));
    params.set('start_date', startDate);
    params.set('end_date', endDate);
    params.set('per_page', '200');
    params.set('status', 'approved');

    const allRecords = [];
    let beforeId = 0;
    while (!signal.aborted) {
      params.set('before_id', String(beforeId));
      const res = await fetch(`/api/v1/learning-records?${params.toString()}`, {
        headers: { 'Authorization': `Bearer ${token}` },
        signal,
      });
      if (signal.aborted) return;
      if (!res.ok) return showError('查詢評量資料失敗，請再試一次。');
      const recordsPage = await res.json();
      if (signal.aborted) return;
      if (!matchesLearningStudent(recordsPage.data, studentId)) {
        return showError('查詢評量資料失敗，請再試一次。');
      }
      allRecords.push(...recordsPage.data);
      if (!recordsPage.has_more) break;
      const nextId = Number(recordsPage.next_before_id);
      if (!Number.isSafeInteger(nextId) || nextId <= 0 || (beforeId > 0 && nextId >= beforeId)) {
        return showError('查詢評量資料失敗，請再試一次。');
      }
      beforeId = nextId;
    }

    if (allRecords.length === 0) {
      exportForm.status = 'empty';
      return;
    }

    // Group by student
    const groups = new Map();
    for (const rec of allRecords) {
      const sid = Number(rec.student_id || 0) || null;
      const sname = String(rec.student_name || '').trim() || '未命名學生';
      const key = sid ? `s-${sid}` : `n-${sname}`;
      if (!groups.has(key)) {
        groups.set(key, { key, student_name: sname, student_id: sid, records: [] });
      }
      groups.get(key).records.push(rec);
    }

    const grouped = Array.from(groups.values())
      .map((g) => {
        g.records.sort((a, b) => {
          const ad = String(a.SessionDate || '');
          const bd = String(b.SessionDate || '');
          return ad.localeCompare(bd) || String(a.StartTime || '').localeCompare(String(b.StartTime || ''));
        });
        return g;
      })
      .sort((a, b) => new Intl.Collator('zh-Hant').compare(a.student_name, b.student_name));

    exportForm.progressTotal = grouped.length;

    const dateRange = `${startDate} ~ ${endDate}`;

    const branchNames = { 1: '興隆校', 2: '新店校', 3: '大安校', 4: '木柵校' };
    const branchName = branchNames[Number(branchId)] || '台北全真一對一補習班';

    await exportStudentCards({
      groupedRecords: grouped,
      dateRange,
      branchName,
      signal,
      onProgress: ({ completed, total, current, error }) => {
        exportForm.progressCompleted = completed;
        exportForm.progressTotal = total;
        exportForm.progressCurrent = current;
        if (error) exportForm.errorNames.push(current);
      },
    });

    if (!signal.aborted) exportForm.status = 'done';
  } catch (err) {
    if (signal.aborted) return;
    console.error('Export error:', err);
    await showError('匯出失敗，請再試一次。');
  } finally {
    if (exportRequest === controller) exportRequest = null;
  }
};
</script>
