<template>
  <div v-if="show" class="modal-overlay" @click.self="!busy && $emit('close')">
    <div ref="panelRef" class="modal course-modal" role="dialog" aria-modal="true" aria-labelledby="sibling-transfer-title" tabindex="-1" @keydown="onKeydown">
      <h3 id="sibling-transfer-title" class="modal-title">把剩餘堂數轉給手足</h3>
      <p class="modal-desc">轉出的堂數會在手足名下開一份新合約，金額照這份合約實際繳的錢等比例搬過去。原收款與收據不變，帳上以轉出／轉入紀錄連動，沒有退費。</p>

      <label class="form-label" for="sib-target">轉給誰（同分校的學生）</label>
      <select id="sib-target" v-model="form.target_student_id" class="form-input" :disabled="busy || loadingStudents">
        <option value="">{{ loadingStudents ? '載入學生中…' : '請選擇' }}</option>
        <option v-for="s in candidates" :key="s.id" :value="s.id">{{ s.name }}{{ siblingIds.has(s.id) ? '（同一位家長）' : '' }}</option>
      </select>

      <label class="form-label" for="sib-sessions">轉幾堂（留空＝全部剩餘堂數）</label>
      <input id="sib-sessions" v-model.number="form.sessions" type="number" min="1" step="1" class="form-input" :disabled="busy" :aria-invalid="!sessionsValid" aria-describedby="sib-sessions-err" />
      <p v-if="!sessionsValid" id="sib-sessions-err" class="error" role="alert">堂數要是 1 以上的整數；要全部轉就留空。</p>

      <label class="form-label" for="sib-subject">手足要上的科目</label>
      <select id="sib-subject" v-model="form.target_subject_id" class="form-input" :disabled="busy">
        <option value="">和原本一樣</option>
        <option v-for="s in subjectChoices" :key="s.id" :value="s.id">{{ s.label }}</option>
      </select>

      <label class="form-label" for="sib-teacher">手足的老師</label>
      <select id="sib-teacher" v-model="form.target_teacher_id" class="form-input" :disabled="busy">
        <option value="">和原本一樣</option>
        <option v-for="t in teachers" :key="t.id" :value="t.id">{{ t.username }}</option>
      </select>

      <label class="form-label" for="sib-reason">原因（必填）</label>
      <textarea id="sib-reason" v-model.trim="form.reason" class="form-input" rows="2" maxlength="100" :disabled="busy" />

      <div v-if="plan" ref="previewRef" class="preview" role="status" tabindex="-1" data-testid="sibling-preview">
        <div>剩餘 {{ plan.remaining_sessions }} 堂，這次轉 <strong>{{ plan.moved_sessions }}</strong> 堂</div>
        <div>這份合約已繳 ${{ plan.paid_amount }}，轉給手足 <strong>${{ plan.amount }}</strong>，這份合約保留 ${{ plan.source_keeps_amount }}</div>
        <div v-if="plan.subject_name || plan.teacher_name" data-testid="sibling-preview-lesson">手足的新合約：<strong>{{ [plan.subject_name, plan.teacher_name].filter(Boolean).join('／') }}</strong></div>
        <div class="preview-note">手足的新合約沒有固定上課時段，轉完後請在課程管理幫他排課。</div>
      </div>
      <label v-if="plan && !plan.family_link" class="ack" data-testid="sibling-ack">
        <input v-model="form.acknowledge_no_family_link" type="checkbox" :disabled="busy" />
        <span>系統找不到這兩位學生共同的家長紀錄。我確認他們是手足。</span>
      </label>
      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <div class="actions">
        <button class="ghost" :disabled="busy" @click="$emit('close')">取消</button>
        <!-- One button, two steps: the first press shows the amounts, the second confirms. A disabled
             「確認」 next to a separate 「試算」 looked pressable and did nothing (director report 2026-12-27). -->
        <button v-if="!plan" class="primary" :disabled="busy || !canSubmit" @click="run(true)">下一步：看金額</button>
        <button v-else class="primary" :disabled="busy || !canSubmit || !confirmReady || (!plan.family_link && !form.acknowledge_no_family_link)" @click="run(false)">確認轉給手足</button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { authedFetch } from '../../lib/authedFetch';
import { trapTab } from '../../lib/focusTrap.js';
import { fetchSiblings } from '../../lib/studentSiblings.js';

const props = defineProps({
  show: Boolean,
  courseId: { type: [Number, String], default: null },
  ownStudentId: { type: [Number, String], default: null },
  branchId: { type: [Number, String], default: null },
  subjects: { type: Array, default: () => [] },
  teachers: { type: Array, default: () => [] },
  confirmDelayMs: { type: Number, default: 1000 },
});
const emit = defineEmits(['close', 'done']);
const emptyForm = () => ({ target_student_id: '', sessions: null, target_subject_id: '', target_teacher_id: '', reason: '', acknowledge_no_family_link: false });
const form = reactive(emptyForm());
const plan = ref(null);
const confirmReady = ref(false);
let readyTimer = null;
// Bumped whenever a shown or pending preview stops being valid, so a late reply or an old timer cannot unlock confirm.
let previewSeq = 0;
const dropPreview = () => { previewSeq += 1; clearTimeout(readyTimer); confirmReady.value = false; plan.value = null; form.acknowledge_no_family_link = false; };
const error = ref('');
const busy = ref(false);
const students = ref([]);
const loadingStudents = ref(false);
const panelRef = ref(null);
const previewRef = ref(null);
let opener = null;
// One key per opening of the dialog: a double click or a retry after a lost response replays the same transfer.
let idempotencyKey = '';
const newKey = () => (globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`);

// The offline fallback subject list has no ids; the server only takes an id.
const subjectChoices = computed(() => props.subjects.filter((s) => Number(s?.id) > 0));
// #6951: students who share this student's parent come first; the server's family check still decides at preview.
const siblingIds = ref(new Set());
const candidates = computed(() => students.value.filter((s) => Number(s.id) !== Number(props.ownStudentId))
  .sort((a, b) => siblingIds.value.has(b.id) - siblingIds.value.has(a.id)));
// Blank means "all remaining"; anything typed must be a whole number of at least 1 (0 must never fall back to "all").
const hasSessions = computed(() => form.sessions !== null && form.sessions !== '' && form.sessions !== undefined);
const sessionsValid = computed(() => !hasSessions.value || (Number.isInteger(form.sessions) && form.sessions >= 1));
const canSubmit = computed(() => !!form.target_student_id && !!form.reason && sessionsValid.value);

// Every student of the campus (per_page=all), not just the first page the course list loaded.
async function loadStudents() {
  students.value = [];
  siblingIds.value = new Set();
  if (!props.branchId) return;
  if (props.ownStudentId) {
    // Only an ordering hint: without it the full list below still works.
    const own = props.ownStudentId;
    fetchSiblings(props.branchId, own, authedFetch).then((rows) => {
      if (!props.show || own !== props.ownStudentId) return;
      siblingIds.value = new Set(rows.map((s) => Number(s.id)));
      if (rows.length === 1 && !form.target_student_id) form.target_student_id = Number(rows[0].id);
    }).catch(() => {});
  }
  loadingStudents.value = true;
  try {
    const res = await authedFetch(`/api/v1/students?${new URLSearchParams({ branch_id: String(props.branchId), per_page: 'all' })}`, {
      credentials: 'include',
      headers: { Accept: 'application/json' },
    });
    const json = await res.json().catch(() => null);
    const list = Array.isArray(json) ? json : (json?.data ?? []);
    if (!res.ok || !Array.isArray(list)) throw new Error('students');
    students.value = list.map((s) => ({ id: Number(s?.id ?? 0), name: String(s?.name ?? '').trim() })).filter((s) => s.id > 0 && s.name);
  } catch {
    error.value = '載入學生名單失敗，請關掉重開再試。';
  } finally {
    loadingStudents.value = false;
  }
}

watch(() => props.show, async (v) => {
  dropPreview();
  if (!v) {
    const active = document.activeElement;
    if (opener?.isConnected && (active === document.body || panelRef.value?.contains(active))) opener.focus();
    opener = null;
    return;
  }
  opener = document.activeElement;
  Object.assign(form, emptyForm());
  plan.value = null;
  error.value = '';
  idempotencyKey = newKey();
  await nextTick();
  if (busy.value) {
    if (document.activeElement === opener || document.activeElement === document.body) panelRef.value?.focus();
  } else panelRef.value?.querySelector('#sib-target')?.focus();
  loadStudents();
});
const onKeydown = (e) => {
  if (e.key === 'Tab') trapTab(e, panelRef.value);
  else if (e.key === 'Escape' && !busy.value) emit('close');
};
// Any input change invalidates a previous preview.
watch(() => [form.target_student_id, form.sessions, form.target_subject_id, form.target_teacher_id, form.reason, props.courseId, props.branchId], dropPreview);
onBeforeUnmount(dropPreview);

const body = (preview) => ({
  target_student_id: Number(form.target_student_id),
  reason: form.reason,
  idempotency_key: idempotencyKey,
  preview,
  // The server refuses the confirm when its figures no longer match the ones shown.
  ...(!preview && plan.value ? { preview_token: plan.value.preview_token } : {}),
  ...(hasSessions.value ? { sessions: Number(form.sessions) } : {}),
  ...(form.target_subject_id ? { target_subject_id: Number(form.target_subject_id) } : {}),
  ...(form.target_teacher_id ? { target_teacher_id: Number(form.target_teacher_id) } : {}),
  ...(form.acknowledge_no_family_link ? { acknowledge_no_family_link: true } : {}),
});

async function run(previewOnly) {
  if (busy.value) return; // :disabled only applies after the next render
  if (!previewOnly && (!plan.value || !confirmReady.value)) return;
  busy.value = true;
  error.value = '';
  const seq = previewSeq;
  const panel = panelRef.value;
  const active = document.activeElement;
  const parkFocus = active === document.body || panel?.contains(active);
  // Park focus inside the dialog before Vue renders the disabled controls.
  if (parkFocus) panel?.focus({ preventScroll: true });
  try {
    const res = await authedFetch(`/api/v1/student-classes/${props.courseId}/sibling-transfer`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body(previewOnly)),
    });
    const payload = await res.json().catch(() => ({}));
    if (!res.ok) {
      error.value = payload?.message || '轉給手足失敗，請檢查欄位。';
      if (payload?.code === 'sibling_transfer_preview_stale') dropPreview();
      return;
    }
    if (previewOnly && payload?.transfer) {
      error.value = '這筆轉讓已經送出過了，請關掉視窗重新整理後再確認。';
      return;
    }
    if (!previewOnly && !payload?.transfer?.id) {
      error.value = '沒有收到轉讓結果，請重新整理後確認是否已轉出，不要重複送出。';
      return;
    }
    if (previewOnly) {
      if (seq !== previewSeq) return; // the inputs changed while this preview was on its way
      const p = payload?.plan;
      if (!p || !p.preview_token || ![p.moved_sessions, p.amount, p.source_keeps_amount, p.paid_amount].every(Number.isFinite)) {
        error.value = '試算結果不完整，請再試一次。';
        return;
      }
      plan.value = p;
      // The confirm button appears where 「看金額」 was: a fast double tap must not confirm amounts nobody read.
      clearTimeout(readyTimer);
      confirmReady.value = props.confirmDelayMs <= 0;
      if (!confirmReady.value) readyTimer = setTimeout(() => { confirmReady.value = true; }, props.confirmDelayMs);
    }
    else emit('done', payload);
  } catch {
    error.value = '連線失敗，請稍後再試。';
  } finally {
    busy.value = false;
    await nextTick();
    // Move from the parked focus only while this preview still owns it.
    if (parkFocus && previewOnly && seq === previewSeq && document.activeElement === panel) previewRef.value?.focus();
  }
}
</script>

<style scoped>
.course-modal { width: 100%; max-width: 520px; max-height: 90vh; overflow-y: auto; }
.modal-title { font-size: var(--ds-font-size-lg); font-weight: var(--ds-font-weight-bold); margin: 0 0 var(--ds-space-1); }
.modal-desc { color: var(--ds-ink-secondary); font-size: var(--ds-font-size-sm); margin: 0 0 var(--ds-space-3); }
.form-label { display: block; font-size: var(--ds-font-size-sm); font-weight: var(--ds-font-weight-bold); margin: var(--ds-space-3) 0 var(--ds-space-2); }
.form-input { width: 100%; padding: var(--ds-space-2) var(--ds-space-3); border: 1px solid var(--ds-hairline); border-radius: var(--ds-radius-md); font-size: var(--ds-font-size-base); }
.preview { margin-top: var(--ds-space-3); padding: var(--ds-space-3); border-radius: var(--ds-radius-md); background: var(--ds-canvas-soft); border: 1px solid var(--ds-hairline); font-size: var(--ds-font-size-sm); line-height: 1.6; }
.preview-note { color: var(--ds-ink-secondary); }
.ack { display: flex; gap: var(--ds-space-2); align-items: flex-start; margin-top: var(--ds-space-3); padding: var(--ds-space-3); border-radius: var(--ds-radius-md); background: var(--ds-warning-wash); color: var(--ds-warning-text); font-size: var(--ds-font-size-sm); }
.error { margin: var(--ds-space-3) 0; padding: var(--ds-space-2) var(--ds-space-3); border-radius: var(--ds-radius-md); font-size: var(--ds-font-size-sm); background: var(--ds-danger-wash); color: var(--ds-danger); }
.actions { display: flex; justify-content: flex-end; gap: var(--ds-space-2); margin-top: var(--ds-space-4); }
</style>
