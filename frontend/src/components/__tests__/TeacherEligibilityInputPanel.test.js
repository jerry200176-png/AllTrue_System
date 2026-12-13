import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import Panel from '../TeacherEligibilityInputPanel.vue';
import * as api from '../../lib/teacherEligibilityApi.js';

vi.mock('../../lib/teacherEligibilityApi.js', { spy: true });

beforeAll(() => {
  globalThis.ResizeObserver ||= class { observe() {} unobserve() {} disconnect() {} };
});

const roster = [{ teacher_id: 78, teacher_name: '測試老師' }];
const props = { start: '2026-09-01', end: '2026-09-30', branchId: 4, teachers: roster, userRole: 'director' };
const cash = { id: 53, teacher_id: 78, amount: 600, reason: '舊紀錄', starts_on: props.start, status: 'pending' };
const feed = (over = {}) => ({ events: [], achievements: [], deductions: [], admin_allowances: [], cash_adjustments: [cash], ...over });
const reads = api.fetchTeacherEligibilityInputs;
const deferred = () => {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
};
let panel;
function button(name) {
  const match = panel.findAll('button').find(b => b.text().includes(name));
  expect(match, name).toBeDefined();
  return match;
}
const dialog = () => new DOMWrapper(document.querySelector('[role="dialog"]'));
const form = () => dialog().get('form');
async function start(over = {}) {
  panel = mount(Panel, { props: { ...props, ...over }, attachTo: document.body });
  await flushPromises();
}
async function open(name = '新增一筆') {
  await button(name).trigger('click');
  await flushPromises();
  return form();
}

beforeEach(() => {
  vi.resetAllMocks();
  reads.mockResolvedValue(feed());
  api.updateTeacherEligibilityCashAdjustment.mockResolvedValue({});
  api.confirmTeacherEligibilityCashAdjustment.mockResolvedValue({});
  api.approveTeacherEligibilityCashAdjustment.mockResolvedValue({});
  api.updateTeacherEligibilityEvent.mockResolvedValue({});
  for (const call of ['Achievement', 'AdminAllowance', 'CashAdjustment', 'Deduction', 'Event']) {
    api['createTeacherEligibility' + call].mockResolvedValue({});
  }
});
afterEach(() => {
  panel?.unmount();
  document.body.replaceChildren();
});

describe('補登與待辦（#5313）', () => {
  it('counts only actionable reviews and keeps returned or finished records accessible on demand', async () => {
    reads.mockResolvedValue(feed({
      events: [{ id: 43, event_type: 'holiday', status: 'approved', event_date: props.start, evidence: '先前資料' }],
    }));
    await start({ userId: 78 });
    expect(panel.text()).toContain('待你處理 0 筆，全部 2 筆');
    expect(panel.text()).toContain('舊紀錄');
    expect(panel.text()).not.toContain('先前資料');
    const history = button('查看已處理 1 筆');
    expect(history.attributes('aria-expanded')).toBe('false');
    await history.trigger('click');
    expect(panel.text()).toContain('先前資料');
    expect(button('退回').element.disabled).toBe(false);
    expect(button('收起已處理 1 筆').attributes('aria-expanded')).toBe('true');
    await panel.setProps({ branchId: 5 });
    await flushPromises();
    expect(panel.text()).not.toContain('先前資料');
  });

  it.each([
    [null],
    [{ ...cash, branch_id: 9 }],
  ])('does not offer actions when the queue returns missing or mismatched campus data (%s)', async row => {
    reads.mockResolvedValue(feed({ cash_adjustments: [row] }));
    await start();
    expect(panel.get('[role=alert]').text()).toContain('資料不完整');
    expect(panel.get('[data-payroll-add]').element.disabled).toBe(true);
    expect(panel.find('[data-payroll-edit]').exists()).toBe(false);
  });

  it.each([
    ['cash_adjustments', 'CashAdjustment', {}],
    ['admin_allowances', 'AdminAllowance', { role_key: 'admin_assist', rate: 5 }],
    ['deductions', 'Deduction', { deduction_key: 'harassment' }],
  ])('keeps a missing start blank and requires an explicit date for %s', async (list, endpoint, extra) => {
    const record = { ...cash, ...extra, starts_on: null, ends_on: null, branch_id: 4 };
    reads.mockResolvedValue(feed({ cash_adjustments: [], [list]: [record] }));
    await start();
    const entry = await open('修改');
    expect(entry.findAll('input[type=date]').map(input => input.element.value)).toEqual(['', '']);
    expect(entry.get('input[type=date]').element.required).toBe(true);
    await entry.get('textarea').setValue('更正說明');
    await entry.trigger('submit');
    await flushPromises();
    expect(api['updateTeacherEligibility' + endpoint]).not.toHaveBeenCalled();
    expect(form().get('[role=alert]').text()).toContain('生效日');
    await entry.get('input[type=date]').setValue('2026-09-03');
    await entry.trigger('submit');
    await flushPromises();
    expect(api['updateTeacherEligibility' + endpoint]).toHaveBeenCalledExactlyOnceWith(53,
      expect.objectContaining({ branch_id: 4, starts_on: '2026-09-03', ends_on: null, reason: '更正說明' }));
  });

  it('requires explicit dates for an incomplete achievement instead of choosing today', async () => {
    const record = { id: 98, teacher_id: 78, outcome_key: 'other_commendation', starts_on: null, ends_on: null };
    reads.mockResolvedValue(feed({ cash_adjustments: [], achievements: [record] }));
    await start();
    const entry = await open('修改');
    const dates = entry.findAll('input[type=date]');
    expect(dates.map(input => input.element.value)).toEqual(['', '']);
    expect(dates.every(input => input.element.required)).toBe(true);
  });

  it('never reassigns an entry without a branch to whichever campus is selected', async () => {
    reads.mockResolvedValue(feed({ cash_adjustments: [{ ...cash, branch_id: null }] }));
    await start();
    expect(panel.text()).toContain('未指定分校');
    expect(panel.findAll('button').some(row => row.text() === '修改')).toBe(false);
    await panel.setProps({ userRole: 'super_admin' });
    await flushPromises();
    const entry = await open('修改');
    await entry.trigger('submit');
    await flushPromises();
    expect(api.updateTeacherEligibilityCashAdjustment).toHaveBeenCalledExactlyOnceWith(53, expect.objectContaining({
      branch_id: null, teacher_id: 78, amount: 600, starts_on: props.start,
    }));
  });

  it.each([
    ['cash_adjustments', {}],
    ['admin_allowances', { role_key: 'admin_assist' }],
    ['deductions', { deduction_key: 'other' }],
  ])('shows who is waiting without offering the same person the final approval for %s', async (list, extra) => {
    const confirmed = { ...cash, ...extra, director_confirmed_at: '2026-09-03', director_confirmed_by: '91' };
    reads.mockResolvedValue(feed({ cash_adjustments: [], [list]: [confirmed] }));
    await start({ userRole: 'super_admin', userId: 91 });
    expect(panel.text()).toContain('待你處理 0 筆');
    expect(panel.text()).toContain('待其他總部人員核准');
    expect(panel.findAll('button').some(row => row.text() === '總部核准')).toBe(false);
    await panel.setProps({ userId: '92' });
    await flushPromises();
    expect(panel.text()).toContain('待你處理 1 筆');
    expect(button('總部核准').element.disabled).toBe(false);
  });

  it('keeps own entries visible while respecting the existing approval and rate adjustment rules', async () => {
    reads.mockResolvedValue(feed({
      cash_adjustments: [{ ...cash, director_confirmed_at: '2026-09-03', director_confirmed_by: 99 }],
      admin_allowances: [{ ...cash, id: 102, role_key: 'holiday_16h' }],
    }));
    await start({ userRole: 'super_admin', userId: '78' });
    expect(panel.text()).toContain('待你處理 0 筆，全部 2 筆');
    expect(panel.findAll('[role="group"]')).toHaveLength(0);
    expect(panel.text()).toContain('測試老師');
  });

  it('matches the visible teacher even when the old list still contains another teacher', async () => {
    reads.mockResolvedValue(feed({
      cash_adjustments: [cash, { ...cash, id: 54, teacher_id: 811, reason: '另一位尚未處理' }],
    }));
    await start({ filtering: true });
    expect(panel.text()).toContain('舊紀錄');
    expect(panel.text()).not.toContain('另一位尚未處理');
    await panel.setProps({ teachers: [] });
    expect(panel.text()).toContain('查無符合的補登資料');
    expect(panel.find('[data-payroll-edit]').exists()).toBe(false);
    await panel.setProps({ filtering: false, teachers: roster });
    expect(panel.text()).toContain('另一位尚未處理');
    expect(panel.text()).toContain('老師編號 811');
    expect(reads).toHaveBeenCalledTimes(1);
  });

  it('starts with the queue, no editor or holiday entry, and keeps empty rosters readable', async () => {
    await start({ teachers: [] });
    expect(panel.text()).toContain('舊紀錄');
    expect(button('新增一筆').element.disabled).toBe(true);
    expect(panel.find('form').exists()).toBe(false);
    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(panel.text()).not.toContain('請填證明');
    expect(panel.text()).toContain('沒有可選');
  });

  it.each([
    ['achievement', 'Achievement'], ['deduction', 'Deduction'], ['allowance', 'AdminAllowance'], ['cash', 'CashAdjustment'],
  ])('submits only the selected %s, then refreshes the queue once', async (kind, endpoint) => {
    await start();
    const entry = await open();
    const type = entry.get('select[aria-label="資料類型"]');
    expect(type.findAll('option').map(row => row.element.value)).toEqual(['achievement', 'deduction', 'allowance', 'cash']);
    await type.setValue(kind);
    await entry.get('select[required]').setValue('78');
    await entry.get('textarea').setValue('測試依據');
    if (kind === 'cash') await entry.get('input[type="number"]').setValue('500');
    await entry.trigger('submit');
    await flushPromises();
    expect(api['createTeacherEligibility' + endpoint]).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
      branch_id: 4, teacher_id: 78, starts_on: props.start, [kind === 'achievement' ? 'evidence' : 'reason']: '測試依據',
    }));
    expect(api.createTeacherEligibilityEvent).not.toHaveBeenCalled();
    expect(reads).toHaveBeenCalledTimes(2);
    expect(panel.emitted('changed')).toHaveLength(1);
    expect(document.querySelector('[role="dialog"]')).toBeNull();
  });

  it('locks the edit type, rejects a duplicate submit and preserves the original record after failure', async () => {
    const save = deferred();
    api.updateTeacherEligibilityCashAdjustment.mockReturnValueOnce(save.promise);
    await start();
    const entry = await open('修改');
    expect(entry.find('select[aria-label="資料類型"]:enabled').exists()).toBe(false);
    expect(entry.get('textarea').element.value).toBe('舊紀錄');
    await entry.get('textarea').setValue('更正說明');
    await entry.trigger('submit');
    await entry.trigger('submit');
    expect(api.updateTeacherEligibilityCashAdjustment).toHaveBeenCalledExactlyOnceWith(53,
      expect.objectContaining({ teacher_id: 78, amount: 600, reason: '更正說明', branch_id: 4 }));
    save.reject(new Error('保存失敗'));
    await flushPromises();
    expect(form().get('[role="alert"]').text()).toContain('保存失敗');
    expect(form().get('textarea').element.value).toBe('更正說明');
    await form().trigger('submit');
    await flushPromises();
    expect(api.updateTeacherEligibilityCashAdjustment).toHaveBeenCalledTimes(2);
    expect(api.createTeacherEligibilityCashAdjustment).not.toHaveBeenCalled();
    expect(panel.emitted('changed')).toHaveLength(1);
  });

  it('never switches an edit with a missing original ID into a new cash adjustment', async () => {
    reads.mockResolvedValueOnce(feed({ cash_adjustments: [{ ...cash, id: null }] }));
    await start();
    const edit = panel.findAll('button').find(b => b.text() === '修改');
    if (edit && !edit.element.disabled) {
      await edit.trigger('click');
      await flushPromises();
      if (document.querySelector('[role="dialog"] form')) await form().trigger('submit');
    }
    expect(api.createTeacherEligibilityCashAdjustment).not.toHaveBeenCalled();
    expect(api.updateTeacherEligibilityCashAdjustment).not.toHaveBeenCalled();
  });

  it('retains the original ID when an existing leave entry is edited', async () => {
    reads.mockResolvedValue(feed({
      cash_adjustments: [],
      events: [{ id: 6, teacher_id: 78, event_date: props.start, event_type: 'leave', hours: 2, evidence: '原有請假' }],
    }));
    await start();
    const entry = await open('修改');
    expect(entry.text()).toContain('請假');
    await entry.trigger('submit');
    await flushPromises();
    expect(api.updateTeacherEligibilityEvent).toHaveBeenCalledWith(6, expect.objectContaining({
      teacher_id: 78, event_type: 'leave', hours: 2, evidence: '原有請假', branch_id: 4,
    }));
    expect(api.createTeacherEligibilityEvent).not.toHaveBeenCalled();
  });

  it('clears the old rows immediately and ignores a late response for the previous campus and month', async () => {
    const stale = deferred(), current = deferred();
    reads.mockReturnValueOnce(stale.promise).mockReturnValueOnce(current.promise);
    await start();
    const newer = { branchId: 5, start: '2026-10-01', end: '2026-10-31' };
    await panel.setProps(newer);
    expect(reads).toHaveBeenLastCalledWith(newer);
    current.resolve(feed({ cash_adjustments: [{ ...cash, amount: 100, reason: '新分校' }] }));
    await flushPromises();
    stale.resolve(feed());
    await flushPromises();
    expect(panel.text()).toContain('新分校');
    expect(panel.text()).not.toContain('舊紀錄');
    const entry = await open();
    expect(entry.get('input[type="date"]').element.value).toBe(newer.start);
    await panel.setProps({ ...props });
    await flushPromises();
    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(panel.text()).not.toContain('新分校');
  });

  it('does not close a new draft when an earlier submission completes in another period', async () => {
    const oldSave = deferred();
    api.updateTeacherEligibilityCashAdjustment.mockReturnValueOnce(oldSave.promise);
    await start();
    await open('修改');
    await form().trigger('submit');
    await panel.setProps({ start: '2026-10-01', end: '2026-10-31' });
    await flushPromises();
    const entry = await open();
    await entry.get('textarea').setValue('新月份');
    oldSave.resolve({});
    await flushPromises();
    expect(form().get('textarea').element.value).toBe('新月份');
    expect(panel.emitted('changed')).toBeUndefined();
    expect(reads).toHaveBeenCalledTimes(2);
  });

  it('distinguishes a failed fetch from no records, and offers a retry without another write', async () => {
    reads.mockRejectedValueOnce(new Error('待辦讀取失敗'));
    await start();
    expect(panel.get('[role="alert"]').text()).toContain('待辦讀取失敗');
    expect(panel.text()).not.toContain('沒有待');
    await button('重試').trigger('click');
    await flushPromises();
    expect(panel.text()).toContain('舊紀錄');
    expect(panel.text()).not.toContain('讀取失敗');
    expect(panel.emitted('changed')).toBeUndefined();
  });

  it('prevents repeated confirmations and keeps the director and HQ actions separate', async () => {
    const first = deferred();
    api.confirmTeacherEligibilityCashAdjustment.mockReturnValueOnce(first.promise);
    reads.mockResolvedValueOnce(feed()).mockResolvedValue(feed({
      cash_adjustments: [{ ...cash, director_confirmed_at: '2026-09-03T00:00:00Z' }],
    }));
    await start();
    const confirm = button('主任確認');
    confirm.element.click();
    confirm.element.click();
    await nextTick();
    expect(api.confirmTeacherEligibilityCashAdjustment).toHaveBeenCalledExactlyOnceWith(53);
    first.resolve({});
    await flushPromises();
    expect(panel.text()).toContain('待總部核准');
    expect(panel.findAll('button').some(row => row.text() === '總部核准')).toBe(false);
    await panel.setProps({ userRole: 'super_admin' });
    await flushPromises();
    await button('總部核准').trigger('click');
    expect(api.approveTeacherEligibilityCashAdjustment).toHaveBeenCalledExactlyOnceWith(53);
  });
});
