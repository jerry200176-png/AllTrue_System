import { describe, expect, it } from 'vitest';
import { KIND_OPTIONS, attendanceThisMonth, dayLabel, groupByDay, planProgress, studentWeekList, unitsInWeek, weekDays, weekRangeText, weekStartOf, weekTaskProgress } from './studyWeek';

const sign = (date, attendance, extra = {}) => ({
  type: 'attendance', date, attendance, attended: ({ 到班: true, 遲到: true, 補課: true, 缺席: false, 請假: false })[attendance] ?? null, ...extra,
});

describe('progress strip measures (issue 5269 step 3)', () => {
  it('treats the old cap as uncertain unless the server confirms the full list', () => {
    const data = Array.from({ length: 500 }, (_, n) => ({
      id: n + 1, title: '習題', student_id: 1, due_date: '2026-11-10', done_at: '2026-11-10 20:00:00',
    }));
    const read = (response) => studentWeekList(response, '1', weekDays('2026-11-09'));
    expect(read({ data: data.slice(0, 499) }).partial).toBe(false);
    expect(read({ data }).partial).toBe(true);
    expect(read({ data, has_more: true }).partial).toBe(true);
    expect(read({ data, has_more: false }).partial).toBe(false);
  });

  it('week tasks: done / total, and no figure at all for an empty week', () => {
    expect(weekTaskProgress([])).toEqual({ status: 'none' });
    expect(weekTaskProgress([{ done_at: 'x' }, { done_at: null }, { done_at: null }])).toEqual({ status: 'ok', done: 1, total: 3, percent: 33 });
  });
  it('plan: the API value as is for one plan, unit-weighted for several, and nothing for a plan without units', () => {
    const plan = (percent_done, n, extra = {}) => ({ status: 'active', percent_done, units_behind: 0, units: Array.from({ length: n }, (_, i) => ({ id: i })), ...extra });
    expect(planProgress([])).toEqual({ status: 'none' });
    expect(planProgress([plan(0, 0)])).toEqual({ status: 'no-units' }); // the API says 0 for no units: not real data
    expect(planProgress([plan(0, 0, { status: 'done' })])).toEqual({ status: 'none' });
    expect(planProgress([plan(40, 5, { units_behind: 2 })])).toEqual({ status: 'ok', percent: 40, behind: 2, plans: 1 });
    expect(planProgress([plan(100, 1), plan(20, 4, { units_behind: 1 }), plan(0, 0)])).toEqual({ status: 'ok', percent: 36, behind: 1, plans: 2 });
  });
  it('rounds once across plans when the completion rows are available, without treating unknown progress as zero', () => {
    const plan = (total, done) => ({
      status: 'active', units_behind: 0, percent_done: Math.round(100 * done / total),
      units: Array.from({ length: total }, (_, i) => ({ completed_at: i < done ? '2026-11-12' : null })),
    });
    // 1 of 8 = 12.5%. Weighting the first rounded value (33%) a second time gives only 12%.
    expect(planProgress([plan(3, 1), plan(5, 0)]).percent).toBe(13);
    for (const fields of [{ percent_done: null }, { percent_done: 105 }, { units_behind: null }, { units_behind: -1 }]) {
      expect(planProgress([{ ...plan(3, 1), ...fields }])).toEqual({ status: 'unavailable' });
    }
  });
  it('filters attendance by subject without losing proof that a capped feed covers the whole month', () => {
    const items = [sign('2026-11-02', '到班', { subject: '數學' }), sign('2026-11-06', '缺席', { subject: '英文' }),
      sign('2026-10-30', '缺席', { subject: '英文' })];
    expect(attendanceThisMonth(items, '2026-11-13', ['attendance'], '數學')).toEqual({ status: 'ok', came: 1, total: 1, percent: 100 });
    expect(attendanceThisMonth(items.slice(0, 2), '2026-11-13', ['attendance'], '數學').status).toBe('partial');
  });
  it('attendance: this month only, 到班/遲到/補課 came, 缺席/請假 missed, the rest ignored', () => {
    const items = [sign('2026-11-02', '到班'), sign('2026-11-05', '遲到'), sign('2026-11-09', '請假'), sign('2026-11-10', '缺席'), sign('2026-11-11', '試聽有到'),
      sign('2026-11-12', '到班', { session_status: 'cancelled' }), sign('2026-10-30', '缺席'), sign('2026-11-20', '缺席')];
    expect(attendanceThisMonth(items, '2026-11-13')).toEqual({ status: 'ok', came: 2, total: 4, percent: 50 });
    expect(attendanceThisMonth([sign('2026-10-30', '到班')], '2026-11-13')).toEqual({ status: 'none' });
    expect(attendanceThisMonth(null, '2026-11-13')).toEqual({ status: 'unavailable' });
  });
  it('uses the lesson outcome even when display wording changes and ignores cancelled and non-class rows', () => {
    const items = [
      sign('2026-11-02', '有到', { attended: true }),
      sign('2026-11-04', '未到', { type: 'evaluation', attended: false }),
      sign('2026-11-05', '到班', { attended: true, session_status: 'cancelled' }),
      sign('2026-11-06', '到班', { attended: null }),
    ];
    expect(attendanceThisMonth(items, '2026-11-13')).toEqual({ status: 'ok', came: 1, total: 2, percent: 50 });
  });
  it('does not publish a partial rate for mixed-version responses', () => {
    const untyped = { type: 'attendance', date: '2026-11-03', attendance: '到班' };
    expect(attendanceThisMonth([sign('2026-11-02', '缺席'), untyped], '2026-11-13')).toEqual({ status: 'unavailable' });
  });
  it('attendance: refuses to guess when a capped source may have cut into the month', () => {
    const items = [sign('2026-11-02', '到班')];
    expect(attendanceThisMonth(items, '2026-11-13', ['attendance']).status).toBe('partial');
    expect(attendanceThisMonth([sign('2026-10-02', '到班'), ...items], '2026-11-13', ['attendance']).status).toBe('ok'); // older rows exist, the month is complete
    expect(attendanceThisMonth(items, '2026-11-13', ['exam_score']).status).toBe('ok');
  });
  it('attendance: each capped source is judged on its own oldest row', () => {
    const evalRow = (date) => sign(date, '到班', { type: 'evaluation' });
    // Sign-ins reach back to October (their cap cannot hide November), but evaluations are capped and their oldest row is in November.
    const items = [sign('2026-10-01', '到班'), sign('2026-11-02', '到班'), evalRow('2026-11-03'), evalRow('2026-11-09')];
    expect(attendanceThisMonth(items, '2026-11-13', ['evaluation']).status).toBe('partial');
    expect(attendanceThisMonth(items, '2026-11-13', ['attendance']).status).toBe('ok');
    // The other way round: evaluations reach October, the capped sign-ins start in November.
    const other = [evalRow('2026-10-01'), sign('2026-11-02', '到班'), sign('2026-11-09', '缺席')];
    expect(attendanceThisMonth(other, '2026-11-13', ['attendance']).status).toBe('partial');
    expect(attendanceThisMonth(other, '2026-11-13', ['evaluation']).status).toBe('ok');
  });
});

describe('studyWeek date math (Monday start, date-only strings)', () => {
  it('finds the Monday of any day, including Sunday and a year boundary', () => {
    expect(weekStartOf('2026-11-13')).toBe('2026-11-09'); // Friday
    expect(weekStartOf('2026-11-09')).toBe('2026-11-09'); // Monday
    expect(weekStartOf('2026-11-15')).toBe('2026-11-09'); // Sunday belongs to the week that started Monday
    expect(weekStartOf('2027-01-01')).toBe('2026-12-28');
  });
  it('lists seven consecutive days and labels them', () => {
    const days = weekDays('2026-11-09');
    expect(days).toHaveLength(7);
    expect(days[0]).toBe('2026-11-09');
    expect(days[6]).toBe('2026-11-15');
    expect(dayLabel('2026-11-09')).toBe('週一 11/09');
    expect(dayLabel('2026-11-15')).toBe('週日 11/15');
    expect(weekRangeText('2026-11-09')).toBe('11/09 – 11/15');
  });
});

describe('studyWeek grouping', () => {
  it('groups tasks by due date and keeps every day key', () => {
    const days = weekDays('2026-11-09');
    const g = groupByDay([{ id: 1, due_date: '2026-11-10' }, { id: 2, due_date: '2026-11-10' }, { id: 3, due_date: '2026-11-20' }], days);
    expect(g['2026-11-10'].map((t) => t.id)).toEqual([1, 2]);
    expect(g['2026-11-09']).toEqual([]);
    expect(Object.keys(g)).toHaveLength(7);
  });
  it('picks the plan units that overlap the week, active plans only', () => {
    const plans = [
      { id: 1, status: 'active', title: '數學', units: [{ id: 1, title: 'A', planned_start: '2026-11-02', planned_end: '2026-11-08' }, { id: 2, title: 'B', planned_start: '2026-11-08', planned_end: '2026-11-12' }] },
      { id: 2, status: 'archived', title: '英文', units: [{ id: 3, title: 'C', planned_start: '2026-11-09', planned_end: '2026-11-15' }] },
    ];
    expect(unitsInWeek(plans, '2026-11-09').map((u) => u.id)).toEqual([2]);
  });
  it('offers the five kinds the API accepts', () => {
    expect(KIND_OPTIONS.map((k) => k.value)).toEqual(['preview', 'homework', 'review', 'correction', 'other']);
  });
});
