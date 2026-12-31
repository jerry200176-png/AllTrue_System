<?php

namespace App\Services\SeatFill;

/**
 * ABOUTME: Converts between clock text and minutes after midnight, the unit the seat-fill ranker works in.
 * ABOUTME: Also answers whether two half-open time ranges on one day overlap.
 */
final class SeatFillTime
{
    public static function minutes(?string $clock): ?int
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', (string) $clock, $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : null;
    }

    /** When a lesson or note ends: 00:00, or no end at all, is the end of that day. */
    public static function end(?string $clock): int
    {
        return self::minutes($clock) ?: 1440;
    }

    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * @param array{start_min:int,end_min:int,...} $a
     * @param array{start_min:int,end_min:int,...} $b
     */
    public static function overlap(array $a, array $b): bool
    {
        return $a['start_min'] < $b['end_min'] && $b['start_min'] < $a['end_min'];
    }
}
