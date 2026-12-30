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
export const RESOLVE_RETEST = /(?:^|[，,。！？!?；;：:\r\n])[ \t　]*(?:(?:麻煩|請(?![教找問讓叫代轉託請邀洽跟幫助傳告回等候待別勿免先不非無])\p{Script=Han}老師|請重新整理頁面)再試一次|請再試一次匯出功能|(?:請(?:[ \t　]*(?:[您你]|老師|主任|家長))?|麻煩[ \t　]*(?:[您你]|老師|主任|家長)|(?:但|也)?(?:[您你][ \t　]*(?:(?:現在|也)[ \t　]*)?)?可以)[ \t　]*(?:先|再|協助|幫忙|親自|實際|有空時|下次用到時|重新登入後|(?:到|回到|在|前往)\p{Script=Han}{1,24}(?:頁面|畫面)後?|(?:回到|在)原(?:本的)?(?:畫面|頁面)後?)*(?:重試|再試|試一次|重測|實測|重新操作一次|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次)|確認(?:(?:一次)?\p{Script=Han}{1,24}是否(?:正確|正常|已修好|(?:已)?恢復正常)|(?:一次)?(?:是否(?:已)?(?:恢復正常|正常|修好)|能否正常使用|已修好|(?=[，,。！？!?；;\s]|$))))|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次))/u;
const RETEST_DELIVERY_STATUS = /(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|我們|這個問題|問題|課表|(?:本次)?(?:更新|修正|修復|功能))[ \t　]*)*(?:(?<unfixed>(?:尚未|仍(?:然)?未|還沒(?:有)?|未|沒有)(?:完成)?(?:修(?:好|復|正|完)?(?![好復正完的])|解決)|(?:仍(?:然)?|還是)?無法(?:正常)?(?:使用|操作)|(?:這個問題|問題)[ \t　]*(?:還在|仍在|(?:仍(?:然)?|依(?:然|舊))存在)(?=[，,。！？!?；;：:\s]|$))|(?<undeployed>(?:尚未|仍未|還沒(?:有)?|未|沒有)(?:上線|部署)(?!的)|(?:等(?:待|到)?|待)(?:修正|更新|修復|新?版本|新版)?(?:上線|部署)後)|(?<logged>(?<onlyLogged>僅|只(?:是)?)?已(?:經|先)?記錄)|(?<fixed>已(?:經)?(?:修好|修復|修正))(?<alsoShipped>了?(?:並(?:已)?|且(?:已)?)?(?:上線|部署))?|(?<shipped>已(?:經)?(?:上線|部署)))/gu;
const RETEST_REPLY_RETRACTION = /(?:^|[，,。！？!?；;：:\r\n])(?:我們|我)?(?:剛才|剛剛)?(?:不小心)?(?:發錯|貼錯)(?:回報單|單|訊息|留言|回覆)[，,。；;：:\r\n]*(?:請(?:您|你|\p{Script=Han}?老師|主任|家長)?先?忽略|請勿理會)(?:(?:剛才|剛剛|上面|這則)的?(?:留言|訊息|回覆|邀請))?(?=[，,。！？!?；;：:\r\n]|$)/u;
const RETEST_PROHIBITION = /(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|暫時|請(?:[您你]|\p{Script=Han}?老師)?|麻煩[您你]|先|有空時|重新登入後|重新整理(?:頁面)?後|(?:到|回到|在|前往)\p{Script=Han}{1,24}(?:頁面|畫面)後?)[ \t　]*)*(?:勿|別(?!的|人)|不要|不用|不必|無須|無需|禁止|不能|不可|不可以|不需要)[^，,。！？!?；;：:\r\n]{0,24}(?:重試|再試|試一次|重測|實測|再測|重新整理|更新頁面|重新操作一次|再確認|確認一次|確認(?=\p{Script=Han}{0,24}是否))/u;
// A hold cancels an earlier invitation even without a new test verb or a sentence-ending action.
// Keep a test account/data reference and a completed notification distinct from that hold.
const RETEST_PAUSED = /(?:請勿|先別|請別|先不|不要|不用|不必|不需(?:要)?|無須|無需|禁止|不能|不可(?:以)?|暫停|暫緩|停止|中止)(?:再|先|繼續|急著|急於|執行|進行|嘗試|開始|做|任何|重新|立即|直接|自行|協助){0,4}(?:測試(?!帳[戶號]|資料|環境|課程|用戶|模式|人員|版)|驗收|重試|重測|再試|實測|再測|重新整理)/u;
const RETEST_WAIT = /(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)(?:目前|現在|暫時|請(?:[您你]|\p{Script=Han}?老師)?|麻煩[您你]?|先|還要|需要|要|在)*(?:等(?:候|待|到)?|(?:收到|接到)(?=[^，,。！？!?；;：:\r\n]{0,16}(?:前|後|再|才)))\p{Script=Han}{0,24}?(?:通知|回覆|消息|確認)(?=前|後|之[前後]|再|才|以[前後]|一下|喔|哦|[，,。.!！?？、；;：:\s]|$)/u;

const RETEST_ACTION = /(?:重試|再試(?:一次)?|試一次|重測|實測|再測(?:一次)?|重新測試|重新操作(?:一次)?|重新整理(?:頁面)?|更新頁面|再確認(?:一次)?|確認一次|測試|驗收|操作)/u;
const RETEST_STOP = /(?:暫停|暫緩|先停|停止|中止|取消|撤回|撤銷|收回|作廢)/u;
// The pause must refer to the test itself. Cancelling a course or testing a cancel button is different.
const RETEST_WITHDRAWAL = new RegExp(
  '(?:' + RETEST_STOP.source + '|先別|請別|請勿|不要|不用)'
    + /(?:(?:上次|先前|上回|這次|本次|剛才|剛剛|原先|原本|之前)的?)?(?:請(?:[您你]|\p{Script=Han}?老師)?|再|重新|繼續|進行){0,3}/u.source + RETEST_ACTION.source
    + /(?=一下|一次|邀請|要求|動作|通知|看看|了|[，,。.!！?？、；;：:\s]|$)/u.source
    + '|' + RETEST_ACTION.source + /(?:的?(?:通知|邀請|要求|訊息|請求|指示|動作))?(?:請|暫時|先|已經|已){0,3}/u.source + RETEST_STOP.source + /(?:了|吧|喔)?(?=[，,。.!！?？、；;：:\s]|$)/u.source,
  'u',
);
const RETEST_OUTCOME_CONTROL = /(?:按(?:下|一下)?|點(?:擊|選)?|選擇)(?:下方的?|下列的?)?/u;
const RETEST_OUTCOME_QUOTE = /[「『“"'‘【《\x5b\x60]/u;
const RETEST_OUTCOME_REFERENCE = '(?:' + RETEST_OUTCOME_CONTROL.source + '[ \t　]*' + RETEST_OUTCOME_QUOTE.source + '?|' + RETEST_OUTCOME_QUOTE.source + ')[ \t　]*';
const RETEST_END_QUOTE = /[ \t　]*[」』”"'’】》\x5d\x60]?/u;

function escapedOutcomes(outcomes) {
  return [outcomes.confirm, outcomes.reopen]
    .map((label) => label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
}

function withoutOutcomeReferences(text, outcomes) {
  const [confirm, reopen] = escapedOutcomes(outcomes);
  // Preserve an explicit confirmation step linked directly to the refresh.
  const refreshAndConfirm = new RegExp(
    /((?:重新整理(?:頁面)?|更新頁面)後)[ \t　]*/u.source + RETEST_OUTCOME_CONTROL.source
      + '[ \t　]*' + RETEST_OUTCOME_QUOTE.source + '?[ \t　]*' + confirm
      + RETEST_END_QUOTE.source + /(?=[，,。！？!?；;：:\s]|$)/u.source,
    'gu',
  );
  const reference = new RegExp(RETEST_OUTCOME_REFERENCE + '(' + confirm + '|' + reopen + ')' + RETEST_END_QUOTE.source, 'gu');
  return text.replace(refreshAndConfirm, '$1確認')
    .replace(reference, (_, label) => label === outcomes.confirm ? '〈確認〉' : '〈重開〉');
}

// Parse from the FIRST invitation. Only an action ending, outcome instructions,
// approved follow-up text (including M5) and a final issue link may follow.
const RETEST_ACTION_END = /^(?:一次)?(?:了|看看|一下|取消課程|並確認(?:是否修好|畫面)|（手機也可以）)?$/u;
const RETEST_CHOICE = /^(?:若|如(?:果)?)?(?:結果)?(?:(?:正常時?|沒問題)請?〈確認〉|(?:還是?不對|(?:仍|還)?有(?:問題|狀況))請?〈重開〉|(?:否則)?請?〈(?:確認|重開)〉)(?:並簡述|或〈(?:確認|重開)〉讓我們知道結果)?$/u;
const RETEST_FOLLOWUP = /^(?:麻煩您回到「Bug回報」頁面|如果還有(?:問題|狀況)|直接在這裡回覆我們(?:就好)?|若仍不符請補充|謝謝您?|感謝您的回報|我們會再追|(?:應該)?就能(?:看到|查到)(?:(?:1[0-2]|[1-9]|十[一二]?|[一二三四五六七八九])月(?:份)?的?)?(?:帳單|課表|堂數|點名紀錄)了?)$/u;

const RETEST_ISSUE_LINK = /(?:(?:追蹤|詳情)[：:])?https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/issues\/[0-9]+[。.]?$/u;
const compactReply = text => text.replace(/[ \t　]/gu, '');

function hasKnownEnding(tail, outcomes) {
  const [ending, ...clauses] = compactReply(tail)
    .replace(RETEST_ISSUE_LINK, '')
    .replace(/[。；](?:剛剛|剛才)?(?:發錯|貼錯)訊息[，,]請忽略(?:帳務|繳費|課程)通知。/u, '。')
    .split(/[，,。！？!?；;：:\r\n]+/u);
  return RETEST_ACTION_END.test(ending) && clauses.every(clause =>
    clause === '' || clause === outcomes.confirm || clause === outcomes.reopen
    || RETEST_CHOICE.test(clause) || RETEST_FOLLOWUP.test(clause));
}

function hasRetestBlocker(instructions) {
  const compact = compactReply(instructions);
  if (RETEST_PROHIBITION.test(instructions)
    || RETEST_PAUSED.test(compact)
    || RETEST_WAIT.test(compact)
    || RETEST_WITHDRAWAL.test(compact)
    || RETEST_REPLY_RETRACTION.test(compact)) return true;

  // Follow the latest statement about each stage. A repair can be complete before it ships.
  let fixPending = false;
  let deployPending = false;
  let loggedOnly = false;
  let deliveryMentioned = false;
  for (const { groups } of compact.matchAll(RETEST_DELIVERY_STATUS)) {
    const fixed = groups.fixed !== undefined;
    const shipped = groups.shipped !== undefined || groups.alsoShipped !== undefined;
    fixPending = groups.unfixed !== undefined || (fixPending && !fixed);
    deployPending = groups.undeployed !== undefined || (deployPending && !shipped);
    deliveryMentioned = deliveryMentioned || fixed || shipped;
    loggedOnly = groups.onlyLogged !== undefined
      || (groups.logged !== undefined && !deliveryMentioned)
      || (loggedOnly && !fixed && !shipped);
  }
  return fixPending || deployPending || loggedOnly;
}

// The editor before 916fbf30 separated the conditions and controls with commas.
// Check the complete original pair before the generic parser splits clauses.
const LEGACY_RETEST_START = /^已修好並上線[：:](?:(?:已)?(?:修正|修復|更新|調整|更正)了?(?:課表|排課|課程|點名|出缺勤|請假|補課|代課|登入|通知|教材|評量|報表)(?:顯示|時間|日期|畫面|設定|排序|紀錄)?(?:問題|錯誤|異常)?|(?:排課|課程|請假|補課|代課)(?:時間|日期|堂數)(?:不對|有誤|錯誤|異常))。請重新整理頁面後確認/u;

function matchesLegacyTemplate(text, outcomes) {
  const prefix = LEGACY_RETEST_START.exec(text);
  if (!prefix) return false;
  const [confirm, reopen] = escapedOutcomes(outcomes);
  const pair = new RegExp('^[；;]若已正常[，,]請按「' + confirm + '」[；;]若仍有問題[，,]請按「'
    + reopen + /」並簡述[，,]我們會再追。(?:\r?\n\r?\n詳情：https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/issues\/[1-9][0-9]*)?$/u.source, 'u');
  return pair.test(text.slice(prefix[0].length)) && !hasRetestBlocker(text);
}

// A draft must already invite the reporter to retry. Unknown wording is never an invitation.
export function isRetestInvitation(text, outcomes) {
  const labels = resolveOutcomeLabels(outcomes);
  const body = String(text ?? '');
  if (body.includes('若已正常') || (/^已修好並上線[：:]/u.test(body) && body.includes('請重新整理頁面後確認'))) {
    return validOutcomes(outcomes) && matchesLegacyTemplate(body, labels);
  }
  const instructions = withoutOutcomeReferences(body, labels);
  const invite = RESOLVE_RETEST.exec(instructions);
  return invite !== null && hasKnownEnding(instructions.slice(invite.index + invite[0].length), labels)
    && !hasRetestBlocker(instructions);
}

// Return only the missing text. The editor inserts it on request, never sends it.
export function resolveReplyAddition(text, outcomes) {
  if (!validOutcomes(outcomes) || !text?.trim() || hasResolveReplyPlaceholder(text)) return '';
  // Offer only an exact missing suffix. A partially edited instruction is not a safe prefix.
  const legacy = LEGACY_RETEST_START.exec(text);
  if (legacy) {
    const first = `；若已正常，請按「${outcomes.confirm}」`;
    const last = `；若仍有問題，請按「${outcomes.reopen}」並簡述，我們會再追。`;
    const addition = text === legacy[0] ? first + last : text === legacy[0] + first ? last : '';
    return addition && matchesLegacyTemplate(text + addition, outcomes) ? addition : '';
  }
  if (!isRetestInvitation(text, outcomes)) return '';
  const missing = missingResolveReplyPhrases(text, outcomes);
  const parts = [];
  if (missing.includes(outcomes.confirm)) parts.push(`正常請按「${outcomes.confirm}」。`);
  if (missing.includes(outcomes.reopen)) parts.push(`仍有問題請按「${outcomes.reopen}」。`);
  return parts.join('');
}

export function insertResolveReplyAddition(text, addition) {
  if (!addition) return text;
  if (LEGACY_RETEST_START.test(text)) return text + addition;
  const issue = RETEST_ISSUE_LINK.exec(compactReply(text));
  const newline = text.includes('\r\n') ? '\r\n' : '\n';
  if (!issue) return text + newline + addition;

  // Locate the compact suffix in the original draft without rewriting its spacing or punctuation.
  let start = text.length;
  for (let i = issue[0].length - 1; i >= 0; i--) start = text.lastIndexOf(issue[0][i], start - 1);
  const body = text.slice(0, start).trimEnd();
  const footer = text.slice(body.length);
  return body + newline + addition + (/^[ \t　]*[\r\n]/u.test(footer) ? '' : newline) + footer;
}

// Pre-fill only into an empty reply box, and only with phrases the backend sent.
export function shouldPrefillResolveReply(nextStatus, currentReply, serverOutcomes) {
  return nextStatus === 'resolved'
    && String(currentReply ?? '').trim() === ''
    && validOutcomes(serverOutcomes);
}
