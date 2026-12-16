import { computed, onBeforeUnmount, ref } from 'vue';
import { isMakeupTime } from '../lib/makeupTime';
import { authedFetchRetry401 } from '../lib/authedFetch';

const root = '/api/v1/leave-cases';
const validCase = (row) => Number.isInteger(row?.id) && row.id > 0 && row.status === 'teacher_pending';
// Only the visible editor can update suggestions. A second visit to the same case
// is a new request, even if the first one was still decoding its response.
function useLeaveRead() {
  const loading = ref(false);
  let active;
  function cancel() {
    active?.abort();
    active = null;
    loading.value = false;
  }
  async function load(url, accept) {
    cancel();
    const controller = new AbortController();
    active = controller;
    loading.value = true;
    const timer = setTimeout(() => controller.abort(), 20_000);
    let data;
    let status;
    try {
      const res = await authedFetchRetry401(url, { headers: { Accept: 'application/json' }, signal: controller.signal });
      status = res.status;
      if (res.ok) data = (await res.json()).data;
    } catch {
      // A failed read has no data. Only an explicit [] means no work or no openings.
    } finally {
      clearTimeout(timer);
    }
    if (active !== controller) return;
    active = null;
    loading.value = false;
    accept(controller.signal.aborted ? undefined : data, status);
  }

  onBeforeUnmount(cancel);
  return { loading, load, cancel };
}

export function useTeacherLeaveCases() {
  const pending = useLeaveRead();
  const suggestions = useLeaveRead();
  const cases = ref([]);
  const pendingError = ref('');
  const suggestionError = ref(false);
  const visibleCases = computed(() => pendingError.value ? [] : cases.value);

  function cancelRead() {
    if (suggestions.loading.value) suggestionError.value = true;
    suggestions.cancel();
  }

  function requireRefresh(message) {
    cancelRead();
    pendingError.value = message;
  }

  function loadPending() {
    if (pending.loading.value) return;
    return pending.load(root + '/pending', (data) => {
      if (!Array.isArray(data) || !data.every(validCase) || new Set(data.map((item) => item.id)).size !== data.length) {
        requireRefresh('請假待辦載入失敗');
        return;
      }
      cases.value = data;
      pendingError.value = '';
    });
  }

  function loadSuggestions(id, apply) {
    suggestionError.value = false;
    return suggestions.load(`${root}/${id}/suggested-slots`, (data, status) => {
      if ([401, 403, 404, 409, 422].includes(status)) {
        requireRefresh('這筆請假目前無法處理。');
        apply(null);
        return;
      }
      const slots = data?.suggested_slots;
      suggestionError.value = !Array.isArray(slots) || !slots.every(isMakeupTime);
      apply(suggestionError.value ? [] : slots);
    });
  }

  return {
    cases, visibleCases, pendingError, suggestionError, requireRefresh, loadPending, loadSuggestions,
    loadingPending: pending.loading, loadingSuggestions: suggestions.loading, cancelRead,
  };
}
