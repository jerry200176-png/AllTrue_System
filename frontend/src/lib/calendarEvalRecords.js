// in-app #648: the learning-record list answers SessionDate / Subject / Status; the lesson dialog read
// session_date / subject / status, dropped every row and always said 「尚無評量紀錄」.
export const toCalendarEvalRecords = (rows) => rows.map((r) => ({
  id: r.id,
  session_date: String(r.SessionDate || '').slice(0, 10),
  subject: r.student_class_label || r.Subject || '',
  teacher_name: r.teacher_name || '',
  status: r.Status,
}));
