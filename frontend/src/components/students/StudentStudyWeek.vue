<script setup>
// issue 5269 step 2: the teacher's "本週讀書計畫" week view inside the student learning profile.
//
// STATE RULE (read before changing anything):
//  - The server list is the truth. The week's tasks are fetched by due date (Mon..Sun, Asia/Taipei); every successful
//    add / edit / move / delete re-fetches the week. Nothing is kept as a local draft: a form lives only while its dialog is open.
//  - A tick is the one optimistic change: it is applied at once, replaced by the server's task when the request succeeds,
//    and rolled back with a visible message when it fails.
//  - While a request for a task is in flight, that task's controls are disabled.
//  - A list response never overwrites a task that has a mutation in flight, or that a mutation response confirmed AFTER that
//    list request started (an older snapshot must not undo a confirmed tick, edit or delete). Each list request and each
//    confirmation takes a number from one counter; the list keeps the local version when its confirmation number is newer.
//  - Changing week (or student) drops every in-flight response that belongs to the old week.
//  - 複製上週: one POST for the shown week; the server skips what the week already has (same day, title and kind), so a repeat
//    click is harmless. The button is disabled while the request runs; the answer is shown as one line and the week is re-fetched.
//  - 套用到同班: the picker lives only while its dialog is open. The classmate list comes from the server; the ticked students are
//    the only local state, and a failed request keeps them so the teacher can press again. Duplicates are skipped by the server.
//  - The progress strip (step 3) derives from the same state: the shown week's `tasks` (so an optimistic tick moves it at once and a rollback
//    moves it back), the loaded `plans`, and the timeline the parent loaded. It owns no state and fetches nothing.
//  - A 403 on any write means this user may read but not write for this student: the write controls go away and one line says why.
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { CalendarDays, Plus } from '@lucide/vue';
import { authedFetch } from '../../lib/authedFetch';
import { ymdInTaipei } from '../../lib/sessionDates';
import { addDays, currentPlans, dateRangeText, summaryText } from '../../lib/learningPlanGantt';
import { KIND_LABELS, KIND_OPTIONS, appliedToClassmates, copiedWeek, dayLabel, groupByDay, isStudentTask, studentWeekList, unitsInWeek, weekDays, weekRangeText, weekStartOf } from '../../lib/studyWeek';
import StudyProgressStrip from './StudyProgressStrip.vue';
import ConfirmDialog from '../app-overlay/ConfirmDialog.vue';
import { SectionCard, StatusBadge, control } from '../ui/page';
import { Alert } from '../ui/alert';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../ui/dialog';
import { Skeleton } from '../ui/skeleton';

// `timelineItems` / `cappedSources`: the learning timeline the profile dialog already loaded (the attendance figure reads it; nothing is fetched here).
const props = defineProps({
  studentId: { type: [Number, String], required: true },
  studentName: { type: String, default: '' },
  reviewTarget: { type: Object, default: null },
  timelineItems: { type: Array, default: null },
  cappedSources: { type: Array, default: () => [] },
  teacherScope: { type: Boolean, default: false },
});

const FIELD = 'tw:h-11 tw:w-full tw:min-w-0 tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-tpl-body tw:outline-none tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50';
const READ_ONLY_LINE = '你不是這位學生的授課老師，只能查看讀書計畫；要安排請由授課老師或主任操作。';

const today = ref(ymdInTaipei());
const weekStart = ref(weekStartOf(today.value));
const tasks = ref([]);
const partial = ref(false);
const plans = ref([]);
const loading = ref(true);
const loadError = ref('');
const planError = ref(false);
const plansLoading = ref(true);
const actionError = ref('');
const notice = ref('');
const readOnly = ref(false);
const pending = ref({}); // task id -> true during the write, 'recheck' while verifying a lost reply
const form = ref(null); // { id|null, title, kind, due_date, minutes, note, plan_unit_id }; null = dialog closed
const formError = ref('');
const titleInput = ref(null);
const checkAction = ref(null);
const formKey = (f) => JSON.stringify([f.title, f.kind, f.due_date, String(f.minutes ?? ''), f.note, String(f.plan_unit_id ?? '')]);
const formOrig = ref(''); // formKey of the task as opened; the picker applies the SAVED task, so unsaved edits block it
const formDirty = computed(() => !!form.value?.id && formKey(form.value) !== formOrig.value);
const saving = ref(false);
const deleting = ref(null);
const copying = ref(false);
// Picker for 套用到同班: null = closed. { task, students, max, selected: [ids], loading, error, submitting }
const applyProblem = ref(null);
const picker = ref(null);
const lastPicker = ref(null); // what the closing dialog keeps showing while it fades out, so it never flashes empty
const view = computed(() => picker.value || lastPicker.value);

class ApiError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}
const uncertain = e => !e.status || e.status === 408 || e.status >= 500;
async function api(path, options = {}) {
  const res = await authedFetch(`/api/v1${path}`, { ...options, headers: { Accept: 'application/json', 'Content-Type': 'application/json' } });
  const body = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status === 403 ? READ_ONLY_LINE : body?.message || `HTTP ${res.status}`, res.status);
  return body;
}

const days = computed(() => weekDays(weekStart.value));
const byDay = computed(() => groupByDay(tasks.value, days.value));
const isThisWeek = computed(() => weekStart.value === weekStartOf(today.value));
const doneCount = computed(() => tasks.value.filter((t) => t.done_at).length);
const confirming = computed(() => saving.value || copying.value || tasks.value.some((t) => pending.value[t.id]));
const waitingForFinish = computed(() => confirming.value && doneCount.value === tasks.value.length);
const showCount = computed(() => tasks.value.length && !partial.value && !loadError.value && !waitingForFinish.value);
const activePlans = computed(() => plans.value.filter((p) => p.status === 'active'));
const weekUnits = computed(() => unitsInWeek(plans.value, weekStart.value));
const unitTitle = computed(() => Object.fromEntries(plans.value.flatMap((p) => (p.units || []).map((u) => [u.id, u.title]))));
const unitOptions = computed(() => activePlans.value.map((p) => ({ plan: p, units: [...(p.units || [])].sort((a, b) => a.sort_order - b.sort_order) })).filter((g) => g.units.length));
const reviewContext = computed(() => {
  if (!form.value?.fromPlan || !form.value.plan_unit_id) return '';
  for (const { plan, units } of unitOptions.value) {
    const i = units.findIndex(u => Number(u.id) === Number(form.value.plan_unit_id));
    if (i >= 0) return [props.studentName, plan.title, '第 ' + (i + 1) + ' 單元 ' + units[i].title].filter(Boolean).join(' · ');
  }
  return '';
});

let loadSeq = 0;
let clock = 0; // one counter for list requests and mutation confirmations
const confirmedAt = {}; // task id -> { at, gone }: the last mutation the server confirmed for that task
const markConfirmed = (id, gone = false) => { confirmedAt[id] = { at: ++clock, gone }; };
/** The list answer, except for tasks whose local state is newer than the request (in flight, or confirmed since it started). */
function mergeList(list, started) {
  const local = new Map(tasks.value.map((t) => [t.id, t]));
  return list.flatMap((t) => {
    const c = confirmedAt[t.id];
    if (pending.value[t.id] !== true && !(c && c.at > started)) return [t];
    return c?.gone ? [] : [local.get(t.id) ?? t];
  });
}
/** Fetch the shown week. `keep` leaves the current list on screen (a reload after a write) instead of showing the skeleton. */
async function load({ keep = false } = {}) {
  if (!props.studentId) return; // the parent clears the id on close while this is still mounted: no /students/null request
  const my = ++loadSeq;
  const id = props.studentId;
  const start = weekStart.value;
  const started = ++clock;
  if (!keep || loadError.value) { tasks.value = []; partial.value = false; loading.value = true; }
  loadError.value = '';
  try {
    const body = await api(`/students/${id}/study-tasks?from=${start}&to=${addDays(start, 6)}`);
    if (my !== loadSeq) return; // another week (or student) was asked for since: this answer is stale
    const list = studentWeekList(body, id, weekDays(start));
    tasks.value = mergeList(list.rows, started);
    partial.value = list.partial;
    return true;
  } catch (e) {
    if (my === loadSeq) loadError.value = e.status === 403 ? e.message : '讀書計畫載入失敗，請再試一次';
  } finally {
    if (my === loadSeq) loading.value = false;
  }
}

let planSeq = 0;
async function loadPlans(target) {
  if (!props.studentId) return; // the parent clears the id on close while this is still mounted: no /students/null request
  const my = ++planSeq;
  planError.value = false; plansLoading.value = true;
  try {
    const body = await api(`/students/${props.studentId}/learning-plans`);
    if (!Array.isArray(body.data)) throw new Error('Invalid plans');
    if (my !== planSeq) return;
    if (body.can_assign_study_task === false) readOnly.value = true;
    plans.value = target ? currentPlans(body, props.studentId, target.campusId) : body.data;
    return body.can_assign_study_task === true;
  } catch { if (my === planSeq) planError.value = true; }
  finally { if (my === planSeq) plansLoading.value = false; }
}

function goTo(start) {
  notice.value = ''; actionError.value = '';
  if (weekStart.value !== start) { weekStart.value = start; load(); }
}
const prevWeek = () => goTo(addDays(weekStart.value, -7));
const nextWeek = () => goTo(addDays(weekStart.value, 7));
const thisWeek = () => { today.value = ymdInTaipei(); goTo(weekStartOf(today.value)); };

const setPending = (id, state) => {
  const next = { ...pending.value };
  if (state) next[id] = state;
  else delete next[id];
  pending.value = next;
};
const patchLocal = (id, patch) => { tasks.value = tasks.value.map((t) => (t.id === id ? { ...t, ...patch } : t)); };
const markReadOnly = (e) => { if (e.status === 403) readOnly.value = true; };
const GONE_LINE = '這個任務已不存在，已重新整理';
/** A 404 on a write: the task was removed elsewhere. Say so and show the server's list again. */
async function handleGone() { actionError.value = GONE_LINE; await load({ keep: true }); }

let studentVersion = 0;
async function toggle(task) {
  if (pending.value[task.id] || readOnly.value) return;
  const version = studentVersion;
  const start = weekStart.value;
  const current = () => version === studentVersion && start === weekStart.value;
  const done = !task.done_at;
  const before = task.done_at;
  setPending(task.id, true);
  actionError.value = ''; notice.value = '';
  patchLocal(task.id, { done_at: done ? today.value : null });
  try {
    const body = await api(`/study-tasks/${task.id}`, { method: 'PATCH', body: JSON.stringify({ done }) });
    if (!current()) return;
    if (!isStudentTask(body.data, props.studentId, days.value) || body.data.id !== task.id || !!body.data.done_at !== done) {
      throw new Error('Unconfirmed task');
    }
    patchLocal(task.id, body.data);
    markConfirmed(task.id);
  } catch (e) {
    if (!current()) return;
    patchLocal(task.id, { done_at: before });
    markReadOnly(e);
    if (e.status === 404) await handleGone();
    else if (uncertain(e)) {
      // A lost response can follow a successful save. Re-read, never re-send the mutation.
      setPending(task.id, 'recheck');
      const refreshed = await load({ keep: true });
      if (!current() || !refreshed) return;
      const confirmed = tasks.value.find((t) => t.id === task.id);
      if (!confirmed || !!confirmed.done_at !== done) {
        actionError.value = confirmed
          ? `重新確認後，「${task.title}」已還原為${confirmed.done_at ? '已完成' : '未完成'}。`
          : `無法確認「${task.title}」的完成狀態。`;
      }
    } else actionError.value = e.status === 403 ? e.message : `「${task.title}」沒有儲存成功，已還原。${e.message}`;
  } finally { if (version === studentVersion) setPending(task.id, false); }
}

function scheduledReview(unitId) {
  const existing = tasks.value.find(t => t.kind === 'review' && Number(t.plan_unit_id) === Number(unitId));
  return existing ? `這個單元已安排在 ${dayLabel(existing.due_date)} 複習，可直接修改該任務。` : '';
}
const reviewConflict = computed(() => {
  const f = form.value;
  return f?.fromPlan && f.kind === 'review' && f.plan_unit_id && days.value.includes(f.due_date)
    ? scheduledReview(f.plan_unit_id) : '';
});
// A generated title follows the selection until the teacher types a title of their own.
watch([() => form.value?.plan_unit_id, () => form.value?.kind], () => {
  const f = form.value;
  if (!f?.suggestTitle) return;
  const title = unitTitle.value[f.plan_unit_id];
  const name = typeof title === 'string' ? title.trim() : '';
  f.title = name ? Array.from(KIND_LABELS[f.kind] + name).slice(0, 120).join('') : '';
});

async function startWeek(target) {
  const version = studentVersion;
  const [allowed, ready] = await Promise.all([loadPlans(target), load()]);
  if (!target || version !== studentVersion || target !== props.reviewTarget || form.value || !isThisWeek.value || readOnly.value) return;
  const plan = activePlans.value.find(p => Number(p.id) === target.planId
    && Number(p.student_id) === target.studentId && Number(p.campus_id) === target.campusId);
  const unit = plan?.units.find(u => Number(u.id) === target.unitId && Number(u.plan_id) === target.planId);
  if (!allowed || !ready || partial.value || target.studentId !== Number(props.studentId) || typeof unit?.title !== 'string' || !unit.title.trim()) {
    actionError.value = '無法核對這個單元和本週任務，請重新開啟學習計畫。';
    return;
  }
  const existing = scheduledReview(target.unitId);
  if (existing) { notice.value = existing; return; }
  openAdd(today.value);
  Object.assign(form.value, { fromPlan: true, suggestTitle: true, kind: 'review', plan_unit_id: target.unitId });
}

function openAdd(date) {
  formError.value = '';
  form.value = { id: null, title: '', kind: 'homework', due_date: date, minutes: '', note: '', plan_unit_id: '' };
}
const openAddFirst = () => openAdd(isThisWeek.value ? today.value : weekStart.value);
function openEdit(task) {
  formError.value = '';
  form.value = { id: task.id, title: task.title, kind: task.kind, due_date: task.due_date, minutes: task.minutes ?? '', note: task.note ?? '', plan_unit_id: task.plan_unit_id ?? '' };
  formOrig.value = formKey(form.value);
}
// The form cannot be dismissed while it is saving (Esc, the close button or Cancel), and a finished save closes only
// the form it was submitted from, so a slow save never discards a form the user opened afterwards.
const closeForm = () => { if (saving.value) return; form.value = null; formError.value = ''; };

// A successful HTTP status alone does not identify the task that was written.
function matchesDraft(task, body, id) {
  return isStudentTask(task, props.studentId, [body.due_date])
    && (id ? task.id === id : task.done_at === null)
    && task.title === body.title && task.kind === body.kind && task.plan_unit_id === body.plan_unit_id
    && task.minutes === body.minutes && task.note === body.note;
}

// A dropped response can follow a committed POST. Keep the draft and only read until the teacher
// sees a matching entry or explicitly resumes editing after a complete read of the chosen week.
async function checkDraft() {
  const f = form.value;
  if (!f?.check || saving.value) return;
  const version = studentVersion;
  const { body, reason } = f.check;
  saving.value = true;
  formError.value = '';
  weekStart.value = weekStartOf(body.due_date);
  const refreshed = await load();
  if (version !== studentVersion || form.value !== f) return;
  saving.value = false;
  if (refreshed && tasks.value.some(t => matchesDraft(t, body, f.id))) {
    form.value = null;
    notice.value = '清單已有相同內容的任務，請核對，不用再送一次。';
    return;
  }
  f.check.complete = !!refreshed && !partial.value;
  formError.value = reason + (f.check.complete
    ? '無法核對儲存結果。這週還沒看到相同內容，請先確認再儲存。'
    : '清單尚未完整載入，無法核對儲存結果。請重新核對。');
  await nextTick();
  if (form.value === f) checkAction.value?.$el?.focus();
}

function resumeDraft() {
  if (saving.value || !form.value?.check?.complete) return;
  form.value.check = null;
  formError.value = '';
  nextTick(() => titleInput.value?.focus());
}

async function submit() {
  const f = form.value;
  if (!f || f.check || saving.value || readOnly.value || reviewConflict.value) return;
  const version = studentVersion;
  const minutes = String(f.minutes ?? '').trim();
  if (!f.title.trim()) { formError.value = '請填任務名稱'; return; }
  if (!f.due_date) { formError.value = '請選日期'; return; }
  if (minutes && !(/^\d+$/.test(minutes) && +minutes >= 1 && +minutes <= 1440)) { formError.value = '預計分鐘請填 1 到 1440 的整數，或留空'; return; }
  const body = { title: f.title.trim(), kind: f.kind, due_date: f.due_date, minutes: minutes ? Number(minutes) : null, note: f.note.trim() || null, plan_unit_id: f.plan_unit_id ? Number(f.plan_unit_id) : null };
  saving.value = true; formError.value = ''; actionError.value = ''; notice.value = '';
  if (f.id) setPending(f.id, true);
  let saved;
  try {
    const res = await api(f.id ? `/study-tasks/${f.id}` : `/students/${props.studentId}/study-tasks`, { method: f.id ? 'PATCH' : 'POST', body: JSON.stringify(body) });
    if (version !== studentVersion) return;
    saved = res?.data;
    if (!matchesDraft(saved, body, f.id) || (!f.id && tasks.value.some(t => t.id === saved.id))) {
      throw new Error('Unconfirmed task');
    }
    if (f.id) {
      markConfirmed(f.id);
      setPending(f.id, 'recheck'); // compare the actual list, never substitute our own receipt
    }
  } catch (e) {
    if (version !== studentVersion) return;
    saving.value = false;
    if (f.id) setPending(f.id, false);
    if (uncertain(e)) {
      f.check = { body, reason: e.status ? e.message + ' ' : '', complete: false };
      await checkDraft();
      return;
    }
    markReadOnly(e);
    if (e.status === 404 && f.id) { if (form.value === f) form.value = null; await handleGone(); return; }
    formError.value = e.message;
    return;
  }
  const outside = !days.value.includes(body.due_date);
  const moved = f.id && outside;
  if (!f.id) weekStart.value = weekStartOf(body.due_date);
  if (form.value === f) form.value = null;
  const start = weekStart.value;
  try {
    const refresh = load({ keep: !outside && !f.fromPlan });
    const request = loadSeq;
    const refreshed = await refresh;
    if (version !== studentVersion || request !== loadSeq || weekStart.value !== start) return;
    const listed = tasks.value.find(t => t.id === saved.id);
    if (!refreshed || (moved ? !!listed : !matchesDraft(listed, body, f.id))) {
      notice.value = '已儲存，清單還沒顯示這次變更。請重新整理核對，不用再送一次。';
    } else {
      notice.value = moved ? `已移到 ${dayLabel(body.due_date)}，不在這一週` : f.id ? '已儲存' : '已新增';
    }
  } finally {
    if (version === studentVersion) { saving.value = false; if (f.id) setPending(f.id, false); }
  }
}

// The Action button closes the dialog and fires confirm in one click: clear after the click so confirmDelete still sees it.
const closeConfirm = (open) => { if (!open) queueMicrotask(() => { deleting.value = null; }); };
const askDelete = () => { const f = form.value; if (f?.id) deleting.value = tasks.value.find((t) => t.id === f.id) || { id: f.id, title: f.title }; };
// A student may be closed and opened again under the same ID before the first request returns.
function weekAction() {
  const version = studentVersion;
  const start = weekStart.value;
  const sameStudent = () => version === studentVersion;
  const current = () => sameStudent() && start === weekStart.value;
  async function refresh(confirmed) {
    const request = load({ keep: true });
    const seq = loadSeq;
    const loaded = await request;
    if (!current() || seq !== loadSeq) return false;
    if (!loaded && confirmed && loadError.value && loadError.value !== READ_ONLY_LINE) {
      loadError.value = `已收到${confirmed}回覆，清單尚未更新。按「再試一次」只會重新讀取清單。`;
    }
    return loaded;
  }
  return { sameStudent, current, refresh };
}

async function confirmDelete() {
  const task = deleting.value;
  if (!task || readOnly.value || pending.value[task.id]) return;
  const scope = weekAction();
  deleting.value = null; form.value = null;
  setPending(task.id, true); actionError.value = ''; notice.value = '';
  try {
    const body = await api(`/study-tasks/${task.id}`, { method: 'DELETE' });
    if (!scope.current()) return;
    if (body?.message !== 'ok') throw new Error('Unconfirmed deletion');
    markConfirmed(task.id, true);
    setPending(task.id, 'recheck');
    if (!await scope.refresh('刪除')) return;
    if (tasks.value.some(t => t.id === task.id)) actionError.value = '這個任務仍在清單，請重新整理後再確認。';
    else notice.value = '已刪除';
  } catch (e) {
    if (!scope.current()) return;
    markReadOnly(e);
    if (e.status === 404) await handleGone();
    else if (uncertain(e)) {
      actionError.value = '無法確認刪除結果，請先核對這週的任務。';
      setPending(task.id, 'recheck');
      await scope.refresh();
    } else actionError.value = e.status === 403 ? e.message : `「${task.title}」沒有刪除成功。${e.message}`;
  } finally { if (scope.sameStudent()) setPending(task.id, false); }
}

async function copyLastWeek() {
  if (copying.value || readOnly.value || loading.value || loadError.value) return;
  const scope = weekAction();
  const start = weekStart.value;
  const id = props.studentId;
  const priorIds = new Set(tasks.value.map(t => t.id));
  copying.value = true; actionError.value = ''; notice.value = '';
  try {
    const body = await api(`/students/${id}/study-tasks/copy-week`, { method: 'POST', body: JSON.stringify({ week_start: start }) });
    if (!scope.current()) return;
    const { rows, message } = copiedWeek(body, id, days.value, priorIds);
    if (!await scope.refresh('複製')) return;
    if (rows.every(r => tasks.value.some(t => t.id === r.id && t.due_date === r.due_date && t.title === r.title && t.kind === r.kind))) {
      notice.value = message;
    } else actionError.value = '清單還沒顯示全部複製的任務，請先重新整理，不用再複製。';
  } catch (e) {
    if (!scope.current()) return;
    markReadOnly(e);
    if (uncertain(e)) {
      actionError.value = '無法確認複製結果，請先核對這週的任務。';
      await scope.refresh();
    } else actionError.value = e.status === 403 ? e.message : `沒有複製成功。${e.message}`;
  } finally { if (scope.sameStudent()) copying.value = false; }
}

async function openPicker(task) {
  if (!task || saving.value || formDirty.value) return;
  form.value = null; formError.value = '';
  const p = reactive({ task, students: [], max: 30, selected: [], loading: true, error: '', submitting: false });
  picker.value = p; lastPicker.value = p;
  try {
    const body = await api(`/students/${props.studentId}/study-classmates`);
    if (picker.value !== p) return;
    p.students = Array.isArray(body.data) ? body.data : [];
    p.max = Number(body.max_targets) || 30;
  } catch (e) {
    if (picker.value !== p) return;
    markReadOnly(e);
    p.error = e.status === 403 ? e.message : '同班學生載入失敗，請關掉再試一次';
  } finally { if (picker.value === p) p.loading = false; }
}
const closePicker = () => { if (picker.value?.submitting) return; picker.value = null; };
const toggleMate = (id) => {
  const p = picker.value;
  if (!p || p.submitting) return;
  p.selected = p.selected.includes(id) ? p.selected.filter((x) => x !== id) : p.selected.length < p.max ? [...p.selected, id] : p.selected;
};
const allSelected = computed(() => !!picker.value && picker.value.students.length > 0 && picker.value.selected.length === Math.min(picker.value.students.length, picker.value.max));
const toggleAll = () => {
  const p = picker.value;
  if (!p || p.submitting) return;
  p.selected = allSelected.value ? [] : p.students.slice(0, p.max).map((s) => s.id);
};
async function applyPicked() {
  const p = picker.value;
  if (!p || p.submitting || !p.selected.length || readOnly.value) return;
  const version = studentVersion;
  const current = () => version === studentVersion && picker.value === p;
  p.submitting = true; p.error = ''; notice.value = ''; actionError.value = '';
  try {
    const body = await api(`/study-tasks/${p.task.id}/apply-to-students`, { method: 'POST', body: JSON.stringify({ student_ids: p.selected }) });
    if (!current()) return;
    notice.value = appliedToClassmates(body?.data, p.selected);
    picker.value = null;
  } catch (e) {
    if (!current()) return;
    markReadOnly(e);
    p.submitting = false;
    if (uncertain(e)) p.error = '無法確認套用結果。已保留勾選，請先核對同學的任務。';
    else p.error = e.status === 404 ? '這個任務已不存在' : e.status === 403 ? e.message : `沒有套用成功。${e.message}`;
    await nextTick();
    if (current()) applyProblem.value?.$el?.focus();
  }
}

function invalidateStudent() { studentVersion += 1; loadSeq += 1; planSeq += 1; }
onBeforeUnmount(invalidateStudent);
watch(() => props.studentId, () => {
  invalidateStudent();
  partial.value = false;
  copying.value = false; picker.value = null; lastPicker.value = null;
  readOnly.value = false; plans.value = []; tasks.value = []; pending.value = {}; form.value = null; deleting.value = null;
  actionError.value = ''; notice.value = ''; today.value = ymdInTaipei(); weekStart.value = weekStartOf(today.value);
  saving.value = false;
  startWeek(props.reviewTarget);
}, { immediate: true });
</script>

<template>
  <section class="tw:@container tw:flex tw:flex-col tw:gap-3 tw:text-tpl-body" aria-label="本週讀書計畫" :aria-busy="loading || undefined" data-testid="study-week">
    <StudyProgressStrip :tasks="tasks" :tasks-loading="loading" :tasks-confirming="waitingForFinish" :tasks-error="!!loadError" :tasks-partial="partial"
      :plans="plans" :plans-loading="plansLoading" :plans-error="planError"
      :attendance-items="timelineItems" :capped-sources="cappedSources" :today="today" :teacher-scope="teacherScope" />
    <SectionCard title="讀書計畫" :count="showCount ? `${doneCount}/${tasks.length}` : null">
      <template #actions>
        <Button variant="outline" :class="control.row" aria-label="上一週" data-testid="week-prev" @click="prevWeek">上一週</Button>
        <span class="tw:min-w-24 tw:text-center tw:font-semibold tw:tabular-nums tw:max-md:order-first tw:max-md:basis-full tw:max-md:text-left" data-testid="week-label" role="status">{{ weekRangeText(weekStart) }}</span>
        <Button variant="outline" :class="control.row" aria-label="下一週" data-testid="week-next" @click="nextWeek">下一週</Button>
        <Button variant="outline" :class="control.row" :disabled="isThisWeek" data-testid="week-today" @click="thisWeek">本週</Button>
        <Button v-if="!readOnly" variant="outline" :class="control.row" :disabled="copying || loading || !!loadError" :aria-busy="copying || undefined" data-testid="copy-week" @click="copyLastWeek">{{ copying ? '複製中…' : '複製上週' }}</Button>
      </template>

      <div v-if="activePlans.length" class="tw:space-y-2 tw:border-t tw:border-border tw:px-5 tw:py-3" data-testid="week-plans">
        <div v-for="p in activePlans" :key="p.id" class="tw:space-y-0.5">
          <p class="tw:m-0 tw:font-semibold tw:break-words">{{ p.title }}</p>
          <p class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary tw:text-pretty tw:tabular-nums">{{ summaryText(p).exam }}</p>
        </div>
        <p v-if="weekUnits.length" class="tw:m-0 tw:text-tpl-caption tw:text-pretty" data-testid="week-units">
          <span class="tw:font-semibold">這週的單元：</span>{{ weekUnits.map((u) => `${u.title}（${dateRangeText(u)}）`).join('、') }}
        </p>
        <p v-else class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary" data-testid="week-units">這週學習計畫沒有排單元。</p>
      </div>
      <p v-else-if="planError" class="tw:m-0 tw:border-t tw:border-border tw:px-5 tw:py-3 tw:text-tpl-caption tw:text-tpl-secondary" role="status">學習計畫暫時載入不了，單元與段考倒數先不顯示；仍可安排任務。</p>

      <div v-if="loadError || actionError || readOnly || notice || (!readOnly && tasks.length)" class="tw:space-y-3 tw:border-t tw:border-border tw:px-5 tw:py-3">
        <Alert v-if="loadError" tone="danger" data-testid="load-error">
          <span>{{ loadError }}</span>
          <Button variant="outline" :class="[control.row, 'tw:ml-3']" @click="load({ keep: true })">再試一次</Button>
        </Alert>
        <Alert v-if="actionError" tone="danger" data-testid="action-error">{{ actionError }}</Alert>
        <Alert v-if="readOnly" tone="info" data-testid="read-only-note">{{ READ_ONLY_LINE }}</Alert>
        <p v-if="notice" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary" role="status" data-testid="notice">{{ notice }}</p>
        <p v-if="!readOnly && !actionError && !loadError && tasks.length" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">點任務名稱可以修改內容或改到另一天。</p>
      </div>

      <div v-if="!loading && !loadError && !tasks.length" class="tw:flex tw:flex-col tw:items-center tw:gap-3 tw:border-t tw:border-border tw:px-5 tw:py-10 tw:text-center" data-testid="week-empty">
        <CalendarDays class="tw:size-8 tw:text-tpl-secondary" aria-hidden="true" />
        <p class="tw:m-0 tw:font-semibold">這週還沒有安排</p>
        <Button v-if="!readOnly" :class="control.page" data-testid="empty-add" @click="openAddFirst"><Plus aria-hidden="true" />新增任務</Button>
      </div>

      <div v-else-if="!loadError" class="tw:grid tw:grid-cols-1 tw:border-t tw:border-border tw:@4xl:grid-cols-7" data-testid="week-grid">
        <div v-for="d in days" :key="d" :data-testid="`day-${d}`" :aria-current="d === today ? 'date' : undefined"
          class="tw:min-w-0 tw:border-b tw:border-border tw:px-5 tw:py-2 tw:last:border-b-0 tw:@4xl:min-h-48 tw:@4xl:border-b-0 tw:@4xl:border-l tw:@4xl:px-2 tw:@4xl:first:border-l-0"
          :class="d === today ? 'tw:bg-[var(--ds-primary-wash)]' : ''">
          <div class="tw:flex tw:items-center tw:justify-between tw:gap-1">
            <div class="tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-x-2">
              <h4 class="tw:m-0 tw:text-tpl-body tw:font-bold tw:whitespace-nowrap tw:tabular-nums">{{ dayLabel(d) }}</h4>
              <StatusBadge v-if="d === today" class="tw:@4xl:hidden">今天</StatusBadge>
            </div>
            <Button v-if="!readOnly" variant="ghost" class="tw:size-11 tw:px-0 tw:shadow-none" :aria-label="`新增 ${dayLabel(d)} 的任務`" :data-testid="`add-${d}`" @click="openAdd(d)"><Plus class="tw:size-5" aria-hidden="true" /></Button>
          </div>
          <div class="tw:hidden tw:@4xl:block tw:@4xl:h-7"><StatusBadge v-if="d === today">今天</StatusBadge></div>
          <Skeleton v-if="loading" class="tw:mt-1 tw:h-16 tw:w-full" />
          <ul v-else-if="byDay[d].length" class="tw:m-0 tw:list-none tw:p-0">
            <li v-for="t in byDay[d]" :key="t.id" :data-testid="`task-${t.id}`" class="tw:group tw:flex tw:items-start tw:gap-1 tw:border-t tw:border-border tw:first:border-t-0">
              <label class="tw:flex tw:size-11 tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center">
                <input type="checkbox" class="tw:size-6 tw:accent-primary" :checked="!!t.done_at" :disabled="readOnly || !!pending[t.id]" :aria-label="`${t.title} 已完成`" :data-testid="`done-${t.id}`" @change="toggle(t)" />
              </label>
              <component :is="readOnly ? 'div' : 'button'" :type="readOnly ? undefined : 'button'" :disabled="readOnly ? undefined : !!pending[t.id]" :aria-label="readOnly ? undefined : `修改：${t.title}`" :data-testid="`title-${t.id}`"
                class="tw:block tw:min-h-11 tw:min-w-0 tw:flex-1 tw:border-0 tw:bg-transparent tw:px-0 tw:py-2 tw:text-left tw:text-tpl-body tw:text-foreground tw:outline-none tw:enabled:cursor-pointer tw:focus-visible:ring-3 tw:focus-visible:ring-ring/50"
                @click="!readOnly && openEdit(t)">
                <span class="tw:block tw:font-semibold tw:break-words tw:text-pretty" :class="[t.done_at ? 'tw:line-through tw:text-tpl-secondary' : '', readOnly ? '' : 'tw:group-hover:underline']">{{ t.title }}</span>
                <span class="tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:text-tpl-caption tw:font-normal tw:text-tpl-secondary">
                  <span class="tw:font-semibold">{{ KIND_LABELS[t.kind] || KIND_LABELS.other }}</span>
                  <span v-if="t.minutes" class="tw:tabular-nums tw:whitespace-nowrap">{{ t.minutes }} 分鐘</span>
                  <span v-if="t.plan_unit_id && unitTitle[t.plan_unit_id]" class="tw:break-words">{{ unitTitle[t.plan_unit_id] }}</span>
                </span>
                <span v-if="t.note" class="tw:mt-1 tw:block tw:text-tpl-caption tw:font-normal tw:text-tpl-secondary tw:text-pretty tw:break-words">{{ t.note }}</span>
              </component>
            </li>
          </ul>
          <p v-else-if="!partial" class="tw:m-0 tw:py-2 tw:text-tpl-caption tw:text-tpl-secondary">沒有安排</p>
        </div>
      </div>
    </SectionCard>

    <Dialog :open="!!form" @update:open="(o) => { if (!o) closeForm(); }">
      <DialogContent class="tw:max-h-[calc(100dvh-1rem)] tw:overflow-y-auto tw:text-tpl-body tw:max-sm:gap-3 tw:max-sm:px-4 tw:max-sm:py-3">
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list">{{ form?.id ? '修改任務' : form?.fromPlan && form.kind === 'review' ? '安排複習' : '新增任務' }}</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:break-words">{{ reviewContext || (form?.id ? '改日期就是把任務移到另一天。' : '學生這天要完成的一件事。') }}</DialogDescription>
        </DialogHeader>
        <fieldset v-if="form" :disabled="saving || !!form.check" class="tw:m-0 tw:min-w-0 tw:space-y-3 tw:border-0 tw:p-0 tw:max-sm:space-y-2">
          <label class="tw:flex tw:flex-col tw:gap-1">任務名稱<input ref="titleInput" v-model="form.title" @input="form.suggestTitle = false" type="text" maxlength="120" autocomplete="off" :class="FIELD" data-testid="f-title" /></label>
          <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:max-sm:gap-2">
            <label class="tw:flex tw:flex-col tw:gap-1">種類
              <select v-model="form.kind" class="tw:py-0" :class="FIELD" data-testid="f-kind"><option v-for="k in KIND_OPTIONS" :key="k.value" :value="k.value">{{ k.label }}</option></select>
            </label>
            <label class="tw:flex tw:flex-col tw:gap-1">日期<input v-model="form.due_date" type="date" :class="FIELD" data-testid="f-date" /></label>
          </div>
          <label class="tw:flex tw:flex-col tw:gap-1">預計分鐘（選填）<input v-model="form.minutes" type="text" inputmode="numeric" autocomplete="off" :class="FIELD" data-testid="f-minutes" /></label>
          <label v-if="unitOptions.length" class="tw:flex tw:flex-col tw:gap-1">對應的單元（選填）
            <select v-model="form.plan_unit_id" class="tw:py-0" :class="FIELD" data-testid="f-unit">
              <option value="">不對應單元</option>
              <optgroup v-for="g in unitOptions" :key="g.plan.id" :label="g.plan.title"><option v-for="(u, i) in g.units" :key="u.id" :value="u.id">{{ form.fromPlan ? '第 ' + (i + 1) + ' 單元 · ' : '' }}{{ u.title }}</option></optgroup>
            </select>
          </label>
          <label class="tw:flex tw:flex-col tw:gap-1">備註（選填）<textarea v-model="form.note" maxlength="255" rows="2" :class="[FIELD, 'tw:h-auto tw:py-2']" data-testid="f-note"></textarea></label>
        </fieldset>
        <p v-if="formDirty && !form?.check" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary" role="status" data-testid="apply-hint">要套用到同班，請先按「儲存」；套用的是已儲存的內容。</p>
        <Alert v-if="reviewConflict && !form?.check" tone="info" data-testid="review-conflict">{{ reviewConflict }}</Alert>
        <Alert v-if="formError" tone="danger" data-testid="form-error">{{ formError }}</Alert>
        <DialogFooter>
          <Button v-if="form?.id && !form.check" variant="outline" :class="[control.page, 'tw:text-destructive tw:sm:mr-auto']" :disabled="saving || readOnly" data-testid="f-delete" @click="askDelete">刪除</Button>
          <Button v-if="form?.id && !form.check" variant="outline" :class="control.page" :disabled="saving || readOnly || formDirty" data-testid="f-apply" @click="openPicker(tasks.find((t) => t.id === form.id))">套用到同班其他學生</Button>
          <Button variant="outline" :class="control.page" :disabled="saving" @click="closeForm">取消</Button>
          <Button v-if="form?.check?.complete" ref="checkAction" :class="control.page" :disabled="saving" data-testid="f-resume" @click="resumeDraft">回到編輯</Button>
          <Button v-else-if="form?.check" ref="checkAction" :class="control.page" :disabled="saving" data-testid="f-recheck" @click="checkDraft">{{ saving ? '核對中…' : '重新核對' }}</Button>
          <Button v-else :class="control.page" :disabled="!form || saving || readOnly || !!reviewConflict" data-testid="f-save" @click="submit">儲存</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <Dialog :open="!!picker" @update:open="(o) => { if (!o) closePicker(); }">
      <DialogContent class="tw:max-h-[calc(100dvh-1rem)] tw:overflow-y-auto tw:text-tpl-body" data-testid="apply-dialog">
        <DialogHeader>
          <DialogTitle class="tw:text-tpl-list">套用到同班其他學生</DialogTitle>
          <DialogDescription class="tw:text-tpl-caption tw:text-pretty">「{{ view?.task.title }}」（{{ view ? dayLabel(view.task.due_date) : '' }}）會同一天加到勾選的學生，不影響他們原有的任務。</DialogDescription>
        </DialogHeader>
        <div v-if="view" class="tw:space-y-2">
          <Skeleton v-if="view.loading" class="tw:h-24 tw:w-full" />
          <p v-else-if="!view.students.length && !view.error" class="tw:m-0 tw:py-3 tw:text-tpl-secondary" data-testid="apply-empty">這個班沒有其他學生可以套用。</p>
          <template v-else-if="view.students.length">
            <label class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-3 tw:text-tpl-body tw:font-semibold">
              <input type="checkbox" class="tw:size-6 tw:accent-primary" :checked="allSelected" :disabled="view.submitting" data-testid="apply-all" @change="toggleAll" />全選
            </label>
            <ul class="tw:m-0 tw:max-h-72 tw:list-none tw:overflow-y-auto tw:border-y tw:border-border tw:p-0">
              <li v-for="s in view.students" :key="s.id" class="tw:border-b tw:border-border tw:last:border-b-0">
                <label class="tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-3 tw:text-tpl-body tw:font-normal">
                  <input type="checkbox" class="tw:size-6 tw:accent-primary" :checked="view.selected.includes(s.id)" :disabled="view.submitting" :data-testid="`mate-${s.id}`" @change="toggleMate(s.id)" />
                  <span class="tw:min-w-0 tw:break-words">{{ s.name }}</span>
                </label>
              </li>
            </ul>
            <p v-if="view.students.length > view.max" class="tw:m-0 tw:text-tpl-caption tw:text-tpl-secondary">一次最多 {{ view.max }} 位。</p>
          </template>
        </div>
        <Alert v-if="view?.error" ref="applyProblem" tabindex="-1" tone="danger" data-testid="apply-error">{{ view.error }}</Alert>
        <DialogFooter>
          <Button variant="outline" :class="control.page" :disabled="view?.submitting" @click="closePicker">取消</Button>
          <Button :class="control.page" :disabled="!view || view.submitting || !view.selected.length || readOnly" :aria-busy="view?.submitting || undefined" data-testid="apply-go" @click="applyPicked">{{ view?.submitting ? '套用中…' : `套用到 ${view?.selected.length || 0} 位` }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <ConfirmDialog :open="!!deleting" title="刪除這個任務？" :description="deleting ? `「${deleting.title}」會從這位學生的讀書計畫移除，無法復原。` : ''" confirm-label="刪除" destructive @update:open="closeConfirm" @confirm="confirmDelete" />
  </section>
</template>
