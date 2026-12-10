import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fetchTeachersAvailability } from '../../lib/substituteApi.js';
import { AVAILABILITY_BATCH_MAX, loadCrossCampusBusyByTeacher } from '../../lib/crossCampusBusySlots.js';

// #5061 (Sentry PHP-LARAVEL-3C): the day view asked /teachers/{id}/availability once per teacher column.
describe('SmartCalendar cross-campus hints', () => {
  let fetchMock;

  beforeEach(() => {
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'test-token' }));
    fetchMock = vi.fn(async (url) => {
      const ids = new URL(url, 'http://x').searchParams.getAll('teacher_ids[]').map(Number);
      // The server drops 13 (another campus) like the single route's 403.
      const teachers = ids.filter((id) => id !== 13).map((id) => ({
        teacher_id: id,
        date: '2026-05-15',
        busy_slots: [{ start_time: '10:00', end_time: '11:00', campus_id: id === 11 ? 9 : 15 }],
      }));
      return new Response(JSON.stringify({ date: '2026-05-15', teachers }), { status: 200 });
    });
    vi.stubGlobal('fetch', fetchMock);
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    localStorage.clear();
  });

  it('sends one request for N teachers and keeps the per-teacher hints', async () => {
    const byTeacher = await loadCrossCampusBusyByTeacher([11, 12, 13, 14], '2026-05-15', 15, fetchTeachersAvailability);

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const url = String(fetchMock.mock.calls[0][0]);
    expect(url).toContain('/api/v1/teachers/availability?');
    expect(new URL(url, 'http://x').searchParams.getAll('teacher_ids[]')).toEqual(['11', '12', '13', '14']);
    expect(byTeacher).toEqual({
      11: [{ start: 600, end: 660, campusId: 9 }], // another campus: a hint
      12: [], // same campus as the calendar: no hint
      13: [], // dropped by the server: no hint, as a 403 gave before
      14: [],
    });
  });

  it('splits more than the server cap into a few requests and survives a failed one', async () => {
    const ids = Array.from({ length: AVAILABILITY_BATCH_MAX + 2 }, (_, i) => 100 + i);
    fetchMock.mockImplementationOnce(async () => new Response('{}', { status: 500 }));

    const byTeacher = await loadCrossCampusBusyByTeacher(ids, '2026-05-15', 15, fetchTeachersAvailability);

    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(Object.keys(byTeacher)).toHaveLength(ids.length);
    expect(byTeacher[String(ids[0])]).toEqual([]);
  });

  it('the day view loader uses the batch, not the per-teacher endpoint', () => {
    const source = readFileSync(resolve(__dirname, '../../pages/SmartCalendar.vue'), 'utf8');
    const loader = source.slice(source.indexOf('async function loadCrossCampusBusySlots'), source.indexOf('function isCrossCampusBusyAt'));
    expect(loader).toContain('loadCrossCampusBusyByTeacher(teacherIds, date, props.branchId, fetchTeachersAvailability)');
    expect(loader).not.toContain('fetchTeacherAvailability(');
  });
});
