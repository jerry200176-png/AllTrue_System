import { onBeforeUnmount, reactive, ref, watch } from 'vue';
import { getParentDashboard } from '../api';

export const recordsPerPage = 10;

// A scoped dashboard may still name the same primary child. Its enrollment
// set and read-only status must agree before reusing pages or local drafts.
function sameRoster(a, b) {
  if (!a?.student?.id || a.student.id !== b?.student?.id) return false;
  const members = data => (data.enrollments || [])
    .map(row => `${row.student_id}/${row.campus_id}`).sort().join(',');
  return a.student.campus_id === b.student.campus_id
    && a.identity_group_id === b.identity_group_id
    && a.active_scope === b.active_scope
    && a.cross_campus_access === b.cross_campus_access
    && members(a) === members(b);
}

export function useParentLearningPages({ token, dashboard, appliedCampusScope, switchingCampus, switchingStudent }) {
  const allLearningRecords = ref([]);
  const expandedRecords = reactive(new Set());
  const lrSubjectFilter = ref('');
  const lrHasMore = ref(false);
  const lrTotal = ref(0);
  const lrLoading = ref(false);
  const lrError = ref('');
  let page = 1;
  let generation = 0;

  function invalidate() {
    generation++;
    lrLoading.value = false;
  }

  // Returning to the same school/child is a new visit. A stale finally
  // must not enable a second click while that visit is fetching page two.
  watch([switchingCampus, switchingStudent], invalidate, { flush: 'sync' });
  onBeforeUnmount(invalidate);

  function applyDashboard(data, scope, reset = true) {
    // A schedule refresh is not a request to replace the learning tab.
    if (!reset && appliedCampusScope.value === scope && sameRoster(dashboard.value, data)) return;
    invalidate();
    page = 1;
    allLearningRecords.value = [...(data?.learning_records || [])];
    lrHasMore.value = !!data?.learning_records_meta?.has_more;
    lrTotal.value = data?.learning_records_meta?.total || 0;
    lrSubjectFilter.value = '';
    lrError.value = '';
    expandedRecords.clear();
  }

  const current = () => !!token.value && !!dashboard.value && !switchingCampus.value && !switchingStudent.value;
  const captureVisit = () => {
    const visit = generation;
    return () => visit === generation && current();
  };

  async function loadMoreRecords() {
    if (!current() || lrLoading.value || !lrHasMore.value) return false;
    const isCurrent = captureVisit();
    const scope = appliedCampusScope.value;
    const nextPage = page + 1;
    lrLoading.value = true;
    lrError.value = '';
    try {
      const data = await getParentDashboard(token.value, {
        lrPage: nextPage, lrPerPage: recordsPerPage,
        scope: scope === 'all' ? 'all' : 'campus',
        campusId: scope === 'all' ? null : scope,
      });
      if (!isCurrent()) return false;
      const meta = data?.learning_records_meta;
      if (!sameRoster(dashboard.value, data) || meta?.page !== nextPage || meta.per_page !== recordsPerPage
          || typeof meta.has_more !== 'boolean' || !Number.isSafeInteger(meta.total) || meta.total < 0
          || !Array.isArray(data.learning_records) || data.learning_records.length > recordsPerPage
          || (meta.has_more && !data.learning_records.length)) {
        lrError.value = '無法確認這一頁的評量，請重試載入。';
        return false;
      }
      allLearningRecords.value.push(...data.learning_records);
      lrHasMore.value = !!meta.has_more;
      lrTotal.value = meta.total || 0;
      page = nextPage;
      return true;
    } catch {
      if (isCurrent()) lrError.value = '更多學習紀錄暫時無法載入，請稍後重試';
      return false;
    } finally {
      if (isCurrent()) lrLoading.value = false;
    }
  }

  return {
    allLearningRecords, expandedRecords, lrSubjectFilter, lrHasMore, lrTotal, lrLoading, lrError,
    applyDashboard, loadMoreRecords, captureVisit,
  };
}
