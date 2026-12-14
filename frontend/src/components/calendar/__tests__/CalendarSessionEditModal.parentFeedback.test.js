import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import CalendarSessionEditModal from '../modals/CalendarSessionEditModal.vue';

const baseForm = {
  student_id: 1,
  subject: 'math',
  teacher_id: 2,
  class_type: 'one_on_one',
  start_time: '16:00',
  duration_hours: 2,
  payment_type: 'session',
  remaining_sessions: 4,
};

const baseOptions = {
  studentSelectOptions: [{ value: 1, label: '學生A' }],
  subjectOptions: [{ value: 'math', label: '數學' }],
  teachers: [{ id: 2, name: '王老師' }],
  settlementDayOptions: [1, 15],
};

function mountSheet(sessionOverrides = {}) {
  return mount(CalendarSessionEditModal, {
    props: {
      show: true,
      form: baseForm,
      ratePer2h: 1200,
      options: baseOptions,
      session: {
        actionDate: '2026-12-14',
        dayName: '一',
        endTime: '18:00',
        isTeacher: true,
        evalStatus: 'ready',
        evalRecords: [
          {
            id: 99,
            session_date: '2026-12-07',
            subject: '數學',
            teacher_name: '王老師',
            status: 'approved',
            status_label: '已審核',
            parent_feedback: {
              id: 501,
              content: '請加強二次函數頂點題型',
              updated_at: '2026-12-08T12:00:00+08:00',
              unread_for_teacher: true,
              unread_for_director: false,
              awaiting_staff_reply: true,
              reply_count: 0,
            },
          },
        ],
        cancelState: { show: false, loading: false },
        recovery: { loading: false, available: false, reason: '', submitting: false },
        ...sessionOverrides,
      },
    },
    global: {
      stubs: {
        DetailSheet: { template: '<div><slot /><slot name="footer" /></div>' },
        SearchableSelect: true,
      },
    },
  });
}

describe('CalendarSessionEditModal parent feedback visibility (#6346)', () => {
  it('shows parent feedback content, teacher unread badge, and emits goto-parent-messages', async () => {
    const wrapper = mountSheet({ isTeacher: true });
    const block = wrapper.get('[data-testid="calendar-parent-feedback"]');
    expect(block.text()).toContain('家長留言（1 則）');
    expect(block.text()).toContain('請加強二次函數頂點題型');
    expect(block.text()).toContain('新留言');

    const cta = wrapper.get('[data-testid="calendar-goto-parent-messages"]');
    expect(cta.text()).toContain('前往家長回覆');
    await cta.trigger('click');
    expect(wrapper.emitted('goto-parent-messages')).toHaveLength(1);
  });

  it('shows director CTA and awaiting/replied badges when read by director', () => {
    const wrapper = mountSheet({
      isTeacher: false,
      evalRecords: [
        {
          id: 101,
          session_date: '2026-12-07',
          subject: '數學',
          teacher_name: '王老師',
          status: 'approved',
          status_label: '已審核',
          parent_feedback: {
            id: 502,
            content: '請問作業頁數',
            unread_for_teacher: false,
            unread_for_director: false,
            awaiting_staff_reply: true,
            reply_count: 0,
          },
        },
        {
          id: 102,
          session_date: '2026-12-01',
          subject: '數學',
          teacher_name: '王老師',
          status: 'approved',
          status_label: '已審核',
          parent_feedback: {
            id: 503,
            content: '謝謝老師說明',
            unread_for_teacher: false,
            unread_for_director: false,
            awaiting_staff_reply: false,
            reply_count: 1,
          },
        },
      ],
    });
    const block = wrapper.get('[data-testid="calendar-parent-feedback"]');
    expect(block.text()).toContain('尚未回覆');
    expect(block.text()).toContain('已回覆');
    expect(wrapper.get('[data-testid="calendar-goto-parent-messages"]').text()).toContain('前往家長留言');
  });

  it('hides parent feedback block when no record has parent feedback', () => {
    const wrapper = mountSheet({
      evalRecords: [
        {
          id: 100,
          session_date: '2026-12-07',
          subject: '數學',
          teacher_name: '王老師',
          status: 'approved',
          status_label: '已審核',
          parent_feedback: null,
        },
      ],
    });
    expect(wrapper.find('[data-testid="calendar-parent-feedback"]').exists()).toBe(false);
  });
});
