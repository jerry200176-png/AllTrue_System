import { ref, computed, watch, onUnmounted } from 'vue';
import { usePageLifetime } from './usePageLifetime';
import { authedFetch, getAccessToken } from '../lib/authedFetch';
import { buildEditTeacherOptions } from '../lib/courseTeacherOptions.js';

export const CAMPUS_PARTNERS_UPDATED_EVENT = 'campus-partners-updated';

function usePartnerFetch() {
  const page = usePageLifetime();
  return async (url, init = {}) => {
    const token = await getAccessToken();
    if (!page.active || !token) return null;
    const res = await authedFetch(url, init, token);
    if (!page.active || res?.status !== 401) return res;
    const refreshed = await getAccessToken();
    if (!page.active || !refreshed) return res;
    return authedFetch(url, init, refreshed);
  };
}

export function notifyCampusPartnersUpdated() {
  if (typeof window !== 'undefined' && typeof window.dispatchEvent === 'function') {
    window.dispatchEvent(new CustomEvent(CAMPUS_PARTNERS_UPDATED_EVENT));
  }
}

/**
 * Loads partner campuses for the active billing branch from GET /api/v1/campuses.
 * Clears immediately when branchId changes to prevent cross-branch leakage, but
 * preserves current options during same-branch background refreshes (no flicker).
 */
export function usePartnerCampuses(getBranchId, { fetchFn = usePartnerFetch(), enabled = null } = {}) {
  const partnerCampuses = ref([]);
  const currentBranchName = ref('');
  let reqSeq = 0;
  let loadedBranchKey = null;

  const loadPartnerCampuses = async () => {
    const reqId = ++reqSeq;
    if (typeof enabled === 'function' && !enabled()) {
      loadedBranchKey = null;
      partnerCampuses.value = [];
      currentBranchName.value = '';
      return;
    }
    const rawBranchId = typeof getBranchId === 'function' ? getBranchId() : getBranchId?.value;
    const branchNum = Number(rawBranchId);
    const branchKey = Number.isFinite(branchNum) && branchNum > 0 ? String(branchNum) : null;

    if (!branchKey) {
      loadedBranchKey = null;
      partnerCampuses.value = [];
      currentBranchName.value = '';
      return;
    }

    const branchChanged = loadedBranchKey !== branchKey;
    if (branchChanged) {
      loadedBranchKey = branchKey;
      partnerCampuses.value = [];
      currentBranchName.value = '';
    }

    try {
      const res = await fetchFn('/api/v1/campuses', { headers: { Accept: 'application/json' } });
      if (!res?.ok || reqId !== reqSeq) return;
      const rows = await res.json().catch(() => []);
      if (reqId !== reqSeq) return;
      const match = (Array.isArray(rows) ? rows : []).find((r) => Number(r.id) === branchNum);
      currentBranchName.value = match?.name || '';
      partnerCampuses.value = Array.isArray(match?.partner_campuses)
        ? match.partner_campuses.map((p) => ({ id: Number(p.id), name: String(p.name || `分校 #${p.id}`) }))
        : [];
    } catch {
      if (reqId === reqSeq && branchChanged) {
        partnerCampuses.value = [];
        currentBranchName.value = '';
      }
    }
  };

  const onPartnersUpdated = () => {
    void loadPartnerCampuses();
  };

  if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
    window.addEventListener(CAMPUS_PARTNERS_UPDATED_EVENT, onPartnersUpdated);
    onUnmounted(() => {
      window.removeEventListener(CAMPUS_PARTNERS_UPDATED_EVENT, onPartnersUpdated);
    });
  }

  return {
    partnerCampuses,
    currentBranchName,
    loadPartnerCampuses,
  };
}

/**
 * Shared partner-campus options + teacher/room picker loader for CourseEditForm.
 * Keeps edit-open state intact; clears incompatible room_id/teacher_id only when
 * the user switches teaching_campus_id within the same open course and the fetch succeeds.
 */
export function useTeachingCampusEditPickers({
  getBranchId,
  form,
  isOpen,
  editingId,
  editingCourseRaw,
  partnerCampuses,
  currentBranchName,
  baseTeachers,
  baseRooms,
  fetchFn = usePartnerFetch(),
}) {
  const partnerEditTeachers = ref([]);
  const partnerEditRooms = ref([]);
  const partnerEditLoading = ref(false);
  let partnerPickerReqId = 0;

  const editTeachingCampusOptions = computed(() => {
    const currentTc = form.value?.teaching_campus_id ? Number(form.value.teaching_campus_id) : null;
    if (partnerCampuses.value.length === 0 && !currentTc) return [];
    const opts = [{ id: null, name: `${currentBranchName.value || '原報名分校'}（原分校）` }];
    partnerCampuses.value.forEach((p) => opts.push({ id: p.id, name: p.name }));
    if (currentTc && !opts.some((o) => Number(o.id) === currentTc)) {
      opts.push({ id: currentTc, name: `分校 #${currentTc}（已解除合作）` });
    }
    return opts;
  });

  const editRoomOptions = computed(() => (form.value?.teaching_campus_id ? partnerEditRooms.value : baseRooms.value));
  const editTeacherOptions = computed(() => {
    const source = form.value?.teaching_campus_id ? partnerEditTeachers.value : baseTeachers.value;
    const keepCourseFallback = String(form.value?.teaching_campus_id ?? '') === String(form.value?.original_teaching_campus_id ?? '');
    return buildEditTeacherOptions(source, keepCourseFallback ? editingCourseRaw.value : null);
  });

  watch(
    () => [
      form.value?.teaching_campus_id ?? null,
      form.value?.student_id ?? null,
      typeof isOpen === 'function' ? isOpen() : Boolean(isOpen?.value),
      editingId.value ?? null,
    ],
    async ([tcId, studentId, open, curEditingId], [prevTcId, , prevOpen, prevEditingId] = []) => {
      const reqId = ++partnerPickerReqId;
      const numericTc = tcId ? Number(tcId) : null;
      const rawBranchId = typeof getBranchId === 'function' ? getBranchId() : getBranchId?.value;
      const userSwitchedCampus = prevOpen === true
        && prevEditingId != null
        && prevEditingId === curEditingId
        && String(prevTcId ?? '') !== String(tcId ?? '');

      if (!open || !numericTc || numericTc === Number(rawBranchId) || !studentId) {
        partnerEditTeachers.value = [];
        partnerEditRooms.value = [];
        partnerEditLoading.value = false;
        if (userSwitchedCampus && open && !numericTc && form.value) {
          const patch = {};
          if (form.value.room_id && !baseRooms.value.some((r) => Number(r.id) === Number(form.value.room_id))) {
            patch.room_id = null;
          }
          if (form.value.teacher_id && !baseTeachers.value.some((t) => Number(t.id) === Number(form.value.teacher_id))) {
            patch.teacher_id = '';
          }
          if (Object.keys(patch).length > 0) form.value = { ...form.value, ...patch };
        }
        return;
      }

      partnerEditLoading.value = true;
      try {
        const qs = `teaching_campus_id=${numericTc}&student_id=${Number(studentId)}`;
        const [tRes, rRes] = await Promise.all([
          fetchFn(`/api/v1/teachers?${qs}`, { headers: { Accept: 'application/json' } }),
          fetchFn(`/api/v1/rooms?${qs}`, { headers: { Accept: 'application/json' } }),
        ]);
        if (reqId !== partnerPickerReqId) return;
        const tList = tRes?.ok ? await tRes.json().catch(() => []) : [];
        const rList = rRes?.ok ? await rRes.json().catch(() => []) : [];
        if (reqId !== partnerPickerReqId) return;
        partnerEditTeachers.value = (Array.isArray(tList) ? tList : []).map((t) => ({
          id: t.id,
          username: t.name || t.username || `老師 #${t.id}`,
        }));
        partnerEditRooms.value = Array.isArray(rList) ? rList : [];
        if (userSwitchedCampus && form.value) {
          const patch = {};
          if (rRes?.ok && form.value.room_id && !partnerEditRooms.value.some((r) => Number(r.id) === Number(form.value.room_id))) {
            patch.room_id = null;
          }
          if (tRes?.ok && form.value.teacher_id && !partnerEditTeachers.value.some((t) => Number(t.id) === Number(form.value.teacher_id))) {
            patch.teacher_id = '';
          }
          if (Object.keys(patch).length > 0) form.value = { ...form.value, ...patch };
        }
      } catch {
        if (reqId === partnerPickerReqId) {
          partnerEditTeachers.value = [];
          partnerEditRooms.value = [];
        }
      } finally {
        if (reqId === partnerPickerReqId) partnerEditLoading.value = false;
      }
    },
  );

  return {
    editTeachingCampusOptions,
    editRoomOptions,
    editTeacherOptions,
    partnerEditLoading,
  };
}
