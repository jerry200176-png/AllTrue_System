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

export async function submitRenewalBatch({ course, body, token, replacement, request, ask, owns }) {
  const base = '/api/v1/student-classes/' + course.id;
  const post = async (action, data, failure) => {
    let res, json;
    try {
      res = await request(base + '/' + action, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(data),
      }, token);
      json = await res.json();
    } catch {
      throw new Error(failure);
    }
    if (!res.ok) {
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
  if (!replacement && !body.day_time_slots) {
    result = await post('purchase-batch', { ...body, mode: 'new_purchase' }, invalidReceipt);
  } else {
    const payload = { ...body, ...(replacement ? { teacher_id: replacement.id } : {}) };
    const mode = 'purchase_batch';
    const preview = await post('renewal-preview', { ...payload, mode }, invalidPreview);
    if (!owns()) return;
    const { preview_id, state_hash, proposed_course: proposed, schedule, billing } = preview || {};
    const teacherId = Number(replacement?.id || course.teacher_id || course.TeacherID || 0);
    const slotLines = scheduleDisplayLines(schedule);
    if (!slotLines.length || slotLines.length !== schedule.day_time_slots.length
      || !preview_id || !state_hash || preview.mode !== mode || !['ok', 'warning'].includes(preview.severity)
      || Number(preview.source_course?.id) !== Number(course.id) || proposed?.teacher_id !== teacherId
      || proposed.sessions !== body.sessions || !Number.isInteger(schedule.created_sessions)
      || schedule.created_sessions <= 0 || schedule.created_sessions > body.sessions || !schedule.first_session_date || !schedule.last_session_date
      || !Number.isFinite(billing?.amount_due) || billing.amount_due !== proposed.charge) throw new Error(invalidPreview);
    const accepted = await ask({
      title: '核對新批次',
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
    if (!result?.receipt_id || result.preview_id !== preview_id || result.mode !== mode || next?.teacher_id !== teacherId
      || next?.created_sessions !== schedule.created_sessions || next?.charge !== billing.amount_due || next?.first_session_date !== schedule.first_session_date || next?.last_session_date !== schedule.last_session_date) {
      throw new Error(invalidReceipt);
    }
  }
  const next = result?.new_course;
  if (!Number.isInteger(next?.id) || next.id <= 0 || next.id === Number(course.id)
    || next.paid !== 0 || next.session_count !== body.sessions || !Number.isInteger(next.created_sessions)
    || next.created_sessions < 0 || next.created_sessions > next.session_count) throw new Error(invalidReceipt);
  return next;
}
