<?php

namespace App\Operations\Inapp;

/** Classify public support replies without changing reporter identity or timeout rules. */
final class InappRetestReply
{
    // A direct invitation followed by a test action, or a refresh-and-retry recipe at a clause boundary.
    public const RETEST_REQUEST_PATTERN = '/(?:^|[，,。！？!?；;：:\r\n])[ \t　]*(?:(?:請(?:[ \t　]*(?:[您你]|老師|主任|家長))?|麻煩[ \t　]*(?:[您你]|老師|主任|家長)|(?:但|也)?(?:[您你][ \t　]*(?:(?:現在|也)[ \t　]*)?)?可以)[ \t　]*(?:先|再|協助|幫忙|親自|實際|有空時|重新登入後|(?:到|回到|在|前往)\p{Han}{1,24}(?:頁面|畫面)後?|(?:回到|在)原(?:本的)?(?:畫面|頁面)後?)*(?:重試|再試|試一次|重測|實測|重新操作一次|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次)|確認(?:一次\p{Han}{1,24}是否(?:正確|正常|已修好|(?:已)?恢復正常)|(?:一次)?(?:是否(?:已)?(?:恢復正常|修好)|能否正常使用|已修好|(?=[，,。！？!?；;\s]|$))))|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次))/u';
    private const RETEST_DELIVERY_STATUS = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|我們|這個問題|問題|課表|(?:本次)?(?:更新|修正|修復|功能))[ \t　]*)*(?:(?<unfixed>(?:尚未|仍未|還沒(?:有)?|未|沒有)(?:完成)?修(?:好|復|正|完)?(?![好復正完的])|(?:這個問題|問題)[ \t　]*(?:還在|仍在|(?:仍(?:然)?|依(?:然|舊))存在)(?=[，,。！？!?；;：:\s]|$))|(?<undeployed>(?:尚未|仍未|還沒(?:有)?|未|沒有)(?:上線|部署)(?!的)|(?:等(?:待|到)?|待)(?:修正|更新|修復|新?版本|新版)?(?:上線|部署)後)|(?<logged>(?<onlyLogged>僅|只(?:是)?)?已(?:經|先)?記錄)|(?<fixed>已(?:經)?(?:修好|修復|修正))(?<alsoShipped>了?(?:並(?:已)?|且(?:已)?)?(?:上線|部署))?|(?<shipped>已(?:經)?(?:上線|部署)))/u';
    private const RETEST_REPLY_RETRACTION = '/(?:^|[，,。！？!?；;：:\r\n])(?:我們|我)?(?:剛才|剛剛)?(?:不小心)?(?:發錯|貼錯)(?:回報單|單|訊息|留言|回覆)[，,。；;：:\r\n]*(?:請(?:您|你|老師|主任|家長)?先?忽略|請勿理會)(?:(?:剛才|剛剛|上面|這則)的?(?:留言|訊息|回覆|邀請))?(?=[，,。！？!?；;：:\r\n]|$)/u';
    private const RETEST_PROHIBITION = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|暫時|請[您你]?|麻煩[您你]|先|有空時|重新登入後|重新整理(?:頁面)?後|(?:到|回到|在|前往)\p{Han}{1,24}(?:頁面|畫面)後?)[ \t　]*)*(?:勿|別(?!的|人)|不要|不用|不必|無須|無需|禁止|不能|不可|不可以|不需要)[^，,。！？!?；;：:\r\n]{0,24}(?:重試|再試|試一次|重測|實測|再測|重新整理|更新頁面|重新操作一次|再確認|確認一次)/u';

    // A hold cancels an earlier invitation even without a new test verb or a sentence-ending action.
    // Keep a test account/data reference and a completed notification distinct from that hold.
    private const RETEST_PAUSED = '/(?:請勿|先別|請別|先不|不要|不用|不必|不需(?:要)?|無須|無需|禁止|不能|不可(?:以)?|暫停|暫緩|停止|中止)(?:再|先|繼續|急著|急於|執行|進行|嘗試|開始|做|任何|重新|立即|直接|自行|協助){0,4}(?:測試(?!帳[戶號]|資料|環境|課程|用戶|模式|人員|版)|驗收|重試|重測|再試|實測|再測|重新整理)/u';
    private const RETEST_WAIT = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)(?:目前|現在|暫時|請[您你]?|麻煩[您你]?|先|還要|需要|要|在)*(?:等(?:候|待|到)?|(?:收到|接到)(?=[^，,。！？!?；;：:\r\n]{0,16}(?:前|後|再|才)))(?:我(?:們)?|這邊|客服|主任|系統|團隊|校方)?的?(?:進一步|另行|正式|重新|上線|修復|更新)*(?:通知|回覆|消息|確認)(?=前|後|之[前後]|再|才|以[前後]|一下|喔|哦|[，,。.!！?？、；;：:\s]|$)/u';

    private const RETEST_ACTION = '(?:重試|再試(?:一次)?|試一次|重測|實測|再測(?:一次)?|重新測試|重新操作(?:一次)?|重新整理(?:頁面)?|更新頁面|再確認(?:一次)?|確認一次|測試|驗收|操作)';
    private const RETEST_STOP = '(?:暫停|暫緩|先停|停止|中止|取消|撤回|撤銷|收回|作廢)';
    // The pause must refer to the test itself. Cancelling a course or testing a cancel button is different.
    private const RETEST_WITHDRAWAL = '/(?:' . self::RETEST_STOP . '|先別|請別|請勿|不要|不用)'
        . '(?:(?:上次|先前|上回|這次|本次|剛才|剛剛|原先|原本|之前)的?)?(?:請[您你]?|再|重新|繼續|進行){0,3}' . self::RETEST_ACTION . '(?=一下|一次|邀請|要求|動作|通知|看看|了|[，,。.!！?？、；;：:\s]|$)'
        . '|' . self::RETEST_ACTION . '(?:的?(?:通知|邀請|要求|訊息|請求|指示|動作))?(?:請|暫時|先|已經|已){0,3}' . self::RETEST_STOP . '(?:了|吧|喔)?(?=[，,。.!！?？、；;：:\s]|$)/u';
    private const RETEST_OUTCOME_CONTROL = '(?:按(?:下|一下)?|點(?:擊|選)?|選擇)(?:下方的?|下列的?)?';
    private const RETEST_OUTCOME_QUOTE = '[「『“"\'‘【《\x5b\x60]';
    private const RETEST_OUTCOME_REFERENCE = '(?:' . self::RETEST_OUTCOME_QUOTE . '|' . self::RETEST_OUTCOME_CONTROL . ')[ \t　]*';

    /**
     * Only a direct invitation is actionable. An unknown message is never consent to continue a timeout.
     *
     * @param array{confirm: string, reopen: string} $outcomes
     */
    public static function invites(string $reply, array $outcomes): bool
    {
        // Keep ordinary requests like 「請確認已修好」 and ignore mentions of the outcome buttons.
        $labels = array_map(static fn (string $label): string => preg_quote($label, '/'), $outcomes);
        // A refresh followed by an instruction to confirm is an explicit check.
        $refreshAndConfirm = '/((?:重新整理(?:頁面)?|更新頁面)後)[ \t　]*' . self::RETEST_OUTCOME_CONTROL
            . '[ \t　]*' . self::RETEST_OUTCOME_QUOTE . '?[ \t　]*' . $labels['confirm']
            . '(?=[」』”"\'’】》\x5d\x60，,。！？!?；;：:\s]|$)/u';
        $instructions = preg_replace(
            [$refreshAndConfirm, '/' . self::RETEST_OUTCOME_REFERENCE . '(?:' . implode('|', $labels) . ')/u'],
            ['$1確認', ' '],
            $reply,
        );

        if ($instructions === null || self::hasRetestBlocker($instructions)) {
            return false;
        }

        return preg_match(self::RETEST_REQUEST_PATTERN, $instructions) === 1;
    }

    private static function hasRetestBlocker(string $instructions): bool
    {
        $compact = str_replace([' ', "\t", '　'], '', $instructions);
        if (preg_match(self::RETEST_PROHIBITION, $instructions) !== 0
            || preg_match(self::RETEST_PAUSED, $compact) !== 0
            || preg_match(self::RETEST_WAIT, $compact) !== 0
            || preg_match(self::RETEST_WITHDRAWAL, $compact) !== 0
            || preg_match(self::RETEST_REPLY_RETRACTION, $compact) !== 0
            || preg_match_all(self::RETEST_DELIVERY_STATUS, $instructions, $statuses, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            return true;
        }

        // Follow the latest statement about each stage. A repair can be complete before it ships.
        $fixPending = $deployPending = $loggedOnly = $deliveryMentioned = false;
        foreach ($statuses as $status) {
            $fixed = $status['fixed'] !== null;
            $shipped = $status['shipped'] !== null || $status['alsoShipped'] !== null;
            $fixPending = $status['unfixed'] !== null || ($fixPending && !$fixed);
            $deployPending = $status['undeployed'] !== null || ($deployPending && !$shipped);
            $deliveryMentioned = $deliveryMentioned || $fixed || $shipped;
            $loggedOnly = $status['onlyLogged'] !== null
                || ($status['logged'] !== null && !$deliveryMentioned)
                || ($loggedOnly && !$fixed && !$shipped);
        }

        return $fixPending || $deployPending || $loggedOnly;
    }
}
