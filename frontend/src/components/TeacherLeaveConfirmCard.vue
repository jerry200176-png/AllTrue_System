<template>
  <section
    v-if="cases.length > 0 || successNotice"
    class="tw:mb-4"
    aria-labelledby="teacher-leave-confirm-title"
    data-testid="teacher-leave-confirm-section"
  >
    <Card class="tw:gap-3 tw:py-4">
      <CardHeader class="tw:px-4">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
          <CardTitle id="teacher-leave-confirm-title" class="tw:text-base">待確認學生請假與補課時段</CardTitle>
          <Badge v-if="cases.length > 0" variant="secondary" data-testid="teacher-leave-count">{{ cases.length }} 筆待處理</Badge>
        </div>
        <p class="tw:m-0 tw:text-sm tw:text-muted-foreground">
          點開請假案件後，系統會自動篩選不撞堂、不衝堂的可補課時段供勾選；也可留空僅確認請假由分校安排。
        </p>
      </CardHeader>

      <CardContent class="tw:space-y-3 tw:px-4">
        <Alert v-if="successNotice" tone="success" :title="successNotice" data-testid="teacher-leave-success" />
        <Alert v-if="submitError" tone="danger" :title="submitError" data-testid="teacher-leave-error" />

        <div
          v-for="item in cases"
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
              data-testid="teacher-leave-loading-suggestions"
            >
              正在篩選不撞堂、不衝堂的可補課時段…
            </p>

            <div v-else-if="suggestedSelections.length > 0" class="tw:space-y-2" data-testid="teacher-leave-suggested-list">
              <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                <span class="tw:text-sm tw:font-medium">系統篩選的無衝堂時段（可直接勾選，最多 {{ MAX_SLOTS }} 個）</span>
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
              系統暫未篩選出近 14 天內的空檔；您可自行填寫補課時段，或直接點「僅確認請假（交分校安排）」。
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
                :disabled="submitting || loadingSuggestions"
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
                :disabled="submitting"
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
import { Alert } from './ui/alert';
import { Badge } from './ui/badge';
import { Button } from './ui/button';
import { Card, CardContent, CardHeader, CardTitle } from './ui/card';

const MAX_SLOTS = 5;

const cases = ref([]);
const activeCaseId = ref(null);
const loadingSuggestions = ref(false);
const suggestedSelections = ref([]);
const draftSlots = ref([]);
const submitting = ref(false);
const submitError = ref('');
const successNotice = ref('');
const requestKeys = new Map();
const suggestedCache = new Map();

const selectedSuggestedCount = computed(
  () => suggestedSelections.value.filter((s) => s.selected).length,
);

const filledDraftCount = computed(
  () => draftSlots.value.filter((s) => Boolean(s.date)).length,
);

const totalSelectedCount = computed(
  () => selectedSuggestedCount.value + filledDraftCount.value,
);

function getRequestKey(caseId) {
  if (!requestKeys.has(caseId)) {
    const rand = typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID().slice(0, 16)
      : Math.random().toString(36).slice(2, 14);
    requestKeys.set(caseId, `tc-${caseId}-${rand}`);
  }
  return requestKeys.get(caseId);
}

async function loadPending() {
  try {
    const res = await authedFetchRetry401('/api/v1/leave-cases/pending', {
      headers: { Accept: 'application/json' },
    });
    if (!res.ok) return;
    const body = await res.json();
    cases.value = Array.isArray(body?.data) ? body.data : [];
    suggestedCache.clear();
  } catch {
    // Non-blocking secondary queue on TeacherHomePage; keep main work queue undisturbed.
  }
}

function applySuggestions(item, list) {
  const suggestions = Array.isArray(list) ? list.slice(0, MAX_SLOTS) : [];
  suggestedSelections.value = suggestions.map((s) => ({
    date: s.date,
    start_time: String(s.start_time || '').slice(0, 5),
    end_time: String(s.end_time || '').slice(0, 5),
    note: s.note || '',
    selected: true,
  }));
  draftSlots.value = suggestions.length > 0
    ? []
    : [
        {
          date: '',
          start_time: item.lesson?.start_time || '16:00',
          end_time: item.lesson?.end_time || '18:00',
        },
      ];
}

async function openCase(item) {
  activeCaseId.value = item.id;
  submitError.value = '';
  successNotice.value = '';
  suggestedSelections.value = [];
  draftSlots.value = [];

  if (suggestedCache.has(item.id)) {
    loadingSuggestions.value = false;
    applySuggestions(item, suggestedCache.get(item.id));
    return;
  }

  loadingSuggestions.value = true;
  try {
    const res = await authedFetchRetry401(`/api/v1/leave-cases/${item.id}/suggested-slots`, {
      headers: { Accept: 'application/json' },
    });
    if (activeCaseId.value !== item.id) return;
    const body = res?.ok ? await res.json().catch(() => ({})) : {};
    const list = Array.isArray(body?.data?.suggested_slots) ? body.data.suggested_slots : [];
    suggestedCache.set(item.id, list);
    applySuggestions(item, list);
  } catch {
    if (activeCaseId.value !== item.id) return;
    applySuggestions(item, []);
  } finally {
    if (activeCaseId.value === item.id) {
      loadingSuggestions.value = false;
    }
  }
}

function addSlot(item) {
  if (selectedSuggestedCount.value + draftSlots.value.length >= MAX_SLOTS) return;
  draftSlots.value.push({
    date: '',
    start_time: item.lesson?.start_time || '16:00',
    end_time: item.lesson?.end_time || '18:00',
  });
}

function removeSlot(idx) {
  draftSlots.value.splice(idx, 1);
}

function cancelEdit() {
  activeCaseId.value = null;
  loadingSuggestions.value = false;
  suggestedSelections.value = [];
  draftSlots.value = [];
  submitError.value = '';
}

async function submitConfirm(item, confirmOnly = false) {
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

  submitting.value = true;
  try {
    const res = await authedFetchRetry401(`/api/v1/leave-cases/${item.id}/teacher-confirm`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        request_key: getRequestKey(item.id),
        slots: cleaned,
      }),
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      submitError.value = body?.message || '送出失敗，請稍後再試';
      return;
    }
    requestKeys.delete(item.id);
    suggestedCache.delete(item.id);
    cases.value = cases.value.filter((c) => c.id !== item.id);
    activeCaseId.value = null;
    loadingSuggestions.value = false;
    suggestedSelections.value = [];
    draftSlots.value = [];
    const who = item.student_name || '學生';
    successNotice.value = cleaned.length > 0
      ? `已確認 ${who} 請假並提供 ${cleaned.length} 個補課時段，等待家長選擇。`
      : `已確認 ${who} 請假，後續將由分校協助安排補課。`;
  } catch {
    submitError.value = '網路連線異常，請稍後再試（重送不會重複建立）';
  } finally {
    submitting.value = false;
  }
}

onMounted(loadPending);
defineExpose({ refresh: loadPending });
</script>
