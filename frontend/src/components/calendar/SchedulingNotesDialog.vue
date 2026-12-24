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
          <DialogDescription>試排調課時會遵守這些紀錄，刪除後就不再限制。</DialogDescription>
        </DialogHeader>

        <!-- #6468 phase 1: the campus sees its own numbers; shown only once there is something to count. -->
        <p v-if="usage?.proposed > 0" class="tw:m-0 tw:text-sm tw:text-muted-foreground" data-testid="scheduling-usage">
          近 4 週：系統提了 {{ usage.proposed }} 次排法，採用 {{ usage.applied }} 次。
        </p>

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
                  :disabled="loading || !!error || deletingId !== null"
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
import { computed, onBeforeUnmount, ref, watch } from 'vue';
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
const usage = ref(null);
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

// Keep the account that opened this view. Capturing only at click time would
// allow a cached row to be acted on after another tab changed the account.
let stillHere = () => false;

function clearVisit() {
  scopeSeq += 1;
  listSeq += 1;
  enabled.value = false;
  notesCount.value = 0; usage.value = null;
  open.value = false;
  loading.value = false;
  deletingId.value = null;
  error.value = '';
  notes.value = [];
  query.value = '';
}

function current(visit) {
  if (visit !== scopeSeq) return false;
  if (stillHere()) return true;
  clearVisit();
  return false;
}

onBeforeUnmount(clearVisit);

async function apiCall(visit, method, path) {
  const token = await props.getToken();
  if (!current(visit)) return;
  const uncertain = () => new Error('連線中斷或回應不完整，不確定是否已刪除。請按「重新整理」確認最新筆記。');
  const response = await props.fetchImpl(`/api/v1/${path}`, {
    method,
    credentials: 'include',
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  }).catch(() => {
    throw method === 'DELETE' ? uncertain() : new Error('載入排課筆記失敗，請稍後再試。');
  });
  const data = await response.json().catch(() => null);
  if (!current(visit)) return;
  if (!response.ok) {
    if (response.status === 403 || response.status === 401) {
      notes.value = [];
      notesCount.value = 0; usage.value = null;
    }
    if (method === 'DELETE' && response.status >= 500) throw uncertain();
    throw new Error(/[\u4e00-\u9fff]/.test(data?.message || '') ? data.message : '操作未完成，請重新整理後再試。');
  }
  if (method === 'DELETE' && data?.removed !== true) throw uncertain();
  return data;
}

watch(() => Number(props.branchId) || 0, async (campus) => {
  clearVisit();
  if (!campus) return;
  stillHere = captureRequestScope();
  const my = scopeSeq;
  try {
    const answer = await apiCall(my, 'GET', `schedule-chain?branch_id=${campus}`);
    if (!current(my)) return;
    enabled.value = answer?.enabled === true;
    notesCount.value = enabled.value ? Number(answer?.notes_count) || 0 : 0;
    usage.value = enabled.value ? answer?.usage ?? null : null;
  } catch {
    if (current(my)) enabled.value = false;
  }
}, { immediate: true, flush: 'sync' });

function validRows(rows) {
  return Array.isArray(rows) && rows.every(n =>
    Number.isSafeInteger(n?.id) && n.id > 0 && typeof n.student_name === 'string' && typeof n.text === 'string'
  ) && new Set(rows.map(n => n.id)).size === rows.length;
}

async function loadNotes() {
  const campus = Number(props.branchId) || 0;
  if (!campus || !current(scopeSeq) || deletingId.value !== null || loading.value) return;
  const my = scopeSeq;
  const req = ++listSeq;
  loading.value = true;
  error.value = '';
  try {
    const body = await apiCall(my, 'GET', `scheduling-notes?branch_id=${campus}`);
    if (!current(my) || req !== listSeq) return;
    if (!validRows(body?.data)) throw new Error('回應格式異常，請重新整理後再試。');
    notes.value = body.data;
    notesCount.value = body.data.length;
  } catch (e) {
    if (current(my) && req === listSeq) {
      notes.value = [];
      error.value = e?.message || '載入排課筆記失敗，請稍後再試。';
    }
  } finally {
    if (current(my) && req === listSeq) loading.value = false;
  }
}

function openDialog() {
  if (!current(scopeSeq)) return;
  open.value = true;
  query.value = '';
  loadNotes();
}

function handleOpenChange(next) {
  if (!next && deletingId.value !== null) return;
  open.value = next;
}

async function removeNote(note) {
  if (!current(scopeSeq) || !open.value || loading.value || error.value || deletingId.value !== null) return;
  const my = scopeSeq;
  listSeq += 1;
  deletingId.value = note.id;
  try {
    await apiCall(my, 'DELETE', `scheduling-notes/${note.id}?branch_id=${Number(props.branchId)}`);
    if (!current(my)) return;
    notes.value = notes.value.filter((n) => n.id !== note.id);
    notesCount.value = notes.value.length;
  } catch (e) {
    if (current(my)) error.value = e?.message || '刪除失敗，請重新整理後再試。';
  } finally {
    if (current(my)) deletingId.value = null;
  }
}
</script>
