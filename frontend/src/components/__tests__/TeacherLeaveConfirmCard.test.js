import { describe, it, expect, vi, beforeEach } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import TeacherLeaveConfirmCard from '../TeacherLeaveConfirmCard.vue';

vi.mock('../../lib/authedFetch', () => ({
  authedFetchRetry401: vi.fn(),
}));

import { authedFetchRetry401 } from '../../lib/authedFetch';

const json = (body, status = 200) => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => body,
});

describe('TeacherLeaveConfirmCard (#6224)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('renders nothing when there are no pending leave cases', async () => {
    authedFetchRetry401.mockResolvedValueOnce(json({ data: [] }));
    const w = mount(TeacherLeaveConfirmCard);
    await flushPromises();
    expect(w.find('[data-testid="teacher-leave-confirm-section"]').exists()).toBe(false);
  });

  it('lets teacher add manual makeup slots when no suggestions exist, validates time order, and submits', async () => {
    authedFetchRetry401
      .mockResolvedValueOnce(json({
        data: [
          {
            id: 42,
            status: 'teacher_pending',
            student_name: '王小明',
            is_late: false,
            lesson: { date: '2026-12-18', start_time: '16:00', end_time: '18:00' },
          },
        ],
      }))
      .mockResolvedValueOnce(json({ data: { suggested_slots: [] } }))
      .mockResolvedValueOnce(json({ data: { id: 42, status: 'parent_choosing' } }));

    const w = mount(TeacherLeaveConfirmCard);
    await flushPromises();

    expect(w.get('[data-testid="teacher-leave-count"]').text()).toContain('1 筆待處理');
    await w.get('[data-testid="teacher-leave-open-42"]').trigger('click');
    await flushPromises();

    expect(authedFetchRetry401.mock.calls[1][0]).toBe('/api/v1/leave-cases/42/suggested-slots');

    // Invalid time order is blocked before hitting the server.
    await w.get('[data-testid="slot-date-0"]').setValue('2026-12-20');
    await w.get('[data-testid="slot-start-0"]').setValue('18:00');
    await w.get('[data-testid="slot-end-0"]').setValue('17:00');
    await w.get('[data-testid="teacher-leave-submit-42"]').trigger('click');
    expect(w.get('[data-testid="teacher-leave-error"]').text()).toContain('晚於開始時間');
    expect(authedFetchRetry401).toHaveBeenCalledTimes(2);

    // Fix time order and submit.
    await w.get('[data-testid="slot-start-0"]').setValue('16:00');
    await w.get('[data-testid="slot-end-0"]').setValue('18:00');
    await w.get('[data-testid="teacher-leave-submit-42"]').trigger('click');
    await flushPromises();

    expect(authedFetchRetry401).toHaveBeenCalledTimes(3);
    const [url, init] = authedFetchRetry401.mock.calls[2];
    expect(url).toBe('/api/v1/leave-cases/42/teacher-confirm');
    const payload = JSON.parse(init.body);
    expect(payload.request_key).toMatch(/^tc-42-/);
    expect(payload.slots).toEqual([{ date: '2026-12-20', start_time: '16:00', end_time: '18:00' }]);

    expect(w.find('[data-testid="teacher-leave-case-42"]').exists()).toBe(false);
    expect(w.get('[data-testid="teacher-leave-success"]').text()).toContain('王小明');
  });

  it('shows server refusal message and keeps entered slots for retry on 422', async () => {
    authedFetchRetry401
      .mockResolvedValueOnce(json({
        data: [
          {
            id: 77,
            status: 'teacher_pending',
            student_name: '林小華',
            is_late: false,
            lesson: { date: '2026-12-19', start_time: '14:00', end_time: '16:00' },
          },
        ],
      }))
      .mockResolvedValueOnce(json({ data: { suggested_slots: [] } }))
      .mockResolvedValueOnce(json({ message: '所選補課時段與既有課表撞課' }, 422));

    const w = mount(TeacherLeaveConfirmCard);
    await flushPromises();
    await w.get('[data-testid="teacher-leave-open-77"]').trigger('click');
    await flushPromises();
    await w.get('[data-testid="slot-date-0"]').setValue('2026-12-22');
    await w.get('[data-testid="teacher-leave-submit-77"]').trigger('click');
    await flushPromises();

    expect(w.get('[data-testid="teacher-leave-error"]').text()).toContain('撞課');
    expect(w.find('[data-testid="teacher-leave-case-77"]').exists()).toBe(true);
    expect(w.get('[data-testid="slot-date-0"]').element.value).toBe('2026-12-22');
  });

  it('fetches conflict-free suggestions on demand when opening a case and lets teacher uncheck or confirm-only', async () => {
    authedFetchRetry401
      .mockResolvedValueOnce(json({
        data: [
          {
            id: 88,
            status: 'teacher_pending',
            student_name: '陳小安',
            is_late: false,
            lesson: { date: '2026-12-18', start_time: '18:30', end_time: '20:30' },
          },
          {
            id: 89,
            status: 'teacher_pending',
            student_name: '張小寶',
            is_late: false,
            lesson: { date: '2026-12-18', start_time: '16:00', end_time: '18:00' },
          },
        ],
      }))
      .mockResolvedValueOnce(json({
        data: {
          suggested_slots: [
            { date: '2026-12-19', start_time: '18:30', end_time: '20:30', note: '老師此時段無其他學生' },
            { date: '2026-12-20', start_time: '18:30', end_time: '20:30', note: '老師此時段無其他學生' },
          ],
        },
      }))
      .mockResolvedValueOnce(json({ data: { id: 88, status: 'parent_choosing' } }))
      .mockResolvedValueOnce(json({
        data: {
          suggested_slots: [
            { date: '2026-12-21', start_time: '16:00', end_time: '18:00', note: '老師此時段無其他學生' },
          ],
        },
      }))
      .mockResolvedValueOnce(json({ data: { id: 89, status: 'teacher_confirmed' } }));

    const w = mount(TeacherLeaveConfirmCard);
    await flushPromises();

    // Pending mount performs only 1 lightweight call; no suggestions fetched until a case is opened.
    expect(authedFetchRetry401).toHaveBeenCalledTimes(1);

    await w.get('[data-testid="teacher-leave-open-88"]').trigger('click');
    await flushPromises();
    expect(authedFetchRetry401.mock.calls[1][0]).toBe('/api/v1/leave-cases/88/suggested-slots');

    // Uncheck the second suggestion and submit the first without manual typing.
    await w.get('[data-testid="suggested-slot-1"]').setValue(false);
    await w.get('[data-testid="teacher-leave-submit-88"]').trigger('click');
    await flushPromises();

    const [, init1] = authedFetchRetry401.mock.calls[2];
    expect(JSON.parse(init1.body).slots).toEqual([
      { date: '2026-12-19', start_time: '18:30', end_time: '20:30' },
    ]);

    // Case 89: teacher can confirm leave only without being forced to offer slots.
    await w.get('[data-testid="teacher-leave-open-89"]').trigger('click');
    await flushPromises();
    await w.get('[data-testid="teacher-leave-confirm-only-89"]').trigger('click');
    await flushPromises();

    const [, init2] = authedFetchRetry401.mock.calls[4];
    expect(JSON.parse(init2.body).slots).toEqual([]);
    expect(w.get('[data-testid="teacher-leave-success"]').text()).toContain('由分校協助安排補課');
  });
});
