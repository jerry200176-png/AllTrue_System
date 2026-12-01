<?php

namespace App\Support;

final class LessonHours
{
    /**
     * in-app #627: a one-off lesson (ClassSession.IsContractException) is as long as it was scheduled,
     * not as long as the weekly contract slot. Weekly lessons keep the contract length (FR-005).
     *
     * @return int|null scheduled minutes, or null when this is a weekly lesson or the clock is unreadable
     */
    public static function oneOffMinutes(mixed $isException, mixed $start, mixed $end): ?int
    {
        $clock = '/^(\d{1,2}):(\d{2})/';
        if (!$isException || !preg_match($clock, (string) $start, $s) || !preg_match($clock, (string) $end, $e)) {
            return null;
        }
        $minutes = ((int) $e[1] * 60 + (int) $e[2]) - ((int) $s[1] * 60 + (int) $s[2]);

        return $minutes >= 30 ? $minutes : null;
    }
}
