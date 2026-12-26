<!-- #6468: 主任助理. One sentence in, one answer out, by rules only (no model). It opens screens and changes no lesson; only the kind of sentence and how it ended is kept, never the words. -->
<template>
  <Card v-if="enabled" class="tpl-card tw:gap-3 tw:rounded-3xl tw:p-5 tw:shadow-tpl-card" data-testid="director-assistant">
    <h2 class="tw:flex tw:items-center tw:gap-3 tw:text-tpl-body tw:font-bold">
      <span class="tpl-tile tpl-g-orange tw:rounded-[0.6875rem] tw:shadow-tpl-tile"><MessageCircle :size="22" :stroke-width="1.5" aria-hidden="true" /></span>
      主任助理
    </h2>
    <form class="tw:flex tw:min-w-0 tw:gap-2" @submit.prevent="send(text)">
      <Input
        v-model="text"
        type="text"
        class="tw:h-14 tw:rounded-2xl tw:text-tpl-body tw:md:text-tpl-body"
        placeholder="要做什麼？"
        aria-label="跟主任助理說要做什麼"
        autocomplete="off"
        enterkeyhint="send"
      />
      <Button type="submit" class="tw:h-14 tw:rounded-2xl tw:px-5 tw:text-tpl-body tw:font-bold" :disabled="busy">送出</Button>
    </form>
    <div v-if="!answers.length" class="tw:flex tw:flex-wrap tw:gap-2">
      <Button v-for="example in ASSISTANT_EXAMPLES" :key="example" type="button" variant="outline" class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:text-tpl-body" @click="send(example)">{{ example }}</Button>
    </div>
    <ul role="log" aria-label="助理的回答" class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:gap-3 tw:p-0 tw:text-tpl-body" :class="{ 'tw:hidden': !answers.length }">
      <li v-for="item in answers" :key="item.id" class="tw:min-w-0 tw:break-words">
        <span class="tw:block tw:text-tpl-secondary">{{ item.asked }}</span>
        <span v-if="item.answer" class="tw:block tw:font-semibold">{{ item.answer }}</span>
        <span v-else role="status" class="tw:block tw:font-semibold">正在看課表…</span>
        <span v-if="item.choices.length" class="tw:mt-2 tw:flex tw:flex-wrap tw:gap-2">
          <Button v-for="choice in item.choices" :key="choice.name" type="button" variant="outline" class="tw:h-auto tw:min-h-11 tw:max-w-full tw:whitespace-normal tw:text-tpl-body" :disabled="busy" @click="send(choice.sentence)">{{ choice.name }}</Button>
        </span>
      </li>
    </ul>
  </Card>
</template>

<script setup>
import { onActivated, onBeforeUnmount, onDeactivated, ref, watch } from 'vue';
import { MessageCircle } from 'lucide-vue-next';
import { Button } from './ui/button';
import { Card } from './ui/card';
import { Input } from './ui/input';
import { recordSentence } from '../lib/assistantLog.js';
import { fetchClassSessionsProjection } from '../lib/classSessionsApi.js';
import { ASSISTANT_EXAMPLES, askWhatFor, readAssistantSentence } from '../lib/directorAssistant.js';
import { captureRequestScope } from '../lib/requestScope.js';
import { onlyName, parseScheduleSentence, sentenceRange, sentenceShape, spokenDate } from '../lib/scheduleSentence.js';
import { ymdInTaipei } from '../lib/sessionDates.js';

const KEPT_ANSWERS = 3;
const LOOKUP_MS = 10000;
const props = defineProps({
  branchId: { type: [Number, String], default: null },
  getToken: { type: Function, required: true },
});
const emit = defineEmits(['navigate', 'show-leaves']);
const enabled = ref(false);
const text = ref('');
const busy = ref(false);
const answers = ref([]); // newest first, right under the box

// Names and answers belong to one campus and one account.
let visit = 0;
let sameAccount = () => false;
let answerId = 0;
let lookups = 0; // leaving the home page drops the lookup in flight

async function start() {
  const campus = Number(props.branchId) || 0;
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
    if (mine === visit && sameAccount()) enabled.value = body?.enabled === true;
  } catch {
    // No answer means no pilot: the page stays as it was.
  }
}
watch(() => Number(props.branchId) || 0, start, { immediate: true });
// The campus can change and change back while another page is open: same branchId, but a new visit.
onActivated(() => { if (!sameAccount()) start(); });
onDeactivated(() => {
  if (!busy.value) return;
  lookups += 1;
  busy.value = false;
  answers.value = answers.value.map((item) => (item.answer ? item : { ...item, answer: '你離開了首頁，沒有打開那堂課，請再送出一次。' }));
});
onBeforeUnmount(() => { visit += 1; });

/** Shows the sentence at once; the returned function fills in its one answer. */
function echo(asked) {
  const id = ++answerId;
  answers.value = [{ id, asked, answer: '', choices: [] }, ...answers.value].slice(0, KEPT_ANSWERS);
  return (answer, { done = false, choices = [] } = {}) => {
    answers.value = answers.value.map((item) => (item.id === id ? { ...item, answer, choices } : item));
    if (done) text.value = '';
  };
}

/** The lessons of these five weeks. Gives up after LOOKUP_MS, so a line that hangs still gets an answer. */
async function lookUp(branchId, today) {
  let timer;
  const late = new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('timeout')), LOOKUP_MS); });
  try {
    const { items } = await Promise.race([fetchClassSessionsProjection({ token: props.getToken(), branchId, ...sentenceRange(today) }), late]);
    return items;
  } finally {
    clearTimeout(timer);
  }
}

async function send(sentence) {
  const asked = sentence.trim();
  if (!asked || busy.value) return;
  text.value = asked; // stays in the box until it is understood, so it can be corrected
  const say = echo(asked);
  const request = readAssistantSentence(asked);
  const branchId = Number(props.branchId);
  const token = props.getToken(); // the account that typed it, also when another one signs in while it looks
  const record = (understood, action = null, lessons = null) => {
    const shape = sentenceShape(asked, lessons);
    return recordSentence({ token, branchId, shape: { ...shape, intent: action ?? shape.intent }, understood, action });
  };
  if (request.kind !== 'lesson' && !request.maybeName) {
    say(request.answer, { done: request.kind !== 'unknown' });
    record(request.kind !== 'unknown', request.open?.target ?? (request.kind === 'leave-list' ? request.kind : null));
    if (request.kind === 'open') emit('navigate', request.open);
    if (request.kind === 'leave-list') emit('show-leaves');
    return;
  }
  const mine = visit;
  const lookup = ++lookups;
  const dropped = () => mine !== visit || lookup !== lookups;
  const isCurrent = captureRequestScope();
  const today = ymdInTaipei();
  busy.value = true;
  try {
    const lessons = await lookUp(branchId, today);
    if (dropped() || !isCurrent()) {
      record(null);
      return dropped() ? undefined : say('帳號或分校剛換過，請再送出一次。'); // dropped: another campus or page
    }
    if (request.maybeName) {
      const name = onlyName(asked, lessons);
      record(Boolean(name), null, lessons);
      return say(name ? askWhatFor(name) : request.answer);
    }
    const result = parseScheduleSentence(asked, lessons, today);
    if (!result.ok) {
      record(result.understood === true, null, lessons);
      return say(result.message, { choices: result.choices });
    }
    const { intent, lesson, newDate, newStart } = result;
    const { id: sessionId, studentId, studentClassId: courseId, date, startTime } = lesson;
    say(`帶你去看${lesson.studentName} ${spokenDate(date)}的課，按確認才會存。`, { done: true });
    emit('navigate', { target: 'calendar', studentId, courseId, date,
      action: { intent, branchId, courseId, sessionId, date, startTime, newDate, newStart, isCurrent, report: record(true, intent, lessons) } });
  } catch (error) {
    record(null);
    if (dropped()) return;
    if (error?.status === 403) say('這不是你的分校，什麼都沒有改。');
    else say('課表讀不到，什麼都沒有改，請再試一次。');
  } finally {
    if (!dropped()) busy.value = false;
  }
}
</script>
