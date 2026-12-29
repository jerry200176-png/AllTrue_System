<?php

// ABOUTME: Pins which LINE texts count as a bind attempt in an unreadable format (#6828).
// ABOUTME: Attempts get the format hint; ordinary chat that only mentions binding stays unanswered.

namespace Tests\Unit\Line;

use App\Services\Line\BindingAttempt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BindingAttemptTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function texts(): array
    {
        return [
            'no spaces' => ['綁定王小明0912345678', true],
            'full-width colon' => ['綁定：王小明 0912345678', true],
            'quoted command' => ['「綁定 王小明 0912345678」', true],
            'quoted without phone' => ['「綁定 王小明」', true],
            'words in front' => ['我要綁定 王小明 0912345678', true],
            'full-width digits' => ['綁定王小明０９１２３４５６７８', true],
            'bare command is handled elsewhere' => ['綁定', false],
            'one-time code has its own branch' => ['綁定碼 ABCDEFGH12345678', false],
            'emoji and thanks' => ['😊綁定好了，謝謝！', false],
            'quoted question' => ['「綁定好了嗎？」', false],
            'emoji and punctuation' => ['🙏綁定，謝謝', false],
            'punctuation only' => ['「綁定：」', false],
            'quoted short identifier' => ['【綁定 1234】', true],
            'quoted no spaces' => ['「綁定測試０９１２３４５６７８」', true],
            'quoted code is not a phone attempt' => ['「綁定碼 ABCDEFGH12345678」', false],
            'thanks' => ['綁定，謝謝', false],
            'question' => ['綁定好了嗎？', false],
            'already bound, with phone' => ['已綁定，電話0912345678', false],
            'mention far into the sentence' => ['老師好，想請問一下之前說的綁定 0912345678', false],
            'chat with a time' => ['明天 18:30 可以補課嗎 0912', false],
        ];
    }

    #[DataProvider('texts')]
    public function test_near_miss(string $text, bool $expected): void
    {
        $this->assertSame($expected, BindingAttempt::nearMiss($text));
    }
}
