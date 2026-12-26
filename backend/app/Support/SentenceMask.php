<?php

namespace App\Support;

/**
 * #6468: what may leave the server when a model reads a sentence. An allow-list, not a block-list: a listed name becomes a
 * token (S1, T1, C1), scheduling words, dates and clock times stay, and everything else becomes □. So a misspelt name, a
 * nickname, an address, a phone number or a reason for the leave is dropped without having to be recognised.
 */
final class SentenceMask
{
    public const HIDDEN = '□';

    private const KINDS = ['students' => 'S', 'teachers' => 'T', 'subjects' => 'C'];

    /** Words that ask for a change to a lesson, or say when. Never add a health, family or contact word. */
    private const WORDS = [
        '請假', '家長', '學生', '同學', '老師', '代課', '正班', '點名', '簽到', '課表', '排課', '帳單', '繳費', '學費', '補課', '加課', '調課', '試聽', '上課', '停課', '改期',
        '空檔', '空堂', '時段', '時間', '一堂', '這堂', '那堂', '哪堂', '課', '堂',
        '今天', '明天', '後天', '大後天', '昨天', '前天', '今晚', '明晚', '這週', '這周', '本週', '本周', '下週', '下周', '下下週', '下下周', '上週', '上周', '週末', '周末',
        '這個', '下個', '下下個', '上個', '這個月', '下個月', '星期', '禮拜', '這', '下', '下下', '上',
        '早上', '上午', '中午', '下午', '傍晚', '晚上', '整天',
        '不能', '不行', '不用', '不要', '不會', '不', '沒有', '沒辦法', '沒空', '沒', '別', '取消', '先', '再', '都', '每', '以後', '之後', '固定', '還是', '或',
        '來不了', '到不了', '過來', '沒來', '不來', '來', '到', '延後', '延到', '提前', '順延', '往後', '往前', '早一點', '晚一點', '一小時', '半小時',
        '對調', '換成', '換到', '換人', '換', '改成', '改到', '改', '調到', '調', '移到', '移', '挪到', '挪', '排', '找', '看', '打開', '開', '查',
        '幫我', '幫', '麻煩', '請', '想要', '想', '要', '把', '給', '讓', '由', '跟', '和', '在', '的', '有空', '有沒有', '有', '可不可以', '可以', '能',
        '哪天', '哪個', '哪位', '哪些', '誰', '什麼時候', '什麼', '幾點', '嗎', '呢', '了', '吧', '別的', '其他', '另外',
    ];

    /** Dates and clock times only, never part of a longer number or of a house number. */
    private const WHEN = '(?<![\d\/:.\-])(?:'
        . '(?:1[0-2]|0?[1-9])\/(?:3[01]|[12]\d|0?[1-9])'
        . '|(?:1[0-2]|0?[1-9]) ?月 ?(?:3[01]|[12]\d|0?[1-9]) ?[日號]?'
        . '|(?<=^|[ 月在到成是的改,、])(?<![路街巷弄段樓村里鄰之] )(?:3[01]|[12]\d|0?[1-9]) ?號(?! ?[之樓\d])'
        . '|(?:2[0-3]|[01]?\d):[0-5]\d'
        . '|(?:2[0-3]|[01]?\d) ?點(?:半|[0-5]?\d ?分)?'
        . ')(?![\d\/:.\-])'
        . '|(?:下下|上上|這|本|下|上)? ?個?(?:週|周|星期|禮拜)[一二三四五六日天]'
        . '|[一二三四五六七八九十]{1,3}月[一二三四五六七八九十]{1,3}[日號]'
        . '|(?:十[一二]?|[一二兩三四五六七八九])點(?:半)?';

    /** @param array<string, array{kind: string, index: int}> $tokens */
    private function __construct(public readonly string $text, private readonly array $tokens)
    {
    }

    /** @param array<string, list<string>> $candidates students, teachers and subjects the screen already shows */
    public static function of(string $sentence, array $candidates): self
    {
        $names = self::owners($candidates);
        $plain = (string) preg_replace('/\s+/u', ' ', self::plain($sentence));
        // Only the names that are in the sentence: a pattern of the whole list can be too large to compile.
        $joined = self::letters($sentence);
        $keys = array_filter(array_map('strval', array_keys($names)), static fn (string $key): bool => str_contains($joined, $key));
        $found = [[]];
        if ($keys !== []) {
            // 王小明 before 王小; a space inside a name does not hide it.
            $spaced = array_map(static fn (string $key): string => implode(' ?', array_map(static fn (string $c): string => preg_quote($c, '/'), mb_str_split($key))), self::longestFirst($keys));
            preg_match_all('/' . implode('|', $spaced) . '/u', $plain, $found, PREG_OFFSET_CAPTURE);
        }

        // The pieces between the names are filtered on their own, so a token typed by hand is hidden like any other word.
        $tokens = [];
        $count = [];
        $out = '';
        $at = 0;
        foreach ($found[0] as [$raw, $offset]) {
            $out .= self::kept(substr($plain, $at, $offset - $at));
            $at = $offset + strlen($raw);
            $name = self::letters($raw);
            if (count($names[$name]) > 1) {
                $out .= self::HIDDEN; // two people: the director says which one, nobody guesses
                continue;
            }
            $owner = $names[$name][0];
            $token = array_search($owner, $tokens, true); // 王小明 and 小明 are one person
            if ($token === false) {
                $letter = self::KINDS[$owner['kind']];
                $token = $letter . ($count[$letter] = ($count[$letter] ?? 0) + 1);
                $tokens[$token] = $owner;
            }
            $out .= " {$token} ";
        }
        $out .= self::kept(substr($plain, $at));
        $out = preg_replace(['/□(?:\s*□)+/u', '/\s+/u'], [self::HIDDEN, ' '], $out);

        return new self(trim((string) $out), $tokens);
    }

    /** Is nothing left that a model could work with? */
    public function isEmpty(): bool
    {
        return trim(str_replace(self::HIDDEN, '', $this->text)) === '';
    }

    public function hidSomething(): bool
    {
        return str_contains($this->text, self::HIDDEN);
    }

    /** @return list<string> the tokens of one kind that are in the text */
    public function tokens(string $kind): array
    {
        return array_keys(array_filter($this->tokens, static fn (array $owner): bool => $owner['kind'] === $kind));
    }

    /** The place in the caller's own list; null for a token that is not in the text or is of another kind. */
    public function index(string $kind, string $token): ?int
    {
        return ($this->tokens[$token]['kind'] ?? null) === $kind ? $this->tokens[$token]['index'] : null;
    }

    /**
     * Every written form of every listed name, and whose it is.
     *
     * @param array<string, list<string>> $candidates
     * @return array<array-key, non-empty-list<array{kind: string, index: int}>>
     */
    private static function owners(array $candidates): array
    {
        $names = [];
        foreach (array_keys(self::KINDS) as $kind) {
            foreach ($candidates[$kind] ?? [] as $index => $name) {
                $name = self::letters($name);
                if ($name !== '') {
                    $names[$name][] = ['kind' => $kind, 'index' => $index];
                }
            }
        }
        // 小明 for 王小明, unless it is a listed name itself or an everyday word. If it fits two people it is hidden.
        $given = [];
        foreach ($names as $name => $owners) {
            $short = mb_substr((string) $name, -2);
            if ($owners[0]['kind'] !== 'subjects' && preg_match('/^\p{Han}{3,4}$/u', (string) $name) === 1 && !in_array($short, self::WORDS, true)) {
                $given[$short] = array_merge($given[$short] ?? [], $owners);
            }
        }

        return $names + $given;
    }

    /** Keeps scheduling words, dates and times; spaces and punctuation become a space; anything else becomes □. */
    private static function kept(string $piece): string
    {
        static $keep = null;
        $keep ??= '/' . self::WHEN . '|' . implode('|', self::longestFirst(self::WORDS)) . '/u';
        $out = '';
        $at = 0;
        preg_match_all($keep, $piece, $found, PREG_OFFSET_CAPTURE);
        foreach ([...$found[0], ['', strlen($piece)]] as [$raw, $offset]) {
            $gap = substr($piece, $at, $offset - $at);
            $out .= ($gap === '' ? '' : (preg_match('/^[\s,、。.!?~]*$/u', $gap) === 1 ? ' ' : self::HIDDEN)) . $raw;
            $at = $offset + strlen($raw);
        }

        return $out;
    }

    /**
     * @param array<string> $words
     * @return array<string>
     */
    private static function longestFirst(array $words): array
    {
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $words;
    }

    private static function letters(string $value): string
    {
        return (string) preg_replace('/\s+/u', '', self::plain($value));
    }

    private static function plain(string $value): string
    {
        return mb_strtolower(\Normalizer::normalize($value, \Normalizer::FORM_KC) ?: '');
    }
}
