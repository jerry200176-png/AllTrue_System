<?php

namespace App\Services\Line;

/** #6815 Parent copy of the confirmed receipt. Only allow-listed receipt fields, no staff notes or file URLs. */
final class ReceiptLineMessage
{
    /** @return list<array<string,mixed>> One LINE push, or no messages when it cannot carry every lesson. */
    public static function build(array $receipt): array
    {
        $method = match ($receipt['payment_method']) {
            'transfer' => '匯款', 'cash' => '現金', 'card' => '信用卡', 'line_pay' => 'LINE Pay',
            'backfill' => '現金（補建）', default => '未註明',
        };
        $monthly = $receipt['schedule_mode'] === 'date';
        $count = $monthly ? ($receipt['period_sessions'] ?? $receipt['session_count']) : $receipt['session_count'];
        $description = implode(' · ', array_filter([$receipt['subject'], $receipt['class_type_label'],
            $count !== null ? $count . ' 堂' : null, $monthly ? '月結制' : '堂數制']));
        $period = ($receipt['period_start'] ?? '—') . ' 至 ' . ($receipt['period_end'] ?? '—');
        $info = [
            self::text('電子收據　' . $receipt['receipt_no'], 'md', true),
            self::text('台北全真一對一補習班｜' . $receipt['campus_name']),
            ['type' => 'separator', 'margin' => 'md'],
            self::text('本次實收　NT$ ' . number_format($receipt['amount']), 'xl', true),
            self::text("收款　{$receipt['payment_date']}　{$method}"),
            self::text('學生　' . $receipt['student_name']),
            self::text('課程　' . $description),
        ];
        if ($receipt['period_start'] || $receipt['period_end']) $info[] = self::text('期間　' . $period);
        $lines = [];
        foreach ($receipt['session_dates'] as $index => $lesson) {
            $n = ($lesson['lesson'] ?? 0) ?: $index + 1;
            $subject = !empty($lesson['subject']) ? ' · ' . $lesson['subject'] : '';
            $planned = !empty($lesson['expected']) ? '（預計）' : '';
            $lines[] = "第{$n}堂 {$lesson['date']} " . self::time($lesson) . $subject . $planned;
        }
        if ($lines) {
            $info[] = ['type' => 'separator', 'margin' => 'md'];
            $info[] = self::text('上課日期與時間（共 ' . count($lines) . ' 堂）', 'sm', true);
        }
        // Keep the common case in the card. Overflow stays in this push, never silently truncated.
        $first = self::takeLines($lines, 1100, 12);
        if ($first !== '') $info[] = self::text($first);
        $info[] = self::text('開立 ' . ($receipt['confirmed_at'] ?? $receipt['payment_date']) . ' · AllTrue', 'xs');
        $card = ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => $info]];
        if (strlen(json_encode($card, JSON_THROW_ON_ERROR)) > 29000) return [];
        $messages = [['type' => 'flex', 'altText' => '電子收據｜請開啟查看收款與課程明細', 'contents' => $card]];
        while ($lines && count($messages) < 5) {
            $part = self::takeLines($lines, 4800);
            if ($part === '') return [];
            $messages[] = ['type' => 'text', 'text' => "電子收據 {$receipt['receipt_no']}｜上課日期與時間（續）\n" . $part];
        }
        return $lines ? [] : $messages;
    }

    private static function text(string $value, string $size = 'sm', bool $strong = false): array
    {
        return ['type' => 'text', 'text' => $value, 'size' => $size, 'wrap' => true,
            'weight' => $strong ? 'bold' : 'regular', 'color' => $strong ? '#0A6357' : '#1A3441'];
    }

    /** LINE counts UTF-16 code units. Break only between complete lessons. */
    private static function takeLines(array &$lines, int $limit, int $max = PHP_INT_MAX): string
    {
        $length = 0;
        $count = 0;
        foreach ($lines as $line) {
            $length += strlen(mb_convert_encoding($line . "\n", 'UTF-16LE', 'UTF-8')) / 2;
            if ($length > $limit || $count === $max) break;
            ++$count;
        }
        return implode("\n", array_splice($lines, 0, $count));
    }

    private static function time(array $lesson): string
    {
        $clock = static fn ($t) => preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/D', trim((string) $t), $m)
            ? sprintf('%02d:%s', $m[1], $m[2]) : '';
        $start = $clock($lesson['start_time'] ?? null);
        $end = $clock($lesson['end_time'] ?? null);
        if ($start && $end) return $start . '–' . $end;
        return $start ? $start . ' 起' : ($end ? '至 ' . $end : '時間未記錄');
    }
}
