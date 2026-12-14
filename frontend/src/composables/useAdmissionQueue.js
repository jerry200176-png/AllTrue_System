import { computed, onBeforeUnmount, ref } from 'vue';
import { getAdmissionInquiry, getAdmissionInquiries } from '../api';
import { ymdInTaipei } from '../lib/sessionDates.js';

export function admissionDay(value) {
  if (!value) return '';
  if (/^\d{4}-\d\d-\d\d$/.test(value)) return value;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '' : ymdInTaipei(date);
}

export function openInquiry(row) {
  return !['enrolled', 'lost'].includes(row.status);
}

function validDay(day) {
  if (typeof day !== 'string' || !/^\d{4}-\d\d-\d\d$/.test(day)) return false;
  const midnight = new Date(day + 'T00:00:00+08:00');
  return !Number.isNaN(midnight.getTime()) && ymdInTaipei(midnight) === day;
}

// Only trust a filtered list when the server confirms the same selection and cutoff.
// An old server may ignore an unknown query parameter and return the full first page.
function matchesWork(row, work, through) {
  if (!Number.isSafeInteger(row.id) || row.id <= 0
    || !['new', 'contacted', 'trial_scheduled', 'trial_completed'].includes(row.status)) return false;
  if (work === 'unclaimed') return row.owner_id === null;
  if (typeof row.follow_up_at !== 'string') return false;
  const date = admissionDay(row.follow_up_at);
  return validDay(date) && date <= through;
}

function checkedWorkPage(result, work, target, stage) {
  if ((result.work_filter ?? '') !== work) return false;
  if (!work && result.follow_up_through == null) return true;
  if (!validDay(result.follow_up_through) || !Number.isSafeInteger(result.total) || result.total < 0) return false;
  if (![result.summary?.due, result.summary?.unclaimed].every(n => Number.isSafeInteger(n) && n >= 0)) return false;
  if (!work) return Math.max(result.summary.due, result.summary.unclaimed) <= result.total;
  return result.total === result.summary[work]
    && Number.isSafeInteger(result.per_page) && result.per_page >= 1 && result.per_page <= 50
    && result.last_page === Math.max(1, Math.ceil(result.total / result.per_page))
    && Number.isSafeInteger(result.current_page) && result.current_page > 0 && result.current_page === Math.min(result.last_page, target)
    && new Set(result.data.map(row => row.id)).size === result.data.length
    && result.data.length === Math.min(result.per_page, result.total - (result.current_page - 1) * result.per_page)
    && result.data.every(row => (!stage || row.status === stage) && matchesWork(row, work, result.follow_up_through));
}

export function useAdmissionQueue(props, errorMessage) {
  const inquiries = ref([]), selectedId = ref(null), detail = ref(null);
  const loading = ref(false), loadingDetail = ref(false), loaded = ref(false);
  const statusFilter = ref(''), page = ref(1), lastPage = ref(1), total = ref(0);
  const summary = ref(null);
  const workFilter = ref(''), followUpThrough = ref('');
  const canFilterWork = computed(() => validDay(followUpThrough.value));
  let listRequest = 0, detailRequest = 0;

  // Older responses do not include totals for the whole queue. A single page
  // still supports the original counts. Weekly figures require server evidence.
  const active = computed(() => inquiries.value.filter(openInquiry));
  const unclaimedCount = computed(() => summary.value?.unclaimed
    ?? (lastPage.value === 1 ? active.value.filter(i => !i.owner_id).length : null));
  const urgentCount = computed(() => {
    if (summary.value?.due != null) return summary.value.due;
    if (lastPage.value !== 1) return null;
    const today = ymdInTaipei();
    return active.value.filter(i => {
      const day = admissionDay(i.follow_up_at);
      return day && day <= today;
    }).length;
  });

  function resetQueue() {
    listRequest++;
    detailRequest++;
    selectedId.value = detail.value = summary.value = null;
    loaded.value = loading.value = loadingDetail.value = false;
    followUpThrough.value = '';
    inquiries.value = [];
    page.value = lastPage.value = 1;
    total.value = 0;
  }
  onBeforeUnmount(resetQueue);

  async function loadQueue(target = page.value) {
    const previous = selectedId.value;
    resetQueue();
    if (!props.token || !props.branchId) return;
    const sequence = listRequest;
    const work = workFilter.value;
    loading.value = true;
    errorMessage.value = '';
    try {
      let result = await getAdmissionInquiries(props.token, props.branchId, statusFilter.value || undefined, target, work);
      if (sequence !== listRequest) return;
      // An older server leaves the last page empty if a follow-up moved its only row.
      if (!work && result.last_page > 0 && result.last_page < target && result.data?.length === 0) {
        result = await getAdmissionInquiries(props.token, props.branchId, statusFilter.value || undefined, result.last_page);
        if (sequence !== listRequest) return;
      }
      if (!Array.isArray(result.data) || result.data.some(i => Number(i.campus_id) !== Number(props.branchId))) {
        throw new Error('無法核對這間分校的詢問，請重新整理。');
      }
      if (!checkedWorkPage(result, work, target, statusFilter.value)) throw new Error('無法核對待辦篩選，請重新整理或查看全部詢問。');
      followUpThrough.value = result.follow_up_through || '';
      inquiries.value = result.data;
      page.value = result.current_page ?? 1;
      lastPage.value = result.last_page ?? 1;
      total.value = result.total ?? result.data.length;
      summary.value = result.summary ?? null;
      loaded.value = true;
      const first = result.data.find(i => i.id === previous) ?? result.data[0];
      if (first) await selectInquiry(first.id);
    } catch (err) {
      if (sequence === listRequest) errorMessage.value = err.message || '詢問載入失敗，請重新整理。';
    } finally {
      if (sequence === listRequest) loading.value = false;
    }
  }

  async function selectInquiry(id) {
    const sequence = ++detailRequest;
    selectedId.value = id;
    detail.value = null;
    loadingDetail.value = true;
    errorMessage.value = '';
    try {
      const row = await getAdmissionInquiry(props.token, id);
      if (sequence !== detailRequest) return;
      if (Number(row.id) !== Number(id) || Number(row.campus_id) !== Number(props.branchId)) {
        throw new Error('無法核對這筆詢問，請重新整理。');
      }
      if (workFilter.value && ((statusFilter.value && row.status !== statusFilter.value)
        || !matchesWork(row, workFilter.value, followUpThrough.value))) {
        throw new Error('這筆詢問的待辦條件已變更，請重新整理。');
      }
      detail.value = row;
    } catch (err) {
      if (sequence === detailRequest) errorMessage.value = err.message || '無法載入詢問內容，請重新整理。';
    } finally {
      if (sequence === detailRequest) loadingDetail.value = false;
    }
  }

  return {
    inquiries, selectedId, detail, loaded, loading, loadingDetail, page, lastPage, total,
    statusFilter, workFilter, canFilterWork, followUpThrough, summary, unclaimedCount, urgentCount, loadQueue, selectInquiry,
  };
}
