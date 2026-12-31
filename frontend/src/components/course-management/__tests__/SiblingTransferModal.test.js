import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';

const authedFetch = vi.fn();
vi.mock('../../../lib/authedFetch', () => ({ authedFetch: (...a) => authedFetch(...a) }));

import SiblingTransferModal from '../SiblingTransferModal.vue';

// In-app #412: 轉給手足. The server computes the amount; the dialog previews, then confirms with one key.
const students = [{ id: 1, name: '本人' }, { id: 2, name: '手足甲' }, { id: 3, name: '手足乙' }];
const isStudentList = (url) => String(url).startsWith('/api/v1/students?');
let known = [];
const studentReply = (url) => reply(true, String(url).includes('siblings_of=') ? { data: known } : students);
const plan = { remaining_sessions: 4, moved_sessions: 4, paid_amount: 12000, amount: 6000, source_keeps_amount: 6000, family_link: true, preview_token: 'a'.repeat(64) };
const reply = (ok, json) => ({ ok, json: async () => json });
const open = async (props = {}) => {
  const wrapper = mount(SiblingTransferModal, { attachTo: document.body, props: { show: false, courseId: 10, ownStudentId: 1, branchId: 7, confirmDelayMs: 0, ...props } });
  await wrapper.setProps({ show: true });
  await flushPromises();
  return wrapper;
};
const fill = async (w, { target = '2', reason = '手足接課' } = {}) => {
  await w.find('#sib-target').setValue(target);
  await w.find('#sib-reason').setValue(reason);
};
const transferCalls = () => authedFetch.mock.calls.filter(([url]) => !isStudentList(url));
const sent = (n) => JSON.parse(transferCalls()[n][1].body);
const button = (w, text) => w.findAll('button').find((b) => b.text() === text);

describe('SiblingTransferModal', () => {
  // Student list answers by URL; the transfer replies are queued per test (mockResolvedValueOnce).
  const queued = [];
  beforeEach(() => {
    authedFetch.mockReset();
    known = [];
    queued.length = 0;
    authedFetch.mockImplementation(async (url) => (isStudentList(url) ? studentReply(url) : (queued.shift() ?? reply(true, { preview: true, plan }))));
  });
  const queue = (...r) => queued.push(...r);
  afterEach(() => { document.body.innerHTML = ''; });

  it('offers the other students of the campus, never the course\'s own student', async () => {
    const w = await open();
    const names = w.findAll('#sib-target option').map((o) => o.text());
    expect(names).toEqual(['請選擇', '手足甲', '手足乙']);
  });

  it('loads every student of the campus (per_page=all), not just a first page', async () => {
    await open();
    expect(authedFetch.mock.calls.map(([url]) => url)).toContain('/api/v1/students?branch_id=7&per_page=all');
  });

  it('puts the student with the same parent first and picks them when there is only one (#6951)', async () => {
    known = [{ id: 3, name: '手足乙' }];
    const w = await open();
    expect(w.findAll('#sib-target option').map((o) => o.text())).toEqual(['請選擇', '手足乙（同一位家長）', '手足甲']);
    expect(w.find('#sib-target').element.value).toBe('3');
  });

  it('leaves the choice open when several students share the parent (#6951)', async () => {
    known = [{ id: 2, name: '手足甲' }, { id: 3, name: '手足乙' }];
    const w = await open();
    expect(w.find('#sib-target').element.value).toBe('');
  });

  it('rejects 0, negative and fractional counts instead of treating them as "all remaining"', async () => {
    const w = await open();
    await fill(w);
    for (const bad of ['0', '-2', '1.5']) {
      await w.find('#sib-sessions').setValue(bad);
      expect(button(w, '下一步：看金額').attributes('disabled')).toBeDefined();
      expect(w.find('#sib-sessions-err').exists()).toBe(true);
    }
    await w.find('#sib-sessions').setValue('');
    expect(button(w, '下一步：看金額').attributes('disabled')).toBeUndefined();
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(sent(0)).not.toHaveProperty('sessions'); // blank = all remaining, sent as omitted
  });

  it('moves focus into the dialog, keeps Tab inside, closes on Esc and gives focus back', async () => {
    const opener = document.createElement('button');
    document.body.appendChild(opener);
    opener.focus();
    const w = await open();
    expect(document.activeElement.id).toBe('sib-target');
    const last = [...w.element.querySelectorAll('button:not([disabled])')].pop();
    last.focus();
    await w.find('[role="dialog"]').trigger('keydown', { key: 'Tab' });
    expect(document.activeElement.id).toBe('sib-target'); // wrapped to the first control
    await w.find('[role="dialog"]').trigger('keydown', { key: 'Escape' });
    expect(w.emitted('close')).toHaveLength(1);
    await w.setProps({ show: false });
    expect(document.activeElement).toBe(opener);
  });

  it('cannot preview or confirm until a student and a reason are given, and confirm needs a preview', async () => {
    const w = await open();
    expect(button(w, '下一步：看金額').attributes('disabled')).toBeDefined();
    await fill(w);
    expect(button(w, '下一步：看金額').attributes('disabled')).toBeUndefined();
    expect(button(w, '確認轉給手足')).toBeUndefined(); // no confirm button before the amounts are shown
  });

  it('previews the server plan, then confirms with the same idempotency key and the same fields', async () => {
    queue(reply(true, { preview: true, plan }));
    queue(reply(true, { replayed: false, plan, transfer: { id: 5 } }));
    const w = await open();
    await fill(w);
    await w.find('#sib-sessions').setValue('3');
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(transferCalls()[0][0]).toBe('/api/v1/student-classes/10/sibling-transfer');
    expect(sent(0)).toMatchObject({ target_student_id: 2, sessions: 3, reason: '手足接課', preview: true });
    expect(w.get('[data-testid="sibling-preview"]').text()).toContain('$6000');
    expect(w.find('[data-testid="sibling-ack"]').exists()).toBe(false);

    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(sent(1)).toMatchObject({ target_student_id: 2, sessions: 3, preview: false });
    expect(sent(1).idempotency_key).toBe(sent(0).idempotency_key);
    expect(sent(1).idempotency_key.length).toBeGreaterThanOrEqual(8);
    expect(w.emitted('done')[0][0].transfer.id).toBe(5);
  });

  it('keeps subject and teacher unless picked, sends the picked ones and shows what will be created', async () => {
    const lesson = { ...plan, subject_name: '數學', teacher_name: '乙師' };
    queue(reply(true, { preview: true, plan }), reply(true, { preview: true, plan: lesson }), reply(true, { replayed: false, transfer: { id: 7 } }));
    const w = await open({ subjects: [{ value: 'English', label: '英文' }, { id: 31, value: 'Math', label: '數學' }], teachers: [{ id: 8, username: '乙師' }] });
    expect(w.findAll('#sib-subject option').map((o) => o.text())).toEqual(['和原本一樣', '數學']); // no id = cannot be sent
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(sent(0)).not.toHaveProperty('target_subject_id');
    expect(sent(0)).not.toHaveProperty('target_teacher_id');

    await w.find('#sib-subject').setValue('31');
    await w.find('#sib-teacher').setValue('8');
    expect(w.find('[data-testid="sibling-preview"]').exists()).toBe(false); // the old preview no longer describes the request
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(w.get('[data-testid="sibling-preview-lesson"]').text()).toBe('手足的新合約：數學／乙師');
    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(sent(2)).toMatchObject({ target_subject_id: 31, target_teacher_id: 8, preview: false });
  });

  it('keeps confirm disabled for a moment after the amounts appear, so a fast double tap cannot confirm them unread', async () => {
    queue(reply(true, { preview: true, plan }));
    const w = await open({ confirmDelayMs: 40 });
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(button(w, '確認轉給手足').attributes('disabled')).toBeDefined();
    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(transferCalls()).toHaveLength(1); // only the preview went out
    await new Promise((r) => setTimeout(r, 60));
    await flushPromises();
    expect(button(w, '確認轉給手足').attributes('disabled')).toBeUndefined();
  });

  it('keeps Tab in the dialog while waiting, then focuses the amounts and handles Esc', async () => {
    let respond;
    queue(new Promise((resolve) => { respond = resolve; }));
    const w = await open();
    await fill(w);
    const next = button(w, '下一步：看金額');
    const panel = w.get('[role="dialog"]').element;
    next.element.focus();
    await next.trigger('click');
    expect(next.attributes('disabled')).toBeDefined();
    expect(document.activeElement).toBe(panel);
    for (const shiftKey of [false, true]) {
      const tab = new KeyboardEvent('keydown', { key: 'Tab', shiftKey, bubbles: true, cancelable: true });
      document.activeElement.dispatchEvent(tab);
      expect(tab.defaultPrevented).toBe(true);
      expect(document.activeElement).toBe(panel);
    }
    respond(reply(true, { preview: true, plan }));
    await flushPromises();
    const preview = w.get('[data-testid="sibling-preview"]').element;
    expect(document.activeElement).toBe(preview);
    preview.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    expect(w.emitted('close')).toHaveLength(1);
  });

  it('leaves focus on the dialog when a preview fails', async () => {
    queue(reply(false, { message: '只能轉讓給同一分校的學生。' }));
    const w = await open();
    await fill(w);
    button(w, '下一步：看金額').element.focus();
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(document.activeElement).toBe(w.get('[role="dialog"]').element);
  });

  it.each(['same opening', 'course changed', 'closed', 'reopened'])(
    'leaves focus in the other dialog when a preview returns (%s)',
    async (context) => {
      let respond;
      queue(new Promise((resolve) => { respond = resolve; }));
      const opener = document.createElement('button');
      document.body.append(opener);
      opener.focus();
      const w = await open();
      await fill(w);
      const next = button(w, '下一步：看金額');
      next.element.focus();
      await next.trigger('click');
      if (context === 'course changed') await w.setProps({ courseId: 11 });
      if (context === 'reopened') {
        await w.setProps({ show: false });
        await w.setProps({ show: true });
      }
      const otherDialog = document.createElement('div');
      otherDialog.setAttribute('role', 'dialog');
      const otherButton = document.createElement('button');
      otherDialog.append(otherButton);
      document.body.append(otherDialog);
      otherButton.focus();
      if (context === 'closed') await w.setProps({ show: false });
      expect(document.activeElement).toBe(otherButton);
      respond(reply(true, { preview: true, plan }));
      await flushPromises();
      expect(w.find('[data-testid="sibling-preview"]').exists()).toBe(context === 'same opening');
      expect(document.activeElement).toBe(otherButton);
    },
  );

  it('an old wait cannot unlock a newer preview, and a preview without amounts is refused', async () => {
    queue(reply(true, { preview: true, plan }));
    queue(reply(true, { preview: true, plan }));
    queue(reply(true, { preview: true, plan: { moved_sessions: 4 } }));
    const w = await open({ confirmDelayMs: 80 });
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    await new Promise((r) => setTimeout(r, 50));
    await w.find('#sib-target').setValue('3'); // drops the preview and its timer
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    await new Promise((r) => setTimeout(r, 45)); // the first timer would have fired by now
    expect(button(w, '確認轉給手足').attributes('disabled')).toBeDefined();
    await w.find('#sib-target').setValue('2');
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(w.find('[data-testid="sibling-preview"]').exists()).toBe(false);
    expect(w.get('[role="alert"]').text()).toBe('試算結果不完整，請再試一次。');
  });

  it('a changed reason drops the preview, two clicks in one tick send once, and an empty confirm reply is not a success', async () => {
    queue(reply(true, { preview: true, plan }));
    queue(reply(true, { preview: true, plan }));
    queue(reply(true, {}));
    const w = await open();
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    await w.find('#sib-reason').setValue('改了原因');
    expect(w.find('[data-testid="sibling-preview"]').exists()).toBe(false);
    const next = button(w, '下一步：看金額');
    next.trigger('click'); next.trigger('click'); // same tick
    await flushPromises();
    expect(transferCalls()).toHaveLength(2);
    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(w.emitted('done')).toBeUndefined();
    expect(w.get('[role="alert"]').text()).toContain('沒有收到轉讓結果');
  });

  it('confirms with the token of the preview shown, and a stale preview has to be looked at again', async () => {
    queue(reply(true, { preview: true, plan }), reply(false, { message: '請重新看一次金額。', code: 'sibling_transfer_preview_stale' }));
    const w = await open();
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(sent(0)).not.toHaveProperty('preview_token');
    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(sent(1).preview_token).toBe(plan.preview_token);
    expect(w.emitted('done')).toBeUndefined();
    expect(w.get('[role="alert"]').text()).toBe('請重新看一次金額。');
    expect(button(w, '確認轉給手足')).toBeUndefined();
    expect(button(w, '下一步：看金額')).toBeDefined();
  });

  it('asks for an explicit confirmation when the two students share no family record', async () => {
    queue(reply(true, { preview: true, plan: { ...plan, family_link: false } }));
    queue(reply(true, { replayed: false, transfer: { id: 6 } }));
    const w = await open();
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(w.find('[data-testid="sibling-ack"]').exists()).toBe(true);
    expect(button(w, '確認轉給手足').attributes('disabled')).toBeDefined();
    await w.find('[data-testid="sibling-ack"] input').setValue(true);
    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(sent(1).acknowledge_no_family_link).toBe(true);
  });

  it('shows the server refusal and invalidates the preview when the target changes', async () => {
    queue(reply(true, { preview: true, plan }));
    queue(reply(false, { message: '只能轉讓給同一分校的學生。', code: 'sibling_transfer_cross_campus' }));
    const w = await open();
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    await button(w, '確認轉給手足').trigger('click');
    await flushPromises();
    expect(w.get('[role="alert"]').text()).toBe('只能轉讓給同一分校的學生。');
    expect(w.emitted('done')).toBeUndefined();
    await w.find('#sib-target').setValue('3');
    expect(w.find('[data-testid="sibling-preview"]').exists()).toBe(false);
  });

  it('uses a fresh key each time it is opened', async () => {
    const w = await open();
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    await w.setProps({ show: false });
    await w.setProps({ show: true });
    await fill(w);
    await button(w, '下一步：看金額').trigger('click');
    await flushPromises();
    expect(sent(1).idempotency_key).not.toBe(sent(0).idempotency_key);
  });
});
