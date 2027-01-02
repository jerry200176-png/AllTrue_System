import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { askConfirm } from '../../useConfirmDialog';
import { useSessionEditFlow } from '../useSessionEditFlow';

vi.mock('../../useConfirmDialog', () => ({ askConfirm: vi.fn(async () => true) }));

// Regression coverage for #942 (in-app #177): clicking a session chip whose real
// ClassSession is missing from the local cache (duplicate / overlapping sessions or
// a stale load) used to dead-end on "此堂次資料尚未載入". openSessionEdit must now
// reload the course's sessions and retry before alerting.

function makeRow(overrides = {}) {
  return {
    id: 555,
    studentClassId: 42,
    startTime: '16:00',
    endTime: '18:00',
    status: 'scheduled',
    teacherId: 7,
    teacherName: 'T',
    attendanceSignInAt: null,
    learningRecordStatus: '',
    note: '',
    sessionCharge: 1000,
    contractRate: 1000,
    contractSessionDuration: 120,
    contractRateUnit: 'session',
    ...overrides,
  };
}

function buildFlow(deps = {}) {
  return useSessionEditFlow({
    supabase: { auth: { getSession: vi.fn().mockResolvedValue({ data: { session: { access_token: 't' } } }) } },
    branchId: { value: 16 },
    computeEndTime: vi.fn(),
    normalizeTo30Min: vi.fn(),
    dayOfWeekFromDate: vi.fn(),
    formatAttendanceTooltipTime: () => '',
    updateLocalSessionRow: vi.fn(),
    ensureCompletedSessionDatesLoaded: vi.fn(),
    displaySessions: () => [],
    todayYmd: { value: '2026-06-27' },
    rescheduleCourse: vi.fn(),
    rescheduleForm: { value: {} },
    fetchMakeupSlots: vi.fn(),
    loadCourses: vi.fn(),
    openQuickAddSessionModal: vi.fn(),
    ...deps,
  });
}

describe('openSessionEdit reload-on-miss (#177)', () => {
  beforeEach(() => {
    vi.spyOn(globalThis, 'alert').mockImplementation(() => {});
  });

  it('reloads the course and opens the modal when the row is initially missing', async () => {
    const course = { id: 42, student_name: '沈宇璿', subject: '化學', duration_hours: 2 };
    let loaded = false;
    const getSessionDisplayRow = vi.fn(() => (loaded ? makeRow() : null));
    const reloadCourseSessions = vi.fn(async () => { loaded = true; return true; });

    const flow = buildFlow({
      getSessionDisplayRow,
      reloadCourseSessions,
      getSessionRowsForDate: () => [],
    });

    await flow.openSessionEdit(course, '2026-06-27', 555, { id: 555, startTime: '16:00' });

    expect(reloadCourseSessions).toHaveBeenCalledTimes(1);
    expect(globalThis.alert).not.toHaveBeenCalled();
    expect(flow.showSessionEditModal.value).toBe(true);
    expect(flow.sessionEditForm.value.session_id).toBe(555);
  });

  it('falls back to start_time match among reloaded rows when id does not resolve', async () => {
    const course = { id: 42, duration_hours: 2 };
    const rowAt16 = makeRow({ id: 901, startTime: '16:00' });
    let loaded = false;
    const getSessionDisplayRow = vi.fn(() => null); // id never resolves
    const reloadCourseSessions = vi.fn(async () => { loaded = true; return true; });
    const getSessionRowsForDate = vi.fn(() => (loaded ? [makeRow({ id: 900, startTime: '18:00' }), rowAt16] : []));

    const flow = buildFlow({ getSessionDisplayRow, reloadCourseSessions, getSessionRowsForDate });

    await flow.openSessionEdit(course, '2026-06-27', 0, { id: 901, startTime: '16:00', isProjected: false });

    expect(globalThis.alert).not.toHaveBeenCalled();
    expect(flow.showSessionEditModal.value).toBe(true);
    expect(flow.sessionEditForm.value.session_id).toBe(901);
  });

  it('opens resolve dialog instead of alert when reload cannot resolve', async () => {
    const course = { id: 42, duration_hours: 2, payment_type: 'session' };
    const flow = buildFlow({
      getSessionDisplayRow: vi.fn(() => null),
      reloadCourseSessions: vi.fn(async () => true),
      getSessionRowsForDate: () => [],
    });

    await flow.openSessionEdit(course, '2026-06-27', 555, { id: 555, startTime: '16:00', isProjected: false });

    expect(globalThis.alert).not.toHaveBeenCalled();
    expect(flow.showSessionEditModal.value).toBe(false);
    expect(flow.chipActionDialog.value?.kind).toBe('resolve_retry');
  });
});

describe('moving a concrete lesson', () => {
  it.each(['branch', 'lesson', 'slot'])('does not move a previous lesson after the confirmed %s changed', async kind => {
    const post = vi.spyOn(globalThis, 'fetch').mockResolvedValue({ ok: true, json: async () => ({ committed: true }) });
    const branchId = { value: 16 };
    const flow = buildFlow({ branchId, unifiedLessonChange: true, getSessionDisplayRow: () => makeRow() });
    try {
      await flow.openSessionEdit({ id: 42, duration_hours: 2 }, '2026-11-26', 555);
      flow.startSessionReschedule();
      expect(flow.sessionEditForm.value.new_date).toBe('2026-11-26');
      flow.sessionEditForm.value.new_date = '2026-11-27';
      askConfirm.mockImplementationOnce(async () => {
        if (kind === 'branch') branchId.value = 42;
        if (kind === 'lesson') flow.closeSessionEdit();
        if (kind === 'slot') flow.sessionEditForm.value.new_start = '18:30';
        return true;
      });
      await flow.doSessionReschedule();
      expect(post).not.toHaveBeenCalled();
    } finally {
      post.mockRestore();
    }
  });

  it.each([
    ['16:30', '17:30', '19:00', '20:00'],
    ['16:30', '17:15', '19:00', '19:45'],
    ['16:15', '17:15', '16:15', '17:15'],
  ])('keeps the duration of a %s–%s lesson when moving to %s', async (oldStart, oldEnd, newStart, newEnd) => {
    vi.spyOn(globalThis, 'alert').mockImplementation(() => {});
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async (url) => {
      if (url !== '/api/v1/learning-records/reschedule-session') {
        throw new Error('Unexpected request');
      }
      return { ok: true, json: async () => ({ committed: true }) };
    });

    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-11-26T09:00:00+08:00'));
    try {
      const flow = buildFlow({
        getSessionDisplayRow: () => makeRow({
          startTime: oldStart, endTime: oldEnd, contractRateUnit: 'hour',
        }),
      });

      await flow.openSessionEdit({ id: 42, duration_hours: 2 }, '2026-11-26', 555);
      flow.startSessionReschedule();
      flow.sessionEditForm.value.new_date = '2026-11-27';
      flow.sessionEditForm.value.new_start = newStart;
      await flow.doSessionReschedule();

      expect(askConfirm).toHaveBeenLastCalledWith(expect.objectContaining({
        message: expect.stringContaining(`2026-11-27 ${newStart}~${newEnd}`),
      }));
      const [request] = fetchSpy.mock.calls.filter(([url]) => url === '/api/v1/learning-records/reschedule-session');
      expect(JSON.parse(request[1].body)).toMatchObject({
        old_date: '2026-11-26', old_start_time: oldStart,
        new_date: '2026-11-27', start_time: newStart, end_time: newEnd,
      });
    } finally {
      vi.useRealTimers();
      fetchSpy.mockRestore();
    }
  });

  it('does not submit when the lesson would end on a different day', async () => {
    askConfirm.mockClear();
    const fetchSpy = vi.spyOn(globalThis, 'fetch');
    try {
      const flow = buildFlow({ getSessionDisplayRow: () => makeRow() });
      await flow.openSessionEdit({ id: 42, duration_hours: 2 }, '2026-11-26', 555);
      flow.startSessionReschedule();
      flow.sessionEditForm.value.new_date = '2026-11-27';
      flow.sessionEditForm.value.new_start = '22:00';
      await flow.doSessionReschedule();
      expect(askConfirm).not.toHaveBeenCalled();
      expect(fetchSpy).not.toHaveBeenCalled();
    } finally {
      fetchSpy.mockRestore();
    }
  });
});

describe('openSessionEdit projected capability (F4)', () => {
  beforeEach(() => {
    vi.spyOn(globalThis, 'alert').mockImplementation(() => {});
    vi.spyOn(globalThis, 'fetch').mockResolvedValue({
      ok: true,
      json: async () => ({
        session: {
          id: 999, student_class_id: 42, session_date: '2026-08-10',
          start_time: '18:00', end_time: '20:00', status: 'scheduled',
        },
      }),
    });
  });

  it('count-mode projected chip does not call ensure-projected', async () => {
    const openQuickAddSessionModal = vi.fn();
    const course = { id: 42, payment_type: 'session', ScheduleMode: 'count', PackageID: 115, duration_hours: 2 };
    const flow = buildFlow({
      openQuickAddSessionModal,
      getSessionDisplayRow: vi.fn(() => null),
      reloadCourseSessions: vi.fn(async () => true),
      getSessionRowsForDate: () => [],
    });
    await flow.openSessionEdit(course, '2026-08-10', 0, { isProjected: true, startTime: '18:00', endTime: '20:00' });
    expect(globalThis.fetch).not.toHaveBeenCalled();
    expect(flow.chipActionDialog.value?.kind).toBe('projected_quick_add');
    await flow.confirmChipActionDialog();
    expect(openQuickAddSessionModal).toHaveBeenCalledWith(course, expect.objectContaining({
      date: '2026-08-10', startTime: '18:00', source: 'projected_count_chip',
    }));
  });

  it('paused course projected chip explains the pause instead of blaming count mode', async () => {
    const course = { id: 42, payment_type: 'session', ScheduleMode: 'count', Stop: 1, duration_hours: 2 };
    const flow = buildFlow({
      getSessionDisplayRow: vi.fn(() => null),
      reloadCourseSessions: vi.fn(async () => true),
      getSessionRowsForDate: () => [],
    });
    await flow.openSessionEdit(course, '2026-08-10', 0, { isProjected: true, startTime: '18:00', endTime: '20:00' });
    expect(flow.chipActionDialog.value?.message).toBe('課程暫停中，恢復後才會排課；這個日期不會上課。');
    expect(flow.chipActionDialog.value?.message).not.toContain('堂數制');
  });

  it.each([
    ['Stop=1', { Stop: 1 }],
    ['Supabase fallback status=inactive', { status: 'inactive' }],
  ])('paused course (%s) dialog is informational only and never quick-adds', async (_n, extra) => {
    const openQuickAddSessionModal = vi.fn();
    const course = { id: 42, payment_type: 'session', ScheduleMode: 'count', duration_hours: 2, ...extra };
    const flow = buildFlow({
      openQuickAddSessionModal,
      getSessionDisplayRow: vi.fn(() => null),
      reloadCourseSessions: vi.fn(async () => true),
      getSessionRowsForDate: () => [],
    });
    await flow.openSessionEdit(course, '2026-08-10', 0, { isProjected: true, startTime: '18:00', endTime: '20:00' });
    const dlg = flow.chipActionDialog.value;
    expect(dlg.message).toContain('課程暫停中');
    expect(dlg.primaryLabel).toBe('知道了');
    expect(dlg.secondaryLabel).toBe('');
    await flow.confirmChipActionDialog();
    expect(openQuickAddSessionModal).not.toHaveBeenCalled();
    expect(flow.chipActionDialog.value).toBeNull();
  });

  describe('paused monthly course 預排 cancel (in-app #340)', () => {
    const paused = { id: 42, payment_type: 'monthly', ScheduleMode: 'date', Stop: 1, closed_reason: null, duration_hours: 2 };
    const chip = { isProjected: true, startTime: '18:00', endTime: '20:00' };
    const open = (course, deps = {}) => {
      const flow = buildFlow({
        getSessionDisplayRow: vi.fn(() => null),
        reloadCourseSessions: vi.fn(async () => true),
        getSessionRowsForDate: () => [],
        ...deps,
      });
      return flow.openSessionEdit(course, '2026-08-10', 0, chip).then(() => flow);
    };

    it('offers a cancel action and posts cancel:true to ensure-projected, then reloads', async () => {
      const loadCourses = vi.fn();
      globalThis.fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ message: '已取消這一堂預排' }) });
      const flow = await open(paused, { loadCourses });
      expect(flow.chipActionDialog.value).toMatchObject({ kind: 'projected_paused_cancel', primaryLabel: '取消這一堂', secondaryLabel: '返回' });
      await flow.confirmChipActionDialog();
      const [url, init] = globalThis.fetch.mock.calls.at(-1);
      expect(url).toBe('/api/v1/class-sessions/ensure-projected');
      expect(JSON.parse(init.body)).toMatchObject({ student_class_id: 42, session_date: '2026-08-10', cancel: true });
      expect(loadCourses).toHaveBeenCalled();
      expect(flow.chipActionDialog.value).toBeNull();
    });

    it('keeps the dialog open and does not reload when the backend refuses', async () => {
      const loadCourses = vi.fn();
      globalThis.fetch.mockResolvedValueOnce({ ok: false, status: 422, json: async () => ({ message: '指定日期不符合此課程固定時段' }) });
      const flow = await open(paused, { loadCourses });
      await flow.confirmChipActionDialog();
      expect(loadCourses).not.toHaveBeenCalled();
      expect(flow.chipActionDialog.value?.kind).toBe('projected_paused_cancel');
    });

    it.each([
      ['closed (has closed_reason)', { closed_reason: 'completed' }],
      ['count mode', { ScheduleMode: 'count' }],
      ['manual occurrence', { scheduling_policy: 'manual_occurrence' }],
    ])('stays informational for %s', async (_n, extra) => {
      const flow = await open({ ...paused, ...extra });
      expect(flow.chipActionDialog.value?.kind).toBe('projected_paused_info');
      expect(flow.chipActionDialog.value?.primaryLabel).toBe('知道了');
    });
  });

  it('monthly date-mode projected chip still materializes', async () => {
    const flow = buildFlow({
      getSessionDisplayRow: vi.fn(() => null),
      reloadCourseSessions: vi.fn(async () => true),
      getSessionRowsForDate: () => [],
      updateLocalSessionRow: vi.fn(),
    });
    await flow.openSessionEdit(
      { id: 42, payment_type: 'monthly', ScheduleMode: 'date', duration_hours: 2 },
      '2026-08-10', 0, { isProjected: true, startTime: '18:00', endTime: '20:00' },
    );
    expect(globalThis.fetch).toHaveBeenCalledWith(
      '/api/v1/class-sessions/ensure-projected',
      expect.objectContaining({ method: 'POST' }),
    );
    expect(flow.showSessionEditModal.value).toBe(true);
  });

  it('shows the backend rejection reason when projected-session materialization fails', async () => {
    globalThis.fetch.mockResolvedValueOnce({
      ok: false,
      json: async () => ({ message: '指定日期不符合此課程固定時段' }),
    });
    const flow = buildFlow({
      getSessionDisplayRow: vi.fn(() => null),
      reloadCourseSessions: vi.fn(async () => true),
      getSessionRowsForDate: () => [],
    });

    await flow.openSessionEdit(
      { id: 42, payment_type: 'monthly', ScheduleMode: 'date', duration_hours: 2 },
      '2026-08-10', 0, { isProjected: true, startTime: '18:00', endTime: '20:00' },
    );

    expect(flow.chipActionDialog.value).toMatchObject({
      kind: 'resolve_retry',
      title: '無法建立可編輯堂次',
    });
    expect(flow.chipActionDialog.value?.message).toContain('指定日期不符合此課程固定時段');
  });
});

describe('cancel leave from a session (#6359)', () => {
  const preview = '/api/v1/schedules/leave-cascade-preview';
  const submit = '/api/v1/schedules/undo-leave-by-session';
  const available = { action: 'undo_leave', available: true };
  const blocked = { code: 'undo_leave_blocked', message: '後續堂次 2026-12-22 16:00 已有點名紀錄' };
  const response = (body, ok = true) => ({ ok, status: ok ? 200 : 422, json: async () => body });
  let flow, send, branchId, loadCourses, notify;

  beforeEach(async () => {
    vi.spyOn(globalThis, 'alert').mockImplementation(() => {});
    askConfirm.mockClear();
    send = vi.spyOn(globalThis, 'fetch').mockReset();
    branchId = { value: 16 };
    loadCourses = vi.fn();
    notify = vi.fn();
    flow = buildFlow({ branchId, loadCourses, notify, getSessionDisplayRow: (_, __, id) => makeRow({ id, status: 'leave' }) });
    await flow.openSessionEdit({ id: 42 }, '2026-12-15', 555);
  });
  afterEach(() => vi.restoreAllMocks());

  it('checks on demand and explains a locked lesson without confirming or mutating it', async () => {
    expect(send).not.toHaveBeenCalled();
    send.mockResolvedValueOnce(response(blocked, false));
    await flow.doStatusChange('scheduled');
    expect(send.mock.calls.map(([url]) => url)).toEqual([preview]);
    expect(JSON.parse(send.mock.calls[0][1].body)).toEqual({ action: 'undo_leave', class_session_id: 555 });
    expect(askConfirm).not.toHaveBeenCalled();
    expect(flow.sessionEditForm.value.leaveUndoIssue).toMatchObject({ message: blocked.message, canRequestReview: true });
    expect(flow.canTransitionTo('attended')).toBe(false);
    expect(flow.sessionEditSubmitting.value).toBe(false);
  });

  it.each(['closed', 'another lesson', 'campus'])('discards a stale preview after %s', async (change) => {
    let finish;
    send.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    const pending = flow.doStatusChange('scheduled');
    await vi.waitFor(() => expect(send).toHaveBeenCalledOnce());
    if (change === 'closed') flow.closeSessionEdit();
    if (change === 'another lesson') await flow.openSessionEdit({ id: 42 }, '2026-12-22', 556);
    if (change === 'campus') branchId.value++;
    finish(response(available));
    await pending;
    expect(askConfirm).not.toHaveBeenCalled();
    expect(send).toHaveBeenCalledOnce();
    expect(flow.sessionEditForm.value.leaveUndoIssue).toBeFalsy();
  });

  it('fails closed on a mismatched or failed preview and can retry', async () => {
    send.mockResolvedValueOnce(response({ available: true })).mockRejectedValueOnce(new Error('offline'));
    await flow.doStatusChange('scheduled');
    await flow.doStatusChange('scheduled');
    expect(askConfirm).not.toHaveBeenCalled();
    expect(flow.sessionEditForm.value.leaveUndoIssue.message).toContain('再試');
    expect(flow.sessionEditForm.value.leaveUndoIssue.canRequestReview).toBeFalsy();
    askConfirm.mockResolvedValueOnce(false);
    send.mockResolvedValueOnce(response(available));
    await flow.doStatusChange('scheduled');
    expect(askConfirm).toHaveBeenCalledOnce();
    expect(flow.sessionEditForm.value.leaveUndoIssue).toBeFalsy();
    expect(send.mock.calls.map(([url]) => url)).toEqual([preview, preview, preview]);
  });

  it.each([
    {}, available, { class_sessions: [{ id: 554, Status: 'scheduled' }] },
    { class_sessions: [{ id: 555, Status: 'leave' }] },
  ])('does not claim a successful write without a matching scheduled lesson %j', async (receipt) => {
    send.mockResolvedValueOnce(response(available)).mockResolvedValueOnce(response(receipt));
    await flow.doStatusChange('scheduled');
    expect(send.mock.calls.map(([url]) => url)).toEqual([preview, submit]);
    expect(flow.showSessionEditModal.value).toBe(true);
    expect(flow.sessionEditForm.value.leaveUndoIssue.message).toContain('重新整理');
  });

  it('accepts the matching lesson in a course even when it is not the first row', async () => {
    send.mockResolvedValueOnce(response(available)).mockResolvedValueOnce(response({
      class_sessions: [{ id: 554, Status: 'leave' }, { id: 555, Status: 'scheduled' }], message: '已取消請假',
    }));
    await flow.doStatusChange('scheduled');
    expect(flow.showSessionEditModal.value).toBe(false);
    expect(notify).toHaveBeenCalledWith(expect.objectContaining({ title: '已取消請假', variant: 'success' }));
    expect(loadCourses).toHaveBeenCalledOnce();
  });

  it('explains the missing tail before confirmation and keeps the instruction on a verified undo', async () => {
    send.mockResolvedValueOnce(response({ ...available, warning: 'tail_missing' })).mockResolvedValueOnce(response({
      class_sessions: [{ id: 555, Status: 'scheduled' }], warning: 'tail_missing',
    }));
    await flow.doStatusChange('scheduled');
    expect(askConfirm).toHaveBeenCalledWith(expect.objectContaining({ message: expect.stringContaining('只恢復這堂課') }));
    expect(notify).toHaveBeenCalledWith(expect.objectContaining({ variant: 'info', description: expect.stringContaining('剩餘堂數') }));
  });

  it.each(['close', 'switch', 'campus'])('refreshes committed data without taking over another modal after %s', async (change) => {
    let finish;
    send.mockResolvedValueOnce(response(available))
      .mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
    const pending = flow.doStatusChange('scheduled');
    await vi.waitFor(() => expect(send).toHaveBeenCalledTimes(2));
    if (change === 'close') flow.closeSessionEdit();
    if (change === 'switch') await flow.openSessionEdit({ id: 42 }, '2026-12-22', 556);
    if (change === 'campus') branchId.value++;
    finish(response({ class_sessions: [{ id: 555, Status: 'scheduled' }] }));
    await pending;
    expect(loadCourses).toHaveBeenCalledTimes(change === 'campus' ? 0 : 1);
    expect(globalThis.alert).not.toHaveBeenCalled();
    expect(notify).not.toHaveBeenCalled();
    if (change === 'switch') {
      expect(flow.showSessionEditModal.value).toBe(true);
      expect(flow.sessionEditForm.value.session_id).toBe(556);
    }
  });

  it('coalesces double clicks and shows the latest blocker if attendance changed after confirmation', async () => {
    send.mockResolvedValueOnce(response(available)).mockResolvedValueOnce(response(blocked, false));
    await Promise.all([flow.doStatusChange('scheduled'), flow.doStatusChange('scheduled')]);
    expect(askConfirm).toHaveBeenCalledOnce();
    expect(send.mock.calls.map(([url]) => url)).toEqual([preview, submit]);
    expect(JSON.parse(send.mock.calls[1][1].body)).toEqual({ class_session_id: 555 });
    expect(flow.sessionEditForm.value.leaveUndoIssue.message).toBe(blocked.message);
    expect(flow.showSessionEditModal.value).toBe(true);
  });
});

describe('取消這一堂、保留合約 (#6686)', () => {
  const lesson = { id: 555, student_class_id: 42, session_date: '2098-01-21', start_time: '16:00', end_time: '18:00', status: 'scheduled' };
  let flow, send, notify, release, branchId;
  beforeEach(async () => {
    vi.spyOn(globalThis, 'alert').mockImplementation(() => {});
    askConfirm.mockClear();
    send = vi.spyOn(globalThis, 'fetch').mockReset().mockResolvedValue({ ok: true, json: async () => ({}) });
    notify = vi.fn();
    branchId = { value: 16 };
    const ticket = new Promise(r => { release = () => r({ data: { session: { access_token: 'synthetic' } } }); });
    flow = buildFlow({ branchId, notify, supabase: { auth: { getSession: () => ticket } },
      getSessionDisplayRow: (_, __, id) => makeRow({ id }) });
    await flow.openSessionEdit({ id: 42 }, lesson.session_date, lesson.id);
  });
  afterEach(() => vi.restoreAllMocks());
  it('從二擇一確認後僅送出單堂快照，連點也只送一次', async () => {
    const first = flow.doStatusChange('cancelled', { ...lesson, ignored: 'irrelevant' });
    const next = flow.doStatusChange('cancelled', lesson);
    release();
    await Promise.all([first, next]);
    expect(askConfirm).not.toHaveBeenCalled();
    const { id, ...expected } = lesson;
    const writes = send.mock.calls.filter(([, options]) => options.method === 'PATCH');
    expect(writes).toHaveLength(1);
    expect(writes[0][0]).toBe('/api/v1/class-sessions/' + id);
    expect(JSON.parse(writes[0][1].body)).toEqual({ status: 'cancelled', reason: '', expected });
    expect(flow.showSessionEditModal.value).toBe(false);
    expect(notify).toHaveBeenCalledOnce();
  });
  it.each(['關閉', '切校', '改時段', '換堂', '合約改變'])('取登入狀態時%s不得再送出', async change => {
    const writing = flow.doStatusChange('cancelled', lesson);
    if (change === '關閉') flow.closeSessionEdit();
    if (change === '切校') branchId.value++;
    if (change === '換堂') await flow.openSessionEdit({ id: 42 }, lesson.session_date, 556);
    if (change === '改時段') flow.sessionEditForm.value.start_time = '16:30';
    if (change === '合約改變') flow.sessionEditForm.value.student_class_id = 43;
    release();
    await writing;
    expect(send).not.toHaveBeenCalled();
    expect(notify).not.toHaveBeenCalled();
  });
  it('不能把取消確認拿來改成到課', async () => {
    release();
    await flow.doStatusChange('attended', lesson);
    expect(send).not.toHaveBeenCalled();
    expect(notify).not.toHaveBeenCalled();
  });
});
