import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { useCourseSessionsDisplay, sessionChipGroup } from '../useCourseSessionsDisplay.js';
import { sessionViewModelFromClassSessionsRow, createSessionViewModel } from '../../../lib/classSessionsApi.js';

/**
 * Regression for 2026-07-29: useCourseSessionsDisplay() referenced an
 * undeclared SESSION_NOT_OCCUPYING_QUOTA in its return object, throwing
 * ReferenceError on every CourseManagement.vue mount (blank page, #1409
 * follow-up). No prior test actually called the real composable — the
 * "occurrence" test file only mirrors the filtering logic — so CI never
 * executed this function body.
 */
describe('useCourseSessionsDisplay', () => {
  it('numbers 第N堂 identically on a count course with leave, exception and over-quota sessions', () => {
    const course = { id: 77, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 3, SessionCount: 3 };
    const mk = (id, date, status, extra = {}) => sessionViewModelFromClassSessionsRow({
      id, student_class_id: 77, session_date: date, start_time: '10:00', end_time: '12:00', status, ...extra,
    });
    const rows = [
      mk(1, '2026-08-01', 'attended'),
      mk(2, '2026-08-08', 'leave'),
      mk(3, '2026-08-15', 'attended'),
      mk(4, '2026-08-22', 'scheduled'),
      mk(5, '2026-08-29', 'scheduled'),
      mk(6, '2026-09-05', 'scheduled'),
    ];
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ 77: rows }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });

    const { byId } = display.getSessionNumberMap(course);
    // quota 3: #1,#3,#4 fill it; #5,#6 are over-quota (no number); #2 is leave (no number).
    expect([1, 2, 3, 4, 5, 6].map((id) => byId.get(id))).toEqual([1, null, 2, 3, null, null]);
    expect(display.getSessionState(course, '2026-08-29', 5)?.label).toBe('超排');
    expect(display.getSessionNumber(course, '2026-08-22', 4)).toBe(3);
  });

  it('row state labels reuse one lookup per course and refresh when sessions are replaced', () => {
    const course = { id: 78, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 1, SessionCount: 1 };
    const mk = (id, date, status) => sessionViewModelFromClassSessionsRow({
      id, student_class_id: 78, session_date: date, start_time: '10:00', end_time: '12:00', status,
    });
    const sessionsByCourse = ref({ 78: [mk(1, '2026-08-01', 'scheduled'), mk(2, '2026-08-08', 'scheduled')] });
    const display = useCourseSessionsDisplay({
      sessionsByCourse,
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });
    expect(display.getSessionStateLabel(course, '2026-08-08', 2)).toBe('超排');
    expect(display.getSessionStateClass(course, '2026-08-08', 2)).toBe('over-quota');
    // Leave on the first lesson frees the quota; a replaced rows array must not serve the stale lookup.
    sessionsByCourse.value = { 78: [mk(1, '2026-08-01', 'leave'), mk(2, '2026-08-08', 'scheduled')] };
    expect(display.getSessionStateLabel(course, '2026-08-08', 2)).not.toBe('超排');
  });

  it('constructs without throwing and exposes the expected API', () => {
    let display;
    expect(() => {
      display = useCourseSessionsDisplay({
        sessionsByCourse: ref({}),
        completedSessionDatesByCourse: ref({}),
        fetchClassSessionsFn: vi.fn(),
        supabase: { auth: { getSession: vi.fn() } },
        branchId: ref(1),
      });
    }).not.toThrow();

    expect(typeof display.sessionUnits).toBe('function');
    expect(typeof display.primarySessionUnits).toBe('function');
    expect(display.primarySessionUnits({ id: 1 })).toEqual([]);
  });

  it.each(['ensureCompletedSessionDatesLoaded', 'reloadCourseSessions'])(
    'drops %s if the course list or campus changes while either read is pending', async (method) => {
      const branchId = ref(7);
      const sessionsByCourse = ref({});
      const completedSessionDatesByCourse = ref({});
      let revision = 0;
      const row = sessionViewModelFromClassSessionsRow({ id: 7, student_class_id: 11, session_date: '2026-09-01', status: 'attended' });
      const fetchClassSessionsFn = vi.fn(async () => ({ byClass: { 11: [row] } }));
      const display = useCourseSessionsDisplay({
        sessionsByCourse, completedSessionDatesByCourse, fetchClassSessionsFn, branchId,
        courseListRevision: () => revision,
        supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'test' } } }) } },
      });
      const before = display[method]({ id: 11 });
      branchId.value = 8;
      await before;
      expect(fetchClassSessionsFn).not.toHaveBeenCalled();

      branchId.value = 7;
      const during = display[method]({ id: 11 });
      await Promise.resolve();
      expect(fetchClassSessionsFn).toHaveBeenCalledTimes(1);
      revision++;
      await during;
      expect(sessionsByCourse.value).toEqual({});
      expect(completedSessionDatesByCourse.value).toEqual({});
      await display[method]({ id: 11 });
      expect(sessionsByCourse.value['11'].map(r => r.id)).toEqual([7]);
    },
  );

  it('requests the backend history filter when loading completed dates', async () => {
    const fetchClassSessionsFn = vi.fn().mockResolvedValue({ byClass: { '1': [] } });
    const supabase = { auth: { getSession: vi.fn().mockResolvedValue({ data: { session: { access_token: 'token' } } }) } };
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({}),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn,
      supabase,
      branchId: ref(1),
    });

    await display.ensureCompletedSessionDatesLoaded({ id: 1 });
    expect(fetchClassSessionsFn).toHaveBeenCalledWith(expect.objectContaining({
      studentClassId: '1',
      excludeHistoryFuture: true,
    }));
  });

  /**
   * Production incident 2026-08-08, 木柵吳艾潼 SC#2688 (月結/monthly billing):
   * StudentClassController always sets `sessions_purchased = SessionCount`
   * regardless of billing mode, so a monthly course with SessionCount=4 still
   * looks "over quota" once more than 4 non-leave ClassSession rows exist —
   * which monthly courses have no cap on. isOverQuotaSession() only excluded
   * PackageID courses, not monthly (payment_type !== 'session') ones.
   */
  it('does not flag a 月結 (monthly) course as over-quota even though sessions_purchased is set', () => {
    const monthlyCourse = {
      id: 2688,
      ScheduleMode: 'date',
      payment_type: 'monthly',
      sessions_purchased: 4,
      SessionCount: 4,
    };
    const rawRows = [
      { id: 24001, student_class_id: 2688, session_date: '2026-07-05', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 24002, student_class_id: 2688, session_date: '2026-07-12', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 24003, student_class_id: 2688, session_date: '2026-07-19', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 26045, student_class_id: 2688, session_date: '2026-08-02', start_time: '10:00', end_time: '12:00', status: 'leave' },
      { id: 24169, student_class_id: 2688, session_date: '2026-08-08', start_time: '14:30', end_time: '16:30', status: 'scheduled', is_contract_exception: true },
      { id: 27920, student_class_id: 2688, session_date: '2026-08-09', start_time: '10:00', end_time: '12:00', status: 'scheduled' },
    ];

    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ 2688: rawRows.map(sessionViewModelFromClassSessionsRow) }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(16),
    });

    expect(display.isSessionMode(monthlyCourse)).toBe(false);

    // The 5th non-leave row (08-09) is the one that would push quotaIndex (5) past
    // purchased (4) under the old code — this is exactly the row that must NOT be
    // labeled 超排 for a monthly course.
    const state = display.getSessionState(monthlyCourse, '2026-08-09');
    expect(state?.label).not.toBe('超排');
  });

  it('counts 已上 from the same chips the date panel shows (#1834 / in-app #237)', () => {
    const monthlyCourse = {
      id: 2688,
      ScheduleMode: 'date',
      payment_type: 'monthly',
      sessions_purchased: 4,
      SessionCount: 4,
    };
    const rawRows = [
      { id: 1, student_class_id: 2688, session_date: '2026-07-05', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 2, student_class_id: 2688, session_date: '2026-07-12', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 3, student_class_id: 2688, session_date: '2026-07-19', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 4, student_class_id: 2688, session_date: '2026-07-26', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 5, student_class_id: 2688, session_date: '2026-08-02', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 6, student_class_id: 2688, session_date: '2026-08-09', start_time: '10:00', end_time: '12:00', status: 'attended' },
      { id: 7, student_class_id: 2688, session_date: '2026-08-16', start_time: '10:00', end_time: '12:00', status: 'attended' },
    ];

    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ 2688: rawRows.map(sessionViewModelFromClassSessionsRow) }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(16),
    });

    const attendedChips = display.primarySessionUnits(monthlyCourse)
      .filter((u) => display.getSessionStateLabel(monthlyCourse, u.date, u.id) === '已上');
    expect(attendedChips).toHaveLength(7);
    expect(display.getCompletedSessionCount(monthlyCourse)).toBe(7);
    expect(display.getSessionStateLabel(monthlyCourse, '2026-08-16', 7)).toBe('已上');
  });

  it('does not let a 預排 chip steal 第N堂 from later attended sessions', () => {
    const course = {
      id: 4101,
      ScheduleMode: 'count',
      payment_type: 'session',
      PackageID: 56,
      sessions_purchased: 56,
      SessionCount: 56,
    };
    const attended = [
      { id: 11, student_class_id: 4101, session_date: '2026-07-28', start_time: '18:00', end_time: '20:00', status: 'attended' },
      { id: 12, student_class_id: 4101, session_date: '2026-07-31', start_time: '18:00', end_time: '20:00', status: 'attended', is_contract_exception: true },
      { id: 14, student_class_id: 4101, session_date: '2026-08-07', start_time: '16:00', end_time: '18:00', status: 'attended', is_contract_exception: true },
      { id: 15, student_class_id: 4101, session_date: '2026-08-11', start_time: '18:00', end_time: '20:00', status: 'attended' },
      { id: 16, student_class_id: 4101, session_date: '2026-08-14', start_time: '16:00', end_time: '18:00', status: 'attended', is_contract_exception: true },
    ];
    const projected = createSessionViewModel({
      id: null,
      kind: 'projected',
      studentClassId: 4101,
      date: '2026-08-04',
      startTime: '18:00',
      endTime: '20:00',
      status: 'projected',
      isProjected: true,
    });
    const scheduled = sessionViewModelFromClassSessionsRow({
      id: 17,
      student_class_id: 4101,
      session_date: '2026-08-18',
      start_time: '18:00',
      end_time: '20:00',
      status: 'scheduled',
    });

    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({
        4101: [
          ...attended.map(sessionViewModelFromClassSessionsRow),
          projected,
          scheduled,
        ],
      }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });

    expect(display.getSessionNumber(course, '2026-07-28', 11)).toBe(1);
    expect(display.getSessionNumber(course, '2026-07-31', 12)).toBe(2);
    expect(display.getSessionNumber(course, '2026-08-04', null)).toBeNull();
    expect(display.getSessionNumber(course, '2026-08-07', 14)).toBe(3);
    expect(display.getSessionNumber(course, '2026-08-11', 15)).toBe(4);
    expect(display.getSessionNumber(course, '2026-08-14', 16)).toBe(5);
    expect(display.getSessionNumber(course, '2026-08-18', 17)).toBe(6);
    expect(display.getCompletedSessionCount(course)).toBe(5);
  });

  it('explains one inferred date beside five real lessons, without using it as the sixth lesson', () => {
    const course = { id: 8110, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 6, sessions_used: 1 };
    const rows = ['2096-12-28', '2097-01-02', '2097-01-15', '2097-01-22', '2097-01-29'].map((date, i) =>
      createSessionViewModel({ id: 900 + i, studentClassId: course.id, date, status: i ? 'scheduled' : 'attended', isContractException: i < 2 }));
    const projected = (date) => createSessionViewModel({ kind: 'projected', studentClassId: course.id, date, startTime: '19:00' });
    const sessionsByCourse = ref({ [course.id]: [...rows, projected('2097-01-08')] });
    const display = useCourseSessionsDisplay({
      sessionsByCourse, completedSessionDatesByCourse: ref({}), fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } }, branchId: ref(1),
    });
    const read = () => display.getSessionPlanningStatus(course);
    expect(read().counts).toMatchObject({ purchased: 6, courseScheduled: 5, unscheduled: 1 });
    expect(read().message).toContain('已上 1 堂、已排未上 4 堂');
    expect(read().message).toContain('01/08 是預排');
    expect(read().message).toContain('改期');
    expect(display.getSessionNumber(course, '2097-01-08', null)).toBeNull();
    expect(display.getSessionPlanningStatus(course, { sessionLoadFailed: true }).message).not.toContain('01/08');
    // Reported counters can disagree with rows during correction. Never invent a split.
    course.sessions_used = 2;
    expect(read().message).not.toContain('已排未上');
    sessionsByCourse.value[course.id] = [...rows, projected('2000-01-09')];
    expect(read().message).not.toContain('預排');
    expect(read().message).toContain('未點名');
    sessionsByCourse.value[course.id] = [...rows, projected('2097-03-14'), projected('2097-02-07'), projected('2097-02-07')];
    expect(read().message).toContain('02/07 等 2 個日期');
    sessionsByCourse.value[course.id] = [...rows, createSessionViewModel({
      id: 905, studentClassId: course.id, date: '2097-02-07', status: 'scheduled' }),
    ];
    expect(read()).toMatchObject({ code: 'healthy', action: null, message: '', counts: { courseScheduled: 6 } });
  });

  it.each([0, 1])('counts %i materialized sessions separately from projected dates', (scheduledCount) => {
    const course = { id: 9501, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8 };
    const materialized = createSessionViewModel({ id: 801, studentClassId: course.id, date: '2026-12-01', status: 'scheduled' });
    const projected = Array.from({ length: 8 - scheduledCount }, (_, index) => createSessionViewModel({
      kind: 'projected',
      studentClassId: course.id,
      date: `2026-12-${String(index + 2).padStart(2, '0')}`,
    }));
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ [course.id]: [...(scheduledCount ? [materialized] : []), ...projected] }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });

    expect(display.primarySessionUnits(course)).toHaveLength(8);
    const planning = display.getSessionPlanningStatus(course);
    expect(planning.code).toBe(scheduledCount ? 'course_partially_scheduled' : 'empty_schedule');
    expect(planning.counts.courseScheduled).toBe(scheduledCount);
    expect(planning.message).toContain('完成排課後才會計入已排堂數');
    if (scheduledCount) expect(planning.message).toContain('已排 1／購買 8 堂，尚有 7 堂未安排');
  });

  it('shows the used and remaining counts the server sent and never counts lesson rows (#6612)', () => {
    const rows = ['2026-08-01', '2026-08-08', '2026-08-15'].map((date, i) => sessionViewModelFromClassSessionsRow({
      id: i + 1, student_class_id: 9601, session_date: date, start_time: '10:00', end_time: '12:00', status: 'attended',
    }));
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ 9601: rows }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });
    // Shared plan: the plan's numbers, not this subject's own counters (7 left / 9 used).
    const member = {
      id: 9601, ScheduleMode: 'count', payment_type: 'session', PackageID: 11, sessions_purchased: 16, remaining_sessions: 7, sessions_used: 9,
      package_total_sessions: 16, package_remaining_sessions: 0, package_used_sessions: 18,
    };
    expect(display.getUsedSessions(member)).toBe(18);
    expect(display.displayRemainingSessions(member)).toBe(0);
    // Single contract: both numbers as sent.
    const single = { id: 9601, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 10, remaining_sessions: 4, sessions_used: 5 };
    expect(display.getUsedSessions(single)).toBe(5);
    expect(display.displayRemainingSessions(single)).toBe(4);
    // Not sent: unknown, even though three attended rows are loaded.
    const unsent = { id: 9601, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 10 };
    expect(display.getUsedSessions(unsent)).toBeNull();
    expect(display.displayRemainingSessions(unsent)).toBeNull();
    expect(display.displayRemainingSessions({ ...unsent, PackageID: 11 })).toBeNull();
    // An explicit null is not sent either; a real 0 is 0.
    const nulls = { ...unsent, remaining_sessions: null, RemainingSessions: null, sessions_used: null, package_remaining_sessions: null, package_used_sessions: null };
    for (const course of [nulls, { ...nulls, PackageID: 11 }]) {
      expect(display.getUsedSessions(course)).toBeNull();
      expect(display.displayRemainingSessions(course)).toBeNull();
    }
    expect(display.displayRemainingSessions({ ...nulls, PackageID: 11, package_remaining_sessions: 0 })).toBe(0);
    expect(display.displayRemainingSessions({ ...nulls, remaining_sessions: 0 })).toBe(0);
  });

  it('keeps the shared package overuse warning when a member has only a projected date', () => {
    const course = {
      id: 9501, ScheduleMode: 'count', payment_type: 'session', package_id: 11,
      package_total_sessions: 4, package_remaining_sessions: 0, package_used_sessions: 5,
    };
    const projected = createSessionViewModel({ kind: 'projected', studentClassId: course.id, date: '2026-12-02' });
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ [course.id]: [projected] }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });

    expect(display.getSessionPlanningStatus(course)).toMatchObject({
      code: 'package_overused', counts: { overBy: 1 },
    });
  });

  it('renders a scheduled row as gray 預排 after a count course reaches its cap', () => {
    const course = {
      id: 4201,
      ScheduleMode: 'count',
      payment_type: 'session',
      sessions_purchased: 8,
      remaining_sessions: 0,
    };
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({
        4201: [sessionViewModelFromClassSessionsRow({
          id: 18,
          student_class_id: 4201,
          session_date: '2026-09-10',
          start_time: '18:00',
          end_time: '20:00',
          status: 'scheduled',
        })],
      }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });

    expect(display.getSessionState(course, '2026-09-10', 18)).toEqual({
      label: '預排',
      className: 'scheduled-capacity-full',
    });
  });

  it('projects only upcoming effective sessions with bounded overflow and stable cache', () => {
    const course = { id: 91 };
    const rows = [
      { id: 1, student_class_id: 91, session_date: '2026-09-18', start_time: '10:00', end_time: '11:00', status: 'scheduled' },
      { id: 2, student_class_id: 91, session_date: '2026-09-19', start_time: '09:00', end_time: '10:00', status: 'scheduled' },
      { id: 3, student_class_id: 91, session_date: '2026-09-19', start_time: '14:00', end_time: '15:00', status: 'scheduled' },
      { id: 4, student_class_id: 91, session_date: '2026-09-20', start_time: '09:00', end_time: '10:00', status: 'scheduled' },
      { id: 5, student_class_id: 91, session_date: '2026-09-21', start_time: '09:00', end_time: '10:00', status: 'leave' },
      { id: 6, student_class_id: 91, session_date: '2026-09-22', start_time: '09:00', end_time: '10:00', status: 'leave_adjusted' },
      { id: 7, student_class_id: 91, session_date: '2026-09-23', start_time: '09:00', end_time: '10:00', status: 'excused' },
      { id: 8, student_class_id: 91, session_date: '2026-09-24', start_time: '09:00', end_time: '10:00', status: 'cancelled', note: 'cancelled-duplicate-reschedule-placeholder' },
    ];
    const sessionsByCourse = ref({ 91: rows.map(sessionViewModelFromClassSessionsRow) });
    const before = JSON.stringify(sessionsByCourse.value);
    const display = useCourseSessionsDisplay({
      sessionsByCourse,
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });
    const preview = display.upcomingSessionPreview(course, { todayYmd: '2026-09-19', limit: 3 });
    expect(preview.visible.map((unit) => unit.id)).toEqual([2, 3, 4]);
    expect(preview.total).toBe(3);
    expect(preview.overflow).toBe(0);
    expect(JSON.stringify(sessionsByCourse.value)).toBe(before);
    expect(display.upcomingSessionPreview(course, { todayYmd: 'bad', limit: 3 })).toEqual({ visible: [], total: 0, overflow: 0 });
  });

  it('keeps same-day rows and reports overflow beyond the requested limit', () => {
    const course = { id: 92 };
    const sessionsByCourse = ref({ 92: [
      { id: 21, studentClassId: 92, date: '2026-09-19', startTime: '09:00', endTime: '10:00', status: 'scheduled' },
      { id: 22, studentClassId: 92, date: '2026-09-19', startTime: '14:00', endTime: '15:00', status: 'scheduled' },
      { id: 23, studentClassId: 92, date: '2026-09-20', startTime: '09:00', endTime: '10:00', status: 'scheduled' },
    ] });
    const display = useCourseSessionsDisplay({
      sessionsByCourse,
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });
    const preview = display.upcomingSessionPreview(course, { todayYmd: '2026-09-19', limit: 2 });
    expect(preview.visible.map((unit) => unit.id)).toEqual([21, 22]);
    expect(preview.total).toBe(3);
    expect(preview.overflow).toBe(1);
  });

  it('reports effective-date fetch success and failure explicitly', async () => {
    const fetchSessionDatesFn = vi.fn().mockResolvedValueOnce({ byClass: {} }).mockRejectedValueOnce(new Error('offline'));
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({}),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      fetchSessionDatesFn,
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });
    const course = { id: 1, first_class_date: '2026-09-01', sessions_purchased: 4, days_of_week: [1] };
    expect(await display.loadEffectiveSessionDates([course], 'token')).toBe(true);
    expect(await display.loadEffectiveSessionDates([course], 'token')).toBe(false);
  });
});

describe('lesson chip filter (in-app #571)', () => {
  it('keeps only the chips whose own state matches the chosen filter', () => {
    const course = { id: 79, ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 5, SessionCount: 5 };
    const mk = (id, date, status) => sessionViewModelFromClassSessionsRow({
      id, student_class_id: 79, session_date: date, start_time: '10:00', end_time: '12:00', status,
    });
    const display = useCourseSessionsDisplay({
      sessionsByCourse: ref({ 79: [
        mk(1, '2026-08-01', 'attended'),
        mk(2, '2026-08-08', 'leave'),
        mk(3, '2026-08-15', 'absent'),
        mk(4, '2026-08-22', 'scheduled'),
      ] }),
      completedSessionDatesByCourse: ref({}),
      fetchClassSessionsFn: vi.fn(),
      supabase: { auth: { getSession: vi.fn() } },
      branchId: ref(1),
    });
    const ids = (filter) => display.filteredSessionUnits(course, filter).map((u) => u.id);
    expect(ids('all')).toEqual(display.primarySessionUnits(course).map((u) => u.id));
    expect(ids('done')).toEqual([1]);
    expect(ids('leave')).toEqual([2, 3]);
    expect(ids('upcoming')).toEqual([4]);
  });

  it('never files a cancelled or unknown chip under 已上 or 請假', () => {
    expect(sessionChipGroup('cancelled')).toBe('cancelled');
    expect(sessionChipGroup('leave-requested')).toBe('leave');
    expect(sessionChipGroup('over-quota')).toBe('upcoming');
    expect(sessionChipGroup('')).toBe('upcoming');
  });
});
