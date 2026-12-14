// in-app #648: the learning-record list answers SessionDate / Subject / Status; the lesson dialog read
// session_date / subject / status, dropped every row and always said 「尚無評量紀錄」.
const LABELS = { approved: '已審核', pending: '待審核', changes_requested: '需修改', rejected: '已退回' };

export const toCalendarEvalRecords = (rows) => rows.map((r) => {
  // A system-created blank draft is Status=pending with no Progress: not a submission (same rule as the evaluation page).
  const filled = String(r.Progress || '').trim() !== '';
  const status = !filled && ['pending', 'changes_requested'].includes(r.Status) ? 'unfilled' : r.Status;
  const rawFb = r.parent_feedback;
  const content = rawFb && typeof rawFb === 'object' ? String(rawFb.content || '').trim() : '';
  const parent_feedback = content !== ''
    ? {
        id: Number(rawFb.id || 0),
        content,
        updated_at: rawFb.updated_at || null,
        unread_for_teacher: Boolean(rawFb.unread_for_teacher),
        unread_for_director: Boolean(rawFb.unread_for_director),
        awaiting_staff_reply: Boolean(rawFb.awaiting_staff_reply),
        reply_count: Number(rawFb.reply_count || 0),
      }
    : null;
  return {
    id: r.id,
    session_date: String(r.SessionDate || '').slice(0, 10),
    subject: r.student_class_label || r.Subject || '',
    teacher_name: r.teacher_name || '',
    status,
    status_label: status === 'unfilled' ? '未填' : (LABELS[status] || status),
    parent_feedback,
  };
});
