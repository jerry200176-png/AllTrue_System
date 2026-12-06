<template>
  <PageShell class="subject-settings-page tw:min-w-0" data-testid="subject-settings-page">
    <PageHeader title="科目管理" context="管理目前分校可選用的科目；共用科目由系統預設。" data-guide="subject-settings-header">
      <template #actions>
        <Button :class="control.page" @click="openAdd">
          <Plus class="tw:size-4" :stroke-width="2" aria-hidden="true" />
          新增科目
        </Button>
      </template>
    </PageHeader>

    <SectionCard title="科目清單" :count="loading || loadError ? null : subjects.length" :aria-busy="loading">
      <div v-if="loading" class="tw:flex tw:flex-col tw:gap-3 tw:px-4 tw:pb-4 tw:md:px-5" role="status" aria-live="polite" data-testid="subject-settings-loading">
        <span class="tw:sr-only">載入中...</span>
        <Skeleton v-for="n in 3" :key="n" class="tw:h-14 tw:w-full" />
      </div>
      <Alert v-else-if="loadError" tone="danger" title="無法載入科目列表" class="tw:mx-4 tw:mb-4 tw:text-tpl-body tw:md:mx-5">
        <p>{{ loadError }}</p>
        <Button variant="outline" :class="[control.row, 'tw:mt-3 tw:text-foreground']" @click="load">重試</Button>
      </Alert>
      <template v-else-if="subjects.length">
        <div class="subject-table-wrap tw:hidden tw:md:block">
          <Table :class="['subject-table', dataTable.table]">
            <TableHeader>
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="dataTable.head">科目名稱</TableHead>
                <TableHead scope="col" :class="dataTable.head">類型</TableHead>
                <TableHead scope="col" :class="dataTable.head"><span class="tw:sr-only">操作</span></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="s in subjects" :key="s.id">
                <TableCell :class="[dataTable.cell, 'tw:whitespace-normal tw:[overflow-wrap:anywhere]']"><strong>{{ s.label }}</strong></TableCell>
                <TableCell :class="dataTable.cell"><span class="tw:text-tpl-secondary">{{ typeLabel(s) }}</span></TableCell>
                <TableCell :class="dataTable.cell">
                  <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <Button variant="outline" :class="control.row" :disabled="locked(s)" :title="locked(s) ? '共用科目僅超級管理員可更名' : ''" @click="openEdit(s)">更名</Button>
                    <Button variant="outline" :class="[control.row, dangerButton]" :disabled="locked(s)" :title="locked(s) ? '共用科目僅超級管理員可刪除' : ''" @click="confirmDelete(s)">刪除</Button>
                  </div>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
        <ul class="subject-mobile-list tw:list-none tw:md:hidden" aria-label="科目清單">
          <li v-for="s in subjects" :key="s.id" class="subject-mobile-card tw:flex tw:flex-col tw:gap-3 tw:border-t tw:border-border tw:px-4 tw:py-4">
            <div class="tw:flex tw:items-start tw:justify-between tw:gap-3">
              <strong class="tw:min-w-0 tw:text-tpl-list tw:[overflow-wrap:anywhere]">{{ s.label }}</strong>
              <span class="tw:shrink-0 tw:text-tpl-caption tw:text-tpl-secondary">{{ typeLabel(s) }}</span>
            </div>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-end tw:gap-2">
              <Button variant="outline" :class="control.row" :disabled="locked(s)" :title="locked(s) ? '共用科目僅超級管理員可更名' : ''" @click="openEdit(s)">更名</Button>
              <Button variant="outline" :class="[control.row, dangerButton]" :disabled="locked(s)" :title="locked(s) ? '共用科目僅超級管理員可刪除' : ''" @click="confirmDelete(s)">刪除</Button>
            </div>
          </li>
        </ul>
      </template>
      <div v-else class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:py-10 tw:text-center" data-testid="subject-settings-empty">
        <BookOpen class="tw:size-8 tw:text-tpl-secondary" :stroke-width="1.75" aria-hidden="true" />
        <p class="tw:text-tpl-list tw:font-bold">目前沒有科目資料</p>
        <p class="tw:max-w-prose tw:px-5 tw:text-tpl-body tw:text-tpl-secondary">新增第一個分校科目後，課程建立時就能選用。</p>
      </div>
    </SectionCard>

    <!-- Add / rename. Enter and the save button both submit the form, so they share one pending guard (#4488). -->
    <FormDialog
      :open="showModal"
      class="tw:[&_[data-slot=dialog-footer]_button]:text-tpl-body"
      :title="editingId ? '科目更名' : '新增科目'"
      description="最多 16 個字。"
      size="sm"
      :loading="saving"
      @update:open="showModal = $event"
      @submit="onSubmit"
    >
      <div class="tw:flex tw:flex-col tw:gap-2">
        <Label for="subject-name" class="tw:text-tpl-body tw:font-semibold">科目名稱 <span class="tw:text-destructive">*</span></Label>
        <Input id="subject-name" v-model="formName" class="tw:h-12 tw:text-[length:var(--tpl-text-body)] tw:md:text-[length:var(--tpl-text-body)]" placeholder="例如：程式設計" maxlength="16" required :aria-invalid="formError ? 'true' : undefined" :aria-describedby="formError ? 'subject-name-error' : undefined" />
        <p v-if="formError" id="subject-name-error" class="tw:text-tpl-caption tw:text-destructive" role="alert">{{ formError }}</p>
      </div>
    </FormDialog>

    <ConfirmDialog
      :open="deleteOpen"
      title="確認刪除"
      :description="deletingSubject ? `確定要刪除科目「${deletingSubject.label}」嗎？若有課程使用此科目則無法刪除。` : ''"
      confirm-label="刪除"
      destructive
      :loading="deleting"
      @update:open="onDeleteOpenChange"
      @confirm="onDeleteConfirm"
    >
      <Alert v-if="deleteError" tone="danger">
        <p class="tw:text-tpl-caption tw:[overflow-wrap:anywhere]">{{ deleteError }}</p>
      </Alert>
    </ConfirmDialog>
  </PageShell>
</template>

<script setup>
import { nextTick, ref, watch, onMounted } from 'vue';
import { BookOpen, Plus } from 'lucide-vue-next';
import { ConfirmDialog, FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PageHeader, PageShell, SectionCard, control, dataTable } from '@/components/ui/page';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage';
import { fetchSubjectOptions, createSubject, updateSubject, deleteSubject } from '../lib/subjectsApi';

const props = defineProps({
  branchId: [String, Number],
  userRole: String,
});

const isSuperAdmin = ref(false);
watch(() => props.userRole, (r) => { isSuperAdmin.value = r === 'super_admin'; }, { immediate: true });

const subjects = ref([]);
const loading = ref(false);
const loadError = ref('');
const showModal = ref(false);
const editingId = ref(null);
const formName = ref('');
const formError = ref('');
const deletingSubject = ref(null);
const deleteOpen = ref(false);
const deleteError = ref('');
const saving = ref(false);
const deleting = ref(false);

const dangerButton = 'tw:border-[var(--ds-danger-text)] tw:text-[color:var(--ds-danger-text)] tw:hover:bg-[var(--ds-danger-wash)] tw:hover:text-[color:var(--ds-danger-text)]';
const locked = (s) => !s.campus_id && !isSuperAdmin.value;
const typeLabel = (s) => (s.campus_id ? '分校專屬' : '共用');

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    subjects.value = await fetchSubjectOptions({ branchId: props.branchId });
  } catch (e) {
    subjects.value = [];
    loadError.value = e?.message || '科目列表暫時無法載入，請稍後再試。';
  } finally {
    loading.value = false;
  }
}

function openAdd() {
  editingId.value = null;
  formName.value = '';
  formError.value = '';
  showModal.value = true;
}

function openEdit(s) {
  editingId.value = s.id;
  formName.value = s.label;
  formError.value = '';
  showModal.value = true;
}

async function submit() {
  const name = formName.value.trim();
  if (!name) {
    // Spaces pass the native `required` check: say why nothing was saved and keep the cursor in the field.
    formError.value = '請輸入科目名稱';
    document.getElementById('subject-name')?.focus();
    return false;
  }
  formError.value = '';
  try {
    if (editingId.value) {
      await updateSubject(editingId.value, name);
    } else {
      await createSubject(name, props.branchId);
    }
    showModal.value = false;
    await load();
    return true;
  } catch (e) {
    formError.value = e.message || '操作失敗';
    return false;
  }
}

// One request at a time: the dialog's buttons are disabled while `saving`, and Enter is ignored too.
async function onSubmit() {
  if (saving.value) return;
  saving.value = true;
  try { await submit(); } finally { saving.value = false; }
}

function confirmDelete(s) {
  if (!s.campus_id && !isSuperAdmin.value) return;
  deleteError.value = '';
  deletingSubject.value = s;
  deleteOpen.value = true;
}

// The 刪除 button emits both a close request and `confirm` in the same click (order is the library's),
// so the close is decided one tick later: while a delete is running the dialog stays open.
async function onDeleteOpenChange(open) {
  await nextTick();
  if (deleting.value) return;
  deleteOpen.value = open;
  if (!open) deletingSubject.value = null;
}

// A failed delete keeps the dialog open (as before) so the director can retry or cancel.
async function onDeleteConfirm() {
  if (deleting.value || !deletingSubject.value) return;
  deleteError.value = '';
  deleting.value = true;
  try { await doDelete(); } finally { deleting.value = false; }
}

async function doDelete() {
  if (!deletingSubject.value) return false;
  try {
    await deleteSubject(deletingSubject.value.id);
    deleteOpen.value = false;
    deletingSubject.value = null;
    await load();
    return true;
  } catch (e) {
    deleteError.value = humanizeApiErrorMessage(e.message, '刪除失敗，請再試一次。');
    return false;
  }
}

watch(() => props.branchId, () => { if (props.branchId) load(); });
onMounted(() => { if (props.branchId) load(); });
</script>
