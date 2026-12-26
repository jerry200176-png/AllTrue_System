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

function matchesSignIn(data, body) {
  const id = Number(data?.ClassSessionID);
  return Number.isSafeInteger(id) && id > 0 && data.Status === body.Status
    && Number(data.StudentID) === body.StudentID && Number(data.StudentClassID) === body.StudentClassID;
}

export function quickAttendanceRecorded(data, body) {
  const move = data?.pool_reassignment;
  if (move === undefined) return matchesSignIn(data, body);
  // A real slot can already belong to the pool's other teacher. A different course
  // is safe only when the server confirms both courses, the occurrence and the student.
  if (move?.from !== body.StudentClassID || !Number.isSafeInteger(move.StudentClassID)
    || move.StudentClassID < 1 || move.StudentClassID === move.from
    || move.SessionDate !== body.SessionDate || move.StartTime !== body.StartTime || move.EndTime !== body.EndTime
    || !matchesSignIn(move, { ...body, StudentClassID: move.StudentClassID })) return false;
  if (body.Status === 'leave' && data.ClassSessionID === undefined) {
    return data.status_label === '請假' && data.leave_session_date === body.SessionDate;
  }
  return Number(data.ClassSessionID) === move.ClassSessionID && matchesSignIn(data, move);
}
