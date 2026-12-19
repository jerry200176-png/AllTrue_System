import { describe, it, expect, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import axe from 'axe-core';
import CalendarExtraLessonModal from '../CalendarExtraLessonModal.vue';

const base = { student_id: 7, subject: 'Math', teacher_id: 3, class_type: 'one_on_one', schedule_date: '2026-06-10', start_time: '16:00', duration_hours: 2, auto_approve: false };
const okCheck = { can_add: true, is_ended: false };
const q = (sel) => document.querySelector(sel);
const buttons = () => [...document.querySelectorAll('[role="dialog"] button, [role="alertdialog"] button')];
const byText = (t) => buttons().find((b) => b.textContent.trim() === t);
const submit = () => q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
let wrappers = [];
async function open(props = {}) {
  const w = mount(CalendarExtraLessonModal, {
    props: {
      show: true,
      form: { ...base },
      studentOptions: [{ value: 7, label: '測試學生' }],
      subjectOptions: [{ value: 'Math', label: '數學' }],
      teachers: [{ id: 3, username: '測試老師' }],
      ...props,
    },
    attachTo: document.body,
  });
  wrappers.push(w);
  await flushPromises();
  return w;
}
afterEach(() => { wrappers.forEach((w) => w.unmount()); wrappers = []; document.body.innerHTML = ''; });

describe('CalendarExtraLessonModal', () => {
  it('shows the monthly hint when isMonthly', async () => {
    await open({ isMonthly: true });
    expect(q('[role="dialog"]').textContent).toContain('月結制加課');
    expect(q('[data-slot="dialog-title"]').textContent).toBe('加課');
  });

  it('shows the session hint when not monthly', async () => {
    await open({ isMonthly: false });
    expect(q('[role="dialog"]').textContent).toContain('堂數制加課');
  });

  it('shows the lesson being extended as read-only facts, not as fields', async () => {
    await open();
    const text = q('[role="dialog"]').textContent;
    for (const t of ['測試學生', '數學', '測試老師', '一對一']) expect(text).toContain(t);
    expect(document.querySelectorAll('[role="dialog"] input:not([type=checkbox]), [role="dialog"] select')).toHaveLength(3);
  });

  it('emits duration-change, check on date change, and submit', async () => {
    const w = await open({ newEndTime: '18:00', ready: true, check: okCheck });
    q('#calendar-extra-duration').dispatchEvent(new Event('change', { bubbles: true }));
    expect(w.emitted('duration-change')).toHaveLength(1);
    q('#calendar-extra-date').dispatchEvent(new Event('change', { bubbles: true }));
    expect(w.emitted('check')).toHaveLength(1);
    submit();
    expect(w.emitted('submit')).toHaveLength(1);
  });

  it('#2677 pending state blocks repeat submit and close and disables the payload fields', async () => {
    const w = await open({ ready: true, check: okCheck, submitting: true });
    expect(q('button[type="submit"]').disabled).toBe(true);
    expect(byText('取消').disabled).toBe(true);
    submit();
    expect(w.emitted('submit')).toBeUndefined();
    for (const c of document.querySelectorAll('[role="dialog"] input, [role="dialog"] select')) expect(c.disabled).toBe(true);
  });

  it('#2677 an unready, failed or refused check leaves submit disabled', async () => {
    const w = await open({ check: okCheck, ready: false });
    expect(q('button[type="submit"]').disabled).toBe(true);
    await w.setProps({ ready: true });
    expect(q('button[type="submit"]').disabled).toBe(false);
    await w.setProps({ checkError: 'Malformed' });
    expect(q('button[type="submit"]').disabled).toBe(true);
    expect(q('[role="dialog"] [role="alert"]').textContent).toContain('Malformed');
    await w.setProps({ checkError: '', check: { can_add: false, message: '老師該時段已有課' } });
    expect(q('button[type="submit"]').disabled).toBe(true);
    expect(q('[role="dialog"]').textContent).toContain('老師該時段已有課');
    submit();
    expect(w.emitted('submit')).toBeUndefined();
  });

  it('re-asks the parent to check from the retry button', async () => {
    const w = await open({ checkError: '連線逾時' });
    byText('重新檢查').click();
    expect(w.emitted('check')).toHaveLength(1);
  });

  it('backfilling a lesson that already ended needs an in-app confirmation (no window.confirm)', async () => {
    const w = await open({ ready: true, check: { can_add: true, is_ended: true }, form: { ...base, auto_approve: true } });
    submit();
    await flushPromises();
    expect(w.emitted('submit')).toBeUndefined();
    expect(q('[role="alertdialog"]').textContent).toContain('已經過去');
    byText('補登加課').click();
    await flushPromises();
    expect(w.emitted('submit')).toHaveLength(1);
  });

  it('cancelling the backfill confirmation sends nothing', async () => {
    const w = await open({ ready: true, check: { can_add: true, is_ended: true }, form: { ...base, auto_approve: true } });
    submit();
    await flushPromises();
    [...q('[role="alertdialog"]').querySelectorAll('button')].find((b) => b.textContent.trim() === '取消').click();
    await flushPromises();
    expect(w.emitted('submit')).toBeUndefined();
  });

  // #6442: a full course cannot be cleared by checking again.
  it.each([
    [true, '續課'],
    [false, null],
  ])('on a full course offers 續課 only to those who can renew (%s), never 重新檢查', async (canRenew, label) => {
    const w = await open({ ready: true, canRenew, check: { can_add: false, error_code: 'SESSIONS_FULL', message: '此課程堂次已排滿且無可調整的未來堂次。' } });
    expect(byText('重新檢查')).toBeUndefined();
    if (!label) { expect(byText('續課')).toBeUndefined(); return; }
    byText(label).click();
    await flushPromises();
    expect(w.emitted('renew')).toHaveLength(1);
  });

  it('keeps 重新檢查 for a conflict a recheck can clear', async () => {
    await open({ ready: true, canRenew: true, check: { can_add: false, error_code: 'TEACHER_CAPACITY_CONFLICT', message: '老師此時段已有其他課程' } });
    expect(byText('重新檢查')).toBeDefined();
    expect(byText('續課')).toBeUndefined();
  });

  it('has no axe violations', async () => {
    await open({ ready: true, check: { can_add: true, is_ended: true }, newEndTime: '18:00' });
    const result = await axe.run(q('[role="dialog"]'), { rules: { 'color-contrast': { enabled: false } } });
    expect(result.violations.map((v) => v.id)).toEqual([]);
  });
});
