<?php

namespace App\Services;

/**
 * In-app #316 / #1130. A description of the subjects on distinct contracts,
 * never permission to exclude a group or decide which lesson to keep.
 */
final class CrossContractSubjects
{
    public const KEY = 'cross_sc_duplicate_attended_slot';
    public const BUCKETS = ['repeated_subject', 'shared_multi_subject', 'other_multi_subject', 'unknown_subject'];

    /** @param array<int,non-empty-list<object>> $rowsByCourse */
    public static function isSharedMultiSubject(array $rowsByCourse): bool
    {
        if (count($rowsByCourse) < 2) {
            return false;
        }
        $subjects = $packages = [];
        foreach ($rowsByCourse as $rows) {
            $subjects[] = (int) ($rows[0]->resolved_subject_id ?? 0);
            $packages[] = (int) ($rows[0]->PackageID ?? 0);
        }
        return self::classify(count($rowsByCourse), count(array_unique($subjects)), min($subjects), min($packages), max($packages))
            === 'shared_multi_subject';
    }

    /** @return array<string,int> */
    public static function counts(iterable $groups): array
    {
        $counts = array_fill_keys(self::BUCKETS, 0);
        foreach ($groups as $g) {
            $kind = self::classify(
                (int) $g->course_count, (int) $g->subject_count, (int) $g->min_subject,
                (int) $g->min_package, (int) $g->max_package
            );
            ++$counts[$kind];
        }
        return $counts;
    }

    private static function classify(int $courses, int $subjects, int $minSubject, int $minPackage, int $maxPackage): string
    {
        if ($minSubject <= 0) {
            return 'unknown_subject';
        }
        if ($subjects < $courses) {
            return 'repeated_subject';
        }
        return $minPackage > 0 && $minPackage === $maxPackage ? 'shared_multi_subject' : 'other_multi_subject';
    }
}
