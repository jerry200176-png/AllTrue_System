<?php

namespace Tests\Unit;

use App\Services\Line\ParentIntent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #6440 step 2: unit tests for pure rule-based parent LINE intent classification.
 * All test messages below are synthetic (no real parent messages or student records).
 */
final class ParentIntentTest extends TestCase
{
    #[DataProvider('scheduleCases')]
    public function test_classifies_schedule_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_SCHEDULE, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_HIGH, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string}> */
    public static function scheduleCases(): array
    {
        return [
            ['課表'],                              // 2-char
            ['請問明天幾點上課？'],
            ['小安這週課表可以傳一下嗎'],           // nickname
            ['下禮拜三有課ㄇ'],                     // Zhuyin ㄇ
            ['阿寶今天有ㄎㄜˋ嗎'],                  // Zhuyin ㄎㄜˋ
            ['請問課錶在哪裡看'],                   // typo 課錶
            ['明天幾典上課呀'],                     // typo 幾典
            ['Kevin星期五幾點下課？'],              // English nickname
            ['想確認一下小美本週上課時間'],
            ['请问明天几点上课'],                   // Simplified Chinese
        ];
    }

    #[DataProvider('attendanceCases')]
    public function test_classifies_attendance_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_ATTENDANCE, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_HIGH, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string}> */
    public static function attendanceCases(): array
    {
        return [
            ['簽到'],                              // 2-char
            ['小寶今天有到嗎？'],                   // nickname
            ['安安進教室了嗎'],                     // nickname
            ['請問小朋友到了ㄇ'],                   // Zhuyin ㄇ
            ['妹妹下課ㄌㄇ'],                       // Zhuyin ㄌㄇ
            ['今天簽道紀錄有嗎'],                   // typo 簽道
            ['阿明今天池到十分鐘不好意思'],         // typo 池到 + nickname
            ['想查一下這週的出席狀況'],
            ['弟弟有安全到達嗎'],
            ['请问孩子今天有去上课吗'],             // Simplified Chinese
        ];
    }

    #[DataProvider('balanceCases')]
    public function test_classifies_balance_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_BALANCE, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_HIGH, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string}> */
    public static function balanceCases(): array
    {
        return [
            ['堂數'],                              // 2-char
            ['餘堂'],                              // 2-char
            ['請問小安還剩幾堂課？'],               // nickname
            ['Momo目前還有幾堂'],                   // English nickname
            ['老師請問剩ㄐㄧˇ堂'],                  // Zhuyin ㄐㄧˇ
            ['想查一下糖數還剩多少'],               // typo 糖數
            ['這個月總共上了幾堂？'],
            ['請問方案剩幾節呢'],
            ['弟弟的堂樹幫我確認一下'],             // typo 堂樹
            ['请问还剩几堂课'],                     // Simplified Chinese
        ];
    }

    #[DataProvider('unpaidCases')]
    public function test_classifies_unpaid_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_UNPAID, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_HIGH, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string}> */
    public static function unpaidCases(): array
    {
        return [
            ['未繳'],                              // 2-char
            ['學費'],                              // 2-char
            ['請問小美這期學費繳了沒？'],           // nickname
            ['剛匯款了請問有入帳嗎'],
            ['這期要繳多少錢？'],
            ['老師請問繳費ㄌㄇ'],                   // Zhuyin ㄌㄇ
            ['請問ㄐㄧㄠˇ費帳號是多少'],            // Zhuyin ㄐㄧㄠˇ
            ['交費單還沒收到喔'],                   // typo 交費
            ['阿寶的學菲帳單再麻煩傳一下'],         // typo 學菲 + nickname
            ['请问这期学费缴了吗'],                 // Simplified Chinese
        ];
    }

    #[DataProvider('leaveCases')]
    public function test_classifies_leave_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_LEAVE, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_HIGH, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string}> */
    public static function leaveCases(): array
    {
        return [
            ['請假'],                              // 2-char
            ['事假'],                              // 2-char
            ['幫小安請假一天，謝謝老師'],           // nickname
            ['明天家裡要出遊沒辦法去上課'],
            ['阿寶今天請價喔'],                     // typo 請價 + nickname
            ['老師不好意思清假一次'],               // typo 清假
            ['Kevin明天請ㄐㄧㄚˋ'],                // Zhuyin + English nickname
            ['妹妹明天ㄅㄨˋ能上課'],                // Zhuyin ㄅㄨˋ
            ['禮拜四學校有活動無法出席'],
            ['明天请假一天'],                       // Simplified Chinese
            ['今天不去。'],                         // short leave + Chinese period
            ['今天不去了。'],                       // short leave + 了 + Chinese period
        ];
    }

    #[DataProvider('makeupCases')]
    public function test_classifies_makeup_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_MAKEUP, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_HIGH, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string}> */
    public static function makeupCases(): array
    {
        return [
            ['補課'],                              // 2-char
            ['調課'],                              // 2-char
            ['想幫小寶約補上週的課'],               // nickname
            ['這週六下午可以排補課嗎？'],
            ['老師請問捕課要怎麼預約'],             // typo 捕課
            ['下禮拜三想條課到禮拜五'],             // typo 條課
            ['安安想補ㄎㄜˋ'],                     // Zhuyin ㄎㄜˋ + nickname
            ['請問可以ㄊㄧㄠˊ課嗎'],                // Zhuyin ㄊㄧㄠˊ
            ['這堂想改時段可以嗎'],
            ['请问什么时候可以补课'],               // Simplified Chinese
        ];
    }

    #[DataProvider('handoffCases')]
    public function test_routes_sensitive_dispute_refund_complaint_and_wellbeing_to_other_with_handoff(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_OTHER, $result['intent'], "Input: {$text}");
        $this->assertContains(ParentIntent::HANDOFF_TAG, $result['matched'], "Input: {$text}");
    }

    /** @return list<array{0: string}> */
    public static function handoffCases(): array
    {
        return [
            // Billing disputes (must override balance/unpaid keywords)
            ['這期學費算錯了吧？怎麼多收五百'],
            ['昨天多扣了一堂課，剩幾堂不對'],
            ['帳單金額不對，幫我查一下'],
            ['為什麼重複扣堂？'],
            // Refunds & termination
            ['請問退費流程怎麼辦理？'],
            ['下個月不補了想辦退班退錢'],
            // Complaints & escalation
            ['老師今天態度很差我要客訴'],
            ['太誇張了我要找主任講'],
            ['小孩說老師太兇，我想換老師'],
            // Student physical & mental wellbeing / safety (must override leave keywords)
            ['小寶剛剛發燒去掛急診，今天請假'],
            ['小朋友在班上跌倒受傷流血了'],
            ['孩子最近說在班上被排擠情緒低落'],
            ['小朋友壓力太大一直在哭不敢去上課'],
            ['孩子腸胃炎嘔吐剛去醫院'],
            ['今天請假去看醫生'],
            // Simplified Chinese handoff regressions
            ['账单金额不对'],
            ['老师态度很差我要投诉'],
            ['孩子发烧送急诊今天请假'],
        ];
    }

    #[DataProvider('lowConfidenceCases')]
    public function test_marks_multi_intent_and_ambiguous_messages_as_low_confidence(string $text, string $expectedIntent): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame($expectedIntent, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_LOW, $result['confidence'], "Input: {$text}");
        $this->assertNotEmpty($result['matched'], "Input: {$text}");
        $this->assertNotContains(ParentIntent::HANDOFF_TAG, $result['matched']);
    }

    /** @return list<array{0: string, 1: string}> */
    public static function lowConfidenceCases(): array
    {
        return [
            // Multi-intent messages -> confidence: low
            ['明天請假，順便問這週六可以補課嗎', ParentIntent::INTENT_LEAVE],
            ['請問明天幾點上課？另外還剩幾堂課？', ParentIntent::INTENT_SCHEDULE],
            ['小寶今天有到嗎？還有這期學費繳了嗎', ParentIntent::INTENT_UNPAID],
            ['還剩幾堂？這期帳單要繳多少錢', ParentIntent::INTENT_UNPAID],
            // Ambiguous / weak-only keywords -> confidence: low
            ['明天幾點？', ParentIntent::INTENT_SCHEDULE],
            ['還剩多少？', ParentIntent::INTENT_BALANCE],
            ['家裡有事', ParentIntent::INTENT_LEAVE],
            ['可以改別天嗎', ParentIntent::INTENT_MAKEUP],
            ['請問費用', ParentIntent::INTENT_UNPAID],
            ['去了沒', ParentIntent::INTENT_ATTENDANCE],
        ];
    }

    #[DataProvider('nonMatchingCases')]
    public function test_does_not_false_match_unrelated_messages(string $text): void
    {
        $result = ParentIntent::classify($text);

        $this->assertSame(ParentIntent::INTENT_OTHER, $result['intent'], "Input: {$text}");
        $this->assertSame(ParentIntent::CONFIDENCE_LOW, $result['confidence'], "Input: {$text}");
        $this->assertSame([], $result['matched'], "Input: {$text}");
    }

    /**
     * At least 20 realistic synthetic messages that should NOT match any intent or handoff.
     *
     * @return list<array{0: string}>
     */
    public static function nonMatchingCases(): array
    {
        return [
            [''],
            ['   '],
            ['👍'],
            ['早安'],
            ['好的，收到！'],
            ['謝謝老師今天的照顧，辛苦了'],
            ['請問你們有停車場嗎？'],
            ['小安忘記帶水壺，放櫃檯就好'],
            ['課本忘在教室了，明天再拿'],
            ['今天下雨我會晚十分鐘去接他'],
            ['請問補習班地址在哪裡？'],
            ['聯絡簿已經簽名了'],
            ['下次段考數學範圍是什麼？'],
            ['請問補習班電話幾號？'],
            ['便當已經請外送放一樓了'],
            ['想幫弟弟預約免費試聽'],
            ['請問暑假班什麼時候開始招生？'],
            ['祝老師教師節快樂！'],
            ['老師請問有推薦的參考書嗎？'],
            ['小美說今天英文小考考了九十五分'],
            ['OK 沒問題'],
            ['謝謝老師花時間批改作業'],
            ['小安今天作業未交，明天會補交'],
            ['聯絡簿未交，明天帶去'],
        ];
    }

    public function test_unclear_is_everything_without_one_certain_reading(): void
    {
        foreach (['課表' => false, '剩幾堂' => false, '早安' => true, '明天請假還要補課' => true, '我要退費' => true] as $text => $unclear) {
            $this->assertSame($unclear, ParentIntent::unclear(ParentIntent::classify($text)), $text);
        }
    }

    public function test_return_shape_and_allowed_intent_invariant(): void
    {
        $samples = [
            '課表', '有到嗎', '剩幾堂', '未繳', '請假', '補課',
            '我要退費', '早安', '明天請假還要補課', '明天幾點',
        ];

        foreach ($samples as $sample) {
            $result = ParentIntent::classify($sample);
            $this->assertSame(['intent', 'confidence', 'matched'], array_keys($result));
            $this->assertContains($result['intent'], ParentIntent::INTENTS);
            $this->assertContains($result['confidence'], [ParentIntent::CONFIDENCE_HIGH, ParentIntent::CONFIDENCE_LOW]);
            $this->assertIsList($result['matched']);
            foreach ($result['matched'] as $tag) {
                $this->assertIsString($tag);
                $this->assertNotSame('', $tag);
            }
        }
    }
}
