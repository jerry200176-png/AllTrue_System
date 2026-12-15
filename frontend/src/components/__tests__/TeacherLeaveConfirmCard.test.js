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

  it('lets teacher add makeup slots, validates time order, submits with stable request_key, and removes confirmed case', async () => {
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
      .mockResolvedValueOnce(json({ data: { id: 42, status: 'parent_choosing' } }));

    const w = mount(TeacherLeaveConfirmCard);
    await flushPromises();

    expect(w.get('[data-testid="teacher-leave-count"]').text()).toContain('1 筆待處理');
    await w.get('[data-testid="teacher-leave-open-42"]').trigger('click');

    // Invalid time order is blocked before hitting the server.
    await w.get('[data-testid="slot-date-0"]').setValue('2026-12-20');
    await w.get('[data-testid="slot-start-0"]').setValue('18:00');
    await w.get('[data-testid="slot-end-0"]').setValue('17:00');
    await w.get('[data-testid="teacher-leave-submit-42"]').trigger('click');
    expect(w.get('[data-testid="teacher-leave-error"]').text()).toContain('晚於開始時間');
    expect(authedFetchRetry401).toHaveBeenCalledTimes(1);

    // Fix time order and submit.
    await w.get('[data-testid="slot-start-0"]').setValue('16:00');
    await w.get('[data-testid="slot-end-0"]').setValue('18:00');
    await w.get('[data-testid="teacher-leave-submit-42"]').trigger('click');
    await flushPromises();

    expect(authedFetchRetry401).toHaveBeenCalledTimes(2);
    const [url, init] = authedFetchRetry401.mock.calls[1];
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
      .mockResolvedValueOnce(json({ message: '所選補課時段與既有課表撞課' }, 422));

    const w = mount(TeacherLeaveConfirmCard);
    await flushPromises();
    await w.get('[data-testid="teacher-leave-open-77"]').trigger('click');
    await w.get('[data-testid="slot-date-0"]').setValue('2026-12-22');
    await w.get('[data-testid="teacher-leave-submit-77"]').trigger('click');
    await flushPromises();

    expect(w.get('[data-testid="teacher-leave-error"]').text()).toContain('撞課');
    expect(w.find('[data-testid="teacher-leave-case-77"]').exists()).toBe(true);
    expect(w.get('[data-testid="slot-date-0"]').element.value).toBe('2026-12-22');
  });
});
