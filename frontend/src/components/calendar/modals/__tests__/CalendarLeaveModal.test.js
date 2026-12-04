import { describe, it, expect, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import CalendarLeaveModal from '../CalendarLeaveModal.vue';

const form = { schedule_date: '2026-06-07', day_of_week: 1, start_time: '16:00', end_time: '18:00' };
const q = (sel) => document.querySelector(sel);
const submitBtn = () => q('button[type="submit"]');
const cancelBtn = () => [...document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent.trim() === '取消');
const preview = { title: 'preview', summary: 'Synthetic', items: ['No business data'] };
let wrappers = [];
async function open(props = {}) {
  const w = mount(CalendarLeaveModal, { props: { show: true, form: { ...form }, ...props }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
}
const accept = async (value = true) => {
  const box = q('input[type=checkbox]');
  box.checked = value;
  box.dispatchEvent(new Event('change', { bubbles: true }));
  await flushPromises();
};
afterEach(() => { wrappers.forEach((w) => w.unmount()); wrappers = []; document.body.innerHTML = ''; });

describe('CalendarLeaveModal', () => {
  it('renders student/subject and original slot as a dialog with a named title', async () => {
    await open({ studentName: '小明', subjectLabel: '數學', originalSlotLabel: '週一 16:00~18:00' });
    const text = q('[role="dialog"]').textContent;
    expect(text).toContain('小明');
    expect(text).toContain('數學');
    expect(text).toContain('週一 16:00~18:00');
    expect(q('[data-slot="dialog-title"]').textContent).toBe('請假登記');
    expect(q('[role="dialog"]').getAttribute('aria-labelledby')).toBeTruthy();
  });

  it('does not render when show=false', async () => {
    await open({ show: false });
    expect(q('[role="dialog"]')).toBeNull();
  });

  it('emits close and submit', async () => {
    const w = await open({ previewReady: true, impactPreview: { title: 'preview', items: ['No mutation before confirmation'] } });
    await accept();
    cancelBtn().click();
    await flushPromises();
    expect(w.emitted('close')).toHaveLength(1);
    q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(w.emitted('submit')).toHaveLength(1);
  });

  it('#2677 pending DOM blocks cancellation, submit and date editing', async () => {
    const w = await open({ submitting: true, previewReady: true, impactPreview: preview });
    expect(q('input[type=date]').disabled).toBe(true);
    expect(cancelBtn().disabled).toBe(true);
    expect(submitBtn().disabled).toBe(true);
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await flushPromises();
    expect(w.emitted('close')).toBeUndefined();
    expect(w.emitted('submit')).toBeUndefined();
  });

  it('#2677 confirmation resets when full target or preview readiness changes', async () => {
    const w = await open({ previewReady: true, impactPreview: preview });
    expect(submitBtn().disabled).toBe(true);
    await accept();
    expect(submitBtn().disabled).toBe(false);
    await w.setProps({ form: { ...form, teacher_id: 6 } });
    expect(submitBtn().disabled).toBe(true);
    await accept();
    await w.setProps({ previewReady: false });
    expect(submitBtn().disabled).toBe(true);
    await w.setProps({ previewReady: true });
    expect(q('input[type=checkbox]').checked).toBe(false);
  });

  it('never emits submit from the form while the confirmation is missing (Enter in a field)', async () => {
    const w = await open({ previewReady: true, impactPreview: preview });
    q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(w.emitted('submit')).toBeUndefined();
  });

  it('shows the preview error with a retry that asks the parent to reload it', async () => {
    const w = await open({ previewError: '連線逾時' });
    expect(q('[role="dialog"]').textContent).toContain('連線逾時');
    expect(submitBtn().disabled).toBe(true);
    [...document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent.includes('重新取得預覽')).click();
    expect(w.emitted('retry-preview')).toHaveLength(1);
  });
});
