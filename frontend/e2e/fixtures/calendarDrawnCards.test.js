// @vitest-environment node
import { describe, it, expect } from 'vitest';
import {
  compareDrawnCards, describeDrawnCards, drawsServedSessions, sessionsOfDay, orphanReschedules,
  orphanCardIdentity, countOrphanCards, readCalendarCourses,
} from './calendarDrawnCards.js';

const DAY = '2026-08-05';
describe('#5178 rescheduled targets use the stored list independently of the calendar', () => {
  const target = { id: 13, status: 'scheduled', original_schedule_id: 12,
    student_id: 12, student_course_id: 7, subject: 'Math', start_time: '09:00:00', schedule_date: DAY };
  const course = { id: 7, student_id: 12, student_name: '甲', subject: 'Math', payment_type: 'session',
    sessions_purchased: 4, usage_balance_diagnostic: { expected_used_sessions: 4 } };
  const stored = { id: 41, student_id: 12, student_class_id: 7, start_time: '09:00', session_date: DAY, status: 'scheduled' };
  const courses = new Map([[7, course]]);
  it('catches phantom and missing stored lessons even when the UI exactly draws its projection', () => {
    expect(() => orphanReschedules([target], [], [stored], DAY)).toThrow(/not backed/);
    expect(() => orphanReschedules([target], [stored], [], DAY)).toThrow(/missing/);
    expect(() => orphanReschedules([target], [stored], [{ ...stored, start_time: '11:00' }], DAY)).toThrow(/not backed/);
    expect(() => orphanReschedules([target], [{ ...stored, status: 'cancelled' }], [stored], DAY)).toThrow(/not backed/);
  });
  it('distinguishes course, date, time and cancellation even for the same subject or student', () => {
    for (const patch of [{ student_class_id: 8 }, { session_date: '2026-08-06' }, { start_time: '09:30' },
      { status: 'cancelled' }, { status: 'voided' }]) {
      const other = { ...stored, ...patch };
      expect(orphanReschedules([target], [other], [other], DAY)).toEqual([target]);
    }
    expect(orphanReschedules([target], [stored], [stored], DAY)).toEqual([]);
    expect(orphanReschedules([{ ...target, original_schedule_id: null }], [], [], DAY)).toEqual([]);
  });
  it('permits future reservations omitted by the contract cap without calling them orphans', () => {
    expect(orphanReschedules([target], [stored], [], '2026-08-04', courses)).toEqual([]);
    expect(() => orphanReschedules([target], [{ ...stored, status: 'attended' }], [], '2026-08-04', courses)).toThrow(/missing/);
    expect(() => orphanReschedules([target], [stored], [], DAY, courses)).toThrow(/missing/);
  });
  it('rejects a dropped future reservation without evidence of that student reaching a count cap', () => {
    expect(() => orphanReschedules([target], [stored], [], '2026-08-04')).toThrow(/missing/);
    for (const patch of [{ payment_type: 'monthly' }, { sessions_purchased: 0 }, { student_id: 13 },
      { usage_balance_diagnostic: null }, { usage_balance_diagnostic: { expected_used_sessions: 3 } }]) {
      const contracts = new Map([[7, { ...course, ...patch }]]);
      expect(() => orphanReschedules([target], [stored], [], '2026-08-04', contracts)).toThrow(/missing/);
    }
  });
  it('checks nameless schedule rows against the matching course, even when a subject code needs translation', () => {
    const identity = orphanCardIdentity(target, courses);
    expect(identity).toEqual({ student: '甲', subject: '數學', prefix: DAY + ' 09:00' });
    const card = (time, student = '甲', subject = '數學') => ({
      getAttribute: () => time && DAY + ' ' + time + ' ' + student + ' ' + subject,
    });
    expect(countOrphanCards([card('09:00:00')], identity)).toBe(1);
    expect(countOrphanCards([card('09:00', '乙老師 甲', '數學，點擊查看詳細資訊')], identity)).toBe(1);
    expect(() => countOrphanCards([card('')], identity)).toThrow(/identity/);
    expect(countOrphanCards([card('10:00'), card('09:00', '甲乙'), card('09:00', '甲', '數學乙')], identity)).toBe(0);
    for (const bad of [{ student_id: 20 }, { student_course_id: 8 }, { start_time: '' }]) {
      expect(() => orphanCardIdentity({ ...target, ...bad }, courses)).toThrow(/identity/);
    }
    expect(() => orphanCardIdentity(target, new Map([[7, { ...course, student_name: '' }]]))).toThrow(/identity/);
  });
  it('uses a bounded course lookup only until the affected contracts are present', async () => {
    const pages = [];
    const read = async page => {
      pages.push(page);
      return { data: [{ ...course, id: page }], current_page: page, last_page: 9 };
    };
    expect((await readCalendarCourses(await read(1), read, [2])).get(2).student_id).toBe(12);
    expect(pages).toEqual([1, 2]);
    pages.length = 0;
    await expect(readCalendarCourses(await read(1), read, [8])).rejects.toThrow(/incomplete/);
    expect(pages).toEqual([1, 2, 3, 4, 5]);
  });
});
const row = (student, time, extra = {}) => ({
  session_date: DAY, start_time: `${time}:00`, student_name: student, status: 'scheduled', ...extra,
});
const label = (student, time, date = DAY, subject = '數學') => `${date} ${time}:00 ${student} ${subject}，點擊查看詳細資訊`;

describe('calendar drawn cards (#5178)', () => {
  const rows = [
    row('甲', '10:00'),
    row('乙', '14:00'),
    row('丙', '16:00', { status: 'cancelled' }),
    row('丁', '10:00', { session_date: '2026-08-06' }),
  ];

  it('counts only live, named sessions of the day as expected', () => {
    expect(sessionsOfDay(rows, DAY).live.map((s) => s.student)).toEqual(['甲', '乙']);
    expect(sessionsOfDay(rows, DAY).all).toHaveLength(3);
  });

  it('accepts a day whose served sessions are drawn', () => {
    const result = compareDrawnCards([label('甲', '10:00'), label('乙', '14:00'), label('丙', '16:00')], rows, DAY);
    expect(result).toMatchObject({ expected: 2, matched: 2, wrongDay: [], phantom: [] });
    expect(drawsServedSessions(result)).toBe(true);
  });

  it('rejects an empty calendar', () => {
    expect(drawsServedSessions(compareDrawnCards([], rows, DAY))).toBe(false);
  });

  it('rejects cards of another day even when the time and student exist on this day', () => {
    const result = compareDrawnCards([label('甲', '10:00', '2026-08-04')], rows, DAY);
    expect(result.wrongDay).toHaveLength(1);
    expect(result.matched).toBe(0);
    expect(drawsServedSessions(result)).toBe(false);
  });

  it('does not fail a recurrence-only or schedule-only card with no served session, but counts it', () => {
    const result = compareDrawnCards([label('甲', '10:00'), label('戊', '12:00')], rows, DAY);
    expect(result.phantom).toEqual([label('戊', '12:00')]);
    expect(drawsServedSessions(result)).toBe(true);
  });

  it('still fails when only cards without a served session are drawn', () => {
    expect(drawsServedSessions(compareDrawnCards([label('戊', '12:00')], rows, DAY))).toBe(false);
  });

  it('matches by time, not by student alone', () => {
    expect(compareDrawnCards([label('甲', '11:00')], rows, DAY).matched).toBe(0);
  });

  it('describes a result for the failure message', () => {
    expect(describeDrawnCards({ expected: 2, matched: 1, wrongDay: [], phantom: ['x'] })).toContain('drawn for them=1');
  });
});
