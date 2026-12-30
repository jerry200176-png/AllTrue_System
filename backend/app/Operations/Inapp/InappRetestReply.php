<?php

namespace App\Operations\Inapp;

/** Classify public support replies without changing reporter identity or timeout rules. */
final class InappRetestReply
{
    // A direct invitation followed by a test action, or a refresh-and-retry recipe at a clause boundary.
    public const RETEST_REQUEST_PATTERN = '/(?:^|[，,。！？!?；;：:\r\n])[ \t　]*(?:(?:麻煩|請(?![教找問讓叫代轉託請邀洽跟幫助傳告回等候待別勿免先不非無])\p{Han}老師|請重新整理頁面)再試一次|請再試一次匯出功能|(?:請(?:[ \t　]*(?:[您你]|老師|主任|家長))?|麻煩[ \t　]*(?:[您你]|老師|主任|家長)|(?:但|也)?(?:[您你][ \t　]*(?:(?:現在|也)[ \t　]*)?)?可以)[ \t　]*(?:先|再|協助|幫忙|親自|實際|有空時|下次用到時|重新登入後|(?:到|回到|在|前往)\p{Han}{1,24}(?:頁面|畫面)後?|(?:回到|在)原(?:本的)?(?:畫面|頁面)後?)*(?:重試|再試|試一次|重測|實測|重新操作一次|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次)|確認(?:(?:一次)?\p{Han}{1,24}是否(?:正確|正常|已修好|(?:已)?恢復正常)|(?:一次)?(?:是否(?:已)?(?:恢復正常|正常|修好)|能否正常使用|已修好|(?=[，,。！？!?；;\s]|$))))|(?:重新整理(?:頁面)?|更新頁面)後(?:確認|重試|再試|試一次))/u';
    private const RETEST_DELIVERY_STATUS = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|我們|這個問題|問題|課表|(?:本次)?(?:更新|修正|修復|功能))[ \t　]*)*(?:(?<unfixed>(?:尚未|仍(?:然)?未|還沒(?:有)?|未|沒有)(?:完成)?(?:修(?:好|復|正|完)?(?![好復正完的])|解決)|(?:仍(?:然)?|還是)?無法(?:正常)?(?:使用|操作)|(?:這個問題|問題)[ \t　]*(?:還在|仍在|(?:仍(?:然)?|依(?:然|舊))存在)(?=[，,。！？!?；;：:\s]|$))|(?<undeployed>(?:尚未|仍未|還沒(?:有)?|未|沒有)(?:上線|部署)(?!的)|(?:等(?:待|到)?|待)(?:修正|更新|修復|新?版本|新版)?(?:上線|部署)後)|(?<logged>(?<onlyLogged>僅|只(?:是)?)?已(?:經|先)?記錄)|(?<fixed>已(?:經)?(?:修好|修復|修正))(?<alsoShipped>了?(?:並(?:已)?|且(?:已)?)?(?:上線|部署))?|(?<shipped>已(?:經)?(?:上線|部署)))/u';
    private const RETEST_REPLY_RETRACTION = '/(?:^|[，,。！？!?；;：:\r\n])(?:我們|我)?(?:剛才|剛剛)?(?:不小心)?(?:發錯|貼錯)(?:回報單|單|訊息|留言|回覆)[，,。；;：:\r\n]*(?:請(?:您|你|\p{Han}?老師|主任|家長)?先?忽略|請勿理會)(?:(?:剛才|剛剛|上面|這則)的?(?:留言|訊息|回覆|邀請))?(?=[，,。！？!?；;：:\r\n]|$)/u';
    private const RETEST_PROHIBITION = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)[ \t　]*(?:(?:目前|現在|暫時|請(?:[您你]|\p{Han}?老師)?|麻煩[您你]|先|有空時|重新登入後|重新整理(?:頁面)?後|(?:到|回到|在|前往)\p{Han}{1,24}(?:頁面|畫面)後?)[ \t　]*)*(?:勿|別(?!的|人)|不要|不用|不必|無須|無需|禁止|不能|不可|不可以|不需要)[^，,。！？!?；;：:\r\n]{0,24}(?:重試|再試|試一次|重測|實測|再測|重新整理|更新頁面|重新操作一次|再確認|確認一次|確認(?=\p{Han}{0,24}是否))/u';

    // A hold cancels an earlier invitation even without a new test verb or a sentence-ending action.
    // Keep a test account/data reference and a completed notification distinct from that hold.
    private const RETEST_PAUSED = '/(?:請勿|先別|請別|先不|不要|不用|不必|不需(?:要)?|無須|無需|禁止|不能|不可(?:以)?|暫停|暫緩|停止|中止)(?:再|先|繼續|急著|急於|執行|進行|嘗試|開始|做|任何|重新|立即|直接|自行|協助){0,4}(?:測試(?!帳[戶號]|資料|環境|課程|用戶|模式|人員|版)|驗收|重試|重測|再試|實測|再測|重新整理)/u';
    private const RETEST_WAIT = '/(?:^|[，,。！？!?；;：:\r\n]|但(?:是)?|不過)(?:目前|現在|暫時|請(?:[您你]|\p{Han}?老師)?|麻煩[您你]?|先|還要|需要|要|在)*(?:等(?:候|待|到)?|(?:收到|接到)(?=[^，,。！？!?；;：:\r\n]{0,16}(?:前|後|再|才)))\p{Han}{0,24}?(?:通知|回覆|消息|確認)(?=前|後|之[前後]|再|才|以[前後]|一下|喔|哦|[，,。.!！?？、；;：:\s]|$)/u';

    private const RETEST_ACTION = '(?:重試|再試(?:一次)?|試一次|重測|實測|再測(?:一次)?|重新測試|重新操作(?:一次)?|重新整理(?:頁面)?|更新頁面|再確認(?:一次)?|確認一次|測試|驗收|操作)';
    private const RETEST_STOP = '(?:暫停|暫緩|先停|停止|中止|取消|撤回|撤銷|收回|作廢)';
    // The pause must refer to the test itself. Cancelling a course or testing a cancel button is different.
    private const RETEST_WITHDRAWAL = '/(?:' . self::RETEST_STOP . '|先別|請別|請勿|不要|不用)'
        . '(?:(?:上次|先前|上回|這次|本次|剛才|剛剛|原先|原本|之前)的?)?(?:請(?:[您你]|\p{Han}?老師)?|再|重新|繼續|進行){0,3}' . self::RETEST_ACTION . '(?=一下|一次|邀請|要求|動作|通知|看看|了|[，,。.!！?？、；;：:\s]|$)'
        . '|' . self::RETEST_ACTION . '(?:的?(?:通知|邀請|要求|訊息|請求|指示|動作))?(?:請|暫時|先|已經|已){0,3}' . self::RETEST_STOP . '(?:了|吧|喔)?(?=[，,。.!！?？、；;：:\s]|$)/u';
    private const RETEST_OUTCOME_CONTROL = '(?:按(?:下|一下)?|點(?:擊|選)?|選擇)(?:下方的?|下列的?)?';
    private const RETEST_OUTCOME_QUOTE = '[「『“"\'‘【《\x5b\x60]';
    private const RETEST_OUTCOME_REFERENCE = '(?:' . self::RETEST_OUTCOME_CONTROL . '[ \t　]*' . self::RETEST_OUTCOME_QUOTE . '?|' . self::RETEST_OUTCOME_QUOTE . ')[ \t　]*';
    private const RETEST_END_QUOTE = '[ \t　]*[」』”"\'’】》\x5d\x60]?';
    private const RETEST_ACTION_END = '/^(?:一次)?(?:了|看看|一下|取消課程|並確認(?:是否修好|畫面)|（手機也可以）)?$/u';
    private const RETEST_CHOICE = '/^(?:若|如(?:果)?)?(?:結果)?(?:(?:正常時?|沒問題)請?〈確認〉|(?:還是?不對|(?:仍|還)?有(?:問題|狀況))請?〈重開〉|(?:否則)?請?〈(?:確認|重開)〉)(?:並簡述|或〈(?:確認|重開)〉讓我們知道結果)?$/u';
    private const RETEST_FOLLOWUP = '/^(?:麻煩您回到「Bug回報」頁面|如果還有(?:問題|狀況)|直接在這裡回覆我們(?:就好)?|若仍不符請補充|謝謝您?|感謝您的回報|我們會再追|(?:應該)?就能(?:看到|查到)(?:(?:1[0-2]|[1-9]|十[一二]?|[一二三四五六七八九])月(?:份)?的?)?(?:帳單|課表|堂數|點名紀錄)了?)$/u';

    // Before 916fbf30 the editor separated each condition from its button with a comma.
    // Keep the complete pair together and require a positive fix summary. Unknown prose
    // and truncated templates must not fall through to the generic refresh action.
    private const LEGACY_RETEST_START = '/^已修好並上線[：:](?:(?:已)?(?:修正|修復|更新|調整|更正)了?(?:課表|排課|課程|點名|出缺勤|請假|補課|代課|登入|通知|教材|評量|報表)(?:顯示|時間|日期|畫面|設定|排序|紀錄)?(?:問題|錯誤|異常)?|(?:排課|課程|請假|補課|代課)(?:時間|日期|堂數)(?:不對|有誤|錯誤|異常))。請重新整理頁面後確認/u';

    public static function usesLegacyFormat(string $reply): bool
    {
        return str_contains($reply, '若已正常')
            || (preg_match('/^已修好並上線[：:]/u', $reply) === 1 && str_contains($reply, '請重新整理頁面後確認'));
    }

    /**
     * Only a direct invitation is actionable. An unknown message is never consent to continue a timeout.
     *
     * @param array{confirm: string, reopen: string} $outcomes
     */
    public static function invites(string $reply, array $outcomes): bool
    {
        // Keep ordinary requests like 「請確認已修好」 and ignore mentions of the outcome buttons.
        $labels = array_map(static fn (string $label): string => preg_quote($label, '/'), $outcomes);
        if (self::usesLegacyFormat($reply)) {
            if (preg_match(self::LEGACY_RETEST_START, $reply, $prefix) !== 1) return false;
            $pair = '/^[；;]若已正常[，,]請按「' . $labels['confirm'] . '」[；;]若仍有問題[，,]請按「'
                . $labels['reopen'] . '」並簡述[，,]我們會再追。(?:\r?\n\r?\n詳情：https:\/\/github\.com\/[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+\/issues\/[1-9][0-9]*)?$/uD';

            return preg_match($pair, substr($reply, strlen($prefix[0]))) === 1 && !self::hasRetestBlocker($reply);
        }
        // A refresh followed by an instruction to confirm is an explicit check.
        $refreshAndConfirm = '/((?:重新整理(?:頁面)?|更新頁面)後)[ \t　]*' . self::RETEST_OUTCOME_CONTROL
            . '[ \t　]*' . self::RETEST_OUTCOME_QUOTE . '?[ \t　]*' . $labels['confirm']
            . self::RETEST_END_QUOTE . '(?=[，,。！？!?；;：:\s]|$)/u';
        $reference = '/' . self::RETEST_OUTCOME_REFERENCE . '(' . implode('|', $labels) . ')' . self::RETEST_END_QUOTE . '/u';
        $refreshed = preg_replace($refreshAndConfirm, '$1確認', $reply);
        if ($refreshed === null) return false;
        $instructions = preg_replace_callback(
            $reference,
            static fn (array $match): string => $match[1] === $outcomes['confirm'] ? '〈確認〉' : '〈重開〉',
            $refreshed,
        );

        if ($instructions === null || preg_match(self::RETEST_REQUEST_PATTERN, $instructions, $invite, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        $tail = substr($instructions, $invite[0][1] + strlen($invite[0][0]));

        return self::hasKnownEnding($tail, $outcomes) && !self::hasRetestBlocker($instructions);
    }

    /**
     * Parse from the first invitation. Only an action ending, outcome instructions,
     * approved follow-up text (including M5) and a final issue link may follow.
     * @param array{confirm: string, reopen: string} $outcomes
     */
    private static function hasKnownEnding(string $tail, array $outcomes): bool
    {
        $tail = preg_replace([
            '~(?:(?:追蹤|詳情)[：:])?https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/[0-9]+[。.]?$~u',
            '/[。；](?:剛剛|剛才)?(?:發錯|貼錯)訊息[，,]請忽略(?:帳務|繳費|課程)通知。/u',
        ], ['', '。'], str_replace([' ', "\t", '　'], '', $tail), 1);
        if ($tail === null) return false;
        $clauses = preg_split('/[，,。！？!?；;：:\r\n]+/u', $tail);
        if (!$clauses || preg_match(self::RETEST_ACTION_END, array_shift($clauses)) !== 1) return false;
        foreach ($clauses as $clause) {
            if ($clause === '' || in_array($clause, $outcomes, true)) continue;
            if (preg_match(self::RETEST_CHOICE, $clause) !== 1 && preg_match(self::RETEST_FOLLOWUP, $clause) !== 1) return false;
        }

        return true;
    }

    private static function hasRetestBlocker(string $instructions): bool
    {
        $compact = str_replace([' ', "\t", '　'], '', $instructions);
        if (preg_match(self::RETEST_PROHIBITION, $instructions) !== 0
            || preg_match(self::RETEST_PAUSED, $compact) !== 0
            || preg_match(self::RETEST_WAIT, $compact) !== 0
            || preg_match(self::RETEST_WITHDRAWAL, $compact) !== 0
            || preg_match(self::RETEST_REPLY_RETRACTION, $compact) !== 0
            || preg_match_all(self::RETEST_DELIVERY_STATUS, $compact, $statuses, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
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
