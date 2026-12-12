import { computed, reactive, ref } from 'vue';

// Same list as SharedPackagePlanningService::GROUP_CLASS_TYPES: subjects sharing a slot use one package lesson.
const PKG_GROUP_CLASS_TYPES = new Set(['one_on_two', 'one_on_three', 'one_on_many', 'tutoring']);

/** Dates of a multi-subject package: click past days to record held lessons, future days to plan, or fill an AB draft. */
export function usePackageDatePainting({ pkgForm, toYmd, showPkgToast, pkgSubjectLabel }) {
  const pkgAlternatingMode = ref(false);
  const pkgQuickFill = reactive({
    start_date: toYmd(new Date()),
    pattern: 'alternating',
    count: 8,
  });

  const pkgCurrentMonth = ref(new Date(new Date().getFullYear(), new Date().getMonth(), 1));
  const pkgActiveSubjectIdx = ref(0);

  const pkgIsGroupClassType = computed(() => PKG_GROUP_CLASS_TYPES.has(pkgForm.class_type));

  function countPkgSlots(field) {
    if (!pkgIsGroupClassType.value) {
      return pkgForm.subjects.reduce((sum, s) => sum + (s[field]?.length || 0), 0);
    }
    const unique = new Set();
    pkgForm.subjects.forEach((s) => {
      const startTime = s.start_time || '16:00';
      for (const d of (s[field] || [])) {
        unique.add(`${d}|${startTime}`);
      }
    });
    return unique.size;
  }

  function pkgWouldAddSlot(field, ymd, startTime) {
    if (!pkgIsGroupClassType.value) return true;
    const targetKey = `${ymd}|${startTime || '16:00'}`;
    return !pkgForm.subjects.some((s) => {
      const t = s.start_time || '16:00';
      return (s[field] || []).some((d) => `${d}|${t}` === targetKey);
    });
  }

  const pkgManualSubjectIndices = computed(() => (
    pkgForm.payment_type === 'session'
      ? pkgForm.subjects.map((s, idx) => (s.fixed_schedule !== true ? idx : -1)).filter((idx) => idx >= 0)
      : []
  ));

  const pkgTotalConfirmedCount = computed(() => countPkgSlots('confirmed_dates'));

  const pkgTotalPlannedCount = computed(() => countPkgSlots('planned_dates'));

  const pkgAllocatedSlotCount = computed(() => pkgTotalConfirmedCount.value + pkgTotalPlannedCount.value);

  const pkgAllConfirmedMap = computed(() => {
    const map = {};
    pkgForm.subjects.forEach((s, idx) => {
      for (const d of (s.confirmed_dates || [])) {
        if (!map[d]) map[d] = [];
        map[d].push(idx);
      }
    });
    return map;
  });

  const pkgAllPlannedMap = computed(() => {
    const map = {};
    pkgForm.subjects.forEach((s, idx) => {
      for (const d of (s.planned_dates || [])) {
        if (!map[d]) map[d] = [];
        map[d].push(idx);
      }
    });
    return map;
  });

  const pkgCanPaintFuture = computed(() => {
    if (pkgForm.payment_type !== 'session') return false;
    const active = pkgForm.subjects[pkgActiveSubjectIdx.value];
    return Boolean(active && active.fixed_schedule !== true);
  });

  const pkgCalendarCells = computed(() => {
    const first = new Date(pkgCurrentMonth.value.getFullYear(), pkgCurrentMonth.value.getMonth(), 1);
    const firstWeekday = ((first.getDay() + 6) % 7);
    const start = new Date(first);
    start.setDate(first.getDate() - firstWeekday);
    const todayYmd = toYmd(new Date());
    const canFuture = pkgCanPaintFuture.value;
    const cells = [];
    for (let i = 0; i < 42; i++) {
      const d = new Date(start);
      d.setDate(start.getDate() + i);
      const ymd = toYmd(d);
      const inMonth = d.getMonth() === pkgCurrentMonth.value.getMonth();
      const isPast = ymd < todayYmd;
      const disabled = !isPast && !canFuture;
      const subjectIndices = pkgAllConfirmedMap.value[ymd] || [];
      const plannedIndices = pkgAllPlannedMap.value[ymd] || [];
      cells.push({ key: ymd, ymd, day: d.getDate(), inMonth, isPast, disabled, subjectIndices, plannedIndices });
    }
    return cells;
  });

  function shiftPkgMonth(delta) {
    const base = pkgCurrentMonth.value;
    pkgCurrentMonth.value = new Date(base.getFullYear(), base.getMonth() + delta, 1);
  }

  const pkgMonthLabel = computed(() => {
    const y = pkgCurrentMonth.value.getFullYear();
    const m = String(pkgCurrentMonth.value.getMonth() + 1).padStart(2, '0');
    return `${y}-${m}`;
  });

  function togglePkgAlternatingMode() {
    pkgAlternatingMode.value = !pkgAlternatingMode.value;
    if (pkgAlternatingMode.value && pkgManualSubjectIndices.value.length > 0
        && !pkgManualSubjectIndices.value.includes(pkgActiveSubjectIdx.value)) {
      pkgActiveSubjectIdx.value = pkgManualSubjectIndices.value[0];
    }
  }

  function advancePkgAlternatingSubject() {
    const pool = pkgManualSubjectIndices.value;
    if (!pkgAlternatingMode.value || pool.length < 2) return;
    const pos = pool.indexOf(pkgActiveSubjectIdx.value);
    pkgActiveSubjectIdx.value = pool[(pos + 1) % pool.length];
  }

  function onPkgDateClick(cell) {
    if (!cell?.ymd || cell.disabled) return;
    const idx = pkgActiveSubjectIdx.value;
    const subj = pkgForm.subjects[idx];
    if (!subj) return;
    if (cell.isPast) {
      const pos = subj.confirmed_dates.indexOf(cell.ymd);
      if (pos >= 0) {
        subj.confirmed_dates.splice(pos, 1);
        return;
      }
      const delta = pkgWouldAddSlot('confirmed_dates', cell.ymd, subj.start_time) ? 1 : 0;
      if (pkgAllocatedSlotCount.value + delta > pkgForm.total_sessions) {
        showPkgToast(`已補登與預排合計不可超過總堂數 ${pkgForm.total_sessions}`, 'error');
        return;
      }
      subj.confirmed_dates.push(cell.ymd);
      subj.confirmed_dates.sort();
      return;
    }
    if (!Array.isArray(subj.planned_dates)) subj.planned_dates = [];
    const existingPos = subj.planned_dates.indexOf(cell.ymd);
    if (existingPos >= 0) {
      subj.planned_dates.splice(existingPos, 1);
      return;
    }
    const delta = pkgWouldAddSlot('planned_dates', cell.ymd, subj.start_time) ? 1 : 0;
    if (pkgAllocatedSlotCount.value + delta > pkgForm.total_sessions) {
      showPkgToast(`已補登與預排合計不可超過總堂數 ${pkgForm.total_sessions}`, 'error');
      return;
    }
    subj.planned_dates.push(cell.ymd);
    subj.planned_dates.sort();
    advancePkgAlternatingSubject();
  }

  function pkgCalendarCellLabel(cell) {
    const formatSubjects = (indices) => indices.map((idx) => pkgSubjectLabel(pkgForm.subjects[idx]?.subject)).join('、');
    const parts = [cell.ymd];
    if (cell.subjectIndices.length) parts.push(`補登：${formatSubjects(cell.subjectIndices)}`);
    if (cell.plannedIndices.length) parts.push(`預排：${formatSubjects(cell.plannedIndices)}`);
    return parts.join('，');
  }

  function removePkgConfirmedDate(idx, dateIdx) {
    const subj = pkgForm.subjects[idx];
    if (!subj) return;
    subj.confirmed_dates.splice(dateIdx, 1);
  }

  function removePkgPlannedDate(idx, dateIdx) {
    const subj = pkgForm.subjects[idx];
    if (!subj || !Array.isArray(subj.planned_dates)) return;
    subj.planned_dates.splice(dateIdx, 1);
  }

  function clearPkgPlannedDates() {
    pkgForm.subjects.forEach((s) => { s.planned_dates = []; });
  }

  function applyPkgQuickDraft() {
    const manualIndices = pkgManualSubjectIndices.value;
    if (manualIndices.length === 0) return;
    const pattern = (pkgQuickFill.pattern === 'alternating' && manualIndices.length < 2) ? 'weekly' : pkgQuickFill.pattern;
    const activeIdx = manualIndices.includes(pkgActiveSubjectIdx.value) ? pkgActiveSubjectIdx.value : manualIndices[0];
    const todayYmd = toYmd(new Date());
    // Never before a chosen subject's start date; written back so staff see the date used.
    const startYmd = [pkgQuickFill.start_date || todayYmd,
      ...(pattern === 'alternating' ? manualIndices : [activeIdx]).map((i) => pkgForm.subjects[i].start_date || '')].sort().pop();
    if (startYmd < todayYmd) {
      showPkgToast('快捷鋪稿起日須為今日或未來日期', 'error');
      return;
    }
    const available = Math.max(0, Number(pkgForm.total_sessions || 0) - pkgAllocatedSlotCount.value);
    const count = Math.min(Math.max(1, Number(pkgQuickFill.count || 1)), available);
    if (count <= 0) {
      showPkgToast(`已達方案總堂數上限（${pkgForm.total_sessions} 堂），請先清空或調高總堂數`, 'error');
      return;
    }
    pkgQuickFill.start_date = startYmd;
    pkgQuickFill.pattern = pattern;
    const stepDays = pattern === 'biweekly' ? 14 : 7;
    const cursor = new Date(`${startYmd}T12:00:00`);
    let added = 0;
    let stepIdx = 0;
    const maxSteps = Math.max(count * 8, 64);
    while (added < count && stepIdx < maxSteps) {
      const ymd = toYmd(cursor);
      const targetIdx = pattern === 'alternating' ? manualIndices[stepIdx % manualIndices.length] : activeIdx;
      const target = pkgForm.subjects[targetIdx];
      if (!Array.isArray(target.planned_dates)) target.planned_dates = [];
      const occupiedInAlternating = pattern === 'alternating'
        && manualIndices.some((mi) => (pkgForm.subjects[mi]?.planned_dates || []).includes(ymd));
      if (!occupiedInAlternating && !target.planned_dates.includes(ymd)) {
        target.planned_dates.push(ymd);
        target.planned_dates.sort();
        added++;
      }
      stepIdx++;
      cursor.setDate(cursor.getDate() + stepDays);
    }
    pkgCurrentMonth.value = new Date(`${startYmd.slice(0, 7)}-01T12:00:00`);
  }

  function removePkgSubject(idx) {
    pkgForm.subjects.splice(idx, 1);
    if (pkgActiveSubjectIdx.value > idx || pkgActiveSubjectIdx.value >= pkgForm.subjects.length) {
      pkgActiveSubjectIdx.value = Math.max(0, pkgActiveSubjectIdx.value - 1);
    }
  }

  function resetPkgPainting() {
    pkgActiveSubjectIdx.value = 0;
    pkgAlternatingMode.value = false;
    Object.assign(pkgQuickFill, { start_date: toYmd(new Date()), pattern: 'alternating', count: 8 });
  }

  return {
    pkgActiveSubjectIdx, pkgAlternatingMode, pkgQuickFill, pkgManualSubjectIndices, pkgTotalConfirmedCount,
    pkgTotalPlannedCount, pkgAllocatedSlotCount, pkgCalendarCells, pkgMonthLabel, shiftPkgMonth, togglePkgAlternatingMode,
    onPkgDateClick, pkgCalendarCellLabel, removePkgConfirmedDate, removePkgPlannedDate, clearPkgPlannedDates, applyPkgQuickDraft,
    removePkgSubject, resetPkgPainting,
  };
}
