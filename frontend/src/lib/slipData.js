// The payment slip's data, read once for every surface that shows a slip (PaymentSlipModal, 智慧登帳引導).
import { trackedFetch } from './loadingBar';
import { AMOUNT_PENDING_REASON } from './billingDocState.js';

export const recipientCount = (preview) => preview?.recipient_count ?? preview?.parent_line_bound;
export function deliveryChannels(preview) {
  const channels = preview?.delivery_channels;
  if (!channels?.telegram) return '本校 LINE';
  return [`Telegram ${channels.telegram} 位`, channels.line ? `LINE ${channels.line} 位` : ''].filter(Boolean).join('、');
}

function getToken() {
  const session = JSON.parse(localStorage.getItem('alltrue_session') || 'null');
  return session?.access_token;
}

async function read(url, fallback) {
  const resp = await trackedFetch(url, { headers: { Accept: 'application/json', Authorization: `Bearer ${getToken()}` } });
  if (!resp.ok) {
    // Founder D2: a 422 says why (e.g. 金額需核對，不能產生繳費單); show it instead of a generic error.
    const body = await resp.json().catch(() => ({}));
    throw new Error(body.message || fallback);
  }
  return resp.json();
}

/** An issued bill's slip when there is an invoice id, otherwise the contract's slip (預估, no bill yet). */
export async function loadSlipData({ invoiceId = null, studentClassId = null } = {}) {
  if (!invoiceId) return read(`/api/v1/alerts/tuition-slip/${studentClassId}`, '無法載入催繳資料');
  const body = await read(`/api/v1/invoices/${invoiceId}/slip-data`, '無法載入帳單資料');
  // Founder D2: an unpaid bill whose amount still needs checking never becomes a parent slip (no render, no share).
  if (body?.amount_pending_confirmation === true) throw new Error(AMOUNT_PENDING_REASON);
  return body;
}

/**
 * #6425: the director presses it, one slip at a time; the server writes the message and refuses what is not owed.
 * #6573: a slip with no bill yet goes out by its course, so nobody has to issue a bill first.
 */
export async function sendSlipToParents(slip, image) {
  const form = new FormData();
  form.append('image', image, 'slip.jpg');
  const count = recipientCount(slip);
  if (Number.isInteger(count) && count > 0) form.append('expected_parent_count', String(count));
  if (slip.recipient_snapshot) form.append('recipient_snapshot', slip.recipient_snapshot);
  if (slip.send_snapshot) form.append('snapshot', slip.send_snapshot); // the server refuses a slip that changed since it was drawn
  const path = slip.invoice_id ? `invoices/${slip.invoice_id}` : `alerts/tuition-slip/${slip.student_class_id}`;
  const resp = await trackedFetch(`/api/v1/${path}/send-to-parents`, {
    method: 'POST', headers: { Accept: 'application/json', Authorization: `Bearer ${getToken()}` }, body: form,
  }).catch(() => { throw Object.assign(new Error('連線中斷，無法確認傳送結果。請先核對，避免重複傳送。'), { code: 'delivery_unknown' }); });
  const body = await resp.json().catch(() => ({}));
  if (!resp.ok) {
    const refused = body?.code === 'delivery_rejected' || body?.code === 'slip_store_failed';
    if (!refused && (body?.code === 'delivery_unknown' || resp.status === 408 || resp.status >= 500)) {
      throw Object.assign(new Error('無法確認傳送結果，請先與家長核對，避免重複傳送。'), { code: 'delivery_unknown' });
    }
    throw Object.assign(new Error(body?.message || '無法確認傳送結果，請先核對。'), { code: body?.code });
  }
  return body;
}
