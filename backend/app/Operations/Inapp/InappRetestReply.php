<?php

namespace App\Operations\Inapp;

/** Classify public support replies without changing reporter identity or timeout rules. */
final class InappRetestReply
{
    // A direct invitation followed by a test action, or a refresh-and-retry recipe at a clause boundary.
    public const RETEST_REQUEST_PATTERN = '/(?:^|[，,。！？!?；;：:\r\n])[ \t　]*(?:(?:請[您你]?|麻煩[您你]|(?:但|也)?可以)[ \t　]*(?:先|再|協助|幫忙|親自|實際|有空時|重新登入後|(?:到|回到|在|前往)\p{Han}{1,24}(?:頁面|畫面)後?|(?:回到|在)原(?:本的)?(?:畫面|頁面)後?)*(?:重試|再試|試一次|重測|實測|重新操作一次|重新整理(?:頁面)?|更新頁面|確認(?:一次\p{Han}{1,24}是否(?:正確|正常|已修好|(?:已)?恢復正常)|(?:一次)?(?:是否(?:已)?(?:恢復正常|修好)|能否正常使用|已修好|(?=[，,。！？!?；;\s]|$))))|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次))/u';
    private const RETEST_DELIVERY_STATUS = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|我們|這個問題|問題|課表|(?:本次)?(?:更新|修正|修復|功能))[ \t　]*)*(?:(?<unfixed>(?:尚未|仍未|還沒(?:有)?|未|沒有)(?:完成)?修(?:好|復|正|完)?(?![好復正完的]))|(?<undeployed>(?:尚未|仍未|還沒(?:有)?|未|沒有)(?:上線|部署)(?!的)|(?:等(?:待|到)?|待)(?:修正|更新|修復|新?版本|新版)?(?:上線|部署)後)|(?<logged>(?<onlyLogged>僅|只(?:是)?)?已(?:經|先)?記錄)|(?<fixed>已(?:經)?(?:修好|修復|修正))(?<alsoShipped>了?(?:並(?:已)?|且(?:已)?)?(?:上線|部署))?|(?<shipped>已(?:經)?(?:上線|部署)))/u';
    private const RETEST_PROHIBITION = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|暫時|請[您你]?|麻煩[您你]|先|有空時|重新登入後|重新整理(?:頁面)?後|(?:到|回到|在|前往)\p{Han}{1,24}(?:頁面|畫面)後?)[ \t　]*)*(?:勿|別(?!的|人)|不要|不用|不必|無須|無需|禁止|不能|不可|不可以|不需要)[^，,。！？!?；;：:\r\n]{0,24}(?:重試|再試|試一次|重測|實測|再測|重新整理|更新頁面|重新操作一次|再確認|確認一次)/u';

    private const RETEST_ACTION = '(?:重試|再試(?:一次)?|試一次|重測|實測|再測(?:一次)?|重新測試|重新操作(?:一次)?|重新整理(?:頁面)?|更新頁面|再確認(?:一次)?|確認一次|測試|驗收|操作)';
    private const RETEST_STOP = '(?:暫停|暫緩|先停|停止|中止|取消|撤回|撤銷|收回|作廢)';
    // The pause must refer to the test itself. Cancelling a course or testing a cancel button is different.
    private const RETEST_WITHDRAWAL = '/(?:' . self::RETEST_STOP . '|先別|請別|請勿|不要|不用)'
        . '(?:(?:上次|先前|上回|這次|本次|剛才|剛剛|原先|原本|之前)的?)?(?:請[您你]?|再|重新|繼續|進行){0,3}' . self::RETEST_ACTION . '(?=一下|一次|邀請|要求|動作|通知|看看|了|[，,。.!！?？、；;：:\s]|$)'
        . '|' . self::RETEST_ACTION . '(?:的?(?:通知|邀請|要求|訊息|請求|指示|動作))?(?:請|暫時|先|已經|已){0,3}' . self::RETEST_STOP . '(?:了|吧|喔)?(?=[，,。.!！?？、；;：:\s]|$)/u';
    private const RETEST_OUTCOME_REFERENCE = '(?:[「『“"\'‘【《\x5b\x60]|(?:按(?:下|一下)?|點(?:擊|選)?|選擇)(?:下方的?|下列的?)?)[ \t　]*';

    /**
     * True invites a retest, false blocks it, and null leaves an earlier invitation in place.
     *
     * @param array<string, string> $outcomes
     */
    public static function state(string $reply, array $outcomes): ?bool
    {
        // Keep ordinary requests like 「請確認已修好」 and ignore mentions of the outcome buttons.
        $labels = implode('|', array_map(static fn (string $label): string => preg_quote($label, '/'), $outcomes));
        $instructions = preg_replace('/' . self::RETEST_OUTCOME_REFERENCE . '(?:' . $labels . ')/u', ' ', $reply);

        if ($instructions === null || self::hasRetestBlocker($instructions)) {
            return false;
        }

        return preg_match(self::RETEST_REQUEST_PATTERN, $instructions) === 1 ? true : null;
    }

    private static function hasRetestBlocker(string $instructions): bool
    {
        $compact = str_replace([' ', "\t", '　'], '', $instructions);
        if (preg_match(self::RETEST_PROHIBITION, $instructions) !== 0
            || preg_match(self::RETEST_WITHDRAWAL, $compact) !== 0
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
