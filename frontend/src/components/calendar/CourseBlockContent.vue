<!--
  CourseBlockContent（#740 Step 5 — Presentational，自 SmartCalendar.vue 剝離；去重日檢視＋週檢視兩處課程卡內容）
  multi-root fragment：外層 .course-block（含拖曳/點擊/inline style）仍由父層持有，本元件只渲染卡片「內容」。
  ⚠️ 解耦設計（Linear/Airbnb 實戰）：原本依賴祖先狀態的選擇器全部改為 class 旗標 prop 驅動：
    - .teacher-grid-compact .cb-*            → layout.compact  → .cbc-compact
    - .course-block:has(.rc-tag) .cb-student → 由 badges 推導 → .cbc-has-rc
    - .slot:has(.capacity-badge) .course-block:first-of-type .cb-student → layout.firstBadge → .cbc-badge-*
  rc-tag 系列在此自帶一份 scoped 樣式（父層 legend 仍保留自己那份，互不污染）。
  API 僅 3 props：course / badges / layout。
-->
<template>
  <div v-if="badges.teacherTag" class="cb-teacher-tag" :style="{ background: badges.teacherTag.color, color: badges.teacherTag.textColor }">{{ badges.teacherTag.name }}</div>
  <div class="cb-student" :class="studentClass">{{ course.student_name }}</div>
  <div v-if="horizontalMeta" class="cb-meta-row" :class="metaRowClass">
    <span class="cb-detail cb-meta-item">{{ subjectLabel }}</span>
    <span class="cb-type cb-meta-item">{{ typeLabel }}</span>
  </div>
  <template v-else>
    <div class="cb-detail" :class="{ 'cbc-compact': layout.compact }">{{ subjectLabel }}</div>
    <div class="cb-type" :class="{ 'cbc-compact': layout.compact }">{{ typeLabel }}</div>
  </template>
  <span
    v-if="badges.rollCall"
    class="rc-tag"
    :class="['rc-' + badges.rollCall.kind, { 'cbc-compact': layout.compact }]"
    :title="badges.rollCall.text || badges.rollCall.label"
    :aria-label="badges.rollCall.text || badges.rollCall.label"
  >{{ badges.rollCall.label }}</span>
  <span
    v-if="badges.evalMissing"
    class="rc-tag rc-eval-missing"
    :class="{ 'rc-tag-second': !!badges.rollCall, 'cbc-compact': layout.compact }"
  >{{ badges.evalMissing.label }}</span>
</template>

<script setup>
import { computed } from 'vue';
import { getStudentCourseSubjectDisplayLabel } from '../../lib/studentCourseSubjectDisplay.js';
import { courseCardTypeLabel } from '../../lib/calendarFormat.js';

const props = defineProps({
  course: { type: Object, required: true },
  // { rollCall: {kind,label}|null, evalMissing: {label}|null, teacherTag: {name,color}|null }
  badges: { type: Object, default: () => ({}) },
  // { compact, firstBadge, splitSlot, splitCount }
  layout: { type: Object, default: () => ({}) },
});

const MULTI_STUDENT_TYPES = new Set(['one_on_two', 'one_on_three']);

const subjectLabel = computed(() => getStudentCourseSubjectDisplayLabel(props.course));
const horizontalMeta = computed(() => (
  !!props.layout.splitSlot && MULTI_STUDENT_TYPES.has(String(props.course.class_type || ''))
));
const typeLabel = computed(() => courseCardTypeLabel(props.course.class_type, props.layout.compact || props.layout.splitSlot));
const hasRc = computed(() => !!(props.badges.rollCall || props.badges.evalMissing));

const splitCount = computed(() => Math.max(0, Number(props.layout.splitCount || 0)));
const studentClass = computed(() => ({
  'cbc-compact': !!props.layout.compact,
  'cbc-split-slot': !!props.layout.splitSlot,
  'cbc-split-triple': !!props.layout.splitSlot && splitCount.value >= 3,
  'cbc-has-rc': hasRc.value,
  'cbc-badge-full': props.layout.firstBadge === 'full',
  'cbc-badge-compact-pad': props.layout.firstBadge === 'compact',
}));
const metaRowClass = computed(() => ({
  'cbc-compact': !!props.layout.compact,
  'cbc-split-slot': !!props.layout.splitSlot,
  'cbc-split-triple': !!props.layout.splitSlot && splitCount.value >= 3,
}));
</script>

<style scoped>
.cb-teacher-tag {
  font-size: var(--ds-font-size-xs);
  font-weight: 700;
  color: inherit;
  border-radius: 3px;
  padding: 1px 4px;
  margin-bottom: 1px;
  line-height: 1.3;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.cb-student {
  font-weight: 800;
  font-size: var(--ds-font-size-base);
  line-height: 1.2;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  display: block;
  letter-spacing: -0.2px;
}
.cb-detail {
  font-size: var(--ds-font-size-xs);
  line-height: 1.2;
  margin-top: 1px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  display: block;
}
.cb-type {
  font-size: var(--ds-font-size-xs);
  line-height: 1.2;
  margin-top: 1px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  display: block;
}
.cb-meta-row {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 4px;
  margin-top: 1px;
  min-width: 0;
}
.cb-meta-row .cb-meta-item {
  margin-top: 0;
  min-width: 0;
  flex: 1 1 auto;
}
.cb-meta-row .cb-type.cb-meta-item {
  flex: 0 0 auto;
  font-weight: 700;
}

/* in-app #317：並排窄欄改橫排 meta + 短標；靠 wrap/間距，不靠極小字 */
.cb-student.cbc-split-slot {
  font-size: var(--ds-font-size-xs);
  line-height: 1.15;
  letter-spacing: -0.2px;
  white-space: normal;
  overflow: visible;
  text-overflow: unset;
  word-break: keep-all;
}
.cb-student.cbc-split-triple {
  font-size: var(--ds-font-size-xs);
  letter-spacing: -0.25px;
  white-space: normal;
  overflow: visible;
  text-overflow: unset;
  word-break: keep-all;
}
.cb-meta-row.cbc-split-slot {
  gap: 2px 3px;
  flex-wrap: wrap;
  align-items: baseline;
  line-height: 1.15;
}
.cb-meta-row.cbc-split-slot .cb-meta-item {
  font-size: var(--ds-font-size-xs);
  line-height: 1.15;
  overflow: visible;
  text-overflow: unset;
  white-space: normal;
  word-break: keep-all;
}
.cb-meta-row.cbc-split-slot .cb-detail.cb-meta-item {
  flex: 1 1 auto;
  min-width: 0;
}
.cb-meta-row.cbc-split-slot .cb-type.cb-meta-item {
  flex: 0 0 auto;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-weight: 700;
}

/* rc-tag 系列（自帶一份，父層 legend 仍保留自己那份） */
.rc-tag {
  position: absolute;
  top: 2px;
  right: 3px;
  font-size: var(--ds-font-size-xs);
  font-weight: 700;
  line-height: 1;
  padding: 1px 4px;
  border-radius: 4px;
  pointer-events: none;
}
.rc-done  { background: var(--ds-success-wash); color: var(--ds-success-text); }
.rc-missed { background: var(--ds-warning-wash); color: var(--ds-warning-text); }
.rc-leave { background: var(--ds-surface-2); color: var(--ds-ink); }
.rc-cancelled { background: var(--ds-surface-2); color: var(--ds-ink); font-size: var(--ds-font-size-xs); }
.rc-upcoming { background: var(--ds-canvas); color: var(--ds-ink-mute); box-shadow: inset 0 0 0 1px var(--ds-ink-mute); }
.rc-eval-missing { background: var(--ds-danger-wash); color: var(--ds-danger-text); }
.rc-tag-second { top: auto; bottom: 2px; }

/* ── 解耦：原 .teacher-grid-compact .cb-* → .cbc-compact ── */
.cb-student.cbc-compact {
  font-size: var(--ds-font-size-sm);
  line-height: 1.15;
}
.cb-detail.cbc-compact,
.cb-type.cbc-compact {
  font-size: var(--ds-font-size-xs);
  margin-top: 1px;
}
/* 解耦：原 .teacher-grid-compact .rc-tag */
.rc-tag.cbc-compact {
  font-size: var(--ds-font-size-xs);
  padding: 0 2px;
  right: 2px;
}
/* 解耦：原 .teacher-grid-compact .rc-tag.rc-tag-second（維持底部，避免縱向撐開） */
.rc-tag.rc-tag-second.cbc-compact {
  top: auto;
  bottom: 2px;
}

/* ── 解耦：原 .course-block:has(.rc-tag) .cb-student → .cbc-has-rc ── */
.cb-student.cbc-has-rc { padding-right: 18px; }
.cb-student.cbc-has-rc.cbc-compact { padding-right: 10px; }

/* ── 解耦：原 .slot:has(.capacity-badge) .course-block:first-of-type .cb-student → .cbc-badge-* ── */
.cb-student.cbc-badge-full { padding-left: 20px; }
.cb-student.cbc-badge-compact-pad { padding-left: 12px; }

/* ── RWD cb-*（非祖先耦合，原樣搬移） ── */
@media (max-width: 900px) {
  .cb-student { font-size: var(--ds-font-size-sm); }
  .cb-detail, .cb-type { font-size: var(--ds-font-size-xs); margin-top: 1px; }
}
@media (max-width: 768px) {
  .cb-student { font-size: var(--ds-font-size-sm); }
  .cb-detail, .cb-type { font-size: var(--ds-font-size-xs); }
}
@media (max-width: 640px) {
  .cb-student { font-size: var(--ds-font-size-xs); line-height: 1.15; }
  .cb-detail, .cb-type { font-size: var(--ds-font-size-xs); }
  /* in-app #600: a full-width card on a phone is ~50px wide; beside the status badge only one character of the
     name fit. Put the name under the badge and let it wrap, as the side-by-side cards already do. */
  .cb-student.cbc-has-rc:not(.cbc-split-slot):not(.cbc-compact) { padding-right: 0; padding-top: 13px; white-space: normal; word-break: break-all; }
}
/* Tall, wide cards can follow the user's text size without clipping a short or shared slot. */
@container course-card (min-width: 125px) and (min-height: 80px) {
  .cb-student { font-size: var(--tpl-text-body); }
  .cb-detail, .cb-type { font-size: var(--tpl-text-caption); }
}
</style>
