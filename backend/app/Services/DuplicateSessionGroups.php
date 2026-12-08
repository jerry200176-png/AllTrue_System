<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Cross-contract duplicate session groups (#1130, in-app 657): one student, one date,
 * one HH:MM start, 2+ eligible sessions across 2+ StudentClass rows.
 *
 * Single source for the 重疊課程審核 page (AdminDuplicateSessionController) and the
 * director 課表正確度 card (BusinessDigestService), so the card never counts a group
 * the page does not list. Campus scope is Student.CampusID; [] means every campus
 * (super_admin / ops only — callers resolve the authenticated scope).
 */
class DuplicateSessionGroups
{
    /** Attended/completed, or cancelled but still carrying a deduction / sign-in / learning record. */
    public static function eligibility(): \Closure
    {
        return static function ($q) {
            $q->whereRaw("LOWER(cs.Status) IN ('attended','completed')")
                ->orWhere(function ($cancelled) {
                    $cancelled->whereRaw("LOWER(cs.Status) = 'cancelled'")
                        ->where(function ($artifact) {
                            $artifact->whereExists(function ($sub) {
                                $sub->selectRaw('1')
                                    ->from('StudentSingIn as duplicate_si')
                                    ->whereColumn('duplicate_si.ClassSessionID', 'cs.id')
                                    ->whereNull('duplicate_si.VoidedAt')
                                    ->where('duplicate_si.SessionDeducted', true);
                            })->orWhereExists(function ($sub) {
                                $sub->selectRaw('1')
                                    ->from('LearningRecord as duplicate_lr')
                                    ->whereColumn('duplicate_lr.ClassSessionID', 'cs.id')
                                    ->whereNull('duplicate_lr.VoidedAt');
                            })->orWhereRaw("(
                                SELECT COALESCE(SUM(CASE WHEN l.event_type = 'deduct' THEN 1 ELSE -1 END), 0)
                                FROM session_deduction_ledger l
                                WHERE l.student_class_id = cs.StudentClassID
                                  AND l.class_session_id = cs.id
                            ) > 0");
                        });
                });
        };
    }

    /**
     * @param  list<int>  $campusIds
     * @return list<array{student_id:int,student_name:string,date:string,hm:string,rows:list<\stdClass>}>
     */
    public function groups(array $campusIds = []): array
    {
        // Find the group keys in SQL first so the dashboard never loads every attended session.
        $keys = $this->eligibleRows($campusIds)
            ->groupBy('sc.StudentID', 'cs.SessionDate', DB::raw('SUBSTRING(cs.StartTime,1,5)'))
            ->havingRaw('COUNT(*) > 1 AND COUNT(DISTINCT cs.StudentClassID) > 1')
            ->selectRaw('sc.StudentID as student_id, cs.SessionDate as session_date, SUBSTRING(cs.StartTime,1,5) as hm')
            ->get();
        if ($keys->isEmpty()) {
            return [];
        }
        $wanted = [];
        foreach ($keys as $k) {
            $wanted[$k->student_id . '|' . $k->session_date . '|' . $k->hm] = true;
        }

        $rows = $this->eligibleRows($campusIds)
            ->whereIn('sc.StudentID', $keys->pluck('student_id')->unique()->values()->all())
            ->whereIn('cs.SessionDate', $keys->pluck('session_date')->unique()->values()->all())
            ->leftJoin('User as u', 'u.ID', '=', 'sc.TeacherID')
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->selectRaw('
                cs.id, cs.StudentClassID, cs.SessionDate, SUBSTRING(cs.StartTime,1,5) as hm,
                sc.StudentID, sc.SessionCount, sc.Stop, sc.RemainingSessions, sc.ScheduleMode, sc.StartDate, sc.PackageID, sc.SubjectID,
                s.name as student_name, u.Name as teacher_name, sub.Subject_Name as subject_name,
                cs.Status as session_status
            ')
            ->orderBy('sc.StudentID')->orderBy('cs.SessionDate')->orderBy('cs.id')
            ->get();

        $groups = [];
        foreach ($rows as $row) {
            $key = $row->StudentID . '|' . $row->SessionDate . '|' . $row->hm;
            if (!isset($wanted[$key])) {
                continue;
            }
            $groups[$key]['student_name'] = (string) ($row->student_name ?? '');
            $groups[$key]['student_id'] = (int) $row->StudentID;
            $groups[$key]['date'] = (string) $row->SessionDate;
            $groups[$key]['hm'] = (string) $row->hm;
            $groups[$key]['rows'][] = $row;
        }

        // Recheck after the detail fetch: a director may resolve a group between the two queries,
        // leaving one contract. Such a group is neither counted nor listed.
        return array_values(array_filter($groups, fn (array $g) => count(array_unique(
            array_map(fn ($r) => (int) $r->StudentClassID, $g['rows'])
        )) > 1));
    }

    /**
     * Ghost pair (#1130 p1, same rule as RepairDuplicateSessionSlots): exactly two contracts, one with
     * SessionCount=0 beside one with SessionCount>0. A 0-count side can also be a legitimate monthly
     * contract, so these groups are read-only on the review page.
     *
     * @param  array<int, list<\stdClass>>  $rowsBySc  StudentClassID => rows carrying SessionCount
     */
    public static function isGhostPair(array $rowsBySc): bool
    {
        if (count($rowsBySc) !== 2) {
            return false;
        }
        $counts = array_map(fn ($rows) => (int) $rows[0]->SessionCount, array_values($rowsBySc));
        sort($counts);

        return $counts[0] === 0 && $counts[1] > 0;
    }

    /** @param list<int> $campusIds */
    private function eligibleRows(array $campusIds): \Illuminate\Database\Query\Builder
    {
        return DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where(self::eligibility())
            ->when($campusIds !== [], fn ($q) => $q->whereIn('s.CampusID', $campusIds));
    }
}
