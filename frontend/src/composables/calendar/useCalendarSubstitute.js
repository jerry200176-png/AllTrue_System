import { ymdInTaipei } from '@/lib/sessionDates.js';
import { ref, computed } from 'vue';
import { resolveSessionIdForSubstitute } from '../../lib/classSessionPick.js';
import { substitutionUndo } from '../../lib/substituteApi.js';
import { trackedFetch } from '../../lib/loadingBar';

const FEATURE_SUBSTITUTE_V2 = ((import.meta?.env?.VITE_FEATURE_SUBSTITUTE_V2 ?? '1') + '') !== '0';

/**
 * in-app #376: the picker offers 「回正班老師」 only when it knows both teachers. original = the contract's
 * teacher (base course); current = who teaches this occurrence (a substitute row carries its own teacher_id).
 */
export function substituteTeacherIds(occurrenceTeacherId, contractTeacherId) {
  const toId = (v) => Number(v || 0) || null;
  const current = toId(occurrenceTeacherId) ?? toId(contractTeacherId);
  return { original_teacher_id: toId(contractTeacherId) ?? current, current_teacher_id: current };
}

/** #3780 P1: the session row says whether this occurrence is a real substitute and who the contract teacher is. */
function sessionRowById(sessions, sessionId) {
  return (sessions || []).find((s) => Number(s?.id) === Number(sessionId)) || null;
}

/** #740 Step 7b2a：代課 modal 流程（legacy + V2 + batch） */
export function useCalendarSubstitute({
  branchId,
  branchName,
  showModal,
  modalForm,
  editingCourseId,
  courses,
  loadCourses,
  teachers,
  sessionDatesByCourseId,
  allStudents,
  getSubjectLabel,
  onCommitted,
  reviewExisting,
}) {
  const getStudentName = (sid) => {
    const s = allStudents.value.find((x) => x.id === sid);
    return s ? s.name : '—';
  };

  const teacherDisplayName = (tid) => {
    if (tid == null || tid === '') return '—';
    const t = (teachers.value || []).find((x) => String(x.id) === String(tid));
    return t?.name || t?.username || '—';
  };

  const showSubstituteModal = ref(false);
  const substituteSubmitting = ref(false);
  const substituteForm = ref({
    student_id: '', subject: '', session_date: '', start_time: '', end_time: '',
    original_teacher_name: '', substitute_teacher_id: '', reason: '',
    session_id: null, course_id: null,
    new_date: null, new_start_time: null, new_end_time: null,
  });

  const openSubstituteFromDrag = (course, dateStr, dropTeacherId, targetSlot = null) => {
    const baseId = course.is_exception ? course.student_course_id : course.id;
    const targetDate = targetSlot?.date || null;
    const targetStart = targetSlot?.startTime || null;
    const targetEnd = targetSlot?.endTime || null;
    substituteForm.value = {
      student_id: course.student_id,
      subject: course.subject,
      session_date: dateStr,
      start_time: course.start_time || '',
      end_time: course.end_time || '',
      original_teacher_name: teacherDisplayName(course.teacher_id),
      substitute_teacher_id: dropTeacherId != null && dropTeacherId !== '' ? String(dropTeacherId) : '',
      reason: '行事曆拖曳至代課老師',
      session_id: null,
      course_id: baseId,
      new_date: targetDate,
      new_start_time: targetStart,
      new_end_time: targetEnd,
    };
    if (baseId && sessionDatesByCourseId.value) {
      const sessions = sessionDatesByCourseId.value[String(baseId)] || [];
      const sid = resolveSessionIdForSubstitute(sessions, dateStr, course.start_time);
      if (sid) substituteForm.value.session_id = sid;
    }
    const dragSession = sessionRowById(sessionDatesByCourseId.value?.[String(baseId)], substituteForm.value.session_id);
    const contractTeacherId = (courses?.value || []).find((c) => c.id === baseId)?.teacher_id ?? dragSession?.contractTeacherId;

    if (FEATURE_SUBSTITUTE_V2 && substituteForm.value.session_id) {
      substituteV2SessionId.value = substituteForm.value.session_id;
      substituteV2Context.value = {
        // in-app #205 / #203: required for availability exclude_student_id
        student_id: Number(course.student_id || 0) || null,
        student_name: getStudentName(course.student_id),
        subject_id: course.subject_id || null,
        subject_label: getSubjectLabel(course.subject, course, baseId),
        class_type: course.class_type || '',
        session_date: dateStr,
        start_time: (course.start_time || '').toString().slice(0, 5),
        end_time: (course.end_time || '').toString().slice(0, 5),
        ...substituteTeacherIds(course.teacher_id, contractTeacherId),
        substitute_notice: dragSession?.substituteNotice === true,
        original_teacher_name: teacherDisplayName(contractTeacherId ?? course.teacher_id),
        session_campus_id: Number(branchId.value ?? branchId ?? 0) || null,
        prefill_substitute_teacher_id: dropTeacherId || null,
        prefill_new_date: targetDate,
        prefill_new_start_time: targetStart,
        prefill_new_end_time: targetEnd,
        allow_past_same_date: targetDate === dateStr,
      };
      showSubstituteV2Modal.value = true;
      return;
    }

    showSubstituteModal.value = true;
  };

  const openSubstituteModal = () => {
    const exactDate = modalForm.value.action_date || ymdInTaipei();
    substituteForm.value = {
      student_id: modalForm.value.student_id,
      subject: modalForm.value.subject,
      session_date: exactDate,
      start_time: modalForm.value.start_time || '',
      end_time: modalForm.value.end_time || '',
      original_teacher_name: teacherDisplayName(modalForm.value.teacher_id),
      substitute_teacher_id: '',
      reason: '',
      session_id: null,
      course_id: editingCourseId.value,
    };
    showModal.value = false;

    const courseId = editingCourseId.value;
    if (courseId && sessionDatesByCourseId.value) {
      const sessions = sessionDatesByCourseId.value[String(courseId)] || [];
      const sid = resolveSessionIdForSubstitute(sessions, exactDate, modalForm.value.start_time);
      if (sid) substituteForm.value.session_id = sid;
    }

    showSubstituteModal.value = true;
  };

  const submitSubstitute = async () => {
    if (!substituteForm.value.substitute_teacher_id) { alert('請選擇代課老師'); return; }
    if (!substituteForm.value.session_id) {
      alert('找不到該堂次 ClassSession，無法設定代課。\n（可能此日期尚未有 ClassSession 紀錄）');
      return;
    }

    const review = reviewExisting?.(substituteForm.value.student_id, substituteForm.value.session_id);
    substituteSubmitting.value = true;
    try {
      const session = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
      const token = session?.access_token || '';
      if (!token) { alert('請重新登入'); return; }

      const res = await trackedFetch(`/api/v1/class-sessions/${substituteForm.value.session_id}/substitute`, {
        method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
        body: JSON.stringify({
          substitute_teacher_id: Number(substituteForm.value.substitute_teacher_id),
          reason: substituteForm.value.reason || null,
          ...(substituteForm.value.new_date && substituteForm.value.new_start_time && substituteForm.value.new_end_time ? {
            new_date: substituteForm.value.new_date,
            new_start_time: substituteForm.value.new_start_time,
            new_end_time: substituteForm.value.new_end_time,
          } : {}),
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        if (await review?.(res.status, json, () => { showSubstituteModal.value = false; })) return;
        alert('代課設定失敗：' + (json.message || res.statusText));
        return;
      }
      showSubstituteModal.value = false;
      alert(json.message || '代課設定完成');
      await loadCourses();
    } catch (e) {
      alert('代課設定失敗：' + (e?.message || '請稍後再試'));
    } finally {
      substituteSubmitting.value = false;
    }
  };

  const substituteDisplay = computed(() => {
    const originalSlot = `${substituteForm.value.session_date} ${substituteForm.value.start_time}~${substituteForm.value.end_time}`;
    const targetSlot = substituteForm.value.new_date
      ? `${substituteForm.value.new_date} ${substituteForm.value.new_start_time}~${substituteForm.value.new_end_time}`
      : '';
    return {
      studentName: getStudentName(substituteForm.value.student_id),
      subjectLabel: getSubjectLabel(substituteForm.value.subject, substituteForm.value),
      sessionSlot: targetSlot ? `${originalSlot} → ${targetSlot}` : originalSlot,
    };
  });

  const featureSubstituteV2 = FEATURE_SUBSTITUTE_V2;
  const showSubstituteV2Modal = ref(false);
  const substituteV2PickerRef = ref(null);
  const toastRef = ref(null);
  const substituteV2Context = ref({});
  const substituteV2SessionId = ref(null);
  const substituteV2Submitting = ref(false);
  const showTeacherLeaveBatchModal = ref(false);
  const teacherLeavePrefill = ref(null); // { teacherId, dateStart, dateEnd } from the assistant; null when opened by hand

  const branchNameMap = computed(() => {
    const m = {};
    const bid = Number(branchId.value ?? branchId ?? 0);
    if (bid > 0) m[bid] = branchName?.value || `分校#${bid}`; // in-app #443: real name when the app knows it
    return m;
  });

  const openSubstituteV2Modal = (teacherId = null) => {
    const exactDate = modalForm.value.action_date || ymdInTaipei();
    const courseId = editingCourseId.value;
    let sessionId = null;
    let sessions = [];
    if (courseId && sessionDatesByCourseId.value) {
      sessions = sessionDatesByCourseId.value[String(courseId)] || [];
      sessionId = resolveSessionIdForSubstitute(sessions, exactDate, modalForm.value.start_time);
    }
    if (!sessionId) {
      alert('找不到該堂次 ClassSession，無法設定代課。\n（可能此日期尚未有 ClassSession 紀錄）');
      return;
    }
    substituteV2SessionId.value = sessionId;
    substituteV2Context.value = {
      // in-app #205 / #203: required for availability exclude_student_id
      student_id: Number(modalForm.value.student_id || 0) || null,
      student_name: getStudentName(modalForm.value.student_id),
      subject_id: modalForm.value.subject_id || null,
      subject_label: getSubjectLabel(modalForm.value.subject, modalForm.value, courseId),
      class_type: modalForm.value.class_type || '',
      session_date: exactDate,
      start_time: (modalForm.value.start_time || '').toString().slice(0, 5),
      end_time: (modalForm.value.end_time || '').toString().slice(0, 5),
      ...substituteTeacherIds(modalForm.value.occurrence_teacher_id, modalForm.value.teacher_id),
      substitute_notice: sessionRowById(sessions, sessionId)?.substituteNotice === true,
      original_teacher_name: teacherDisplayName(modalForm.value.teacher_id),
      session_campus_id: Number(branchId.value ?? branchId ?? 0) || null,
      prefill_substitute_teacher_id: teacherId,
    };
    showModal.value = false;
    showSubstituteV2Modal.value = true;
  };

  const onSubstituteV2Submit = async (submitPayload, ticket = null) => {
    if (substituteV2Submitting.value) return;
    const { substitute_teacher_id, reason, new_date, new_start_time, new_end_time } = submitPayload || {};
    const sessionId = ticket?.sessionId ?? substituteV2SessionId.value;
    const submitted = ticket?.context ?? substituteV2Context.value;
    const review = reviewExisting?.(submitted.student_id, sessionId);
    substituteV2Submitting.value = true;
    try {
      const ses = JSON.parse(localStorage.getItem('alltrue_session') || '{}');
      const tkn = ses?.access_token || '';
      if (ticket && !ticket.owns()) return;
      if (!tkn && ticket) return ticket.fail('請重新登入');
      if (!tkn) throw new Error('請重新登入');
      const body = {
        substitute_teacher_id: Number(substitute_teacher_id),
        reason: reason || null,
      };
      if (new_date && new_start_time && new_end_time) {
        body.new_date = new_date;
        body.new_start_time = new_start_time;
        body.new_end_time = new_end_time;
      }
      const res = await trackedFetch(`/api/v1/class-sessions/${sessionId}/substitute`, {
        method: 'POST', credentials: 'include',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${tkn}` },
        body: JSON.stringify(body),
      });
      const json = await res.json().catch(() => ({}));
      if (ticket && !ticket.owns()) return;
      if (!res.ok) {
        if (await review?.(res.status, json, () => { if (ticket) ticket.complete(); else showSubstituteV2Modal.value = false; })) return;
        if (ticket) return (res.status >= 500 || res.status === 408) ? ticket.accept(null) : ticket.fail(json.message || '請檢查時段和老師');
        if (res.status === 422 && json?.code === 'no_class_session') {
          substituteV2PickerRef.value?.setError?.(
            '此日期尚未建立課堂，請先在課程管理確認課堂日期，再重新指派代課。',
            'warning',
          );
        } else {
          const msg = json.message || res.statusText || '代課設定失敗';
          substituteV2PickerRef.value?.setError?.(msg);
        }
        throw new Error(json.message || res.statusText || '代課設定失敗');
      }
      if (ticket && !ticket.accept(json)) return;
      ticket?.complete();
      onCommitted?.(submitted, body);
      showSubstituteV2Modal.value = false;
      if (json.restored_teacher_id != null || json.subject_moved === true) {
        // #3780: a restore is not a new substitute -- confirm it, and offer no substitute-undo (it would 409).
        // #6530: neither is a shared-pool lesson that became the other subject's own lesson.
        toastRef.value?.show?.({
          title: json.message || '已回復正班老師',
          description: submitted.student_name || '',
          variant: 'success',
          durationMs: 5000,
        });
        await loadCourses();
        return;
      }
      const teacherName = json.substitute_teacher_name || teacherDisplayName(substitute_teacher_id);
      const uiSeconds = Number(json.undo_window_seconds);
      const durationMs = Number.isFinite(uiSeconds) && uiSeconds > 0 ? uiSeconds * 1000 : 5000;
      const isCombined = json.rescheduled === true || json.operation_type === 'substitute_with_reschedule';
      const effDate = json.session_date || submitted.session_date;
      const effStart = json.start_time || submitted.start_time;
      const effEnd = json.end_time || submitted.end_time;
      const studentName = submitted.student_name || '';
      const description = isCombined
        ? `${studentName ? `${studentName} · ` : ''}已調整至 ${effDate} ${effStart}~${effEnd}`
        : (studentName ? `${studentName} · ${effDate} ${effStart}` : '');
      toastRef.value?.show?.({
        title: isCombined ? `已指派 ${teacherName} 代課並調整時間` : `已指派 ${teacherName} 代課`,
        description,
        variant: 'success',
        durationMs,
        undoDescription: isCombined ? '代課與換時已撤銷，家長通知已作廢' : '代課已撤銷，家長通知已作廢',
        onUndo: substitutionUndo(sessionId, json.substitution_revision, () => loadCourses()),
      });
      await loadCourses();
    } catch (e) {
      if (ticket) return ticket.accept(null);
      substituteV2PickerRef.value?.setError?.(e?.message || '代課設定失敗');
    } finally {
      substituteV2Submitting.value = false;
    }
  };

  const openTeacherLeaveBatch = (prefill = null) => {
    teacherLeavePrefill.value = prefill;
    showTeacherLeaveBatchModal.value = true;
  };

  const onBatchSubstituteSubmitted = async (resp, saved, prefill) => {
    if (prefill) onCommitted?.(prefill, saved);
    const sum = resp?.summary || {};
    toastRef.value?.show?.({
      title: '批次代課完成',
      description: `成功 ${sum.success ?? 0} · 失敗 ${sum.fail ?? 0}${sum.cross_campus ? ` · 跨分校 ${sum.cross_campus}` : ''}`,
      variant: sum.fail ? 'info' : 'success',
      durationMs: 6000,
    });
    await loadCourses();
  };

  return {
    featureSubstituteV2,
    showSubstituteModal, substituteForm, substituteSubmitting, substituteDisplay,
    openSubstituteModal, openSubstituteFromDrag, submitSubstitute,
    showSubstituteV2Modal, substituteV2PickerRef, toastRef, substituteV2Context,
    substituteV2SessionId, substituteV2Submitting, branchNameMap,
    openSubstituteV2Modal, onSubstituteV2Submit, showTeacherLeaveBatchModal,
    openTeacherLeaveBatch, teacherLeavePrefill, onBatchSubstituteSubmitted,
  };
}
