import { nextTick, onScopeDispose, watch } from 'vue';
import { findAttendanceLessons } from '../lib/findAttendanceLessons.js';

/**
 * #6468: 「王小明 今天 到了」 from the home-page assistant, on the 點名 page. Once today's list is here, show that lesson alone
 * with the status chosen; the director still presses the button. `action` is { branchId, sessionId, studentName, startTime,
 * status, isCurrent, report }, read once: the page is new on every visit. A lesson that is no longer on the list is only
 * searched for, so the page itself shows that it is marked or gone. Nothing is saved here.
 * Call `saved(sessionId, status)` when a mark is saved: `report` hears confirmed, changed, cancelled or not_opened.
 */
export function useAttendanceSentence({ action, branchId, pendingSessions, pendingLoading, pendingLoadError, findToday, todayQuery, setStatus }) {
  if (!action) return { saved() {} };
  let placed = false;
  let over = false; // saved, or never opened: a save may still answer after the page is gone
  const end = (outcome) => {
    if (over) return;
    over = outcome !== 'cancelled';
    action.report?.(outcome);
  };
  const stop = watch(pendingLoading, (loading) => {
    if (loading) return;
    const mine = action.isCurrent() && Number(branchId()) === action.branchId;
    const row = mine && pendingSessions.value.find(({ class_session_id: id }) => id === action.sessionId);
    if (mine && !row && pendingLoadError.value) return; // not read: 「重新載入」 is on the page, so wait for it
    stop();
    if (!mine) return end('not_opened');
    const words = `${action.studentName} ${action.startTime}`;
    findToday.value = true;
    // A name like 「小明 2」 reads as a time in the search box: then the start time alone.
    todayQuery.value = row && !findAttendanceLessons([row], words).length ? action.startTime : words;
    void nextTick(() => { // on a phone the list starts below the fold
      const list = document.querySelector('[data-guide="attendance-pending-list"]');
      list?.focus({ preventScroll: true });
      list?.scrollIntoView?.({ block: 'start' });
    });
    if (!row) return end('not_opened');
    setStatus(row.class_session_id, action.status);
    placed = true;
  });
  onScopeDispose(() => end(placed ? 'cancelled' : 'not_opened'));
  return {
    saved(sessionId, status) {
      if (placed && sessionId === action.sessionId) end(status === action.status ? 'confirmed' : 'changed');
    },
  };
}
