<template>
  <PageShell class="classroom-page tw:min-w-0" data-testid="classroom-page">
    <PageHeader title="教室管理" context="管理目前分校的教室，供排課時選擇地點。" data-guide="classroom-header">
      <template #actions>
        <Button :class="control.page" @click="openAdd">
          <Plus class="tw:size-4" :stroke-width="2" aria-hidden="true" />
          新增教室
        </Button>
      </template>
    </PageHeader>

    <SectionCard title="教室清單" :count="loading || loadError ? null : rooms.length" :aria-busy="loading" data-testid="classroom-content">
      <div v-if="loading" class="tw:flex tw:flex-col tw:gap-3 tw:px-4 tw:pb-4 tw:md:px-5" role="status" aria-live="polite" data-testid="classroom-loading">
        <span class="tw:sr-only">載入中</span>
        <Skeleton v-for="n in 4" :key="n" class="tw:h-14 tw:w-full" />
      </div>
      <Alert v-else-if="loadError" tone="danger" title="教室清單暫時無法載入，請重試。" class="classroom-error tw:mx-4 tw:mb-4 tw:text-tpl-body tw:md:mx-5">
        <p>{{ loadError }}</p>
        <Button variant="outline" :class="[control.row, 'tw:mt-3 tw:text-foreground']" @click="loadRooms">重試</Button>
      </Alert>
      <div v-else-if="!rooms.length" class="tw:flex tw:flex-col tw:items-center tw:gap-2 tw:py-10 tw:text-center" data-testid="classroom-empty">
        <DoorOpen class="tw:size-8 tw:text-tpl-secondary" :stroke-width="1.75" aria-hidden="true" />
        <p class="tw:text-tpl-list tw:font-bold">目前此分校尚無教室</p>
        <p class="tw:max-w-prose tw:px-5 tw:text-tpl-body tw:text-tpl-secondary">新增教室後，排課時就能直接選擇上課地點。</p>
        <Button variant="outline" :class="[control.row, 'tw:mt-2']" @click="openAdd">新增教室</Button>
      </div>
      <div v-else data-guide="classroom-table">
        <div class="room-table-wrap tw:hidden tw:md:block">
          <Table :class="['room-table', dataTable.table]">
            <TableCaption class="tw:sr-only">目前分校教室清單</TableCaption>
            <TableHeader>
              <TableRow class="tw:hover:bg-transparent">
                <TableHead scope="col" :class="dataTable.head">教室名稱</TableHead>
                <TableHead scope="col" :class="dataTable.numHead">容量</TableHead>
                <TableHead scope="col" :class="dataTable.head">備註</TableHead>
                <TableHead scope="col" :class="dataTable.head">狀態</TableHead>
                <TableHead scope="col" :class="dataTable.head"><span class="tw:sr-only">操作</span></TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="r in rooms" :key="r.id">
                <TableCell :class="[dataTable.cell, 'tw:whitespace-normal tw:[overflow-wrap:anywhere]']"><strong>{{ r.name }}</strong></TableCell>
                <TableCell :class="dataTable.num">{{ r.capacity }}</TableCell>
                <TableCell :class="[dataTable.cell, 'tw:whitespace-normal tw:text-tpl-secondary tw:[overflow-wrap:anywhere]']">{{ r.memo || '—' }}</TableCell>
                <TableCell :class="dataTable.cell"><StatusBadge :tone="statusTone(r)">{{ statusLabel(r) }}</StatusBadge></TableCell>
                <TableCell :class="dataTable.cell">
                  <div class="tw:flex tw:flex-nowrap tw:items-center tw:gap-2">
                    <Button variant="outline" :class="control.row" :aria-label="`編輯教室：${r.name}`" @click="openEdit(r)">編輯</Button>
                    <Button variant="outline" :class="control.row" :aria-label="`${toggleLabel(r)}教室：${r.name}`" :disabled="pendingToggles.has(r.id)" @click="toggleActive(r)">{{ toggleLabel(r) }}</Button>
                    <Button variant="outline" :class="[control.row, dangerButton]" :aria-label="`刪除教室：${r.name}`" @click="confirmDelete(r)">刪除</Button>
                  </div>
                  <p v-if="toggleErrors.has(r.id)" role="alert" :class="rowError">{{ toggleErrors.get(r.id) }}</p>
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
        <ul class="room-mobile-list tw:list-none tw:md:hidden" aria-label="教室清單">
          <li v-for="r in rooms" :key="r.id" class="room-mobile-card tw:flex tw:flex-col tw:gap-3 tw:border-t tw:border-border tw:px-4 tw:py-4">
            <div class="tw:flex tw:items-start tw:justify-between tw:gap-3">
              <strong class="tw:min-w-0 tw:text-tpl-list tw:[overflow-wrap:anywhere]">{{ r.name }}</strong>
              <StatusBadge :tone="statusTone(r)" class="tw:shrink-0">{{ statusLabel(r) }}</StatusBadge>
            </div>
            <dl class="tw:grid tw:gap-2 tw:text-tpl-body">
              <div class="tw:grid tw:grid-cols-[3.5rem_minmax(0,1fr)] tw:gap-2">
                <dt class="tw:font-semibold tw:text-tpl-secondary">容量</dt>
                <dd class="tw:tabular-nums">{{ r.capacity }} 人</dd>
              </div>
              <div class="tw:grid tw:grid-cols-[3.5rem_minmax(0,1fr)] tw:gap-2">
                <dt class="tw:font-semibold tw:text-tpl-secondary">備註</dt>
                <dd class="tw:min-w-0 tw:[overflow-wrap:anywhere]">{{ r.memo || '—' }}</dd>
              </div>
            </dl>
            <div class="tw:grid tw:grid-cols-3 tw:gap-2">
              <Button variant="outline" :class="[control.row, 'tw:px-2']" :aria-label="`編輯教室：${r.name}`" @click="openEdit(r)">編輯</Button>
              <Button variant="outline" :class="[control.row, 'tw:px-2']" :aria-label="`${toggleLabel(r)}教室：${r.name}`" :disabled="pendingToggles.has(r.id)" @click="toggleActive(r)">{{ toggleLabel(r) }}</Button>
              <Button variant="outline" :class="[control.row, dangerButton, 'tw:px-2']" :aria-label="`刪除教室：${r.name}`" @click="confirmDelete(r)">刪除</Button>
            </div>
            <p v-if="toggleErrors.has(r.id)" role="alert" :class="rowError">{{ toggleErrors.get(r.id) }}</p>
          </li>
        </ul>
      </div>
    </SectionCard>

    <!-- Add / edit. The save button stays enabled, so each required field says why nothing was saved. -->
    <FormDialog
      :open="showModal"
      class="tw:[&_[data-slot=dialog-footer]_button]:text-tpl-body"
      :title="editingId ? '編輯教室' : '新增教室'"
      description="標示 * 的欄位必填。"
      :loading="saving"
      @update:open="showModal = $event"
      @submit="onSubmit"
    >
      <div class="tw:flex tw:flex-col tw:gap-4">
        <Alert v-if="saveError" id="classroom-save-error" tone="danger" title="無法儲存教室">
          <p :class="errorDescription">{{ saveError }}</p>
        </Alert>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="classroom-name" :class="fieldLabel">教室名稱 <span class="tw:text-destructive">*</span></Label>
          <Input id="classroom-name" v-model="form.name" :class="fieldControl" placeholder="例如：教室1、201" maxlength="64" required :aria-invalid="nameError ? 'true' : undefined" :aria-describedby="nameError ? 'classroom-name-error' : undefined" />
          <p v-if="nameError" id="classroom-name-error" class="tw:text-tpl-caption tw:text-destructive" role="alert">{{ nameError }}</p>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="classroom-capacity" :class="fieldLabel">容量（人） <span class="tw:text-destructive">*</span></Label>
          <Input id="classroom-capacity" :model-value="form.capacity" :class="fieldControl" type="number" inputmode="numeric" min="1" step="any" placeholder="1" required :aria-invalid="capacityError ? 'true' : undefined" :aria-describedby="capacityError ? 'classroom-capacity-error' : undefined" @update:model-value="setCapacity" />
          <p v-if="capacityError" id="classroom-capacity-error" class="tw:text-tpl-caption tw:text-destructive" role="alert">{{ capacityError }}</p>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="classroom-memo" :class="fieldLabel">備註</Label>
          <Textarea id="classroom-memo" v-model="form.memo" class="tw:min-h-24 tw:resize-y tw:text-[length:var(--tpl-text-body)] tw:md:text-[length:var(--tpl-text-body)]" rows="2" placeholder="選填" maxlength="512" />
        </div>
        <label :for="activeId" class="tw:flex tw:min-h-12 tw:cursor-pointer tw:items-center tw:gap-3 tw:text-tpl-body tw:font-semibold">
          <Checkbox :id="activeId" v-model="form.is_active" class="tw:size-6" />
          {{ editingId ? '啟用' : '啟用（預設勾選）' }}
        </label>
      </div>
    </FormDialog>

    <ConfirmDialog
      :open="deleteOpen"
      title="確認刪除"
      :description="deletingRoom ? `確定要刪除教室「${deletingRoom.name}」嗎？此操作無法復原。` : ''"
      confirm-label="刪除"
      destructive
      :loading="deleting"
      @update:open="onDeleteOpenChange"
      @confirm="onDeleteConfirm"
    >
      <Alert v-if="deleteError" tone="danger">
        <p :class="errorDescription">{{ deleteError }}</p>
      </Alert>
    </ConfirmDialog>
  </PageShell>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { computed, nextTick, reactive, ref, watch, onMounted } from 'vue';
import { DoorOpen, Plus } from 'lucide-vue-next';
import { ConfirmDialog, FormDialog } from '@/components/app-overlay';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PageHeader, PageShell, SectionCard, StatusBadge, control, dataTable } from '@/components/ui/page';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { humanizeApiErrorMessage } from '../lib/humanizeApiErrorMessage';
import { supabase } from '../supabase';

const props = defineProps({
  branchId: { type: Number, default: null },
});

const API_BASE = '/api/v1';
const rooms = ref([]);
const loading = ref(false);
const loadError = ref('');
const showModal = ref(false);
const editingId = ref(null);
const deletingRoom = ref(null);
const deleteOpen = ref(false);
const saving = ref(false);
const deleting = ref(false);
const nameError = ref('');
const capacityError = ref('');
const saveError = ref('');
const deleteError = ref('');
const pendingToggles = reactive(new Set());
const toggleErrors = reactive(new Map());

const form = ref({
  name: '',
  capacity: 1,
  memo: '',
  is_active: true,
});

const dangerButton = 'tw:border-[var(--ds-danger-text)] tw:text-[color:var(--ds-danger-text)] tw:hover:bg-[var(--ds-danger-wash)] tw:hover:text-[color:var(--ds-danger-text)]';
const fieldLabel = 'tw:text-tpl-body tw:font-semibold';
const fieldControl = 'tw:h-12 tw:text-[length:var(--tpl-text-body)] tw:md:text-[length:var(--tpl-text-body)]';
const errorDescription = 'tw:text-tpl-caption tw:[overflow-wrap:anywhere]';
const rowError = `tw:mt-2 tw:text-destructive ${errorDescription}`;
const statusLabel = (r) => (r.is_active ? '啟用' : '停用');
const toggleLabel = (r) => (r.is_active ? '停用' : '啟用');
const statusTone = (r) => (r.is_active ? 'success' : 'neutral');
const activeId = computed(() => (editingId.value ? 'classroom-active-edit' : 'classroom-active-create'));

/** Same token source as rest of app: Laravel session in localStorage (alltrue_session). */
async function getAuthHeaders() {
  const { data: { session } } = await supabase.auth.getSession();
  const token = session?.access_token;
  const headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
  if (token) headers['Authorization'] = `Bearer ${token}`;
  return headers;
}

async function loadRooms() {
  if (props.branchId == null || props.branchId === '') {
    rooms.value = [];
    return;
  }
  loading.value = true;
  loadError.value = '';
  try {
    const h = await getAuthHeaders();
    const res = await fetch(`${API_BASE}/rooms?branch_id=${props.branchId}`, {
      credentials: 'include',
      headers: h,
    });
    if (!res.ok) {
      loadError.value = '教室清單暫時無法載入，請重試。';
      return;
    }
    const data = await res.json();
    if (!Array.isArray(data)) {
      loadError.value = '教室清單暫時無法載入，請重試。';
      return;
    }
    rooms.value = data;
  } catch {
    loadError.value = '教室清單暫時無法載入，請重試。';
  } finally {
    loading.value = false;
  }
}

// Same value the old `v-model.number` produced: a number, or the raw text when it is not one ('' when empty).
function setCapacity(value) {
  const n = parseFloat(value);
  form.value.capacity = Number.isNaN(n) ? value : n;
  capacityError.value = '';
}
// A field's error goes away as soon as that field is edited.
watch(() => form.value.name, () => { nameError.value = ''; });

function clearFieldErrors() {
  nameError.value = '';
  capacityError.value = '';
  saveError.value = '';
}

function openAdd() {
  editingId.value = null;
  form.value = { name: '', capacity: 1, memo: '', is_active: true };
  clearFieldErrors();
  showModal.value = true;
}

function openEdit(r) {
  editingId.value = r.id;
  form.value = {
    name: r.name,
    capacity: r.capacity,
    memo: r.memo || '',
    is_active: r.is_active !== false,
  };
  clearFieldErrors();
  showModal.value = true;
}

async function submit() {
  saveError.value = '';
  // The save button is always enabled: say which field stopped the save, next to that field, and call no API.
  const nameMissing = !String(form.value.name ?? '').trim();
  const capacityMissing = !form.value.capacity || form.value.capacity < 1;
  nameError.value = nameMissing ? '請輸入教室名稱' : '';
  capacityError.value = capacityMissing ? '請輸入至少 1 人的容量' : '';
  if (nameMissing || capacityMissing) {
    document.getElementById(nameMissing ? 'classroom-name' : 'classroom-capacity')?.focus();
    return;
  }
  const id = editingId.value;
  const url = id ? `${API_BASE}/rooms/${id}` : `${API_BASE}/rooms`;
  const method = id ? 'PUT' : 'POST';
  const body = id
    ? { name: form.value.name, capacity: form.value.capacity, memo: form.value.memo || null, is_active: form.value.is_active }
    : { name: form.value.name, capacity: form.value.capacity, campus_id: props.branchId, memo: form.value.memo || null, is_active: form.value.is_active };

  try {
    const res = await fetch(url, {
      method,
      credentials: 'include',
      headers: await getAuthHeaders(),
      body: JSON.stringify(body),
    });
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      await showSaveError(err.message);
      return;
    }
    showModal.value = false;
    await loadRooms();
  } catch (e) {
    await showSaveError(e.message);
  }
}

async function showSaveError(message) {
  saveError.value = humanizeApiErrorMessage(message, '儲存失敗，請再試一次。');
  await nextTick();
  document.getElementById('classroom-save-error')?.scrollIntoView({ block: 'nearest' });
}

// One request at a time: the dialog's buttons are disabled while `saving`, and Enter is ignored too.
async function onSubmit() {
  if (saving.value) return;
  saving.value = true;
  try { await submit(); } finally { saving.value = false; }
}

function confirmDelete(r) {
  deleteError.value = '';
  deletingRoom.value = r;
  deleteOpen.value = true;
}

// The 刪除 button emits both a close request and `confirm` in the same click (order is the library's),
// so the close is decided one tick later: while a delete is running the dialog stays open.
async function onDeleteOpenChange(open) {
  await nextTick();
  if (deleting.value) return;
  deleteOpen.value = open;
  if (!open) deletingRoom.value = null;
}

// A failed delete keeps the dialog open (as before) so the director can retry or cancel.
async function onDeleteConfirm() {
  if (deleting.value || !deletingRoom.value) return;
  deleteError.value = '';
  deleting.value = true;
  try { await doDelete(); } finally { deleting.value = false; }
}

async function doDelete() {
  if (!deletingRoom.value) return;
  const id = deletingRoom.value.id;
  try {
    const res = await fetch(`${API_BASE}/rooms/${id}`, {
      method: 'DELETE',
      credentials: 'include',
      headers: await getAuthHeaders(),
    });
    if (!res.ok) {
      deleteError.value = '刪除失敗，請再試一次。';
      return;
    }
    deleteOpen.value = false;
    deletingRoom.value = null;
    await loadRooms();
  } catch (e) {
    deleteError.value = humanizeApiErrorMessage(e.message, '刪除失敗，請再試一次。');
  }
}

async function toggleActive(r) {
  if (pendingToggles.has(r.id)) return;
  pendingToggles.add(r.id);
  toggleErrors.delete(r.id);
  const next = !r.is_active;
  try {
    const res = await fetch(`${API_BASE}/rooms/${r.id}`, {
      method: 'PUT',
      credentials: 'include',
      headers: await getAuthHeaders(),
      body: JSON.stringify({ is_active: next }),
    });
    if (!res.ok) {
      toggleErrors.set(r.id, '更新失敗，請再試一次。');
      return;
    }
    r.is_active = next;
  } catch (e) {
    toggleErrors.set(r.id, humanizeApiErrorMessage(e.message, '更新失敗，請再試一次。'));
  } finally {
    pendingToggles.delete(r.id);
  }
}

watch(() => props.branchId, () => {
  toggleErrors.clear();
  loadRooms();
}, { immediate: true });
onMounted(() => loadRooms());
</script>
