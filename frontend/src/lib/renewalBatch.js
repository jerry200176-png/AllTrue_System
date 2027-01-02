import { formatDuplicatePurchaseHint } from './studentClassDisplay.js';
import { addMinutesToTime } from './learningRecordDate.js';
import { dayLabel } from './calendarFormat.js';

/** 有 day_time_slots 時每段一行（與課程管理「時段」一致） */
export const scheduleDisplayLines = (course) => {
  const slots = Array.isArray(course?.day_time_slots) ? course.day_time_slots : [];
  const globalMinutes = Math.round((Number(course?.duration_hours) || 2) * 60);
  if (!slots.length) return [];
  const normalized = slots
    .map((slot) => ({
      day: Number(slot?.day || 0),
      start: String(slot?.start_time || '').slice(0, 5),
      minutes: Number(slot?.duration_minutes) || Math.round(Number(slot?.duration_hours || 0) * 60) || globalMinutes,
    }))
    .filter((slot) => slot.day >= 1 && slot.day <= 7 && slot.start)
    .sort((a, b) => a.day - b.day || a.start.localeCompare(b.start));
  if (!normalized.length) return [];
  const allSameDur = new Set(normalized.map((slot) => slot.minutes)).size <= 1;
  return normalized.map((slot) => {
    const end = addMinutesToTime(slot.start, slot.minutes) || course?.end_time || '';
    const durSuffix = allSameDur ? '' : ` ${slot.minutes} 分鐘`;
    return `${dayLabel(slot.day)} ${slot.start}~${end}${durSuffix}`;
  });
};

// The original lesson slots belong to the old contract. Only explicit edits are submitted.
export function renewalAssignment(course, branchId) {
  const days = course.days_of_week?.length ? course.days_of_week : [course.day_of_week].filter(Boolean);
  const slots = course.day_time_slots?.length ? course.day_time_slots : days.map(day => ({ day, start_time: course.start_time }));
  return {
    original_slots: course.scheduling_policy === 'manual_occurrence' ? [] : slots.map(slot => ({
      day: Number(slot.day), start_time: String(slot.start_time || '').slice(0, 5),
      duration_minutes: Number(slot.duration_minutes) || Math.round(60 * Number(slot.duration_hours || course.duration_hours || 0)) || Number(course.SessionDuration) || null,
    })),
    day_time_slots: null,
    replacement: null,
    original_teacher_id: Number(course.teacher_id ?? course.TeacherID),
    original_teacher: course.teacher_name || '',
    // branch_id is the room's campus, which may differ even when the student is taught at home (#5855).
    teaching_campus_id: Number(course.teaching_campus_id || course.student_campus_id || course.student?.CampusID || branchId) || null,
    student_id: Number(course.student_id ?? course.StudentID),
  };
}

export function renewalTimeError(slots) {
  return slots?.some(slot => !slot.day || !slot.start_time || !Number.isInteger(slot.duration_minutes)
    || slot.duration_minutes < 30 || slot.duration_minutes > 480)
    ? '請選擇每個時段的星期、開始時間及課長（30 到 480 分鐘）。' : '';
}

const invalidPreview = '無法核對新批次，請重新預覽。';
const invalidReceipt = '未能核對新批次結果。請先重新整理課程，確認是否已建立。';

function matchesSelection(preview, scope) {
  const source = preview?.source_course;
  return preview?.mode === 'purchase_batch' && source?.id === scope.courseId
    && source.student_id === scope.studentId && source.billing_campus_id === scope.branchId && source.schedule_mode === 'count';
}

function unresolved(recheck) {
  return Object.assign(new Error('尚未核對建立結果，請先查詢，勿重複送出。'), { recheck });
}

export async function submitRenewalBatch({ course, body, token, replacement, request, ask, owns, scope }) {
  if (scope && (scope.courseId !== Number(course.id) || scope.studentId !== Number(course.student_id)
    || !Number.isSafeInteger(scope.branchId) || scope.branchId < 1)) throw new Error(invalidPreview);
  const base = '/api/v1/student-classes/' + course.id;
  const teacherId = Number(replacement?.id || course.teacher_id || course.TeacherID || 0);
  const payload = { ...body, ...(replacement || scope ? { teacher_id: teacherId } : {}) };
  const mode = 'purchase_batch';
  const recheck = async () => {
    const fresh = await post('renewal-preview', { ...payload, mode }, invalidPreview);
    if (!matchesSelection(fresh, scope)) throw new Error(invalidPreview);
    const found = fresh.blockers?.find(b => b.code === 'possible_duplicate_batch')?.duplicate_course_id;
    return Number.isSafeInteger(found) && found > 0
      ? '找到可能相同的批次 #' + found + '，請至課程管理核對，勿再次建立。'
      : '目前尚未找到可確認的批次，請先至課程管理核對。此操作沒有再送出續課。';
  };
  const post = async (action, data, failure) => {
    const confirming = scope && action === 'renewal-confirm';
    let res, json;
    try {
      res = await request(base + '/' + action, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(data),
        ...(scope && !confirming ? { signal: scope.signal } : {}),
      }, token);
      json = await res.json();
    } catch {
      if (confirming) throw unresolved(recheck);
      throw new Error(failure);
    }
    if (!res.ok) {
      if (confirming && ![400, 401, 403, 404, 409, 422, 429].includes(res.status)) throw unresolved(recheck);
      const message = Object.values(json?.errors || {}).flat().join(' ') || json?.blockers?.[0]?.message
        || json?.message || failure;
      const duplicate = json?.duplicate_course?.id || json?.blockers?.some(b => b.code === 'possible_duplicate_batch');
      const hint = duplicate ? formatDuplicatePurchaseHint({ subject: course.subject_name || course.subject || '' }) : '';
      throw new Error(message + hint);
    }
    return json;
  };
  if (!owns()) return;
  let result;
  if (!scope && !replacement && !body.day_time_slots) {
    result = await post('purchase-batch', { ...body, mode: 'new_purchase' }, invalidReceipt);
  } else {
    if (scope && (!Number.isSafeInteger(teacherId) || teacherId < 1)) throw new Error('請先指定上課老師。');
    const preview = await post('renewal-preview', { ...payload, mode }, invalidPreview);
    if (!owns()) return;
    const { preview_id, state_hash, proposed_course: proposed, schedule, billing } = preview || {};
    if (scope) {
      if (!matchesSelection(preview, scope)) throw new Error(invalidPreview);
      if (preview.blockers?.length) throw new Error(preview.blockers[0]?.message || invalidPreview);
    }
    const slotLines = scheduleDisplayLines(schedule);
    if (!slotLines.length || slotLines.length !== schedule.day_time_slots.length
      || !preview_id || !state_hash || preview.mode !== mode || !['ok', 'warning'].includes(preview.severity)
      || Number(preview.source_course?.id) !== Number(course.id) || proposed?.teacher_id !== teacherId
      || proposed.sessions !== body.sessions || !Number.isInteger(schedule.created_sessions)
      || schedule.created_sessions <= 0 || schedule.created_sessions > body.sessions || !schedule.first_session_date || !schedule.last_session_date
      || !Number.isFinite(billing?.amount_due) || billing.amount_due !== proposed.charge) throw new Error(invalidPreview);
    const accepted = await ask({
      title: scope ? [scope.progress, course.student_name, course.subject_name || course.subject].join(' · ') : '核對新批次',
      message: [
        [course.student_name, course.subject_name || course.subject, replacement?.name || course.teacher_name || '沿用原老師'].filter(Boolean).join(' · '),
        schedule.first_session_date + ' ～ ' + schedule.last_session_date,
        ...slotLines,
        ...(schedule.created_sessions < body.sessions
          ? ['購買 ' + body.sessions + ' 堂，已排 ' + schedule.created_sessions + ' 堂，待排 ' + (body.sessions - schedule.created_sessions) + ' 堂'] : []),
        body.sessions + ' 堂，應收 ' + billing.amount_due.toLocaleString('zh-TW') + ' 元',
        ...((preview.warnings || []).map(w => w.message)),
      ].join('\n'),
      confirmLabel: '建立新批次',
    });
    if (!accepted || !owns()) return;
    result = await post('renewal-confirm', { mode, preview_id, state_hash, payload }, invalidReceipt);
    const next = result?.new_course;
    if ((scope && result?.source_course?.id !== scope.courseId) || !result?.receipt_id || result.preview_id !== preview_id || result.mode !== mode || next?.teacher_id !== teacherId
      || next?.created_sessions !== schedule.created_sessions || next?.charge !== billing.amount_due || next?.first_session_date !== schedule.first_session_date || next?.last_session_date !== schedule.last_session_date) {
      throw scope ? unresolved(recheck) : new Error(invalidReceipt);
    }
  }
  const next = result?.new_course;
  if (!Number.isInteger(next?.id) || next.id <= 0 || next.id === Number(course.id)
    || next.paid !== 0 || next.session_count !== body.sessions || !Number.isInteger(next.created_sessions)
    || next.created_sessions < 0 || next.created_sessions > next.session_count) throw scope ? unresolved(recheck) : new Error(invalidReceipt);
  return next;
}
