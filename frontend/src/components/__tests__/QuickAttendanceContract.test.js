import { describe, it, expect } from 'vitest';
import { quickAttendance, quickAttendanceRecorded } from '../../lib/quickAttendance';

const form = { studentClassId: '14', date: '2026-10-20', startTime: '10:00', endTime: '11:30', status: 'present' };
const expected = {
  StudentID: 8, StudentClassID: 14, SessionDate: form.date, StartTime: '10:00',
  EndTime: '11:30', Status: 'present', mark_mode: 'arrival',
};

describe('補建並點名 — AttendanceAdHocSessionTest', () => {
  it.each(['', ':00'])('preserves minutes in both browser clock representations %s', suffix => {
    expect(quickAttendance({ ...form, startTime: form.startTime + suffix, endTime: form.endTime + suffix }, '8')).toEqual({ body: expected });
  });
  it.each([{ studentClassId: '0' }, { date: '' }, { startTime: '' }, { endTime: '' }, { endTime: '24:00' },
    { startTime: '10:10:01' }, { startTime: '11:30' }, { endTime: '09:59' }])('blocks incomplete or invalid %j', patch => {
    expect(quickAttendance({ ...form, ...patch }, 8).body).toBeUndefined();
  });
  it('keeps student, course and lesson separate and rejects a receipt for another mark', () => {
    expect(quickAttendance(form, undefined).body).toBeUndefined();
    const ok = { StudentID: 8, StudentClassID: 14, Status: 'present', ClassSessionID: 55 };
    expect(quickAttendanceRecorded(ok, expected)).toBe(true);
    for (const patch of [{ StudentID: 9 }, { StudentClassID: 15 }, { Status: 'absent' }, { ClassSessionID: null }]) {
      expect(quickAttendanceRecorded({ ...ok, ...patch }, expected)).toBe(false);
    }
    expect(quickAttendanceRecorded({}, expected)).toBe(false);
    const leave = { ...expected, Status: 'leave' };
    expect(quickAttendanceRecorded({ ...ok, Status: 'leave' }, leave)).toBe(true);
    expect(quickAttendanceRecorded({ ...ok, StudentID: 19, Status: 'leave' }, leave)).toBe(false);
    // A cascade receipt from marking an existing lesson cannot confirm an ad-hoc request.
    expect(quickAttendanceRecorded({ status_label: '請假', leave_session_date: form.date }, leave)).toBe(false);
    expect(quickAttendanceRecorded({ status_label: '請假', leave_session_date: '2026-10-19' }, leave)).toBe(false);
  });
});
