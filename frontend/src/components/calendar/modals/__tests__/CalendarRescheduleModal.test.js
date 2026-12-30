import { describe, it, expect, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import axe from 'axe-core';
import CalendarRescheduleModal from '../CalendarRescheduleModal.vue';

const form = { original_date: '2026-06-10', new_date: '2026-06-10', new_start: '17:00', original_day: 1, original_start: '16:00', original_end: '18:00' };
const q = (sel) => document.querySelector(sel);
const buttons = () => [...document.querySelectorAll('[role="dialog"] button')];
const byText = (t) => buttons().find((b) => b.textContent.trim() === t);
let wrappers = [];
async function open(props = {}) {
  const w = mount(CalendarRescheduleModal, { props: { show: true, form: { ...form }, timeOptions: ['16:00', '17:00'], ...props }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
}
afterEach(() => { wrappers.forEach((w) => w.unmount()); wrappers = []; document.body.innerHTML = ''; });

describe('CalendarRescheduleModal', () => {
  it('renders labels and new end time in a named dialog', async () => {
    await open({ studentName: '小華', subjectLabel: '英文', originalSlotLabel: '週一 16:00~18:00', newEndTime: '19:00' });
    const text = q('[role="dialog"]').textContent;
    expect(text).toContain('小華');
    expect(text).toContain('19:00');
    expect(q('[data-slot="dialog-title"]').textContent).toBe('調課');
    expect(q('[role="dialog"]').getAttribute('aria-describedby')).toBeTruthy();
  });

  it('keeps the field ids the calendar specs rely on', async () => {
    await open();
    expect(q('#cal-reschedule-date')).not.toBeNull();
    expect(q('#cal-reschedule-start')).not.toBeNull();
  });

  it('renders nothing when show=false', async () => {
    await open({ show: false });
    expect(q('[role="dialog"]')).toBeNull();
  });

  it('emits new-start-change on select change and submit from the form', async () => {
    const w = await open();
    q('#cal-reschedule-start').dispatchEvent(new Event('change', { bubbles: true }));
    expect(w.emitted('new-start-change')).toHaveLength(1);
    q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(w.emitted('submit')).toHaveLength(1);
  });

  it('emits close from 取消', async () => {
    const w = await open();
    byText('取消').click();
    await flushPromises();
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('shows the in-dialog error and blocks cancel, submit and fields while submitting', async () => {
    const w = await open({ error: '此時段已有：小華', submitting: true });
    expect(q('[role="dialog"] [role="alert"]').textContent).toContain('此時段已有：小華');
    expect(byText('取消').disabled).toBe(true);
    expect(q('button[type="submit"]').disabled).toBe(true);
    expect(q('button[type="submit"]').textContent).toContain('調課中');
    expect(q('#cal-reschedule-date').disabled).toBe(true);
    q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(w.emitted('submit')).toBeUndefined();
  });

  it('keeps submit off until a new date is picked', async () => {
    await open({ form: { ...form, new_date: '' } });
    expect(q('button[type="submit"]').disabled).toBe(true);
  });

  it('shows a possible conflict as a warning while leaving the final check to the API', async () => {
    await open({ preview: { status: 'ready', blocked: true, message: '已有一對一課程，請改選日期或時間。', conflicts: ['英文（16:00～18:00）'] } });
    const text = q('[role="dialog"]').textContent;
    expect(text).toContain('送出前提醒');
    expect(text).toContain('英文（16:00～18:00）');
    expect(text).toContain('可能有衝堂');
    expect(q('button[type="submit"]').disabled).toBe(false);
  });

  it('has no axe violations', async () => {
    await open({ studentName: '小華', preview: { status: 'ready', blocked: false, message: '時段可用', conflicts: [] } });
    const result = await axe.run(q('[role="dialog"]'), { rules: { 'color-contrast': { enabled: false } } });
    expect(result.violations.map((v) => v.id)).toEqual([]);
  });
});
