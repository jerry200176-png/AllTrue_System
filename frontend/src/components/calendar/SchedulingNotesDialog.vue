<!--
  #6468 phase 1: visible, editable list of scheduling notes for a pilot campus (no hidden memory).
-->
<template>
  <template v-if="enabled">
    <Button
      type="button"
      variant="outline"
      :class="buttonClass"
      data-testid="scheduling-notes-trigger"
      @click="openDialog"
    >
      排課筆記<template v-if="notesCount > 0">（{{ notesCount }}）</template>
    </Button>

    <Dialog :open="open" @update:open="handleOpenChange">
      <DialogContent class="tw:max-h-[calc(100dvh-2rem)] tw:overflow-y-auto tw:sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>排課筆記</DialogTitle>
          <DialogDescription>試排調課時會遵守這些紀錄；刪除後即不再限制。</DialogDescription>
        </DialogHeader>

        <div class="tw:space-y-3">
          <div v-if="error" role="alert" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:rounded-md tw:border tw:border-destructive/40 tw:bg-destructive/10 tw:p-3 tw:text-sm tw:text-destructive">
            <span>{{ error }}</span>
            <Button type="button" variant="outline" class="tw:min-h-11" :disabled="loading || deletingId !== null" @click="loadNotes">重新整理</Button>
          </div>

          <p v-if="loading && !notes.length" role="status" class="tw:m-0 tw:text-sm tw:text-muted-foreground">載入中…</p>

          <p v-else-if="!loading && !error && !notes.length" class="tw:m-0 tw:text-sm tw:text-muted-foreground" data-testid="scheduling-notes-empty">
            目前沒有排課筆記。試排調課時按「不行」就能記下學生的固定時段或不能上課的時間。
          </p>

          <template v-else-if="notes.length">
            <Input
              v-if="notes.length > 5 || query.trim().length > 0"
              v-model="query"
              type="search"
              class="tw:h-11"
              placeholder="搜尋學生或條件…"
              aria-label="搜尋排課筆記"
              autocomplete="off"
              data-testid="scheduling-notes-search"
            />

            <p v-if="!filteredNotes.length" class="tw:m-0 tw:text-sm tw:text-muted-foreground">沒有符合條件的排課筆記。</p>

            <ul v-else class="tw:m-0 tw:list-none tw:divide-y tw:divide-border tw:rounded-md tw:border tw:border-border tw:p-0" aria-label="本分校排課筆記清單" data-testid="scheduling-notes-list">
              <li
                v-for="note in filteredNotes"
                :key="note.id"
                class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:p-3 tw:text-sm"
                data-testid="scheduling-note-item"
              >
                <span class="tw:min-w-0 tw:break-words">
                  <strong>{{ note.student_name }}</strong>：{{ note.text }}
                </span>
                <Button
                  type="button"
                  variant="outline"
                  class="tw:min-h-11 tw:shrink-0"
                  :disabled="loading || deletingId !== null"
                  :aria-label="`刪除筆記：${note.student_name} ${note.text}`"
                  @click="removeNote(note)"
                >
                  {{ deletingId === note.id ? '刪除中…' : '刪除' }}
                </Button>
              </li>
            </ul>
          </template>
        </div>

        <DialogFooter>
          <Button type="button" variant="outline" class="tw:min-h-11" :disabled="deletingId !== null" @click="open = false">關閉</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </template>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { captureRequestScope } from '../../lib/requestScope.js';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../ui/dialog';
import { Input } from '../ui/input';

const props = defineProps({
  branchId: { type: [Number, String], default: null },
  getToken: { type: Function, required: true },
  buttonClass: { type: [String, Array, Object], default: '' },
  fetchImpl: { type: Function, default: (...args) => fetch(...args) },
});

const enabled = ref(false);
const notesCount = ref(0);
const open = ref(false);
const loading = ref(false);
const deletingId = ref(null);
const error = ref('');
const notes = ref([]);
const query = ref('');

let scopeSeq = 0;
let listSeq = 0;

const filteredNotes = computed(() => {
  const q = query.value.trim().toLowerCase();
  if (!q) return notes.value;
  return notes.value.filter((n) => `${n.student_name} ${n.text}`.toLowerCase().includes(q));
});

async function apiCall(method, path) {
  const token = await props.getToken();
  const response = await props.fetchImpl(`/api/v1/${path}`, {
    method,
    credentials: 'include',
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  const data = await response.json().catch(() => {
    if (response.ok) throw new Error('回應格式異常，請重新整理後再試。');
    return {};
  });
  if (!response.ok) {
    throw new Error(/[\u4e00-\u9fff]/.test(data?.message || '') ? data.message : '操作未完成，請稍後再試。');
  }
  return data;
}

watch(() => Number(props.branchId) || 0, async (campus) => {
  const my = ++scopeSeq;
  listSeq += 1;
  enabled.value = false;
  notesCount.value = 0;
  open.value = false;
  loading.value = false;
  deletingId.value = null;
  error.value = '';
  notes.value = [];
  query.value = '';
  if (!campus) return;
  try {
    const answer = await apiCall('GET', `schedule-chain?branch_id=${campus}`);
    if (my !== scopeSeq) return;
    enabled.value = answer?.enabled === true;
    notesCount.value = enabled.value ? Number(answer?.notes_count) || 0 : 0;
  } catch {
    if (my === scopeSeq) enabled.value = false;
  }
}, { immediate: true });

async function loadNotes() {
  const campus = Number(props.branchId) || 0;
  if (!campus) return;
  const my = scopeSeq;
  const req = ++listSeq;
  loading.value = true;
  error.value = '';
  try {
    const body = await apiCall('GET', `scheduling-notes?branch_id=${campus}`);
    if (my !== scopeSeq || req !== listSeq) return;
    const rows = Array.isArray(body?.data) ? body.data : [];
    notes.value = rows;
    notesCount.value = rows.length;
  } catch (e) {
    if (my === scopeSeq && req === listSeq) error.value = e?.message || '載入排課筆記失敗，請稍後再試。';
  } finally {
    if (my === scopeSeq && req === listSeq) loading.value = false;
  }
}

function openDialog() {
  open.value = true;
  query.value = '';
  loadNotes();
}

function handleOpenChange(next) {
  if (!next && deletingId.value !== null) return;
  open.value = next;
}

async function removeNote(note) {
  if (loading.value || deletingId.value !== null) return;
  const my = scopeSeq;
  listSeq += 1;
  const sameVisit = captureRequestScope();
  deletingId.value = note.id;
  error.value = '';
  try {
    const token = await props.getToken();
    if (my !== scopeSeq || !sameVisit()) {
      error.value = '畫面已切換，這次沒有刪除。';
      return;
    }
    const response = await props.fetchImpl(`/api/v1/scheduling-notes/${note.id}`, {
      method: 'DELETE',
      credentials: 'include',
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    }).catch(() => {
      throw new Error('連線中斷，不確定是否已刪除。請按「重新整理」確認最新筆記。');
    });
    const data = await response.json().catch(() => (response.ok ? {} : {}));
    if (my !== scopeSeq) return;
    if (!response.ok) {
      throw new Error(/[\u4e00-\u9fff]/.test(data?.message || '') ? data.message : '刪除失敗，請重新整理後再試。');
    }
    notes.value = notes.value.filter((n) => n.id !== note.id);
    notesCount.value = notes.value.length;
  } catch (e) {
    if (my === scopeSeq) error.value = e?.message || '刪除失敗，請重新整理後再試。';
  } finally {
    if (my === scopeSeq) deletingId.value = null;
  }
}
</script>
