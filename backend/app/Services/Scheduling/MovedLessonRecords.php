<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Support\SessionStatus;

/** Read-only facts for deciding which original dates have already been accounted for. */
final class MovedLessonRecords
{
    /**
     * @param  array<int,bool>  $individualCount  Course id => non-package count contract
     * @return array{list<\stdClass>,array<int,array<string,bool>>}
     */
    public static function forClasses(array $individualCount): array
    {
        $rows = ClassSession::query()
            ->whereIn('StudentClassID', array_keys($individualCount))
            ->whereNotNull('OriginalSessionDate')
            ->whereColumn('OriginalSessionDate', '!=', 'SessionDate')
            ->toBase()
            ->get(['StudentClassID', 'SessionDate', 'OriginalSessionDate', 'OriginalStartTimeHM', 'Status', 'IsContractException']);

        $active = [];
        $dateOnly = [];
        foreach ($rows as $row) {
            if (in_array(strtolower((string) $row->Status), [SessionStatus::CANCELLED, SessionStatus::VOIDED], true)) {
                continue;
            }
            $active[] = $row;
            $id = (int) $row->StudentClassID;
            $day = substr((string) $row->OriginalSessionDate, 0, 10);
            // Multiple moves, including one onto another regular day, make the original slot ambiguous.
            $dateOnly[$id][$day] = !isset($dateOnly[$id][$day]) && $individualCount[$id]
                && (bool) $row->IsContractException && $row->OriginalStartTimeHM === null;
        }

        return [$active, $dateOnly];
    }
}
