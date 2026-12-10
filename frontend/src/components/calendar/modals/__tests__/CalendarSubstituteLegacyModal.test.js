import { describe, it, expect, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import CalendarSubstituteLegacyModal from '../CalendarSubstituteLegacyModal.vue';

const form = { substitute_teacher_id: '', reason: '', original_teacher_name: '王老師', session_date: '2026-06-07', start_time: '16:00', end_time: '18:00' };
const q = (sel) => document.querySelector(sel);
let wrappers = [];
async function open(props = {}) {
  const w = mount(CalendarSubstituteLegacyModal, { props: { show: true, form: { ...form }, ...props }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
}
afterEach(() => { wrappers.forEach((w) => w.unmount()); wrappers = []; document.body.innerHTML = ''; });

describe('CalendarSubstituteLegacyModal', () => {
  it('renders teacher list and disables submit without selection', async () => {
    await open({ teachers: [{ id: 1, username: '李老師' }] });
    expect(q('option[value="1"]').textContent).toBe('李老師');
    expect(q('button[type="submit"]').disabled).toBe(true);
    expect(q('[data-slot="dialog-title"]').textContent).toBe('換代課老師');
  });

  it('enables submit when substitute selected and emits submit', async () => {
    const w = await open({ form: { ...form, substitute_teacher_id: '1' }, teachers: [{ id: 1, username: '李老師' }] });
    expect(q('button[type="submit"]').disabled).toBe(false);
    q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(w.emitted('submit')).toHaveLength(1);
  });

  it('shows submitting label and blocks the buttons', async () => {
    await open({ form: { ...form, substitute_teacher_id: '1' }, submitting: true });
    expect(q('button[type="submit"]').textContent).toContain('中…');
    expect(q('button[type="submit"]').disabled).toBe(true);
  });

  it('never emits submit from the form without a chosen substitute', async () => {
    const w = await open({ teachers: [{ id: 1, username: '李老師' }] });
    q('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(w.emitted('submit')).toBeUndefined();
  });

  it('emits close from 取消', async () => {
    const w = await open();
    [...document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent.trim() === '取消').click();
    await flushPromises();
    expect(w.emitted('close')).toHaveLength(1);
  });
});
