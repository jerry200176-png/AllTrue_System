export const DASHBOARD_TASK_SEVERITY_ORDER = Object.freeze({
  critical: 0,
  danger: 0,
  warning: 1,
  info: 2,
  neutral: 3,
});

export const DAY_STATUS_LABELS = Object.freeze({
  scheduled: '待到班', attended: '已到班', completed: '已下課', projected: '預排待核對',
  rescheduled: '已改期', leave_requested: '請假申請中', leave: '請假', leave_adjusted: '請假(順延)',
  excused: '請假', absent: '缺席', late: '遲到', suspended: '停課',
  trial: '試聽有到', trial_absent: '試聽未到', tutoring_attend: '輔導有到', tutoring_absent: '輔導未到', duty: '值班',
});
const validClock = value => typeof value === 'string' && /^([01]\d|2[0-3]):[0-5]\d$/.test(value);

// A server without the read model must never look like a successful empty day.
export function directorDayRows(payload, branch, date) {
  if (payload?.api_kind !== 'director_today' || payload.completeness !== 'full'
      || payload.branch_id !== branch || payload.date !== date || !Array.isArray(payload.data)) {
    throw new Error('Incomplete director day');
  }
  const keys = new Set();
  return payload.data.map(row => {
    const projected = row?.status === 'projected';
    const canNeedSignIn = ['scheduled', 'completed', 'attended', 'absent'].includes(row?.status);
    if (!Number.isSafeInteger(row?.student_class_id) || row.student_class_id <= 0
        || (projected ? row.id !== null : !Number.isSafeInteger(row.id) || row.id <= 0)
        || typeof row.status !== 'string' || !Object.hasOwn(DAY_STATUS_LABELS, row.status)
        || (Object.hasOwn(row, 'ended_unmarked') && (typeof row.ended_unmarked !== 'boolean' || (row.ended_unmarked && !canNeedSignIn)))
        || !validClock(row.start_time) || !validClock(row.end_time)) {
      throw new Error('Invalid director lesson');
    }
    const key = projected ? 'preview-' + row.student_class_id + '-' + row.start_time : 'lesson-' + row.id;
    if (keys.has(key)) throw new Error('Repeated director lesson');
    keys.add(key);
    // Older servers know the course status but cannot attest to a live sign-in after class.
    return { ...row, key, needsSignInCheck: canNeedSignIn && row.status !== 'scheduled' && !Object.hasOwn(row, 'ended_unmarked') };
  });
}

// Match DirectorDay. Ended lessons missing a live sign-in are part of pending, not an extra bucket.
export function directorDayTotals(rows) {
  let pending = 0, endedUnmarked = 0, preview = 0, requested = 0, moved = 0, suspended = 0;
  for (const row of rows) {
    if (row.ended_unmarked) endedUnmarked++;
    if (row.ended_unmarked || row.status === 'scheduled') pending++;
    else if (row.status === 'projected') preview++;
    else if (row.status === 'leave_requested') requested++;
    else if (row.status === 'rescheduled') moved++;
    else if (row.status === 'suspended') suspended++;
  }
  const rollCallTotal = rows.length - preview - requested - moved - suspended;
  return { pending, endedUnmarked, preview, requested, moved, suspended, rollCallTotal, settled: rollCallTotal - pending };
}

export function directorTaskCount(value) {
  if (!Number.isSafeInteger(value) || value < 0) throw new Error('Missing dashboard count');
  return value;
}

export function directorDecisionCenter(payload) {
  // Some campuses have no score. A malformed score is never a perfect one.
  if (payload?.data === null) return null;
  const dc = payload?.data?.decision_center;
  if (!Number.isFinite(dc?.score) || !Number.isFinite(dc?.max)
      || dc.score < 0 || dc.score > dc.max || dc.max <= 0
      || !Array.isArray(dc.decisions) || dc.decisions.some(item => !item?.key)) {
    throw new Error('Incomplete decision center');
  }
  directorTaskCount(dc.critical_count);
  directorTaskCount(dc.warning_count);
  return dc;
}

export function directorEvaluations(payload) {
  const items = payload?.data;
  if (!Array.isArray(items)) throw new Error('Missing evaluation queue');
  const total = payload.total === undefined ? items.length : directorTaskCount(payload.total);
  if (total < items.length || (total > 0 && !items.length)) throw new Error('Inconsistent evaluation count');
  // A full page on a server without a total is not enough for a trend.
  return { items, total, complete: payload.total === undefined ? items.length < 100 : total === items.length };
}

const numericCount = (value) => Math.max(0, Number(value || 0));

const task = ({
  id,
  type,
  severity = 'info',
  title,
  summary,
  count = 0,
  owner = '主任',
  dueAt = '今日',
  actionLabel,
  target,
  source = 'dashboard',
  sourceItem = null,
}) => ({
  id,
  type,
  severity,
  title,
  summary,
  count: numericCount(count),
  owner,
  dueAt,
  actionLabel,
  target,
  source,
  sourceItem,
});

export function sortDirectorDashboardTasks(tasks = []) {
  return tasks
    .filter(Boolean)
    .slice()
    .sort((a, b) => (
      (DASHBOARD_TASK_SEVERITY_ORDER[a.severity] ?? 9) - (DASHBOARD_TASK_SEVERITY_ORDER[b.severity] ?? 9)
      || (String(a.dueAt || '').localeCompare(String(b.dueAt || '')))
      || (String(a.owner || '').localeCompare(String(b.owner || '')))
      || (String(a.id || '').localeCompare(String(b.id || '')))
    ));
}

export function buildDirectorDashboardTasks({
  pendingAttendanceCount = 0,
  needsSignInCheck = false,
  lowBalanceCount = 0,
  paymentLabel = '筆待留意',
  pendingMakeupCount = 0,
  exceptionWorkflowCount = 0,
  pendingEvaluationsCount = 0,
  unreadFeedbackCount = 0,
  scheduleDiscrepancyCount = 0,
  duplicateReviewCount = 0,
  bindingRequestCount = 0,
  inboxCount = 0,
  adoptionTasks = [],
} = {}) {
  const tasks = [];
  if (numericCount(pendingAttendanceCount)) {
    tasks.push(task({
      id: 'attendance', type: 'attendance', severity: 'critical',
      title: '今天待點名', summary: `還有 ${numericCount(pendingAttendanceCount)} 堂課需要確認到班狀態。`,
      count: pendingAttendanceCount, actionLabel: '前往點名', target: { page: 'attendance' },
    }));
  }
  if (needsSignInCheck && !numericCount(pendingAttendanceCount) && !numericCount(pendingMakeupCount)) {
    tasks.push(task({
      id: 'makeup', type: 'makeup', severity: 'warning',
      title: '核對待補點名', summary: '只有課表註記，請到點名頁確認是否仍有待補登的課程。',
      actionLabel: '查看點名', target: { page: 'attendance' },
    }));
  }
  if (numericCount(exceptionWorkflowCount)) {
    tasks.push(task({
      id: 'parent-leave', type: 'parent-leave', severity: 'critical',
      title: '家長請假待主任處理', summary: '先安排補課或核准請假，處理結果會回到家長端。',
      count: exceptionWorkflowCount, actionLabel: '開始處理', target: { section: 'exception-workflows' },
    }));
  }
  if (numericCount(lowBalanceCount)) {
    tasks.push(task({
      id: 'tuition', type: 'tuition', severity: 'warning',
      title: '繳費與續課提醒', summary: `${paymentLabel}需要主任跟進，避免影響後續上課。`,
      count: lowBalanceCount, actionLabel: '前往催繳', target: { page: 'tuition-collect' },
    }));
  }
  if (numericCount(pendingMakeupCount)) {
    tasks.push(task({
      id: 'makeup', type: 'makeup', severity: 'warning',
      title: '待補點名（含前 7 天）', summary: '已下課仍缺點名紀錄，可能與今天待點名的堂次重疊。',
      count: pendingMakeupCount, actionLabel: '補點名', target: { page: 'attendance' },
    }));
  }
  if (numericCount(scheduleDiscrepancyCount)) {
    tasks.push(task({
      id: 'schedule-discrepancy', type: 'schedule-discrepancy', severity: 'warning',
      title: '課表回報待確認', summary: '老師回報的課表差異需要主任判斷並留下處理結果。',
      count: scheduleDiscrepancyCount, actionLabel: '查看回報', target: { page: 'schedule-discrepancy' },
    }));
  }
  if (numericCount(bindingRequestCount)) {
    tasks.push(task({
      id: 'binding-requests', type: 'binding-requests', severity: 'warning',
      title: '家長綁定待審核', summary: '家長送出了 LINE 綁定申請，核准後才看得到孩子的資料。',
      count: bindingRequestCount, actionLabel: '前往審核', target: { page: 'binding-management' },
    }));
  }
  if (numericCount(duplicateReviewCount)) {
    tasks.push(task({
      id: 'duplicate-review', type: 'duplicate-review', severity: 'warning',
      title: '重疊課程待審核', summary: '同一位學生同時段有兩堂課，請選擇要保留哪一堂。',
      count: duplicateReviewCount, actionLabel: '前往審核', target: { page: 'duplicate-review' },
    }));
  }
  if (numericCount(pendingEvaluationsCount)) {
    tasks.push(task({
      id: 'evaluations', type: 'evaluations', severity: 'info',
      title: '評量待審核', summary: '確認學習紀錄後，家長才能看到完整回饋。',
      count: pendingEvaluationsCount, actionLabel: '前往審核', target: { section: 'evals' },
    }));
  }
  if (numericCount(unreadFeedbackCount)) {
    tasks.push(task({
      id: 'parent-feedback', type: 'parent-feedback', severity: 'info',
      title: '家長回饋待查看', summary: '有新的家長訊息等待主任查看或回覆。',
      count: unreadFeedbackCount, actionLabel: '前往回覆', target: { page: 'learning', focus: 'feedback' },
    }));
  }

  if (numericCount(inboxCount)) {
    tasks.push(task({
      id: 'inbox', type: 'inbox', severity: 'info',
      title: '收件匣有未讀通知', summary: '繳費提醒、課表異動等通知集中在右上角收件匣。',
      count: inboxCount, actionLabel: '開啟收件匣', target: { page: 'notifications' },
    }));
  }

  for (const item of Array.isArray(adoptionTasks) ? adoptionTasks : []) {
    const count = numericCount(item?.blockedCount || item?.count || 0);
    const status = String(item?.status || item?.slaLevel || '').toLowerCase();
    const severity = ['breached', 'overdue'].includes(status)
      ? 'critical'
      : (status === 'warning' ? 'warning' : 'info');
    tasks.push(task({
      id: `adoption-${item?.id || item?.title || tasks.length}`,
      type: 'adoption', severity,
      title: item?.title || '營運待辦',
      summary: item?.description || `${item?.owner || '主任'}需要跟進這項工作。`,
      count, owner: item?.owner || '主任', dueAt: item?.dueAt || '今日',
      actionLabel: item?.actionLabel || '查看詳情', target: item?.target || {},
      source: 'adoption', sourceItem: item,
    }));
  }

  const seenKeys = new Set();
  return sortDirectorDashboardTasks(tasks).filter((item) => {
    const key = item.type === 'adoption' ? item.id : item.type;
    if (seenKeys.has(key)) return false;
    seenKeys.add(key);
    return true;
  });
}
