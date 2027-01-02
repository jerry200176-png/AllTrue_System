// View models for BillingDocument.vue (payment slip + receipt) and the small
// formatters it shares. Pure functions: no DOM, no fetch.
import { classTypeLabel } from './calendarFormat.js';
import { buildSessionPlanningStatus } from './sessionPlanningStatus.js';
import { isPackageMember } from './courseMoneyState.js';
import { rowOccupiesPurchasedQuota } from './sessionOccurrenceFilter.js';
import { SESSION_STATUS_LABELS } from './sessionStatus.js';
import { formatReceiptTime } from './paymentReportReceipt.js';

function paymentSlipPlanningNotice(raw) {
  // Clock-duration entitlement cannot be compared to a number of date rows.
  if (raw.deduction_basis === 'actual_duration') return null;
  const sessions = raw.sessions || [];
  const planning = buildSessionPlanningStatus({
    course: raw,
    effectiveCount: sessions.filter(row => rowOccupiesPurchasedQuota(row)).length,
    hasAnySessionRows: sessions.length > 0,
  });
  if (planning?.code !== 'over_quota') return null;
  return `${planning.title}。購買 ${planning.counts.purchased} 堂，明細有 ${planning.counts.courseScheduled} 堂會占用額度；請先核對課程安排。`;
}

/** #6345: never print unconfirmed virtual dates as scheduled lessons; state the real gap clearly instead. */
function paymentSlipUnscheduledNotice(raw) {
  if (raw.invoice_id || raw.whole_invoice_total === true) return null;
  if (raw.schedule_mode !== 'count' || raw.deduction_basis === 'actual_duration') return null;
  if (isPackageMember(raw)) return null;
  if (String(raw.scheduling_policy || 'auto_recurrence') === 'manual_occurrence') return null;
  const purchased = Number(raw.sessions_purchased || 0);
  if (!Number.isInteger(purchased) || purchased <= 0) return null;
  const effectiveCount = (raw.sessions || []).filter(row => rowOccupiesPurchasedQuota(row)).length;
  const charged = Number(raw.charged_sessions);
  if (Number.isInteger(charged) && charged > 0 && charged < purchased && effectiveCount >= charged) return null;
  if (effectiveCount >= purchased) return null;
  const remainingToSchedule = purchased - effectiveCount;
  return `已排 ${effectiveCount} 堂／共購 ${purchased} 堂（尚有 ${remainingToSchedule} 堂待排課）`;
}

export function formatAmount(n) {
  return 'NT$ ' + Number(n || 0).toLocaleString('zh-TW');
}
export function formatDate(d) {
  if (!d) return '—';
  return String(d).slice(0, 10).replace(/-/g, '/');
}
const WEEKDAY = ['日', '一', '二', '三', '四', '五', '六'];
export function formatSessionDate(d) {
  const day = new Date(`${String(d).slice(0, 10)}T00:00:00`);
  return Number.isNaN(day.getTime()) ? formatDate(d) : `${formatDate(d)}（${WEEKDAY[day.getDay()]}）`;
}
export function formatTime(s, tone) {
  if (tone === 'receipt') return formatReceiptTime(s);
  if (s.start_time && s.end_time) return `${s.start_time}–${s.end_time}`;
  return s.start_time || '—';
}
export const BRAND_TITLE = '台北全真一對一補習班';
export function formatBrandTitle(campusName) {
  const branch = String(campusName || '').trim();
  return branch ? `${BRAND_TITLE}｜${branch}` : BRAND_TITLE;
}

export const STATUS_ZH = {
  attended: '已到課', completed: '已完課', late: '遲到', absent: '缺席',
  excused: '事假', scheduled: '排定', leave: '請假', leave_adjusted: SESSION_STATUS_LABELS.leave_adjusted, expected: '預計', rescheduled: '改期',
  leave_requested: '請假申請中',
};
// Lessons that happened (excused is leave, not a lesson taken).
const DONE = ['attended', 'completed', 'late', 'absent'];
export function isDone(status) {
  return DONE.includes(status);
}
export function statusTone(status) {
  if (['attended', 'completed'].includes(status)) return 'done';
  if (['late', 'absent'].includes(status)) return 'warn';
  if (['leave', 'leave_adjusted', 'leave_requested', 'excused'].includes(status)) return 'leave';
  return 'planned';
}

const SLIP_FOOTER = '此通知單僅供繳費確認用，如已繳費請忽略。';

/** In-app #439: 代收款 (books, materials...) is its own block with its own subtotal; it never joins items or the amount. */
function passThroughView(raw) {
  const rows = raw.pass_through || [];
  if (!rows.length) return null;
  return {
    unpaid_total: formatAmount(raw.pass_through_unpaid_total),
    rows: rows.map(r => ({
      title: r.title,
      category: r.category,
      amount: formatAmount(r.amount),
      paid: r.status === 'paid',
      state: r.status === 'paid' ? `已繳 ${formatDate(r.paid_on)}` : '未繳',
    })),
  };
}

/** 單價 as printed on a slip: 「NT$ 900／堂」; '' when the course has no rate of its own. */
export function unitPriceLabel(price, unit) {
  return Number(price) > 0 ? `${formatAmount(price)}／${unit === 'hour' ? '小時' : '堂'}` : '';
}

/**
 * #5379: an hourly price says nothing until you know how long a lesson is: 「每堂 2 小時」. '' unless every listed lesson is
 * equally long. No price is worked out here: discounts and amended prices are the server's, and it would contradict them.
 */
export function lessonLengthLabel(unit, sessions) {
  if (unit !== 'hour' || !sessions?.length) return '';
  const minutesOf = (t) => { const [h, m] = String(t || '').split(':').map(Number); return h * 60 + m; };
  const lengths = new Set(sessions.map((s) => minutesOf(s.end_time) - minutesOf(s.start_time)));
  const [minutes] = lengths;
  if (lengths.size !== 1 || !(minutes > 0)) return '';
  return `每堂 ${minutes % 30 ? `${minutes} 分鐘` : `${minutes / 60} 小時`}`;
}

// A shared package can have just one subject scheduled so far. Keep the image and copy in sync.
export function showSessionSubjects(doc) {
  const subjects = new Set((doc.sessions || []).map(s => s.subject).filter(Boolean));
  return subjects.size > 1 || ((doc.tone === 'receipt' || doc.shared_count === true) && subjects.size > 0);
}

/** The slip as plain text (in-app #553): what the image says, for pasting into a message. */
export function slipPlainText(doc) {
  const lines = [`${formatBrandTitle(doc.campus_name)}　${doc.title}`];
  if (doc.ref_label) lines.push(doc.ref_label); // which bill or course this is, as in the image's header
  for (const m of doc.meta || []) lines.push(`${m.label}：${m.value}`);
  for (const item of doc.items || []) {
    lines.push([item.description, item.period && item.period !== '—' ? item.period : '', item.unit_price ? `單價 ${item.unit_price}` : '', item.lesson_length, item.amount].filter(Boolean).join('　'));
  }
  if (doc.amount != null) lines.push(`${doc.amount_label}：${formatAmount(doc.amount)}`);
  if (doc.sub_amounts) lines.push(doc.sub_amounts);
  if (doc.due) lines.push(`${doc.due.label}：${doc.due.value}${doc.due.hint ? `（${doc.due.hint}）` : ''}`);
  if (doc.pass_through) {
    lines.push('代收款（非學費）');
    for (const row of doc.pass_through.rows) lines.push(`${row.title}　${row.amount}　${row.state}`);
  }
  if (doc.planning_notice) lines.push(doc.planning_notice);
  if (doc.sessions?.length) {
    lines.push(`${doc.session_title || '本期上課日期'}（共 ${doc.sessions.length} ${doc.session_count_unit || '堂'}）`);
    if (doc.unscheduled_notice) lines.push(doc.unscheduled_notice);
    // Same rule as the image: a slip for several subjects names the subject on each date.
    const showSubject = showSessionSubjects(doc);
    doc.sessions.forEach((s, i) => lines.push([`${i + 1}.`, formatSessionDate(s.date), formatTime(s), showSubject ? s.subject : '', STATUS_ZH[s.status] || s.status || '排定'].filter(Boolean).join(' ')));
  } else if (doc.unscheduled_notice) {
    lines.push(doc.unscheduled_notice);
  }
  if (doc.note) lines.push(`備註：${doc.note}`);
  if (doc.footer_note) lines.push(doc.footer_note);
  return lines.join('\n');
}

function tuitionItems(raw, items) {
  if (!raw.price_segments?.length) return items;
  const course = raw.subject || items[0]?.description || '學費';
  return raw.price_segments.map(line => ({
    priceSegment: true,
    description: `${course}・${classTypeLabel(line.class_type)}`,
    period: `${line.sessions} 堂`,
    unit_price: unitPriceLabel(line.unit_price, 'session'),
    amount: formatAmount(line.amount),
  }));
}

/** Payment slip (invoice slip-data or tuition-slip payload) → BillingDocument view model. */
export function paymentSlipView(raw) {
  // Per slip, not per page load: a tab left open overnight must not print yesterday.
  const generatedOn = new Date().toLocaleDateString('zh-TW');
  const wholeInvoiceTotal = raw.whole_invoice_total === true;
  const attendanceTitle = '出席與排課紀錄';
  if (raw.invoice_id) {
    const items = (raw.items || []).map(i => ({
      description: i.description || '—',
      period: i.period_start && i.period_end
        ? `${formatDate(i.period_start)} – ${formatDate(i.period_end)}`
        : '—',
      unit_price: unitPriceLabel(i.unit_price, i.unit_price_unit),
      // Several lines share one lesson list, so a length belongs to a line only when there is one line.
      lesson_length: raw.items.length === 1 && i.unit_price ? lessonLengthLabel(i.unit_price_unit, raw.sessions) : '',
      amount: formatAmount(i.amount),
    }));
    const showBillingMonth = wholeInvoiceTotal && raw.billing_period && items.every(item => item.period === '—');
    return {
      tone: 'invoice',
      student_name: raw.student_name,
      campus_name: raw.campus_name,
      title: '繳費通知單',
      amount_label: raw.status === 'partial' ? '尚欠金額' : (wholeInvoiceTotal ? '整張帳單應繳' : '應繳金額'),
      amount: raw.remaining,
      sub_amounts: raw.status === 'partial'
        ? `應繳總額 ${formatAmount(raw.total_amount)}・已繳 ${formatAmount(raw.paid_amount)}`
        : null,
      ref_label: `帳單編號 #${raw.invoice_id}`,
      due: raw.due_date ? { label: '繳費期限', value: formatDate(raw.due_date) } : null,
      meta: [
        { label: '學生', value: raw.student_name || '—' },
        ...(items.length === 1 && items[0].period !== '—' ? [{ label: '服務期間', value: items[0].period }] : []),
        ...(showBillingMonth ? [{ label: '帳單期別', value: raw.billing_period.replace('-', '/') }] : []),
        { label: '開立日期', value: formatDate(raw.issue_date) },
      ],
      items: tuitionItems(raw, items),
      pass_through: passThroughView(raw),
      note: raw.note,
      // Invoice payloads carry no schedule mode; count-mode ones list the whole course.
      session_title: wholeInvoiceTotal ? attendanceTitle : '上課日期',
      session_count_unit: wholeInvoiceTotal ? '筆' : '堂',
      sessions: raw.sessions || [],
      footer_note: SLIP_FOOTER,
      generated_on: generatedOn,
      filename: `繳費單_${raw.student_name}_${raw.invoice_id}.png`,
    };
  }
  const modeLabel = raw.schedule_mode === 'date' ? '月結制' : '堂數制';
  const hasCanonicalPayable = raw.payable_status === 'invoiced' && raw.payable_amount != null;
  // Only the server can confirm a stored standalone fee. Never infer it from a rate or from a shared balance.
  const contractFee = !hasCanonicalPayable && !raw.payable_invoice_id && raw.schedule_mode === 'count'
    && !isPackageMember(raw) && raw.charge_semantics === 'contract_fee' && raw.estimated_amount > 0;
  // Founder Q2: the slip shows what is really still owed (a part-paid bill shows the balance, not the bill total).
  const owedNow = hasCanonicalPayable && raw.payable_outstanding != null ? raw.payable_outstanding : null;
  const partlyPaid = owedNow != null && owedNow < raw.payable_amount;
  const displayedAmount = hasCanonicalPayable ? (owedNow ?? raw.payable_amount) : (raw.estimated_amount ?? 0);
  const servicePeriod = raw.billing_period_start && raw.billing_period_end
    ? `${formatDate(raw.billing_period_start)} – ${formatDate(raw.billing_period_end)}`
    : '—';
  const items = [{
    description: `${raw.subject}（${modeLabel}${hasCanonicalPayable || contractFee ? '' : '・估算'}）`,
    period: wholeInvoiceTotal ? servicePeriod : raw.schedule_mode === 'date' && raw.period_sessions != null
      ? (raw.period_sessions === 0 && raw.sessions?.length
          ? `本期預計 ${raw.sessions.length} 堂`
          : `本期 ${raw.period_sessions} 堂`)
      // The amount is for every lesson bought, so say that number first; 「剩餘 4 堂」 beside 8 lessons' money reads as double.
      : raw.charged_sessions > 0 && raw.remaining_sessions != null ? `共 ${raw.charged_sessions} 堂（剩 ${raw.remaining_sessions} 堂）`
      : (raw.remaining_sessions != null ? `剩餘 ${raw.remaining_sessions} 堂` : '—'),
    unit_price: unitPriceLabel(raw.unit_price, raw.unit_price_unit),
    lesson_length: raw.unit_price ? lessonLengthLabel(raw.unit_price_unit, raw.sessions) : '',
    amount: displayedAmount ? formatAmount(displayedAmount) : '—',
  }];

  const days = raw.days_until_settlement;
  return {
    tone: 'tuition',
    shared_count: raw.schedule_mode === 'count' && isPackageMember(raw),
    student_name: raw.student_name,
    campus_name: raw.campus_name,
    title: '繳費通知',
    amount_label: partlyPaid ? '尚欠金額' : wholeInvoiceTotal ? '整張帳單應繳' : hasCanonicalPayable ? '應繳費用'
      : contractFee ? '合約學費（尚無帳單）' : '預估金額（尚無帳單）',
    amount: displayedAmount,
    sub_amounts: partlyPaid ? `帳單總額 ${formatAmount(raw.payable_amount)}・已繳 ${formatAmount(raw.payable_amount - owedNow)}` : null,
    ref_label: raw.subject,
    due: raw.due_date
      ? {
          label: '繳費期限',
          value: formatDate(raw.due_date),
          hint: days != null && days < 0 ? `已逾期 ${Math.abs(days)} 天` : null,
        }
      : null,
    meta: [
      { label: '學生', value: raw.student_name || '—' },
      { label: '產生日期', value: generatedOn },
    ],
    items: tuitionItems(raw, items),
    pass_through: passThroughView(raw),
    note: raw.note,
    // Count-mode payloads list the whole course, not one billing period.
    session_title: wholeInvoiceTotal ? attendanceTitle : (raw.schedule_mode === 'date' ? '本期上課日期' : '課程明細'),
    // Course history also contains leave records that do not consume lessons.
    session_count_unit: raw.schedule_mode === 'date' && !wholeInvoiceTotal ? '堂' : '筆',
    planning_notice: paymentSlipPlanningNotice(raw),
    unscheduled_notice: paymentSlipUnscheduledNotice(raw),
    sessions: raw.sessions || [],
    footer_note: SLIP_FOOTER,
    generated_on: generatedOn,
    filename: `繳費通知_${raw.student_name}_${raw.student_class_id}.png`,
  };
}


const METHOD_ZH = { cash: '現金', transfer: '匯款', card: '信用卡', line_pay: 'LINE Pay', backfill: '現金（補建）' };
export function paymentMethodLabel(m) {
  return METHOD_ZH[m] || m || '—';
}

/** Receipt (adaptPaymentReportReceipt output) → BillingDocument view model. */
export function receiptView(receipt) {
  const snap = receipt.content_snapshot || {};
  const period = snap.study_period ? `${snap.study_period.start} – ${snap.study_period.end}` : null;
  return {
    tone: 'receipt',
    campus_name: snap.campus_name,
    title: '電子收據',
    ref_label: `收據號碼 ${receipt.receipt_number}`,
    amount_label: '已收金額',
    amount: snap.total_amount,
    sub_amounts: null,
    due: { label: '收款日期', value: snap.paid_at || '—' },
    meta: [
      { label: '學生', value: snap.student_name || '—' },
      ...(period ? [{ label: '修業期間', value: period }] : []),
      { label: '收款方式', value: paymentMethodLabel(snap.method) },
    ],
    items: (snap.items || []).map(i => ({ description: i.description, amount: formatAmount(i.amount) })),
    total: formatAmount(snap.total_amount),
    session_title: '上課日期與時間',
    // Receipt dates are Y/m/d; expected = purchased lessons not yet held.
    sessions: (snap.session_dates || []).map(s => ({
      ...s,
      date: String(s.date || '').replace(/\//g, '-'),
      status: s.expected ? 'expected' : 'attended',
    })),
    note: snap.note,
    sections: snap.refund_policy ? [{ label: '退費規定', text: snap.refund_policy }] : [],
    sign_line: true,
    footer_note: '此收據由 AllTrue 系統產生',
    generated_on: `開立 ${snap.confirmed_at || snap.paid_at || '—'}`,
    watermark: receipt.status === 'voided' ? '作廢' : null,
  };
}
