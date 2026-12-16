import { mount, flushPromises } from '@vue/test-utils';
import axe from 'axe-core';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import MonthlyDraftsPanel from '../MonthlyDraftsPanel.vue';

const mockFetch = vi.fn();
vi.mock('../../../lib/authedFetch', () => ({
  getAccessToken: async () => 'tok',
  authedFetch: (...a) => mockFetch(...a),
}));

const row = (id, over = {}) => ({
  student_class_id: id, student_name: `學生${id}`, subject: '數學', current_end_date: '2026-10-01',
  proposed_start_date: '2026-10-02', proposed_end_date: '2099-11-01', period_sessions: 4, amount: 4000,
  due_date: '2026-10-10', status: 'ready', blocker_code: null, blocker_message: null, ...over,
});
const data = [
  row(1), row(2), row(3, { proposed_end_date: '2020-01-01' }),
  row(4, { status: 'blocked', blocker_message: '有 3 堂已上課沒有帳單' }),
  row(5, { status: 'lapsed_no_lessons' }),
];
const res = (body, ok = true, status = 200) => ({ ok, status, json: async () => body });
let wrapper;
const mountIt = () => mount(MonthlyDraftsPanel, { attachTo: document.body });
const btn = (t) => wrapper.findAll('button').find((b) => b.text().includes(t));

beforeEach(() => {
  mockFetch.mockReset();
  mockFetch.mockImplementation(async (url) => (String(url).includes('monthly-drafts') ? res({ data }) : res({})));
});
afterEach(() => wrapper?.unmount());

it('renders three sections', async () => {
  wrapper = mountIt();
  await flushPromises();
  const t = wrapper.text();
  expect(t).toContain('可開立（3）');
  expect(t).toContain('有 3 堂已上課沒有帳單');
  expect(t).toContain('按「回報給總部」請總部補開');
  expect(t).not.toContain('請聯絡總部');
  expect(t).toContain('到課程管理結案');
});

it('需補開 rows open the in-app report for HQ, prefilled with the course id', async () => {
  const sent = [];
  const onReport = (e) => sent.push(e.detail);
  window.addEventListener('alltrue-open-bug-report', onReport);
  try {
    wrapper = mountIt();
    await flushPromises();
    await wrapper.get('[data-testid="mdp-ask-hq-4"]').trigger('click');
    expect(sent).toHaveLength(1);
    expect(sent[0].relatedReference).toContain('課程ID 4');
    expect(sent[0].description).toContain('需要總部補開');
  } finally {
    window.removeEventListener('alltrue-open-bug-report', onReport);
  }
});

it('batch confirm renews each selected row with proposed_end_date; failure shows message', async () => {
  mockFetch.mockImplementation(async (url) => {
    if (String(url).includes('monthly-drafts')) return res({ data });
    if (String(url).includes('/student-classes/2/')) return res({ message: '已有重複續約' }, false, 409);
    return res({});
  });
  wrapper = mountIt();
  await flushPromises();
  await wrapper.find('thead [role=checkbox]').trigger('click');
  expect(btn('確認開立 2 筆（共 NT$ 8,000）')).toBeTruthy();
  await btn('確認開立 2 筆').trigger('click');
  await flushPromises();
  await vi.waitFor(() => expect(document.body.querySelector('[data-testid="confirm-dialog-confirm"]')).toBeTruthy());
  document.body.querySelector('[data-testid="confirm-dialog-confirm"]').click();
  await flushPromises();
  const renews = mockFetch.mock.calls.filter(([u]) => String(u).includes('renew-monthly'));
  expect(renews.map(([u]) => u)).toEqual([
    '/api/v1/student-classes/1/renew-monthly', '/api/v1/student-classes/2/renew-monthly',
  ]);
  expect(JSON.parse(renews[0][1].body)).toEqual({ end_date: '2099-11-01' });
  expect(wrapper.text()).toContain('已有重複續約');
});

it('disables confirm for a past proposed end date', async () => {
  wrapper = mountIt();
  await flushPromises();
  const past = wrapper.findAll('tbody tr')[2];
  expect(past.find('[role=checkbox]').attributes('disabled')).toBeDefined();
  expect(past.text()).toContain('不能開立');
  expect(past.findAll('button:not([role=checkbox])')).toHaveLength(0);
});

it('#4488 select-all covers only rows that can be opened and reads checked / mixed', async () => {
  wrapper = mountIt();
  await flushPromises();
  const head = () => wrapper.find('thead [role=checkbox]').element;
  await wrapper.find('thead [role=checkbox]').trigger('click');
  // Row 3's period already ended (disabled), so "all" means rows 1 and 2.
  expect(head().getAttribute('aria-checked')).toBe('true');
  await wrapper.find('[aria-label="選取 學生1"]').trigger('click');
  expect(head().getAttribute('aria-checked')).toBe('mixed');
  expect(btn('確認開立 1 筆')).toBeTruthy();
});

it('has no axe violations with all three sections and a selection bar', async () => {
  wrapper = mountIt();
  await flushPromises();
  await wrapper.find('thead [role=checkbox]').trigger('click');
  const r = await axe.run(wrapper.element, { rules: { 'color-contrast': { enabled: false } } });
  expect(r.violations.map((v) => v.id)).toEqual([]);
  expect(wrapper.find('[data-testid="mdp-bulk"]').exists()).toBe(true);
});
