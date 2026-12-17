<template>
  <section
    v-if="visibleCases.length || successNotice || pendingError"
    ref="section"
    class="tw:mb-4 tw:scroll-mt-20"
    tabindex="-1"
    aria-labelledby="teacher-leave-confirm-title"
    data-testid="teacher-leave-confirm-section"
  >
    <Card class="tw:gap-3 tw:py-4">
      <CardHeader class="tw:px-4">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
          <CardTitle id="teacher-leave-confirm-title" class="tw:text-base">待確認學生請假與補課時段</CardTitle>
          <Badge v-if="visibleCases.length > 0" variant="secondary" data-testid="teacher-leave-count">{{ visibleCases.length }} 筆待處理</Badge>
        </div>
        <p v-if="visibleCases.length" class="tw:m-0 tw:text-sm tw:text-muted-foreground">
          可提供補課時段給家長選，或只確認請假，交由分校安排。
        </p>
      </CardHeader>

      <CardContent class="tw:space-y-3 tw:px-4">
        <Alert v-if="pendingError" tone="warning" :title="pendingError" data-testid="teacher-leave-pending-error">
          <Button type="button" variant="outline" size="sm" class="tw:mt-2 tw:min-h-11" :disabled="loadingPending"
            data-testid="teacher-leave-retry-pending" @click="loadPending">
            {{ loadingPending ? '載入中…' : '重新載入待辦' }}
          </Button>
        </Alert>
        <Alert v-else-if="successNotice" tone="success" :title="successNotice" data-testid="teacher-leave-success" />
        <Alert v-if="submitError && !pendingError" tone="danger" :title="submitError" data-testid="teacher-leave-error" />

        <div
          v-for="item in visibleCases"
          :key="item.id"
          class="tw:rounded-md tw:border tw:border-border tw:p-3 tw:space-y-3"
          :data-testid="`teacher-leave-case-${item.id}`"
        >
          <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
            <div class="tw:min-w-0">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <strong class="tw:text-sm">{{ item.student_name || '學生' }}</strong>
                <Badge v-if="item.is_late" variant="outline">遲請假</Badge>
              </div>
              <p v-if="item.lesson" class="tw:m-0 tw:mt-0.5 tw:text-sm tw:tabular-nums tw:text-muted-foreground">
                原課堂：{{ item.lesson.date }} {{ item.lesson.start_time }}–{{ item.lesson.end_time }}
              </p>
            </div>
            <Button
              v-if="activeCaseId !== item.id"
              type="button"
              size="sm"
              class="tw:min-h-11"
              :disabled="submitting || loadingPending"
              :data-testid="`teacher-leave-open-${item.id}`"
              @click="openCase(item)"
            >
              勾選補課時段並確認
            </Button>
          </div>

          <div v-if="activeCaseId === item.id" class="tw:space-y-3 tw:border-t tw:border-border tw:pt-3" :data-testid="`teacher-leave-editor-${item.id}`">
            <p
              v-if="loadingSuggestions"
              class="tw:m-0 tw:text-sm tw:text-muted-foreground"
              role="status"
              data-testid="teacher-leave-loading-suggestions"
            >
              正在查詢補課時段…
            </p>

            <Alert v-else-if="suggestionError" tone="warning" title="補課時段載入失敗" data-testid="teacher-leave-suggestion-error">
              <Button type="button" variant="outline" size="sm" class="tw:mt-2 tw:min-h-11" :disabled="submitting"
                data-testid="teacher-leave-retry-suggestions" @click="readSlots(item)">
                重新載入時段
              </Button>
            </Alert>

            <div v-else-if="suggestedSelections.length > 0" class="tw:space-y-2" data-testid="teacher-leave-suggested-list">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                <span class="tw:text-sm tw:font-medium">可勾選的補課時段（最多 {{ MAX_SLOTS }} 個）</span>
                <span class="tw:text-sm tw:text-muted-foreground">已選 {{ totalSelectedCount }}/{{ MAX_SLOTS }}</span>
              </div>
              <div class="tw:grid tw:grid-cols-1 tw:gap-2 tw:sm:grid-cols-2">
                <label
                  v-for="(sug, idx) in suggestedSelections"
                  :key="`${sug.date}-${sug.start_time}-${sug.end_time}`"
                  class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2 tw:rounded-md tw:border tw:border-border tw:px-3 tw:py-2 tw:text-sm"
                  :data-testid="`suggested-slot-row-${idx}`"
                >
                  <input
                    v-model="sug.selected"
                    type="checkbox"
                    class="tw:h-4 tw:w-4 tw:shrink-0"
                    :disabled="submitting || (!sug.selected && totalSelectedCount >= MAX_SLOTS)"
                    :data-testid="`suggested-slot-${idx}`"
                  />
                  <span class="tw:min-w-0 tw:tabular-nums">
                    <strong>{{ sug.date }} {{ sug.start_time }}–{{ sug.end_time }}</strong>
                    <span v-if="sug.note" class="tw:block tw:text-sm tw:text-muted-foreground">{{ sug.note }}</span>
                  </span>
                </label>
              </div>
            </div>

            <p v-else class="tw:m-0 tw:text-sm tw:text-muted-foreground" data-testid="teacher-leave-no-suggestions">
              這次沒有找到合適的補課時段。
            </p>

            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
              <span class="tw:text-sm tw:font-medium">
                {{ suggestedSelections.length > 0 ? '自行新增其他時段（選填）' : '手動填寫補課時段（選填，最多 5 個）' }}
              </span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                class="tw:min-h-11"
                :disabled="selectedSuggestedCount + draftSlots.length >= MAX_SLOTS || submitting || loadingSuggestions"
                data-testid="teacher-leave-add-slot"
                @click="addSlot(item)"
              >
                新增補課時段（{{ selectedSuggestedCount + draftSlots.length }}/{{ MAX_SLOTS }}）
              </Button>
            </div>

            <div
              v-for="(slot, idx) in draftSlots"
              :key="idx"
              class="tw:grid tw:grid-cols-1 tw:gap-2 tw:sm:grid-cols-4 tw:items-end"
              :data-testid="`teacher-leave-slot-row-${idx}`"
            >
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-xs tw:text-muted-foreground">
                日期
                <input
                  v-model="slot.date"
                  type="date"
                  class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-border tw:bg-background tw:px-2 tw:text-sm tw:text-foreground"
                  :disabled="submitting"
                  :data-testid="`slot-date-${idx}`"
                />
              </label>
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-xs tw:text-muted-foreground">
                開始
                <input
                  v-model="slot.start_time"
                  type="time"
                  class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-border tw:bg-background tw:px-2 tw:text-sm tw:text-foreground"
                  :disabled="submitting"
                  :data-testid="`slot-start-${idx}`"
                />
              </label>
              <label class="tw:flex tw:flex-col tw:gap-1 tw:text-xs tw:text-muted-foreground">
                結束
                <input
                  v-model="slot.end_time"
                  type="time"
                  class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:border-border tw:bg-background tw:px-2 tw:text-sm tw:text-foreground"
                  :disabled="submitting"
                  :data-testid="`slot-end-${idx}`"
                />
              </label>
              <Button
                type="button"
                variant="outline"
                size="sm"
                class="tw:min-h-11"
                :disabled="submitting"
                :data-testid="`slot-remove-${idx}`"
                @click="removeSlot(idx)"
              >
                移除
              </Button>
            </div>

            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
              <Button
                type="button"
                class="tw:min-h-11"
                :disabled="submitting || loadingSuggestions || loadingPending"
                :data-testid="`teacher-leave-submit-${item.id}`"
                @click="submitConfirm(item, false)"
              >
                {{ submitting ? '送出中…' : (totalSelectedCount > 0 ? `送出確認並提供 ${totalSelectedCount} 個補課時段` : '僅確認請假（交分校安排補課）') }}
              </Button>
              <Button
                v-if="totalSelectedCount > 0 || loadingSuggestions"
                type="button"
                variant="outline"
                class="tw:min-h-11"
                :disabled="submitting || loadingPending"
                :data-testid="`teacher-leave-confirm-only-${item.id}`"
                @click="submitConfirm(item, true)"
              >
                僅確認請假（交分校安排）
              </Button>
              <Button
                type="button"
                variant="outline"
                class="tw:min-h-11"
                :disabled="submitting"
                @click="cancelEdit"
              >
                取消
              </Button>
            </div>
          </div>
        </div>
      </CardContent>
    </Card>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { authedFetchRetry401 } from '../lib/authedFetch';
import { useTeacherLeaveCases } from '../composables/useTeacherLeaveCases';
import { Alert } from './ui/alert';
import { Badge } from './ui/badge';
import { Button } from './ui/button';
import { Card, CardContent, CardHeader, CardTitle } from './ui/card';

const MAX_SLOTS = 5;

const {
  visibleCases, cases, pendingError, suggestionError, loadingPending, loadingSuggestions,
  requireRefresh, loadPending: readPending, loadSuggestions, cancelRead,
} = useTeacherLeaveCases();
const section = ref(null);
const activeCaseId = ref(null);
const suggestedSelections = ref([]);
const draftSlots = ref([]);
const submitting = ref(false);
const submitError = ref('');
const successNotice = ref('');
const requestKeys = new Map();

const selectedSuggestedCount = computed(
  () => suggestedSelections.value.filter((s) => s.selected).length,
);

const filledDraftCount = computed(
  () => draftSlots.value.filter((s) => Boolean(s.date)).length,
);

const totalSelectedCount = computed(
  () => selectedSuggestedCount.value + filledDraftCount.value,
);

function getRequestKey(caseId, slots) {
  const selection = JSON.stringify(slots);
  if (requestKeys.get(caseId)?.selection !== selection) {
    const rand = typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID().slice(0, 16)
      : Math.random().toString(36).slice(2, 14);
    requestKeys.set(caseId, { selection, key: `tc-${caseId}-${rand}` });
  }
  return requestKeys.get(caseId).key;
}

async function loadPending() {
  if (submitting.value || loadingPending.value) return;
  await readPending();
  if (pendingError.value) return;
  successNotice.value = '';
  for (const id of requestKeys.keys()) {
    if (!cases.value.some((item) => item.id === id)) requestKeys.delete(id);
  }
  if (!cases.value.some((item) => item.id === activeCaseId.value)) cancelEdit();
}

function blankSlot(item) {
  return {
    date: '',
    start_time: item.lesson?.start_time || '16:00',
    end_time: item.lesson?.end_time || '18:00',
  };
}

function readSlots(item) {
  if (submitting.value || activeCaseId.value !== item.id) return;
  loadSuggestions(item.id, (list) => {
    if (!list) return cancelEdit();
    // A successful retry must not replace an edited time or opt the teacher into extra slots.
    const blank = blankSlot(item);
    const edited = draftSlots.value.length > 1 || draftSlots.value.some((slot) =>
      slot.date || slot.start_time !== blank.start_time || slot.end_time !== blank.end_time);
    suggestedSelections.value = list.slice(0, MAX_SLOTS).map((slot) => ({ ...slot, selected: !edited }));
    if (!edited) draftSlots.value = list.length ? [] : [blank];
  });
}

function openCase(item) {
  if (submitting.value || loadingPending.value) return;
  cancelEdit();
  activeCaseId.value = item.id;
  successNotice.value = '';
  readSlots(item);
}

function addSlot(item) {
  if (selectedSuggestedCount.value + draftSlots.value.length >= MAX_SLOTS) return;
  draftSlots.value.push(blankSlot(item));
}

function removeSlot(idx) {
  draftSlots.value.splice(idx, 1);
}

function cancelEdit() {
  activeCaseId.value = null;
  cancelRead();
  suggestedSelections.value = [];
  draftSlots.value = [];
  submitError.value = '';
}

async function submitConfirm(item, confirmOnly = false) {
  if (submitting.value || pendingError.value || loadingPending.value || activeCaseId.value !== item.id) return;
  if (loadingSuggestions.value && !confirmOnly) return;
  submitError.value = '';
  const cleaned = [];
  if (!confirmOnly) {
    const seen = new Set();
    for (const s of suggestedSelections.value) {
      if (!s.selected) continue;
      const key = `${s.date}|${s.start_time}|${s.end_time}`;
      if (seen.has(key)) continue;
      seen.add(key);
      cleaned.push({ date: s.date, start_time: s.start_time, end_time: s.end_time });
    }
    for (let i = 0; i < draftSlots.value.length; i += 1) {
      const s = draftSlots.value[i];
      if (!s.date) continue;
      if (!s.start_time || !s.end_time) {
        submitError.value = `第 ${i + 1} 個自訂補課時段請填寫完整日期與起訖時間`;
        return;
      }
      if (s.start_time >= s.end_time) {
        submitError.value = `第 ${i + 1} 個自訂補課時段的結束時間必須晚於開始時間`;
        return;
      }
      const normalized = {
        date: s.date,
        start_time: s.start_time.slice(0, 5),
        end_time: s.end_time.slice(0, 5),
      };
      const key = `${normalized.date}|${normalized.start_time}|${normalized.end_time}`;
      if (!seen.has(key)) {
        seen.add(key);
        cleaned.push(normalized);
      }
    }
    if (cleaned.length > MAX_SLOTS) {
      submitError.value = `最多提供 ${MAX_SLOTS} 個補課時段`;
      return;
    }
  }

  if (confirmOnly) cancelRead();
  submitting.value = true;
  const uncertain = '尚未確認送出結果，請先更新待辦。';
  try {
    const res = await authedFetchRetry401(`/api/v1/leave-cases/${item.id}/teacher-confirm`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        request_key: getRequestKey(item.id, cleaned),
        slots: cleaned,
      }),
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      if (res.status === 422) submitError.value = body?.message || '請檢查補課日期與時段。';
      else requireRefresh(uncertain);
      return;
    }
    const expected = cleaned.length ? 'parent_choosing' : 'teacher_confirmed';
    if (body?.data?.id !== item.id || body.data.status !== expected) {
      requireRefresh(uncertain);
      return;
    }
    requestKeys.delete(item.id);
    cases.value = cases.value.filter((c) => c.id !== item.id);
    cancelEdit();
    const who = item.student_name || '學生';
    successNotice.value = cleaned.length > 0
      ? `已確認 ${who} 請假並提供 ${cleaned.length} 個補課時段，等待家長選擇。`
      : `已確認 ${who} 請假，後續將由分校協助安排補課。`;
  } catch {
    requireRefresh(uncertain);
  } finally {
    submitting.value = false;
  }
}

onMounted(loadPending);
function focusCases() {
  section.value?.focus({ preventScroll: true });
  section.value?.scrollIntoView?.({ block: 'start' });
}

defineExpose({
  refresh: loadPending, focusCases, loadingPending, pendingError,
  count: computed(() => visibleCases.value.length),
});
</script>
