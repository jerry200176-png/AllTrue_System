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
          確認請假並提供 1–5 個可補課時段後，系統會通知家長自行選擇完成補課排程。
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
              確認並提供補課時段
            </Button>
          </div>

          <div v-if="activeCaseId === item.id" class="tw:space-y-3 tw:border-t tw:border-border tw:pt-3" :data-testid="`teacher-leave-editor-${item.id}`">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
              <span class="tw:text-sm tw:font-medium">可提供補課時段（選填，最多 5 個）</span>
              <Button
                type="button"
                variant="outline"
                size="sm"
                class="tw:min-h-11"
                :disabled="draftSlots.length >= MAX_SLOTS || submitting"
                data-testid="teacher-leave-add-slot"
                @click="addSlot(item)"
              >
                新增補課時段（{{ draftSlots.length }}/{{ MAX_SLOTS }}）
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
                  class="tw:h-11 tw:w-full tw:rounded-md tw:border tw:bg-background tw:px-2 tw:text-sm tw:text-foreground"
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
                :disabled="submitting"
                :data-testid="`teacher-leave-submit-${item.id}`"
                @click="submitConfirm(item)"
              >
                {{ submitting ? '送出中…' : (draftSlots.length > 0 ? '送出確認並通知家長選時段' : '僅確認請假（交分校安排補課）') }}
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
import { onMounted, ref } from 'vue';
import { authedFetchRetry401 } from '../lib/authedFetch';
import { Alert } from './ui/alert';
import { Badge } from './ui/badge';
import { Button } from './ui/button';
import { Card, CardContent, CardHeader, CardTitle } from './ui/card';

const MAX_SLOTS = 5;

const cases = ref([]);
const activeCaseId = ref(null);
const draftSlots = ref([]);
const submitting = ref(false);
const submitError = ref('');
const successNotice = ref('');
const requestKeys = new Map();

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
  } catch {
    // Non-blocking secondary queue on TeacherHomePage; keep main work queue undisturbed.
  }
}

function openCase(item) {
  activeCaseId.value = item.id;
  submitError.value = '';
  successNotice.value = '';
  draftSlots.value = [
    {
      date: '',
      start_time: item.lesson?.start_time || '16:00',
      end_time: item.lesson?.end_time || '18:00',
    },
  ];
}

function addSlot(item) {
  if (draftSlots.value.length >= MAX_SLOTS) return;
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
  draftSlots.value = [];
  submitError.value = '';
}

async function submitConfirm(item) {
  submitError.value = '';
  const cleaned = [];
  for (let i = 0; i < draftSlots.value.length; i += 1) {
    const s = draftSlots.value[i];
    if (!s.date && !s.start_time && !s.end_time) continue;
    if (!s.date || !s.start_time || !s.end_time) {
      submitError.value = `第 ${i + 1} 個補課時段請填寫完整日期與起訖時間`;
      return;
    }
    if (s.start_time >= s.end_time) {
      submitError.value = `第 ${i + 1} 個補課時段的結束時間必須晚於開始時間`;
      return;
    }
    cleaned.push({
      date: s.date,
      start_time: s.start_time.slice(0, 5),
      end_time: s.end_time.slice(0, 5),
    });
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
    cases.value = cases.value.filter((c) => c.id !== item.id);
    activeCaseId.value = null;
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
