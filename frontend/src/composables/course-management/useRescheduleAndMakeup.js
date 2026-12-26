import { ymdInTaipei } from '@/lib/sessionDates.js';
import { ref, computed, watch } from 'vue';
import { getSubjectLabel } from '../../lib/constants';
import { trackAdoptionEvent } from '../../lib/adoptionTelemetry';
import { askConfirm } from '../useConfirmDialog';
import { commitReschedule } from '../../lib/rescheduleApi';
import {
  formatRescheduleSuccessMessage,
  rescheduleReceipt,
  formatRescheduleFailure,
} from '../../lib/scheduleDisplay';
import { isEffectiveSession } from '../../lib/sessionOccurrenceFilter';
import { trackedFetch } from '../../lib/loadingBar';

export function useRescheduleAndMakeup({
  supabase,
  branchId,
  computeEndTime,
  normalizeTo30Min,
  dayOfWeekFromDate,
  classSessionsByCourse,
  sessions,
  ensureCompletedSessionDatesLoaded,
  loadCourses,
  getCapacityForClassType,
}) {
  const showRescheduleModal = ref(false);
  const rescheduleSubmitting = ref(false);
  const rescheduleError = ref('');
  const rescheduleCourse = ref(null);
  const rescheduleForm = ref({
    student_id: '', student_name: '', subject: '', teacher_id: '', class_type: 'one_on_one',
    duration_hours: 2, course_id: null,
    original_date: '', original_day: 1, original_start: '', original_end: '',
    new_date: '', new_start: '16:00',
  });

  const rescheduleSessionOptions = computed(() => {
    const c = rescheduleCourse.value;
    if (!c) return [];
    const cid = String(c?.id ?? '');
    const rows = classSessionsByCourse.value[cid];
    if (Array.isArray(rows) && rows.length > 0) {
      const options = [];
      rows.forEach((row, idx) => {
        if (!isEffectiveSession(row)) return;
        const status = String(row?.status || '').toLowerCase();
        if (['completed', 'attended', 'late', 'excused', 'absent', 'leave', 'leave_adjusted'].includes(status)) return;
        const date = String(row?.session_date || row?.date || '').slice(0, 10);
        if (!date) return;
        const startTime = String(row?.start_time || row?.startTime || '').slice(0, 5);
        options.push({
          date,
          index: idx + 1,
          session_id: row?.id || null,
          start_time: startTime || null,
          label: startTime ? `${date} ${startTime}` : date,
        });
      });
      return options;
    }
    const list = sessions(c);
    return list.map((date, i) => ({ date, index: i + 1, session_id: null, start_time: null, label: date }));
  });

  async function openReschedule(c) {
    await ensureCompletedSessionDatesLoaded(c);
    const list = sessions(c);
    if (!list || list.length === 0) {
      alert('此課程無可調課堂次（請確認開課日與排課設定）。');
      return;
    }
    rescheduleError.value = '';
    rescheduleCourse.value = c;
    const first = list[0];
    rescheduleForm.value = {
      student_id: c.student_id,
      student_name: c.student_name || '—',
      subject: c.subject,
      teacher_id: c.teacher_id || null,
      class_type: c.class_type || 'one_on_one',
      duration_hours: c.duration_hours ?? 2,
      course_id: c.id,
      original_date: first,
      original_day: dayOfWeekFromDate(first),
      original_start: c.start_time || '16:00',
      original_end: c.end_time || computeEndTime(c.start_time || '16:00', c.duration_hours ?? 2),
      new_date: '',
      new_start: normalizeTo30Min(c.start_time || '16:00'),
    };
    showRescheduleModal.value = true;
  }

  watch(() => rescheduleForm.value.original_date, (date) => {
    if (!date) return;
    rescheduleForm.value.original_day = dayOfWeekFromDate(date);
  });

  function onRescheduleNewStartChange() {
    rescheduleError.value = '';
  }

  async function submitReschedule() {
    const form = rescheduleForm.value;
    if (!form.new_date || rescheduleSubmitting.value) return;
    const bid = Number(typeof branchId === 'object' ? branchId.value : branchId) || 0;
    if (!bid) {
      rescheduleError.value = '請先選擇分校';
      return;
    }
    const newEnd = computeEndTime(form.new_start, form.duration_hours);
    rescheduleError.value = '';
    rescheduleSubmitting.value = true;

    try {
      const { data: { session: sess } } = await supabase.auth.getSession();
      const token = sess?.access_token;
      if (!token) {
        rescheduleError.value = '請重新登入後再試';
        return;
      }

      const result = await commitReschedule({
        token,
        payload: {
          student_class_id: form.course_id,
          old_date: form.original_date,
          old_start_time: form.original_start,
          new_date: form.new_date,
          start_time: normalizeTo30Min(form.new_start),
          end_time: newEnd,
          subject: form.subject || null,
        },
      });

      showRescheduleModal.value = false;
      rescheduleCourse.value = null;
      alert(rescheduleReceipt(formatRescheduleSuccessMessage({
        studentName: form.student_name,
        subject: getSubjectLabel(form.subject) || form.subject,
        originalDate: form.original_date,
        originalStart: form.original_start,
        originalEnd: form.original_end,
        newDate: form.new_date,
        newStart: normalizeTo30Min(form.new_start),
        newEnd,
      }), result));
      trackAdoptionEvent('flow_submitted', bid, { flow: 'reschedule', source: 'course-modal-atomic' });
      await loadCourses();
    } catch (error) {
      rescheduleError.value = formatRescheduleFailure(error);
    } finally {
      rescheduleSubmitting.value = false;
    }
  }

  // Makeup slots
  const showMakeupSlotsModal = ref(false);
  const makeupLoading = ref(false);
  const makeupDateRange = ref(30);
  const availableMakeupSlots = ref([]);

  function timeToSlotIndex(timeStr) {
    const [h, m] = (timeStr || '00:00').split(':').map(Number);
    return h * 2 + Math.floor((m || 0) / 30);
  }
  function slotIndexToTime(idx) {
    const h = Math.floor(idx / 2);
    const m = (idx % 2) * 30;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
  }

  const makeupSlotsGrouped = computed(() => {
    const map = {};
    for (const s of availableMakeupSlots.value) {
      if (!map[s.date]) map[s.date] = { date: s.date, day_of_week: s.day_of_week, slots: [] };
      map[s.date].slots.push(s);
    }
    return Object.values(map).sort((a, b) => a.date.localeCompare(b.date));
  });

  async function fetchMakeupSlots() {
    const form = rescheduleForm.value;
    if (!form.teacher_id) { alert('此課程未指定老師，無法查詢空檔'); return; }
    const bid = Number(typeof branchId === 'object' ? branchId.value : branchId) || 0;
    if (!bid) { alert('請先選擇分校'); return; }

    makeupLoading.value = true;
    showMakeupSlotsModal.value = true;
    availableMakeupSlots.value = [];

    const startDate = ymdInTaipei(new Date(Date.now() + 86400000));
    const endDate = ymdInTaipei(new Date(Date.now() + makeupDateRange.value * 86400000));

    let teacherCourses = [];
    let schedExceptions = [];

    try {
      const { data: { session: sess } } = await supabase.auth.getSession();
      const token = sess?.access_token;
      if (token) {
        const [cRes, sRes] = await Promise.all([
          trackedFetch(`/api/v1/student-classes?${new URLSearchParams({ branch_id: String(bid), teacher_id: String(form.teacher_id), per_page: '1000' })}`, {
            credentials: 'include', headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
          }),
          // Pull by branch (not teacher_id) then filter by teacher course ids.
          // Some leave rows may have null/mismatched teacher_id depending on write path,
          // but student_course_id remains authoritative for occupancy release.
          trackedFetch(`/api/v1/schedules?${new URLSearchParams({ branch_id: String(bid), per_page: '5000' })}`, {
            credentials: 'include', headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
          }),
        ]);
        if (cRes.ok) { const j = await cRes.json(); const a = Array.isArray(j) ? j : (j?.data ?? []); teacherCourses = Array.isArray(a) ? a : []; }
        if (sRes.ok) { const j = await sRes.json(); const a = Array.isArray(j) ? j : (j?.data ?? []); schedExceptions = Array.isArray(a) ? a : []; }
      }
    } catch (_) {}

    if (teacherCourses.length === 0) {
      const { data } = await supabase.from('student-classes').select('*').eq('branch_id', bid).eq('teacher_id', form.teacher_id);
      teacherCourses = data || [];
    }
    if (schedExceptions.length === 0) {
      const { data } = await supabase.from('schedules').select('*').eq('branch_id', bid);
      schedExceptions = data || [];
    }

    const teacherCourseIds = new Set(
      (teacherCourses || [])
        .map((c) => String(c?.id || ''))
        .filter(Boolean)
    );
    schedExceptions = (schedExceptions || []).filter((ex) => teacherCourseIds.has(String(ex?.student_course_id || '')));

    const leaveSet = new Set();
    const reschFromSet = new Set();
    const reschToList = [];
    for (const ex of schedExceptions) {
      const d = ex.schedule_date ? String(ex.schedule_date).slice(0, 10) : '';
      const cid = String(ex.student_course_id || '');
      // #3914: a leave marker with a time frees only that lesson's slot (a date can hold two lessons of one course)
      if (ex.status === 'leave' || ex.status === 'leave_adjusted' || ex.status === 'excused') leaveSet.add(ex.start_time ? `${cid}_${d}_${String(ex.start_time).slice(0, 5)}` : `${cid}_${d}`);
      else if (ex.status === 'rescheduled') reschFromSet.add(`${cid}_${d}`);
      else if (ex.status === 'scheduled' && ex.original_schedule_id) reschToList.push(ex);
    }

    const maxStudentsPerSlot = getCapacityForClassType(form.class_type || 'one_on_one');
    const occMap = {};
    const slotStudentsMap = {};

    function markOcc(date, st, et, studentName) {
      if (!st || !et) return;
      if (!occMap[date]) occMap[date] = {};
      if (!slotStudentsMap[date]) slotStudentsMap[date] = {};
      const s = timeToSlotIndex(st), e = timeToSlotIndex(et);
      for (let i = s; i < e; i++) {
        occMap[date][i] = (occMap[date][i] || 0) + 1;
        if (studentName) {
          if (!slotStudentsMap[date][i]) slotStudentsMap[date][i] = [];
          slotStudentsMap[date][i].push(studentName);
        }
      }
    }

    const dEnd = new Date(endDate + 'T12:00:00');
    let cursor = new Date(startDate + 'T12:00:00');
    while (cursor <= dEnd) {
      // eslint-disable-next-line no-restricted-syntax -- cursor is a noon-anchored calendar-day walker, not "now"
      const ymd = cursor.toISOString().slice(0, 10);
      const dow = cursor.getDay() === 0 ? 7 : cursor.getDay();
      for (const c of teacherCourses) {
        const cDays = Array.isArray(c.days_of_week) && c.days_of_week.length
          ? c.days_of_week.map(Number) : (c.day_of_week ? [Number(c.day_of_week)] : []);
        if (!cDays.includes(dow)) continue;
        const cid = String(c.id || '');
        const st = c.start_time || '16:00';
        if (leaveSet.has(`${cid}_${ymd}`) || leaveSet.has(`${cid}_${ymd}_${String(st).slice(0, 5)}`) || reschFromSet.has(`${cid}_${ymd}`)) continue;
        const fcd = c.first_class_date ? String(c.first_class_date).slice(0, 10) : null;
        if (fcd && ymd < fcd) continue;
        markOcc(ymd, st, c.end_time || computeEndTime(st, c.duration_hours || 2), c.student_name || '');
      }
      cursor.setDate(cursor.getDate() + 1);
    }

    for (const ex of reschToList) {
      const d = ex.schedule_date ? String(ex.schedule_date).slice(0, 10) : '';
      if (d >= startDate && d <= endDate) markOcc(d, ex.start_time, ex.end_time, ex.student_name || '');
    }

    const durSlots = Math.ceil((form.duration_hours || 2) * 2);
    const tStart = timeToSlotIndex('09:00');
    const tEnd = timeToSlotIndex('21:00');
    const result = [];

    cursor = new Date(startDate + 'T12:00:00');
    while (cursor <= dEnd) {
      // eslint-disable-next-line no-restricted-syntax -- cursor is a noon-anchored calendar-day walker, not "now"
      const ymd = cursor.toISOString().slice(0, 10);
      const dow = cursor.getDay() === 0 ? 7 : cursor.getDay();
      const occ = occMap[ymd] || {};
      const stuMap = slotStudentsMap[ymd] || {};
      for (let i = tStart; i <= tEnd - durSlots; i++) {
        let available = true;
        let maxOcc = 0;
        for (let j = 0; j < durSlots; j++) {
          const cnt = occ[i + j] || 0;
          if (cnt >= maxStudentsPerSlot) { available = false; break; }
          if (cnt > maxOcc) maxOcc = cnt;
        }
        if (available) {
          const studentsSet = new Set();
          for (let j = 0; j < durSlots; j++) {
            for (const name of (stuMap[i + j] || [])) { if (name) studentsSet.add(name); }
          }
          result.push({
            date: ymd, start_time: slotIndexToTime(i), end_time: slotIndexToTime(i + durSlots),
            day_of_week: dow, currentStudentCount: maxOcc, capacity: maxStudentsPerSlot,
            existingStudents: [...studentsSet],
          });
        }
      }
      cursor.setDate(cursor.getDate() + 1);
    }

    availableMakeupSlots.value = result;
    makeupLoading.value = false;
  }

  function selectMakeupSlot(slot) {
    rescheduleForm.value.new_date = slot.date;
    rescheduleForm.value.new_start = slot.start_time;
    showMakeupSlotsModal.value = false;
  }


  // ── Cancel makeup schedule (issue #527) ──────────────────────────────
  const pendingMakeupsByCourse = ref({});

  async function fetchPendingMakeups(course) {
    if (!course?.id) return;
    try {
      const { data: { session } } = await supabase.auth.getSession();
      if (!session?.access_token) return;
      const res = await trackedFetch(
        `/api/v1/schedules?student_course_id=${course.id}&type=extra&status=scheduled&per_page=all`,
        { headers: { Authorization: `Bearer ${session.access_token}` } }
      );
      if (!res.ok) return;
      const data = await res.json();
      const schedules = Array.isArray(data) ? data : (data.data ?? []);
      const pendingMakeups = schedules.filter((s) => s?.type === 'extra' && s?.status === 'scheduled');
      pendingMakeupsByCourse.value = { ...pendingMakeupsByCourse.value, [course.id]: pendingMakeups };
    } catch { /* non-critical */ }
  }

  async function cancelMakeupSchedule(schedule, course) {
    const dateLabel = `${schedule.schedule_date} ${(schedule.start_time || '').slice(0, 5)}`.trim();
    if (!await askConfirm({ title: `取消 ${dateLabel} 的補課？`, message: '取消後仍可在堂次記錄中查閱，不會退還原請假堂次。', confirmLabel: '取消這堂補課', danger: true })) return;
    try {
      const { data: { session } } = await supabase.auth.getSession();
      const res = await trackedFetch(`/api/v1/schedules/${schedule.id}/cancel-makeup`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${session?.access_token}` },
      });
      if (!res.ok) {
        const err = await res.json().catch(() => ({}));
        alert(err.error || '取消補課失敗，請重試。');
        return;
      }
      const cur = pendingMakeupsByCourse.value[course.id] ?? [];
      pendingMakeupsByCourse.value = {
        ...pendingMakeupsByCourse.value,
        [course.id]: cur.filter(s => s.id !== schedule.id),
      };
      await loadCourses();
    } catch (e) {
      alert('取消補課失敗：' + (e?.message || '請稍後再試'));
    }
  }

  return {
    showRescheduleModal,
    rescheduleCourse,
    rescheduleForm,
    rescheduleSessionOptions,
    rescheduleSubmitting,
    rescheduleError,
    openReschedule,
    onRescheduleNewStartChange,
    submitReschedule,
    showMakeupSlotsModal,
    makeupLoading,
    makeupDateRange,
    availableMakeupSlots,
    makeupSlotsGrouped,
    fetchMakeupSlots,
    selectMakeupSlot,
    pendingMakeupsByCourse,
    fetchPendingMakeups,
    cancelMakeupSchedule,
  };
}
