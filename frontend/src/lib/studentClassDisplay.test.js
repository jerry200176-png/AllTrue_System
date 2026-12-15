/**
 * studentClassDisplay — in-app #200 Minimal Fix
 * Directors must identify the correct course without understanding SC.
 */
import assert from 'node:assert/strict';
import {
  formatStudentClassOpenDate,
  formatStudentClassDisplay,
  formatStudentClassSideDisplays,
  formatTuitionSettleSummary,
  formatTuitionNewerCourseHint,
  formatNewerCourseOverlapWarning,
  formatDirectorPersonName,
  formatRenewSuccessMessage,
  formatDuplicatePurchaseHint,
  formatLedgerCourseLabel,
  formatLedgerInvoiceLabel,
  formatAccountingLedgerInvoiceLabel,
  formatLedgerReceiptBillLine,
  formatLedgerAnomalyDetail,
  ledgerReceiptHelp,
  formatLedgerDriftLine,
  buildLedgerIssueReport,
  humanizeDocumentRef,
  humanizeBulkLeaveSkipReason,
  formatBulkLeaveSkippedLine,
  primaryLeaksInternalId,
  formatAccountingReceiptSubject,
  formatAccountingFirstSession,
  formatAccountingZeroChip,
  buildAccountingCsvRows,
  ACCOUNTING_CSV_HEADERS,
} from './studentClassDisplay.js';

// --- unit: open date ---
assert.equal(formatStudentClassOpenDate('2026-05-02 00:00:00'), '5/2');
assert.equal(formatStudentClassOpenDate('2026-07-04'), '7/4');
assert.equal(formatStudentClassOpenDate(''), '');
assert.equal(formatStudentClassOpenDate(null), '');

// --- unit: primary never leads with SC ---
const sideA = {
  student_class_id: 315,
  subject_name: '理化',
  teacher_name: '邱御碩',
  start_date: '2025-09-01 00:00:00',
  session_count: 8,
  remaining_sessions: 0,
};
const sideB = {
  student_class_id: 1409,
  subject_name: '理化',
  teacher_name: '邱御碩',
  start_date: '2026-05-01 00:00:00',
  session_count: 16,
  remaining_sessions: 0,
};

const a = formatStudentClassDisplay(sideA);
assert.ok(a.primary.includes('理化'));
assert.ok(a.primary.includes('邱御碩'));
assert.ok(a.primary.includes('開課 9/1'));
assert.equal(a.techId, 'SC #315');
assert.equal(primaryLeaksInternalId(a.primary), false, 'primary must not contain SC #id');

const b = formatStudentClassDisplay(sideB);
assert.ok(b.primary.includes('開課 5/1'));
assert.equal(b.techId, 'SC #1409');
assert.equal(primaryLeaksInternalId(b.primary), false);

// --- unit: missing human fields — still no SC in primary ---
const bare = formatStudentClassDisplay({ student_class_id: 99 });
assert.equal(primaryLeaksInternalId(bare.primary), false);
assert.equal(bare.techId, 'SC #99');

// --- E2E-style (no SC assertion on decision path): director can tell sides apart ---
const displays = formatStudentClassSideDisplays([sideA, sideB]);
assert.equal(displays.length, 2);
assert.notEqual(displays[0].primary, displays[1].primary, 'director must see two different human labels');
assert.equal(primaryLeaksInternalId(displays[0].primary), false);
assert.equal(primaryLeaksInternalId(displays[1].primary), false);
// Decision rule a director can follow without SC:
// 「保留開課較新、堂數較多的那一側」→ sideB
const keepByHuman = displays.find((d) => d.primary.includes('開課 5/1') && d.primary.includes('16 堂'));
assert.ok(keepByHuman, 'director can pick renewal side by open date + session count');
assert.equal(keepByHuman.techId, 'SC #1409'); // tech id only for engineers / API keep_sc_id

// Collision with identical human fields — still must not put SC in primary
const twin = formatStudentClassSideDisplays([
  { student_class_id: 1, subject_name: '英文', teacher_name: '王老師', session_count: 8, remaining_sessions: 3 },
  { student_class_id: 2, subject_name: '英文', teacher_name: '王老師', session_count: 8, remaining_sessions: 7 },
]);
assert.notEqual(twin[0].primary, twin[1].primary);
assert.equal(primaryLeaksInternalId(twin[0].primary), false);
assert.equal(primaryLeaksInternalId(twin[1].primary), false);

// --- UXID-002: tuition settle / newer-course hints (display only) ---
assert.equal(primaryLeaksInternalId('課程 #382，剩餘 2 堂'), true);
assert.equal(primaryLeaksInternalId('已偵測到新課程 #999（開課日 7/4）'), true);

const settle = formatTuitionSettleSummary({
  id: 382,
  subject: '英文',
  student_name: '王小明',
  remaining_sessions: 2,
  start_date: '2026-03-01',
});
assert.ok(settle.primary.includes('剩餘 2 堂'));
assert.ok(settle.primary.includes('開課 3/1'));
assert.equal(primaryLeaksInternalId(settle.primary), false);
assert.equal(settle.techId, 'SC #382');

const newer = formatTuitionNewerCourseHint({
  newer_course_id: 999,
  newer_course_start_date: '2026-07-04',
  newer_course_remaining: 8,
});
assert.ok(newer.primary.includes('後續同科目'));
assert.ok(newer.primary.includes('開課 7/4'));
assert.ok(newer.primary.includes('剩 8 堂'));
assert.equal(primaryLeaksInternalId(newer.primary), false);
assert.equal(newer.shortBadge, '已有新課程');
assert.equal(newer.techId, 'SC #999');

// Director settle decision without course id:
// 「有後續同科目、開課較新」→ 可安心結案舊課
assert.ok(newer.primary.includes('開課 7/4') && !newer.primary.includes('#'));

// --- #1100/FD-3: newer-course overlap warning (director-facing, never auto-shifts) ---
const overlapHidden = formatNewerCourseOverlapWarning({ newer_course_overlap: false });
assert.equal(overlapHidden.show, false);
assert.equal(overlapHidden.primary, '');

const overlapShown = formatNewerCourseOverlapWarning({
  newer_course_overlap: true,
  current_course_end_date: '2026-08-08',
  newer_course_start_date: '2026-08-05',
});
assert.equal(overlapShown.show, true);
assert.ok(formatNewerCourseOverlapWarning({ newer_course_overlap: true }).primary.includes('日期疊在一起'));
assert.equal(formatNewerCourseOverlapWarning({ newer_course_overlap: true, current_course_end_date: '2026-11-30', newer_course_start_date: '2026-10-20', newer_course_overlap_start_date: '2026-11-25' }).primary.includes('11/25 就開課'), true);
assert.ok(overlapShown.primary.includes('到 8/8 才結束'));
assert.ok(overlapShown.primary.includes('8/5 就開課'));
assert.ok(overlapShown.primary.includes('把下一期的開課日往後改'));
// in-app #554: a 堂數制 course with no lesson left has nothing that can overlap the next term; one with lessons
// left, and a monthly course (no lesson count), still warn.
const finished = { newer_course_overlap: true, current_course_end_date: '2026-11-04', newer_course_start_date: '2026-09-30', schedule_mode: 'count' };
assert.equal(formatNewerCourseOverlapWarning({ ...finished, remaining_sessions: 0 }).show, false);
assert.equal(formatNewerCourseOverlapWarning({ ...finished, remaining_sessions: 2 }).show, true);
// The count is rounded: 0 lessons with 30 minutes still on the balance is not finished.
assert.equal(formatNewerCourseOverlapWarning({ ...finished, remaining_sessions: 0, remaining_minutes: 30 }).show, true);
assert.equal(formatNewerCourseOverlapWarning({ ...finished, remaining_sessions: 0, remaining_minutes: 0 }).show, false);
assert.equal(formatNewerCourseOverlapWarning({ ...finished, schedule_mode: 'date', remaining_sessions: 0 }).show, true);
assert.equal(overlapShown.shortBadge, '期間重疊');
assert.equal(primaryLeaksInternalId(overlapShown.primary), false);

// --- User Task: 續報完成確認 ---
const renewMsg = formatRenewSuccessMessage({
  kind: 'monthly',
  studentName: '王小明',
  subject: '英文',
});
assert.equal(renewMsg, '王小明的英文已建立新一期。舊期已結算，請到新一期帳單核帳。');
assert.equal(primaryLeaksInternalId(renewMsg), false);

assert.match(formatRenewSuccessMessage({ sessions: 120, scheduled: 105 }), /120 堂.*已排 105 堂.*待排 15 堂/);

const purchaseMsg = formatRenewSuccessMessage({
  kind: 'purchase',
  studentName: '王小明',
  subject: '數學',
  sessions: 8,
  firstDate: '2026-08-01',
  lastDate: '2026-09-20',
});
assert.ok(purchaseMsg.includes('續課 8 堂'));
assert.ok(purchaseMsg.includes('2026-08-01'));
assert.equal(primaryLeaksInternalId(purchaseMsg), false);

assert.ok(!formatDuplicatePurchaseHint({ subject: '理化' }).includes('#'));
assert.equal(formatDirectorPersonName({}), '名單上的學生');
assert.equal(formatDirectorPersonName({ student_name: '高瑞璞' }), '高瑞璞');

// --- User Task: 收費／看帳本 ---
assert.equal(formatLedgerCourseLabel({ course_ref: 'COURSE-000382' }), '本課程');
assert.equal(formatLedgerCourseLabel({ course_ref: '高中英文｜王老師' }), '高中英文｜王老師');
assert.equal(formatLedgerInvoiceLabel({ invoice_no: 'INV-1' }), '帳單-1');
assert.equal(formatLedgerInvoiceLabel({ invoice_no: 'INV-LEGACY-000009' }), '帳單-舊資料-000009');
assert.equal(formatLedgerInvoiceLabel({ id: 9 }), '帳單');
assert.equal(
  formatAccountingLedgerInvoiceLabel({ subject: '英文', first_session_date: '2026-08-05', invoice_no: 'INV-202608-1' }),
  '英文 · 上課 8/5',
);
assert.equal(
  formatAccountingLedgerInvoiceLabel({ subject: '英文', start_date: '2026-08-05', invoice_no: 'INV-202608-1' }),
  '英文 · 上課 8/5',
);
assert.equal(formatAccountingLedgerInvoiceLabel({ invoice_no: 'INV-202608-1' }), '帳單');
assert.equal(humanizeDocumentRef('RCPT-LEGACY-000123'), '收據-舊資料-000123');
assert.equal(humanizeDocumentRef('PAY-202508-1'), '收款-202508-1');
assert.equal(formatLedgerReceiptBillLine({ invoice_id: 1, course_ref: 'COURSE-1' }), '已對應帳單 · 本課程');
assert.ok(!formatLedgerAnomalyDetail({ payment_id: 3, invoice_id: 1, report_id: 2 }).includes('Payment'));
assert.equal(formatLedgerAnomalyDetail({ report_id: 2, invoice_id: 1, action: { type: 'manual_review' } }), '待總部核對收據與帳單歸屬');
assert.equal(formatLedgerAnomalyDetail({ report_id: 2, action: { type: 'void_report' } }), '相關收據可撤銷');

// --- User Task: 請假 — 批次略過清單不得用「課程 #id」 ---
assert.equal(humanizeBulkLeaveSkipReason('該堂已有核准評量'), '該堂已有核准評量');
assert.equal(
  humanizeBulkLeaveSkipReason('SQLSTATE[23000]: Integrity constraint violation'),
  '系統暫時無法處理此堂，請改用單堂請假',
);

const skipLine = formatBulkLeaveSkippedLine(
  { course_id: 382, session_date: '2026-07-16', reason: '該堂已有核准評量' },
  { id: 382, student_name: '連假學生A', subject_name: '英文', teacher_name: '王老師' },
);
assert.ok(skipLine.includes('連假學生A'));
assert.ok(skipLine.includes('英文'));
assert.ok(skipLine.includes('2026-07-16'));
assert.ok(skipLine.includes('該堂已有核准評量'));
assert.equal(primaryLeaksInternalId(skipLine), false);
assert.ok(!skipLine.includes('課程 #'), 'bulk leave skip must not show 課程 #id');
assert.ok(!skipLine.includes('382'), 'bulk leave skip must not echo course_id when human fields exist');

const skipBare = formatBulkLeaveSkippedLine(
  { course_id: 99, session_date: '2026-07-20', reason: '該堂已有核准評量' },
  null,
);
assert.ok(skipBare.includes('名單上的一門課'));
assert.ok(skipBare.includes('2026-07-20'));
assert.equal(primaryLeaksInternalId(skipBare), false);
assert.ok(!skipBare.includes('課程 #'));

const trialRow = formatAccountingReceiptSubject({
  subject: '英文',
  class_type: 'trial',
  session_count: 1,
  course_lifecycle_label: '已完課',
});
assert.equal(trialRow.primary, '英文 · 試聽 · 1 堂');
assert.equal(trialRow.secondary, '已完課');
assert.equal(formatAccountingZeroChip({ zero_reason: 'trial' }), '試聽');
assert.equal(formatAccountingZeroChip({ zero_reason: 'tutoring' }), '輔導');
const histFirst = formatAccountingFirstSession({
  first_session_date: null,
  first_session_display: '2026-03-01',
  first_session_note: '課程已進歷史，目前沒有有效堂次，顯示合約開課日',
});
assert.equal(histFirst.date, '2026-03-01');
assert.ok(histFirst.note.includes('歷史'));
assert.equal(primaryLeaksInternalId(trialRow.primary), false);

// 收據紀錄 CSV export shares one row-builder between "export all" and
// "export selected" (TuitionCollectionPage.vue) — pin the column order/count
// so a future edit to one export path can't silently drift from the other.
const csvRow = buildAccountingCsvRows([{
  receipt_no: 'R-2026-0001',
  payment_date: '2026-08-19',
  student_name: '測試學生',
  subject: '數學',
  class_type: 'one_on_one',
  class_type_label: '一對一',
  course_lifecycle_label: '進行中',
  first_session_date: '2026-08-02',
  first_session_note: '',
  cash_amount: 1000,
  transfer_amount: 0,
  total_amount: 1000,
  payment_method: 'cash',
  is_prepaid: false,
  is_backfilled: false,
  confirmed_by_name: '王主任',
}])[0];
assert.equal(csvRow.length, ACCOUNTING_CSV_HEADERS.length);
assert.equal(csvRow[0], 'R-2026-0001');
assert.equal(csvRow[1], '2026-08-19');
assert.equal(csvRow[8], 1000); // 現金
assert.equal(csvRow[11], '現金'); // 付款方式 label, not the raw enum value
assert.equal(csvRow[13], '王主任');
assert.equal(buildAccountingCsvRows([]).length, 0);
assert.equal(buildAccountingCsvRows(undefined).length, 0);

console.log('studentClassDisplay.test.js: all assertions passed');

// in-app #446: a drift with no revocable payment is explained with the bill's numbers, never "請找老闆確認".
{
  const inv = { id: 2032, student_class_id: 7, total_amount: 6000, paid_amount: 7500, calculated_applied_amount: 6000, overpaid_amount: 1500 };
  const line = formatLedgerDriftLine(inv);
  assert.ok(line.includes('應收 NT$ 6,000') && line.includes('收款紀錄合計 NT$ 7,500') && line.includes('多收 NT$ 1,500'));
  assert.ok(!line.includes('老闆'));
  assert.ok(!formatLedgerDriftLine({ ...inv, paid_amount: 7500 }).includes('帳單上記錄已收'));
  assert.ok(formatLedgerDriftLine({ ...inv, paid_amount: 6000 }).includes('帳單上記錄已收 NT$ 6,000'));
  const rpt = buildLedgerIssueReport({ code: 'paid_amount_mismatch', invoice_id: 2032, student_class_id: 7 }, inv, 55);
  assert.equal(rpt.relatedReference, '學生ID 55 / 帳單ID 2032 / 課程ID 7');
  assert.ok(rpt.description.includes('paid_amount_mismatch') && rpt.description.includes('7500'));
  // in-app #476: words first, code kept for triage
  const rcpt = buildLedgerIssueReport({ code: 'receipt_without_invoice', report_id: 88, student_class_id: 7 }, null, 55);
  assert.equal(rcpt.relatedReference, '學生ID 55 / 帳單ID - / 課程ID 7 / 收據ID 88');
  assert.ok(!rcpt.description.includes('沒有可撤銷的收款'), 'a receipt row has a receipt to void');
  assert.ok(buildLedgerIssueReport({ code: 'overpayment_pending_review', invoice_id: 1 }, inv, 55).description.startsWith('學生帳務出現「多收，沒有記進帳單（overpayment_pending_review）」'));
}

// in-app #474: receipt mismatches explain and give the safe step first; other codes keep their own copy.
assert.equal(ledgerReceiptHelp(['paid_amount_mismatch']), null);
assert.equal(ledgerReceiptHelp(['receipt_without_invoice']).title, '這張收據對不到這位學生的帳單');
assert.equal(ledgerReceiptHelp(['receipt_without_invoice', 'confirmed_receipt_without_payment']).title, '收據確認了，但沒有收款紀錄');
for (const codes of [['receipt_without_invoice'], ['receipt_payment_outside_ledger'], ['confirmed_receipt_without_payment']]) {
  const h = ledgerReceiptHelp(codes);
  assert.ok(h.hint.startsWith('怎麼處理：'), codes.join());
  assert.ok(/才按「撤銷收據」/.test(h.hint), 'void is only the last step for a receipt issued in error');
  assert.ok(/若系統說這裡不能撤銷.*按「回報給總部」請總部對帳/.test(h.hint), 'in-app #522: the hint already says what to do when the server refuses the void');
  assert.ok(h.ask_hq && !h.hint.includes('請聯絡總部'), '帳務重整 §3: the HQ step is a button, not 「請聯絡總部」');
}
