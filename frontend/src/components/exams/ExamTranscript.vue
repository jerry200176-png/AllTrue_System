<script setup>
// #6225 歷年段考成績單, shared by the staff student file and the parent portal. Newest term open, older ones folded.
import { computed } from 'vue';
import { buildTranscript } from '../../lib/examTranscript';
import { formatMd } from '../../lib/learningPlanGantt';

const props = defineProps({ items: { type: Array, default: () => [] } });
const terms = computed(() => buildTranscript(props.items));
</script>

<template>
  <div v-if="terms.length" data-testid="exam-transcript" class="tw:flex tw:flex-col tw:gap-2">
    <details v-for="(t, i) in terms" :key="t.key" :open="i === 0" data-testid="transcript-term" class="tw:rounded-lg tw:border tw:border-border">
      <summary class="tw:min-h-11 tw:cursor-pointer tw:px-3 tw:py-2.5 tw:text-tpl-body tw:font-semibold">{{ t.title }}</summary>
      <div class="tw:overflow-x-auto tw:px-3 tw:pb-2" tabindex="0" role="region" :aria-label="t.title">
        <table class="tw:w-full tw:border-collapse tw:text-tpl-body">
          <thead>
            <tr>
              <th scope="col" class="tw:py-2 tw:pr-3 tw:text-left tw:text-tpl-caption tw:font-normal tw:text-tpl-secondary">科目</th>
              <th v-for="e in t.exams" :key="e.id" scope="col" class="tw:py-2 tw:pl-3 tw:text-right tw:text-tpl-caption tw:font-normal tw:text-tpl-secondary">
                {{ e.label }}<span v-if="formatMd(e.date)" class="tw:block tw:whitespace-nowrap tw:tabular-nums">{{ formatMd(e.date) }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in t.subjects" :key="s.name" class="tw:border-t tw:border-border">
              <th scope="row" class="tw:py-2.5 tw:pr-3 tw:text-left tw:font-normal tw:break-words">{{ s.name }}</th>
              <td v-for="(c, k) in s.cells" :key="k" class="tw:py-2.5 tw:pl-3 tw:text-right tw:whitespace-nowrap tw:tabular-nums" :class="/\d/.test(c) ? 'tw:font-semibold' : 'tw:text-tpl-secondary'">{{ c }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </details>
  </div>
</template>
