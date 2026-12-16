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
        return PersonNameMasker::student($name, $studentId);
    }
}
