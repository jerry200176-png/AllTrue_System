<?php

namespace App\Services\Scheduling;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only counterpart of DataChecks::unmarked. Count lessons, not contracts,
 * plan slots or alleged absences. No student or lesson identifiers leave it.
 */
final class PastUnmarkedLessonCensus
{
    /** @return array{active:int,stopped:int,mismatch_count:int,unevaluated:int,truncated:bool} */
    public function run(): array
    {
        // A dangling or conflicting mark may make pastUnrecordedQuery omit a lesson.
        // Start from every past scheduled lesson and classify ownership first. EXISTS
        // avoids double-counting when multiple sources disagree about one lesson.
        $pending = ContractSessionSchedule::pastUnrecordedQuery()->select('cs.id');
        $classified = DB::table('ClassSession as cs')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->leftJoin('Student as s', 's.id', '=', 'sc.StudentID')
            ->leftJoin('Campus as campus', 'campus.id', '=', 's.CampusID')
            ->leftJoinSub($pending, 'pending', 'pending.id', '=', 'cs.id')
            ->whereRaw("LOWER(cs.Status) = 'scheduled'")
            ->where('cs.SessionDate', '<', Carbon::today()->toDateString())
            ->selectRaw(<<<'SQL'
                CASE WHEN campus.id IS NULL OR sc.ID IS NULL OR s.id IS NULL
                  OR EXISTS (
                      SELECT 1 FROM StudentSingIn si
                      WHERE si.ClassSessionID = cs.id AND si.VoidedAt IS NULL
                        AND (COALESCE(si.StudentClassID, 0) <> sc.ID OR COALESCE(si.StudentID, 0) <> s.id)
                  )
                  OR EXISTS (
                      SELECT 1 FROM LearningRecord lr
                      WHERE lr.ClassSessionID = cs.id AND lr.VoidedAt IS NULL
                        AND (COALESCE(lr.StudentClassID, 0) <> sc.ID OR COALESCE(lr.StudentID, 0) <> s.id)
                  )
                  OR EXISTS (
                      SELECT 1 FROM session_deduction_ledger ledger
                      WHERE ledger.class_session_id = cs.id AND COALESCE(ledger.student_class_id, 0) <> sc.ID
                  ) THEN 'unassigned'
                  WHEN pending.id IS NULL THEN 'accounted'
                  WHEN COALESCE(sc.Stop, 0) = 1 THEN 'stopped'
                  ELSE 'active' END AS bucket
                SQL);
        $buckets = DB::query()->fromSub($classified, 'review')
            ->selectRaw('bucket, COUNT(*) AS lessons')->groupBy('bucket')->pluck('lessons', 'bucket');

        $active = (int) $buckets->get('active', 0);
        $stopped = (int) $buckets->get('stopped', 0);

        return [
            'active' => $active,
            'stopped' => $stopped,
            'mismatch_count' => $active + $stopped,
            'unevaluated' => (int) $buckets->get('unassigned', 0),
            'truncated' => false,
        ];
    }
}
