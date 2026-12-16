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
        // Fetch details by exact slot key only, never the rest of those students' history.
        // ponytail: one row-value IN list (3 bindings per group); chunk it if a single scope ever nears ~20k groups.
        $bindings = [];
        foreach ($keys as $k) {
            array_push($bindings, (int) $k->student_id, (string) $k->session_date, (string) $k->hm);
        }

        $rows = $this->eligibleRows($campusIds)
            ->whereRaw(
                '(sc.StudentID, cs.SessionDate, SUBSTRING(cs.StartTime,1,5)) IN (' . implode(',', array_fill(0, $keys->count(), '(?,?,?)')) . ')',
                $bindings
            )
            ->leftJoin('User as u', 'u.ID', '=', 'sc.TeacherID')
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->selectRaw('
                cs.id, cs.StudentClassID, cs.SessionDate, SUBSTRING(cs.StartTime,1,5) as hm,
                sc.StudentID, sc.SessionCount, sc.Stop, sc.RemainingSessions, sc.ScheduleMode, sc.StartDate, sc.PackageID, sc.SubjectID,
                s.name as student_name, u.Name as teacher_name, sub.Subject_Name as subject_name, sub.id as resolved_subject_id,
                cs.Status as session_status
            ')
            ->orderBy('sc.StudentID')->orderBy('cs.SessionDate')->orderBy('cs.id')
            ->get();

        $groups = [];
        foreach ($rows as $row) {
            $key = $row->StudentID . '|' . $row->SessionDate . '|' . $row->hm;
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

    /**
     * Read-only on the review page (in-app 657): a ghost pair, or a group with no attended/completed
     * lesson left to keep (every side cancelled but still carrying usage). The save path refuses both.
     *
     * @param  array<int, list<\stdClass>>  $rowsBySc  rows carrying SessionCount and session_status
     */
    public static function needsManualReview(array $rowsBySc): bool
    {
        // #6216 (in-app #668): a ghost pair is not ambiguous when exactly one side's course starts after the
        // lesson date and that side is the counted one: it cannot own the lesson, so the page keeps the 0-count
        // (monthly) side. A monthly side is never the one cancelled (Codex P1 on the monthly + prepaid test).
        // #6399 (in-app #678): only one contract still holds a taught lesson and it did not start after the lesson.
        // Keeping it cancels nothing (every other side is already cancelled; only their leftovers are cleared),
        // so there is no choice to get wrong and no monthly course to stop.
        $live = self::sidesWithTaughtLesson($rowsBySc);
        if (count($live) === 1 && !self::startsAfterLesson($rowsBySc[$live[0]])) {
            return false;
        }
        if (self::isGhostPair($rowsBySc)) {
            $late = self::sideStartingAfterLesson($rowsBySc);
            // The only taught side is the late one: it cannot own the lesson and nothing else is left to keep.
            if ($late === null || (int) $rowsBySc[$late][0]->SessionCount === 0 || $live === [$late]) {
                return true;
            }
        }

        return $live === [];
    }

    /**
     * Contracts in the group that still hold an attended/completed lesson: the only sides a save may keep.
     *
     * @param  array<int, list<\stdClass>>  $rowsBySc  rows carrying session_status
     * @return list<int>
     */
    public static function sidesWithTaughtLesson(array $rowsBySc): array
    {
        $live = [];
        foreach ($rowsBySc as $scId => $rows) {
            foreach ($rows as $row) {
                if (in_array(strtolower((string) $row->session_status), ['attended', 'completed'], true)) {
                    $live[] = (int) $scId;
                    break;
                }
            }
        }

        return $live;
    }

    /**
     * #6216: the one contract in the group whose StartDate is after the lesson date, or null when none or
     * more than one is. Rows must carry SessionDate and StartDate.
     *
     * @param  array<int, list<\stdClass>>  $rowsBySc
     */
    public static function sideStartingAfterLesson(array $rowsBySc): ?int
    {
        $late = array_keys(array_filter($rowsBySc, fn (array $rows) => self::startsAfterLesson($rows)));

        return count($late) === 1 ? (int) $late[0] : null;
    }

    /** @param list<\stdClass> $rows one contract's rows, carrying SessionDate and StartDate */
    private static function startsAfterLesson(array $rows): bool
    {
        $start = substr((string) ($rows[0]->StartDate ?? ''), 0, 10);
        $lesson = substr((string) ($rows[0]->SessionDate ?? ''), 0, 10);

        return $start !== '' && $lesson !== '' && $start > $lesson;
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
