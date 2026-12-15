import { trackedFetch } from './loadingBar';
import { httpFailureMessage } from './humanizeApiErrorMessage';

async function requestUndo(sessionId, token, preview) {
  const url = preview ? '/api/v1/schedules/leave-cascade-preview' : '/api/v1/schedules/undo-leave-by-session';
  const body = { class_session_id: sessionId };
  if (preview) body.action = 'undo_leave';
  const failure = preview ? '無法核對這堂課，請稍後再試。' : '未收到取消結果，請重新整理後核對堂次。';
  let response, result;
  try {
    response = await trackedFetch(url, {
      method: 'POST', credentials: 'include',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}`, Accept: 'application/json' },
      body: JSON.stringify(body),
    });
    result = await response.json();
  } catch {
    throw new Error(failure);
  }
  if (!response.ok) {
    if (response.status >= 500 || (preview && result?.errors)) throw new Error(failure);
    const error = new Error(httpFailureMessage(response.status, result));
    error.canRequestReview = response.status === 422 && result?.code === 'undo_leave_blocked';
    throw error;
  }
  // An older server's ordinary leave preview must never authorize an undo.
  if (preview && (result?.action !== 'undo_leave' || result.available !== true)) throw new Error(failure);
  if (!preview && (!Array.isArray(result?.class_sessions)
    || !result.class_sessions.some(row => row?.id === Number(sessionId) && row.Status === 'scheduled'))) {
    throw new Error(failure);
  }
  return result;
}

// Only query the clicked occurrence. Recheck the owner at every async boundary before writing.
export async function undoLeaveWithPreview({ sessionId, getToken, owns, ask, label }) {
  const token = await getToken();
  if (!owns()) return;
  if (!token) throw new Error('工作階段已失效，請重新登入後再試。');
  const preview = await requestUndo(sessionId, token, true);
  if (!owns()) return;
  const effect = preview.warning === 'tail_missing'
    ? '找不到對應的順延尾堂。取消後只恢復這堂課，請再核對剩餘堂數。'
    : '這堂課將恢復為未上。若曾因請假加排尾堂，系統會一併回復。';
  const confirmed = await ask({
    title: '取消這堂課的請假？',
    message: [label, effect].filter(Boolean).join('\n'),
    confirmLabel: '確認取消請假',
  });
  if (!confirmed || !owns()) return;
  return requestUndo(sessionId, token, false);
}

export function requestLeaveReview(sessionId, message) {
  window.dispatchEvent(new CustomEvent('alltrue-open-bug-report', {
    detail: { relatedReference: `堂次ID ${sessionId}`, description: `請協助核對這堂課的請假與點名。\n${message}` },
  }));
}
