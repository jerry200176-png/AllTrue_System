import { describe, it, expect } from 'vitest';
import { toCalendarEvalRecords } from './calendarEvalRecords';

describe('toCalendarEvalRecords (in-app #648)', () => {
  it('reads the field names the learning-record list really sends', () => {
    expect(toCalendarEvalRecords([
      { id: 7, SessionDate: '2026-11-09', Subject: 'Math', student_class_label: '數學', teacher_name: '王老師', Status: 'approved' },
    ])).toEqual([{ id: 7, session_date: '2026-11-09', subject: '數學', teacher_name: '王老師', status: 'approved' }]);
  });
});
