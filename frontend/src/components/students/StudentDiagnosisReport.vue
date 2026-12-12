<script setup>
// #6225 v3: 產生報告 -> at most one skippable question -> editable text -> copy. Never sent from here.
// `drafts` lives in the parent (one per subject), so switching tab or subject loses nothing typed.
import { computed, nextTick, ref, watch } from 'vue';
import { Button } from '../ui/button';
import { ASK, buildReport, needsAnswer, pendingCount } from '../../lib/diagnosisReport';

const props = defineProps({
  subject: { type: String, default: '' }, subjects: { type: Array, default: () => [] },
  source: { type: Object, required: true }, // buildReport's input except `answer`
  ready: { type: Boolean, default: true }, partial: { type: Boolean, default: false },
});
const drafts = defineModel('drafts', { type: Object, required: true });
const emit = defineEmits(['pick']);

const waiting = computed(() => (props.subject ? pendingCount(props.source) : 0));
const asking = ref(false), copied = ref(''), box = ref(null), panel = ref(null);
const text = computed({ get: () => drafts.value[props.subject], set: (v) => { drafts.value = { ...drafts.value, [props.subject]: v }; copied.value = ''; } });
watch(() => props.subject, () => { asking.value = false; copied.value = ''; });

// The pressed button goes away: focus the panel, not the textarea, so a phone does not open its keyboard over the text.
const settle = async () => { await nextTick(); panel.value?.focus(); };
function write(answer = '') {
  asking.value = false;
  text.value = buildReport({ ...props.source, answer });
  settle();
}
const clear = () => { text.value = undefined; settle(); };
const start = () => { if (needsAnswer(props.source)) { asking.value = true; settle(); } else write(); };
async function copy() {
  let done = false;
  try { await navigator.clipboard.writeText(text.value); done = true; } catch { box.value?.focus(); box.value?.select(); try { done = document.execCommand('copy'); } catch { /* told below */ } }
  copied.value = done ? '已複製' : '沒有複製成功，請長按文字自己複製';
}
</script>

<template>
  <div ref="panel" tabindex="-1" class="tw:flex tw:flex-col tw:gap-3 tw:outline-none" data-testid="diagnosis-report">
    <p v-if="partial" role="status" class="tw:m-0">學習計畫或校考日期沒有載入，報告可能少一段。</p>
    <p v-if="waiting" role="status" class="tw:m-0">有 {{ waiting }} 筆評量待審，沒有寫進報告。</p>
    <template v-if="!subject">
      <p v-if="!subjects.length" class="tw:m-0">還沒有上課或成績紀錄。</p>
      <div v-else class="tw:flex tw:flex-wrap tw:gap-2" role="group" aria-label="選科目">
        <Button v-for="s in subjects" :key="s" variant="outline" class="tw:min-h-11 tw:text-tpl-body" @click="emit('pick', s)">{{ s }}</Button>
      </div>
    </template>
    <div v-else-if="asking" class="tw:flex tw:flex-col tw:gap-3" data-testid="report-question">
      <p class="tw:m-0 tw:font-semibold">{{ ASK }}</p>
      <div class="tw:flex tw:flex-wrap tw:gap-2">
        <Button variant="outline" class="tw:min-h-11 tw:text-tpl-body" @click="write('own')">能自己起手</Button>
        <Button variant="outline" class="tw:min-h-11 tw:text-tpl-body" @click="write('hint')">需要提示</Button>
        <Button variant="ghost" class="tw:min-h-11 tw:text-tpl-body" @click="write('skip')">略過</Button>
      </div>
    </div>
    <template v-else-if="text != null">
      <textarea ref="box" v-model="text" :aria-label="`${subject} 學習診斷報告`" rows="16" class="tw:w-full tw:rounded-lg tw:border tw:border-border tw:bg-background tw:p-3 tw:text-tpl-body tw:leading-relaxed"></textarea>
      <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
        <Button class="tw:min-h-11 tw:text-tpl-body" @click="copy">複製</Button>
        <span role="status">{{ copied }}</span>
        <Button variant="ghost" class="tw:ml-auto tw:min-h-11 tw:text-tpl-body" @click="clear">清掉重寫</Button>
      </div>
    </template>
    <div v-else><Button class="tw:min-h-11 tw:text-tpl-body" :disabled="!ready" @click="start">產生報告</Button></div>
  </div>
</template>
