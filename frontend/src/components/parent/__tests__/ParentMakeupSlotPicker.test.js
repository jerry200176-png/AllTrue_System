import { describe, it, expect, vi, beforeEach } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ParentMakeupSlotPicker from '../ParentMakeupSlotPicker.vue';

vi.mock('../../../lib/loadingBar', () => ({
  trackedFetch: vi.fn(),
}));

import { trackedFetch } from '../../../lib/loadingBar';

const json = (body, status = 200) => ({
  ok: status >= 200 && status < 300,
  status,
  json: async () => body,
});

describe('ParentMakeupSlotPicker (#6224)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('loads offered makeup slots and submits selected slot with stable request_key', async () => {
    trackedFetch
      .mockResolvedValueOnce(json({
        data: {
          case: { id: 88, status: 'parent_choosing' },
          slots: [
            { id: 101, date: '2026-12-20', start_time: '16:00', end_time: '18:00' },
            { id: 102, date: '2026-12-21', start_time: '14:00', end_time: '16:00' },
          ],
        },
      }))
      .mockResolvedValueOnce(json({ data: { case: { id: 88, status: 'confirmed' } } }));

    const w = mount(ParentMakeupSlotPicker, {
      props: { leaveCaseId: 88, token: 'parent-tok' },
    });
    await flushPromises();

    const btn = w.get('[data-testid="makeup-slot-btn-101"]');
    expect(btn.text()).toContain('12/20 16:00–18:00');
    await btn.trigger('click');
    await flushPromises();

    expect(trackedFetch).toHaveBeenCalledTimes(2);
    const [url, init] = trackedFetch.mock.calls[1];
    expect(url).toBe('/api/v1/parent/leave-cases/88/pick');
    expect(init.headers.Authorization).toBe('Bearer parent-tok');
    const body = JSON.parse(init.body);
    expect(body.slot_id).toBe(101);
    expect(body.request_key).toMatch(/^pp-88-101-/);
    expect(w.emitted('picked')).toHaveLength(1);
  });

  it('shows conflict error and refreshes slots when server rejects pick with 409', async () => {
    trackedFetch
      .mockResolvedValueOnce(json({
        data: {
          case: { id: 88, status: 'parent_choosing' },
          slots: [{ id: 101, date: '2026-12-20', start_time: '16:00', end_time: '18:00' }],
        },
      }))
      .mockResolvedValueOnce(json({ message: '該時段已不可預約，請改選其他時段' }, 409))
      .mockResolvedValueOnce(json({ data: { case: { id: 88, status: 'parent_choosing' }, slots: [] } }));

    const w = mount(ParentMakeupSlotPicker, {
      props: { leaveCaseId: 88, token: 'parent-tok' },
    });
    await flushPromises();
    await w.get('[data-testid="makeup-slot-btn-101"]').trigger('click');
    await flushPromises();

    expect(w.emitted('picked')).toBeUndefined();
    expect(w.get('[data-testid="makeup-picker-error"]').text()).toContain('不可預約');
    expect(trackedFetch).toHaveBeenCalledTimes(3);
  });
});
