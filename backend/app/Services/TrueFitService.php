<?php

namespace App\Services;

final class TrueFitService
{
    public static function enabled(): bool
    {
        return (bool) config('perfflags.truefit_v1', false);
    }

    /**
     * Campuses where TrueFit is enabled ("*" = all, [] = none; 0 never passes).
     *
     * @return list<int>|string
     */
    public static function allowedCampusIds(): array|string
    {
        $raw = config('perfflags.truefit_campus_ids', '');
        if (is_array($raw)) {
            return array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id) => $id > 0)));
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return [];
        }
        if ($trimmed === '*') {
            return '*';
        }

        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', $trimmed)),
            static fn (int $id) => $id > 0
        )));
    }

    public static function enabledForCampus(int $campusId): bool
    {
        if (!self::enabled() || $campusId <= 0) {
            return false;
        }
        $allowed = self::allowedCampusIds();
        if ($allowed === '*') {
            return true;
        }

        return in_array($campusId, $allowed, true);
    }

    /**
     * Intersect a teacher's authorized campuses with the TrueFit-enabled campus list.
     * Fails closed when the teacher has no authorized campuses.
     *
     * @param array<int|string> $userCampusIds
     * @return list<int>
     */
    public static function allowedCampusesFor(array $userCampusIds): array
    {
        if (!self::enabled()) {
            return [];
        }
        $clean = array_values(array_unique(array_filter(array_map('intval', $userCampusIds), static fn (int $id) => $id > 0)));
        if ($clean === []) {
            return [];
        }
        $allowed = self::allowedCampusIds();
        if ($allowed === '*') {
            return $clean;
        }
        if ($allowed === []) {
            return [];
        }

        return array_values(array_intersect($clean, $allowed));
    }
}
