<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Services\SubstituteScheduleService;
use App\Support\SessionStatus;
use Illuminate\Support\Facades\DB;

/**
 * Batched ClassSession and substitute-teacher lookups for ScheduleGuardService::validateRecurringCourse() (#6350).
 */
final class ScheduleGuardWindowLoader
{
    /**
     * @param  list<int>  $teacherIds
     * @param  array<string, list<int>>  $siteGroups  siteKey => sorted campus IDs sharing a physical site
     * @return array{
     *   sessions: array<int, array<string, list<object>>>,
     *   sessionTeachers: array<string, int>
     * }
     */
    public static function loadClassSessions(
        array $teacherIds,
        array $siteGroups,
        string $horizonStart,
        ?string $endDate,
        ?int $onlyRoom
    ): array {
        if ($teacherIds === [] || $siteGroups === []) {
            return ['sessions' => [], 'sessionTeachers' => []];
        }

        $querySiteIds = self::flattenSiteIds($siteGroups);

        $classSessionsQuery = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->when($onlyRoom, fn ($q) => $q->where('sc.room_id', $onlyRoom))
            ->whereIn('sc.TeacherID', $teacherIds)
            ->whereRaw('(COALESCE(sc.Stop, 0) = 0 OR ' . StudentClass::isClosedMakeupSessionSql('sc', 'cs') . ')')
            ->whereIn(DB::raw(StudentClass::teachingCampusSql()), $querySiteIds)
            ->whereDate('cs.SessionDate', '>=', $horizonStart)
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses());
        if ($endDate) {
            $classSessionsQuery->whereDate('cs.SessionDate', '<=', $endDate);
        }
        $allClassSessions = $classSessionsQuery->select([
            'cs.id as class_session_id', 'cs.StudentClassID', 'cs.IsContractException',
            'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status',
            'sc.StudentID', 'sc.ClassType', 'sc.room_id', 'sc.TeacherID as contract_teacher_id',
            DB::raw(StudentClass::teachingCampusSql().' as resolved_campus_id'),
        ])->get();

        $sessionsByBucket = [];
        foreach ($allClassSessions as $row) {
            $tId = (int) $row->contract_teacher_id;
            $cId = (int) $row->resolved_campus_id;
            foreach ($siteGroups as $siteKey => $siteIds) {
                if (in_array($cId, $siteIds, true)) {
                    $sessionsByBucket[$tId][$siteKey][] = $row;
                }
            }
        }

        $allSessionTeachers = $allClassSessions->isNotEmpty()
            ? SubstituteScheduleService::teachersForOccurrences(array_map(fn ($row) => [
                'course_id' => (int) $row->StudentClassID,
                'date' => substr((string) $row->SessionDate, 0, 10),
                'start_time' => (string) $row->StartTime,
                'contract_teacher_id' => (int) $row->contract_teacher_id,
            ], $allClassSessions->all()))
            : [];

        return [
            'sessions' => $sessionsByBucket,
            'sessionTeachers' => $allSessionTeachers,
        ];
    }

    /**
     * @param  array<string, list<int>>  $siteGroups
     * @return list<int>
     */
    public static function flattenSiteIds(array $siteGroups): array
    {
        $ids = [];
        foreach ($siteGroups as $siteIds) {
            foreach ($siteIds as $id) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @return list<object>
     */
    public static function loadOwnSessions(int $studentClassId, string $horizonStart, ?string $endDate): array
    {
        $ownQuery = DB::table('ClassSession as cs')
            ->where('cs.StudentClassID', $studentClassId)
            ->whereDate('cs.SessionDate', '>=', $horizonStart)
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses());
        if ($endDate) {
            $ownQuery->whereDate('cs.SessionDate', '<=', $endDate);
        }

        return array_values($ownQuery->get([
            'cs.id as class_session_id', 'cs.IsContractException', 'cs.SessionDate',
            'cs.StartTime', 'cs.EndTime', 'cs.Status',
        ])->all());
    }
}
