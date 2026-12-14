/**
 * 從教學工作台「補填提醒」深連結進入「課表與評量」時，決定查該堂課次要用哪個分校 ID。
 *
 * 補填提醒會「跨分校」列出「已到班但尚未填評量」的課次
 * （TeacherHomePage.fetchOverdueLearning，逐一掃 teacherBranchIds）。
 * 點入後 LearningRecordsPage 以分校查 class-sessions 開啟填寫 modal；但分校切換
 * （localStorage.app_branch → props.branchId）可能尚未生效，若硬用 props.branchId 查，
 * 跨分校的課次會查無 → 提醒看得到、點進去卻填不到。(#54 / #82)
 *
 * 深連結事件本身已帶 targetBranchId（goFillRecord emit 的 branchId），優先用它查，
 * 沒有才退回目前分校；這讓填寫頁與提醒落在同一個分校範圍。
 *
 * @param {Object} args
 * @param {number|string|null} [args.targetBranchId] 深連結事件帶入的目標分校
 * @param {number|string|null} [args.currentBranchId] 目前頁面 props.branchId
 * @returns {number|null} 查詢要用的分校 ID（> 0），兩者皆無則 null
 */
export function resolveDeepLinkBranchId({ targetBranchId, currentBranchId } = {}) {
  const target = Number(targetBranchId);
  if (Number.isFinite(target) && target > 0) return target;
  const current = Number(currentBranchId);
  if (Number.isFinite(current) && current > 0) return current;
  return null;
}

/**
 * 剛儲存的評量是否落在「近 N 天」預設視窗之外，需自動解除視窗才看得到。
 *
 * 評量列表預設只顯示近 90 天，較舊記錄收在「查看全部歷史」。老師若替較舊的課次補填評量，
 * 存檔後重新抓清單時該筆會被視窗濾掉 → 造成「我剛新增，列表卻看不到」的困惑（in-app #105）。
 * 存檔後若日期早於視窗起點，呼叫端應解除視窗，讓剛新增的那筆穩定顯示。
 *
 * @param {Object} args
 * @param {string} [args.savedDate]  剛存評量的上課日期（YYYY-MM-DD）
 * @param {string} [args.windowStart] 目前套用的視窗起點（YYYY-MM-DD）；未套用視窗時為空字串
 * @returns {boolean} true = 需解除預設視窗
 */
export function shouldLiftDefaultWindowForDate({ savedDate, windowStart } = {}) {
  const date = String(savedDate || '').slice(0, 10);
  const start = String(windowStart || '').slice(0, 10);
  // 未套用視窗（start 空）或無有效日期時無需解除。日期皆 YYYY-MM-DD，可直接字串比較。
  if (!start || !date || date.length !== 10) return false;
  return date < start;
}

/**
 * 主任／老師從「家長留言」CTA 導進評量頁時，要套用的篩選狀態。
 *
 * 問題（in-app #138，與 #54/#105 同類）：CTA 計數來自 server，但評量列表預設用
 * 「待審分頁 + 近 90 天視窗」會把較舊留言藏掉。
 *
 * PRD 2026-07-28：預設切到 authoritative「尚未回覆」(awaiting_reply)，並進家長留言 inbox mode。
 *
 * @param {Object} args
 * @param {boolean} [args.isTeacher]
 * @returns {{ feedbackFilter:'awaiting_reply', reviewTab:'all', teacherFilterTab:'all', onlyUnfilled:false, liftWindow:true, pageMode:'parent_messages' }}
 */
export function feedbackFocusState({ isTeacher = false } = {}) {
  return {
    feedbackFilter: 'awaiting_reply',
    reviewTab: 'all',
    teacherFilterTab: 'all',
    onlyUnfilled: false,
    liftWindow: true,
    pageMode: 'parent_messages',
    isTeacher: Boolean(isTeacher),
  };
}

/**
 * 老師／主任在「評量待辦／學習評量表」點選「新留言／有留言／尚未回覆」篩選時，
 * 家長留言只會出現在已核准的評量上；若停留在「待審核」或預設 90 天視窗，交集恆為 0（#6346）。
 * 自動放寬狀態與視窗至全部，並收起老師課表區塊，讓留言立即顯現。
 */
export function feedbackFilterTransition(feedbackMode, { isTeacher = false } = {}) {
  if (['has', 'unread', 'awaiting_reply'].includes(feedbackMode)) {
    return {
      widenToAll: true,
      reviewTab: 'all',
      teacherFilterTab: 'all',
      teacherPriorityFilter: 'all',
      onlyUnfilled: false,
      liftWindow: true,
      hideTeacherSchedule: Boolean(isTeacher),
    };
  }
  return {
    widenToAll: false,
    hideTeacherSchedule: false,
  };
}
