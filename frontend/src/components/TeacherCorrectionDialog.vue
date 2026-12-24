<!-- #6558: a teacher asks for a correction on one of their own punches. Nothing changes until a director approves. -->
<template>
  <FormDialog
    :open="!!swipe" title="申請更正" description="主任核准後才會改打卡時間。"
    submit-label="送出申請" :loading="sending" :dirty="dirty"
    @update:open="!$event && emit('close')" @submit="submit"
  >
    <div v-if="swipe" class="tw:grid tw:min-w-0 tw:gap-4">
      <dl class="tw:grid tw:grid-cols-2 tw:gap-2 tw:rounded-xl tw:bg-muted tw:p-3">
        <div class="tw:col-span-2"><dt class="tw:text-tpl-secondary">日期</dt><dd class="tw:font-semibold">{{ day.label }}</dd></div>
        <div><dt class="tw:text-tpl-secondary">目前上班</dt><dd class="tw:tabular-nums">{{ swipe.sign_in }}</dd></div>
        <div><dt class="tw:text-tpl-secondary">目前下班</dt><dd class="tw:tabular-nums">{{ swipe.sign_out ?? '沒有打卡' }}</dd></div>
      </dl>
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="tc-in">正確的上班時間（必填）</Label>
        <Input id="tc-in" v-model="form.signIn" type="time" aria-required="true" :aria-invalid="!!errors.signIn" :aria-describedby="errors.signIn ? 'tc-in-error' : undefined" class="tw:min-h-11 tw:w-full tw:min-w-0" />
        <p v-if="errors.signIn" id="tc-in-error" role="alert" class="tw:text-[var(--ds-danger-text)]">{{ errors.signIn }}</p>
      </div>
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="tc-out">正確的下班時間（必填）</Label>
        <Input id="tc-out" v-model="form.signOut" type="time" aria-required="true" :aria-invalid="!!errors.signOut" :aria-describedby="errors.signOut ? 'tc-out-error' : undefined" class="tw:min-h-11 tw:w-full tw:min-w-0" />
        <p v-if="errors.signOut" id="tc-out-error" role="alert" class="tw:text-[var(--ds-danger-text)]">{{ errors.signOut }}</p>
      </div>
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="tc-reason">原因（必填）</Label>
        <Textarea id="tc-reason" v-model="form.reason" rows="3" maxlength="500" aria-required="true" :aria-invalid="!!errors.reason" :aria-describedby="errors.reason ? 'tc-reason-error' : undefined" />
        <p v-if="errors.reason" id="tc-reason-error" role="alert" class="tw:text-[var(--ds-danger-text)]">{{ errors.reason }}</p>
      </div>
      <p v-if="sendError" role="alert" class="tw:m-0 tw:text-[var(--ds-danger-text)] tw:[overflow-wrap:anywhere]">{{ sendError }}</p>
    </div>
  </FormDialog>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { trackedFetch as fetch } from '../lib/loadingBar';
import { supabase } from '../supabase';
import { FormDialog } from './app-overlay';
import { Input } from './ui/input';
import { Label } from './ui/label';
import { Textarea } from './ui/textarea';

const props = defineProps({
  day: { type: Object, default: null }, // the day row of the monthly report
  swipe: { type: Object, default: null }, // the punch on that day; null = closed
  sameScope: { type: Function, required: true }, // captureRequestScope() taken when the list with this punch was read
});
const emit = defineEmits(['close', 'submitted', 'stale']); // stale: another account or campus now, read the list again

const blank = () => ({ signIn: props.swipe?.sign_in ?? '', signOut: props.swipe?.sign_out ?? '', reason: '' });
const form = ref(blank());
const errors = ref({});
const sending = ref(false);
const sendError = ref('');
const timesChanged = computed(() => form.value.signIn !== blank().signIn || form.value.signOut !== blank().signOut);
const dirty = computed(() => timesChanged.value || !!form.value.reason);

let visit = 0; // one opening of the dialog; a closed or reopened one must not send or show an older answer
onBeforeUnmount(() => { visit++; });
watch(() => props.swipe, () => {
  visit++;
  sending.value = false;
  form.value = blank();
  errors.value = {};
  sendError.value = '';
}, { immediate: true, flush: 'sync' });

function validate() {
  const { signIn, signOut, reason } = form.value;
  const e = {};
  if (!signIn) e.signIn = '請填寫正確的上班時間';
  if (!signOut) e.signOut = '請填寫正確的下班時間';
  else if (signIn && signOut <= signIn) e.signOut = '下班時間必須晚於上班時間';
  if ([...reason.trim()].length < 2) e.reason = '請寫至少 2 個字的原因';
  if (!Object.keys(e).length && !timesChanged.value) e.signIn = '時間和目前的紀錄一樣，請改成正確的時間';
  errors.value = e;
  return !Object.keys(e).length;
}

async function submit() {
  const { day, swipe } = props;
  const my = visit;
  // Ends this send when the dialog or the account moved on while waiting.
  const moved = () => {
    if (my === visit && props.sameScope()) return false;
    if (my === visit) emit('stale');
    return true;
  };
  if (sending.value || !swipe || !validate()) return;
  const body = {
    requested_signin_dt: `${day.date} ${form.value.signIn}`,
    requested_signout_dt: `${day.date} ${form.value.signOut}`,
    reason: form.value.reason.trim(),
  };
  sending.value = true;
  sendError.value = '';
  try {
    const { data: { session } } = await supabase.auth.getSession();
    if (moved()) return;
    const res = await fetch(`/api/v1/teacher-attendance/${swipe.id}/correction-request`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${session?.access_token}` },
      body: JSON.stringify(body),
    });
    const json = await res.json().catch(() => null);
    if (moved()) return;
    if (res.ok) {
      emit('submitted', swipe.id);
      return;
    }
    // These statuses carry messages written for staff; never show raw server text for others.
    sendError.value = ([403, 409, 422, 423].includes(res.status) && (Object.values(json?.errors ?? {}).flat()[0] || json?.message)) || '送出失敗，請稍後再試';
  } catch {
    if (!moved()) sendError.value = '網路不穩，請重新整理確認有沒有送出';
  } finally {
    if (my === visit) sending.value = false;
  }
}
</script>
