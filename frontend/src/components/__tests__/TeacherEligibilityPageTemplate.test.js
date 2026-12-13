import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import axe from 'axe-core';
import TeacherEligibilityPage from '../../pages/TeacherEligibilityPage.vue';

// #4989: 正職薪資要件 on components/ui, mounted with fetch mocked (fake data only).
beforeAll(() => {
  globalThis.ResizeObserver ||= class { observe() {} unobserve() {} disconnect() {} };
});

const teacher = (over = {}) => ({
  teacher_id: 701,
  teacher_name: '測試老師甲',
  overall_status: 'qualifies',
  review_required: false,
  settlement: {
    regular_subject_count: 4, tutoring_trial_subject_count: 2, payroll_subject_count: 6, one_to_three_count: 3,
    subject_count_bonus: 1200, one_to_three_bonus: 300, multiplier_pct: 105, weighted_bonus_amount: 2100,
    total_payout: 36000, payout_is_draft: false, adjustments: [{ label: '行政加給', amount: 500 }],
    multiplier_parts: [{ key: 'base', label: '基本', pct: 100 }],
  },
  components: { weekly_16_segments: { status: 'qualifies', metrics: { total_segments: 20, meets_16_segments: true, week_count: 1, qualifying_weeks: 1, weeks: [{ metrics: { week_start: '2026-08-03', week_end: '2026-08-09', total_segments: 20, meets_16_segments: true } }] } } },
  ...over,
});
const rules = {
  policy_version: '115.08', effective_from: '2026-07-01', weekly_segment_threshold: 15, weekly_segment_month_bonus: 3600,
  holiday_required_hours: 14, holiday_multiplier_pass: 8, weekday_cutoff: '17:30', weekday_extra_rate_per_segment: 1.5,
  weekday_rate_cap: 6, new_hire_guarantee_months: 4, new_hire_guarantee_amount: 2300,
  one_to_three_unit_bonus: 120, subject_count_rate_threshold: 21, subject_count_rate_bonus: 4,
};
const payload = (over = {}) => ({
  teachers: [teacher(), teacher({ teacher_id: 702, teacher_name: '測試老師乙', overall_status: 'review', review_required: true })],
  period: { start: '2026-11-01', end: '2026-11-30' },
  policy_version: '115.07',
  branch_subject_total: 12,
  lock: { status: 'draft' },
  ...over,
});
const json = (body, status = 200) => ({ ok: status < 400, status, json: async () => body, text: async () => JSON.stringify(body) });
const source = readFileSync(resolve(__dirname, '../../pages/TeacherEligibilityPage.vue'), 'utf8');
const legacyList = JSON.parse(readFileSync(resolve(__dirname, '../../../../scripts/ui-legacy-pages.json'), 'utf8'));

let wrapper;
let fetchMock;
const urls = () => fetchMock.mock.calls.map(([u]) => String(u));
const eligibilityReads = () => urls().filter((u) => u.includes('/teacher-eligibility') && !u.includes('/inputs'));
const stubs = { TeacherEligibilityInputPanel: true };
const mountPage = async (props = {}) => {
  wrapper = mount(TeacherEligibilityPage, {
    props: { branchId: 3, userRole: 'director', ...props },
    attachTo: document.body,
    global: { stubs },
  });
  await flushPromises();
  return wrapper;
};

const queue = () => ({
  events: [], achievements: [], deductions: [], admin_allowances: [],
  cash_adjustments: [{ id: 51, teacher_id: 701, amount: 200, starts_on: '2026-11-01', reason: '測試補登', status: 'pending' }],
});
async function mountWithInputs() {
  wrapper = mount(TeacherEligibilityPage, {
    props: { branchId: 3, userRole: 'director', userId: 91 },
    attachTo: document.body,
  });
  await flushPromises();
}

beforeEach(() => {
  vi.setSystemTime(new Date(2026, 10, 15, 12));
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'unit-test-token' }));
  fetchMock = vi.fn(async () => json(payload()));
  vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { wrapper?.unmount(); wrapper = null; vi.useRealTimers(); vi.unstubAllGlobals(); localStorage.clear(); });

describe('TeacherEligibilityPage on the template', () => {
  it('waits for a scoped roster before any input read, then removes previous names on a failed campus change', async () => {
    let release;
    const requests = [];
    fetchMock.mockImplementation((url) => {
      requests.push(new URL(url, location.origin));
      if (String(url).includes('/inputs')) return Promise.resolve(json(queue()));
      return new Promise(resolve => { release = resolve; });
    });
    await mountWithInputs();
    expect(requests.map(url => url.pathname.endsWith('/inputs'))).toEqual([false]);
    release(json(payload({ settled_elsewhere: [{ teacher_id: 703, teacher_name: '測試跨校老師', campus_name: '其他校' }] })));
    await flushPromises();
    expect(requests).toHaveLength(2);
    expect(Object.fromEntries(requests[1].searchParams)).toEqual({
      start: '2026-11-01', end: '2026-11-30', branch_id: '3',
    });
    expect(wrapper.text()).toContain('測試跨校老師');
    await wrapper.setProps({ branchId: 4 });
    await flushPromises();
    expect(wrapper.text()).not.toContain('測試跨校老師');
    release(json({ message: '讀取失敗' }, 503));
    await flushPromises();
    expect(wrapper.text()).not.toContain('測試跨校老師');
    expect(wrapper.find('.eligibility-input-panel').exists()).toBe(false);
    expect(requests).toHaveLength(3);
  });

  it.each([
    ['missing fields', {}],
    ['invalid teacher', payload({ teachers: [null] })],
    ['wrong month', payload({ period: { start: '2026-10-01', end: '2026-10-31' } })],
    ['wrong campus', payload({ lock: { status: 'draft', branch_id: 4 } })],
    ['invalid lock', payload({ lock: { status: 'missing' } })],
  ])('does not enable actions or read inputs on an unusable report (%s)', async (_, report) => {
    fetchMock.mockResolvedValue(json(report));
    await mountWithInputs();
    expect(wrapper.get('[role="alert"]').text()).toContain('無法載入正職薪資要件');
    expect(wrapper.find('.eligibility-input-panel').exists()).toBe(false);
    expect(wrapper.findAll('.header-actions button').slice(1).every(button => button.element.disabled)).toBe(true);
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it.each([200, 503])('waits for the totals refresh (%s) after a fast queue response before accepting another draft', async (status) => {
    let release;
    let reports = 0;
    fetchMock.mockImplementation(async (url, options) => {
      if (options?.method === 'POST') return json({ status: 'pending_hq_approval' });
      if (String(url).includes('/inputs')) return json(queue());
      if (++reports === 1) return json(payload());
      return new Promise(resolve => { release = resolve; });
    });
    await mountWithInputs();
    const confirm = wrapper.findAll('.eligibility-input-panel button').find(button => button.text() === '主任確認');
    await confirm.trigger('click');
    await flushPromises();
    const add = wrapper.get('[data-payroll-add]');
    expect(add.element.disabled).toBe(true);
    await add.trigger('click');
    await flushPromises();
    expect(document.querySelector('[role=dialog]')).toBeNull();
    release(json(payload(), status));
    await flushPromises();
    if (status === 200) expect(wrapper.get('[data-payroll-add]').element.disabled).toBe(false);
    else expect(wrapper.get('[role=alert]').text()).toContain('待辦已更新');
    expect(fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')).toHaveLength(1);
  });

  it('keeps a successful change distinct from a failed totals refresh and retries only the read', async () => {
    await mountPage();
    fetchMock.mockResolvedValueOnce(json({ message: '暫時無法更新' }, 503));
    wrapper.getComponent({ name: 'TeacherEligibilityInputPanel' }).vm.$emit('changed');
    await flushPromises();
    const alert = wrapper.get('[role="alert"]');
    expect(alert.text()).toContain('待辦已更新');
    expect(alert.text()).toContain('不用再送一次');
    expect(wrapper.find('.policy-chip').exists()).toBe(false);
    const lock = wrapper.findAll('.header-actions button').find(button => button.text() === '鎖定本月');
    expect(lock.element.disabled).toBe(true);
    await alert.get('button').trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    expect(eligibilityReads()).toHaveLength(3);
    expect(fetchMock.mock.calls.map(([, options]) => options?.method ?? 'GET')).toEqual(['GET', 'GET', 'GET']);
  });

  it('passes the current user to the queue without changing the API filter when switching people', async () => {
    await mountPage({ userRole: 'super_admin', userId: 91 });
    const panel = () => wrapper.getComponent({ name: 'TeacherEligibilityInputPanel' });
    expect(panel().props('userId')).toBe(91);
    expect(panel().props('userRole')).toBe('super_admin');
    await wrapper.setProps({ userId: 92 });
    await flushPromises();
    expect(panel().props('userId')).toBe(92);
    expect(eligibilityReads()).toHaveLength(2);
    expect(eligibilityReads()[1]).toBe(eligibilityReads()[0]);
  });

  it('is off the legacy list and uses no At* components or scoped style', () => {
    expect(legacyList).not.toContain('src/pages/TeacherEligibilityPage.vue');
    expect(source).not.toMatch(/design-system\/At/);
    expect(source).not.toContain('<style');
  });

  it('shows the current report rules only on request, without reading or changing pay', async () => {
    const person = teacher({ settlement: {
      ...teacher().settlement,
      regular_subject_count: 168, tutoring_trial_subject_count: 16, payroll_subject_count: 23,
      subject_count_bonus: 14500, multiplier_pct: 112, weighted_bonus_amount: 16643, total_payout: 20743,
      one_to_three_bonus: 360,
      weekly_segment_bonus_amount: 3600,
      multiplier_parts: [
        { key: 'base', label: '基本', pct: 100 },
        { key: 'holiday_16_hours', label: '假日14小時倍率', pct: 8 },
        { key: 'subject_count_threshold', label: '科目數21科倍率', pct: 4 },
      ],
      adjustments: [{ label: '15段課', amount: 3600 }, { label: '代班補貼', amount: 500 }],
    } });
    fetchMock.mockResolvedValueOnce(json(payload({ policy_version: '115.08', rule_summary: rules, branch_subject_total: 23, teachers: [person] })));
    await mountPage();
    const notice = wrapper.get('[data-testid="eligibility-calibration-notice"]');
    expect(notice.text()).toContain('2026-11-15');
    const guide = wrapper.get('details[data-payroll-rules]');
    expect(guide.element.open).toBe(false);
    expect(guide.get('summary').text()).toContain('獎金規則');
    await guide.get('summary').trigger('click');
    expect(guide.element.open).toBe(true);
    for (const fragment of ['15 段', '3,600', '14 小時', '8%', '17:30', '1.5%', '6%', '4 個月', '2,300', '120 元', '21 科', '4%']) {
      expect(guide.text()).toContain(fragment);
    }
    expect(eligibilityReads()).toHaveLength(1);
    const first = wrapper.get('.teacher-card');
    expect(first.get('summary').text()).toContain('每週都滿 15 段');
    expect(first.text()).toContain('一對三總計 3 × 120');
    expect(first.text()).toContain('假日14小時倍率');
    expect(first.text()).toContain('科目數21科倍率');
    expect(first.text()).not.toContain('15段課');
    expect(first.text()).toContain('代班補貼');
    expect(first.text()).not.toContain('16 段');
    expect(first.text()).toContain('($14,500 + $360) × 112% = $16,643');
    expect(first.text()).toContain('$20,743');
    expect(wrapper.text().match(/制度 115\.08/g)).toHaveLength(1);
  });

  it.each([
    ['older server', {}],
    ['other version', { rule_summary: { ...rules, policy_version: '114.12' } }],
    ['not effective', { rule_summary: { ...rules, effective_from: '2027-01-01' } }],
    ['invalid calendar date', { rule_summary: { ...rules, effective_from: '2026-02-30' } }],
    ['invalid date on current version', { policy_version: '115.07', rule_summary: { ...rules, policy_version: '115.07', effective_from: '2026-06-31' } }],
    ['missing hours', { rule_summary: { ...rules, holiday_required_hours: null } }],
    ['invalid time', { rule_summary: { ...rules, weekday_cutoff: '24:99' } }],
    ['locked month', { lock: { status: 'locked' }, rule_summary: rules }],
    ['locked current policy', { policy_version: '115.07', lock: { status: 'locked' } }],
  ])('never guesses the rules for %s or keeps another campus visible', async (_reason, data) => {
    fetchMock.mockResolvedValueOnce(json(payload({ policy_version: '115.08', rule_summary: rules })));
    await mountPage();
    expect(wrapper.find('[data-payroll-rules]').exists()).toBe(true);
    fetchMock.mockImplementation(async () => json(payload({ policy_version: '115.08', ...data })));
    await wrapper.setProps({ branchId: 4 });
    await flushPromises();
    expect(wrapper.find('[data-payroll-rules]').exists()).toBe(false);
    expect(wrapper.find('.teacher-card').exists()).toBe(true);
    expect(wrapper.find('[data-testid="eligibility-calibration-notice"]').exists()).toBe(true);
    expect(wrapper.find('.teacher-card').text()).not.toContain('× 120');
    expect(wrapper.find('.teacher-card').text()).not.toContain('× 100');
    expect(wrapper.find('.teacher-card').text()).not.toContain('16 段');
  });

  it('keeps the guide hook, one h2, the same read and one line per teacher', async () => {
    await mountPage();
    expect(wrapper.find('[data-guide="eligibility-header"]').exists()).toBe(true);
    expect(wrapper.findAll('h2')).toHaveLength(1);
    expect(eligibilityReads()[0]).toContain('branch_id=3');
    expect(wrapper.findAll('table')).toHaveLength(0); // the wide table is gone: one list for every width
    expect(wrapper.findAll('.desktop-table.mobile-list .teacher-card')).toHaveLength(2);
    expect(wrapper.findAll('.teacher-card[open]')).toHaveLength(0);
    expect(wrapper.find('.summary-grid').text()).toContain('正職老師2 位');
    expect(wrapper.find('.summary-grid').text()).toContain('不含 1 位還沒確定的老師');
    const first = wrapper.find('.teacher-card');
    expect(first.find('summary').text()).toContain('測試老師甲');
    expect(first.find('summary').text()).toContain('科目數 6 科・每週都滿 16 段');
    expect(first.find('summary').text()).toContain('可發放');
    expect(first.find('summary').text()).toContain('$36,000');
    expect(wrapper.findAll('.teacher-card summary')[1].text()).toContain('要處理');
    // Opened, a teacher shows how the amount was worked out, line by line.
    expect(first.text()).toContain('核薪總科目數 6 科（正課 0.5＋輔導試聽 0.25）');
    expect(first.text()).toContain('一對三總計 3 × 100');
    expect(first.find('.multiplier-cell').text()).toContain('基本 100%');
    expect(first.find('.multiplier-cell').text()).toContain('105%');
    expect(first.text()).toContain('行政加給+$500');
  });

  it('search filters both layouts and shows the empty wording', async () => {
    await mountPage();
    await wrapper.get('.search-label input').setValue('不存在');
    await flushPromises();
    expect(wrapper.text()).toContain('查詢期間沒有符合條件的正職老師');
    expect(wrapper.find('.desktop-table').exists()).toBe(false);
    expect(wrapper.find('.mobile-list').exists()).toBe(false);
  });

  it('shows a skeleton while loading and a retryable alert on error', async () => {
    let release;
    fetchMock.mockImplementationOnce(() => new Promise((r) => { release = () => r(json(payload())); }));
    wrapper = mount(TeacherEligibilityPage, { props: { branchId: 3, userRole: 'director' }, global: { stubs } });
    await flushPromises();
    expect(wrapper.find('[data-testid="eligibility-loading"]').exists()).toBe(true);
    release();
    await flushPromises();
    expect(wrapper.find('[data-testid="eligibility-loading"]').exists()).toBe(false);

    fetchMock.mockImplementationOnce(async () => json({ message: '薪資要件資料暫時無法載入' }, 503));
    await wrapper.get('.header-actions button').trigger('click');
    await flushPromises();
    expect(wrapper.find('[role="alert"]').text()).toContain('無法載入正職薪資要件');
    const before = eligibilityReads().length;
    const retry = wrapper.findAll('[role="alert"] button').find((b) => b.text() === '重試');
    await retry.trigger('click');
    await flushPromises();
    expect(eligibilityReads().length).toBe(before + 1);
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
  });

  it('locked month disables recalculation; only super_admin can reopen', async () => {
    fetchMock.mockImplementation(async () => json(payload({ lock: { status: 'locked' } })));
    await mountPage();
    const labels = () => wrapper.findAll('.header-actions button').map((b) => b.text());
    expect(labels()).toContain('已鎖定');
    expect(labels()).not.toContain('重開結算');
    wrapper.unmount();
    await mountPage({ userRole: 'super_admin' });
    expect(labels()).toContain('重開結算');
  });

  it('a locked month shows what today\'s rules give next to the locked total', async () => {
    const compared = [teacher({ recalculated: { calculated_payout: 36500, calculation_status: 'calculated', difference: 500 } }),
      teacher({ teacher_id: 702, teacher_name: '測試老師乙', recalculated: { calculated_payout: 36000, calculation_status: 'calculated', difference: 0 } })];
    fetchMock.mockImplementation(async (url) => json(payload({ lock: { status: 'locked' }, ...(String(url).includes('compare=1') ? { teachers: compared } : {}) })));
    await mountPage();
    expect(eligibilityReads().some((u) => u.includes('compare=1'))).toBe(true);
    expect(wrapper.find('[data-testid="eligibility-recalculation-note"]').text()).toBe('照現在的算法重算，1 位老師金額不同，合計多 $500。鎖定的數字沒有變。');
    expect(wrapper.find('.desktop-table .total-cell').text()).toContain('現在的算法 $36,500（多 $500）');
    expect(wrapper.find('.desktop-table').text()).toContain('36,000');
  });

  it('a slow answer for a campus the user has left does not replace what is on screen', async () => {
    const answers = [];
    fetchMock.mockImplementation((url) => new Promise((release) => { answers.push({ url: String(url), release }); }));
    await mountPage();
    await wrapper.setProps({ branchId: 4 }); // the page reloads for the new campus while the first read is still out
    await flushPromises();
    const reads = answers.filter((a) => a.url.includes('/teacher-eligibility?'));
    expect(reads).toHaveLength(2);
    reads[1].release(json(payload({ teachers: [teacher({ teacher_name: '新分校的老師' })] })));
    await flushPromises();
    reads[0].release(json(payload({ teachers: [teacher({ teacher_name: '舊分校的老師' })] })));
    await flushPromises();
    expect(wrapper.find('.desktop-table').text()).toContain('新分校的老師');
    expect(wrapper.find('.desktop-table').text()).not.toContain('舊分校的老師');
  });

  it('lists what needs handling first, and narrows the table to one teacher on request', async () => {
    fetchMock.mockImplementation(async () => json(payload({ teachers: [
      teacher(),
      teacher({ teacher_id: 702, teacher_name: '測試老師乙', overall_status: 'review', review_required: true,
        pending_items: [{ code: 'holiday_16_hours', label: '假日16小時倍率', reason: '倍率調整尚未完成主任確認及總部核准。' }] }),
    ] })));
    await mountPage();
    const attention = wrapper.find('[data-testid="eligibility-attention"]');
    expect(attention.text()).toContain('需要你處理（1）');
    expect(attention.text()).toContain('測試老師乙');
    expect(attention.text()).toContain('假日16小時倍率：倍率調整尚未完成主任確認及總部核准。');
    expect(wrapper.find('select').exists()).toBe(false); // the page is always one settlement month
    await attention.find('button').trigger('click');
    expect(wrapper.findAll('.desktop-table .teacher-card')).toHaveLength(1);
    expect(wrapper.find('.desktop-table').text()).toContain('測試老師乙');
    expect(wrapper.findAll('.teacher-card[open]')).toHaveLength(1); // the only teacher in view is opened
  });

  it('shows no list when nothing needs handling', async () => {
    fetchMock.mockImplementation(async () => json(payload({ teachers: [teacher()] })));
    await mountPage();
    expect(wrapper.find('[data-testid="eligibility-attention"]').exists()).toBe(false);
    expect(wrapper.find('.summary-grid').text()).toContain('$36,000');
  });

  it('the breakdown adds up: the 16 段課 bonus appears once, and an unconfirmed multiplier stays unknown', async () => {
    const paid = teacher();
    paid.settlement = { ...paid.settlement, weekly_segment_bonus_amount: 4000, adjustments: [{ label: '16段課', amount: 4000 }, { label: '代班補貼', amount: 500 }] };
    const pending = teacher({ teacher_id: 702, teacher_name: '測試老師乙', review_required: true });
    pending.settlement = { ...pending.settlement, multiplier_pct: null, known_multiplier_pct: 103 };
    fetchMock.mockImplementation(async () => json(payload({ teachers: [paid, pending] })));
    await mountPage();
    const [first, second] = wrapper.findAll('.teacher-card');
    expect(first.text().match(/\$4,000/g)).toHaveLength(1);
    expect(first.text()).not.toContain('16段課');
    expect(first.text()).toContain('代班補貼+$500');
    expect(second.find('.multiplier-cell').text()).toContain('—');
    expect(second.find('.multiplier-cell').text()).toContain('還有項目沒確認，先用 103% 試算');
  });

  it('folds away teachers with no lesson and nothing to pay', async () => {
    const idle = teacher({ teacher_id: 704, teacher_name: '測試老師丁' });
    idle.settlement = { ...idle.settlement, total_payout: 0, payroll_subject_count: 0, regular_subject_count: 0, tutoring_trial_subject_count: 0, one_to_three_count: 0 };
    idle.components = { weekly_16_segments: { status: 'not_qualifies', metrics: { total_segments: 0, week_count: 4, qualifying_weeks: 0, weeks: [] } } };
    fetchMock.mockImplementation(async () => json(payload({ teachers: [teacher(), idle] })));
    await mountPage();
    expect(wrapper.findAll('.teacher-card')).toHaveLength(1);
    expect(wrapper.find('.idle-teachers').text()).toContain('這個月沒有課的老師（1 位），不用處理');
    expect(wrapper.find('.idle-teachers').text()).toContain('測試老師丁');
    expect(wrapper.find('.summary-grid').text()).toContain('其中 1 位這個月沒有課');
  });

  it('names the teachers another campus settles this month', async () => {
    fetchMock.mockImplementation(async () => json(payload({ settled_elsewhere: [{ teacher_id: 703, teacher_name: '測試老師丙', campus_id: 9, campus_name: '測試分校' }] })));
    await mountPage();
    expect(wrapper.find('[data-testid="eligibility-settled-elsewhere"]').text()).toContain('測試老師丙（測試分校）');
  });

  it('a draft month is not compared', async () => {
    await mountPage();
    expect(eligibilityReads().some((u) => u.includes('compare=1'))).toBe(false);
    expect(wrapper.find('[data-testid="eligibility-recalculation-note"]').exists()).toBe(false);
  });

  it('a single running week has no verdict yet', async () => {
    const running = teacher();
    running.components.weekly_16_segments.metrics = { ...running.components.weekly_16_segments.metrics, week_count: 1, unfinished_weeks: 1, meets_16_segments: false };
    fetchMock.mockImplementation(async () => json(payload({ teachers: [running] })));
    await mountPage();
    expect(wrapper.find('.desktop-table .weekly-segment-cell').text()).toContain('這一週還沒結束，先不判定');
    expect(wrapper.find('.desktop-table .weekly-segment-cell').text()).not.toContain('未達 16 段');
  });

  it('the teacher multiplier is read-only: no hand-entered total', async () => {
    await mountPage();
    expect(wrapper.find('.desktop-table .multiplier-cell').text()).toContain('%');
    expect(wrapper.findAll('.desktop-table .multiplier-cell button')).toHaveLength(0);
  });

  it('has no axe violations (colour contrast is checked in the browser spec)', async () => {
    await mountPage();
    const res = await axe.run(wrapper.element, { rules: { 'color-contrast': { enabled: false } } });
    expect(res.violations.map((v) => v.id)).toEqual([]);
  });
});
