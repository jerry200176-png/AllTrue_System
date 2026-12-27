import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import QuickAddSessionModal from '../QuickAddSessionModal.vue';

const form = { session_date: '2027-01-19', start_time: '19:00', duration_minutes: 120, note: '', student_name: '學生', subject: 'Math' };
const open = (conflict) => mount(QuickAddSessionModal, {
  props: { show: true, form, timeOptions: ['19:00'], conflict },
  global: { stubs: { FormDialog: { template: '<div><slot/></div>' } } },
});
const button = (wrapper, label) => wrapper.findAll('button').find((b) => b.text() === label);

// in-app #679 / #6442: when no lesson can give way, checking again cannot help; offer 續課 instead.
describe('QuickAddSessionModal conflict action', () => {
  it('offers 續課 instead of 重新檢查 when the lessons are all placed', async () => {
    const wrapper = open({ conflict_type: 'full_capacity', error_code: 'SESSIONS_FULL', message: '此課程堂次已排滿且無可調整的未來堂次。' });
    expect(button(wrapper, '重新檢查')).toBeUndefined();
    await button(wrapper, '續課').trigger('click');
    expect(wrapper.emitted('renew')).toHaveLength(1);
  });

  it('keeps 重新檢查 for a conflict that a recheck can clear', () => {
    const wrapper = open({ conflict_type: 'teacher_capacity', error_code: 'TEACHER_CAPACITY_CONFLICT', message: '老師此時段已有其他課程' });
    expect(button(wrapper, '續課')).toBeUndefined();
    expect(button(wrapper, '重新檢查')).toBeDefined();
  });

  // #6686: whether the lesson is over depends on its length, so a new length needs a new check.
  it('checks again when the length changes', async () => {
    const wrapper = open(null);
    await wrapper.find('#quick-add-duration').trigger('change');
    expect(wrapper.emitted('check')).toHaveLength(1);
  });
});
