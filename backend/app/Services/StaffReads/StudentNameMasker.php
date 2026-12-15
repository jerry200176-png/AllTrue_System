<?php

namespace App\Services\StaffReads;

/**
 * Founder decision FSD-2026-12-15-MCP-MASKED-STUDENT:
 * External AI readouts never return raw student names or contact/guardian/bank PII.
 * Format: 王小明 -> 王○明（#1042）, 王明 -> 王○（#1042）, Amy Lin -> A***（#1042）.
 */
final class StudentNameMasker
{
    public static function mask(?string $name, int $studentId): string
    {
        $trimmed = trim((string) $name);
        if ($trimmed === '') {
            return "學生（#{$studentId}）";
        }
        if (preg_match('/^[\x20-\x7E]+$/', $trimmed) === 1) {
            return substr($trimmed, 0, 1) . "***（#{$studentId}）";
        }
        $len = mb_strlen($trimmed, 'UTF-8');
        if ($len <= 1) {
            return "○（#{$studentId}）";
        }
        if ($len === 2) {
            return mb_substr($trimmed, 0, 1, 'UTF-8') . "○（#{$studentId}）";
        }

        return mb_substr($trimmed, 0, 1, 'UTF-8')
            . str_repeat('○', $len - 2)
            . mb_substr($trimmed, -1, 1, 'UTF-8')
            . "（#{$studentId}）";
    }
}
