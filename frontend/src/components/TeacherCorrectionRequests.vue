<!-- #6558: punch corrections teachers asked for, waiting for this campus's director. Renders nothing when there are none. -->
<template>
  <SectionCard v-if="items.length || loadError" title="老師的更正申請" :count="items.length || null" class="tw:mb-3">
    <div class="tw:grid tw:min-w-0 tw:gap-2 tw:px-5 tw:pb-4">
      <div v-if="loadError" class="tw:grid tw:justify-items-start tw:gap-2">
        <p role="alert">無法載入老師的更正申請。</p>
        <Button type="button" variant="outline" :class="control.row" @click="load">重新載入</Button>
      </div>
      <p v-if="actionError" role="alert" class="tw:m-0 tw:text-[var(--ds-danger-text)] tw:wrap-anywhere">{{ actionError }}</p>
      <ul class="tw:m-0 tw:grid tw:list-none tw:gap-3 tw:p-0">
        <li v-for="r in items" :key="r.id" class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-border tw:pb-3 tw:last:border-0 tw:last:pb-0">
          <div class="tw:grid tw:min-w-0 tw:flex-1 tw:basis-56 tw:gap-1 tw:wrap-anywhere">
            <strong>{{ r.teacher_name }} · {{ r.date }}</strong>
            <span class="tw:tabular-nums">上班 {{ change(r.sign_in_dt, r.requested_signin_dt) }}</span>
            <span class="tw:tabular-nums">下班 {{ change(r.sign_out_dt, r.requested_signout_dt) }}</span>
            <span>原因：{{ r.reason }}</span>
          </div>
          <div class="tw:flex tw:gap-2">
            <Button type="button" variant="outline" :class="control.row" :disabled="busy" @click="openReject(r)">退回</Button>
            <Button type="button" :class="control.row" :disabled="busy" @click="decide(r, { decision: 'approve' })">核准</Button>
          </div>
        </li>
      </ul>
    </div>
    <FormDialog
      :open="!!rejecting" title="退回更正申請" :description="rejecting ? `${rejecting.teacher_name} · ${rejecting.date}，打卡時間不會改。` : ''"
      submit-label="退回" :loading="busy" :dirty="!!note"
      @update:open="!$event && (rejecting = null)" @submit="reject"
    >
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="tcr-note">退回原因（必填，老師會看到）</Label>
        <Textarea id="tcr-note" v-model="note" rows="3" maxlength="500" aria-required="true" :aria-invalid="!!noteError" :aria-describedby="noteError ? 'tcr-note-error' : undefined" />
        <p v-if="noteError" id="tcr-note-error" role="alert" class="tw:text-[var(--ds-danger-text)] tw:wrap-anywhere">{{ noteError }}</p>
      </div>
    </FormDialog>
  </SectionCard>
</template>

<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { trackedFetch as fetch } from '../lib/loadingBar';
import { captureRequestScope } from '../lib/requestScope.js';
import { supabase } from '../supabase';
import { FormDialog } from './app-overlay';
import { Button } from './ui/button';
import { Label } from './ui/label';
import { SectionCard } from './ui/page';
import { control } from './ui/page/tones.js';
import { Textarea } from './ui/textarea';

const props = defineProps({ campusId: { type: [Number, String], default: null } });
const emit = defineEmits(['decided']);

const items = ref([]);
const loadError = ref(false);
const actionError = ref('');
const busy = ref(false);
const rejecting = ref(null);
const note = ref('');
const noteError = ref('');

const hm = dt => dt?.slice(11, 16);
// The same time on one side means that side stays as it is.
const change = (now, next) => {
  const current = hm(now) ?? '未打卡';
  return hm(next) !== current ? `${current} → ${hm(next)}` : current;
};

// One visit = one campus opened by one account. Anything that comes back to another visit is dropped.
let visit = 0;
let sameScope = () => false;
const current = my => my === visit && sameScope();

function start() {
  visit++;
  sameScope = captureRequestScope();
  items.value = [];
  rejecting.value = null;
  actionError.value = '';
  loadError.value = false;
  busy.value = false;
  load();
}
// Same screen but another account or campus revision: this list is not theirs, read it again.
function restartIfStale(my) {
  if (my === visit && !sameScope()) start();
}

// Returns null, and sends nothing, when the visit ended while waiting.
async function api(my, path, options = {}) {
  const { data: { session } } = await supabase.auth.getSession();
  if (!current(my)) return null;
  const res = await fetch(`/api/v1/teacher-attendance/correction-requests${path}`, {
    ...options,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${session?.access_token}` },
  });
  const json = await res.json().catch(() => null);
  return current(my) ? { ok: res.ok, status: res.status, json } : null;
}

async function load() {
  const my = visit;
  loadError.value = false;
  if (!props.campusId) return;
  try {
    const res = await api(my, `?campus_id=${encodeURIComponent(props.campusId)}`);
    if (!res) return;
    if (!res.ok || !Array.isArray(res.json?.data)) throw new Error('Unexpected correction requests');
    items.value = res.json.data;
  } catch {
    if (current(my)) loadError.value = true;
  } finally {
    restartIfStale(my);
  }
}

function openReject(request) {
  note.value = '';
  noteError.value = '';
  rejecting.value = request;
}

function reject() {
  if ([...note.value.trim()].length < 2) {
    noteError.value = '請寫至少 2 個字的原因';
    return;
  }
  decide(rejecting.value, { decision: 'reject', note: note.value.trim() });
}

async function decide(request, body) {
  if (busy.value || !request) return;
  const my = visit;
  const fail = (text) => { if (rejecting.value) noteError.value = text; else actionError.value = text; };
  busy.value = true;
  actionError.value = '';
  noteError.value = '';
  try {
    const res = await api(my, `/${request.id}/decide`, { method: 'POST', body: JSON.stringify({ campus_id: Number(props.campusId), ...body }) });
    if (!res) return;
    if (!res.ok) {
      fail(([403, 409, 422, 423].includes(res.status) && res.json?.message) || '處理失敗，請稍後再試');
      return;
    }
    rejecting.value = null;
    items.value = items.value.filter(r => r.id !== request.id);
    emit('decided', body.decision === 'approve' ? '已核准，打卡時間已更正' : '已退回');
    await load();
  } catch {
    if (current(my)) fail('網路不穩，請重新整理確認結果');
  } finally {
    if (my === visit) busy.value = false;
    restartIfStale(my);
  }
}

watch(() => props.campusId, start, { immediate: true, flush: 'sync' });
onBeforeUnmount(() => { visit++; });
</script>
