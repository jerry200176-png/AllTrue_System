import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { mount } from '@vue/test-utils';
import BillingDocument from '../BillingDocument.vue';
import { paymentSlipView, slipPlainText, unitPriceLabel, lessonLengthLabel, formatSessionDate, statusTone, isDone, STATUS_ZH } from '../../lib/billingDocumentView.js';

describe('paymentSlipView', () => {
  it.each([
    { subject: '數學', schedule_mode: 'count', charge_semantics: 'contract_fee', estimated_amount: 12700, remaining_sessions: 6 },
    { invoice_id: 17, items: [{ description: '數學學費', amount: 12700 }], total_amount: 12700, paid_amount: 0, remaining: 12700 },
    { invoice_id: 18, items: [{ description: '數學學費', amount: 12700 }], status: 'partial', total_amount: 12700, paid_amount: 2200, remaining: 10500 },
  ])('prints two contract prices once and keeps the actual balance for $invoice_id', raw => {
    const doc = paymentSlipView({ ...raw, price_segments: [
      { class_type: 'one_on_one', sessions: 1, unit_price: 2200, amount: 2200 },
      { class_type: 'one_on_two', sessions: 7, unit_price: 1500, amount: 10500 },
    ] });
    expect(doc.amount).toBe(raw.remaining ?? 12700);
    const table = mount(BillingDocument, { props: { doc } }).findAll('.slip-items tbody tr');
    expect(table).toHaveLength(2);
    expect(table[0].text()).toContain('一對一');
    expect(table[1].text()).toContain('一對二');
    expect(slipPlainText(doc)).toContain('一對一　1 堂　單價 NT$ 2,200／堂　NT$ 2,200');
    expect(slipPlainText(doc)).toContain('一對二　7 堂　單價 NT$ 1,500／堂　NT$ 10,500');
    if (raw.status === 'partial') expect(doc.sub_amounts).toContain('已繳 NT$ 2,200');
  });

  it.each([
    ['count', null, 'contract_fee', '合約學費（尚無帳單）'],
    ['count', null, 'estimate_only', '預估金額（尚無帳單）'],
    ['count', 8, 'contract_fee', '預估金額（尚無帳單）'],
    ['date', null, 'contract_fee', '預估金額（尚無帳單）'],
  ])('uses the same amount label on paper and in text for %s / %s / %s', (mode, packageId, semantics, label) => {
    const doc = paymentSlipView({
      student_class_id: 9, subject: '英文', schedule_mode: mode, package_id: packageId,
      payable_status: 'unbilled', estimated_amount: 3000, charge_semantics: semantics,
    });
    expect(doc.amount).toBe(3000);
    expect(doc.amount_label).toBe(label);
    expect(slipPlainText(doc)).toContain(label);
  });

  it.each([
    ['only one member scheduled', ['國文']],
    ['several members scheduled', ['英文', '國文']],
  ])('names each package lesson in the image and the copy text when %s', (_name, subjects) => {
    const raw = {
      student_class_id: 70, student_name: '測試', schedule_mode: 'count', package_id: 82,
      subject: '國文、英文', estimated_amount: 9600, sessions_purchased: 8, remaining_sessions: 8,
      sessions: subjects.map((subject, i) => ({
        class_session_id: i + 1, date: '2026-12-23', start_time: '14:00', end_time: '16:00', subject, status: 'scheduled',
      })),
    };
    const doc = paymentSlipView(raw);
    const wrapper = mount(BillingDocument, { props: { doc } });
    expect(wrapper.findAll('.slip-session-subject').map(el => el.text())).toEqual(subjects);
    const lines = slipPlainText(doc).split('\n').filter(line => /^\d+\. /.test(line));
    expect(lines).toHaveLength(subjects.length);
    subjects.forEach((subject, i) => expect(lines[i]).toContain(subject));
    expect(doc.sessions).toHaveLength(subjects.length);
    expect(doc.planning_notice).toBeNull();
    expect(doc.unscheduled_notice).toBeNull();
    wrapper.unmount();
  });

  it('keeps a single ordinary course date free of a repeated subject', () => {
    const doc = paymentSlipView({
      student_class_id: 71, student_name: '測試', schedule_mode: 'count', subject: '國文',
      sessions: [{ class_session_id: 1, date: '2026-12-23', subject: '國文', status: 'scheduled' }],
    });
    const wrapper = mount(BillingDocument, { props: { doc } });
    expect(wrapper.find('.slip-session-subject').exists()).toBe(false);
    expect(slipPlainText(doc).split('\n').find(line => /^1\. /.test(line))).not.toContain('國文');
    wrapper.unmount();
  });

  // In-app #548: transferred history and future bookings can exceed the
  // purchased quota. Explain that mismatch without hiding dates or billing it.
  const overplanned = {
    student_class_id: 9, student_name: '測試', subject: '英文', schedule_mode: 'count',
    sessions_purchased: 8, remaining_sessions: 4, deduction_basis: 'fixed_session',
    scheduling_policy: 'auto_recurrence', package_id: null, estimated_amount: 8000,
    sessions: Array.from({ length: 12 }, (_, i) => ({
      class_session_id: i + 1, date: `2026-11-${String(i + 1).padStart(2, '0')}`,
      status: i < 4 ? 'attended' : 'scheduled', start_time: '13:00', end_time: '15:00',
    })),
  };

  // #548 real shape after an external schedule change: 4 attended, 4 planned,
  // one non-quota leave record. Nine records are not nine purchased lessons.
  const withLeaveRecord = {
    ...overplanned,
    sessions: overplanned.sessions.slice(0, 9).map((s, i) => i === 8 ? { ...s, status: 'leave_adjusted' } : s),
  };

  it('shows 單價 as its own column when the course has a rate, and not at all when it has none', () => {
    const priced = paymentSlipView({ ...overplanned, unit_price: 1000, unit_price_unit: 'session' });
    expect(priced.items[0].unit_price).toBe('NT$ 1,000／堂');
    const w = mount(BillingDocument, { props: { doc: priced } });
    expect(w.findAll('.slip-items th').map((th) => th.text())).toEqual(['項目', '期間／堂數', '單價', '金額']);
    expect(w.get('.slip-items .unit-price').text()).toBe('NT$ 1,000／堂');
    expect(priced.amount).toBe(8000); // display only: the amount is untouched

    const bare = mount(BillingDocument, { props: { doc: paymentSlipView(overplanned) } });
    expect(bare.findAll('.slip-items th').map((th) => th.text())).toEqual(['項目', '期間／堂數', '金額']);
    expect(unitPriceLabel(900, 'hour')).toBe('NT$ 900／小時');
    expect(unitPriceLabel(null, 'session')).toBe('');

    const invoice = paymentSlipView({ invoice_id: 7, student_name: '測試', remaining: 3000, total_amount: 3000, items: [
      { description: '英文月結費用', amount: 3000, period_start: '2026-11-01', period_end: '2026-11-30', unit_price: 750, unit_price_unit: 'session' },
    ] });
    expect(invoice.items[0].unit_price).toBe('NT$ 750／堂');
  });

  it('an hourly price also says how long a lesson is, only when every lesson is equally long (#5379)', () => {
    const two = { date: '2026-11-03', start_time: '18:00', end_time: '20:00', status: 'scheduled' };
    const doc = paymentSlipView({ ...overplanned, unit_price: 1200, unit_price_unit: 'hour', sessions: [two, { ...two, date: '2026-11-10' }] });
    const w = mount(BillingDocument, { props: { doc } });
    expect(w.get('.slip-items .unit-price').text()).toBe('NT$ 1,200／小時每堂 2 小時');
    expect(slipPlainText(doc)).toContain('單價 NT$ 1,200／小時　每堂 2 小時');
    expect(doc.amount).toBe(8000); // display only
    expect(lessonLengthLabel('hour', [two, { ...two, end_time: '19:30' }])).toBe(''); // mixed lengths
    expect(lessonLengthLabel('hour', [{ ...two, end_time: '19:30:00' }])).toBe('每堂 1.5 小時');
    expect(lessonLengthLabel('hour', [{ ...two, end_time: '19:40' }])).toBe('每堂 100 分鐘');
    expect(lessonLengthLabel('hour', [{ ...two, end_time: null }])).toBe('');
    expect(lessonLengthLabel('session', [two])).toBe('');
    const line = { description: '數學', amount: 2400, unit_price: 1200, unit_price_unit: 'hour' };
    expect(paymentSlipView({ invoice_id: 7, items: [line], sessions: [two] }).items[0].lesson_length).toBe('每堂 2 小時');
    expect(paymentSlipView({ invoice_id: 7, items: [line, line], sessions: [two] }).items[0].lesson_length).toBe('');
    expect(paymentSlipView({ invoice_id: 7, items: [{ ...line, unit_price: null }], sessions: [two] }).items[0].lesson_length).toBe('');
  });

  it('shows a whole monthly invoice with its service dates and attendance records in both slip formats', () => {
    const common = {
      student_name: '測試', whole_invoice_total: true,
      sessions: [10, 13, 20].map(day => ({ date: `2026-11-${day}`, status: 'attended' })),
    };
    const payloads = [
      { ...common, student_class_id: 9, subject: '英文', schedule_mode: 'date',
        payable_status: 'invoiced', payable_amount: 10000, payable_outstanding: 10000,
        billing_period_start: '2026-10-31', billing_period_end: '2026-11-30' },
      { ...common, invoice_id: 22, total_amount: 10000, remaining: 10000,
        items: [{ description: '英文月結費用', amount: 10000, period_start: '2026-10-31', period_end: '2026-11-30' }] },
    ];
    for (const payload of payloads) {
      const doc = paymentSlipView(payload);
      const wrapper = mount(BillingDocument, { props: { doc } });
      expect(wrapper.get('.slip-hero').text()).toContain('整張帳單應繳');
      expect(wrapper.get('.slip-items').text()).toContain('2026/10/31 – 2026/11/30');
      expect(wrapper.get('.slip-items').text()).not.toContain('單價');
      expect(slipPlainText(doc)).toContain('出席與排課紀錄（共 3 筆）');
      expect(slipPlainText(doc)).toContain('整張帳單應繳：NT$ 10,000');
    }
  });

  it('keeps the billing month visible on a legacy fixed invoice without service dates', () => {
    const doc = paymentSlipView({
      invoice_id: 22, whole_invoice_total: true, billing_period: '2026-11', remaining: 2500, items: [],
    });
    const wrapper = mount(BillingDocument, { props: { doc } });
    expect(wrapper.get('.slip-meta').text()).toContain('帳單期別2026/11');
    expect(slipPlainText(doc)).toContain('帳單期別：2026/11');
  });

  it('in-app #553: the slip can be copied as text', () => {
    const text = slipPlainText(paymentSlipView({ ...overplanned, unit_price: 1000, unit_price_unit: 'session', campus_name: '測試分校', due_date: '2026-11-20', sessions: overplanned.sessions.slice(0, 2) }));
    expect(text.split('\n')).toEqual(expect.arrayContaining([
      '學生：測試',
      '英文（堂數制・估算）　剩餘 4 堂　單價 NT$ 1,000／堂　NT$ 8,000',
      '預估金額（尚無帳單）：NT$ 8,000',
      '繳費期限：2026/11/20',
      '課程明細（共 2 筆）',
    ]));
    expect(text).toContain('1. ');
    expect(text).toContain('13:00');
    expect(text).not.toContain('英文 已到課'); // one subject: not repeated on every date

    // #5379: the server says the amount is for all 8 lessons, so the line starts with that number.
    expect(paymentSlipView({ ...overplanned, charged_sessions: 8 }).items[0].period).toBe('共 8 堂（剩 4 堂）');

    const two = slipPlainText(paymentSlipView({ ...overplanned, sessions: [
      { ...overplanned.sessions[0], subject: '英文' }, { ...overplanned.sessions[1], subject: '數學' },
    ] }));
    expect(two).toMatch(/1\. .*英文/);
    expect(two).toMatch(/2\. .*數學/);

    // A bill's slip keeps its number, so two bills that look alike can be told apart in a message.
    const billed = slipPlainText(paymentSlipView({ invoice_id: 7, student_name: '測試', remaining: 3000, total_amount: 3000, items: [] }));
    expect(billed.split('\n')).toContain('帳單編號 #7');
  });

  it('#548 labels count-mode history as records without changing dates or money', () => {
    const original = structuredClone(withLeaveRecord);
    const doc = paymentSlipView(withLeaveRecord);
    const w = mount(BillingDocument, { props: { doc } });
    expect(w.get('.slip-section-title').text()).toContain('共 9 筆');
    expect(w.get('.slip-section-title').text()).toContain('已上 4 堂');
    expect(w.findAll('.slip-session-list li')).toHaveLength(9);
    expect(doc.sessions).toEqual(original.sessions);
    expect(doc.amount).toBe(8000);
    expect(doc.planning_notice).toBeNull();
    expect(withLeaveRecord).toEqual(original);
  });

  it('#548 names the final leave record 補請假 instead of a reschedule', () => {
    const w = mount(BillingDocument, { props: { doc: paymentSlipView(withLeaveRecord) } });
    expect(w.findAll('.slip-status').at(-1).text()).toBe('補請假');
  });

  it('#548 keeps the export row limit and describes unprinted records consistently', () => {
    const doc = paymentSlipView({ ...withLeaveRecord, sessions: Array.from({ length: 41 }, (_, i) => ({ ...withLeaveRecord.sessions[i % 9], class_session_id: i + 1 })) });
    const w = mount(BillingDocument, { props: { doc } });
    expect(w.findAll('.slip-session-list li')).toHaveLength(40);
    expect(w.get('.slip-more').text()).toBe('另有 1 筆未列出（共 41 筆）');
    expect(doc.sessions).toHaveLength(41);
  });

  it.each([
    { ...withLeaveRecord, schedule_mode: 'date', period_sessions: 4 },
    { invoice_id: 22, student_name: '合成學生', remaining: 8000, sessions: withLeaveRecord.sessions },
  ])('#548 preserves the legacy invoice and monthly count wording', raw => {
    const w = mount(BillingDocument, { props: { doc: paymentSlipView(raw) } });
    expect(w.get('.slip-section-title').text()).toContain('共 9 堂');
  });

  it('explains overplanning on the exported document and preserves all dates and the estimate', () => {
    const doc = paymentSlipView(overplanned);
    const w = mount(BillingDocument, { props: { doc } });
    const notice = w.get('[data-testid="slip-planning-notice"]');
    expect(notice.text()).toContain('已超出購買堂數 4 堂');
    expect(notice.text()).toContain('購買 8 堂');
    expect(notice.text()).toContain('明細有 12 堂會占用額度');
    expect(doc.sessions).toEqual(overplanned.sessions);
    expect(doc.amount).toBe(8000);
    expect(w.findAll('.slip-session-list li')).toHaveLength(12);
  });

  it('does not count leave or cancellation as extra purchased lessons', () => {
    const doc = paymentSlipView({ ...overplanned, sessions: overplanned.sessions.map((s, i) =>
      i >= 8 ? { ...s, status: ['leave', 'excused', 'leave_adjusted', 'cancelled'][i - 8] } : s) });
    expect(mount(BillingDocument, { props: { doc } }).find('[data-testid="slip-planning-notice"]').exists()).toBe(false);
    expect(doc.sessions).toHaveLength(12);
  });

  it('keeps the canonical outstanding amount when an owing invoice exists beside the course', () => {
    const doc = paymentSlipView({ ...overplanned, payable_status: 'invoiced', payable_amount: 8000, payable_outstanding: 3000 });
    expect(doc.planning_notice).toContain('已超出購買堂數 4 堂');
    expect(doc.amount).toBe(3000);
    expect(doc.amount_label).toBe('尚欠金額');
    expect(doc.sessions).toEqual(overplanned.sessions);
  });

  it.each([
    { schedule_mode: 'date' }, { package_id: 7 },
    { scheduling_policy: 'manual_occurrence' }, { deduction_basis: 'actual_duration' },
    { sessions_purchased: undefined }, { invoice_id: 12, items: [] },
  ])('does not infer a per-course fixed-session warning for %j', (overrides) => {
    const doc = paymentSlipView({ ...overplanned, ...overrides });
    expect(mount(BillingDocument, { props: { doc } }).find('[data-testid="slip-planning-notice"]').exists()).toBe(false);
  });

  it('invoice slip: partial balance, service period and filename', () => {
    const v = paymentSlipView({
      invoice_id: 1623, student_name: '測試', status: 'partial', remaining: 3600, total_amount: 6600, paid_amount: 3000,
      due_date: '2026-08-28', issue_date: '2026-08-15',
      items: [{ description: '月結', amount: 6600, period_start: '2026-08-15', period_end: '2026-09-13' }],
      sessions: [{ date: '2026-08-04', status: 'attended' }],
    });
    expect(v.tone).toBe('invoice');
    expect(v.amount_label).toBe('尚欠金額');
    expect(v.meta.map(m => m.label)).toEqual(['學生', '服務期間', '開立日期']);
    expect(v.filename).toBe('繳費單_測試_1623.png');
    expect(v.session_title).toBe('上課日期');
  });

  it('tuition slip: zero billed lessons with planned dates reads as planned, overdue hint shown', () => {
    const v = paymentSlipView({
      student_class_id: 9, student_name: '測試', subject: '數學', schedule_mode: 'date', period_sessions: 0,
      due_date: '2026-09-17', days_until_settlement: -3, sessions: [{ date: '2026-09-02', status: 'scheduled' }],
    });
    expect(v.items[0].period).toBe('本期預計 1 堂');
    expect(v.session_title).toBe('本期上課日期');
    expect(paymentSlipView({ student_class_id: 1, schedule_mode: 'count', sessions: [] }).session_title).toBe('課程明細');
    expect(v.due.hint).toBe('已逾期 3 天');
  });

  it('formats weekday and status tone', () => {
    expect(formatSessionDate('2026-09-01')).toBe('2026/09/01（二）');
    expect(statusTone('leave')).toBe('leave');
    expect(statusTone('expected')).toBe('planned');
    expect(statusTone('leave_requested')).toBe('leave');
    expect(isDone('excused')).toBe(false);
    expect(STATUS_ZH.leave_requested).toBe('請假申請中');
  });

  it('caps the lesson list at 40 rows and says how many are left out', () => {
    const sessions = Array.from({ length: 500 }, (_, i) => ({ date: '2026-09-01', status: 'scheduled', class_session_id: i + 1 }));
    const w = mount(BillingDocument, { props: { doc: paymentSlipView({ student_class_id: 1, schedule_mode: 'count', sessions }) } });
    expect(w.findAll('.slip-session-list li')).toHaveLength(40);
    expect(w.find('.slip-more').text()).toBe('另有 460 筆未列出（共 500 筆）');
  });
});

describe('tuition slip amount (Founder Q2)', () => {
  it('shows the balance, not the bill total, for a part-paid bill', async () => {
    const buildBillingDocumentView = paymentSlipView;
    const base = { subject: '數學', schedule_mode: 'count', student_name: '甲', payable_status: 'invoiced', payable_amount: 10000 };
    const partly = buildBillingDocumentView({ ...base, payable_outstanding: 6000 });
    expect([partly.amount, partly.amount_label]).toEqual([6000, '尚欠金額']);
    expect(partly.sub_amounts).toContain('已繳');
    const full = buildBillingDocumentView({ ...base, payable_outstanding: 10000 });
    expect([full.amount, full.amount_label]).toEqual([10000, '應繳費用']);
  });
});

describe('代收款 section (in-app #439)', () => {
  const passThrough = [
    { title: '數學講義', category: '書籍費', amount: 300, status: 'unpaid', paid_on: null },
    { title: '模擬考教材', category: '教材費', amount: 200, status: 'paid', paid_on: '2026-07-10' },
  ];

  it('renders as its own section with the unpaid subtotal and the not-tuition line, tuition amount untouched', () => {
    const doc = paymentSlipView({
      invoice_id: 5, student_name: '甲', status: 'unpaid', remaining: 6000, total_amount: 6000, paid_amount: 0,
      items: [{ description: '月結', amount: 6000 }], pass_through: passThrough, pass_through_unpaid_total: 300,
    });
    expect(doc.amount).toBe(6000);
    expect(doc.items).toHaveLength(1);
    const w = mount(BillingDocument, { props: { doc } });
    const sec = w.get('[data-testid="slip-pass-through"]');
    expect(sec.text()).toContain('代收款（非學費）');
    expect(sec.findAll('li')).toHaveLength(2);
    expect(sec.text()).toContain('數學講義');
    expect(sec.text()).toContain('未繳');
    expect(sec.text()).toContain('已繳 2026/07/10');
    expect(sec.text()).toContain('代收款未繳合計NT$ 300');
    expect(sec.text()).toContain('代收款由補習班代為收取轉付，不屬於學費');
  });

  it('is hidden when there are no pass-through rows, on both slip kinds and receipts', () => {
    const tuition = paymentSlipView({ student_class_id: 1, schedule_mode: 'count', sessions: [], pass_through: [], pass_through_unpaid_total: 0 });
    const invoice = paymentSlipView({ invoice_id: 2, items: [] });
    for (const doc of [tuition, invoice]) {
      expect(doc.pass_through).toBeNull();
      expect(mount(BillingDocument, { props: { doc } }).find('[data-testid="slip-pass-through"]').exists()).toBe(false);
    }
    expect(paymentSlipView({ student_class_id: 1, schedule_mode: 'count', pass_through: passThrough, pass_through_unpaid_total: 300 }).pass_through.rows).toHaveLength(2);
  });
});

describe('BillingDocument header layout (in-app #444)', () => {
  const src = readFileSync(resolve(process.cwd(), 'src/components/BillingDocument.vue'), 'utf8');
  it('brand name and campus never wrap and may shrink with an ellipsis', () => {
    expect(src).toMatch(/\.slip-brand-name\s*\{[^}]*white-space:\s*nowrap[^}]*text-overflow:\s*ellipsis/);
    expect(src).toMatch(/\.slip-brand-campus\s*\{[^}]*white-space:\s*nowrap/);
    expect(src).toMatch(/\.slip-brand-text\s*\{[^}]*min-width:\s*0/);
  });
  it('the big amount stays on one line, so a PNG export cannot spill it out of its box (in-app #466)', () => {
    expect(src).toMatch(/\.slip-amount\s*\{[^}]*white-space:\s*nowrap/);
  });
  it('watermark sits behind the text so the footer is not smudged', () => {
    expect(src).toMatch(/\.slip-watermark\s*\{\s*z-index:\s*0/);
    expect(src).toContain('.slip > :not(.slip-watermark)');
  });
  it('receipt and slip share the one component', () => {
    const rcpt = readFileSync(resolve(process.cwd(), 'src/components/ReceiptModal.vue'), 'utf8');
    expect(rcpt).toContain('<BillingDocument');
  });

  it('#6345 clarifies unscheduled lessons when count-mode purchased sessions exceed materialized sessions', () => {
    const baseCourse = {
      student_class_id: 9, student_name: '測試', subject: '英文', schedule_mode: 'count',
      sessions_purchased: 8, charged_sessions: 8, remaining_sessions: 7,
      deduction_basis: 'fixed_session', scheduling_policy: 'auto_recurrence',
      package_id: null, estimated_amount: 8000,
      sessions: [
        { class_session_id: 1, date: '2026-12-12', status: 'attended', start_time: '10:30', end_time: '12:00' },
        { class_session_id: 2, date: '2026-12-19', status: 'scheduled', start_time: '10:30', end_time: '12:00' },
      ],
    };
    const partial = paymentSlipView(baseCourse);
    expect(partial.unscheduled_notice).toBe('已排 2 堂／共購 8 堂（尚有 6 堂待排課）');
    expect(partial.amount).toBe(8000);
    expect(slipPlainText(partial)).toContain('已排 2 堂／共購 8 堂（尚有 6 堂待排課）');
    const w = mount(BillingDocument, { props: { doc: partial } });
    expect(w.get('[data-testid="slip-unscheduled-notice"]').text()).toBe('已排 2 堂／共購 8 堂（尚有 6 堂待排課）');

    // Leave/cancelled rows do not consume purchased quota, so unscheduled count stays accurate.
    const withLeave = paymentSlipView({
      ...baseCourse,
      sessions: [
        ...baseCourse.sessions,
        { class_session_id: 3, date: '2026-12-26', status: 'leave_adjusted', start_time: '10:30', end_time: '12:00' },
      ],
    });
    expect(withLeave.unscheduled_notice).toBe('已排 2 堂／共購 8 堂（尚有 6 堂待排課）');

    // Hidden when all purchased sessions are already materialized, or for shared packages / manual_occurrence / early-stopped / date-mode / actual_duration slips.
    const full = paymentSlipView({ ...baseCourse, sessions_purchased: 2 });
    expect(full.unscheduled_notice).toBeNull();
    const sharedPackage = paymentSlipView({ ...baseCourse, package_id: 7 });
    expect(sharedPackage.unscheduled_notice).toBeNull();
    const manualPolicy = paymentSlipView({ ...baseCourse, scheduling_policy: 'manual_occurrence' });
    expect(manualPolicy.unscheduled_notice).toBeNull();
    const earlyStopped = paymentSlipView({ ...baseCourse, sessions_purchased: 8, charged_sessions: 2 });
    expect(earlyStopped.unscheduled_notice).toBeNull();
    const monthly = paymentSlipView({ ...baseCourse, schedule_mode: 'date' });
    expect(monthly.unscheduled_notice).toBeNull();
    const actualDuration = paymentSlipView({ ...baseCourse, deduction_basis: 'actual_duration' });
    expect(actualDuration.unscheduled_notice).toBeNull();
    const zeroScheduled = paymentSlipView({ ...baseCourse, sessions: [] });
    expect(zeroScheduled.unscheduled_notice).toBe('已排 0 堂／共購 8 堂（尚有 8 堂待排課）');
    expect(mount(BillingDocument, { props: { doc: zeroScheduled } }).get('[data-testid="slip-unscheduled-notice"]').text())
      .toBe('已排 0 堂／共購 8 堂（尚有 8 堂待排課）');
  });
});
