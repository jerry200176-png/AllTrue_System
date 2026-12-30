<template>
  <div v-if="modelValue" class="tlb-overlay" @click.self="close">
    <div ref="panel" class="tlb-modal" role="dialog" aria-modal="true" aria-label="老師請假批次代課"
      @keydown.esc.stop.prevent="confirmingOpen ? confirmingOpen = false : close()"
      @keydown.tab="trapTab($event, confirmPanel || panel)">
      <header class="tlb-head" :inert="confirmingOpen">
        <h3>老師請假批次代課</h3>
        <div class="tlb-stepper" aria-hidden="true">
          <span class="tlb-step" :class="step === 1 && 'tlb-step--active'">1 填資訊</span>
          <span class="tlb-step__divider">—</span>
          <span class="tlb-step" :class="step === 2 && 'tlb-step--active'">2 確認指派</span>
        </div>
        <button class="tlb-close" type="button" aria-label="關閉" :disabled="submitting" @click="close">✕</button>
      </header>

      <!-- Step 1 -->
      <section v-if="step === 1" class="tlb-step1">
        <div class="tlb-field">
          <label>請假老師 <span class="tlb-req">*</span></label>
          <select v-model.number="leaveTeacherId" aria-label="請假老師" class="tlb-input">
            <option :value="null">請選擇</option>
            <option v-for="t in teachers" :key="t.id" :value="t.id">{{ t.name }}</option>
          </select>
        </div>
        <div class="tlb-field-row">
          <div class="tlb-field">
            <label>開始日期 <span class="tlb-req">*</span></label>
            <input v-model="dateStart" aria-label="開始日期" type="date" class="tlb-input" />
          </div>
          <div class="tlb-field">
            <label>結束日期 <span class="tlb-req">*</span></label>
            <input v-model="dateEnd" aria-label="結束日期" type="date" class="tlb-input" />
          </div>
        </div>
        <div v-if="rangeError || step1Error" class="tlb-error" role="alert">{{ rangeError || step1Error }}</div>
        <footer class="tlb-actions">
          <button class="tlb-btn tlb-btn--ghost" type="button" @click="close">取消</button>
          <button
            class="tlb-btn tlb-btn--primary"
            type="button"
            :disabled="!canPreview || previewing"
            @click="doPreview"
          >
            <span v-if="previewing" class="tlb-spinner" aria-hidden="true"></span>
            {{ previewing ? '載入受影響堂次…' : '查看受影響堂次' }}
          </button>
        </footer>
      </section>

      <!-- Step 2 -->
      <section v-else-if="reviewed" class="tlb-step2" :inert="confirmingOpen">
        <aside class="tlb-left">
          <h4>請假資訊</h4>
          <div class="tlb-info">
            <div><span>老師</span><strong>{{ teacherName(reviewed.teacher_id) }}</strong></div>
            <div><span>區間</span><strong>{{ reviewed.date_start }} ~ {{ reviewed.date_end }}</strong></div>
            <div><span>堂次數</span><strong>{{ sessions.length }}</strong></div>
          </div>
          <p class="tlb-scope">列的是老師自己合約的課，含你管理的其他分校；替別人代的課要在課表上換。</p>

          <p v-if="reviewed.truncated" role="status" class="tlb-warn">本次僅列出部分堂次，請縮短日期範圍來確認其他堂次。</p>
          <h4 class="tlb-title">全部指派同一代課老師</h4>
          <select v-model.number="bulkTeacherId" class="tlb-input" aria-label="全部指派同一代課老師"
            :disabled="submitting || uncertain || confirmingOpen || !sessions.length" @change="onBulkAssign">
            <option :value="null">{{ bulkTeacherId ? '清除全部指派' : '逐堂指派' }}</option>
            <option v-for="t in substituteCandidates" :key="t.id" :value="t.id">{{ t.name }}</option>
          </select>
          <p v-if="checking" role="status" class="tlb-scope">正在查詢代課老師的時段…</p>
          <p v-else-if="lookupError" class="tlb-error" role="alert">{{ lookupError }}</p>
          <p v-else-if="conflictAssignedCount" class="tlb-warn">有 {{ conflictAssignedCount }} 堂衝堂，請逐堂調整。</p>

          <div class="tlb-summary">
            <div class="tlb-summary__row">
              <span>已指派</span><strong>{{ assignedCount }} / {{ sessions.length }}</strong>
            </div>
            <div class="tlb-summary__row" v-if="conflictAssignedCount > 0">
              <span>衝堂需調整</span><strong class="tlb-summary__bad">{{ conflictAssignedCount }}</strong>
            </div>
          </div>
        </aside>

        <main class="tlb-right">
          <div v-if="sessions.length === 0" class="tlb-empty">
            <div class="tlb-empty__emoji">🌿</div>
            <div class="tlb-empty__title">{{ reviewed.truncated ? '請縮短日期範圍後重查' : '沒有這位老師自己合約的課' }}</div>
            <div class="tlb-empty__desc">老師當天若有替別人代課，請在課表上換。</div>
          </div>
          <div v-else class="tlb-session-list">
            <div
              v-for="(s, idx) in sessions"
              :key="s.class_session_id"
              class="tlb-row"
              :class="[
                rowStatusClass(s, idx),
              ]"
            >
              <div class="tlb-row__meta">
                <div class="tlb-row__date">{{ s.session_date }} · {{ s.start_time }}~{{ s.end_time }}</div>
                <div class="tlb-row__student">{{ s.student_name }} · {{ s.subject_name || '課程' }}</div>
              </div>
              <select
                v-model.number="assignments[idx]"
                class="tlb-row__select"
                :aria-label="s.session_date + ' ' + s.start_time + ' 代課老師'"
                :disabled="checking || submitting || uncertain || confirmingOpen"
                @change="clearConflict(idx)"
              >
                <option :value="null">未指派</option>
                <option
                  v-for="t in substituteCandidates"
                  :key="t.id"
                  :value="t.id"
                >
                  {{ t.name }}
                </option>
              </select>
              <span v-if="rowConflict[idx]" class="tlb-row__tag tlb-row__tag--bad">衝堂</span>
              <span v-else-if="assignments[idx]" class="tlb-row__tag tlb-row__tag--ok">已指派</span>
            </div>
          </div>
        </main>

        <footer class="tlb-actions tlb-actions--wide">
          <div v-if="submitError" class="tlb-error" role="alert" tabindex="-1">{{ submitError }}</div>
          <div v-else-if="unassignedCount > 0" class="tlb-note">
            還有 <strong>{{ unassignedCount }}</strong> 堂未指派代課老師
          </div>
          <button class="tlb-btn tlb-btn--ghost" type="button" :disabled="submitting" @click="uncertain ? close() : dropPreview()">
            {{ uncertain ? '關閉' : '返回' }}
          </button>
          <button
            class="tlb-btn tlb-btn--primary"
            type="button"
            :disabled="!canSubmit || submitting"
            @click="confirmAndSubmit"
          >
            <span v-if="submitting" class="tlb-spinner" aria-hidden="true"></span>
            {{ submitting ? '送出中…' : '送出批次代課' }}
          </button>
        </footer>
      </section>

      <!-- Confirm dialog -->
      <div v-if="confirmingOpen" class="tlb-confirm-overlay" @click.self="confirmingOpen = false">
        <div ref="confirmPanel" class="tlb-confirm" role="alertdialog" aria-modal="true" aria-label="確認送出代課">
          <h4>確認送出？</h4>
          <p v-if="reviewed.truncated" class="tlb-warn">只送出畫面上的 {{ sessions.length }} 堂，其他堂次尚未處理。</p>
          <ul>
            <li>請假老師：{{ teacherName(reviewed.teacher_id) }}</li>
            <li>{{ reviewed.date_start }}<template v-if="reviewed.date_end !== reviewed.date_start"> 至 {{ reviewed.date_end }}</template></li>
            <li>已指派 {{ assignedCount }} 堂，{{ new Set(assignments).size }} 位代課老師</li>
          </ul>
          <p class="tlb-confirm__note">
            若有一堂無法儲存，整批會保留原本的指派。
          </p>
          <div class="tlb-actions">
            <button class="tlb-btn tlb-btn--ghost" type="button" @click="confirmingOpen = false">再看看</button>
            <button class="tlb-btn tlb-btn--primary" type="button" @click="submit">確認送出</button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
// TeacherLeaveBatchModal — 老師請假批次代課（PRD 9c058f19 FR-006~009）
// 左右分欄（桌機）、手機 stepper；兩步驟：填資訊 → 確認指派；
// 提供「全部指派同一老師」快速操作，也可逐堂微調；送出前二次確認。
import { ymdInTaipei } from '@/lib/sessionDates.js';
import { trapTab } from '@/lib/focusTrap.js';
import { captureRequestScope } from '@/lib/requestScope.js';
import { timesOverlap } from '@/lib/slotOccupancy.js';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  // the campus open in the page; a switch drops whatever was looked up and closes the window
  branchId: { type: [String, Number], default: null },
  teachers: { type: Array, default: () => [] },
  // { teacherId, dateStart, dateEnd } to start with, or null
  prefill: { type: Object, default: null },
  // async ({ teacher_id, date_start, date_end }) => { sessions: [{ class_session_id, student_name, session_date, start_time, end_time, subject_name, class_type, student_class_id, campus_id }], truncated }
  fetchPreview: { type: Function, required: true },
  // async ({ assignments: [{ class_session_id, substitute_teacher_id, reason }] }) => { summary, results }
  submitBatch: { type: Function, required: true },
  // async (teacherId, date) => { busy_slots: [...] }
  fetchAvailability: { type: Function, required: true },
});
const emit = defineEmits(['update:modelValue', 'submitted']);

const panel = ref(null);
const confirmPanel = ref(null);
const step = ref(1);
const previewing = ref(false);
const submitting = ref(false);
const step1Error = ref('');
const confirmingOpen = ref(false);

const leaveTeacherId = ref(null);
const dateStart = ref(ymdInTaipei());
const dateEnd = ref(ymdInTaipei());

// What step 2 shows, saves and reports: the teacher and days the lessons were looked up for. Never the form as it is now.
const reviewed = ref(null);
// Bumped whenever a shown or pending preview stops being valid, so a late reply cannot write over the form.
let previewSeq = 0;
const sessions = ref([]);
const assignments = ref([]); // parallel array, values = teacherId or null
const rowConflict = ref([]); // parallel array of boolean
const bulkTeacherId = ref(null);
let availabilitySeq = 0;
const checking = ref(false);
const lookupError = ref('');
const submitError = ref('');
const uncertain = ref(false);
const rangeError = computed(() => dateStart.value && dateEnd.value && dateStart.value > dateEnd.value
  ? '結束日期不能早於開始日期。' : '');

const canPreview = computed(
  () =>
    !!leaveTeacherId.value && !!dateStart.value && !!dateEnd.value && dateStart.value <= dateEnd.value
);
const assignedCount = computed(() => assignments.value.filter((v) => !!v).length);
const conflictAssignedCount = computed(() =>
  rowConflict.value.reduce((acc, v) => acc + (v ? 1 : 0), 0)
);
const unassignedCount = computed(() => sessions.value.length - assignedCount.value);
const canSubmit = computed(
  () => !checking.value && !lookupError.value && !submitting.value && !uncertain.value
    && sessions.value.length > 0 && assignedCount.value > 0 && conflictAssignedCount.value === 0 && unassignedCount.value === 0
);

const substituteCandidates = computed(() =>
  (props.teachers || []).filter((t) => Number(t.id) !== Number(reviewed.value?.teacher_id))
);

function teacherName(id) {
  const t = (props.teachers || []).find((x) => Number(x.id) === Number(id));
  return t?.name || '—';
}

function close() {
  if (submitting.value) return;
  emit('update:modelValue', false);
}

function dropPreview() {
  previewSeq += 1;
  previewing.value = false;
  confirmingOpen.value = false;
  step.value = 1;
  reviewed.value = null;
  sessions.value = [];
  assignments.value = [];
  rowConflict.value = [];
  availabilitySeq += 1;
  uncertain.value = false;
  bulkTeacherId.value = null;
  checking.value = false;
  lookupError.value = '';
  submitError.value = '';
}

watch(
  [() => props.modelValue, () => props.prefill],
  ([v]) => {
    if (v && submitting.value) return; // a save on its way keeps its own form
    dropPreview();
    step1Error.value = '';
    if (!v) return;
    const { teacherId, dateStart: from, dateEnd: to } = props.prefill || {};
    leaveTeacherId.value = props.teachers.some((t) => Number(t.id) === teacherId) ? teacherId : null;
    // A manual reopening must not inherit the dates of the last assistant request.
    dateStart.value = from || ymdInTaipei();
    dateEnd.value = to || dateStart.value;
  },
  { immediate: true }
);
let opener;
watch(panel, dialog => {
  if (dialog) {
    opener = document.activeElement;
    dialog.querySelector('select')?.focus();
  } else {
    opener?.focus();
    opener = null;
  }
}, { flush: 'post' });
watch(step, value => {
  const select = panel.value?.querySelector(value === 1 ? '.tlb-step1 select' : '.tlb-left select');
  if (select && !select.disabled) select.focus({ preventScroll: true });
}, { flush: 'post' });
watch(confirmingOpen, visible => {
  if (visible) confirmPanel.value?.querySelector('button')?.focus();
  else if (!submitting.value) panel.value?.querySelector('.tlb-actions--wide .tlb-btn--primary')?.focus();
}, { flush: 'post' });
watch(submitError, message => {
  if (!message) return;
  const footer = panel.value?.querySelector('.tlb-actions--wide');
  footer?.querySelector('.tlb-error')?.focus();
  footer?.scrollIntoView?.({ block: 'end' });
}, { flush: 'post' });
watch(() => props.branchId, () => {
  dropPreview();
  if (props.modelValue) emit('update:modelValue', false);
});
// Another teacher or day: the lookup on its way is for the old one.
watch([leaveTeacherId, dateStart, dateEnd], () => {
  step1Error.value = '';
  previewSeq += 1;
  previewing.value = false;
}, { flush: 'sync' });
onBeforeUnmount(dropPreview);

function current(seq, owns) {
  if (seq !== previewSeq) return false;
  if (owns()) return true;
  dropPreview();
  emit('update:modelValue', false);
  return false;
}

async function doPreview() {
  step1Error.value = '';
  if (!canPreview.value) return;
  dropPreview();
  const seq = previewSeq;
  const owns = captureRequestScope();
  const asked = { teacher_id: leaveTeacherId.value, date_start: dateStart.value, date_end: dateEnd.value };
  const { prefill } = props;
  previewing.value = true;
  try {
    const r = await props.fetchPreview({ ...asked });
    if (!current(seq, owns)) return;
    if (!Array.isArray(r?.sessions)
      || (r.teacher_id != null && Number(r.teacher_id) !== Number(asked.teacher_id))
      || (r.date_start != null && r.date_start !== asked.date_start)
      || (r.date_end != null && r.date_end !== asked.date_end)) {
      throw new Error('無法取得課程清單，請再查詢一次。');
    }
    reviewed.value = Object.freeze({ ...asked, prefill, owns, truncated: !!r.truncated });
    sessions.value = r.sessions;
    assignments.value = new Array(sessions.value.length).fill(null);
    rowConflict.value = new Array(sessions.value.length).fill(false);
    step.value = 2;
  } catch (e) {
    if (current(seq, owns)) step1Error.value = e?.message || '查詢失敗，請稍後再試';
  } finally {
    if (seq === previewSeq) previewing.value = false;
  }
}

function validBusySlot(slot) {
  const time = /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/;
  return time.test(slot?.start_time) && time.test(slot?.end_time)
    && slot.start_time.slice(0, 5) < slot.end_time.slice(0, 5);
}

async function onBulkAssign() {
  // A new substitute can be chosen while the previous lookup for this same preview is in flight.
  const { owns } = reviewed.value;
  const visit = previewSeq;
  if (!current(visit, owns) || uncertain.value || submitting.value) return;
  const seq = ++availabilitySeq;
  const teacher = bulkTeacherId.value;
  lookupError.value = '';
  submitError.value = '';
  checking.value = !!teacher;
  if (!teacher) {
    assignments.value.fill(null);
    rowConflict.value.fill(false);
    return;
  }
  try {
    const dates = [...new Set(sessions.value.map(s => s.session_date))];
    const byDate = new Map(await Promise.all(dates.map(async date => {
      const response = await props.fetchAvailability(teacher, date);
      if (!Array.isArray(response?.busy_slots) || !response.busy_slots.every(validBusySlot)
        || (response.date != null && response.date !== date)
        || (response.teacher_id != null && Number(response.teacher_id) !== Number(teacher))) {
        throw new Error('找不到時段資料');
      }
      return [date, response.busy_slots];
    })));
    if (seq !== availabilitySeq || !current(visit, owns)) return;
    const conflicts = sessions.value.map(s => byDate.get(s.session_date).some(slot =>
      timesOverlap(s.start_time, s.end_time, slot.start_time, slot.end_time)));
    // Commit the rows and their conflict marks together, after every date has arrived.
    assignments.value = sessions.value.map(() => teacher);
    rowConflict.value = conflicts;
  } catch {
    if (seq !== availabilitySeq || !current(visit, owns)) return;
    bulkTeacherId.value = null;
    lookupError.value = '無法確認代課老師的時段，原指派未變更。請重選老師或逐堂指派。';
  } finally {
    if (seq === availabilitySeq) checking.value = false;
  }
}

function clearConflict(idx) {
  bulkTeacherId.value = null;
  lookupError.value = '';
  submitError.value = '';
  rowConflict.value[idx] = false;
}

function rowStatusClass(s, idx) {
  if (rowConflict.value[idx]) return 'tlb-row--bad';
  if (assignments.value[idx]) return 'tlb-row--ok';
  return 'tlb-row--idle';
}

function confirmAndSubmit() {
  if (!canSubmit.value || !current(previewSeq, reviewed.value.owns)) return;
  confirmingOpen.value = true;
}

async function submit() {
  if (!confirmingOpen.value || !canSubmit.value || !reviewed.value) return;
  const { owns } = reviewed.value;
  if (!current(previewSeq, owns)) return;
  confirmingOpen.value = false;
  submitError.value = '';
  submitting.value = true;
  const { prefill, teacher_id, date_start, date_end } = reviewed.value;
  const saved = { teacher_id, date_start, date_end };
  const seq = previewSeq;
  try {
    const payloads = sessions.value.map((s, idx) => ({
      class_session_id: s.class_session_id,
      substitute_teacher_id: assignments.value[idx],
      reason: '老師請假批次代課',
    }));
    const r = await props.submitBatch({ assignments: payloads });
    if (!current(seq, owns)) return;
    if (r?.summary?.success !== payloads.length || r.summary.fail > 0) throw new Error();
    emit('submitted', r, saved, prefill);
    emit('update:modelValue', false);
  } catch (e) {
    if (!current(seq, owns)) return;
    // No acknowledgement does not tell us whether the server committed the transaction.
    uncertain.value = !e?.payload?.rolled_back && !(e?.status >= 400 && e.status < 500 && e.status !== 408);
    submitError.value = uncertain.value
      ? '無法確認是否已儲存。請先核對課表，避免重複指派。'
      : e?.message || '批次送出失敗，請檢查指派後再試。';
  } finally {
    submitting.value = false;
  }
}
</script>

<style scoped>
.tlb-overlay {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.55);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: var(--ds-z-modal);
  padding: 16px;
}
.tlb-modal {
  width: min(900px, 100%);
  max-height: calc(100vh - 32px);
  max-height: calc(100dvh - 32px);
  font-variant-numeric: tabular-nums;
  background: var(--ds-canvas);
  border-radius: 16px;
  box-shadow: 0 24px 48px rgba(15, 23, 42, 0.28);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.tlb-head {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto 44px;
  gap: 12px;
  align-items: center;
  padding: 8px 20px;
  border-bottom: 1px solid var(--ds-canvas-soft);
}
.tlb-head h3 { margin: 0; font-size: 16px; font-weight: 700; color: var(--ds-ink); }
.tlb-stepper { font-size: 12px; color: var(--ds-ink-mute); display: flex; align-items: center; gap: 6px; }
.tlb-step--active { color: var(--ds-primary-text); font-weight: 700; }
.tlb-close { width: 44px; height: 44px; background: transparent; border: 0; color: var(--ds-ink-mute); cursor: pointer; font-size: 14px; }

/* Step 1 */
.tlb-step1 { padding: 16px 20px; display: flex; flex-direction: column; gap: 12px; }
.tlb-field { display: flex; flex-direction: column; gap: 6px; }
.tlb-field label { font-size: 12px; color: var(--ds-ink-mute); }
.tlb-req { color: var(--ds-danger-text); }
.tlb-field-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.tlb-input {
  height: 40px;
  padding: 0 10px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 10px;
  font-size: 14px;
  background: var(--ds-canvas);
}
.tlb-input, .tlb-row__select { width: 100%; min-width: 0; color: var(--ds-ink); border-color: var(--ds-hairline-input); }
.tlb-modal :focus-visible { outline: 2px solid var(--ds-cta); outline-offset: 2px; }

/* Step 2 */
.tlb-step2 {
  display: grid;
  grid-template-columns: 280px minmax(0, 1fr);
  grid-template-rows: 1fr auto;
  gap: 0;
  min-height: 0;
}
.tlb-left {
  border-right: 1px solid var(--ds-canvas-soft);
  padding: 16px 20px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  background: var(--ds-canvas);
}
.tlb-left h4 { margin: 0; font-size: 13px; color: var(--ds-ink); font-weight: 700; }
.tlb-info { display: flex; flex-direction: column; gap: 6px; font-size: 13px; color: var(--ds-ink); }
.tlb-info div { display: flex; justify-content: space-between; align-items: baseline; }
.tlb-info div span { color: var(--ds-ink-mute); }
.tlb-title { margin-top: 12px; }
.tlb-scope { margin: 0; font-size: var(--ds-font-size-sm); color: var(--ds-ink-mute); }
.tlb-warn { color: var(--ds-warning); font-size: 12px; margin: 0; }
.tlb-summary { margin-top: auto; border-top: 1px dashed var(--ds-canvas-soft); padding-top: 10px; font-size: 13px; }
.tlb-summary__row { display: flex; justify-content: space-between; padding: 2px 0; }
.tlb-summary__bad { color: var(--ds-danger-text); }

.tlb-right {
  padding: 8px 16px;
  overflow-y: auto;
  max-height: 50vh;
}
.tlb-empty { text-align: center; color: var(--ds-ink-mute); padding: 40px 16px; }
.tlb-empty__emoji { font-size: 32px; }
.tlb-empty__title { margin-top: 8px; font-weight: 600; color: var(--ds-ink); }
.tlb-empty__desc { font-size: 13px; margin-top: 2px; }

.tlb-session-list { display: flex; flex-direction: column; gap: 8px; padding: 8px 0; }
.tlb-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 180px auto;
  gap: 10px;
  align-items: center;
  padding: 10px 12px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 10px;
  background: var(--ds-canvas);
  transition: border-color 120ms ease, background 120ms ease;
}
.tlb-row--ok { border-color: var(--ds-success-text); background: var(--ds-success-wash); }
.tlb-row--bad { border-color: var(--ds-danger-text); background: var(--ds-danger-wash); }
.tlb-row__date { font-size: 13px; color: var(--ds-ink); font-weight: 600; }
.tlb-row__student { font-size: 12px; color: var(--ds-ink-mute); margin-top: 2px; }
.tlb-row__select {
  height: 36px;
  padding: 0 8px;
  border: 1px solid var(--ds-canvas-soft);
  border-radius: 8px;
  font-size: 13px;
}
.tlb-row__tag {
  font-size: 11px;
  padding: 3px 10px;
  border-radius: 999px;
  font-weight: 600;
}
.tlb-row__tag--ok { background: var(--ds-success-wash); color: var(--ds-success-text); }
.tlb-row__tag--bad { background: var(--ds-danger-wash); color: var(--ds-danger-text); }

.tlb-actions {
  grid-column: 1 / -1;
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: flex-end;
  padding: 12px 20px;
  border-top: 1px solid var(--ds-canvas-soft);
  background: var(--ds-canvas);
}
.tlb-step1, .tlb-step2 { overflow-y: auto; overscroll-behavior: contain; }
.tlb-field, .tlb-row, .tlb-left, .tlb-right, .tlb-actions { min-width: 0; overflow-wrap: anywhere; }
.tlb-actions .tlb-error { flex: 1; }
.tlb-actions button { flex-shrink: 0; }
.tlb-note { flex: 1; color: var(--ds-danger-text); font-size: 13px; }
.tlb-btn {
  min-height: 40px;
  padding: 0 16px;
  border-radius: var(--ds-radius-pill);
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  border: 1px solid transparent;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
.tlb-btn--ghost { background: var(--ds-canvas); color: var(--ds-ink); border-color: var(--ds-canvas-soft); }
.tlb-btn--ghost:hover { background: var(--ds-canvas-soft); }
.tlb-btn--primary { background: var(--ds-cta); color: var(--ds-canvas); }
.tlb-btn--primary:hover { background: var(--ds-cta-hover); }
.tlb-btn--primary:disabled { background: var(--ds-canvas-soft); color: var(--ds-ink-mute); cursor: not-allowed; }
.tlb-spinner {
  width: 14px;
  height: 14px;
  border: 2px solid rgba(255,255,255,0.4);
  border-top-color: var(--ds-canvas);
  border-radius: 50%;
  display: inline-block;
  animation: tlb-spin 800ms linear infinite;
}
@keyframes tlb-spin { to { transform: rotate(360deg); } }

.tlb-error {
  padding: 8px 12px;
  background: var(--ds-danger-wash);
  border: 1px solid var(--ds-danger-wash);
  border-radius: 8px;
  color: var(--ds-danger-text);
  font-size: 13px;
}

.tlb-confirm-overlay {
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.35);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 2;
}
.tlb-confirm {
  background: var(--ds-canvas);
  border-radius: 12px;
  padding: 16px 20px;
  width: min(360px, calc(100% - 32px));
  max-height: 90dvh;
  overflow-y: auto;
  box-shadow: 0 12px 32px rgba(15, 23, 42, 0.22);
}
.tlb-confirm h4 { margin: 0 0 10px 0; }
.tlb-confirm ul { margin: 0 0 8px 18px; padding: 0; font-size: 13px; color: var(--ds-ink); }
.tlb-confirm__note { font-size: 12px; color: var(--ds-ink-mute); margin: 8px 0 12px 0; }

@media (max-height: 640px) {
  .tlb-right { max-height: none; overflow: visible; }
}
@media (max-width: 768px) {
  .tlb-step2 {
    grid-template-columns: 1fr;
  }
  .tlb-left {
    border-right: 0;
    border-bottom: 1px solid var(--ds-canvas-soft);
  }
  .tlb-row {
    grid-template-columns: 1fr;
    gap: 8px;
  }
  .tlb-step2 { grid-template-rows: auto auto auto; }
  .tlb-right { overflow: visible; max-height: none; }
  .tlb-head { grid-template-columns: minmax(0, 1fr) 44px; padding: 8px 12px; }
  .tlb-stepper { display: none; }
  .tlb-field-row { grid-template-columns: minmax(0, 1fr); }
  .tlb-btn, .tlb-input, .tlb-row__select { min-height: 44px; }
  .tlb-input, .tlb-row__select { font-size: var(--ds-font-size-lg); }
  .tlb-actions { flex-wrap: wrap; padding: 10px 12px; }
  .tlb-note, .tlb-actions .tlb-error { flex-basis: 100%; }
  .tlb-confirm .tlb-actions { padding-inline: 0; }
}
</style>
