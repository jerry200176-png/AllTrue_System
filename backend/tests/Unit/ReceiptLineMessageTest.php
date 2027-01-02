<?php

namespace Tests\Unit;

use App\Services\Line\ReceiptLineMessage;
use PHPUnit\Framework\TestCase;

final class ReceiptLineMessageTest extends TestCase
{
    private function receipt(array $sessions): array
    {
        return [
            'payment_method' => 'cash', 'schedule_mode' => 'date', 'receipt_no' => 'R-000042',
            'amount' => 1234, 'campus_name' => '示範校', 'student_name' => '測試學生', 'subject' => '課程',
            'payment_date' => '2026/11/01', 'confirmed_at' => '2026/11/02', 'class_type_label' => '一對一',
            'period_start' => '2026/11/01', 'period_end' => '2026/11/30', 'period_sessions' => count($sessions),
            'session_dates' => $sessions, 'session_count' => 9999, 'note' => 'internal-copy',
        ];
    }

    public function test_monthly_receipt_clocks_show_only_what_is_known(): void
    {
        $rows = [
            ['start_time' => '8:05', 'end_time' => '09:15:00'],
            ['start_time' => '23:30:00', 'end_time' => '00:00'],
            ['start_time' => '17:30', 'end_time' => null],
            ['end_time' => '20:00'],
            ['start_time' => '24:10', 'end_time' => '00:61'],
        ];
        $messages = ReceiptLineMessage::build($this->receipt(array_map(fn ($row) => $row + ['date' => '2026/11/09'], $rows)));
        $this->assertCount(1, $messages);
        $text = json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['08:05–09:15', '23:30–00:00', '17:30 起', '至 20:00', '時間未記錄', '5 堂', '月結制'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('9999', $text);
        $this->assertStringNotContainsString('internal-copy', $text);
        $this->assertStringNotContainsString('測試學生', $messages[0]['altText']);
    }

    public function test_long_receipts_include_every_row_once_in_a_single_push_or_refuse_as_a_whole(): void
    {
        $sessions = array_fill(0, 200, ['date' => '2026/11/10', 'start_time' => '15:00', 'end_time' => '16:30', 'subject' => '英語📘']);
        $messages = ReceiptLineMessage::build($this->receipt($sessions));
        $this->assertGreaterThan(1, count($messages));
        $this->assertLessThanOrEqual(5, count($messages));
        $text = json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertSame(200, substr_count($text, '15:00–16:30'));
        $this->assertSame(1, substr_count($text, '第200堂'));
        foreach (array_slice($messages, 1) as $continuation) {
            $this->assertSame('text', $continuation['type']);
            $this->assertLessThanOrEqual(10000, strlen(mb_convert_encoding($continuation['text'], 'UTF-16LE', 'UTF-8')));
        }
        $this->assertSame([], ReceiptLineMessage::build($this->receipt(array_fill(0, 1200, $sessions[0]))));
    }
}
