<script setup>
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { ymdInTaipei } from '../../lib/sessionDates';
import { studyAnswer, studyFocus, studyQuestion } from '../../lib/parentStudyAnswer';
import { Button } from '../ui/button';
import { Input } from '../ui/input';

const props = defineProps({
  start: { type: String, required: true },
  tasks: { type: Array, required: true },
  partial: Boolean,
  loading: Boolean,
  error: { type: String, default: '' },
});
const emit = defineEmits(['query']);
const question = ref('');
const context = shallowRef(null);
const prompt = ref('');
const lifetime = 5 * 60_000;
let expiry;
let expiresAt = 0;

function forget() {
  clearTimeout(expiry);
  expiresAt = 0;
  context.value = null;
  question.value = '';
  prompt.value = '';
}
onBeforeUnmount(forget);
watch(() => props.error, (error) => { if (error) forget(); });

const focus = computed(() => props.partial || props.error || props.loading ? null
  : studyFocus(props.tasks, props.start, ymdInTaipei()));

function remember(selection) {
  context.value = selection;
  clearTimeout(expiry);
  expiresAt = Date.now() + lifetime;
  expiry = setTimeout(forget, lifetime);
}

function reveal(event) {
  if (event.currentTarget.parentElement.open || !focus.value) return;
  // Opening the already loaded list needs no new query. Typed follow-ups always recheck the session.
  remember(focus.value.question);
}

function ask(text) {
  if (props.loading || !text.trim()) return;
  const previous = Date.now() < expiresAt ? context.value : null;
  const result = studyQuestion(text, ymdInTaipei(), previous);
  question.value = '';
  prompt.value = result.message || '';
  remember(result.message ? result.clarify ?? null : result);
  if (result.message) return;
  // Reuse the current child's authenticated week read, even for a same-week follow-up.
  emit('query', result.start);
}

const answer = computed(() => {
  if (prompt.value) return prompt.value;
  if (!context.value || props.error) return '';
  if (props.loading) return '正在確認讀書任務…';
  if (context.value.start !== props.start) return '';
  return studyAnswer(context.value, props.tasks, props.partial, context.value === focus.value?.question);
});
</script>

<template>
  <details @toggle="!$event.target.open && forget()">
    <summary class="tw:cursor-pointer tw:py-3 tw:text-tpl-body tw:font-semibold" @click="reveal">
      {{ prompt || (context && context !== focus?.question) ? '問讀書進度' : focus?.label || '問讀書進度' }}
    </summary>
    <p role="status" class="tw:m-0 tw:mb-2 tw:text-tpl-body tw:whitespace-pre-line tw:break-words" data-testid="study-answer">
      <Button v-if="context?.confirmDue" type="button" variant="outline"
        class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:py-2 tw:text-tpl-body tw:text-balance" @click="ask('好')">{{ answer }}</Button>
      <template v-else>{{ answer }}</template>
    </p>
    <form class="tw:flex tw:gap-2" @submit.prevent="ask(question)">
      <Input v-model="question" class="tw:h-11 tw:min-w-0" aria-label="詢問目前孩子的讀書任務" maxlength="80"
        autocomplete="off" placeholder="這週還有哪些功課沒做？" />
      <Button type="submit" class="tw:h-11 tw:shrink-0" :disabled="loading || !question.trim()">查詢</Button>
    </form>
  </details>
</template>
