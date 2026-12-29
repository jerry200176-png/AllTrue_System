import { ENDED_PENDING_LABEL } from './courseMoneyState.js';
import { authedFetch, getAccessToken } from './authedFetch';

/**
 * #6779 row 5: one subject of a shared plan cannot be ended alone, so the end action ends the whole plan through the
 * existing POST /course-packages/{id}/close. The server decides everything: this previews, shows its reasons or asks once,
 * then sends the preview token back. A mistaken end is offered the existing audited undo right away.
 * `owns` turns false once the page, ledger or login that asked is gone: nothing more is sent, and a late reply stays silent.
 * Resolves true only when the plan was ended and not undone. Messages carry their own question, so window.confirm works too.
 */
export async function closeCoursePackage({
  packageId,
  courseId,
  studentName,
  reloadCourses,
  onReport,
  onClosed,
  owns = () => true,
  confirmImpl = globalThis.confirm,
  alertImpl: showAlert = globalThis.alert,
}) {
  const alertImpl = (message) => { if (owns()) showAlert(message); };
  const base = `/api/v1/course-packages/${Number(packageId)}/close`;
  const post = async (url, body) => {
    const token = await getAccessToken();
    if (!owns()) throw new Error('畫面已切換，沒有送出。'); // after the token wait, right before the request
    if (!token) throw new Error('請重新登入');
    const res = await authedFetch(url, {
      method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body),
    }, token).catch(() => null);
    const json = await res?.json().catch(() => null);
    if (res?.status === 403) throw new Error('只有這個分校的主任可以結束共用方案。');
    // No reply, a reply cut off halfway, or a server / gateway error: a write may still have been committed.
    if (!res || res.status >= 500 || (res.ok && !json)) throw Object.assign(new Error(json?.message || '連線中斷，請稍後再試'), { noAnswer: true });
    if (!res.ok && !json?.refusals?.length) throw new Error(json?.message || `操作失敗（${res.status}）`);
    return json;
  };
  const refused = async (refusals) => {
    const reasons = refusals.map((r) => `・${r.message}`).join('\n');
    if (refusals.some((r) => r.code === 'already_closed')) { alertImpl(reasons); return; }
    if (await confirmImpl(`這個共用方案還不能結束：\n${reasons}\n\n沒有變更任何資料。處理不了的話，要回報給總部嗎？`,
      { title: '還不能結束整個方案', confirmLabel: '回報給總部', cancelLabel: '先不用' })) onReport();
  };

  const reload = () => Promise.resolve().then(reloadCourses).then((r) => r?.ok !== false, () => false);
  let closed;
  let sending = false;
  try {
    const preview = await post(base, { dry_run: true });
    if (!preview.eligible) { await refused(preview.refusals); return false; }
    const ending = preview.members.filter((m) => m.will_change);
    const unpaid = ending.some((m) => m.after.closed_reason === 'settled_pending')
      ? `\n\n目前尚未完成繳費；結束後會標記「${ENDED_PENDING_LABEL}」，不會視為已收。` : '';
    if (!await confirmImpl(
      `確定要結束「${studentName || '學生'}」的整個共用方案嗎？方案共 ${preview.members.length} 門課會一起結束，買的 ${preview.package.before.purchased_sessions} 堂都已用完。${unpaid}\n\n上課紀錄與帳款都不變。`,
      { title: '結束整個方案？', confirmLabel: '結束整個方案', danger: true },
    )) return false;
    sending = true;
    closed = await post(base, { dry_run: false, preview_token: preview.preview_token });
    if (!closed.eligible) { await refused(closed.refusals); return false; }
  } catch (error) {
    if (sending && error?.noAnswer) { // the server may have committed: never claim it did not
      alertImpl('連線中斷，無法確認方案是否已結束。列表會重新整理，請再確認一次。');
      await reload();
      return false;
    }
    alertImpl(`沒有結束方案：${error?.message || '請稍後再試'}`);
    return false;
  }

  let ended = true;
  sending = false;
  if (await confirmImpl('整個共用方案已結束。按錯了嗎？現在可以復原。', { title: '方案已結束', confirmLabel: '復原', cancelLabel: '完成' })) {
    try {
      const body = { correlation_id: closed.correlation_id, reason: '按錯，立即復原' };
      const preview = await post(`${base}/undo`, { ...body, dry_run: true });
      sending = preview.eligible;
      const undone = preview.eligible
        ? await post(`${base}/undo`, { ...body, dry_run: false, preview_token: preview.preview_token }) : preview;
      if (undone.eligible) ended = false;
      alertImpl(undone.eligible ? '已復原，方案和課程回到結束前的狀態。' : `無法復原：\n${undone.refusals.map((r) => `・${r.message}`).join('\n')}`);
    } catch (error) {
      const unclear = sending && error?.noAnswer;
      if (unclear) ended = false;
      alertImpl(unclear ? '連線中斷，無法確認是否已復原。列表會重新整理，請再確認一次。' : `無法復原：${error?.message || '請稍後再試'}`);
    }
  }
  if (ended) {
    const own = closed.members?.find((m) => Number(m.student_class_id) === Number(courseId));
    onClosed?.({ pendingReconciliation: own?.after?.closed_reason === 'settled_pending' });
  }
  // Committed either way; a failed refresh must not read as a failed end.
  if (!await reload()) alertImpl('資料已更新，但列表重新整理失敗，請重新整理頁面');
  return ended;
}
