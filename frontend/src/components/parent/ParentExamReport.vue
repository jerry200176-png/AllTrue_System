<script setup>
// #6225 填段考分數: the family fills in a score straight from the school's report card; it goes into the same row the teacher uses.
// No approval step. A different number from another person is never overwritten: both are shown until somebody checks.
// Nothing to fill in (no rounds, or the fetch failed) hides the card, like ParentExamResults around it.
import { nextTick, ref, watch } from 'vue';
import { getParentExamReportable, reportParentExamScore } from '../../api';
import { formatMd } from '../../lib/learningPlanGantt';
import { Button } from '../ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card';
import { Input } from '../ui/input';

const props = defineProps({ token: { type: String, required: true } });
const emit = defineEmits(['saved']);

const WHO = { teacher: '老師', parent: '家長', student: '學生' };
const rounds = ref([]);
const openKey = ref('');
const reporter = ref('parent');
const score = ref('');
const absent = ref(false);
const saving = ref(false);
const error = ref('');
const done = ref('');
let seq = 0;

async function load() {
  const my = ++seq;
  try {
    const body = await getParentExamReportable(props.token);
    if (my === seq) rounds.value = (Array.isArray(body?.data) ? body.data : []).filter((r) => r?.subjects?.length);
  } catch {
    // Hidden on failure; see the note above.
  }
}

const num = (v) => Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 });
const isFilled = (s) => s.is_absent || s.score != null;
const valueText = (value, isAbsent, source) => `${isAbsent ? '缺考' : num(value)}（${WHO[source] || '家人'}填）`;
const keyOf = (r, s) => `${r.id}-${s.id}`;

async function open(r, s) {
  openKey.value = keyOf(r, s);
  score.value = '';
  absent.value = false;
  error.value = '';
  done.value = '';
  await nextTick();
  document.getElementById(`exam-report-${openKey.value}`)?.focus();
}

async function close() {
  const key = openKey.value;
  openKey.value = '';
  await nextTick();
  document.getElementById(`exam-report-open-${key}`)?.focus();
}

async function submit(r, s) {
  if (saving.value || (!absent.value && String(score.value ?? '').trim() === '')) return; // never Number('') = 0
  const token = props.token;
  saving.value = true;
  error.value = '';
  try {
    const res = await reportParentExamScore(token, r.id, {
      exam_round_subject_id: s.id, score: absent.value ? null : Number(score.value), is_absent: absent.value, reporter: reporter.value,
    });
    if (token !== props.token) return;
    done.value = `${s.name}：${res?.message || '已送出。'}`;
    emit('saved');
    await load();
    saving.value = false; // the row button must be enabled before it can take focus
    await close();
  } catch (e) {
    if (token === props.token) error.value = e?.message || '沒有送出，請再試一次。';
  } finally {
    saving.value = false;
  }
}

watch(() => props.token, () => { rounds.value = []; openKey.value = ''; done.value = ''; load(); });
load();
</script>

<template>
  <Card v-if="rounds.length" class="tw:gap-3 tw:py-5 tw:shadow-none" data-testid="parent-exam-report">
    <CardHeader class="tw:px-5">
      <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">填段考分數</CardTitle>
    </CardHeader>
    <CardContent class="tw:flex tw:flex-col tw:gap-2 tw:px-5">
      <p role="status" :class="done ? 'tw:m-0 tw:text-tpl-body tw:font-semibold' : 'tw:sr-only'" data-testid="exam-report-done">{{ done }}</p>
      <details v-for="(r, i) in rounds" :key="r.id" :open="i === 0" class="tw:border-t tw:border-border">
        <summary class="tw:flex tw:min-h-11 tw:cursor-pointer tw:flex-wrap tw:items-center tw:gap-x-2 tw:text-tpl-body tw:font-bold">
          <span class="tw:break-words">{{ r.title }}</span>
          <span v-if="formatMd(r.exam_date)" class="tw:font-normal tw:text-tpl-secondary tw:tabular-nums">{{ formatMd(r.exam_date) }}</span>
        </summary>
        <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:p-0">
          <li v-for="s in r.subjects" :key="s.id" class="tw:border-t tw:border-border tw:py-2" data-testid="exam-report-subject">
            <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:text-tpl-body">
              <div class="tw:min-w-0">
                <span class="tw:font-semibold tw:break-words">{{ s.name }}</span>
                <span v-if="isFilled(s)" class="tw:ml-2 tw:tabular-nums">{{ valueText(s.score, s.is_absent, s.source) }}</span>
                <p v-if="s.needs_check" class="tw:m-0 tw:text-[var(--ds-warning-text)]" data-testid="exam-report-check">
                  另一個是 {{ valueText(s.pending_score, s.pending_is_absent, s.pending_source) }}，等老師核對
                </p>
              </div>
              <span v-if="s.staff_entered" class="tw:text-right tw:text-tpl-secondary" data-testid="exam-report-staff">老師已登記，之後公布</span>
              <Button v-else-if="openKey !== keyOf(r, s)" :id="`exam-report-open-${keyOf(r, s)}`" type="button" variant="outline" class="tw:min-h-11 tw:shadow-none" :disabled="saving" :aria-label="`${isFilled(s) ? '更正' : '填分數'} ${s.name}`" @click="open(r, s)">
                {{ isFilled(s) ? '更正' : '填分數' }}
              </Button>
            </div>
            <form v-if="openKey === keyOf(r, s)" class="tw:mt-2 tw:flex tw:flex-col tw:gap-3" @submit.prevent="submit(r, s)">
              <div role="group" aria-label="誰在填" class="tw:flex tw:gap-2">
                <Button v-for="who in ['parent', 'student']" :key="who" type="button" class="tw:min-h-11 tw:flex-1 tw:shadow-none" :variant="reporter === who ? 'default' : 'outline'" :aria-pressed="reporter === who" @click="reporter = who">我是{{ WHO[who] }}</Button>
              </div>
              <div class="tw:flex tw:items-center tw:gap-3 tw:text-tpl-body">
                <Input :id="`exam-report-${keyOf(r, s)}`" v-model="score" type="number" inputmode="decimal" min="0" :max="s.max_score" step="any" :required="!absent" :disabled="absent" :aria-label="`${s.name} 分數`" class="tw:h-11 tw:w-28 tw:text-[length:var(--tpl-text-body)]" />
                <span class="tw:whitespace-nowrap tw:text-tpl-secondary tw:tabular-nums">滿分 {{ num(s.max_score) }}</span>
                <label class="tw:m-0 tw:inline-flex tw:min-h-11 tw:items-center tw:gap-2 tw:whitespace-nowrap">
                  <input v-model="absent" type="checkbox" class="tw:m-0 tw:size-5" /> 缺考
                </label>
              </div>
              <p v-if="error" role="alert" class="tw:m-0 tw:text-tpl-body tw:text-[var(--ds-danger-text)]">{{ error }}</p>
              <div class="tw:flex tw:gap-2">
                <Button type="button" variant="outline" class="tw:min-h-11 tw:shadow-none" :disabled="saving" @click="close">取消</Button>
                <Button type="submit" class="tw:min-h-11 tw:flex-1 tw:shadow-none" :disabled="saving || (!absent && String(score) === '')">{{ saving ? '送出中…' : '送出' }}</Button>
              </div>
            </form>
          </li>
        </ul>
      </details>
    </CardContent>
  </Card>
</template>
