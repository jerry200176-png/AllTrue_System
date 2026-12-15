<?php

namespace App\Services\StaffReads;

/** #6223. Always use the name and ID from the same row. Do not look up a missing identity. */
final class PersonNameMasker
{
    public static function teacher(?string $name, ?int $id, string $unassigned = ''): string
    {
        if ($id === null || $id <= 0) {
            return $unassigned;
        }

        return self::format($name, $id, '老師');
    }

    public static function student(?string $name, int $id): string
    {
        return self::format($name, $id, '學生');
    }

    private static function format(?string $name, int $id, string $label): string
    {
        $trimmed = trim((string) $name);
        if ($trimmed === '') {
            return "{$label}（#{$id}）";
        }
        if (preg_match('/^[\x20-\x7E]+$/', $trimmed) === 1) {
            return substr($trimmed, 0, 1) . "***（#{$id}）";
        }
        $len = mb_strlen($trimmed, 'UTF-8');
        if ($len <= 1) {
            return "○（#{$id}）";
        }
        if ($len === 2) {
            return mb_substr($trimmed, 0, 1, 'UTF-8') . "○（#{$id}）";
        }

        return mb_substr($trimmed, 0, 1, 'UTF-8')
            . str_repeat('○', $len - 2)
            . mb_substr($trimmed, -1, 1, 'UTF-8')
            . "（#{$id}）";
    }
}
