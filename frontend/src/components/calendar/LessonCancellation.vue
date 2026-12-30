<template>
  <section class="tw:grid tw:min-w-0 tw:gap-3" :aria-busy="busy">
    <p class="tw:m-0 tw:font-semibold tw:tabular-nums" data-testid="calendar-cancel-target">確定取消 {{ label }} 這堂課？</p>
    <p v-if="problem" role="alert" class="tw:m-0 tw:text-[var(--ds-danger-text)]">{{ problem }}</p>
    <template v-if="uncertain">
      <Button type="button" variant="outline" class="tw:min-h-11" @click="emit('refresh')">重新核對課表</Button>
    </template>
    <template v-else-if="review">
      <div role="status" class="tw:grid tw:gap-1 tw:rounded-xl tw:bg-muted tw:p-3 tw:tabular-nums" data-testid="lesson-reduction-preview">
        <strong>{{ review.original_session_count }} 堂 → {{ review.new_session_count }} 堂</strong>
        <span>合約金額 {{ money(review.original_charge) }} → {{ money(review.new_charge) }}</span>
        <span v-if="review.closes_contract">剩餘 0 堂，合約將結束。</span>
        <span class="tw:text-sm">已開帳單、收款與收據不變。</span>
      </div>
      <Button type="button" class="tw:min-h-11" :disabled="busy" @click="submit(true)">{{ busy ? '送出中…' : '確認少算一堂' }}</Button>
      <Button type="button" class="tw:min-h-11" variant="outline" :disabled="busy" @click="reset">返回選擇</Button>
    </template>
    <template v-else>
      <p v-if="future && !allowDefer && !stale" class="tw:m-0 tw:text-sm tw:text-muted-foreground" data-testid="cancel-defer-note">
        一般取消仍會依固定排課自動補排；「之後再排（不自動補排）」待後端整合後開放。
      </p>
      <Button type="button" class="tw:min-h-11" :disabled="busy || stale" @click="keep">
        {{ saving ? '處理中…' : deferEnabled ? '之後再排' : '確定取消本堂' }}
      </Button>
      <Button v-if="canReduce && future && !stale" type="button" class="tw:min-h-11" variant="outline"
        :disabled="busy" @click="submit(false)">{{ pending ? '核對堂數與金額…' : '不上了，少算一堂' }}</Button>
      <Button type="button" class="tw:min-h-11" variant="ghost" :disabled="busy" @click="emit('dismiss')">不取消</Button>
    </template>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { authedFetch, getAccessToken } from '../../lib/authedFetch';
import { captureRequestScope } from '../../lib/requestScope';

const props = defineProps({
  lesson: Object,
  label: String,
  canReduce: Boolean,
  saving: Boolean,
  allowDefer: { type: Boolean, default: false },
});
const emit = defineEmits(['keep', 'dismiss', 'reduced', 'refresh', 'writing']);
const review = ref(null);
const pending = ref(false);
const busy = computed(() => pending.value || props.saving);
const problem = ref('');
const uncertain = ref(false);
const stale = ref(false);
const money = amount => 'NT$' + amount.toLocaleString('zh-TW');
const scope = captureRequestScope();
const changed = '這堂課或分校已變動，請關閉後重新選擇。';
const checkFirst = '無法確認是否已減堂，請先核對課表及合約紀錄。';
const notStarted = l => l?.status === 'scheduled' && !l.attendance_sign_in_at
  && Date.parse(l.session_date + 'T' + l.start_time + ':00+08:00') > Date.now();
const future = computed(() => notStarted(props.lesson));
const deferEnabled = computed(() => future.value && props.allowDefer);
const identity = () => JSON.stringify([props.lesson, props.canReduce, props.allowDefer]);
let generation = 0;
watch(identity, () => {
  generation++;
  review.value = null;
  stale.value = true;
  problem.value = changed;
}, { flush: 'sync' });
onBeforeUnmount(() => { generation++; });

function reset() {
  if (busy.value) return;
  review.value = null;
  problem.value = '';
}
function keep() {
  if (busy.value || stale.value || uncertain.value || review.value) return;
  if (!scope()) { stale.value = true; problem.value = changed; return; }
  emit('keep', props.lesson);
}
function matches(data, l) {
  const rows = data?.affected_future_scheduled;
  const row = rows?.[0];
  return data?.executable === true && Number(l.student_class_id) === data.student_class_id
    && typeof data.preview_token === 'string' && data.preview_token.trim().length > 0
    && data.affected_future_scheduled_count === 1 && Array.isArray(rows) && rows.length === 1
    && row?.session_id === Number(l.id) && row.date === l.session_date
    && row.start_time === l.start_time && row.end_time === l.end_time
    && [data.original_charge, data.new_charge, data.original_session_count, data.new_session_count]
      .every(n => Number.isSafeInteger(n) && n >= 0)
    && data.new_session_count > 0 && data.original_session_count === data.new_session_count + 1;
}
function verified(receipt, approved, id) {
  const ids = receipt?.cancelled_session_ids;
  return Array.isArray(ids) && ids.length === 1 && ids[0] === id
    && Number(receipt.after?.ID) === approved.student_class_id
    && Number(receipt.after?.SessionCount) === approved.new_session_count
    && receipt.after?.Charge != null && Number(receipt.after.Charge) === approved.new_charge;
}
function refusal(status, message) {
  if (status === 401) return '登入已逾時，請重新登入。';
  if (status === 403) return '目前沒有這堂課的調整權限。';
  if (status === 404) return '查不到這堂課，請重新整理。';
  if (typeof message === 'string' && /[\u4e00-\u9fff]/.test(message)) return message;
  return '目前無法減堂，請重新核對課表與合約。';
}
async function submit(write) {
  if (busy.value || stale.value || uncertain.value || !props.canReduce || write !== !!review.value) return;
  const l = props.lesson;
  const saved = review.value;
  const visit = generation;
  const current = () => generation === visit && scope() && notStarted(l);
  if (!current() || !Number(l.student_class_id) || !Number(l.id) || (write && !matches(saved, l))) {
    stale.value = true; review.value = null; problem.value = changed;
    return;
  }
  pending.value = true;
  problem.value = '';
  let sent = false;
  if (write) emit('writing', true);
  try {
    const token = await getAccessToken();
    if (!current()) return;
    if (!token) { problem.value = refusal(401); review.value = null; return; }
    const body = { class_session_id: Number(l.id) };
    if (write) Object.assign(body, { preview_token: saved.preview_token, reason: '取消指定課程，合約少算一堂' });
    const path = '/api/v1/student-classes/' + l.student_class_id + '/contract-amendment/lesson';
    sent = write;
    const res = await authedFetch(path + (write ? '' : '/preview'), {
      method: 'POST', credentials: 'include', body: JSON.stringify(body),
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    }, token, current);
    const data = await res.json().catch(() => null);
    if (generation !== visit || !scope()) return;
    if (!res.ok) {
      if (write && (res.status >= 500 || res.status === 408)) throw new Error();
      review.value = null;
      problem.value = refusal(res.status, data?.message);
    } else if (write) {
      if (!verified(data, saved, body.class_session_id)) throw new Error();
      emit('reduced', data);
    } else if (matches(data, l)) {
      review.value = data;
    } else {
      problem.value = '減堂預覽與所選課程不符，請重新核對。';
    }
  } catch {
    if (generation !== visit) return;
    uncertain.value = sent;
    review.value = null;
    problem.value = sent ? checkFirst : '暫時無法預覽，請稍後再試。';
  } finally {
    if (write) emit('writing', false);
    if (!current()) {
      stale.value = true;
      review.value = null;
      uncertain.value = sent;
      problem.value = sent ? checkFirst : changed;
    }
    pending.value = false;
  }
}
</script>
