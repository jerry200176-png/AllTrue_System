<!--
  #6468 phase 1: the wanted slot is taken. Show which other lessons would have to move, ask the director, learn from a "no".
  Presentational: the parent owns the API calls.
-->
<template>
  <section class="tw:flex tw:flex-col tw:gap-3" aria-label="怎麼挪" data-testid="reschedule-chain">
    <Button v-if="!loading && !fits" type="button" variant="outline" class="tw:h-11" :disabled="submitting" @click="refusing = ''; $emit('plan')">{{ options ? '重新試排' : '幫我看怎麼挪' }}</Button>
    <p v-if="loading" role="status" class="tw:m-0 tw:text-tpl-body">正在試排…</p>
    <template v-if="options && !loading">
      <Alert v-if="fits" tone="success" title="這個時段排得進去"><p class="tw:m-0 tw:text-tpl-body">不用動到別人，直接按「確認調課」。</p></Alert>
      <Alert v-else-if="!options.length" tone="warning" title="這個時段挪不出來">
        <p class="tw:m-0 tw:text-tpl-body">{{ emptyReason || '卡住的學生前後 7 天都沒有空位。請換一個新時間再試。' }}</p>
      </Alert>
      <template v-else>
        <div>
          <h3 class="tw:m-0 tw:text-tpl-list tw:font-bold">這樣排可以嗎？</h3>
          <p class="tw:mt-1 tw:mb-0 tw:text-tpl-body">{{ requested.student_name }}要排進 {{ slot(requested.to) }}，需要一起動：</p>
        </div>
        <article v-for="(option, index) in options" :key="option.key" class="tw:rounded-md tw:border tw:border-border tw:p-3" :data-testid="`chain-option-${index}`">
          <ul class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:gap-3 tw:p-0">
            <li v-for="move in others(option)" :key="move.session_id" class="tw:text-tpl-body tw:[overflow-wrap:anywhere]">
              <strong>{{ move.student_name }}</strong>・{{ move.subject }}
              <span class="tw:block tw:tabular-nums tw:text-tpl-secondary tw:line-through">{{ slot(move.from) }}</span>
              <span class="tw:block tw:tabular-nums tw:font-semibold">改到 {{ slot(move.to) }}</span>
            </li>
          </ul>
          <div v-if="refusing !== option.key" class="tw:mt-3 tw:flex tw:gap-2">
            <Button type="button" class="tw:h-11 tw:flex-1" :variant="index === 0 ? 'default' : 'outline'" :disabled="submitting" @click="$emit('apply', option)">就這樣排</Button>
            <Button type="button" class="tw:h-11" variant="outline" :disabled="submitting" @click="refusing = option.key">不行</Button>
          </div>
          <div v-else class="tw:mt-3 tw:flex tw:flex-col tw:gap-2" role="group" aria-label="為什麼不行">
            <p class="tw:m-0 tw:text-tpl-body tw:font-semibold">為什麼不行？</p>
            <Button v-for="reason in reasonsFor(option)" :key="reason.label" type="button" variant="outline" class="tw:h-auto tw:min-h-11 tw:justify-start tw:whitespace-normal tw:text-left" :disabled="submitting" @click="refuse(reason.note)">{{ reason.label }}</Button>
            <Button type="button" variant="outline" class="tw:h-11 tw:justify-start" :disabled="submitting" @click="refusing = ''; $emit('dismiss', option)">只有這次不行，不用記</Button>
            <Button type="button" variant="ghost" class="tw:h-11" @click="refusing = ''">返回</Button>
          </div>
        </article>
        <p class="tw:m-0 tw:text-tpl-body">只動這一次，之後每週照舊。家長不會自動收到通知。</p>
      </template>
      <div v-if="notes.length" class="tw:border-t tw:pt-3">
        <h3 class="tw:m-0 tw:mb-2 tw:text-tpl-body tw:font-bold">排課筆記</h3>
        <ul class="tw:m-0 tw:list-none tw:p-0">
          <li v-for="note in notes" :key="note.id" class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:text-tpl-body">
            <span>{{ note.student_name }}：{{ note.text }}</span>
            <Button type="button" variant="ghost" class="tw:h-11" :aria-label="`刪除筆記：${note.student_name} ${note.text}`" :disabled="submitting" @click="$emit('forget', note)">刪除</Button>
          </li>
        </ul>
      </div>
    </template>
  </section>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

const props = defineProps({
  options: { type: Array, default: null }, // null = not asked yet
  notes: { type: Array, default: () => [] },
  emptyReason: { type: String, default: '' },
  fits: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  submitting: { type: Boolean, default: false },
});
const emit = defineEmits(['plan', 'apply', 'refuse', 'forget', 'dismiss']);
const refusing = ref('');
const others = option => option.moves.filter(move => !move.requested);
const requested = computed(() => props.options[0].moves.find(move => move.requested));

const WEEKDAYS = ['日', '一', '二', '三', '四', '五', '六'];
const weekday = date => new Date(`${date}T12:00:00`).getDay();
const slot = s => `${Number(s.date.slice(5, 7))}/${Number(s.date.slice(8, 10))}（${WEEKDAYS[weekday(s.date)]}）${s.start}–${s.end}`;

// One tap = one note the planner can obey. Only the lessons it chose to move; the director's own request is not up for debate.
function reasonsFor(option) {
  return others(option).flatMap((move) => {
    const iso = weekday(move.to.date) || 7;
    const day = `週${WEEKDAYS[weekday(move.to.date)]}`;
    const base = { student_id: move.student_id, student_name: move.student_name };
    return [
      { label: `記住：${move.student_name} ${day} ${move.to.start} 不行`, note: { ...base, kind: 'unavailable', weekday: iso, start_time: move.to.start, end_time: move.to.end } },
      { label: `記住：${move.student_name} ${day}整天都不行`, note: { ...base, kind: 'unavailable', weekday: iso } },
      { label: `記住：${move.student_name} 的課固定，不要動`, note: { ...base, kind: 'fixed' } },
    ];
  });
}
function refuse(note) {
  refusing.value = '';
  emit('refuse', note);
}
</script>
