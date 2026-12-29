<?php

// ABOUTME: Recognises a LINE text that is trying to bind a child but is not in a format the webhook parses.
// ABOUTME: Such a text gets the format hint instead of silence, and is never kept in the parent message log.

namespace App\Services\Line;

final class BindingAttempt
{
    /** How far into the sentence 「綁定」 may start and still count as the command ("我要綁定 …"). */
    private const LEAD = 6;

    /** A phone or student number: this many digits (half- or full-width) mark the text as a bind attempt. */
    private const DIGITS = 6;

    /**
     * True for 「綁定王小明0912345678」, 「綁定：王小明 0912345678」, 「"綁定 王小明 0912345678"」 or
     * 「我要綁定 王小明 0912345678」. False for ordinary chat such as 「綁定好了，謝謝」 or 「已綁定，電話…」 and for anything
     * starting with 「綁定碼」, which has its own branch.
     */
    public static function nearMiss(string $text): bool
    {
        $text = trim($text);
        $at = mb_strpos($text, '綁定');
        if ($at === false || $at > self::LEAD || mb_substr($text, $at, 3) === '綁定碼') {
            return false;
        }
        // 「已綁定，電話…」 reports a finished binding; it is chat, not a command.
        if ($at > 0 && in_array(mb_substr($text, $at - 1, 1), ['已', '沒', '未', '過'], true)) {
            return false;
        }
        // Only quotes, brackets, punctuation or spaces before the command: 「"綁定 …」.
        $wrapped = $at > 0 && preg_match('/^[\s\p{Z}\p{P}\p{S}\p{Cf}]+$/u', mb_substr($text, 0, $at)) === 1;

        // The punctuation alone is not intent: 「綁定好了嗎？」 and 😊綁定好了，謝謝！ are chat.
        $command = mb_substr($text, $at);
        return preg_match_all('/\p{Nd}/u', $command) >= self::DIGITS
            || ($wrapped && preg_match('/^綁定[\s\p{Z}:：]+[\p{L}\p{Nd}]/u', $command) === 1);
    }

    /** A code pasted inside quotes or a sentence must not be stored, echoed or silently redeemed. */
    public static function containsCode(string $text): bool
    {
        return preg_match('/綁定碼[\s\p{Z}\p{P}\p{Cf}]*[0-9A-Za-z]{16}/u', $text) === 1;
    }
}
