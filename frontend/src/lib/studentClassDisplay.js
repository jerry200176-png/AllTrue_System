/**
 * StudentClass human-first display formatter (in-app #200).
 *
 * Directors must decide without understanding internal IDs.
 * Order: subject → teacher → start date / session counts → SC (tech only).
 * Pure functions — do not assemble ad-hoc strings in Vue templates.
 */

import { classTypeLabel } from './calendarFormat.js';

function trimStr(v) {
  return String(v ?? '').trim();
}

/** Format start_date / ISO to M/D for director UI. */
export function formatStudentClassOpenDate(startDate) {
  if (!startDate) return '';
  try {
    const d = new Date(startDate);
    if (Number.isNaN(d.getTime())) return '';
    return `${d.getMonth() + 1}/${d.getDate()}`;
  } catch {
    return '';
  }
}

/**
 * Build display parts for one StudentClass / duplicate-review side.
 *
 * @param {object} side
 * @param {object} [opts]
 * @param {boolean} [opts.forceOpenDate] include open date even if not needed for disambiguation
 * @param {boolean} [opts.forceSessionCount] include session count always
 * @returns {{
 *   subject: string,
 *   teacher: string,
 *   openDate: string,
 *   sessionCountLabel: string,
 *   remainingLabel: string,
 *   primary: string,
 *   techId: string,
 *   techIdVisible: boolean,
 * }}
 */
export function formatStudentClassDisplay(side, opts = {}) {
  const subject = trimStr(side?.subject_name || side?.subject || side?.Subject);
  const teacher = trimStr(side?.teacher_name || side?.teacher || side?.TeacherName);
  const openDate = formatStudentClassOpenDate(side?.start_date || side?.StartDate);
  const scId = Number(side?.student_class_id || side?.StudentClassID || side?.id || 0) || 0;

  const sessionCount = side?.session_count;
  const remaining = side?.remaining_sessions;
  const hasSessionCount = sessionCount != null && sessionCount !== '';
  const hasRemaining = remaining != null && remaining !== '';

  const sessionCountLabel = hasSessionCount ? `${Number(sessionCount)} 堂` : '';
  const remainingLabel = hasRemaining ? `剩 ${Number(remaining)}` : '';

  const parts = [];
  if (subject) parts.push(subject);
  if (teacher) parts.push(teacher);
  if (openDate && (opts.forceOpenDate !== false)) {
    // Always show open date when present — distinguishes renewal overlap pairs.
    parts.push(`開課 ${openDate}`);
  }
  if (sessionCountLabel && (opts.forceSessionCount || !subject || opts.includeSessionCount !== false)) {
    parts.push(sessionCountLabel);
  }
  if (remainingLabel && opts.includeRemaining) {
    parts.push(remainingLabel);
  }

  let primary = parts.join(' · ');
  if (!primary) {
    primary = scId > 0 ? '一門課程（詳見下方）' : '課程資料不足';
  }

  return {
    subject,
    teacher,
    openDate,
    sessionCountLabel,
    remainingLabel,
    primary,
    techId: scId > 0 ? `SC #${scId}` : '',
    techIdVisible: scId > 0,
  };
}

/**
 * Given multiple sides in one decision group, return display map keyed by student_class_id.
 * Ensures directors can tell sides apart using human fields (not SC).
 */
export function formatStudentClassSideDisplays(sides) {
  const list = Array.isArray(sides) ? sides : [];
  const displays = list.map((side) => ({
    side,
    display: formatStudentClassDisplay(side, { includeSessionCount: true }),
  }));

  // If two primaries collide, append remaining when available.
  const primaryCounts = displays.reduce((acc, row) => {
    acc[row.display.primary] = (acc[row.display.primary] || 0) + 1;
    return acc;
  }, {});

  return displays.map(({ side, display }) => {
    if (primaryCounts[display.primary] > 1 && display.remainingLabel) {
      return {
        ...display,
        primary: `${display.primary} · ${display.remainingLabel}`,
      };
    }
    if (primaryCounts[display.primary] > 1 && !display.openDate) {
      // Last resort human hint without promoting SC into primary.
      return {
        ...display,
        primary: display.primary === '課程資料不足'
          ? display.primary
          : `${display.primary} · 另一份合約`,
      };
    }
    return display;
  });
}

/** True if primary label depends on understanding internal IDs — forbidden for director decision UI. */
export function primaryLeaksInternalId(primary) {
  const s = String(primary || '');
  return (
    /\bSC\s*#?\d+/i.test(s)
    || /課程\s*#\s*\d+/i.test(s)
    || /COURSE-\d+/i.test(s)
    || /新課程\s*#\s*\d+/i.test(s)
  );
}

/**
 * Tuition settle dialog — secondary line under student/subject.
 * Display-only; does not invent API fields.
 */
export function formatTuitionSettleSummary(row) {
  const remaining = row?.remaining_sessions;
  const hasRemaining = remaining != null && remaining !== '';
  const openDate = formatStudentClassOpenDate(row?.start_date || row?.StartDate);
  const parts = [];
  if (openDate) parts.push(`開課 ${openDate}`);
  if (hasRemaining) parts.push(`剩餘 ${Number(remaining)} 堂`);
  const primary = parts.length ? parts.join(' · ') : '即將結案的舊課程';
  const scId = Number(row?.id || row?.student_class_id || 0) || 0;
  return {
    primary,
    techId: scId > 0 ? `SC #${scId}` : '',
  };
}

/**
 * "Has newer course" badge title / settle dialog hint.
 * Uses open date + remaining; never leads with course id.
 */
export function formatTuitionNewerCourseHint(row) {
  const openDate = formatStudentClassOpenDate(row?.newer_course_start_date);
  const rem = row?.newer_course_remaining;
  const hasRem = rem != null && rem !== '';
  const parts = [];
  if (openDate) parts.push(`開課 ${openDate}`);
  if (hasRem) parts.push(`剩 ${Number(rem)} 堂`);
  const detail = parts.length ? `（${parts.join('，')}）` : '';
  const primary = `已有後續同科目課程${detail}`;
  const newerId = Number(row?.newer_course_id || 0) || 0;
  return {
    primary,
    shortBadge: '已有新課程',
    techId: newerId > 0 ? `SC #${newerId}` : '',
  };
}

/**
 * #1100/FD-3: director-facing warning when a leave-cascade extension of this
 * course's end date reaches or passes a pre-purchased next course's start date.
 * Display-only — the system never silently shifts the next course's start date.
 */
export function formatNewerCourseOverlapWarning(row) {
  if (!row?.newer_course_overlap) {
    return { show: false, primary: '', shortBadge: '' };
  }
  // in-app #554: a 堂數制 course with nothing left cannot run into the next term, whatever end date is still
  // registered on it (the registered date is not pulled back when a course finishes early). The lesson count is
  // rounded, so the exact minute balance must be empty too: part of a lesson left is still something to hold.
  const noLessonLeft = row.remaining_sessions != null && Number(row.remaining_sessions) <= 0;
  const noMinuteLeft = row.remaining_minutes == null || Number(row.remaining_minutes) <= 0;
  if (row.schedule_mode !== 'date' && noLessonLeft && noMinuteLeft) {
    return { show: false, primary: '', shortBadge: '' };
  }
  const endDate = formatStudentClassOpenDate(row?.current_course_end_date);
  const startDate = formatStudentClassOpenDate(row?.newer_course_overlap_start_date ?? row?.newer_course_start_date);
  // in-app #601: say what is wrong and what to do, in the reader's words.
  const what = endDate && startDate ? `這一期到 ${endDate} 才結束，下一期卻 ${startDate} 就開課。` : '這一期和下一期的日期疊在一起。';
  return {
    show: true,
    primary: `${what}請到課程查找把下一期的開課日往後改。`,
    shortBadge: '期間重疊',
  };
}

/** Trust / roster person label — never「學生 #id」. */
export function formatDirectorPersonName(person) {
  const name = trimStr(person?.student_name || person?.name);
  return name || '名單上的學生';
}

/**
 * User Task: 續報／加購完成後的成功說明（主任第一眼確認）。
 * kind: 'purchase' | 'monthly'
 */
export function formatRenewSuccessMessage({
  kind = 'purchase',
  studentName = '',
  subject = '',
  sessions = null,
  scheduled = null,
  firstDate = '',
  lastDate = '',
} = {}) {
  const who = trimStr(studentName);
  const subj = trimStr(subject) || '課程';
  const head = who ? `${who}的${subj}` : subj;
  if (kind === 'monthly') {
    return `${head}已建立新一期。舊期已結算，請到新一期帳單核帳。`;
  }
  const n = sessions != null && sessions !== '' ? Number(sessions) : null;
  const range = firstDate && lastDate ? `，上課 ${firstDate} 至 ${lastDate}` : '';
  if (Number.isInteger(scheduled) && scheduled >= 0 && scheduled < n) {
    return head + '已新增續課 ' + n + ' 堂，已排 ' + scheduled + ' 堂' + range + '，待排 ' + (n - scheduled) + ' 堂。請到新批次核對時段。';
  }
  const countPart = Number.isFinite(n) ? ` ${n} 堂` : '';
  return `${head}已新增續課${countPart}${range}。請到新批次查看日期；原課程不會追加堂次。`;
}

/** Duplicate purchase error hint — no course id. */
export function formatDuplicatePurchaseHint({ subject = '' } = {}) {
  const subj = trimStr(subject);
  return subj
    ? `\n\n已有相同「${subj}」續課批次，請先確認是否已經續報過。`
    : '\n\n已有相同續課批次，請先確認是否已經續報過。';
}

/** Ledger / invoice course line — never COURSE-000123. */
export function formatLedgerCourseLabel(row) {
  const ref = trimStr(row?.course_ref);
  if (ref && !/^COURSE-\d+$/i.test(ref)) return humanizeDocumentRef(ref);
  const subject = trimStr(row?.subject_name || row?.subject || row?.Subject);
  if (subject) return subject;
  return '本課程';
}

/**
 * Document refs for director UI — hide LEGACY / English model prefixes.
 * Machine codes stay on the wire; only display is humanized.
 */
export function humanizeDocumentRef(ref) {
  const s = trimStr(ref);
  if (!s) return '';
  return s
    .replace(/LEGACY/gi, '舊資料')
    .replace(/^INV-/i, '帳單-')
    .replace(/^RCPT-/i, '收據-')
    .replace(/^PAY-/i, '收款-')
    .replace(/^COURSE-/i, '課程-');
}

/** Ledger invoice title — prefer invoice_no, never Invoice #id alone. */
export function formatLedgerInvoiceLabel(inv) {
  const no = humanizeDocumentRef(inv?.invoice_no);
  if (no) return no;
  return '帳單';
}

/**
 * Student accounting ledger label — identify an invoice by human context,
 * never by its internal invoice number. The API keeps the invoice number for
 * machine/audit use; this display is subject + first class date only.
 */
export function formatAccountingLedgerInvoiceLabel(inv) {
  const subject = trimStr(inv?.subject_name || inv?.subject || inv?.Subject);
  const date = formatStudentClassOpenDate(inv?.first_session_date || inv?.start_date);
  const parts = [];
  if (subject) parts.push(subject);
  if (date) parts.push(`上課 ${date}`);
  return parts.length ? parts.join(' · ') : '帳單';
}

/** Receipt row secondary line. */
export function formatLedgerReceiptBillLine(r) {
  const bill = r?.invoice_id ? '已對應帳單' : '尚未對應帳單';
  return `${bill} · ${formatLedgerCourseLabel(r)}`;
}

// in-app #474: what happened and what to do, for receipt mismatches. One receipt can fail several checks; the
// modal merges them into one card. A mismatch never proves the money is wrong, so voiding is only for a receipt
// issued in error (Xero/QuickBooks reconciliation pattern: explain first, safe step first).
const RECEIPT_MISMATCH_CODES = ['receipt_without_invoice', 'receipt_payment_outside_ledger', 'confirmed_receipt_without_payment'];
export function ledgerReceiptHelp(codes) {
  const set = new Set(codes);
  if (!RECEIPT_MISMATCH_CODES.some((c) => set.has(c))) return null;
  if (set.has('confirmed_receipt_without_payment')) {
    return {
      title: '收據確認了，但沒有收款紀錄',
      message: '這張收據已經確認，可是沒有對應的收款。',
      hint: '怎麼處理：錢真的收了，按「回報給總部」請總部補記收款；收據開錯、根本沒收這筆錢，才按「撤銷收據」。若系統說這裡不能撤銷，按「回報給總部」請總部對帳。',
      ask_hq: true,
    };
  }
  // Which bill the money is on is not known here (#4847 review), so the copy never guesses another student's bill.
  return {
    title: '這張收據對不到這位學生的帳單',
    message: '收據已經確認，但這位學生的帳單上找不到對應的收款，可能記在別的帳單上（例如兄弟姊妹合開的帳單）。',
    hint: '怎麼處理：先不要撤銷。錢真的收了，按「回報給總部」請總部對帳；收據開錯、根本沒收這筆錢，才按「撤銷收據」。若系統說這裡不能撤銷（收據綁在別的帳單上），按「回報給總部」請總部對帳。',
    ask_hq: true, // 帳務重整 §3: every 「請總部…」 has its button next to it
  };
}

/** Anomaly detail — no Payment # / bare invoice id. */
export function formatLedgerAnomalyDetail(a) {
  if (a?.action?.type === 'manual_review') return '待總部核對收據與帳單歸屬';
  const parts = [];
  if (a?.report_id) parts.push('相關收據可撤銷');
  if (a?.invoice_id) parts.push('已對應帳單');
  return parts.join(' · ');
}

/**
 * User Task: 請假 — 批次請假略過原因（後端偶發英文／SQL 訊息時改人話）。
 */
export function humanizeBulkLeaveSkipReason(reason) {
  const r = trimStr(reason);
  if (!r) return '無法批次請假，請改用單堂請假';
  if (/SQLSTATE|Exception|Error|Stack|Integrity constraint|QueryException/i.test(r)) {
    return '系統暫時無法處理此堂，請改用單堂請假';
  }
  // Keep short Chinese product reasons (e.g. 該堂已有核准評量).
  if (/[\u4e00-\u9fff]/.test(r) && r.length <= 80) return r;
  return '系統暫時無法處理此堂，請改用單堂請假';
}

/**
 * User Task: 請假 — 批次請假略過列。
 * Prefer student + subject from already-loaded course list; never lead with 課程 #id.
 *
 * @param {{ course_id?: number|string, session_date?: string, reason?: string }} skip
 * @param {object|null} course course row from CourseManagement list (optional)
 */
export function formatBulkLeaveSkippedLine(skip, course = null) {
  const date = trimStr(skip?.session_date);
  const reason = humanizeBulkLeaveSkipReason(skip?.reason);
  const student = trimStr(course?.student_name || course?.StudentName);
  const subject = trimStr(course?.subject_name || course?.subject || course?.Subject);
  const teacher = trimStr(course?.teacher_name || course?.teacher || course?.TeacherName);

  const whoParts = [];
  if (student) whoParts.push(student);
  if (subject) whoParts.push(subject);
  else if (teacher) whoParts.push(teacher);

  const who = whoParts.length ? whoParts.join(' · ') : '名單上的一門課';
  const when = date ? `${date}：` : '';
  return `${who} ${when}${reason}`.replace(/\s+/g, ' ').trim();
}

/** Accounting receipt list — distinguish same-subject 一對一 / 輔導 / 試聽 without course ids. */
export function formatAccountingReceiptSubject(row) {
  const subject = trimStr(row?.subject) || '課程';
  const parts = [subject];
  const typeKey = trimStr(row?.class_type);
  const type = typeKey ? (classTypeLabel(typeKey) || typeKey) : '';
  if (type) parts.push(type);
  if (row?.schedule_mode === 'date') {
    parts.push('月結');
  } else if (row?.session_count != null && row?.session_count !== '') {
    parts.push(`${Number(row.session_count)} 堂`);
  }
  return {
    primary: parts.join(' · '),
    secondary: trimStr(row?.course_lifecycle_label),
  };
}

export function formatAccountingFirstSession(row) {
  const date = trimStr(row?.first_session_display || row?.first_session_date);
  const note = trimStr(row?.first_session_note);
  if (date) {
    return { date, note, empty: false };
  }
  return { date: '', note: note || '尚未排課', empty: true };
}

export function formatAccountingZeroChip(row) {
  const reason = row?.zero_reason;
  if (reason === 'trial') return '試聽';
  if (reason === 'tutoring') return '輔導';
  if (reason === 'zero') return '0元';
  return '';
}

export function formatAccountingTagLine(row) {
  return [
    row?.status === 'voided' ? '已作廢' : '',
    formatAccountingZeroChip(row),
    row?.is_prepaid ? '預收' : '',
    row?.is_backfilled ? '補建' : '',
    row?.course_lifecycle === 'history_completed' || row?.course_lifecycle === 'history_settled'
      ? trimStr(row?.course_lifecycle_label)
      : '',
  ].filter(Boolean).join(' / ');
}

export const ACCOUNTING_CSV_HEADERS = ['收據編號', '繳費日期', '學生姓名', '科目', '班型', '課程狀態', '第一堂課日期', '第一堂課說明', '現金', '匯款', '合計', '付款方式', '標籤', '核帳人'];

function accountingPaymentMethodLabel(method) {
  return method === 'transfer' ? '匯款' : method === 'cash' ? '現金' : method || '—';
}

/** Pure row-mapper shared by "export all" and "export selected" in TuitionCollectionPage.vue's 收據紀錄 tab. */
export function buildAccountingCsvRows(rows) {
  return (rows || []).map((r) => [
    r.receipt_no || '',
    r.payment_date || '',
    r.student_name || '',
    formatAccountingReceiptSubject(r).primary,
    r.class_type_label || '',
    r.course_lifecycle_label || '',
    formatAccountingFirstSession(r).date || '',
    formatAccountingFirstSession(r).note,
    r.cash_amount || 0,
    r.transfer_amount || 0,
    r.total_amount || 0,
    accountingPaymentMethodLabel(r.payment_method),
    formatAccountingTagLine(r),
    r.confirmed_by_name || '',
  ]);
}

const money = (n) => `NT$ ${Number(n || 0).toLocaleString()}`;

/**
 * in-app #446: an anomaly with no payment to undo must say what is wrong in director terms, with the bill's own numbers.
 * Recorded money = applied (capped at the bill) + overpaid, i.e. the net of its payment rows.
 */
export function formatLedgerDriftLine(inv) {
  if (!inv) return '這張帳單的收款紀錄和帳單金額對不起來。';
  const recorded = Number(inv.calculated_applied_amount || 0) + Number(inv.overpaid_amount || 0);
  const parts = [`應收 ${money(inv.total_amount)}`, `收款紀錄合計 ${money(recorded)}`];
  if (Number(inv.paid_amount || 0) !== recorded) parts.push(`帳單上記錄已收 ${money(inv.paid_amount)}`);
  const over = Number(inv.overpaid_amount || 0);
  return `這張帳單${parts.join('，')}${over > 0 ? `，多收 ${money(over)}` : ''}。這一筆沒有可以直接撤銷的收款，需要系統管理員核對。`;
}

/** Pre-filled in-app report for the 回報給總部 action: IDs only, never names. */
// in-app #476: the report a director sends says the problem in words; the code stays in brackets for triage.
const LEDGER_CODE_WORDS = {
  zero_amount_bill: '0 元帳單需核對',
  overpayment_pending_review: '多收，沒有記進帳單',
  paid_amount_mismatch: '帳單已收金額和收款紀錄對不上',
  receipt_without_invoice: '收據對不到帳單',
  receipt_payment_outside_ledger: '收據的收款不在這位學生的帳上',
  confirmed_receipt_without_payment: '收據確認了但沒有收款紀錄',
};

export function buildLedgerIssueReport(a, inv, studentId) {
  const ids = [`學生ID ${studentId || '-'}`, `帳單ID ${a?.invoice_id || inv?.id || '-'}`, `課程ID ${a?.student_class_id || inv?.student_class_id || '-'}`];
  if (a?.report_id) ids.push(`收據ID ${a.report_id}`);
  const applied = inv ? Number(inv.calculated_applied_amount || 0) : 0;
  const overpaid = inv ? Number(inv.overpaid_amount || 0) : 0;
  const partialOverpay = a?.code === 'overpayment_pending_review' && Boolean(inv?.historical_course_missing) && applied > 0 && overpaid > 0;
  const recorded = inv ? applied + overpaid : null;
  const codeText = partialOverpay
    ? `收款超過帳單應收金額（${a.code}）`
    : (LEDGER_CODE_WORDS[a?.code] ? `${LEDGER_CODE_WORDS[a.code]}（${a.code}）` : (a?.code || 'ledger'));
  const nums = inv
    ? (partialOverpay
      ? `應收 ${inv.total_amount}、已沖抵 ${applied}、多收 ${overpaid}（收款紀錄合計 ${recorded}）`
      : `應收 ${inv.total_amount}、帳單記錄已收 ${inv.paid_amount}、收款紀錄合計 ${recorded}`)
    : '';
  return {
    description: `學生帳務出現「${codeText}」${a?.report_id ? '' : '，沒有可撤銷的收款'}，請核對。${nums}`,
    relatedReference: ids.join(' / '),
  };
}
