<script setup>
import { onUnmounted, ref, watch } from 'vue';
import { approveLoggedReview, getLoggedReview } from '../lib/bugReportsApi';
import ConfirmDialog from './app-overlay/ConfirmDialog.vue';
import { Button } from './ui/button';
import { Input } from './ui/input';

const props = defineProps({ bugId: { type: [String, Number], required: true }, selfFiled: Boolean });
const draft = ref(null);
const reference = ref('');
const confirming = ref(false);
const phase = ref('idle');
const invalid = ref(false);
const answered = ref(false);
let sequence = 0;

async function load() {
  const current = ++sequence;
  draft.value = null;
  reference.value = '';
  answered.value = false;
  confirming.value = invalid.value = false;
  phase.value = 'idle';
  try {
    const review = await getLoggedReview(props.bugId);
    if (sequence !== current || !review) return;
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
  invalid.value = !/^founder-go-[A-Za-z0-9_.:#/-]+$/.test(reference.value);
  confirming.value = !invalid.value && phase.value === 'review';
}

async function approve() {
  if (phase.value !== 'review' || !draft.value || invalid.value || !reference.value) return;
  const current = sequence;
  const { request_id, commit_sha } = draft.value;
  phase.value = 'saving';
  confirming.value = false;
  try {
    const result = await approveLoggedReview(props.bugId, {
      request_id, commit_sha, approval_reference: reference.value,
      ...(answered.value ? { answer_review_proof: draft.value.answer_review_proof } : {}),
    });
    if (sequence !== current) return;
    phase.value = result?.status === 'approved' && result.request_id === request_id ? 'approved' : 'failed';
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
onUnmounted(() => { sequence += 1; });
</script>

<template>
  <p v-if="phase === 'approved'" role="status">{{ answered ? '已核准，等待系統標記為已回答。' : '已核准，等待系統送出回覆。' }}</p>
  <div v-else-if="phase === 'failed'" role="alert" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
    無法確認草稿狀態
    <Button type="button" variant="outline" class="tw:min-h-11 tw:text-tpl-body" @click="load">重新核對</Button>
  </div>
  <form v-else-if="draft" :aria-label="answered ? '核准標記為已回答' : '核准不採用回覆'" class="tw:my-4 tw:grid tw:min-w-0 tw:gap-3 tw:rounded-lg tw:border tw:p-3 tw:text-tpl-body" @submit.prevent="review">
    <strong>{{ answered ? '請核對先前的公開答覆' : '暫不採用 · 待核准的公開回覆' }}</strong>
    <p class="tw:m-0 tw:whitespace-pre-wrap tw:[overflow-wrap:anywhere]">{{ answered ? draft.existing_answer : draft.public_reply }}</p>
    <p v-if="answered" class="tw:m-0 tw:text-tpl-body">{{ selfFiled ? '這是您提出的問題。' : '' }}確認後會保留原答覆，從「已記錄未做」移到「已回答」。不會重發訊息，也不會更動收款或課程。</p>
    <label>核准依據
      <Input v-model.trim="reference" autocomplete="off" maxlength="128" placeholder="founder-go-…" :disabled="phase === 'saving'"
        :aria-invalid="invalid" class="tw:min-h-11 tw:text-tpl-body" @input="invalid = false" />
    </label>
    <p v-if="invalid" role="alert" class="tw:m-0">請填寫以 founder-go- 開頭的核准依據。</p>
    <Button type="submit" :disabled="phase === 'saving'" class="tw:min-h-11 tw:text-tpl-body tw:sm:justify-self-end">
      {{ phase === 'saving' ? '核准中…' : answered ? '標記為已回答' : '核准回覆' }}
    </Button>
    <ConfirmDialog v-model:open="confirming" :title="answered ? '這則答覆已解決問題？' : '核准這則不採用回覆？'"
      :description="answered ? '系統會移出待辦，不會再傳送訊息。' : '系統核對後會公開回覆，送出後無法收回。'"
      confirm-label="確認核准" :destructive="!answered" @confirm="approve" />
  </form>
</template>
