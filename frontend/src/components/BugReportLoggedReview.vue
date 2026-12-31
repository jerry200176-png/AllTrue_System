<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { approveCaseRequest, approveLoggedReview, getLoggedReview } from '../lib/bugReportsApi';
import ConfirmDialog from './app-overlay/ConfirmDialog.vue';
import { Button } from './ui/button';
import { Input } from './ui/input';

const props = defineProps({ bugId: { type: [String, Number], required: true }, selfFiled: Boolean });
// The inbox counts what still waits, so it reads again once this one is approved.
const emit = defineEmits(['approved']);
const draft = ref(null);
const reference = ref('');
const confirming = ref(false);
const phase = ref('idle');
const invalid = ref(false);
const answered = ref(false);
// A request on a report that is still open: 'debit_return', 'lesson_date', 'package_total_cut' or 'public_reply'. Empty for a logged report's review.
const caseKind = ref('');
const notice = ref('');
let sequence = 0;

const NOTICES = {
  stale: '這份待核准的申請已過期或資料有變，要重新準備後才能核准。',
  other_approver: '這則回覆要由另一位總部管理員核准。',
};
const copy = computed(() => {
  if (caseKind.value === 'debit_return') return {
    form: '核准退回扣堂', heading: '待核准 · 退回一堂方案扣堂', submit: '核准退回', title: '核准退回這一堂？',
    description: '系統會再核對一次，資料沒變才會退回。', done: '已核准。系統會再核對一次，資料沒變才會退回。',
  };
  if (caseKind.value === 'package_total_cut') return {
    form: '核准調降方案總堂數', heading: '待核准 · 調降方案總堂數', submit: '核准調降', title: '核准調降這個方案？',
    description: `系統會再核對一次，資料沒變才會調降，並取消列出的 ${draft.value?.lessons.length ?? 0} 堂課。`,
    done: '已核准。系統會再核對一次，資料沒變才會調降。',
  };
  if (caseKind.value === 'lesson_date') return {
    form: '核准更正上課日期', heading: '待核准 · 更正上課日期', submit: '核准更正', title: '核准更正這堂課的日期？',
    description: '系統會再核對一次，資料沒變才會更正。', done: '已核准。系統會再核對一次，資料沒變才會更正。',
  };
  if (caseKind.value === 'public_reply') return {
    form: '核准公開回覆', heading: draft.value?.reissue ? '待核准 · 請回報人再確認一次' : '待核准 · 公開回覆',
    submit: '核准回覆', title: '核准送出這則回覆？', description: '系統核對後會公開回覆，送出後無法收回。',
    done: '已核准，等待系統送出回覆。', destructive: true,
  };
  if (answered.value) return {
    form: '核准標記為已回答', heading: '請核對先前的公開答覆', submit: '標記為已回答', title: '這則答覆已解決問題？',
    description: '系統會移出待辦，不會再傳送訊息。', done: '已核准，等待系統標記為已回答。',
  };
  return {
    form: '核准不採用回覆', heading: '暫不採用 · 待核准的公開回覆', submit: '核准回覆', title: '核准這則不採用回覆？',
    description: '系統核對後會公開回覆，送出後無法收回。', done: '已核准，等待系統送出回覆。', destructive: true,
  };
});

const lessonTime = (side) => `${side.date.replaceAll('-', '/')} ${side.start}–${side.end}`;
const filled = (value) => typeof value === 'string' && !!value.trim();
function isCompleteCase(review) {
  if (review.state !== 'ready' || !review.request_id || !review.commit_sha) return false;
  if (review.kind === 'public_reply') return filled(review.public_reply) && Number.isFinite(Date.parse(review.approve_before));
  if (review.kind === 'package_total_cut') {
    return [review.used, review.before?.total, review.before?.remaining, review.after?.total, review.after?.remaining].every(Number.isInteger)
      && [review.student, review.plan].every(filled) && Array.isArray(review.lessons)
      && review.lessons.every(lesson => [lesson.subject, lesson.date, lesson.start, lesson.end].every(filled));
  }
  if (review.kind === 'lesson_date') return Number.isInteger(review.evaluations) && filled(review.student) && filled(review.subject)
    && [review.before, review.after].every((side) => [side?.date, side?.start, side?.end].every(filled));
  const counts = [review.before?.used, review.before?.remaining, review.after?.used, review.after?.remaining];
  return review.kind === 'debit_return' && counts.every(Number.isInteger)
    && [review.student, review.subject, review.plan, review.lesson_date, review.lesson_start, review.lesson_end].every(filled);
}

// A reply approved after its deadline would never be sent, so the form closes itself. The clock is read again on every
// step because a sleeping computer does not run the timer.
let deadlineTimer;
function expired() {
  if (caseKind.value !== 'public_reply' || phase.value !== 'review' || Date.now() < Date.parse(draft.value.approve_before)) return false;
  confirming.value = false;
  draft.value = null;
  reference.value = '';
  phase.value = 'idle';
  notice.value = NOTICES.stale;
  return true;
}

async function load() {
  const current = ++sequence;
  clearTimeout(deadlineTimer);
  draft.value = null;
  reference.value = '';
  answered.value = false;
  caseKind.value = notice.value = '';
  confirming.value = invalid.value = false;
  phase.value = 'idle';
  try {
    const review = await getLoggedReview(props.bugId);
    if (sequence !== current || !review) return;
    if ('kind' in review) {
      notice.value = NOTICES[review.state] || '';
      if (notice.value) return;
      if (!isCompleteCase(review)) {
        phase.value = 'failed';
        return;
      }
      caseKind.value = review.kind;
      draft.value = review;
      phase.value = 'review';
      if (review.kind === 'public_reply' && !expired()) deadlineTimer = setTimeout(expired, Date.parse(review.approve_before) - Date.now());
      return;
    }
    const hasAnswer = typeof review.existing_answer === 'string' && !!review.existing_answer.trim();
    const hasReply = typeof review.public_reply === 'string' && !!review.public_reply.trim();
    const hasProof = typeof review.answer_review_proof === 'string' && !!review.answer_review_proof.trim();
    if (hasAnswer !== hasProof || hasAnswer === hasReply || ('existing_answer' in review && 'public_reply' in review)
      || !review.request_id || !review.commit_sha) {
      phase.value = 'failed';
      return;
    }
    if (props.selfFiled && !hasAnswer) return;
    answered.value = hasAnswer;
    draft.value = review;
    phase.value = 'review';
  } catch {
    if (sequence === current) phase.value = 'failed';
  }
}

function review() {
  if (expired()) return;
  invalid.value = !/^founder-go-[A-Za-z0-9_.:#/-]+$/.test(reference.value);
  confirming.value = !invalid.value && phase.value === 'review';
}

async function approve() {
  if (expired()) return;
  if (phase.value !== 'review' || !draft.value || invalid.value || !reference.value) return;
  const current = sequence;
  const { request_id, commit_sha } = draft.value;
  phase.value = 'saving';
  confirming.value = false;
  try {
    const result = caseKind.value
      ? await approveCaseRequest(request_id, { commit_sha, approval_reference: reference.value })
      : await approveLoggedReview(props.bugId, {
        request_id, commit_sha, approval_reference: reference.value,
        ...(answered.value ? { answer_review_proof: draft.value.answer_review_proof } : {}),
      });
    if (sequence !== current) return;
    phase.value = result?.status === 'approved' && result.request_id === request_id ? 'approved' : 'failed';
    if (phase.value === 'approved') emit('approved');
  } catch {
    if (current === sequence) phase.value = 'failed';
  } finally {
    if (current === sequence) {
      draft.value = null;
      reference.value = '';
    }
  }
}

watch([() => props.bugId, () => props.selfFiled], load, { immediate: true });
onUnmounted(() => { sequence += 1; clearTimeout(deadlineTimer); });
</script>

<template>
  <p v-if="phase === 'approved'" role="status">{{ copy.done }}</p>
  <p v-else-if="notice" role="status" class="tw:my-4 tw:rounded-lg tw:border tw:p-3 tw:text-tpl-body">{{ notice }}</p>
  <div v-else-if="phase === 'failed'" role="alert" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
    無法確認草稿狀態
    <Button type="button" variant="outline" class="tw:min-h-11 tw:text-tpl-body" @click="load">重新核對</Button>
  </div>
  <form v-else-if="draft" :aria-label="copy.form" class="tw:my-4 tw:grid tw:min-w-0 tw:gap-3 tw:rounded-lg tw:border tw:p-3 tw:text-tpl-body" @submit.prevent="review">
    <strong>{{ copy.heading }}</strong>
    <dl v-if="caseKind === 'debit_return'" class="tw:m-0 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-4 tw:gap-y-1 tw:tabular-nums tw:[&_dd]:m-0 tw:[&_dd]:[overflow-wrap:anywhere]">
      <dt>學生</dt><dd>{{ draft.student }} · {{ draft.subject }}</dd>
      <dt>已取消的課</dt><dd>{{ draft.lesson_date.replaceAll('-', '/') }} {{ draft.lesson_start }}–{{ draft.lesson_end }}</dd>
      <dt>方案</dt><dd>{{ draft.plan }}</dd>
      <dt>已用堂數</dt><dd>{{ draft.before.used }} → {{ draft.after.used }}</dd>
      <dt>剩餘堂數</dt><dd>{{ draft.before.remaining }} → {{ draft.after.remaining }}（課程堂數不變）</dd>
    </dl>
    <dl v-else-if="caseKind === 'package_total_cut'" class="tw:m-0 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-4 tw:gap-y-1 tw:tabular-nums tw:[&_dd]:m-0 tw:[&_dd]:[overflow-wrap:anywhere]">
      <dt>學生</dt><dd>{{ draft.student }}</dd>
      <dt>方案</dt><dd>{{ draft.plan }}</dd>
      <dt>總堂數</dt><dd>{{ draft.before.total }} → {{ draft.after.total }}</dd>
      <dt>剩餘堂數</dt><dd>{{ draft.before.remaining }} → {{ draft.after.remaining }}（已用 {{ draft.used }} 堂不變）</dd>
      <dt>取消的課</dt>
      <dd v-if="!draft.lessons.length">沒有已排的課會取消</dd>
      <dd v-else>{{ draft.lessons.length }} 堂</dd>
      <dd v-if="draft.lessons.length" class="tw:col-span-2">
        <ul class="tw:m-0 tw:list-none tw:p-0">
          <li v-for="(lesson, index) in draft.lessons" :key="index">{{ lesson.date.replaceAll('-', '/') }} {{ lesson.start }}–{{ lesson.end }} <span class="tw:inline-block">{{ lesson.subject }}</span></li>
        </ul>
      </dd>
    </dl>
    <dl v-else-if="caseKind === 'lesson_date'" class="tw:m-0 tw:grid tw:grid-cols-[auto_minmax(0,1fr)] tw:gap-x-4 tw:gap-y-1 tw:tabular-nums tw:[&_dd]:m-0 tw:[&_dd]:[overflow-wrap:anywhere]">
      <dt>學生</dt><dd>{{ draft.student }} · {{ draft.subject }}</dd>
      <dt>原時間</dt><dd>{{ lessonTime(draft.before) }}</dd>
      <dt>新時間</dt><dd>{{ lessonTime(draft.after) }}</dd>
      <dt>已用堂數</dt><dd>{{ draft.before.used ?? '未記錄' }} → {{ draft.after.used ?? '未記錄' }}</dd>
      <dt>剩餘堂數</dt><dd>{{ draft.before.remaining ?? '未記錄' }} → {{ draft.after.remaining ?? '未記錄' }}</dd>
      <dt>評量</dt><dd>{{ draft.evaluations }} 份</dd>
      <dt>更正後</dt><dd>待補點名</dd>
    </dl>
    <p v-else class="tw:m-0 tw:whitespace-pre-wrap tw:[overflow-wrap:anywhere]">{{ answered ? draft.existing_answer : draft.public_reply }}</p>
    <p v-if="answered" class="tw:m-0 tw:text-tpl-body">{{ selfFiled ? '這是您提出的問題。' : '' }}確認後會保留原答覆，從「已記錄未做」移到「已回答」。不會重發訊息，也不會更動收款或課程。</p>
    <p v-if="caseKind === 'public_reply'" class="tw:m-0 tw:tabular-nums">請在 {{ draft.approve_before.slice(11, 16) }} 前核准</p>
    <label>核准依據
      <Input v-model.trim="reference" autocomplete="off" maxlength="128" placeholder="founder-go-…" :disabled="phase === 'saving'"
        :aria-invalid="invalid" class="tw:min-h-11 tw:text-tpl-body" @input="invalid = false" />
    </label>
    <p v-if="invalid" role="alert" class="tw:m-0">請填寫以 founder-go- 開頭的核准依據。</p>
    <Button type="submit" :disabled="phase === 'saving'" class="tw:min-h-11 tw:text-tpl-body tw:sm:justify-self-end">
      {{ phase === 'saving' ? '核准中…' : copy.submit }}
    </Button>
    <ConfirmDialog v-model:open="confirming" :title="copy.title" :description="copy.description"
      confirm-label="確認核准" :destructive="!!copy.destructive" @confirm="approve" />
  </form>
</template>
