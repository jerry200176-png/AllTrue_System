<template>
  <article class="slip" :class="[`slip--${doc.tone}`, { 'slip--split': split, 'slip--fit': split || doc.tone === 'receipt' }]">
    <header class="slip-top">
      <div class="slip-brand">
        <img :src="logoUrl" alt="" class="slip-logo" />
        <div class="slip-brand-text">
          <div class="slip-brand-name">{{ BRAND_TITLE }}</div>
          <div v-if="doc.campus_name" class="slip-brand-campus">{{ doc.campus_name }}</div>
        </div>
      </div>
      <div class="slip-doc">
        <div class="slip-doc-title">{{ doc.title }}</div>
        <div class="slip-doc-ref">{{ doc.ref_label }}</div>
      </div>
    </header>

    <section class="slip-hero">
      <div class="slip-hero-amount">
        <div class="slip-label">{{ doc.amount_label }}</div>
        <div class="slip-amount">{{ formatAmount(doc.amount) }}</div>
        <div v-if="doc.sub_amounts" class="slip-sub">{{ doc.sub_amounts }}</div>
      </div>
      <div v-if="doc.due" class="slip-hero-due">
        <div class="slip-label">{{ doc.due.label }}</div>
        <div class="slip-due">{{ doc.due.value }}</div>
        <div v-if="doc.due.hint" class="slip-overdue">{{ doc.due.hint }}</div>
      </div>
    </section>

    <dl class="slip-meta">
      <div v-for="m in doc.meta" :key="m.label">
        <dt>{{ m.label }}</dt>
        <dd>{{ m.value }}</dd>
      </div>
    </dl>

    <table v-if="doc.items.length" class="slip-items">
      <thead>
        <tr><th>項目</th><th v-if="hasPeriod">期間／堂數</th><th v-if="hasUnitPrice" class="num">單價</th><th class="num">金額</th></tr>
      </thead>
      <tbody>
        <tr v-for="(item, i) in doc.items" :key="i">
          <td>{{ item.description }}</td>
          <td v-if="hasPeriod" class="muted">{{ item.period || '—' }}</td>
          <td v-if="hasUnitPrice" class="num unit-price">{{ item.unit_price || '—' }}<div v-if="item.lesson_length">{{ item.lesson_length }}</div></td>
          <td class="num">{{ item.amount }}</td>
        </tr>
      </tbody>
      <tfoot v-if="doc.total">
        <tr><td :colspan="1 + (hasPeriod ? 1 : 0) + (hasUnitPrice ? 1 : 0)">合計</td><td class="num">{{ doc.total }}</td></tr>
      </tfoot>
    </table>

    <section v-if="doc.pass_through" class="slip-pass" data-testid="slip-pass-through">
      <div class="slip-section-title">代收款（非學費）</div>
      <ul class="slip-pass-list">
        <li v-for="(r, i) in doc.pass_through.rows" :key="i">
          <span class="slip-pass-title">{{ r.title }} <span class="slip-chip">{{ r.category }}</span></span>
          <span class="slip-pass-amount">{{ r.amount }}</span>
          <span class="slip-pass-state" :class="{ 'is-paid': r.paid }">{{ r.state }}</span>
        </li>
      </ul>
      <div class="slip-pass-total"><span>代收款未繳合計</span><span>{{ doc.pass_through.unpaid_total }}</span></div>
      <p class="slip-pass-note">代收款由補習班代為收取轉付，不屬於學費</p>
    </section>

    <p v-if="doc.planning_notice" class="slip-planning-notice" data-testid="slip-planning-notice" role="note">
      {{ doc.planning_notice }}
    </p>
    <p v-if="doc.unscheduled_notice" class="slip-unscheduled-notice" data-testid="slip-unscheduled-notice">
      {{ doc.unscheduled_notice }}
    </p>
    <section v-if="doc.sessions.length" class="slip-sessions">
      <div class="slip-section-title">
        {{ doc.session_title || '本期上課日期' }}
        <span class="slip-chip">共 {{ doc.sessions.length }} {{ doc.session_count_unit || '堂' }}</span>
        <span v-if="attendedCount" class="slip-chip slip-chip--done">已上 {{ attendedCount }} 堂</span>
      </div>
      <ol class="slip-session-list">
        <li v-for="(s, i) in shownSessions" :key="s.class_session_id || i">
          <span class="slip-session-no">{{ i + 1 }}</span>
          <span class="slip-session-date">{{ formatSessionDate(s.date) }}</span>
          <span class="slip-session-time">{{ formatTime(s, doc.tone) }}</span>
          <span v-if="hasSubject" class="slip-session-subject">{{ s.subject }}</span>
          <span class="slip-status" :class="`is-${statusTone(s.status)}`">{{ STATUS_ZH[s.status] || s.status || '排定' }}</span>
        </li>
      </ol>
      <p v-if="hiddenCount" class="slip-more">另有 {{ hiddenCount }} {{ doc.session_count_unit || '堂' }}未列出（共 {{ doc.sessions.length }} {{ doc.session_count_unit || '堂' }}）</p>
    </section>

    <section v-if="doc.note" class="slip-note">
      <div class="slip-label">備註</div>
      <p>{{ doc.note }}</p>
    </section>

    <section v-for="sec in doc.sections || []" :key="sec.label" class="slip-note slip-note--plain">
      <div class="slip-label">{{ sec.label }}</div>
      <p>{{ sec.text }}</p>
    </section>

    <div v-if="doc.sign_line" class="slip-sign">
      <span>經辦人：__________</span>
      <span>補習班用印：</span>
    </div>

    <footer class="slip-foot">
      <span>{{ doc.footer_note }}</span>
      <span>{{ formatBrandTitle(doc.campus_name) }}・{{ doc.generated_on }}</span>
    </footer>

    <div v-if="doc.watermark" class="slip-watermark">{{ doc.watermark }}</div>
  </article>
</template>

<script setup>
import { computed } from 'vue';
import {
  BRAND_TITLE, STATUS_ZH, formatAmount, formatBrandTitle, formatSessionDate, formatTime, statusTone, isDone, showSessionSubjects,
} from '../lib/billingDocumentView.js';
// Cropped 256px mark: the full logo.png has wide white margins.
import logoUrl from '../assets/slip-logo.png';

// One printable billing document (payment slip or receipt), exported as PNG
// by its modal. `doc` is a view model from lib/billingDocumentView.js.
const props = defineProps({
  doc: { type: Object, required: true },
});

const attendedCount = computed(() => props.doc.sessions.filter(s => isDone(s.status)).length);
const hasSubject = computed(() => showSessionSubjects(props.doc));
const split = computed(() => props.doc.items.some(i => i.priceSegment));
const hasPeriod = computed(() => props.doc.items.some(i => i.period));
const hasUnitPrice = computed(() => props.doc.items.some(i => i.unit_price));
// Receipts account for every lesson. Payment slips keep their preview limit.
const shownSessions = computed(() => props.doc.tone === 'receipt' ? props.doc.sessions : props.doc.sessions.slice(0, 40));
const hiddenCount = computed(() => props.doc.sessions.slice(shownSessions.value.length).length);
</script>

<style scoped>
/* ─── The slip (exported as PNG) ───────────────────────────────
   Uses the fixed --ds-print-* palette: the image goes to parents and must
   look the same regardless of the staff member's dark-mode setting. */
.slip {
  --slip-accent: var(--ds-print-accent);
  --slip-accent-wash: var(--ds-print-accent-wash);
  --slip-ink: var(--ds-print-ink);
  --slip-ink-2: var(--ds-print-ink-2);
  --slip-mute: var(--ds-print-mute);
  --slip-line: var(--ds-print-line);
  --slip-soft: var(--ds-print-soft);
  --slip-done: var(--ds-print-done);
  --slip-done-wash: var(--ds-print-done-wash);
  --slip-warn: var(--ds-print-warn);
  --slip-warn-wash: var(--ds-print-warn-wash);
  --slip-leave: var(--ds-print-leave);
  --slip-leave-wash: var(--ds-print-leave-wash);
  --slip-paper: var(--ds-print-paper);
  flex: 0 0 auto;
  /* Never stretched to the preview's height: the PNG is captured at this box's height, so the lesson rows below it were cut off. */
  align-self: flex-start;
  width: 580px;
  box-sizing: border-box;
  background: var(--slip-paper);
  color: var(--slip-ink);
  border-radius: 16px;
  border-top: 6px solid var(--slip-accent);
  box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
  padding: 28px 32px 22px;
  /* System CJK fonts only: they have real bold weights on every device and
     need no web-font embedding when the PNG is exported (WebKit dropped the
     embedded Noto Sans TC weights). */
  font-family: -apple-system, BlinkMacSystemFont, 'PingFang TC', 'Microsoft JhengHei', 'Noto Sans CJK TC', sans-serif;
  font-size: 13px;
  line-height: 1.5;
  position: relative;
}
.slip--fit {
  max-width: 100%;
  overflow-wrap: anywhere;
  container-type: inline-size;
}
.slip--receipt {
  --slip-accent: var(--ds-print-done);
  --slip-accent-wash: var(--ds-print-done-wash);
}
.slip--tuition {
  --slip-accent: var(--ds-print-accent-strong);
  --slip-accent-wash: var(--ds-print-accent-strong-wash);
}
.slip-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  padding-bottom: 18px;
  border-bottom: 1px solid var(--slip-line);
}
.slip-brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
.slip-logo { width: 56px; height: 56px; object-fit: contain; flex: 0 0 auto; }
/* in-app #444: the brand block may shrink but never wraps, so the name cannot drop onto the campus line. */
.slip-brand-text { min-width: 0; flex: 1 1 auto; }
.slip-brand-name { font-size: 15px; font-weight: 700; line-height: 1.4; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.slip-brand-campus { font-size: 12.5px; line-height: 1.4; color: var(--slip-mute); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.slip-doc { text-align: right; flex: 0 0 auto; }
.slip-doc-title { font-size: 20px; font-weight: 800; color: var(--slip-accent); letter-spacing: 0.04em; }
.slip-doc-ref { font-size: 12px; color: var(--slip-mute); }

.slip-label { font-size: 12px; font-weight: 600; color: var(--slip-ink-2); }
.slip-hero {
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 16px;
  margin: 18px 0 14px;
  padding: 18px 20px;
  background: var(--slip-accent-wash);
  border-radius: 12px;
}
.slip-amount {
  font-size: 34px;
  font-weight: 800;
  color: var(--slip-ink);
  font-variant-numeric: tabular-nums;
  line-height: 1.2;
  /* in-app #466: the PNG export can render the font wider than the page; a wrapped amount spilled out of the box. */
  white-space: nowrap;
}
.slip-sub { font-size: 12px; color: var(--slip-ink-2); margin-top: 2px; }
.slip-hero-due { text-align: right; }
.slip-due { font-size: 18px; font-weight: 700; font-variant-numeric: tabular-nums; }
.slip-overdue { font-size: 12px; font-weight: 700; color: var(--slip-accent); }

.slip-meta {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  gap: 8px 16px;
  margin: 0 0 16px;
}
.slip-meta dt { font-size: 11.5px; color: var(--slip-mute); }
.slip-meta dd { margin: 0; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }

.slip-items {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 18px;
}
.slip-items th {
  font-size: 11.5px;
  font-weight: 600;
  color: var(--slip-mute);
  text-align: left;
  padding: 8px 0;
  border-bottom: 1px solid var(--slip-line);
}
.slip-items td {
  padding: 10px 0;
  border-bottom: 1px solid var(--slip-line);
  vertical-align: top;
}
.slip-items td + td, .slip-items th + th { padding-left: 12px; }
.slip-items .num { text-align: right; white-space: nowrap; font-weight: 600; font-variant-numeric: tabular-nums; }
.slip-items .unit-price { font-weight: 400; color: var(--slip-ink-2); }
.slip-items .muted { color: var(--slip-ink-2); font-size: 12px; white-space: nowrap; font-variant-numeric: tabular-nums; }

.slip-section-title {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 14px;
  font-weight: 700;
  margin-bottom: 8px;
}
.slip-chip {
  font-size: 11px;
  font-weight: 600;
  color: var(--slip-ink-2);
  background: var(--slip-soft);
  border: 1px solid var(--slip-line);
  border-radius: 999px;
  padding: 1px 8px;
  white-space: nowrap;
}
.slip-chip--done { color: var(--slip-done); background: var(--slip-done-wash); border-color: transparent; }
.slip-session-list { list-style: none; margin: 0; padding: 0; }
.slip-planning-notice {
  color: var(--slip-warn);
  background: var(--slip-warn-wash);
  padding: 10px 12px;
  font-size: var(--ds-font-size-sm);
  line-height: 1.6;
}
.slip-unscheduled-notice {
  margin: 0 0 10px;
  padding: 8px 12px;
  border: 1px solid var(--slip-line);
  border-radius: var(--ds-radius-lg);
  background: var(--slip-soft);
  color: var(--slip-ink-2);
  font-size: var(--ds-font-size-xs);
  line-height: 1.5;
}
.slip-session-list li {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 6px 10px;
  border-radius: 6px;
  font-variant-numeric: tabular-nums;
}
.slip-session-list li:nth-child(odd) { background: var(--slip-soft); }
.slip-session-no { width: 18px; color: var(--slip-mute); font-size: 11px; text-align: right; }
.slip-session-date { width: 128px; font-weight: 600; }
.slip-session-time { width: 96px; color: var(--slip-ink-2); }
.slip--receipt .slip-session-time { flex-shrink: 0; white-space: nowrap; }
.slip-session-subject { flex: 1; color: var(--slip-mute); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.slip-status {
  margin-left: auto;
  font-size: 11px;
  font-weight: 700;
  border-radius: 4px;
  padding: 1px 8px;
  white-space: nowrap;
}
.slip-status.is-done { color: var(--slip-done); background: var(--slip-done-wash); }
.slip-status.is-warn { color: var(--slip-warn); background: var(--slip-warn-wash); }
.slip-status.is-leave { color: var(--slip-leave); background: var(--slip-leave-wash); }
.slip-status.is-planned { color: var(--slip-ink-2); background: var(--slip-soft); border: 1px solid var(--slip-line); }

/* 代收款: one column, a title line with its amount and a state line beneath (#439). */
.slip-pass { margin: 0 0 18px; padding: 12px 14px; background: var(--slip-soft); border: 1px solid var(--slip-line); border-radius: var(--ds-radius-lg); }
.slip-pass-list { list-style: none; margin: 0; padding: 0; }
.slip-pass-list li {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 0 12px;
  padding: 6px 0;
  border-bottom: 1px solid var(--slip-line);
}
.slip-pass-title { font-weight: 600; overflow-wrap: anywhere; }
.slip-pass-amount { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; text-align: right; }
.slip-pass-state { grid-column: 1 / -1; font-size: var(--ds-font-size-xs); color: var(--slip-warn); }
.slip-pass-state.is-paid { color: var(--slip-done); }
.slip-pass-total { display: flex; justify-content: space-between; padding-top: 8px; font-weight: 700; font-variant-numeric: tabular-nums; }
.slip-pass-note { margin: 4px 0 0; font-size: var(--ds-font-size-xs); color: var(--slip-ink-2); }
.slip-more { margin: 6px 0 0; font-size: 12px; color: var(--slip-mute); text-align: center; }
.slip-note {
  margin-top: 16px;
  padding: 10px 14px;
  border-left: 3px solid var(--slip-accent);
  background: var(--slip-soft);
  border-radius: 0 8px 8px 0;
}
.slip-note p { margin: 2px 0 0; white-space: pre-wrap; color: var(--slip-ink-2); }

.slip-items tfoot td { font-weight: 700; border-bottom: none; padding-top: 12px; }
.slip-note--plain { border-left-color: var(--slip-line); }
.slip-sign {
  display: flex;
  justify-content: space-between;
  margin-top: 20px;
  font-size: 12px;
  color: var(--slip-ink-2);
}
.slip-watermark {
  position: absolute;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%) rotate(-25deg);
  font-size: 96px;
  font-weight: 900;
  color: var(--ds-print-void);
  pointer-events: none;
  white-space: nowrap;
}
.slip-foot {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
  margin-top: 20px;
  padding-top: 14px;
  border-top: 1px solid var(--slip-line);
  font-size: 11px;
  line-height: 1.5;
  color: var(--slip-mute);
  text-align: center;
}
.slip-foot > span { max-width: 100%; }
/* in-app #444: the watermark sits behind the text, so footer glyphs are not smudged by it. */
.slip-watermark { z-index: 0; }
.slip > :not(.slip-watermark) { position: relative; z-index: 1; }
.slip--receipt .slip-session-list li { break-inside: avoid; }
.slip--receipt .slip-session-subject { white-space: normal; }
@media screen and (max-width: 700px) {
  .slip--fit { padding: 16px 12px; }
}
@container (max-width: 485px) {
  .slip--split .slip-items, .slip--split .slip-items tbody { display: block; }
  .slip--split .slip-items thead { display: none; }
  .slip--split .slip-items tr {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    gap: 4px;
    padding: 8px 0;
    border-bottom: 1px solid var(--slip-line);
  }
  .slip--split .slip-items td { padding: 0; border: 0; }
  .slip--split .slip-items td:first-child { grid-column: 1 / 3; font-weight: 600; }
  .slip--split .slip-items td:last-child { grid-area: 1 / 3; }
  .slip--split .slip-items .unit-price { grid-column: 2 / -1; text-align: left; }
  .slip--split .slip-items .muted::after { content: ' ×'; }
  .slip--fit .slip-top { flex-direction: column; align-items: stretch; gap: 10px; padding-bottom: 10px; }
  .slip--fit .slip-logo { width: 32px; height: 32px; }
  .slip--fit .slip-doc, .slip--fit .slip-meta > div { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px; }
  .slip--fit .slip-hero { flex-wrap: wrap; padding: 12px; gap: 8px; margin: 12px 0; }
  .slip--fit .slip-amount { font-size: var(--ds-font-size-2xl); }
  .slip--fit .slip-hero-due { display: flex; align-items: baseline; gap: 8px; }
  .slip--fit .slip-due { font-size: var(--ds-font-size-base); }
  .slip--fit .slip-meta { grid-template-columns: 1fr; gap: 4px; }
  .slip--fit .slip-meta dd { white-space: normal; }
  .slip--fit .slip-section-title, .slip--fit .slip-sign { flex-wrap: wrap; }
  .slip--fit .slip-session-list li { display: grid; grid-template-columns: auto 1fr auto; gap: 2px 6px; padding: 8px 6px; }
  .slip--fit .slip-session-date { grid-area: 1 / 2 / 2 / -1; width: auto; }
  .slip--fit .slip-session-time { grid-area: 2 / 2; width: auto; font-weight: 700; font-size: var(--ds-font-size-lg); }
  .slip--fit .slip-session-subject { grid-column: 2 / -1; }
  .slip--fit .slip-status { grid-area: 2 / 3; }
}
</style>
