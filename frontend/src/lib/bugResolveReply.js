// GitHub #3750: a resolve reply must tell the reporter both ways to answer.
// The running backend is the authority: GET /api/v1/bugs/{id} returns
// `resolve_reply_outcomes` ({ confirm, reopen }) from
// BugReportService::RESOLVE_REPLY_OUTCOMES, and the reply template is built only
// from that payload, so a cached frontend can never prefill phrases the backend
// rejects. RESOLVE_REPLY_OUTCOMES below is only the fallback label for the
// reporter-verify buttons when an older backend omits the field.
export const RESOLVE_REPLY_OUTCOMES = Object.freeze({
  confirm: '確認已修好',
  reopen: '問題仍存在',
});

// Instruction text inside the prefilled reply. It must be replaced before the reply is sent; the backend
// refuses a resolve while the latest public reply still holds it (BugReportService::RESOLVE_REPLY_PLACEHOLDER).
export const RESOLVE_REPLY_PLACEHOLDER = '（請用一句話說明修了什麼）';

export function hasResolveReplyPlaceholder(text) {
  return String(text ?? '').includes(RESOLVE_REPLY_PLACEHOLDER);
}

function validOutcomes(outcomes) {
  return Boolean(
    outcomes
    && typeof outcomes.confirm === 'string' && outcomes.confirm !== ''
    && typeof outcomes.reopen === 'string' && outcomes.reopen !== '',
  );
}

export function resolveOutcomeLabels(serverOutcomes) {
  return validOutcomes(serverOutcomes) ? serverOutcomes : RESOLVE_REPLY_OUTCOMES;
}

export function buildResolveReplyTemplate(serverOutcomes) {
  if (!validOutcomes(serverOutcomes)) return '';
  return `已修好並上線。${RESOLVE_REPLY_PLACEHOLDER}。請重新整理後再試一次。正常請按「${serverOutcomes.confirm}」，否則請按「${serverOutcomes.reopen}」。`;
}

export function missingResolveReplyPhrases(text, serverOutcomes) {
  if (!validOutcomes(serverOutcomes)) return [];
  const body = String(text ?? '');
  return [serverOutcomes.confirm, serverOutcomes.reopen].filter((phrase) => !body.includes(phrase));
}

// Match BugReportService::asksForRetest, using the server's outcome labels.
export const RESOLVE_RETEST = /(?:^|[，,。！？!?；;：:\r\n])[ \t　]*(?:(?:請[您你]?|麻煩[您你]|(?:但|也)?可以)[ \t　]*(?:先|再|協助|幫忙|親自|實際|(?:回到|在)原(?:本的)?(?:畫面|頁面)後?)*(?:重試|再試|試一次|重測|實測|重新操作一次|重新整理(?:頁面)?|更新頁面|確認(?:是否(?:已)?(?:恢復正常|修好)|能否正常使用|已修好|(?=[，,。！？!?；;\s]|$)))|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次))/u;
const RETEST_OUTCOME_REFERENCE = /(?:[「『“"'‘【《\x5b\x60]|(?:按(?:下|一下)?|點(?:擊|選)?|選擇)(?:下方的?|下列的?)?)[ \t　]*/u;

// Return only the missing text. The editor appends it on request, never sends it.
export function resolveReplyAddition(text, outcomes) {
  if (!validOutcomes(outcomes) || !text?.trim() || hasResolveReplyPlaceholder(text)) return '';
  const missing = missingResolveReplyPhrases(text, outcomes);
  const labels = [outcomes.confirm, outcomes.reopen]
    .map((label) => label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
    .join('|');
  const instructions = text.replace(new RegExp(RETEST_OUTCOME_REFERENCE.source + '(?:' + labels + ')', 'gu'), ' ');
  const parts = [];
  if (!RESOLVE_RETEST.test(instructions)) parts.push('請再試一次。');
  if (missing.includes(outcomes.confirm)) parts.push(`正常請按「${outcomes.confirm}」。`);
  if (missing.includes(outcomes.reopen)) parts.push(`仍有問題請按「${outcomes.reopen}」。`);
  return parts.join('');
}

// Pre-fill only into an empty reply box, and only with phrases the backend sent.
export function shouldPrefillResolveReply(nextStatus, currentReply, serverOutcomes) {
  return nextStatus === 'resolved'
    && String(currentReply ?? '').trim() === ''
    && validOutcomes(serverOutcomes);
}
