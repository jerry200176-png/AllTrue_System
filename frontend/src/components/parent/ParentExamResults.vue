<script setup>
// 段考成績 in the parent portal: every year's scores as one transcript, then the teacher's words from the latest three exams that have any.
// Read only.
// Nothing to show (no rounds, still loading, or the fetch failed) hides the whole section: it is an extra, not a page a parent
// came for, so it never adds an empty card or an error box to the 學習 tab. An answer for an older token (child switched) is dropped.
// The teacher's words are plain text (interpolation, never v-html); line breaks are kept.
import { computed, ref, watch } from 'vue';
import { getParentExamResults } from '../../api';
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card';
import ExamTranscript from '../exams/ExamTranscript.vue';
import ParentExamReport from './ParentExamReport.vue';

const props = defineProps({
  token: { type: String, required: true },
});

const rounds = ref([]);
let seq = 0;

async function load() {
  const my = ++seq;
  rounds.value = [];
  try {
    const body = await getParentExamResults(props.token);
    if (my === seq) rounds.value = (Array.isArray(body?.data) ? body.data : []).filter((r) => r?.subjects?.length);
  } catch {
    // Hidden on failure; see the note above.
  }
}

const rows = computed(() => rounds.value.flatMap((r) => r.subjects.map((x) => ({
  round_id: r.id, title: r.title, date: r.exam_date, grade: r.grade, subject: x.name, score: x.score, max_score: x.max_score, is_absent: x.is_absent,
}))));
const words = computed(() => rounds.value.filter((r) => r.subjects.some((x) => x.parent_comment)).slice(0, 3)); // rounds come newest first

watch(() => props.token, load);
load();
</script>

<template>
  <Card v-if="rounds.length" class="tw:gap-3 tw:py-5 tw:shadow-none" data-testid="parent-exam-results">
    <CardHeader class="tw:px-5">
      <CardTitle class="tw:m-0 tw:text-tpl-list tw:font-bold">段考成績</CardTitle>
    </CardHeader>
    <CardContent class="tw:flex tw:flex-col tw:gap-4 tw:px-5">
      <ExamTranscript :items="rows" />
      <section v-for="r in words" :key="r.id" :aria-labelledby="`exam-words-${r.id}`" data-testid="exam-words">
        <h4 :id="`exam-words-${r.id}`" class="tw:m-0 tw:text-tpl-body tw:font-bold tw:break-words">老師的話・{{ r.title }}</h4>
        <template v-for="(x, i) in r.subjects" :key="i">
          <p v-if="x.parent_comment" class="tw:mt-2 tw:mb-0 tw:text-tpl-body tw:text-tpl-secondary tw:whitespace-pre-line tw:break-words" data-testid="exam-comment">{{ x.name }}：{{ x.parent_comment }}</p>
        </template>
      </section>
    </CardContent>
  </Card>
  <ParentExamReport :token="token" @saved="load" />
</template>
