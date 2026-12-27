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

// Match BugReportService::RETEST_REQUEST_PATTERN, using the server's outcome labels.
// Return only the missing text. The editor appends it on request, never sends it.
export const RESOLVE_RETEST = /(?:請|麻煩您|麻煩你).{0,100}(?:確認|重試|再試|試一次)/u;

export function resolveReplyAddition(text, outcomes) {
  if (!validOutcomes(outcomes) || !text?.trim() || hasResolveReplyPlaceholder(text)) return '';
  const missing = missingResolveReplyPhrases(text, outcomes);
  const parts = [];
  if (!RESOLVE_RETEST.test(text)) parts.push('請再試一次。');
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
