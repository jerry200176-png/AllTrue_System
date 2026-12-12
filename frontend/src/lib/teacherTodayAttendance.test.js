import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fetchTeacherTodayAttendance } from './teacherTodayAttendance';
import { buildTeacherTasks, countTeacherTasks } from './teacherDailyWorkflow.js';

const date = '2026-12-13';
const lesson = { id: 11, status: 'scheduled', session_date: date, start_time: '14:00', end_time: '15:00' };
const response = (overrides = {}) => ({
  ok: true,
  json: async () => ({ api_kind: 'teacher_today_attendance', date, projected_count: 2, data: [lesson], ...overrides }),
});

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-12-13T01:00:00Z'));
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('teacher today attendance', () => {
  it('shares only a simultaneous read in the same session and acting role, then reloads', async () => {
    const get = vi.fn().mockResolvedValue(response());
    vi.stubGlobal('fetch', get);
    const first = fetchTeacherTodayAttendance('one', 'teacher');
    const badge = fetchTeacherTodayAttendance('one', 'teacher');
    await Promise.all([fetchTeacherTodayAttendance('two', 'teacher'), fetchTeacherTodayAttendance('one', null)]);
    expect(get).toHaveBeenCalledTimes(3);
    expect(get).toHaveBeenCalledWith('/api/v1/me/today-attendance', expect.objectContaining({
      headers: expect.objectContaining({ Authorization: 'Bearer one', 'X-Acting-As': 'teacher' }),
    }));
    expect(await first).toEqual(await badge);
    expect(await first).toMatchObject({
      projectedCount: 2, total: 3, rows: [{ ...lesson, class_session_id: 11 }],
    });
    await fetchTeacherTodayAttendance('one', 'teacher');
    expect(get).toHaveBeenCalledTimes(4);
  });

  it('never lets an earlier response release another session’s pending request', async () => {
    let release;
    const get = vi.fn().mockResolvedValueOnce(response()).mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
    vi.stubGlobal('fetch', get);
    const old = fetchTeacherTodayAttendance('old', null);
    const current = fetchTeacherTodayAttendance('new', null);
    await old;
    const same = fetchTeacherTodayAttendance('new', null);
    release(response({ projected_count: 0 }));
    expect((await same).total).toBe(1);
    expect(await current).toEqual(await same);
    expect(get).toHaveBeenCalledTimes(2);
  });

  it('rejects an empty stale day delivered after Taipei midnight and starts a fresh request', async () => {
    vi.setSystemTime(new Date('2026-12-12T15:59:59Z'));
    const yesterday = Promise.withResolvers();
    const get = vi.fn().mockReturnValueOnce(yesterday.promise).mockResolvedValue(response());
    vi.stubGlobal('fetch', get);
    const earlier = fetchTeacherTodayAttendance('one', null);
    vi.setSystemTime(new Date('2026-12-12T16:00:00Z'));
    const current = fetchTeacherTodayAttendance('one', null);
    yesterday.resolve(response({ date: '2026-12-12', projected_count: 0, data: [] }));
    await expect(earlier).rejects.toThrow();
    expect((await current).total).toBe(3);
    expect(get).toHaveBeenCalledTimes(2);
  });

  it.each([
    { date: '2026-12-14', projected_count: 0, data: [] },
    { api_kind: 'projection' }, { projected_count: -1 }, { projected_count: '2' }, { data: null },
    { data: [{ ...lesson, id: null }] }, { data: [lesson, lesson] },
    { data: [{ ...lesson, status: 'attended' }] }, { data: [{ ...lesson, session_date: '2026-12-12' }] },
  ])('does not turn a malformed response into a completed day and allows a fresh retry %o', async (payload) => {
    const get = vi.fn().mockResolvedValueOnce(response(payload)).mockResolvedValueOnce(response({ projected_count: 0, data: [] }));
    vi.stubGlobal('fetch', get);
    await expect(fetchTeacherTodayAttendance('one', null)).rejects.toThrow();
    expect((await fetchTeacherTodayAttendance('one', null)).total).toBe(0);
    expect(get).toHaveBeenCalledTimes(2);
  });

  it('groups previews and preserves attendance before the assessment for the same real lesson', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(response()));
    const { rows, projectedCount } = await fetchTeacherTodayAttendance('one', null);
    const tasks = buildTeacherTasks({
      pendingAttendance: rows, projectedAttendanceCount: projectedCount,
      pendingLearning: [{ class_session_id: 11, session_date: date, start_time: '14:00' }],
    });
    expect(tasks.map(t => t.type)).toEqual(['attendance', 'learning', 'attendance']);
    expect(tasks[0].summary).toContain('14:00–15:00');
    expect(tasks[2]).toMatchObject({ title: '預排待核對', count: 2, actionLabel: '核對預排' });
    expect(tasks[2].target).toEqual({ type: 'attendance' });
    expect(countTeacherTasks(tasks)).toBe(4);
    expect(buildTeacherTasks({ projectedAttendanceCount: 0 })).toEqual([]);
  });
});
