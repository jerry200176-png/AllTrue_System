<!-- #6440: headquarters' weekly look at parents' LINE questions. Absent until a campus has the switch on and a message came in. -->
<template>
  <Card v-if="shown" class="tw:w-full tw:max-w-2xl tw:gap-4 tw:px-4 tw:py-5 tw:shadow-none tw:md:px-6" data-testid="parent-message-weeks">
    <h3 class="tw:m-0 tw:text-tpl-list tw:font-bold">家長訊息</h3>
    <table class="tw:w-full tw:border-collapse tw:text-tpl-body">
      <thead>
        <tr>
          <th scope="col" :class="[head, 'tw:text-left']"><span class="tw:sr-only">項目</span></th>
          <th v-for="column in columns" :key="column.name" scope="col" :class="[head, 'tw:w-20 tw:text-right']">{{ column.name }}</th>
        </tr>
      </thead>
      <tbody v-for="group in GROUPS" :key="group.key">
        <tr>
          <th scope="row" :class="[cell, 'tw:text-left tw:font-bold']">{{ group.label }}</th>
          <td v-for="column in columns" :key="column.name" :class="[cell, 'tw:text-right tw:font-bold tw:tabular-nums']">{{ group.key === 'asked' ? column.week.total : '' }}</td>
        </tr>
        <tr v-for="[key, label] in group.rows" :key="key">
          <th scope="row" :class="[cell, 'tw:pl-4 tw:text-left tw:font-normal']">{{ label }}</th>
          <td v-for="column in columns" :key="column.name" :class="[cell, 'tw:text-right tw:tabular-nums']">{{ column.week[group.key][key] }}</td>
        </tr>
      </tbody>
    </table>
    <template v-if="unclear.length">
      <h4 class="tw:m-0 tw:text-tpl-body tw:font-bold">最常看不懂的句子</h4>
      <ol class="tw:m-0 tw:grid tw:list-none tw:gap-2 tw:p-0 tw:text-tpl-body" data-testid="unclear-sentences">
        <li v-for="(item, index) in unclear" :key="index" class="tw:flex tw:items-start tw:justify-between tw:gap-4">
          <span class="tw:min-w-0 tw:[overflow-wrap:anywhere]">{{ item.text }}</span>
          <span class="tw:shrink-0 tw:font-bold tw:tabular-nums">{{ item.count }} 次</span>
        </li>
      </ol>
    </template>
  </Card>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { Card } from '@/components/ui/card';

const props = defineProps({
  token: { type: String, default: '' },
  refreshing: { type: Boolean, default: false }, // the page's own 重新整理
});
const GROUPS = [
  { key: 'asked', label: '家長問了幾句', rows: [['schedule', '課表'], ['attendance', '到班'], ['balance', '剩餘堂數'], ['unpaid', '費用'], ['leave', '請假'], ['makeup', '補課'], ['handoff', '退費、客訴、安全'], ['unclear', '看不懂']] },
  { key: 'answered', label: '主任怎麼處理', rows: [['sent', '原樣送出'], ['edited', '改過再送'], ['typed', '自己寫'], ['closed', '不用回'], ['waiting', '還沒處理']] },
];
const head = 'tw:border-0 tw:bg-transparent tw:px-0 tw:py-2 tw:text-tpl-body tw:font-semibold tw:normal-case tw:text-tpl-secondary';
const cell = 'tw:border-0 tw:border-t tw:border-solid tw:border-border tw:bg-transparent tw:px-0 tw:py-2 tw:text-tpl-body tw:normal-case tw:text-foreground';

const weeks = ref([]); // this week, last week
const unclear = ref([]);
const columns = computed(() => ['本週', '上週'].map((name, i) => ({ name, week: weeks.value[i] })));
const shown = computed(() => weeks.value.length === 2 && weeks.value.some((week) => week.total > 0));

let latest = 0;
async function load() {
  const mine = ++latest;
  try {
    const response = await fetch('/api/v1/admin/parent-message-weeks', { headers: { Accept: 'application/json', Authorization: `Bearer ${props.token}` } });
    if (mine !== latest) return;
    // Signed out or no longer allowed: families' words go at once, whatever the answer holds.
    if (response.status === 401 || response.status === 403) { weeks.value = []; unclear.value = []; }
    if (!response.ok) return;
    const body = await response.json();
    if (mine !== latest) return;
    weeks.value = Array.isArray(body.weeks) ? body.weeks : [];
    unclear.value = Array.isArray(body.unclear) ? body.unclear : [];
  } catch {
    // Offline: what is on the page stays.
  }
}

watch(() => props.token, () => { weeks.value = []; unclear.value = []; load(); }, { immediate: true });
watch(() => props.refreshing, (now) => { if (now) load(); });
</script>
