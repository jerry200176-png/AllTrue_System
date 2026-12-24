<!-- #6468: 主任助理. One sentence in, one answer out, by rules only (no model). It opens screens and saves nothing. -->
<template>
  <Card v-if="enabled" class="tpl-card tw:gap-3 tw:rounded-3xl tw:p-5 tw:shadow-tpl-card" data-testid="director-assistant">
    <h2 class="tw:flex tw:items-center tw:gap-3 tw:text-tpl-body tw:font-bold">
      <span class="tpl-tile tpl-g-orange tw:rounded-[0.6875rem] tw:shadow-tpl-tile"><MessageCircle :size="22" :stroke-width="1.5" aria-hidden="true" /></span>
      主任助理
    </h2>
    <form class="tw:flex tw:min-w-0 tw:gap-2" @submit.prevent="submit">
      <Input
        ref="box"
        v-model="text"
        type="text"
        class="tw:h-14 tw:rounded-2xl tw:text-tpl-body tw:md:text-tpl-body"
        placeholder="要做什麼？"
        aria-label="跟主任助理說要做什麼"
        autocomplete="off"
        enterkeyhint="send"
      />
      <Button type="submit" class="tw:h-14 tw:rounded-2xl tw:px-5 tw:text-tpl-body tw:font-bold" :disabled="busy">{{ busy ? '找課中…' : '送出' }}</Button>
    </form>
    <div v-if="!answers.length" class="tw:flex tw:flex-wrap tw:gap-2">
      <Button v-for="example in ASSISTANT_EXAMPLES" :key="example" type="button" variant="outline" class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:text-tpl-body" @click="fill(example)">{{ example }}</Button>
    </div>
    <ul role="log" aria-label="助理的回答" class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:gap-3 tw:p-0 tw:text-tpl-body" :class="{ 'tw:hidden': !answers.length }">
      <li v-for="item in answers" :key="item.id" class="tw:min-w-0 tw:break-words">
        <span class="tw:block tw:text-tpl-secondary">{{ item.asked }}</span>
        <span class="tw:block tw:font-semibold">{{ item.answer }}</span>
      </li>
    </ul>
  </Card>
</template>

<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { MessageCircle } from 'lucide-vue-next';
import { Button } from './ui/button';
import { Card } from './ui/card';
import { Input } from './ui/input';
import { fetchClassSessionsProjection } from '../lib/classSessionsApi.js';
import { ASSISTANT_EXAMPLES, readAssistantSentence } from '../lib/directorAssistant.js';
import { captureRequestScope } from '../lib/requestScope.js';
import { parseScheduleSentence, sentenceRange, spokenDate } from '../lib/scheduleSentence.js';
import { ymdInTaipei } from '../lib/sessionDates.js';

const KEPT_ANSWERS = 3;
const props = defineProps({
  branchId: { type: [Number, String], default: null },
  getToken: { type: Function, required: true },
});
const emit = defineEmits(['navigate', 'show-leaves']);
const enabled = ref(false);
const text = ref('');
const busy = ref(false);
const answers = ref([]); // newest first, right under the box
const box = ref(null);

// Names and answers belong to one campus and one account.
let visit = 0;
let sameAccount = () => false;
let answerId = 0;
const current = (mine) => mine === visit && sameAccount();

watch(() => Number(props.branchId) || 0, async (campus) => {
  const mine = ++visit;
  sameAccount = captureRequestScope();
  enabled.value = false;
  busy.value = false;
  text.value = '';
  answers.value = [];
  if (!campus) return;
  try {
    const response = await fetch(`/api/v1/schedule-chain?branch_id=${campus}`, {
      headers: { Accept: 'application/json', Authorization: `Bearer ${props.getToken()}` },
    });
    const body = response.ok ? await response.json() : null;
    if (current(mine)) enabled.value = body?.enabled === true;
  } catch {
    // No answer means no pilot: the page stays as it was.
  }
}, { immediate: true });
onBeforeUnmount(() => { visit += 1; });

async function fill(example) {
  text.value = example;
  await nextTick();
  box.value?.$el?.focus();
}

function say(asked, answer, { done = false } = {}) {
  answers.value = [{ id: ++answerId, asked, answer }, ...answers.value].slice(0, KEPT_ANSWERS);
  if (done) text.value = '';
}

async function submit() {
  const asked = text.value.trim();
  if (!asked || busy.value) return;
  const request = readAssistantSentence(asked);
  if (request.kind !== 'lesson') {
    say(asked, request.answer, { done: request.kind !== 'unknown' });
    if (request.kind === 'open') emit('navigate', request.open);
    if (request.kind === 'leave-list') emit('show-leaves');
    return;
  }
  const mine = visit;
  const branchId = Number(props.branchId);
  const today = ymdInTaipei();
  busy.value = true;
  try {
    const { items } = await fetchClassSessionsProjection({ token: props.getToken(), branchId, ...sentenceRange(today) });
    if (!current(mine)) return;
    const result = parseScheduleSentence(asked, items, today);
    if (!result.ok) return say(asked, result.message);
    const { intent, lesson, newDate, newStart } = result;
    const { studentId, studentClassId: courseId, date, startTime } = lesson;
    say(asked, `帶你去看${lesson.studentName} ${spokenDate(date)}的課，按確認才會存。`, { done: true });
    emit('navigate', { target: 'calendar', studentId, courseId, date,
      action: { intent, branchId, courseId, date, startTime, newDate, newStart, isCurrent: captureRequestScope() } });
  } catch {
    if (current(mine)) say(asked, '課表讀不到，請再按一次送出。');
  } finally {
    if (mine === visit) busy.value = false;
  }
}
</script>
