<?php

namespace App\Services;

use App\Models\StudentClass;
use Illuminate\Support\Facades\DB;

/**
 * #6590: a cancelled lesson is still charged if any package OR any individual
 * course on its ledger has a net debit. A transfer can leave postings on more
 * than one course. Never apply today's lesson owner to the old course's units.
 */
final class CancelledSessionDebitCensus
{
    /**
     * Keep only positive candidates. Whole lessons and explicit minutes are
     * separate signed totals until we know the ledger course's billing unit.
     * The package arm is already a proven debit, independent of the course.
     */
    private const SQL = <<<'SQL'
        SELECT l.class_session_id, 1 AS whole_net, 0 AS minute_net,
               NULL AS course_id, NULL AS SessionDuration,
               NULL AS deduction_basis, NULL AS standard_lesson_minutes
        FROM package_session_ledger l
        JOIN ClassSession cs ON cs.id = l.class_session_id
        WHERE LOWER(cs.Status) = 'cancelled'
        GROUP BY l.package_id, l.class_session_id
        HAVING SUM(l.delta) < 0
        UNION ALL
        SELECT b.class_session_id, b.whole_net, b.minute_net,
               sc.ID, sc.SessionDuration, sc.deduction_basis, sc.standard_lesson_minutes
        FROM (
            SELECT l.class_session_id, l.student_class_id,
                   SUM(CASE WHEN l.minutes IS NOT NULL THEN 0
                            WHEN l.event_type = 'deduct' THEN 1 WHEN l.event_type = 'reverse' THEN -1 ELSE 0 END) AS whole_net,
                   SUM(CASE l.event_type WHEN 'deduct' THEN COALESCE(l.minutes, 0)
                            WHEN 'reverse' THEN -COALESCE(l.minutes, 0) ELSE 0 END) AS minute_net
            FROM session_deduction_ledger l
            JOIN ClassSession cs ON cs.id = l.class_session_id
            WHERE LOWER(cs.Status) = 'cancelled'
            GROUP BY l.student_class_id, l.class_session_id
        ) b
        LEFT JOIN StudentClass sc ON sc.ID = b.student_class_id
        WHERE b.whole_net > 0 OR b.minute_net > 0
        SQL;

    // The billing engine can fall back to a house default. A default is not
    // evidence for reconciling a whole lesson against a minute reversal.
    private function hasRecordedUnit(StudentClass $course): bool
    {
        return (int) $course->SessionDuration >= 1
            || (config('perfflags.actual_duration_deduction_enabled', false)
                && $course->isActualDurationBasis()
                && $course->resolvedStandardLessonMinutes() !== null);
    }

    /** @return array{mismatch_count:int, unevaluated:int, truncated:bool} */
    public function run(): array
    {
        $charged = $unknown = [];
        foreach (DB::cursor(self::SQL) as $row) {
            $lesson = (int) $row->class_session_id;
            if (isset($charged[$lesson])) {
                continue;
            }

            $whole = (int) $row->whole_net;
            $minutes = (int) $row->minute_net;
            // Only opposing signs need the unit. Missing metadata must not hide a
            // known package debit, a pure minute balance or a pure whole debit.
            if ($whole < 0 || $minutes < 0) {
                $course = (new StudentClass())->setRawAttributes((array) $row);
                if ($row->course_id === null || !$this->hasRecordedUnit($course)) {
                    $unknown[$lesson] = true;
                    continue;
                }
                if ($whole * SessionDeductionService::billingStandardMinutes($course) + $minutes <= 0) {
                    continue;
                }
            }
            $charged[$lesson] = true;
            unset($unknown[$lesson]);
        }

        return ['mismatch_count' => count($charged), 'unevaluated' => count($unknown), 'truncated' => false];
    }
}
