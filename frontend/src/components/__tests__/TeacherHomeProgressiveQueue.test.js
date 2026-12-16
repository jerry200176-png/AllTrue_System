import { describe, it, expect, vi } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { teacherWorkQueuePhase } from '../../lib/teacherWorkQueuePresentation.js';
import { localTodayYmd } from '../../lib/learningRecordDate.js';
import { ymdInTaipei } from '../../lib/sessionDates.js';
import TeacherHomePage from '../../pages/TeacherHomePage.vue';
import { fetchClassSessions, fetchClassSessionsProjection } from '../../lib/classSessionsApi';

vi.mock('../../supabase', () => ({
  supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'test-token' } } }) } },
}));
vi.mock('../../lib/classSessionsApi', () => ({
  fetchClassSessions: vi.fn(),
  fetchClassSessionsProjection: vi.fn(),
}));
vi.mock('../../lib/adoptionTelemetry', () => ({ trackAdoptionEvent: vi.fn() }));

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/TeacherHomePage.vue'), 'utf8');

describe('Teacher Home progressive work queue', () => {
  it('counts teacher leave cases once and never announces an all-clear during read failure or recovery', async () => {
    fetchClassSessions.mockResolvedValue({ items: [] });
    fetchClassSessionsProjection.mockResolvedValue({ items: [] });
    const read = vi.fn().mockResolvedValueOnce({ ok: false, status: 503 })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [42, 43].map(id => ({ id, status: 'teacher_pending' })) }) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [] }) });
    const originalFetch = globalThis.fetch;
    globalThis.fetch = vi.fn(async (url) => {
      if (url.endsWith('/leave-cases/pending')) return read();
      return { ok: true, json: async () => url.endsWith('/me/today-attendance')
        ? { api_kind: 'teacher_today_attendance', date: ymdInTaipei(), projected_count: 0, data: [] }
        : { status: 'no_record' } };
    });
    const wrapper = mount(TeacherHomePage, {
      props: { userId: 7, branchId: 1, teacherBranchIds: [1], userRole: 'teacher' },
      global: { stubs: { ReportDiscrepancyModal: true } },
    });
    try {
      await flushPromises();
      const queue = wrapper.get('#teacher-work-queue');
      const companion = wrapper.get('#teacher-companion-title');
      expect(queue.text()).not.toContain('今天沒有待完成工作');
      expect(companion.text()).not.toContain('今天的課務完成了');
      const calls = globalThis.fetch.mock.calls.length;
      await queue.get('button').trigger('click');
      await flushPromises();
      expect(queue.text()).toContain('2 項');
      expect(queue.text()).toContain('查看請假');
      expect(queue.text()).not.toContain('期限：今天');
      expect(globalThis.fetch).toHaveBeenCalledTimes(calls + 1);
      expect(companion.text()).not.toContain('今天的課務完成了');
      await queue.get('.th-next-action__cta').trigger('click');
      expect(read).toHaveBeenCalledTimes(2);
      await wrapper.get('button[aria-label="重新整理"]').trigger('click');
      await flushPromises();
      expect(read).toHaveBeenCalledTimes(3);
      expect(queue.text()).toContain('今天沒有待完成工作');
      expect(companion.text()).toContain('今天的課務完成了');
    } finally {
      wrapper.unmount();
      globalThis.fetch = originalFetch;
    }
  });

  it('keeps critical sources and critical errors fail-closed', () => {
    expect(teacherWorkQueuePhase({ criticalLoading: true, supplementalLoading: true, taskCount: 1 })).toBe('loading');
    expect(teacherWorkQueuePhase({ criticalLoading: true, taskCount: 1, hasError: true })).toBe('error');
    expect(teacherWorkQueuePhase({ hasError: true, taskCount: 0 })).toBe('error');
  });

  it('reveals known actions while supplemental sources are pending without a false all-clear', () => {
    expect(teacherWorkQueuePhase({ supplementalLoading: true, taskCount: 2 })).toBe('partial');
    expect(teacherWorkQueuePhase({ supplementalLoading: true, taskCount: 0 })).toBe('loading');
    expect(teacherWorkQueuePhase({ taskCount: 2 })).toBe('ready');
    expect(teacherWorkQueuePhase({ taskCount: 0 })).toBe('empty');
  });

  it('wires the progressive phase into the actual queue and labels provisional order/count', () => {
    expect(source).toContain('teacherWorkQueuePhase({');
    expect(source).toContain('criticalLoading: loadingAttendance.value || (currentWeekState.value.loading && currentWeekState.value.sessions === null)');
    expect(source).toContain('supplementalLoading: loadingOverdue.value || awaitingReplyLoading.value');
    expect(source).toContain("teacherTasksPhase.value === 'partial'");
    expect(source).toContain('至少 ${teacherTaskCount} 項');
    expect(source).toContain('其他待辦仍在整理，項目與順序可能變動。');
    expect(source).toContain("teacherTasksProgressive ? '已載入，可先做' : '現在先做'");
  });

  it('renders a real attendance action while overdue reminders are still pending', async () => {
    let finishOverdue;
    const overdue = new Promise((resolve) => { finishOverdue = resolve; });
    const todayYmd = ymdInTaipei();
    fetchClassSessions.mockReturnValue(overdue);
    fetchClassSessionsProjection.mockResolvedValue({ items: [] });
    const originalFetch = globalThis.fetch;
    globalThis.fetch = vi.fn(async (url) => ({
      ok: true,
      json: async () => url.endsWith('/me/today-attendance')
        ? { api_kind: 'teacher_today_attendance', date: todayYmd, projected_count: 0, data: [{
          id: 17, status: 'scheduled', session_date: todayYmd, start_time: '10:00', end_time: '12:00', student_name: '測試學生', subject_name: '數學',
        }] }
        : url.includes('awaiting-reply-count') ? { awaiting_reply_count: 0 } : { status: 'no_record' },
    }));

    const wrapper = mount(TeacherHomePage, {
      props: { branchId: 9, teacherBranchIds: [9], userRole: 'teacher' },
      global: { stubs: { ReportDiscrepancyModal: true } },
    });
    try {
      await flushPromises();
      const queue = wrapper.get('#teacher-work-queue');
      expect(queue.text()).toContain('至少 1 項');
      expect(queue.text()).toContain('其他待辦仍在整理，項目與順序可能變動。');
      expect(queue.text()).toContain('待點名');
      expect(fetchClassSessions.mock.calls.every(([q]) => q.start !== q.end)).toBe(true);
      expect(queue.text()).not.toContain('今天沒有待完成工作');
      await queue.get('.th-next-action__cta').trigger('click');
      expect(wrapper.emitted('navigate')?.[0]).toEqual(['attendance']);

      finishOverdue({ items: [] });
      await flushPromises();
      expect(queue.text()).toContain('1 項');
      expect(queue.text()).not.toContain('其他待辦仍在整理，項目與順序可能變動。');
    } finally {
      wrapper.unmount();
      globalThis.fetch = originalFetch;
    }
  });

  it('keeps the current week from the new campus scope when the earlier projection arrives late', async () => {
    const earlierProjection = Promise.withResolvers();
    const date = localTodayYmd();
    const session = {
      id: 17, studentClassId: 170, studentId: 171, date, startTime: '14:00', endTime: '15:00',
      subjectName: '數學', status: 'scheduled', learningRecordStatus: 'missing',
    };
    fetchClassSessions.mockResolvedValue({ items: [] });
    fetchClassSessionsProjection.mockReset()
      .mockReturnValueOnce(earlierProjection.promise)
      .mockResolvedValueOnce({ items: [{ ...session, studentName: '完整分校名單學生', branchId: 9 }] });
    const originalFetch = globalThis.fetch;
    globalThis.fetch = vi.fn(async (url) => ({ ok: true, json: async () => url.endsWith('/me/today-attendance')
      ? { api_kind: 'teacher_today_attendance', date: ymdInTaipei(), projected_count: 0, data: [] }
      : { status: 'no_record' } }));

    const wrapper = mount(TeacherHomePage, {
      props: { userId: 7, branchId: 1, teacherBranchIds: [1], userRole: 'teacher' },
      global: { stubs: { ReportDiscrepancyModal: true } },
    });
    try {
      await flushPromises();
      expect(fetchClassSessionsProjection).toHaveBeenCalledTimes(1);
      await wrapper.setProps({ teacherBranchIds: [1, 9] });
      await flushPromises();
      expect(fetchClassSessionsProjection).toHaveBeenCalledTimes(2);
      const queue = wrapper.get('#teacher-work-queue');
      const week = wrapper.get('[data-guide="teacher-home-week"]');
      expect(queue.text()).toContain('完整分校名單學生');
      expect(week.text()).toContain('完整分校名單學生');

      earlierProjection.resolve({ items: [{ ...session, studentName: '舊分校名單學生', branchId: 1 }] });
      await flushPromises();
      expect(queue.text()).toContain('完整分校名單學生');
      expect(week.text()).toContain('完整分校名單學生');
      expect(week.text()).not.toContain('舊分校名單學生');
    } finally {
      earlierProjection.resolve({ items: [] });
      wrapper.unmount();
      globalThis.fetch = originalFetch;
    }
  });

  it('keeps a recent schedule retry visible when the app returns to the foreground', async () => {
    const startedAt = Date.now();
    const clock = vi.spyOn(Date, 'now').mockReturnValue(startedAt);
    const visibility = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    fetchClassSessions.mockResolvedValue({ items: [] });
    fetchClassSessionsProjection.mockReset()
      .mockResolvedValueOnce({ items: [] })
      .mockRejectedValue(new Error('Synthetic projection failure'));
    const originalFetch = globalThis.fetch;
    globalThis.fetch = vi.fn(async (url) => ({ ok: true, json: async () => url.endsWith('/me/today-attendance')
      ? { api_kind: 'teacher_today_attendance', date: ymdInTaipei(), projected_count: 0, data: [] }
      : { status: 'no_record' } }));

    const wrapper = mount(TeacherHomePage, {
      props: { userId: 7, branchId: 1, teacherBranchIds: [1], userRole: 'teacher' },
      global: { stubs: { ReportDiscrepancyModal: true } },
    });
    try {
      await flushPromises();
      await wrapper.get('button[aria-label="下一週"]').trigger('click');
      await flushPromises();
      const schedule = wrapper.get('[data-guide="teacher-home-week"]');
      expect(schedule.text()).toContain('無法載入課表，請稍後重試');
      expect(fetchClassSessionsProjection).toHaveBeenCalledTimes(2);

      document.dispatchEvent(new Event('visibilitychange'));
      await flushPromises();
      expect(fetchClassSessionsProjection).toHaveBeenCalledTimes(2);
      expect(schedule.text()).toContain('無法載入課表，請稍後重試');

      clock.mockReturnValue(startedAt + 60_001);
      document.dispatchEvent(new Event('visibilitychange'));
      await flushPromises();
      expect(fetchClassSessionsProjection).toHaveBeenCalledTimes(4);
    } finally {
      wrapper.unmount();
      globalThis.fetch = originalFetch;
      visibility.mockRestore();
      clock.mockRestore();
    }
  });
});
