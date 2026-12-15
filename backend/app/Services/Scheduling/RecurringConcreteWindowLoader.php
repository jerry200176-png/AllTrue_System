<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Services\SubstituteScheduleService;
use App\Support\SessionStatus;
use Illuminate\Support\Facades\DB;

/**
 * Batched concrete-occupancy queries for one ScheduleGuardService::validateRecurringCourse() call (#6350).
 * Keeps schedules, ClassSession, and substitute-teacher lookups constant per validation call instead of
 * N+1 across slots x room teachers x campuses.
 */
final class RecurringConcreteWindowLoader
{
    /**
     * @param  list<int>  $teacherIds
     * @param  array<string, list<int>>  $siteGroups  siteKey => sorted campus IDs sharing a physical site
     * @return array{
     *   schedules: array<int, array<string, list<object>>>,
     *   sessions: array<int, array<string, list<object>>>,
     *   sessionTeachers: array<string, int>
     * }
     */
    public static function loadRawBuckets(
        array $teacherIds,
        array $siteGroups,
        string $horizonStart,
        ?string $endDate,
        ?int $onlyRoom
    ): array {
        if ($teacherIds === [] || $siteGroups === []) {
            return ['schedules' => [], 'sessions' => [], 'sessionTeachers' => []];
        }

        $querySiteIds = [];
        foreach ($siteGroups as $siteIds) {
            foreach ($siteIds as $id) {
                $querySiteIds[$id] = $id;
            }
        }
        $querySiteIds = array_values($querySiteIds);

        $scheduleRowsQuery = DB::table('schedules')
            ->leftJoin('StudentClass as sc_tc', 'sc_tc.ID', '=', 'schedules.student_course_id')
            ->whereIn(DB::raw('COALESCE(sc_tc.teaching_campus_id, schedules.branch_id)'), $querySiteIds)
            ->whereIn('schedules.teacher_id', $teacherIds)
            ->whereDate('schedules.schedule_date', '>=', $horizonStart);
        if ($onlyRoom) {
            $scheduleRowsQuery->where('sc_tc.room_id', $onlyRoom);
        }
        if ($endDate) {
            $scheduleRowsQuery->whereDate('schedules.schedule_date', '<=', $endDate);
        }
        SubstituteScheduleService::excludeLeaveAnchors($scheduleRowsQuery);
        $allScheduleRows = $scheduleRowsQuery->select([
            'schedules.id', 'schedules.teacher_id', 'schedules.student_id', 'schedules.schedule_date',
            'schedules.status', 'schedules.start_time', 'schedules.end_time', 'schedules.class_type',
            'schedules.student_course_id', 'schedules.original_schedule_id', 'schedules.type',
            DB::raw('COALESCE(sc_tc.teaching_campus_id, schedules.branch_id) as resolved_campus_id'),
        ])->get();

        $schedulesByBucket = [];
        foreach ($allScheduleRows as $row) {
            $tId = (int) $row->teacher_id;
            $cId = (int) $row->resolved_campus_id;
            foreach ($siteGroups as $siteKey => $siteIds) {
                if (in_array($cId, $siteIds, true)) {
                    $schedulesByBucket[$tId][$siteKey][] = $row;
                }
            }
        }

        $classSessionsQuery = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->when($onlyRoom, fn ($q) => $q->where('sc.room_id', $onlyRoom))
            ->whereIn('sc.TeacherID', $teacherIds)
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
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
            'schedules' => $schedulesByBucket,
            'sessions' => $sessionsByBucket,
            'sessionTeachers' => $allSessionTeachers,
        ];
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
