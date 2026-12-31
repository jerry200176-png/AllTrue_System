import { computed, onScopeDispose, reactive, ref, unref, watch } from 'vue';
import { durationHoursBetween, lessonRescheduleSlot } from '@/lib/calendarFormat';
import { captureRequestScope } from '@/lib/requestScope';
import { pastRescheduleError } from '@/lib/rescheduleDate';
import { pickerSlotConflict, timesOverlap } from '@/lib/slotOccupancy';

const clock = value => String(value || '').slice(0, 5);
const validClock = value => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(clock(value));
const teacherName = t => t.name || t.username || t.display_name;
const batchLimit = 30; // SubstituteController::AVAILABILITY_BATCH_MAX

export function calendarLessonForm(form, source, row, studentName) {
  const start = clock(row?.start_time || row?.StartTime || source.occurrence_start || form.original_start);
  const end = clock(row?.end_time || row?.EndTime || source.occurrence_end || form.original_end);
  const actual = row?.teacher_id || row?.teacherId || source.occurrence_teacher_id || source.teacher_id;
  return {
    ...form, lesson_change: true, student_name: studentName, teacher_id: actual,
    course: { teacher_id: source.teacher_id, teaching_campus_id: source.teaching_campus_id },
    session_id: row?.id || null, substitute_notice: row?.substituteNotice === true,
    original_start: start, original_end: end, new_start: start, new_end: end,
    duration_hours: durationHoursBetween(start, end) ?? form.duration_hours,
  };
}

// The batch endpoint omits out-of-scope teachers. Never infer free time for a missing result.
function isFree(slots, slot, type, campus) {
  if (!Array.isArray(slots) || !slots.every(s => s && validClock(s.start_time) && validClock(s.end_time)
    && clock(s.start_time) < clock(s.end_time) && Number(s.campus_id) > 0 && s.class_type)) return false;
  const overlappingSlots = slots.filter(s => timesOverlap(slot.start, slot.end, s.start_time, s.end_time));
  return !pickerSlotConflict({
    overlappingSlots, coveredClassType: type, sessionCampusId: campus,
    requestedStart: slot.start, requestedEnd: slot.end,
  }).conflict;
}

export function useLessonChange({ form, open, teachers, branchId, fetchBatch, close, submitTeacher, submitTime }) {
  const keep = ref(true);
  const selection = ref('');
  const reason = ref('');
  const available = ref([]);
  const loading = ref(false);
  const saving = ref(false);
  const uncertain = ref(false);
  const lookupError = ref('');
  const error = ref('');
  const campus = computed(() => Number(unref(branchId)));
  const activeForm = computed(() => unref(open) ? form.value : null);
  const currentId = computed(() => Number(form.value?.teacher_id));
  const contractId = computed(() => Number(form.value?.course?.teacher_id ?? currentId.value));
  const originalDate = computed(() => form.value?.session_date || form.value?.original_date);
  const start = computed(() => clock(form.value?.start_time || form.value?.original_start));
  const end = computed(() => clock(form.value?.end_time || form.value?.original_end));
  const slot = computed(() => lessonRescheduleSlot(form.value?.new_start, form.value?.duration_hours));
  const timeChanged = computed(() => form.value?.new_date !== originalDate.value || slot.value?.start !== start.value);
  const valid = computed(() => activeForm.value && campus.value > 0 && slot.value
    && !!originalDate.value && validClock(start.value) && validClock(end.value)
    && /^\d{4}-\d{2}-\d{2}$/.test(form.value.new_date)
    && !pastRescheduleError(originalDate.value, form.value.new_date));
  const canPick = computed(() => Number(form.value?.session_id) > 0 && Number(form.value?.student_id) > 0 && currentId.value > 0);
  // Correcting who taught an ended lesson is independent of availability. Use only
  // an explicit unresolved substitution at its original time, never a history pin.
  const correction = computed(() => {
    const f = activeForm.value;
    const id = contractId.value;
    if (!valid.value || !canPick.value || keep.value || f?.substitute_notice !== true
      || !Number.isSafeInteger(id) || id <= 0 || id === currentId.value
      || timeChanged.value || slot.value.end !== end.value) return null;
    const endedAt = Date.parse(originalDate.value + 'T' + end.value + ':00+08:00');
    if (!Number.isFinite(endedAt) || endedAt > Date.now()) return null;
    const name = teacherName(teachers.value?.find(t => Number(t.id) === id) || {}) || f.course?.teacher_name;
    return { id, name: name || '老師#' + id, restore: true };
  });
  const choices = computed(() => correction.value ? [correction.value, ...available.value] : available.value);
  const selected = computed(() => choices.value.find(t => t.id === Number(selection.value)));
  const currentName = computed(() => form.value?.teacher_name
    || teacherName(teachers.value?.find(t => Number(t.id) === currentId.value) || {}) || '');
  const pool = computed(() => {
    const result = new Map();
    for (const teacher of teachers.value || []) {
      const id = Number(teacher.id);
      if (!Number.isInteger(id) || id < 1 || id === currentId.value || !teacherName(teacher)) continue;
      // Restoring a real substitute and changing its time together is not supported by the restore API.
      const restore = id === contractId.value;
      if (restore && (correction.value || form.value?.substitute_notice !== true || timeChanged.value || slot.value?.end !== end.value)) continue;
      result.set(id, { id, name: teacherName(teacher), restore });
    }
    return result;
  });

  let owns = () => false;
  let version = 0;
  const invalidate = () => {
    ++version;
    loading.value = false;
    available.value = [];
    selection.value = '';
    lookupError.value = '';
    error.value = '';
  };
  watch(activeForm, f => {
    const current = captureRequestScope();
    const originalCampus = campus.value;
    const session = f?.session_id;
    owns = () => !!f && current() && activeForm.value === f && session === f.session_id && campus.value === originalCampus;
    invalidate();
    keep.value = true;
    reason.value = '';
    saving.value = false;
    uncertain.value = false;
  }, { immediate: true, flush: 'sync' });
  watch(campus, () => { owns = () => false; invalidate(); }, { flush: 'sync' });
  onScopeDispose(() => { owns = () => false; ++version; });

  const query = computed(() => {
    if (!valid.value || keep.value || !canPick.value) return null;
    const f = form.value;
    return {
      ids: Array.from(pool.value.keys()), date: f.new_date, campus: Number(f.teaching_campus_id || f.course?.teaching_campus_id || campus.value),
      args: { excludeStudentId: Number(f.student_id), classType: f.class_type || f.course?.class_type || '',
        startTime: slot.value.start, endTime: slot.value.end },
    };
  });

  async function refresh() {
    invalidate();
    const q = query.value;
    if (!q || !owns()) return;
    const run = version;
    const current = () => version === run && owns();
    loading.value = true;
    try {
      const found = new Map();
      for (let n = 0; n < q.ids.length; n += batchLimit) {
        const ids = q.ids.slice(n, n + batchLimit);
        const data = await fetchBatch(ids, q.date, q.args);
        if (!current()) return;
        if (data?.date !== q.date || !Array.isArray(data.teachers)) throw new Error();
        for (const row of data.teachers) {
          const id = Number(row?.teacher_id);
          if (!ids.includes(id) || found.has(id)) throw new Error();
          found.set(id, isFree(row.busy_slots, slot.value, q.args.classType, q.campus));
        }
      }
      if (current()) available.value = [...pool.value.values()].filter(t => found.get(t.id));
    } catch {
      if (current()) lookupError.value = '查不到老師的空堂';
    } finally {
      if (version === run) loading.value = false;
    }
  }
  watch(query, invalidate, { flush: 'sync' });
  watch(query, refresh);
  watch(selection, () => { error.value = ''; });
  const ready = computed(() => !!valid.value && !uncertain.value && !saving.value
    && (keep.value ? timeChanged.value : !!selected.value && (!loading.value || selected.value === correction.value) && reason.value.length <= 255));

  async function submit() {
    if (!ready.value || !owns()) return;
    // The Taipei day may have changed while the dialog was open.
    const dateError = pastRescheduleError(originalDate.value, form.value.new_date);
    if (dateError) { error.value = dateError; return; }
    const stillHere = owns;
    const visit = () => owns === stillHere && stillHere();
    const f = form.value;
    error.value = '';
    saving.value = true;
    try {
      if (keep.value) return await submitTime(() => { if (visit()) uncertain.value = true; });
      const payload = { substitute_teacher_id: selected.value.id, reason: reason.value.trim() || null };
      if (timeChanged.value) Object.assign(payload, {
        new_date: f.new_date, new_start_time: slot.value.start, new_end_time: slot.value.end,
      });
      const context = {
        student_name: f.student_name, student_id: f.student_id, session_date: originalDate.value,
        start_time: start.value, end_time: end.value, original_teacher_id: contractId.value,
        original_teacher_name: f.course?.teacher_name, current_teacher_id: currentId.value,
      };
      const request = {
        sessionId: Number(f.session_id), context, owns: visit,
        accept(reply) {
          if (!visit()) return false;
          const sameTime = !payload.new_date || (reply?.rescheduled === true && reply.session_date === payload.new_date
            && clock(reply.start_time) === payload.new_start_time && clock(reply.end_time) === payload.new_end_time);
          if (Number(reply?.class_session_id) === Number(f.session_id)
            && Number(reply?.restored_teacher_id ?? reply?.substitute_teacher_id) === payload.substitute_teacher_id
            && sameTime) return true;
          uncertain.value = true;
          return false;
        },
        complete() { if (visit()) close(); },
        fail(message) { if (visit()) error.value = message || '無法改課，請重新確認'; },
      };
      return await submitTeacher(payload, request);
    } catch {
      if (visit()) uncertain.value = true;
    } finally {
      if (visit()) saving.value = false;
    }
  }
  const label = computed(() => {
    if (keep.value) return timeChanged.value ? '確認調課' : '選擇新時間或老師';
    if (selected.value?.restore) return '回正班老師';
    return timeChanged.value ? '確認調課並換老師' : '確認換老師';
  });
  return reactive({
    label, uncertain, keep, selection, reason, currentName, canPick, choices, correction, selected, loading, saving, lookupError, error,
    ready, timeChanged, slot, retry: refresh, submit,
  });
}
