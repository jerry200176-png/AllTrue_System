import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import QuickAddSessionModal from '../QuickAddSessionModal.vue';

const form = { session_date: '2027-01-19', start_time: '19:00', duration_minutes: 120, note: '', student_name: '學生', subject: 'Math' };
const open = (conflict) => mount(QuickAddSessionModal, {
  props: { show: true, form: { ...form }, timeOptions: ['19:00'], conflict },
  global: { stubs: { FormDialog: { name: 'FormDialog', props: ['submitDisabled'], template: '<div><slot/><button data-save :disabled="submitDisabled" /></div>' } } },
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
    const field = wrapper.get('#quick-add-duration');
    field.element.value = '90';
    await field.trigger('input');
    expect(wrapper.emitted('check')).toHaveLength(1);
    await wrapper.get('#quick-add-date').setValue('');
    expect(wrapper.emitted('check')).toHaveLength(2);
  });

  it('waits for a successful check and blocks a submit fired while unavailable', async () => {
    const wrapper = open(null);
    const save = wrapper.get('[data-save]');
    expect(save.element.disabled).toBe(true);
    wrapper.getComponent({ name: 'FormDialog' }).vm.$emit('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();
    await wrapper.setProps({ conflict: { conflict_type: 'none' } });
    expect(save.element.disabled).toBe(false);
    await wrapper.setProps({ saving: true });
    expect(save.element.disabled).toBe(true);
    expect(wrapper.get('fieldset').element.disabled).toBe(true);
    await wrapper.setProps({ saving: false, checking: true });
    expect(save.element.disabled).toBe(true);
    await wrapper.setProps({ checking: false, conflict: { conflict_type: 'check_failed', message: '暫時無法核對課表' } });
    expect(save.element.disabled).toBe(true);
    await button(wrapper, '重新檢查').trigger('click');
    expect(wrapper.emitted('check')).toHaveLength(1);
  });
});
