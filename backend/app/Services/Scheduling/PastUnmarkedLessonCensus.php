<?php

namespace App\Services\Scheduling;

use App\Services\SessionDeductionMismatches;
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
        // Exclude another student's evidence before interpreting the result. Such
        // evidence can itself satisfy the sign-in or ledger clause and hide a row.
        $foreign = array_keys(SessionDeductionMismatches::foreignEvidence(null)['lessons']);
        $uncertain = !$foreign ? 0 : DB::table('ClassSession')
            ->whereIntegerInRaw('id', $foreign)
            ->whereRaw("LOWER(Status) = 'scheduled'")
            ->where('SessionDate', '<', Carbon::today()->toDateString())->count();

        $buckets = ContractSessionSchedule::pastUnrecordedQuery()
            ->whereIntegerNotInRaw('cs.id', collect($foreign))
            ->leftJoin('Student as s', 's.id', '=', 'sc.StudentID')
            ->leftJoin('Campus as campus', 'campus.id', '=', 's.CampusID')
            ->selectRaw("CASE WHEN campus.id IS NULL THEN 'unassigned'
                WHEN COALESCE(sc.Stop, 0) = 1 THEN 'stopped' ELSE 'active' END AS bucket, COUNT(*) AS lessons")
            ->groupBy('bucket')->pluck('lessons', 'bucket');

        $active = (int) $buckets->get('active', 0);
        $stopped = (int) $buckets->get('stopped', 0);

        return [
            'active' => $active,
            'stopped' => $stopped,
            'mismatch_count' => $active + $stopped,
            'unevaluated' => $uncertain + (int) $buckets->get('unassigned', 0),
            'truncated' => false,
        ];
    }
}
