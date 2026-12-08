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

        return array_values($groups);
    }

    /**
     * Ghost pair (#1130 p1): exactly two contracts, one a SessionCount=0 shell beside a real one.
     * Returns the shell's StudentClass id, or null when the group is not a ghost pair.
     *
     * @param  array<int, list<\stdClass>>  $rowsBySc  StudentClassID => rows carrying SessionCount
     */
    public static function ghostShellId(array $rowsBySc): ?int
    {
        if (count($rowsBySc) !== 2) {
            return null;
        }
        $counts = array_map(fn ($rows) => (int) $rows[0]->SessionCount, $rowsBySc);
        $shell = array_search(0, $counts, true);
        if ($shell === false || max($counts) <= 0) {
            return null;
        }

        return (int) $shell;
    }

    /** A shell is stopped only when no other live session (beyond the ones being cancelled) remains on it. */
    public static function shellHasOtherLiveSessions(int $studentClassId, array $cancelledSessionIds): bool
    {
        return DB::table('ClassSession')
            ->where('StudentClassID', $studentClassId)
            ->whereRaw("LOWER(Status) NOT IN ('cancelled','voided')")
            ->whereNotIn('id', $cancelledSessionIds)
            ->exists();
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
