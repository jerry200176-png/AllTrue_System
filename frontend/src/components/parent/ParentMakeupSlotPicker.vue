<template>
  <div
    class="tw:flex tw:flex-col tw:gap-2.5 tw:rounded-2xl tw:bg-muted/80 tw:p-3.5"
    :data-testid="`parent-makeup-picker-${leaveCaseId}`"
  >
    <p class="tw:m-0 tw:text-tpl-body tw:font-semibold tw:text-foreground">
      老師已提供可補課時段，請選擇一個完成預約：
    </p>

    <p v-if="loading" class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary" role="status">
      載入可補課時段中…
    </p>

    <Alert v-if="errorMessage" tone="danger" :title="errorMessage" data-testid="makeup-picker-error" />

    <div v-if="!loading && slots.length > 0" class="tw:flex tw:flex-wrap tw:gap-2">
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

    <p
      v-else-if="!loading && !errorMessage"
      class="tw:m-0 tw:text-tpl-body tw:text-tpl-secondary"
      data-testid="makeup-picker-empty"
    >
      目前暫無可選時段，請直接與分校聯繫安排補課。
    </p>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { trackedFetch as fetch } from '../../lib/loadingBar';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

const props = defineProps({
  leaveCaseId: { type: [Number, String], required: true },
  token: { type: String, required: true },
});

const emit = defineEmits(['picked']);

const slots = ref([]);
const loading = ref(true);
const pickingSlotId = ref(null);
const errorMessage = ref('');
const requestKeys = new Map();

function formatMd(ymd) {
  const parts = String(ymd || '').split('-');
  return parts.length >= 3 ? `${parseInt(parts[1], 10)}/${parseInt(parts[2], 10)}` : String(ymd || '');
}

function getRequestKey(slotId) {
  const key = `${props.leaveCaseId}:${slotId}`;
  if (!requestKeys.has(key)) {
    const rand = typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID().slice(0, 14)
      : Math.random().toString(36).slice(2, 12);
    requestKeys.set(key, `pp-${props.leaveCaseId}-${slotId}-${rand}`);
  }
  return requestKeys.get(key);
}

async function loadSlots(preserveError = false) {
  loading.value = true;
  if (!preserveError) errorMessage.value = '';
  try {
    const res = await fetch(`/api/v1/parent/leave-cases/${props.leaveCaseId}/slots`, {
      headers: {
        Authorization: `Bearer ${props.token}`,
        Accept: 'application/json',
      },
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      errorMessage.value = body?.message || '無法載入補課時段，請稍後再試';
      return;
    }
    slots.value = Array.isArray(body?.data?.slots) ? body.data.slots : [];
  } catch {
    errorMessage.value = '網路連線異常，請稍後再試';
  } finally {
    loading.value = false;
  }
}

async function pickSlot(slot) {
  if (pickingSlotId.value !== null) return;
  pickingSlotId.value = slot.id;
  errorMessage.value = '';
  try {
    const res = await fetch(`/api/v1/parent/leave-cases/${props.leaveCaseId}/pick`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${props.token}`,
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        request_key: getRequestKey(slot.id),
        slot_id: slot.id,
      }),
    });
    const body = await res.json().catch(() => ({}));
    if (!res.ok) {
      errorMessage.value = body?.message || '此補課時段目前無法預約，請改選其他時段';
      await loadSlots(true);
      return;
    }
    requestKeys.delete(`${props.leaveCaseId}:${slot.id}`);
    emit('picked', { leaveCaseId: props.leaveCaseId, slot });
  } catch {
    errorMessage.value = '網路連線異常，請稍後再試（重送不會重複預約）';
  } finally {
    pickingSlotId.value = null;
  }
}

onMounted(loadSlots);
</script>
