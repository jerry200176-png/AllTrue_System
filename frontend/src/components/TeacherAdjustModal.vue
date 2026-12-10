<template>
  <FormDialog
    :open="visible" title="補卡" description="核對原始打卡紀錄，再填寫更正時間與原因。"
    submit-label="確認補卡" :loading="submitting" :dirty="dirty"
    @update:open="!$event && emit('close')" @submit="submit"
  >
    <div class="tw:grid tw:min-w-0 tw:gap-4">
      <dl v-if="record" class="tw:grid tw:grid-cols-2 tw:gap-2 tw:rounded-xl tw:bg-muted tw:p-3">
        <div class="tw:col-span-2"><dt class="tw:text-tpl-caption tw:text-tpl-secondary">老師</dt><dd class="tw:font-semibold tw:[overflow-wrap:anywhere]">{{ record.teacher_name }}</dd></div>
        <div><dt class="tw:text-tpl-caption tw:text-tpl-secondary">原始簽到</dt><dd>{{ record.sign_in_dt?.slice(11, 16) ?? '無' }}</dd></div>
        <div><dt class="tw:text-tpl-caption tw:text-tpl-secondary">原始簽退</dt><dd>{{ record.sign_out_dt?.slice(11, 16) ?? '未簽退' }}</dd></div>
      </dl>
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="ta-new-signin">新簽到時間（必填）</Label>
        <Input id="ta-new-signin" v-model="form.new_signin_dt" type="datetime-local" aria-required="true" :aria-invalid="!!errors.new_signin_dt" :aria-describedby="errors.new_signin_dt ? 'ta-signin-error' : undefined" class="tw:min-h-11 tw:w-full tw:min-w-0" />
        <p v-if="errors.new_signin_dt" id="ta-signin-error" role="alert" class="tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">{{ errors.new_signin_dt }}</p>
      </div>
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="ta-new-signout">新簽退時間</Label>
        <Input id="ta-new-signout" v-model="form.new_signout_dt" type="datetime-local" :aria-invalid="!!errors.new_signout_dt" :aria-describedby="errors.new_signout_dt ? 'ta-signout-error' : undefined" class="tw:min-h-11 tw:w-full tw:min-w-0" />
        <p v-if="errors.new_signout_dt" id="ta-signout-error" role="alert" class="tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">{{ errors.new_signout_dt }}</p>
      </div>
      <div class="tw:grid tw:min-w-0 tw:gap-1">
        <Label for="ta-reason">補卡原因（必填）</Label>
        <Textarea id="ta-reason" v-model="form.adjust_reason" rows="3" maxlength="500" placeholder="請填寫補卡原因（必填）" aria-required="true" :aria-invalid="!!errors.adjust_reason" :aria-describedby="errors.adjust_reason ? 'ta-reason-error' : undefined" />
        <p v-if="errors.adjust_reason" id="ta-reason-error" role="alert" class="tw:text-tpl-caption tw:text-[var(--ds-danger-text)]">{{ errors.adjust_reason }}</p>
      </div>
      <p v-if="submitError" role="alert" class="tw:text-[var(--ds-danger-text)] tw:[overflow-wrap:anywhere]">{{ submitError }}</p>
    </div>
  </FormDialog>
</template>

<script setup>
import { trackedFetch as fetch } from '../lib/loadingBar';
import { computed, ref, watch } from 'vue';
import { FormDialog } from './app-overlay';
import { Input } from './ui/input';
import { Label } from './ui/label';
import { Textarea } from './ui/textarea';
import { supabase } from '../supabase';

const props = defineProps({
  visible: { type: Boolean, default: false },
  record:  { type: Object, default: null },
});

const emit = defineEmits(['close', 'submitted']);

const form = ref({ new_signin_dt: '', new_signout_dt: '', adjust_reason: '' });
const errors = ref({});
const submitting = ref(false);
const submitError = ref('');

const original = ref({ ...form.value });
const dirty = computed(() => Object.keys(original.value).some(key => form.value[key] !== original.value[key]));

watch([() => props.visible, () => props.record], ([visible, rec]) => {
  if (!visible || !rec) return;
  const toLocal = (dt) => dt ? dt.slice(0, 16).replace(' ', 'T') : '';
  form.value = {
    new_signin_dt:  toLocal(rec.sign_in_dt),
    new_signout_dt: toLocal(rec.sign_out_dt),
    adjust_reason:  '',
  };
  original.value = { ...form.value };
  errors.value   = {};
  submitError.value = '';
}, { immediate: true });

function validate() {
  const e = {};
  if (!form.value.new_signin_dt) {
    e.new_signin_dt = '簽到時間必填';
  }
  if (form.value.new_signout_dt && form.value.new_signin_dt &&
      form.value.new_signout_dt <= form.value.new_signin_dt) {
    e.new_signout_dt = '簽退時間必須晚於簽到時間';
  }
  if (!form.value.adjust_reason?.trim()) {
    e.adjust_reason = '補卡原因必填';
  } else if ([...form.value.adjust_reason.trim()].length < 2) {
    e.adjust_reason = '補卡原因至少 2 個字';
  }
  errors.value = e;
  return Object.keys(e).length === 0;
}

async function submit() {
  const record = props.record;
  const current = () => props.visible && props.record === record;
  if (submitting.value || !record || !current() || !validate()) return;
  submitting.value  = true;
  submitError.value = '';
  try {
    const { data: { session } } = await supabase.auth.getSession();
    if (!current()) return;
    const token = session?.access_token;
    const res = await fetch(`/api/v1/teacher-attendance/${record.id}/adjust`, {
      method:  'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
      body: JSON.stringify({
        new_signin_dt:  form.value.new_signin_dt.replace('T', ' '),
        new_signout_dt: form.value.new_signout_dt ? form.value.new_signout_dt.replace('T', ' ') : null,
        adjust_reason:  form.value.adjust_reason.trim(),
      }),
    });
    const json = await res.json().catch(() => null);
    if (!current()) return;
    if (!res.ok || !json) {
      // 422/423/403 carry staff-readable messages; never show raw server text for other statuses.
      submitError.value = res.status === 404
        ? '這筆打卡紀錄已不存在，請重新整理後再試'
        : [403, 422, 423].includes(res.status) && json?.message
          ? (Object.values(json.errors || {}).flat()[0] || json.message)
          : `補卡失敗（HTTP ${res.status}），請稍後再試`;
      return;
    }
    original.value = { ...form.value };
    emit('submitted', json);
  } catch {
    if (current()) submitError.value = '網路錯誤，請稍後再試';
  } finally {
    submitting.value = false;
  }
}
</script>
