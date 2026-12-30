import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import BillList from '../tuition/BillList.vue';

const row = (o) => ({ id: 1, student_id: 1, student_name: '學生甲', subject: '數學', schedule_mode: 'count', remaining_sessions: 4, payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 1000, ...o });
const ROWS = [
  row({ id: 1, payment_status: 'pending_report', latest_payment_report_id: 9 }),
  row({ id: 2, student_id: 2, student_name: '學生乙' }),
  row({ id: 3, student_id: 3, student_name: '學生丙', payment_status: 'renew_needed', payable_outstanding: 0 }),
  row({ id: 4, student_id: 4, student_name: '學生丁', payment_status: 'amount_review', amount_pending_confirmation: true }),
  row({ id: 5, student_id: 5, student_name: '學生戊', payment_status: 'paid', payable_outstanding: 0 }),
  row({ id: 6, student_id: 6, student_name: '學生己' }),
];
const mountList = (props = {}) => mount(BillList, { props: { alertRows: ROWS, today: '2026-11-05', batchModes: { 1: 'confirm', 2: 'report', 6: 'report' }, ...props }, global: { stubs: { teleport: true } } });

describe('BillList', () => {
  it('#4148 finds paused history only through explicit receipt lookup, preserving the collection list', async () => {
    const w = mountList({ students: [{ id: 99, name: '學生暫停', status: 'paused' }], canDocs: true });
    await w.get('[data-testid="bill-search"]').setValue('學生暫停');
    expect(w.find('[data-testid="bill-student-99"]').exists()).toBe(false);
    await w.get('[data-testid="bill-find-receipts"]').trigger('click');
    await w.get('[data-testid="bill-document-student-99"]').trigger('click');
    expect(w.emitted('documents')[0]).toEqual([{ student_id: 99, class_id: null }]);
    expect(w.emitted('action')).toBeUndefined();
    await w.get('[data-testid="bill-find-receipts"]').trigger('click');
    expect(w.get('[data-testid="bill-search"]').element.value).toBe('學生暫停');
    expect(w.find('[data-testid="bill-student-99"]').exists()).toBe(false);
    w.unmount();
  });

  it('#4148 opens documents for the clicked contract, retaining the list filter and student', async () => {
    const w = mountList({ canDocs: true });
    await w.get('[data-testid="bill-documents-c2"]').trigger('click');
    expect(w.emitted('documents')[0][0]).toMatchObject({ class_id: 2, student_id: 2 });
    expect(w.get('[data-testid="bill-filter-todo"]').attributes('aria-pressed')).toBe('true');
    w.unmount();
  });

  it('匯出 Excel emits exactly the filter, search and rows on screen', async () => {
    const w = mountList();
    await w.get('[data-testid="bill-search"]').setValue('乙');
    await w.get('[data-testid="bill-export"]').trigger('click');
    const [payload] = w.emitted('export')[0];
    expect(w.get('[data-testid="bill-export"]').text()).toBe('匯出 Excel');
    expect(payload).toMatchObject({ filter: 'all', search: '乙' });
    expect(payload.items).toEqual([{ id: 2, package_id: null }]);
  });

  it('opens on 要處理 with counts, hiding paid rows', () => {
    const w = mountList();
    expect(w.get('[data-testid="bill-filter-todo"]').attributes('aria-pressed')).toBe('true');
    expect(w.get('[data-testid="bill-filter-todo"]').text()).toBe('要處理 5');
    expect(w.find('[data-testid="bill-row-c5"]').exists()).toBe(false);
  });

  it('names the primary button after the row kind', () => {
    const w = mountList();
    const label = (k) => w.get(`[data-testid="bill-action-${k}"]`).text();
    expect([label('c1'), label('c2'), label('c3'), label('c4')]).toEqual(['確認入帳', '登記收款', '看帳務', '核對']);
  });

  it('a name search looks through every status', async () => {
    const w = mountList();
    await w.get('[data-testid="bill-search"]').setValue('戊');
    expect(w.find('[data-testid="bill-row-c5"]').exists()).toBe(true);
  });

  it('a course number in the search box finds that contract, whatever its status', async () => {
    const w = mountList();
    for (const typed of ['5', '000005', '課程 000005', '#5']) {
      await w.get('[data-testid="bill-search"]').setValue(typed);
      expect(w.find('[data-testid="bill-row-c5"]').exists()).toBe(true);
      expect(w.find('[data-testid="bill-row-c2"]').exists()).toBe(false);
    }
    // Not a course number: the usual name search.
    await w.get('[data-testid="bill-search"]').setValue('5a');
    expect(w.find('[data-testid="bill-row-c5"]').exists()).toBe(false);
  });

  it('only lets rows of one kind be picked, and batches that kind', async () => {
    const w = mountList();
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    expect(w.get('[data-testid="bill-pick-c1"]').attributes('disabled')).toBeDefined();
    await w.get('[data-testid="bill-pick-c6"]').trigger('click');
    expect(w.get('[data-testid="bill-batch"]').text()).toBe('登記 2 筆');
    await w.get('[data-testid="bill-batch"]').trigger('click');
    expect(w.emitted('batch')[0]).toEqual(['report', [2, 6]]);
  });

  it('in-app #622: a count contract with no bill yet is picked together with unpaid bills, never with 確認入帳', async () => {
    const unbilled = row({ id: 21, student_id: 7, student_name: '學生庚', payable_status: 'unbilled', payable_outstanding: null, charge: 4400, can_record_unbilled_count: true });
    const w = mountList({ alertRows: [...ROWS, unbilled, { ...unbilled, id: 22, student_id: 8, package_id: 8 }], batchModes: { 1: 'confirm', 2: 'report', 21: 'report', 22: 'report' }, canDocs: true, presetFilter: { key: 'all' } });
    expect(w.find('[data-testid="bill-pick-c22"]').exists()).toBe(false); // a shared-plan member has no direct record
    await w.get('[data-testid="bill-pick-c21"]').trigger('click');
    expect(w.get('[data-testid="bill-pick-c1"]').attributes('disabled')).toBeDefined();
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    await w.get('[data-testid="bill-batch"]').trigger('click');
    expect(w.emitted('batch')[0][0]).toBe('report');
    expect([...w.emitted('batch')[0][1]].sort()).toEqual([2, 21]);
  });

  it('in-app #622: 全選 ticks issued bills only; a no-bill contract (full price) is ticked by hand', async () => {
    const unbilled = row({ id: 21, student_id: 7, student_name: '學生庚', payable_status: 'unbilled', payable_outstanding: null, charge: 4400, can_record_unbilled_count: true });
    const w = mountList({ alertRows: [ROWS[1], ROWS[5], unbilled], batchModes: { 2: 'report', 6: 'report', 21: 'report' }, canDocs: true, presetFilter: { key: 'all' } });
    await w.get('[data-testid="bill-select-all"]').trigger('click');
    await w.get('[data-testid="bill-batch"]').trigger('click');
    expect([...w.emitted('batch')[0][1]].sort()).toEqual([2, 6]);
  });

  it('in-app #622: 全選 still takes 確認入帳 rows when a no-bill contract sorts first, and keeps a hand-ticked one', async () => {
    const unbilled = row({ id: 21, student_id: 7, student_name: '0先', payable_status: 'unbilled', payable_outstanding: null, charge: 4400, can_record_unbilled_count: true });
    const w = mountList({ alertRows: [unbilled, ROWS[0]], batchModes: { 1: 'confirm', 21: 'report' }, canDocs: true, presetFilter: { key: 'all' } });
    await w.get('[data-testid="bill-select-all"]').trigger('click');
    await w.get('[data-testid="bill-batch"]').trigger('click');
    expect(w.emitted('batch')[0]).toEqual(['confirm', [1]]);

    const w2 = mountList({ alertRows: [ROWS[1], ROWS[5], unbilled], batchModes: { 2: 'report', 6: 'report', 21: 'report' }, canDocs: true, presetFilter: { key: 'all' } });
    await w2.get('[data-testid="bill-pick-c21"]').trigger('click');
    await w2.get('[data-testid="bill-select-all"]').trigger('click');
    await w2.get('[data-testid="bill-batch"]').trigger('click');
    expect([...w2.emitted('batch')[0][1]].sort()).toEqual([2, 21, 6]);
  });

  it('emits the clicked row, so the page opens that contract and not the first owing one', async () => {
    const w = mountList({ alertRows: [row({ id: 10 }), row({ id: 11, subject: '英文' })] });
    await w.get('[data-testid="bill-action-c11"]').trigger('click');
    const [b, kind] = w.emitted('action')[0];
    expect([b.class_id, kind]).toEqual([11, 'record']);
    await w.get('[data-testid="bill-name-c10"]').trigger('click');
    expect(w.emitted('student')[0][0].class_id).toBe(10);
  });

  it('shows 退回 on confirm rows and the dangerous items only where the page allows them', () => {
    const w = mountList({ rowActions: { 2: { waive: true } } });
    const items = (key) => w.get(`[data-testid="bill-row-${key}"]`).findComponent({ name: 'ActionMenu' }).props('groups').map((g) => g.items.map((i) => i.label));
    expect(items('c1')[0]).toContain('退回');
    expect(items('c2')[0]).not.toContain('退回');
    expect(items('c2')[1]).toEqual(['改成不收']);
    expect(items('c3')).toHaveLength(1);
  });

  it('gives every primary a working target: monthly 開帳單, unbilled 繳費單, count 續課', () => {
    const w = mountList({
      canDocs: true,
      alertRows: [
        row({ id: 20, schedule_mode: 'date', payment_status: 'unpaid', payable_status: 'unbilled', payable_outstanding: null }),
        row({ id: 21, payment_status: 'unpaid', payable_status: 'unbilled', payable_outstanding: null }),
        row({ id: 22, payment_status: 'renew_needed', payable_outstanding: 0 }),
        row({ id: 23, payment_status: 'amount_review', amount_pending_confirmation: true }),
      ],
    });
    const act = (k) => { const el = w.get(`[data-testid="bill-action-${k}"]`); el.trigger('click'); return [el.text(), w.emitted('action').at(-1)[1]]; };
    expect(act('c20')).toEqual(['開帳單', 'issue']);
    expect(act('c21')).toEqual(['繳費單', 'slip']);
    expect(act('c22')).toEqual(['續課', 'renew']);
    expect(act('c23')).toEqual(['核對', 'open']);
  });

  it('in-app #592 offers the exact unbilled contract a direct record action and keeps its slip', async () => {
    const unbilled = row({ id: 21, student_id: 7, payable_status: 'unbilled', payable_outstanding: null, can_record_unbilled_count: true });
    const list = [
      unbilled,
      { ...unbilled, id: 22, schedule_mode: 'date' },
      { ...unbilled, id: 23, package_id: 8 },
      { ...unbilled, id: 24, payment_status: 'pending_report', latest_payment_report_id: 9 },
      { ...unbilled, id: 25, renewed_by_newer_course: true },
      { ...unbilled, id: 26, amount_pending_confirmation: true },
      { ...unbilled, id: 27, payment_status: 'paid' },
      { ...unbilled, id: 28, charge: 4400, can_record_unbilled_count: false },
    ];
    const w = mountList({ canDocs: true, alertRows: list, presetFilter: { key: 'all' } });
    const button = w.get('[data-testid="bill-record-unbilled-c21"]');
    expect(button.text()).toBe('登記收款');
    await button.trigger('click');
    await w.get('[data-testid="bill-action-c21"]').trigger('click');
    expect(w.emitted('action').map(([b, kind]) => [b.class_id, b.student_id, kind]))
      .toEqual([[21, 7, 'record-unbilled'], [21, 7, 'slip']]);
    expect(w.findAll('[data-testid^="bill-record-unbilled-"]')).toHaveLength(1);
    await w.setProps({ canDocs: false });
    expect(w.find('[data-testid="bill-record-unbilled-c21"]').exists()).toBe(false);
    w.unmount();
  });

  it('in-app #592 anchors save-and-next to the visible unbilled row', async () => {
    const w = mountList({ canDocs: true, alertRows: [
      row({ id: 20, remaining_sessions: 1 }),
      row({ id: 21, remaining_sessions: 2, payable_status: 'unbilled', payable_outstanding: null, can_record_unbilled_count: true }),
      row({ id: 22, remaining_sessions: 3 }),
    ] });
    expect(w.vm.owingQueue()).toEqual([20, 22]);
    expect(w.vm.owingQueue(21)).toEqual([20, 22, 21]);
    await w.get('[data-testid="bill-sort"]').setValue('remaining');
    expect(w.vm.owingQueue(21)).toEqual([20, 21, 22]);
    w.unmount();
  });

  it('in-app534: renewal keeps the exact clicked student and contract', async () => {
    const w = mountList({ canDocs: true, alertRows: [
      row({ id: 30, student_id: 7, payment_status: 'renew_needed', payable_outstanding: 0 }),
      row({ id: 31, student_id: 8, payment_status: 'renew_needed', payable_outstanding: 0 }),
    ] });
    const button = w.get('[data-testid="bill-action-c31"]');
    expect(button.text()).toBe('續課');
    await button.trigger('click');
    const [selected, action] = w.emitted('action')[0];
    expect([selected.class_id, selected.student_id, action]).toEqual([31, 8, 'renew']);
    w.unmount();
  });

  it.each([
    ['read-only role', { canDocs: false }, {}],
    ['missing student', {}, { student_id: null }],
    ['invalid student', {}, { student_id: -2 }],
    ['invalid course', {}, { id: 0 }],
    ['package without course', {}, { id: null, package_id: 5 }],
    ['shared package member', {}, { package_id: 5 }],
    ['monthly', {}, { schedule_mode: 'date', payment_status: 'monthly_due_soon' }],
    ['outstanding payment', {}, { payable_outstanding: 1000 }],
    ['pending report', {}, { latest_payment_report_id: 19 }],
  ])('in-app534: %s retains its existing billing action', (_name, props, over) => {
    const w = mountList({ canDocs: true, ...props, alertRows: [
      row({ id: 32, payment_status: 'renew_needed', payable_outstanding: 0, ...over }),
    ] });
    expect(w.find('[data-testid^="bill-action-"]').text()).not.toBe('續課');
    w.unmount();
  });

  it('shows warnings in warning tone and the 需核對 amount', () => {
    const w = mountList({ alertRows: [
      row({ id: 1, payment_status: 'pending_report', latest_payment_report_id: 9, newer_course_overlap: true }),
      row({ id: 4, payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 3400 }),
    ] });
    expect(w.get('[data-testid="bill-warn-c1"]').text()).toContain('這一期和下一期的日期疊在一起');
    expect(w.get('[data-testid="bill-review-c4"]').text()).toBe('需核對 NT$ 3,400');
  });

  it('a 需核對 reason comes with its button, which does not open the row (#6124)', async () => {
    const w = mountList({ alertRows: [
      row({ id: 4, payment_status: 'amount_review', amount_pending_confirmation: true, review_reasons: ['unbilled_month'] }),
    ] });
    await w.get('[data-testid="bill-fix-ask-hq-c4"]').trigger('click');
    expect(w.emitted('menu')[0][1]).toBe('ask-hq');
    expect(w.emitted('quick')).toBeUndefined();
  });

  it('keeps sorting, defaulting 要開帳單 to fewest lessons first', async () => {
    const w = mountList({ alertRows: [
      row({ id: 1, student_name: '甲', payment_status: 'renew_needed', payable_outstanding: 0, remaining_sessions: 2 }),
      row({ id: 2, student_id: 2, student_name: '乙', payment_status: 'renew_needed', payable_outstanding: 0, remaining_sessions: 1 }),
    ] });
    const order = () => w.findAll('[data-testid^="bill-name-"]').map((e) => e.text());
    await w.get('[data-testid="bill-filter-issue"]').trigger('click');
    expect(w.get('[data-testid="bill-sort"]').element.value).toBe('remaining');
    expect(order()).toEqual(['乙', '甲']);
    await w.get('[data-testid="bill-sort"]').setValue('name');
    expect(order()).toEqual(['乙', '甲'].sort((a, b) => a.localeCompare(b, 'zh-Hant')));
  });

  it('finds a fully paid campus student by name and opens them from one line', async () => {
    const w = mountList({ students: [{ id: 99, name: '學生庚' }] });
    await w.get('[data-testid="bill-search"]').setValue('庚');
    expect(w.get('[data-testid="bill-no-rows"]').text()).toContain('沒有待收款項');
    await w.get('[data-testid="bill-student-99"]').trigger('click');
    expect(w.emitted('student')[0][0]).toMatchObject({ student_id: 99, class_id: null });
  });

  it('in-app #549 omits only a paused student without a bill from name-search fallback', async () => {
    const w = mountList({ alertRows: [], students: [
      { id: 99, name: '學生暫停', status: 'paused' },
      { id: 100, name: '學生在學', status: 'active' },
      { id: 101, name: '學生舊資料' },
    ] });
    await w.get('[data-testid="bill-search"]').setValue('學生');
    expect(w.find('[data-testid="bill-student-99"]').exists()).toBe(false);
    expect(w.find('[data-testid="bill-student-100"]').exists()).toBe(true);
    expect(w.find('[data-testid="bill-student-101"]').exists()).toBe(true);
    await w.setProps({ students: [{ id: 99, name: '學生暫停', status: 'active' }] });
    expect(w.find('[data-testid="bill-student-99"]').exists()).toBe(true);
  });

  it.each([
    { payment_status: 'unpaid' },
    { payment_status: 'unpaid', payable_amount: 1000, payable_outstanding: 500 },
    { payment_status: 'pending_report', latest_payment_report_id: 9 },
    { payment_status: 'amount_review', amount_pending_confirmation: true },
    { payment_status: 'renew_needed', payable_outstanding: 0 },
    { payment_status: 'paid', payable_outstanding: 0 },
  ])('in-app #549 preserves a paused student actual bill row: %j', async (state) => {
    const w = mountList({ alertRows: [row(state)], students: [{ id: 1, name: '學生甲', status: 'paused' }] });
    await w.get('[data-testid="bill-search"]').setValue('學生甲');
    expect(w.find('[data-testid="bill-row-c1"]').exists()).toBe(true);
    expect(w.find('[data-testid="bill-student-1"]').exists()).toBe(false);
  });

  it('clears picks when the chip changes and names the chip in the empty state', async () => {
    const w = mountList();
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    expect(w.find('[data-testid="bill-batch"]').exists()).toBe(true);
    await w.get('[data-testid="bill-filter-owing"]').trigger('click');
    expect(w.find('[data-testid="bill-batch"]').exists()).toBe(false);
    const empty = mountList({ alertRows: [] });
    expect(empty.get('[data-testid="bill-empty"]').text()).toContain('要處理');
  });

  it('keeps 未收 and 逾期 visible on a phone (only the period and status columns are hidden, 逾期 is repeated under 未收)', () => {
    const w = mountList({ alertRows: [row({ id: 2, student_id: 2, student_name: '學生乙', payable_outstanding: 500, open_periods: [{ outstanding: 500, due_date: '2026-11-01' }] })], batchModes: {} });
    const tr = w.get('[data-testid="bill-row-c2"]');
    const hiddenOnPhone = (el) => el.classes().includes('tw:max-md:hidden');
    const num = tr.get('td.bl__num');
    expect(hiddenOnPhone(num)).toBe(false);
    expect(tr.get('td.bl__period').classes()).toContain('tw:max-lg:hidden');
    // the due column hides on a phone; the same words sit under the amount (shown on a phone, hidden from md up)
    expect(tr.get('td.bl__due').classes()).toContain('tw:max-lg:hidden');
    const phoneDue = num.get('.bl__due');
    expect(hiddenOnPhone(phoneDue)).toBe(false); // hidden only from lg up
    expect(phoneDue.classes()).toContain('tw:lg:hidden');
    expect(phoneDue.text()).toBe('逾期 4 天');
  });

  it('keeps cached rows and shows a stale-data error with 重試 above them', async () => {
    const w = mountList({ error: '載入失敗（500）' });
    expect(w.find('[data-testid="bill-row-c2"]').exists()).toBe(true);
    expect(w.get('[data-testid="bill-stale"]').text()).toContain('可能不是最新');
    await w.get('[data-testid="bill-stale-retry"]').trigger('click');
    expect(w.emitted('retry')).toHaveLength(1);
  });

  it('never mixes kinds in the batch bar across chip, summary, search and 更多 changes', async () => {
    const w = mountList();
    const bar = () => (w.find('[data-testid="bill-batch"]').exists() ? w.get('[data-testid="bill-batch"]').text() : '');
    await w.get('[data-testid="bill-filter-confirm"]').trigger('click');
    await w.get('[data-testid="bill-pick-c1"]').trigger('click');
    expect(bar()).toBe('確認入帳 1 筆');
    await w.get('[data-testid="bill-filter-owing"]').trigger('click');
    expect(bar()).toBe('');
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    await w.get('[data-testid="bill-filter-todo"]').trigger('click');
    expect(bar()).toBe('');
    await w.get('[data-testid="bill-pick-c1"]').trigger('click');
    await w.get('[data-testid="bill-sum-owed"]').trigger('click'); // summary strip
    await w.get('[data-testid="bill-search"]').setValue('學生');  // search
    expect(bar()).toBe('');
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    expect(bar()).toBe('登記 1 筆');
  });

  it('shows 之後還會到期 whenever something falls due later, even with nothing owed now', () => {
    const w = mountList({ alertRows: [
      row({ id: 30, payable_outstanding: 700, open_periods: [{ outstanding: 700, due_date: '2026-12-01' }] }),
      row({ id: 31, student_id: 2, payment_status: 'partial', open_periods: [{ outstanding: 200, due_date: '2026-11-01' }, { outstanding: 300, due_date: '2026-12-01' }] }),
    ] });
    expect(w.get('[data-testid="bill-later-c30"]').text()).toBe('之後還會到期 NT$ 700');
    expect(w.get('[data-testid="bill-later-c31"]').text()).toBe('之後還會到期 NT$ 300');
    expect(w.get('[data-testid="bill-row-c30"] td.bl__num').text().startsWith('之後還會到期 NT$ 700')).toBe(true); // no lone 「—」 above the later amount
  });

  it('a 需核對 row shows its amount once, as 需核對, not also as 之後還會到期 (D2)', () => {
    const w = mountList({ alertRows: [
      row({ id: 32, payment_status: 'amount_review', amount_pending_confirmation: true, pending_confirmation_amount: 800,
        open_periods: [{ outstanding: 800, due_date: '2026-12-01' }] }),
    ] });
    expect(w.get('[data-testid="bill-review-c32"]').text()).toBe('需核對 NT$ 800');
    expect(w.find('[data-testid="bill-later-c32"]').exists()).toBe(false);
  });

  it('sorts 未繳金額 by owed now, then owed later, then name', () => {
    const w = mountList({ alertRows: [
      row({ id: 40, student_id: 4, student_name: '丙', payable_outstanding: 500 }),
      row({ id: 41, student_id: 5, student_name: '乙', payable_outstanding: 500, open_periods: [{ outstanding: 500, due_date: '2026-11-01' }, { outstanding: 100, due_date: '2026-12-01' }] }),
      row({ id: 42, student_id: 6, student_name: '甲', payable_outstanding: 500 }),
      row({ id: 43, student_id: 7, student_name: '丁', payable_outstanding: 900 }),
    ] });
    expect(w.get('[data-testid="bill-sort"]').element.value).toBe('amount');
    expect(w.findAll('[data-testid^="bill-name-"]').map((e) => e.text())).toEqual(['丁', '乙', ...['甲', '丙'].sort((a, b) => a.localeCompare(b, 'zh-Hant'))]);
  });

  it('opens the quick view from a row click and from the subject button, but the name still opens the student', async () => {
    const w = mountList();
    await w.get('[data-testid="bill-open-c2"]').trigger('click');
    expect(w.emitted('quick')[0][0].class_id).toBe(2);
    await w.get('[data-testid="bill-row-c2"]').trigger('click');
    expect(w.emitted('quick')).toHaveLength(2);
    await w.get('[data-testid="bill-name-c2"]').trigger('click');
    expect(w.emitted('student')).toHaveLength(1);
    expect(w.emitted('quick')).toHaveLength(2);
  });

  it('#4919: a package row with no contract id gets 看帳務, never 開帳單', () => {
    const w = mountList({ alertRows: [row({ id: null, package_id: 7, schedule_mode: 'date', payment_status: 'unpaid', payable_status: 'unbilled', payable_outstanding: null })] });
    const btn = w.get('[data-testid="bill-action-p7"]');
    expect(btn.text()).toBe('看帳務');
    btn.trigger('click');
    expect(w.emitted('action')[0][1]).toBe('open');
  });

  // in-app #520 / #5099: totals for what is on screen and what is ticked; the top 數字條 keeps its meaning.
  describe('totals (#5099)', () => {
    const TOTAL_ROWS = [
      row({ id: 1, payment_status: 'pending_report', latest_payment_report_id: 9 }),
      row({ id: 2, student_id: 2, student_name: '學生乙', payable_outstanding: 1000 }),
      row({ id: 5, student_id: 5, student_name: '學生戊', payment_status: 'paid', payable_outstanding: 0 }),
      row({ id: 6, student_id: 6, student_name: '學生己', payable_outstanding: 2500 }),
    ];
    const mountTotals = (props = {}) => mountList({ alertRows: TOTAL_ROWS, ...props });
    const top = (w) => w.get('[data-testid="bill-sum-owed"]').text();
    const shown = (w) => w.get('[data-testid="bill-visible-total"]').text();
    const ticked = (w) => (w.find('[data-testid="bill-picked-total"]').exists() ? w.get('[data-testid="bill-picked-total"]').text() : '');

    it('the top 「到今天未收」 is the sum of every row owed by today', () => {
      expect(top(mountTotals())).toBe('到今天未收 NT$ 3,500');
    });

    it('the shown total follows the search, and the top figure does not', async () => {
      const w = mountTotals();
      expect(shown(w)).toBe('目前顯示 3 筆，到今天未收合計 NT$ 3,500');
      await w.get('[data-testid="bill-search"]').setValue('乙');
      expect(shown(w)).toBe('目前顯示 1 筆，到今天未收合計 NT$ 1,000');
      expect(top(w)).toBe('到今天未收 NT$ 3,500');
    });

    it('the shown total follows the chip, and gives no amount when the rows on screen show none', async () => {
      const w = mountTotals();
      await w.get('[data-testid="bill-filter-owing"]').trigger('click');
      expect(shown(w)).toBe('目前顯示 2 筆，到今天未收合計 NT$ 3,500');
      await w.get('[data-testid="bill-filter-confirm"]').trigger('click');
      expect(shown(w)).toBe('目前顯示 1 筆');
      expect(top(w)).toBe('到今天未收 NT$ 3,500');
    });

    it('the shown total sums the same number as each row’s 未收 cell', () => {
      const w = mountTotals({ alertRows: [
        row({ id: 30, payable_outstanding: 700, open_periods: [{ outstanding: 700, due_date: '2026-12-01' }] }),
        row({ id: 31, student_id: 2, payment_status: 'partial', open_periods: [{ outstanding: 200, due_date: '2026-11-01' }, { outstanding: 300, due_date: '2026-12-01' }] }),
      ] });
      expect(shown(w)).toBe('目前顯示 2 筆，到今天未收合計 NT$ 200');
    });

    it('the ticked total follows ticking, 全選 and 取消選取', async () => {
      const w = mountTotals();
      expect(ticked(w)).toBe('');
      await w.get('[data-testid="bill-pick-c2"]').trigger('click');
      expect(ticked(w)).toBe('已選 1 筆，到今天未收合計 NT$ 1,000');
      await w.get('[data-testid="bill-select-all"]').trigger('click');
      expect(ticked(w)).toBe('已選 2 筆，到今天未收合計 NT$ 3,500');
      expect(w.get('[data-testid="bill-batch"]').text()).toBe('登記 2 筆');
      expect(shown(w)).toBe('目前顯示 3 筆，到今天未收合計 NT$ 3,500');
      await w.get('[data-testid="bill-clear-picked"]').trigger('click');
      expect(ticked(w)).toBe('');
    });

    it('ticked 待確認入帳 rows show a count only (their rows show no 未收 amount)', async () => {
      const w = mountTotals();
      await w.get('[data-testid="bill-pick-c1"]').trigger('click');
      expect(ticked(w)).toBe('已選 1 筆');
    });

    it('shows no total line when nothing is listed, and announces nothing live', async () => {
      expect(mountTotals({ alertRows: [] }).find('[data-testid="bill-visible-total"]').exists()).toBe(false);
      const w = mountTotals();
      expect(w.get('[data-testid="bill-visible-total"]').attributes('aria-live')).toBeUndefined();
      await w.get('[data-testid="bill-search"]').setValue('查無此人');
      expect(w.find('[data-testid="bill-visible-total"]').exists()).toBe(false);
    });
  });
});

describe('#6752 堂數制續課', () => {
  const renew = '[data-testid="bill-filter-renew"]';
  const shown = (w) => w.findAll('[data-testid^="bill-row-"]').map((r) => r.attributes('data-testid'));
  const course = { ...ROWS[2], remaining_sessions: 2 };
  const next = { ...course, id: 7, subject: '英文', remaining_sessions: 1 };

  it('counts contracts with a 續課 action and exports just those rows in the displayed order', async () => {
    const w = mountList({ canDocs: true, presetFilter: { key: 'issue' }, alertRows: [
      course, next,
      { ...course, id: 8, schedule_mode: 'date', payment_status: 'monthly_due_soon' },
      { ...course, id: 9, package_id: 20 },
      { ...course, id: 10, payment_status: 'unpaid', payable_status: 'unbilled', payable_outstanding: null },
      { ...course, id: 11, renewed_by_newer_course: true },
      { ...course, id: 12, payable_outstanding: 500 },
      { ...course, id: 13, latest_payment_report_id: 19 },
    ] });
    expect(w.get('[data-testid="bill-filter-todo"]').text()).toBe('要處理 7');
    expect(w.get('[data-testid="bill-filter-issue"]').text()).toBe('要開帳單 5');
    expect(w.get(renew).text()).toBe('堂數制續課 2');
    await w.get(renew).trigger('click');
    expect(shown(w)).toEqual(['bill-row-c7', 'bill-row-c3']);
    expect(w.get('[data-testid="bill-visible-total"]').text()).toBe('目前顯示 2 筆');
    await w.get('[data-testid="bill-export"]').trigger('click');
    expect(w.emitted('export')[0][0]).toEqual({
      filter: 'renew', search: '', items: [{ id: 7, package_id: null }, { id: 3, package_id: null }],
    });
    await w.get('[data-testid="bill-action-c7"]').trigger('click');
    expect(w.emitted('action')[0]).toEqual([expect.objectContaining({ class_id: 7, student_id: 3, kind: 'issue' }), 'renew']);
  });

  it('clears batch picks, searches all statuses and restores the selected sort after search and refresh', async () => {
    const w = mountList({ canDocs: true, alertRows: [...ROWS, next] });
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    expect(w.get('[data-testid="bill-batch"]').text()).toBe('登記 1 筆');
    await w.get(renew).trigger('click');
    expect(w.find('[data-testid="bill-batch"]').exists()).toBe(false);
    expect(w.find('[data-testid="bill-select-all"]').exists()).toBe(false);
    expect(w.get('[data-testid="bill-sort"]').element.value).toBe('remaining');
    await w.get('[data-testid="bill-sort"]').setValue('name');
    const search = w.get('[data-testid="bill-search"]');
    await search.setValue('戊');
    expect(shown(w)).toEqual(['bill-row-c5']);
    await search.setValue('課程 000002');
    expect(shown(w)).toEqual(['bill-row-c2']);
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    await search.setValue('');
    expect(w.find('[data-testid="bill-batch"]').exists()).toBe(false);
    await w.setProps({ loading: true, alertRows: [] });
    expect(w.find('[data-testid="bill-loading"]').exists()).toBe(true);
    await w.setProps({ loading: false, alertRows: ROWS });
    expect(w.get(renew).attributes('aria-pressed')).toBe('true');
    expect(shown(w)).toEqual(['bill-row-c3']);
    expect(w.get('[data-testid="bill-sort"]').element.value).toBe('name');
  });

  it('drops picks when switching to 續課 while the search still spans every status', async () => {
    const w = mountList({ canDocs: true });
    const search = w.get('[data-testid="bill-search"]');
    await search.setValue('乙');
    await w.get('[data-testid="bill-pick-c2"]').trigger('click');
    expect(w.get('[data-testid="bill-batch"]').text()).toBe('登記 1 筆');
    await w.get(renew).trigger('click');
    expect(w.find('[data-testid="bill-batch"]').exists()).toBe(false);
    expect(shown(w)).toEqual(['bill-row-c2']);
    await search.setValue('');
    expect(shown(w)).toEqual(['bill-row-c3']);
  });

  it('hides the filter when empty or unauthorized and returns to 要處理 if the last action goes away', async () => {
    const w = mountList({ canDocs: true, alertRows: [] });
    expect(w.find(renew).exists()).toBe(false);
    await w.setProps({ canDocs: false, alertRows: ROWS });
    expect(w.find(renew).exists()).toBe(false);
    await w.setProps({ canDocs: true });
    await w.get(renew).trigger('click');
    await w.setProps({ canDocs: false });
    expect(w.find(renew).exists()).toBe(false);
    expect(w.get('[data-testid="bill-filter-todo"]').attributes('aria-pressed')).toBe('true');
    await w.setProps({ canDocs: true });
    await w.get(renew).trigger('click');
    await w.setProps({ alertRows: [ROWS[1], { ...course, renewed_by_newer_course: true }] });
    expect(w.find(renew).exists()).toBe(false);
    expect(w.get('[data-testid="bill-filter-todo"]').attributes('aria-pressed')).toBe('true');
    expect(shown(w)).toEqual(['bill-row-c2']);
  });
});

describe('#692 逐門續課', () => {
  const selected = '[data-testid="bill-review-renewals"]';
  const selectAll = '[data-testid="bill-select-all"]';
  const one = { ...ROWS[2], remaining_sessions: 2 };
  const two = { ...one, id: 31, student_id: 4, remaining_sessions: 1 };
  const props = { alertRows: [one, two, { ...one, id: 90, class_type: 'tutoring' }], canDocs: true, branchId: 9, presetFilter: { key: 'renew' } };
  it('emits only visible qualified pairs in view order, never the payment event', async () => {
    const w = mountList(props);
    await w.get(selectAll).trigger('click');
    expect(w.get(selected).text()).toContain('逐門續課 2 門');
    expect(w.find('[data-testid="bill-batch"]').exists()).toBe(false);
    await w.get(selected).trigger('click');
    expect(w.emitted('review-renewals')).toEqual([[{ branchId: 9, items: [{ studentId: 4, courseId: 31 }, { studentId: 3, courseId: 3 }] }]]);
    expect(w.emitted('batch')).toBeUndefined();
    expect(w.find(selected).exists()).toBe(false);
  });
  it('retires a selection on refresh, campus change or stale data', async () => {
    const w = mountList(props);
    for (const changes of [{ branchId: 3 }, { alertRows: [one, two] }, { loading: true }]) {
      await w.get(selectAll).trigger('click');
      expect(w.find(selected).exists()).toBe(true);
      await w.setProps(changes);
      expect(w.find(selected).exists()).toBe(false);
    }
    await w.setProps({ loading: false, error: '離線' });
    expect(w.find(selectAll).exists()).toBe(false);
  });
});
