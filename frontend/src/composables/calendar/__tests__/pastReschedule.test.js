import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref } from 'vue';
import { mount, flushPromises } from '@vue/test-utils';
import SessionEditModal from '@/components/course-management/SessionEditModal.vue';
import RescheduleModal from '@/components/course-management/RescheduleModal.vue';
import CalendarRescheduleModal from '@/components/calendar/modals/CalendarRescheduleModal.vue';
import { commitReschedule } from '@/lib/rescheduleApi';
import { useLessonChange } from '../useLessonChange';

const today = '2026-12-30';
const past = '2026-12-28';
let wrapper;
let owner;
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-12-30T00:01:00+08:00'));
  owner = effectScope();
});
afterEach(() => {
  wrapper?.unmount();
  owner.stop();
  vi.useRealTimers();
  document.body.innerHTML = '';
});

describe('one-lesson dates (#6883)', () => {
  it.each(['course', 'calendar', 'drag', 'legacy course'])('explains a different past day and recovers in %s', async source => {
    const form = ref({
      student_id: 1, teacher_id: 2, session_id: 3, session_date: '2026-12-31', original_date: '2026-12-31',
      start_time: '16:00', end_time: '18:00', duration_hours: 2, new_start: '16:00', new_date: past,
      current_status: 'attended', lr_status: 'approved',
    });
    const fetchBatch = vi.fn(), submitTeacher = vi.fn(), submitTime = vi.fn();
    const edit = owner.run(() => useLessonChange({
      form, branchId: ref(2), open: ref(true), teachers: ref([]), fetchBatch, submitTeacher, submitTime,
    }));
    edit.keep = source !== 'calendar';
    const common = { form: form.value, show: true, timeOptions: ['16:00'] };
    if (source === 'course') {
      wrapper = mount(SessionEditModal, { attachTo: document.body, props: { ...common, mode: 'reschedule', lessonEdit: edit } });
    } else if (source === 'legacy course') {
      wrapper = mount(RescheduleModal, { attachTo: document.body, props: {
        ...common, sessionOptions: [{ date: form.value.original_date }], dayLabel: () => '', dayOfWeekFromDate: () => 1,
      } });
    } else {
      wrapper = mount(CalendarRescheduleModal, { attachTo: document.body, props: {
        ...common, edit: source === 'calendar' ? edit : null, preview: { status: 'ready', message: '時段可用' },
      } });
    }
    await flushPromises();
    const input = document.querySelector('input[type="date"]');
    const submit = () => document.querySelector('button[type="submit"]') || [...document.querySelectorAll('button')].find(b => b.textContent.includes('確認調課'));
    expect(input.getAttribute('aria-invalid')).toBe('true');
    expect(document.getElementById(input.getAttribute('aria-describedby')).textContent).toMatch(/今天.*意見與建議/);
    expect(document.body.textContent).not.toMatch(/時段可用|沒有可換的老師/);
    expect(submit().disabled).toBe(true);
    submit().click();
    document.querySelector('form')?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await edit.submit();
    expect(wrapper.emitted('submit')).toBeUndefined();
    expect(wrapper.emitted('do-reschedule')).toBeUndefined();
    expect(fetchBatch).not.toHaveBeenCalled();
    expect(submitTeacher).not.toHaveBeenCalled();
    expect(submitTime).not.toHaveBeenCalled();
    edit.keep = true;
    form.value.new_date = today;
    await nextTick();
    expect(input.getAttribute('aria-invalid')).not.toBe('true');
    expect(document.body.textContent).not.toContain('意見與建議');
    expect(submit().disabled).toBe(false);
  });

  it('checks the Taipei date again at dispatch but permits the original date', async () => {
    const fetchImpl = vi.fn(async () => ({ ok: true, json: async () => ({ committed: true }) }));
    const send = (old_date, new_date) => commitReschedule({ token: 'fixture', payload: { old_date, new_date }, fetchImpl });
    await expect(send(today, '2026-12-29')).rejects.toMatchObject({ uncertain: false, message: expect.stringContaining('意見與建議') });
    expect(fetchImpl).not.toHaveBeenCalled();
    await send(past, past);
    await send(past, today);
    expect(fetchImpl).toHaveBeenCalledTimes(2);
  });
});
