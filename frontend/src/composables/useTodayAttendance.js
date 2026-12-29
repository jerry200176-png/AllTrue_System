import { computed, nextTick, ref } from 'vue';
import { findAttendanceLessons } from '../lib/findAttendanceLessons';
import { useSelection } from './useSelection';

// Per page instance. No search or unsent choice is saved outside this scope.
export function useTodayAttendance(pendingSessions, reviewSessions, sessionStatusRows) {
  // Only explicit choices appear as pressed. The submit handler applies its own default.
  const pendingMarkStatus = ref({});
  function setStatus(sessionId, status) {
    pendingMarkStatus.value = { ...pendingMarkStatus.value, [sessionId]: status };
  }

  const findToday = ref(false);
  const findTodayButton = ref(null);
  const findTodayField = ref(null);
  const todayQuery = ref('');
  const searchingToday = computed(() => !!todayQuery.value.trim());
  const visiblePending = computed(() => findAttendanceLessons(pendingSessions.value, todayQuery.value));
  const visibleReview = computed(() => findAttendanceLessons(reviewSessions.value, todayQuery.value));
  const visibleMarked = computed(() => findAttendanceLessons(sessionStatusRows.value, todayQuery.value));
  const matchesToday = computed(() => visiblePending.value.length + visibleReview.value.length + visibleMarked.value.length);

  async function toggleTodaySearch() {
    findToday.value = !findToday.value;
    todayQuery.value = '';
    await nextTick();
    (findToday.value ? findTodayField : findTodayButton).value?.$el?.focus();
  }

  // Batch actions must never submit a hidden student. Dropped selections are not restored on clear.
  function canMarkPresent(row) {
    return (pendingMarkStatus.value[row.class_session_id] ?? 'present') === 'present';
  }
  const selection = useSelection(visiblePending, { key: 'class_session_id', canSelect: canMarkPresent });

  function retainChoices(pending) {
    const ids = new Set(pending.map(row => String(row.class_session_id)));
    pendingMarkStatus.value = Object.fromEntries(Object.entries(pendingMarkStatus.value).filter(([id]) => ids.has(id)));
  }

  function resetChoices() {
    findToday.value = false;
    todayQuery.value = '';
    pendingMarkStatus.value = {};
    selection.clear();
  }

  return {
    todayQuery, findToday, findTodayButton, findTodayField, searchingToday, toggleTodaySearch,
    visiblePending, visibleReview, visibleMarked, matchesToday, pendingMarkStatus, setStatus,
    canMarkPresent, selection, retainChoices, resetChoices,
  };
}
