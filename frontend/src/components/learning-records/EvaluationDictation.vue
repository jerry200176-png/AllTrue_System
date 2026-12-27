<script setup>
// #6726: the teacher says the whole evaluation once; the form's own labels sort it into the fields below.
// Nothing is saved here: the parent fills its form and the teacher still presses the form's own save.
import { onBeforeUnmount, ref } from 'vue';
import { Button } from '../ui/button';
import { Textarea } from '../ui/textarea';
import { splitDictation } from '../../lib/evaluationDictation';

const emit = defineEmits(['fill']);

const spoken = ref('');
const leftover = ref('');
const filled = ref(0);
const listening = ref(false);

// The phone keyboard's own microphone works everywhere; this button is for browsers that can listen themselves.
const Recognition = typeof window === 'undefined' ? null : window.SpeechRecognition || window.webkitSpeechRecognition;
let recognition = null;

function toggleListening() {
  if (listening.value) {
    recognition?.stop();
    return;
  }
  recognition = new Recognition();
  recognition.lang = 'zh-TW';
  recognition.continuous = true;
  recognition.onresult = event => {
    for (let i = event.resultIndex; i < event.results.length; i++) {
      if (event.results[i].isFinal) spoken.value = `${spoken.value}${event.results[i][0].transcript}，`;
    }
  };
  recognition.onend = () => { listening.value = false; };
  recognition.onerror = () => { listening.value = false; };
  recognition.start();
  listening.value = true;
}

function fill() {
  recognition?.stop();
  const { fields, unmatched } = splitDictation(spoken.value);
  filled.value = Object.keys(fields).length;
  leftover.value = unmatched;
  if (filled.value) emit('fill', fields);
  spoken.value = unmatched; // what found no field stays here for the teacher to place
}

onBeforeUnmount(() => recognition?.abort());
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
      <Button v-if="Recognition" type="button" variant="outline" class="tw:min-h-11" :aria-pressed="listening" data-testid="lr-dictation-listen" @click="toggleListening">
        <span aria-hidden="true" class="material-symbols-outlined">{{ listening ? 'stop_circle' : 'mic' }}</span>
        {{ listening ? '停止' : '開始講' }}
      </Button>
      <Button type="button" class="tw:min-h-11" :disabled="!spoken.trim()" data-testid="lr-dictation-fill" @click="fill">填入下方</Button>
    </div>
    <p v-if="filled || leftover" class="lr-editor-hint" role="status" data-testid="lr-dictation-status">
      <template v-if="filled">已填 {{ filled }} 格，請看過再送出。</template>
      <template v-if="leftover">上面這段沒對到格子，請自己填。</template>
    </p>
  </div>
</template>
