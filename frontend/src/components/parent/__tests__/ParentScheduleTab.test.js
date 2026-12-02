import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ParentScheduleTab from '../ParentScheduleTab.vue';

describe('ParentScheduleTab (Apple-style schedule, #4986)', () => {
  it('renders tutoring as free (never unpaid), session progress, and inline leave form', async () => {
    const session = {
      id: 91,
      SessionDate: '2099-12-20',
      StartTime: '16:00:00',
      EndTime: '18:00:00',
      Subject: '數學',
      Status: 'scheduled',
      campus_name: '木柵分校',
    };
    const w = mount(ParentScheduleTab, {
      props: {
        remainingBySubject: { '數學': 6 },
        upcomingSessions: [session],
        classes: [
          {
            id: 1,
            subject: '數學',
            payment_type: 'session',
            used_sessions: 4,
            sessions_purchased: 10,
            remaining_sessions: 6,
            paid: true,
            payment_status: 'paid',
          },
          {
            id: 2,
            subject: '輔導課',
            is_tutoring: true,
            payment_type: 'session',
            used_sessions: 1,
            sessions_purchased: 4,
            remaining_sessions: 3,
            paid: false,
            payment_status: 'free',
          },
        ],
        lessonViews: {},
        canRequestLeave: () => true,
        leaveSessionId: 91,
        leaveReason: '',
      },
    });

    expect(w.text()).toContain('剩餘堂數');
    expect(w.text()).toContain('近期課程');
    expect(w.text()).toContain('免費（不適用）');
    expect(w.text()).not.toContain('未繳費');
    expect(w.findAll('button').some((b) => b.text().includes('送出請假'))).toBe(true);
    await w.get('#pp-leave-reason-91').setValue('家裡有事');
    expect(w.emitted('update:leaveReason')?.[0]).toEqual(['家裡有事']);
  });

  it('shows calm empty state when there are no upcoming sessions', () => {
    const w = mount(ParentScheduleTab, {
      props: {
        upcomingSessions: [],
        classes: [],
        canRequestLeave: () => false,
      },
    });
    expect(w.text()).toContain('近期無安排課程');
  });
});
