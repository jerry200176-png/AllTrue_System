<script setup>
// Issue 6726: the teacher says the whole evaluation once; the form's own labels sort it into the fields below.
// Nothing is saved here: the parent fills its form and the teacher still presses the form's own save.
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import { Button } from '../ui/button';
import { Textarea } from '../ui/textarea';
import { dictationOverwrites, splitDictation } from '../../lib/evaluationDictation';
import { createOnDeviceRecognition, findOnDeviceRecognition } from '../../lib/onDeviceSpeech';

// The parent gives this component a :key per student and lesson, so nothing said for one is left for the next.
const props = defineProps({ form: { type: Object, default: () => ({}) } });
const emit = defineEmits(['fill']);

const spoken = ref('');
const leftover = ref('');
const filled = ref(0);
const listening = ref(false);

// A score or choice already in the form waits here until the teacher confirms the change.
const NAMES = { HomeworkStatus: '上次作業', QuizScore: '週考成績', Performance: '上課狀況' };
const CHOICE_TEXT = {
  completed: '已完成', partial: '部分完成', incomplete: '未完成', missing: '未攜帶',
  good: '良好', average: '普通', bad: '不良',
};
const waiting = ref({});
const changing = computed(() => dictationOverwrites(props.form, waiting.value));
const changeText = computed(() => changing.value.map(field => {
  const [from, to] = [props.form[field], waiting.value[field]].map(v => (field === 'QuizScore' ? v : CHOICE_TEXT[v] || v));
  return `${NAMES[field]} ${from} → ${to}`;
}).join('、'));

// The microphone button is there only when this browser can listen on the device itself (see onDeviceSpeech).
// Otherwise the teacher types, or uses the phone keyboard's own microphone.
const Recognition = shallowRef(null);
let recognition = null; // set until the browser says it has ended: the last words arrive after stop()
const fillAtEnd = ref(false);
onMounted(async () => { Recognition.value = await findOnDeviceRecognition(); });

function ended() {
  recognition = null;
  listening.value = false;
  if (!fillAtEnd.value) return;
  fillAtEnd.value = false;
  if (spoken.value.trim()) fillNow();
}

function toggleListening() {
  if (recognition) {
    recognition.stop();
    return;
  }
  const mine = createOnDeviceRecognition(Recognition.value);
  mine.onresult = event => {
    for (let i = event.resultIndex; i < event.results.length; i++) {
      if (event.results[i].isFinal) spoken.value = `${spoken.value}${event.results[i][0].transcript}，`;
    }
  };
  mine.onend = ended; // always comes, also after an error
  recognition = mine;
  listening.value = true;
  try {
    mine.start();
  } catch {
    ended();
  }
}

function fill() {
  if (!recognition) {
    fillNow();
    return;
  }
  fillAtEnd.value = true;
  recognition.stop();
}

function fillNow() {
  const { fields, unmatched } = splitDictation(spoken.value, props.form);
  const held = dictationOverwrites(props.form, fields);
  const pick = wanted => Object.fromEntries(Object.entries(fields).filter(([field]) => held.includes(field) === wanted));
  const ready = pick(false);
  // The latest words win; an earlier change not confirmed yet stays on offer.
  waiting.value = { ...Object.fromEntries(Object.entries(waiting.value).filter(([field]) => !(field in fields))), ...pick(true) };
  filled.value = Object.keys(ready).length;
  leftover.value = unmatched;
  if (filled.value) emit('fill', ready);
  spoken.value = unmatched; // what found no field stays here for the teacher to place
}

function confirmChange() {
  const fields = Object.fromEntries(changing.value.map(field => [field, waiting.value[field]]));
  filled.value += Object.keys(fields).length;
  waiting.value = {};
  emit('fill', fields);
}

onBeforeUnmount(() => {
  if (!recognition) return;
  recognition.onresult = null; // a late result belongs to the student or lesson just left
  recognition.onend = null;
  recognition.abort();
});
</script>

<template>
  <div class="form-group" data-testid="lr-dictation">
    <label for="lr-editor-dictation">用講的</label>
    <Textarea
      id="lr-editor-dictation"
      v-model="spoken"
      rows="2"
      maxlength="4000"
      placeholder="上次作業已完成，週考 85 分，授課進度 多項式乘法，卡在 分配律，本次作業 講義第 3 頁，上課狀況良好"
    />
    <div class="tw:mt-2 tw:flex tw:flex-wrap tw:gap-2">
      <Button v-if="Recognition" type="button" variant="outline" class="tw:min-h-11" :aria-pressed="listening" :disabled="fillAtEnd" data-testid="lr-dictation-listen" @click="toggleListening">
        <span aria-hidden="true" class="material-symbols-outlined">{{ listening ? 'stop_circle' : 'mic' }}</span>
        {{ listening ? '停止' : '開始講' }}
      </Button>
      <Button type="button" class="tw:min-h-11" :disabled="fillAtEnd || (!listening && !spoken.trim())" data-testid="lr-dictation-fill" @click="fill">填入下方</Button>
    </div>
    <div v-if="changing.length" class="tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-2" role="status" data-testid="lr-dictation-change">
      <span>要改成：{{ changeText }}</span>
      <Button type="button" variant="outline" class="tw:min-h-11" data-testid="lr-dictation-confirm" @click="confirmChange">確定更改</Button>
    </div>
    <p v-if="filled || leftover" class="lr-editor-hint" role="status" data-testid="lr-dictation-status">
      <template v-if="filled">已填 {{ filled }} 格，請看過再送出。</template>
      <template v-if="leftover">上面這段沒對到格子，請自己填。</template>
    </p>
  </div>
</template>
