// AttendanceController::store, without a ClassSessionID. Both forms submit clock minutes, never SQL times.
function minute(value) {
  const match = typeof value === 'string' && /^((?:[01]\d|2[0-3]):[0-5]\d)(?::00)?$/.exec(value);
  return match ? match[1] : '';
}

export function quickAttendance(form, studentId) {
  const StudentID = Number(studentId);
  const StudentClassID = Number(form.studentClassId);
  if (![StudentID, StudentClassID].every(n => Number.isSafeInteger(n) && n > 0)) return { error: '請選擇學生與課程' };
  if (!form.date) return { error: '請選擇上課日期' };
  const StartTime = minute(form.startTime);
  const EndTime = minute(form.endTime);
  if (!StartTime || !EndTime) return { error: '請選擇開始及結束時間' };
  if (StartTime >= EndTime) return { error: '結束時間須晚於開始時間' };
  return { body: {
    StudentID, StudentClassID, SessionDate: form.date, StartTime, EndTime,
    Status: form.status, mark_mode: 'arrival',
  } };
}

export function quickAttendanceRecorded(data, body) {
  if (body.Status === 'leave') return data?.status_label === '請假' && data.leave_session_date === body.SessionDate;
  const id = Number(data?.ClassSessionID);
  return Number.isSafeInteger(id) && id > 0 && data.Status === body.Status
    && Number(data.StudentID) === body.StudentID && Number(data.StudentClassID) === body.StudentClassID;
}
