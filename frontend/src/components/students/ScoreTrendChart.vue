<script setup>
// Score trend: one line per subject, score as % of full marks over time. Plain SVG, no chart library.
// `items` = the score rows the 成績 tab already lists ({ date, subject, title, score, max_score, is_absent }).
import { computed } from 'vue';

const props = defineProps({ items: { type: Array, default: () => [] } });
const TONES = ['var(--ds-primary)', 'var(--ds-info)', 'var(--ds-success)', 'var(--ds-danger)', 'var(--ds-warning)'];
const W = 320, H = 150, L = 30, R = 10, T = 10, B = 22;
const GRID = [0, 60, 100];
const y = pct => T + (1 - pct / 100) * (H - T - B);

const series = computed(() => {
  const rows = props.items
    .filter(i => !i.is_absent && i.score != null && Number(i.max_score) > 0 && i.date)
    .map(i => ({ ...i, t: Date.parse(i.date), pct: Math.max(0, Math.min(100, (Number(i.score) / Number(i.max_score)) * 100)) }))
    .filter(i => Number.isFinite(i.t))
    .sort((a, b) => a.t - b.t || Number(a.id) - Number(b.id)); // same day: the list comes newest id first, so order by id
  if (!rows.length) return [];
  const t0 = rows[0].t, span = Math.max(1, rows[rows.length - 1].t - t0);
  const by = new Map();
  for (const r of rows) {
    const key = r.subject || '未分科';
    if (!by.has(key)) by.set(key, []);
    by.get(key).push({ x: L + ((r.t - t0) / span) * (W - L - R), y: y(r.pct), pct: Math.round(r.pct), date: r.date, title: r.title || '' });
  }
  return [...by].map(([name, points], i) => ({
    name, points, color: TONES[i % TONES.length], dashed: i >= TONES.length,
    path: points.map((p, k) => `${k ? 'L' : 'M'}${p.x.toFixed(1)} ${p.y.toFixed(1)}`).join(' '),
    last: points[points.length - 1].pct,
    delta: points.length > 1 ? points[points.length - 1].pct - points[points.length - 2].pct : null,
  }));
});
const drawable = computed(() => series.value.some(s => s.points.length > 1));
const ends = computed(() => {
  const dates = props.items.filter(i => !i.is_absent && i.score != null && i.date).map(i => i.date).sort();
  return dates.length ? [dates[0], dates[dates.length - 1]] : [];
});
const summary = computed(() => `成績趨勢：${series.value.map(s => `${s.name} 最近 ${s.last} 分`).join('、')}`);
const deltaText = d => (d > 0 ? `↑${d}` : d < 0 ? `↓${-d}` : '持平');
</script>

<template>
  <figure v-if="drawable" data-testid="score-trend" class="tw:m-0 tw:rounded-lg tw:border tw:p-3">
    <figcaption class="tw:mb-2 tw:text-tpl-body tw:font-semibold">成績趨勢<span class="tw:ml-2 tw:text-tpl-caption tw:font-normal tw:text-muted-foreground">換算成百分制</span></figcaption>
    <svg :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="summary" class="tw:block tw:h-auto tw:w-full tw:max-h-64">
      <g v-for="g in GRID" :key="g">
        <line :x1="L" :x2="W - R" :y1="y(g)" :y2="y(g)" stroke="var(--ds-border)" :stroke-dasharray="g === 60 ? '3 3' : null" stroke-width="1" />
        <text :x="L - 4" :y="y(g) + 3" text-anchor="end" font-size="9" fill="currentColor" opacity="0.7">{{ g }}</text>
      </g>
      <text :x="L" :y="H - 6" font-size="9" fill="currentColor" opacity="0.7">{{ ends[0] }}</text>
      <text :x="W - R" :y="H - 6" text-anchor="end" font-size="9" fill="currentColor" opacity="0.7">{{ ends[1] }}</text>
      <g v-for="s in series" :key="s.name">
        <path v-if="s.points.length > 1" :d="s.path" fill="none" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" :stroke-dasharray="s.dashed ? '5 3' : null" :style="{ stroke: s.color }" />
        <circle v-for="(p, k) in s.points" :key="k" :cx="p.x" :cy="p.y" r="3" :style="{ fill: s.color }"><title>{{ p.date }} {{ s.name }} {{ p.title }}：{{ p.pct }} 分</title></circle>
      </g>
    </svg>
    <ul class="tw:m-0 tw:mt-2 tw:flex tw:list-none tw:flex-wrap tw:gap-x-4 tw:gap-y-1 tw:p-0 tw:text-tpl-caption">
      <li v-for="s in series" :key="s.name" class="tw:flex tw:items-center tw:gap-1.5">
        <span aria-hidden="true" class="tw:inline-block tw:size-2.5 tw:rounded-full" :style="{ background: s.color }"></span>
        <span>{{ s.name }}</span><strong class="tw:tabular-nums">{{ s.last }}</strong>
        <span v-if="s.delta != null" class="tw:tabular-nums tw:text-muted-foreground">{{ deltaText(s.delta) }}</span>
      </li>
    </ul>
  </figure>
</template>
