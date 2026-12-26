<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * #6468: takes people out of a sentence typed to the assistant before it is stored. New rules need its shape
 * （〔學生〕 下週三 請假）, never who it was about. Names are matched the way the assistant reads them
 * (scheduleSentence.js): any width, any case, spaces anywhere. A misspelled or one-letter name is not recognised.
 */
final class AssistantSentenceText
{
    private const MAX = 200;

    public static function masked(string $sentence): string
    {
        $text = self::normal($sentence);
        $plain = self::plain($sentence);
        $labels = [];
        // Every campus, because a lesson here may belong to a partner campus's student. The names never leave this method.
        foreach (['〔老師〕' => DB::table('User')->distinct()->pluck('Name'), '〔學生〕' => DB::table('Student')->distinct()->pluck('name')] as $label => $names) {
            foreach ($names as $name) {
                $key = self::plain((string) $name);
                if (mb_strlen($key) > 1 && str_contains($plain, $key)) {
                    $labels[$key] = $label;
                }
            }
        }
        $keys = array_map('strval', array_keys($labels));
        usort($keys, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a)); // 王小明 before 王小
        foreach ($keys as $key) {
            $letters = array_map(static fn (string $letter): string => preg_quote($letter, '/'), mb_str_split($key));
            $text = (string) preg_replace('/' . implode('\s*', $letters) . '/iu', $labels[$key], $text);
        }
        $text = (string) preg_replace(['/[^\s@]+@[^\s@]+/u', '/0\d[\d\s-]{6,}\d|\d{8,}/u'], ['〔信箱〕', '〔號碼〕'], $text);

        return mb_substr($text, 0, self::MAX);
    }

    /** One form per name, whatever its width, case or spacing. */
    public static function plain(string $text): string
    {
        return (string) preg_replace('/\s+/u', '', mb_strtolower(self::normal($text)));
    }

    private static function normal(string $text): string
    {
        return \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
    }
}
