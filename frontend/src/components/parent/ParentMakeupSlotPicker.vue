<template>
  <div
    ref="panel"
    tabindex="-1"
    role="group"
    aria-label="補課時段"
    :aria-busy="loading || pickingSlotId !== null || undefined"
    class="tw:flex tw:flex-col tw:gap-2.5 tw:rounded-2xl tw:bg-muted/80 tw:p-3.5"
    :data-testid="`parent-makeup-picker-${leaveCaseId}`"
  >
    <p v-if="loading" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary" role="status">
      載入可補課時段中…
    </p>

    <Alert v-if="errorMessage" tone="warning" :title="errorMessage" data-testid="makeup-picker-error">
      <Button v-if="canRetry" type="button" variant="outline" class="tw:mt-2 tw:min-h-11 tw:text-tpl-body"
        data-testid="makeup-picker-retry" @click="loadSlots()">
        重新載入時段
      </Button>
    </Alert>
    <Alert v-else-if="notice" tone="info" :title="notice" data-testid="makeup-picker-notice" />

    <template v-if="slots.length">
      <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">
        請選擇一個補課時段完成預約
      </p>
      <div class="tw:flex tw:flex-wrap tw:gap-2">
        <Button
          v-for="slot in slots"
          :key="slot.id"
          type="button"
          variant="outline"
          class="tw:min-h-11 tw:rounded-full tw:px-4 tw:text-tpl-body tw:font-semibold tw:tabular-nums"
          :disabled="pickingSlotId !== null"
          :data-testid="`makeup-slot-btn-${slot.id}`"
          @click="pickSlot(slot)"
        >
          {{ pickingSlotId === slot.id ? '預約中…' : `${formatMd(slot.date)} ${slot.start_time}–${slot.end_time}` }}
        </Button>
      </div>
    </template>
    <p
      v-else-if="!loading && !errorMessage && !notice"
      role="status"
      class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary"
      data-testid="makeup-picker-empty"
    >
      目前沒有可選時段，請聯絡分校安排補課。
    </p>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue';
import { isMakeupTime } from '../../lib/makeupTime';
import { trackedFetch as fetch } from '../../lib/loadingBar';
import { reportExpiredParentLogin } from '../../composables/useParentSession';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

const props = defineProps({
  leaveCaseId: { type: [Number, String], required: true },
  token: { type: String, required: true },
});
const emit = defineEmits(['picked']);

const panel = ref(null);
const slots = ref([]);
const loading = ref(false);
const pickingSlotId = ref(null);
const errorMessage = ref('');
const canRetry = ref(false);
const notice = ref('');
const readFailed = '補課時段載入失敗，請重新載入。';
const checkFirst = '還無法確認預約結果，請重新載入時段。';
let current;

function formatMd(ymd) {
  const [, month, day] = ymd.split('-');
  return `${Number(month)}/${Number(day)}`;
}

const validSlot = (row) => Number.isSafeInteger(row?.id) && row.id > 0 && isMakeupTime(row);

function fail(message, retry = false) {
  slots.value = [];
  errorMessage.value = message;
  canRetry.value = retry;
}

function unavailable(status) {
  if (status === 401) fail('登入已逾時，請重新登入。');
  else if (status === 403 || status === 404) fail('目前無法查看這筆補課，請回到課表確認。');
  else return false;
  return true;
}

// Callers check the visit again after the complete response, including JSON decoding.
async function request(scope, action, body) {
  const controller = new AbortController();
  if (!body) scope.read = controller;
  const timer = setTimeout(() => controller.abort(), 20_000);
  try {
    const res = await fetch(`/api/v1/parent/leave-cases/${scope.id}/${action}`, {
      headers: { Authorization: `Bearer ${scope.token}`, Accept: 'application/json',
        ...(body && { 'Content-Type': 'application/json' }) },
      signal: controller.signal,
      ...(body && { method: 'POST', body: JSON.stringify(body) }),
    });
    const json = await res.json().catch(() => null);
    if (res.status === 401) reportExpiredParentLogin(scope.token);
    if (!controller.signal.aborted) return { ok: res.ok, status: res.status, data: json?.data };
  } catch {
    // A lost reply, including an interrupted POST, requires a fresh read.
  } finally {
    clearTimeout(timer);
    if (scope.read === controller) scope.read = null;
  }
  return {};
}

async function loadSlots(conflict = false) {
  const scope = current;
  if (!scope || loading.value || pickingSlotId.value !== null) return;
  if (panel.value?.contains(document.activeElement)) panel.value.focus({ preventScroll: true });
  loading.value = true;
  slots.value = [];
  notice.value = '';
  errorMessage.value = '';
  canRetry.value = false;
  const { ok, status, data } = await request(scope, 'slots');
  if (scope !== current) return;
  loading.value = false;
  if (unavailable(status)) return;
  if (!ok || data?.case?.id !== scope.id) return fail(readFailed, true);
  if (data.case.status === 'confirmed') {
    notice.value = '這筆補課已完成安排，請重新整理課表查看。';
    return;
  }
  if (['escalated', 'teacher_confirmed', 'waived', 'rejected', 'closed'].includes(data.case.status)) {
    notice.value = '這筆請假目前不用選時段，如有疑問請聯絡分校。';
    return;
  }
  const list = data.slots;
  if (data.case.status !== 'parent_choosing' || !Array.isArray(list) || !list.every(validSlot)
    || new Set(list.map(s => s.id)).size !== list.length) return fail(readFailed, true);
  slots.value = list;
  if (conflict) errorMessage.value = list.length
    ? '該時段已不可預約，請改選其他時段。'
    : '該時段已不可預約，請聯絡分校安排補課。';
}

async function pickSlot(slot) {
  const scope = current;
  if (!scope || pickingSlotId.value !== null || !slots.value.includes(slot)) return;
  if (panel.value?.contains(document.activeElement)) panel.value.focus({ preventScroll: true });
  pickingSlotId.value = slot.id;
  errorMessage.value = '';
  if (!scope.keys.has(slot.id)) {
    const rand = globalThis.crypto?.randomUUID?.().slice(0, 14) || Math.random().toString(36).slice(2, 12);
    scope.keys.set(slot.id, `pp-${scope.id}-${slot.id}-${rand}`);
  }
  const { ok, status, data } = await request(scope, 'pick', {
    request_key: scope.keys.get(slot.id), slot_id: slot.id,
  });
  if (scope !== current) return;
  pickingSlotId.value = null;
  slots.value = [];
  if (unavailable(status)) return;
  if (status === 409) return loadSlots(true);
  if (!ok || data?.case?.id !== scope.id || data.case.status !== 'confirmed') return fail(checkFirst, true);
  notice.value = `已選時段 ${formatMd(slot.date)} ${slot.start_time}–${slot.end_time}`;
  emit('picked', { leaveCaseId: props.leaveCaseId, slot });
}

watch([() => props.leaveCaseId, () => props.token], ([id, token], _, onCleanup) => {
  pickingSlotId.value = null;
  loading.value = false;
  notice.value = '';
  if (!Number.isSafeInteger(Number(id)) || Number(id) <= 0 || !token) return fail('目前無法查看這筆補課，請回到課表確認。');
  const scope = { id: Number(id), token, keys: new Map() };
  current = scope;
  onCleanup(() => {
    current = null;
    scope.read?.abort();
  });
  loadSlots();
}, { immediate: true });
</script>
