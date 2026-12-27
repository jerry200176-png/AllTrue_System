<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\StudentClass;
use App\Services\Communication\ClosedCourseReminderCensus;
use App\Services\Billing\InvoiceAmountParityCensus;
use App\Services\Billing\PackageMonthBillLineCensus;
use App\Services\Billing\PackagePaidFlagInvoiceCensus;
use App\Services\Billing\PaidFlagInvoiceMismatch;
use App\Services\CrossContractSubjects;
use App\Services\HeldClassSessionOverlap;
use App\Services\LessonBalanceMemberCensus;
use App\Services\LessonBalanceSingleCensus;
use App\Services\Scheduling\ContractScheduleCensus;
use App\Services\Scheduling\ContractScheduleUsedUpCensus;
use App\Services\Scheduling\TeacherCapacityCensus;
use App\Services\Scheduling\ScheduleTeacherParityCensus;
use App\Services\Scheduling\PastUnmarkedLessonCensus;
use App\Services\ScheduleGuardService;
use App\Services\SharedPackagePlanningService;
use App\Services\SubstituteScheduleService;
use App\Support\AppClockSql;
use App\Support\AttendanceStatus;
use App\Support\ContractPeriod;
use App\Support\SchedulerEvidence;
use App\Support\SessionStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Bug-termination gate (#1080).
 *
 * The in-app bug "infinite loop" recurs because the same divergence generators stay live
 * while individual user-cases are patched. This command turns every recurring bug into a
 * machine-checkable **reproduction query** and runs them against production:
 *
 *   - `enforced` conditions are bugs already verified FIXED (count must stay 0). If one
 *     regresses (count > 0) the command exits non-zero — the auto-reopen / alert signal,
 *     so "PR merged" can never again be mistaken for "verified absent in production".
 *   - non-enforced conditions are KNOWN-OPEN divergences (owner-gated fixes #1062/#957/#964);
 *     reported with their tracking issue so "production state vs bug state" is measurable nightly.
 *
 * Read-only: only SELECT. Scheduled nightly (Kernel) — feeds #904 recurrence report.
 * `screen_amount_vs_resolver` (#4991 item 2) is counted by InvoiceAmountParityCensus instead of one COUNT(*); its JSON row
 * carries `unevaluated`, `census_error` and a `detail` (per campus, per type, named exclusions, truncated flag).
 * `lesson_teacher_disagreement` (#4991 item 7) is counted the same way by ScheduleTeacherParityCensus.
 */
class VerifyBugReproductions extends Command
{
    protected $signature = 'bugs:verify-reproductions {--json : Emit JSON instead of a table}';

    protected $description = 'Run every recurring bug reproduction query against production; fail if a FIXED bug regresses (#1080).';

    /** @return string SQL for `scheduled_lesson_off_fixed_slot` (#6590 item 10). MySQL: slot weekday 1..7 (7 = Sunday), DAYOFWEEK 1 = Sunday. */
    private static function scheduledLessonOffFixedSlotSql(): string
    {
        $hm = static fn (string $col): string => "SUBSTRING(IF(INSTR(TRIM($col), ':') = 2, CONCAT('0', TRIM($col)), TRIM($col)), 1, 5)";
        $complete = [];
        $matches = [];
        foreach (['', '1', '2', '3', '4', '5', '6'] as $n) {
            $w = "sc.`week$n`";
            $t = "sc.`time$n`";
            $hasWeek = "COALESCE($w, 0) <> 0";
            $hasTime = "TRIM(COALESCE($t, '')) <> ''";
            $complete[] = "(($hasWeek) = ($hasTime))";
            $matches[] = "($hasWeek AND $hasTime AND MOD($w, 7) = DAYOFWEEK(cs.SessionDate) - 1 AND {$hm($t)} = SUBSTRING(cs.StartTime, 1, 5))";
        }

        // Only a lesson the fixed slot itself produced counts: a series lesson freezes both original values on creation
        // (ClassSessionMaterializationService), and an unmoved one still sits on them. Extra bookings and old rows carry
        // NULL originals, so nothing says the fixed slot made them and they are not counted. Manual-policy courses are out.
        return "SELECT COUNT(*) AS c FROM ClassSession cs
                JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                WHERE cs.SessionDate >= CAST(:app_today AS DATE)
                  AND LOWER(TRIM(COALESCE(cs.Status, ''))) = 'scheduled'
                  AND COALESCE(cs.IsContractException, 0) = 0
                  AND cs.OriginalSessionDate = cs.SessionDate AND cs.OriginalStartTimeHM = SUBSTRING(cs.StartTime, 1, 5)
                  AND COALESCE(NULLIF(TRIM(sc.scheduling_policy), ''), 'auto_recurrence') = 'auto_recurrence'
                  AND COALESCE(sc.Stop, 0) = 0 AND sc.ScheduleMode = 'count' AND sc.ClassType = 'one_on_one'
                  AND COALESCE(sc.PackageID, 0) = 0
                  AND " . implode(' AND ', $complete) . "
                  AND (" . implode(' OR ', array_map(static fn ($n) => "(COALESCE(sc.`week$n`, 0) <> 0)", ['', '1', '2', '3', '4', '5', '6'])) . ")
                  AND NOT (" . implode(' OR ', $matches) . ')';
    }

    /**
     * @return list<array{key:string,label:string,issue:string,enforced:bool,sql?:string,census?:class-string}>
     */
    private function conditions(): array
    {
        $fillableStatuses = implode(",", array_map(
            static fn (string $status): string => "'" . addslashes($status) . "'",
            AttendanceStatus::requiresLogSessionStatuses()
        ));
        $quoted = static fn (array $values): string => implode(',', array_map(
            static fn (string $v): string => "'" . addslashes($v) . "'",
            $values
        ));
        $freeingStatuses = $quoted(SessionStatus::futureReservationExclusionStatuses());
        $usageLocks = $quoted(StudentClass::USAGE_LOCK_CLOSURES);
        // Shared by the two lesson-vs-bill shapes below (aliases cs / sc / i).
        $monthlyTaught = "sc.ScheduleMode = 'date' AND COALESCE(sc.PackageID, 0) = 0 AND LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> 'tutoring'
            AND COALESCE(sc.closed_reason, '') NOT IN ('waived', 'refunded')
            AND LOWER(COALESCE(cs.Status, '')) IN ('attended', 'completed', 'late')";
        $liveBill = "(i.Status IS NULL OR i.Status NOT IN ('void', 'cancelled'))";
        // Line ownership as BillingPeriod::datesCoveredByBills: a line linked to any contract of the same student and subject (under any
        // bill header), else the lone unowned line of a bill headed by one of them.
        $mine = "(SELECT sib.ID FROM StudentClass sib WHERE sib.StudentID = sc.StudentID AND sib.SubjectID = sc.SubjectID)";
        $ownLine = "(ii.StudentClassID IN {$mine} OR (COALESCE(ii.StudentClassID, 0) = 0 AND i.StudentClassID IN {$mine}
            AND (SELECT COUNT(*) FROM InvoiceItem x WHERE x.InvoiceID = i.id) = 1))";
        return [
            [
                'key' => 'attended_session_without_learning_record',
                'label' => 'Attended sessions with no LearningRecord (teacher cannot submit 評量)',
                'issue' => '#1078/#188', 'enforced' => true,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs
                          JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                          WHERE LOWER(cs.Status) IN ({$fillableStatuses})
                            AND CONCAT(cs.SessionDate, ' ', COALESCE(cs.StartTime, '00:00:00')) <= CAST(:app_now AS DATETIME)
                            AND NOT EXISTS (SELECT 1 FROM LearningRecord lr
                                            WHERE lr.ClassSessionID = cs.id AND lr.VoidedAt IS NULL)",
            ],
            [
                'key' => 'leave_session_with_live_learning_record',
                'label' => 'Leave sessions carrying a live LearningRecord (wrongly in 待審核評量)',
                'issue' => '#170', 'enforced' => true,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs
                          WHERE LOWER(cs.Status) IN ('leave','leave_adjusted')
                            AND EXISTS (SELECT 1 FROM LearningRecord lr
                                        WHERE lr.ClassSessionID = cs.id AND lr.VoidedAt IS NULL
                                          AND LOWER(lr.Status) <> 'approved'
                                          )",
            ],
            [
                'key' => 'stranded_prepaid_course',
                'label' => 'Active count-mode course, remaining>0, no upcoming session (stranded)',
                'issue' => '#1062', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM StudentClass sc
                          WHERE (sc.Stop = 0 OR sc.Stop IS NULL) AND sc.ScheduleMode = 'count'
                            AND sc.RemainingSessions > 0
                            AND NOT EXISTS (SELECT 1 FROM ClassSession cs
                                            WHERE cs.StudentClassID = sc.ID AND cs.SessionDate >= CAST(:app_today AS DATE)
                                              AND LOWER(cs.Status) NOT IN ('cancelled','voided'))",
            ],
            [
                'key' => 'duplicate_session_same_slot',
                'label' => 'Duplicate non-cancelled ClassSession for same (course,date,start)',
                'issue' => '#957/#173', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT 1 FROM ClassSession cs WHERE LOWER(cs.Status) NOT IN ('cancelled','voided')
                            GROUP BY cs.StudentClassID, cs.SessionDate, SUBSTRING(cs.StartTime, 1, 5)
                            HAVING COUNT(*) > 1) d",
            ],
            [
                'key' => 'cross_sc_duplicate_attended_slot',
                'label' => 'Same student attended/completed twice in one slot across two contracts (cross-SC)',
                'issue' => '#1130/#173', 'enforced' => false,
                // Same slots as the original COUNT(*). A missing subject must not drop a lesson,
                // and MIN ignores NULL unless we explicitly map an unresolved reference to zero.
                'sql' => "SELECT COUNT(DISTINCT cs.StudentClassID) AS course_count,
                                 COUNT(DISTINCT sub.id) AS subject_count,
                                 MIN(COALESCE(sub.id, 0)) AS min_subject,
                                 MIN(COALESCE(sc.PackageID, 0)) AS min_package,
                                 MAX(COALESCE(sc.PackageID, 0)) AS max_package
                            FROM ClassSession cs
                            JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                            LEFT JOIN Subject sub ON sub.id = sc.SubjectID
                            WHERE LOWER(cs.Status) IN ('attended','completed')
                            GROUP BY sc.StudentID, cs.SessionDate, SUBSTRING(cs.StartTime, 1, 5)
                            HAVING COUNT(*) > 1 AND COUNT(DISTINCT cs.StudentClassID) > 1",
            ],
            [
                'key' => 'remaining_sessions_diverges_from_derived',
                'label' => 'Stored RemainingSessions <> SessionCount - UsedSessions (count truth)',
                'issue' => '#964/#172', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM StudentClass sc
                          WHERE sc.ScheduleMode = 'count'
                            AND sc.SessionCount IS NOT NULL AND sc.RemainingSessions IS NOT NULL
                            AND sc.UsedSessions IS NOT NULL
                            AND sc.RemainingSessions <> (sc.SessionCount - sc.UsedSessions)",
            ],
            [
                'key' => 'package_over_debit',
                'label' => 'Shared packages whose ledger used > taught + absent lessons (#4455 over-debit class)',
                'issue' => '#4659/#4455', 'enforced' => true,
                // Same lesson count as scripts/probes/inapp-package-ledger-probe.php (group types debit one slot, others one per lesson).
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT l.package_id, -SUM(l.delta) AS used FROM package_session_ledger l GROUP BY l.package_id HAVING -SUM(l.delta) > 0) u
                          JOIN course_packages p ON p.id = u.package_id
                          WHERE u.used > (
                            SELECT COUNT(DISTINCT CASE WHEN p.class_type IN ('one_on_two','one_on_three','one_on_many','tutoring')
                                                       THEN CONCAT(cs.SessionDate, ' ', SUBSTRING(cs.StartTime, 1, 5)) ELSE CONCAT('s', cs.id) END)
                            FROM StudentClass sc JOIN ClassSession cs ON cs.StudentClassID = sc.ID
                            WHERE sc.PackageID = u.package_id
                              AND LOWER(cs.Status) IN ('attended','completed','late','absent'))",
            ],
            [
                'key' => 'session_debited_twice',
                'label' => 'Same session debited more than once on one package ledger or one course ledger',
                'issue' => '#4659/#4455', 'enforced' => true,
                'sql' => "SELECT (SELECT COUNT(*) FROM (
                                    SELECT 1 FROM package_session_ledger WHERE class_session_id IS NOT NULL
                                    GROUP BY package_id, class_session_id HAVING SUM(delta) < -1) a)
                               + (SELECT COUNT(*) FROM (
                                    SELECT 1 FROM session_deduction_ledger WHERE class_session_id IS NOT NULL
                                    GROUP BY student_class_id, class_session_id
                                    HAVING SUM(CASE event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END) > 1) b) AS c",
            ],
            [
                'key' => 'shared_pool_member_generation_stopped',
                'label' => 'Running shared-pool members taught in the last 21 days with no upcoming lesson while the pool ledger still has lessons',
                'issue' => '#5151/#4991', 'enforced' => false,
                // The pool ledger is the authority for what is left (SharedPackagePlanningService); the member's own counter is not read.
                // Counts both a generator that stopped early and a sibling course holding every lesson the pool has left.
                'sql' => "SELECT COUNT(*) AS c FROM StudentClass sc
                          JOIN course_packages p ON p.id = sc.PackageID
                          WHERE (sc.Stop = 0 OR sc.Stop IS NULL) AND sc.ScheduleMode = 'count'
                            AND COALESCE(sc.scheduling_policy, 'auto_recurrence') <> 'manual_occurrence'
                            AND p.billing_mode = 'count'
                            AND (SELECT COUNT(*) FROM StudentClass m
                                 WHERE m.PackageID = p.id AND (m.Stop = 0 OR m.Stop IS NULL)) > 1
                            AND CAST(p.total_sessions AS SIGNED) + COALESCE((SELECT SUM(l.delta) FROM package_session_ledger l
                                                                             WHERE l.package_id = p.id), 0) > 0
                            AND EXISTS (SELECT 1 FROM ClassSession cs
                                        WHERE cs.StudentClassID = sc.ID
                                          AND cs.SessionDate >= DATE_SUB(CAST(:app_today AS DATE), INTERVAL 21 DAY) AND cs.SessionDate < CAST(:app_today AS DATE)
                                          AND LOWER(cs.Status) NOT IN ('cancelled','voided'))
                            AND NOT EXISTS (SELECT 1 FROM ClassSession cs
                                            WHERE cs.StudentClassID = sc.ID AND cs.SessionDate >= CAST(:app_today AS DATE)
                                              AND LOWER(cs.Status) NOT IN ('cancelled','voided'))",
            ],
            [
                'key' => 'unpaid_charge_vs_rate_count',
                'label' => 'Unpaid count-mode contracts whose Charge is >5x off Rate x count (4050/4051 class, #4138)',
                'issue' => '#4659/#4138', 'enforced' => true,
                // Rate x count as in production-case-dump `charge_vs_rate_count` (hour-rated: Rate x hours); package members excluded.
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT sc.Charge AS charge, sc.Rate * (CASE WHEN LOWER(TRIM(COALESCE(sc.rate_unit, 'session'))) = 'hour'
                                   THEN COALESCE(NULLIF(sc.TotalHours, 0), ROUND(sc.SessionCount * GREATEST(30, COALESCE(sc.SessionDuration, 120)) / 60))
                                   ELSE sc.SessionCount END) AS rate_count
                            FROM StudentClass sc
                            WHERE sc.ScheduleMode = 'count' AND (sc.Stop = 0 OR sc.Stop IS NULL) AND COALESCE(sc.Paid, 0) = 0
                              AND LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> 'tutoring'
                              AND sc.PackageID IS NULL AND sc.Rate > 0 AND sc.SessionCount > 0) t
                          WHERE COALESCE(t.charge, 0) * 5 < t.rate_count OR COALESCE(t.charge, 0) > t.rate_count * 5",
            ],
            [
                'key' => 'paid_flag_vs_invoice',
                'label' => 'Active contracts where Paid=1 beside an open positive invoice, or Paid=0 with every positive invoice fully paid (G-009)',
                'issue' => '#4659/G-009', 'enforced' => true,
                // Payment rows are the truth: Invoice::netPaidSql(). A bill names the course on its header or on a line
                // (InvoiceItem.StudentClassID). Package members are skipped (their package owns the paid flag).
                // The predicate lives in PaidFlagInvoiceMismatch; the read-only row dump (production-case-dump case
                // `paid_flag_vs_invoice_rows`, encrypted artifact, IDs and booleans only) names the rows this counts (#5187).
                // No `sql`: PaidFlagInvoiceMismatch::run() leaves out side-B contracts the resolver holds for review.
                'census' => PaidFlagInvoiceMismatch::class,
            ],
            [
                'key' => 'package_paid_flag_vs_invoice',
                'label' => 'Session package payment flags versus net receipts on positive live bills (one per package, observation only)',
                'issue' => '#6590', 'enforced' => false,
                'census' => PackagePaidFlagInvoiceCensus::class,
            ],
            [
                // No `sql`: counted by InvoiceAmountParityCensus. Reported first; enforce after 14 nights at 0 (#4991 item 2).
                'key' => 'screen_amount_vs_resolver',
                'label' => 'Live bills whose header, line items and the amount the screens show (resolver) do not agree',
                'issue' => '#4991/#3521', 'enforced' => false,
                'census' => InvoiceAmountParityCensus::class,
            ],
            [
                // No `sql`: counted by ScheduleTeacherParityCensus. Reported first; enforce after 14 nights at 0 (#4991 item 7).
                'key' => 'lesson_teacher_disagreement',
                'label' => 'Taught lessons (last 35 days) whose evaluation author is not the teacher the schedule resolver names',
                'issue' => '#4991/#4901', 'enforced' => false,
                'census' => ScheduleTeacherParityCensus::class,
            ],
            [
                // Observe-only (never enforced): allowed by Founder decision #5198 option A; ids per campus via sessions:census-before-contract-start.
                'key' => 'lesson_before_contract_start',
                'label' => 'Lessons dated before their contract StartDate (allowed; shown as 合約期間外, in-app #536)',
                'issue' => '#5198', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                          WHERE " . ContractPeriod::SQL_BEFORE_START . " AND LOWER(COALESCE(cs.Status, '')) NOT IN ('cancelled', 'voided')",
            ],
            [
                // #4991 line 3: ScheduleGuardService counts every live lesson of a running (Stop = 0) course as taken,
                // but a usage-locked course (StudentClass::isUsageSettlementLocked) can never teach it, so the slot is
                // blocked for nobody. Legacy closures outside the lock (settled, completed, settled_pending) are not counted.
                // Reported first; enforce after 14 nights at 0.
                'key' => 'seat_held_by_finished_contract',
                'label' => 'Upcoming lessons of a usage-locked running course that still block the teacher, room and student slot',
                'issue' => '#4991', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                          WHERE (sc.Stop = 0 OR sc.Stop IS NULL)
                            AND (sc.settlement_locked_at IS NOT NULL OR sc.closed_reason IN ({$usageLocks}))
                            AND cs.SessionDate >= CAST(:app_today AS DATE)
                            AND LOWER(COALESCE(cs.Status, '')) NOT IN ({$freeingStatuses})",
            ],
            [
                // Founder 2026-11-28 (monthly billing: "charged twice or missed?"): candidates only, a person decides.
                // One student + subject + month on two live positive bills. A catch-up bill beside the month's own bill
                // is counted too; that is the point of looking. A bill counts for the contract it heads and for each contract
                // on its lines (shared bill); two lines of one bill are one bill. Observe-only: never enforced.
                'key' => 'monthly_period_billed_twice',
                'label' => 'Monthly contracts: one student, subject and billing month on more than one live bill (possible double charge)',
                'issue' => '#5708', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT sc.StudentID, sc.SubjectID, b.billing_period
                            FROM (SELECT i.id, i.StudentID, i.billing_period, i.StudentClassID AS course_id FROM Invoice i
                                  WHERE i.billing_period IS NOT NULL AND i.TotalAmount > 0
                                    AND (i.Status IS NULL OR i.Status NOT IN ('void', 'cancelled'))
                                  UNION
                                  SELECT i.id, i.StudentID, i.billing_period, ii.StudentClassID FROM Invoice i
                                  JOIN InvoiceItem ii ON ii.InvoiceID = i.id
                                  WHERE i.billing_period IS NOT NULL AND i.TotalAmount > 0
                                    AND (i.Status IS NULL OR i.Status NOT IN ('void', 'cancelled'))) b
                            JOIN StudentClass sc ON sc.ID = b.course_id
                            WHERE sc.ScheduleMode = 'date' AND b.StudentID = sc.StudentID
                            GROUP BY sc.StudentID, sc.SubjectID, b.billing_period HAVING COUNT(DISTINCT b.id) > 1) t",
            ],
            [
                // A finished month (from 2026-08, when bills started to carry their month) in which a priced monthly
                // contract taught a lesson but has no live bill labelled with that month. A bill labelled with the
                // neighbouring month that covers the lesson by date is counted too (label mismatch). A bill counts for a contract it
                // heads or names on a line (shared bill). Observe-only.
                'key' => 'monthly_lessons_without_bill',
                'label' => 'Monthly contracts: finished months with a taught lesson and no live bill for that month (possible missed charge)',
                'issue' => '#5708', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT cs.StudentClassID, DATE_FORMAT(cs.SessionDate, '%Y-%m') AS ym
                            FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                            WHERE sc.ScheduleMode = 'date' AND COALESCE(sc.PackageID, 0) = 0
                              AND LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> 'tutoring'
                              AND (COALESCE(sc.Charge, 0) > 0 OR COALESCE(sc.Rate, 0) > 0)
                              AND COALESCE(sc.closed_reason, '') NOT IN ('waived', 'refunded')
                              AND LOWER(COALESCE(cs.Status, '')) IN ('attended', 'completed', 'late')
                              AND cs.SessionDate >= '2026-08-01'
                              AND cs.SessionDate < DATE_FORMAT(CAST(:app_today AS DATE), '%Y-%m-01')
                              AND NOT EXISTS (SELECT 1 FROM Invoice i WHERE (i.StudentClassID = cs.StudentClassID
                                  OR EXISTS (SELECT 1 FROM InvoiceItem ii WHERE ii.InvoiceID = i.id AND ii.StudentClassID = cs.StudentClassID))
                                AND (i.Status IS NULL OR i.Status NOT IN ('void', 'cancelled'))
                                AND i.billing_period = DATE_FORMAT(cs.SessionDate, '%Y-%m'))
                            GROUP BY cs.StudentClassID, DATE_FORMAT(cs.SessionDate, '%Y-%m')) t",
            ],
            [
                // in-app #607 (#5702): a taught lesson of a monthly contract dated before its StartDate that no live bill's dated
                // line covers. Billing bounds a month by the contract, so nothing could collect it. Observe-only.
                'key' => 'lesson_before_start_unbilled',
                'label' => 'Monthly contracts: taught lessons dated before the contract start that no bill line covers',
                'issue' => '#5702', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                          WHERE {$monthlyTaught} AND " . ContractPeriod::SQL_BEFORE_START . "
                            AND NOT EXISTS (SELECT 1 FROM InvoiceItem ii JOIN Invoice i ON i.id = ii.InvoiceID
                              WHERE {$liveBill} AND {$ownLine}
                                AND DATE(cs.SessionDate) BETWEEN DATE(ii.PeriodStart) AND DATE(ii.PeriodEnd))",
            ],
            [
                // in-app #608 (#5703): a taught lesson inside the contract dates that no live bill covers (dated line holding the
                // day; a bill with no dated line covers its billing_period month), in a month that already has a bill (labelled
                // with it, or a line overlapping it). No second bill is opened for that month, so it needs a person. Observe-only.
                'key' => 'lesson_uncovered_in_billed_month',
                'label' => 'Monthly contracts: taught lessons left out of the bill of a month that already has one',
                'issue' => '#5703', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                          WHERE {$monthlyTaught} AND sc.StartDate IS NOT NULL AND sc.EndDate IS NOT NULL
                            AND DATE(cs.SessionDate) BETWEEN DATE(sc.StartDate) AND DATE(sc.EndDate)
                            AND NOT EXISTS (SELECT 1 FROM InvoiceItem ii JOIN Invoice i ON i.id = ii.InvoiceID
                              WHERE {$liveBill} AND {$ownLine}
                                AND DATE(cs.SessionDate) BETWEEN DATE(ii.PeriodStart) AND DATE(ii.PeriodEnd))
                            AND NOT EXISTS (SELECT 1 FROM Invoice i WHERE i.StudentClassID IN {$mine} AND {$liveBill}
                              AND i.billing_period = DATE_FORMAT(cs.SessionDate, '%Y-%m') AND NOT EXISTS (SELECT 1 FROM InvoiceItem ii
                                WHERE ii.InvoiceID = i.id AND ii.PeriodStart IS NOT NULL AND ii.PeriodEnd IS NOT NULL))
                            AND (EXISTS (SELECT 1 FROM Invoice i WHERE i.StudentClassID IN {$mine} AND {$liveBill}
                                AND i.billing_period = DATE_FORMAT(cs.SessionDate, '%Y-%m'))
                              OR EXISTS (SELECT 1 FROM InvoiceItem ii JOIN Invoice i ON i.id = ii.InvoiceID WHERE {$liveBill} AND {$ownLine}
                                AND DATE(ii.PeriodStart) <= LAST_DAY(cs.SessionDate) AND DATE(ii.PeriodEnd) >= DATE_FORMAT(cs.SessionDate, '%Y-%m-01')))",
            ],
            [
                'key' => 'past_unmarked_lesson',
                'label' => 'Past scheduled lessons still awaiting reconciliation on active or stopped contracts',
                'issue' => '#6590', 'enforced' => false,
                'census' => PastUnmarkedLessonCensus::class,
            ],
            [
                // in-app #619 (#5803): a raise of a package total or lesson count filled the empty past weekly slots of a course
                // that already had lessons as `completed` lessons nobody took (a payable status; they also make the course look
                // full). #5821 stops new ones; this counts the rows still there and unmarked. A course created with a past start
                // date back-fills on purpose (#4757): there no lesson row is older than the batch. Observe-only.
                'key' => 'backfilled_past_lesson_unmarked',
                'label' => 'Completed lessons the system back-filled into the past of a course that already had lessons, still unmarked',
                'issue' => '#5803', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs
                          WHERE cs.Status = 'completed' AND cs.Note = '系統補建堂次（增加已購堂數）'
                            AND cs.updated_at = cs.created_at AND DATE(cs.created_at) > DATE(cs.SessionDate)
                            AND EXISTS (SELECT 1 FROM ClassSession o WHERE o.StudentClassID = cs.StudentClassID AND o.id <> cs.id
                                        AND o.created_at < DATE_SUB(cs.created_at, INTERVAL 60 SECOND))",
            ],
            [
                // in-app #635 (#5866): the monthly_lessons_without_bill shape for a member of an unpaid monthly package. Its Charge is 0, so closing it
                // writes `settled`, no bill exists and 待收 never lists it. Observe-only until the collection rule is decided.
                'key' => 'monthly_package_lessons_without_bill',
                'label' => 'Monthly package members: finished months with a taught lesson and no live bill (not listed for collection)',
                'issue' => '#5866', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT cs.StudentClassID, DATE_FORMAT(cs.SessionDate, '%Y-%m') AS ym
                            FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
                            JOIN course_packages cp ON cp.id = sc.PackageID
                            WHERE sc.ScheduleMode = 'date' AND COALESCE(cp.paid, 0) = 0
                              AND LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> 'tutoring'
                              AND COALESCE(sc.Rate, 0) > 0 AND COALESCE(sc.Paid, 0) = 0
                              AND COALESCE(sc.closed_reason, '') NOT IN ('waived', 'refunded')
                              AND LOWER(COALESCE(cs.Status, '')) IN ('attended', 'completed', 'late')
                              AND cs.SessionDate >= '2026-08-01'
                              AND cs.SessionDate < DATE_FORMAT(CAST(:app_today AS DATE), '%Y-%m-01')
                              AND NOT EXISTS (SELECT 1 FROM Invoice i WHERE (i.StudentClassID = cs.StudentClassID
                                  OR EXISTS (SELECT 1 FROM InvoiceItem ii WHERE ii.InvoiceID = i.id AND ii.StudentClassID = cs.StudentClassID))
                                AND (i.Status IS NULL OR i.Status NOT IN ('void', 'cancelled'))
                                AND i.billing_period = DATE_FORMAT(cs.SessionDate, '%Y-%m'))
                            GROUP BY cs.StudentClassID, DATE_FORMAT(cs.SessionDate, '%Y-%m')) t",
            ],
            [
                'key' => 'package_month_bill_line_vs_held_lessons',
                'label' => 'Issued monthly package bill lines whose amounts differ from current held lessons',
                'issue' => '#5875',
                'enforced' => false,
                'census' => PackageMonthBillLineCensus::class,
            ],
            [
                // #5930 (course 5197): the first bill of a count course is issued at the contract Charge of that moment. When the
                // fee is then lowered to what was received, the bill keeps the old total and the course shows a balance nobody owes;
                // a campus that could not correct the bill closed the course instead. Observe-only: staff fix each with 更正帳單.
                'key' => 'count_bill_above_charge_paid_in_full',
                'label' => 'Count courses whose live header-only bill is above the contract fee while the fee itself is fully received',
                'issue' => '#5930', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM Invoice i JOIN StudentClass sc ON sc.ID = i.StudentClassID
                          WHERE COALESCE(sc.ScheduleMode, 'count') <> 'date' AND COALESCE(sc.PackageID, 0) = 0
                            AND COALESCE(i.Status, '') <> 'void' AND COALESCE(sc.Charge, 0) > 0
                            AND i.TotalAmount > sc.Charge AND " . Invoice::netPaidSql('i') . " = sc.Charge
                            AND NOT EXISTS (SELECT 1 FROM InvoiceItem it WHERE it.InvoiceID = i.id)",
            ],
            [
                // in-app #650/#651: a deleted course left its schedule rows, which kept the teacher's slot taken.
                // The delete now removes them; this counts rows any other path still leaves behind. Observe-only.
                'key' => 'schedule_row_without_course',
                'label' => 'Schedule rows whose course no longer exists',
                'issue' => '#6048', 'enforced' => false,
                'sql' => ScheduleGuardService::ORPHAN_SCHEDULE_ROWS_SQL,
            ],
            [
                // Third teacher report at one campus before anyone counted: 60 lessons in 13 plans (2026-12-23).
                'key' => 'pool_lesson_taught_by_other_subject_teacher',
                'label' => 'Shared-plan lessons the other subject\'s teacher stands in for (still filed under the first subject)',
                'issue' => '#6525', 'enforced' => false,
                'sql' => SubstituteScheduleService::POOL_OTHER_SUBJECT_SUBSTITUTE_SQL,
            ],
            [
                'key' => 'contract_schedule_occupancy',
                'label' => 'Standalone count contracts above or below purchased lessons (includes unfilled capacity)',
                'issue' => '#6188/#4991', 'enforced' => false,
                'census' => ContractScheduleCensus::class,
            ],
            [
                'key' => 'closed_course_in_reminders',
                'label' => 'Terminally closed courses improperly remaining in renewal packages or director inbox (owed debt tracked separately)',
                'issue' => '#6187', 'enforced' => false,
                'census' => ClosedCourseReminderCensus::class,
            ],
            [
                'key' => 'taught_session_end_not_after_start',
                'label' => 'Taught lessons whose end time is not after the start time (payroll hours come out zero or negative)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs
                          WHERE LOWER(cs.Status) IN ('attended','completed','late')
                            AND cs.StartTime IS NOT NULL AND cs.StartTime <> ''
                            AND cs.EndTime IS NOT NULL AND cs.EndTime <> ''
                            AND SUBSTRING(cs.EndTime, 1, 5) <= SUBSTRING(cs.StartTime, 1, 5)",
            ],
            [
                // #6590 item 4 (other half): end after start but implausibly long, the usual typo for a wrong end time.
                'key' => 'taught_session_over_five_hours',
                'label' => 'Taught lessons longer than 5 hours (end after start; a mistyped end time inflates payroll hours)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs
                          WHERE LOWER(cs.Status) IN ('attended','completed','late')
                            AND cs.StartTime IS NOT NULL AND cs.StartTime <> ''
                            AND cs.EndTime IS NOT NULL AND cs.EndTime <> ''
                            AND SUBSTRING(cs.EndTime, 1, 5) > SUBSTRING(cs.StartTime, 1, 5)
                            AND TIME_TO_SEC(SUBSTRING(cs.EndTime, 1, 5)) - TIME_TO_SEC(SUBSTRING(cs.StartTime, 1, 5)) > 18000",
            ],
            [
                'key' => 'taught_session_without_sign_in',
                'label' => 'Taught lessons (since 2026-12-01, older than 2 days) with no live sign-in record (part-time hours may be missed; not a full payroll audit)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession cs
                          WHERE LOWER(cs.Status) IN ('attended','completed','late')
                            AND cs.SessionDate >= '2026-12-01'
                            AND cs.SessionDate < DATE_SUB(CAST(:app_today AS DATE), INTERVAL 2 DAY)
                            AND NOT EXISTS (SELECT 1 FROM StudentSingIn si
                                            WHERE si.ClassSessionID = cs.id AND si.VoidedAt IS NULL)",
            ],
            [
                'key' => 'invoice_net_payment_out_of_range',
                'label' => 'Live invoices whose applied balance (positive non-void rows minus every reversal, same rule as Invoice::netPaidSql but not clamped at zero) is below zero or above the bill total',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM Invoice i
                          JOIN (SELECT p.InvoiceID, SUM(CASE WHEN p.Amount > 0 AND COALESCE(p.Method, '') <> 'void' THEN p.Amount
                                                           WHEN p.Amount < 0 OR p.Method = 'void' THEN -ABS(p.Amount) ELSE 0 END) AS net
                                     FROM Payment p GROUP BY p.InvoiceID) np ON np.InvoiceID = i.id
                          WHERE {$liveBill} AND (np.net < 0 OR np.net > i.TotalAmount)",
            ],
            [
                'key' => 'cancelled_session_with_net_debit',
                'label' => 'Distinct cancelled lessons that still carry a net debit on a shared-package ledger (delta sum below zero) or a course deduction ledger (net minutes above zero when every event records minutes; otherwise only the deduct/reverse event count, so a NULL-minutes event, which means a whole lesson, is not converted: a minute difference mixed with NULL is NOT covered, follow-up in #6590)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT l.class_session_id FROM package_session_ledger l
                            JOIN ClassSession cs ON cs.id = l.class_session_id
                            WHERE LOWER(cs.Status) = 'cancelled'
                            GROUP BY l.package_id, l.class_session_id HAVING SUM(l.delta) < 0
                            UNION
                            SELECT l.class_session_id FROM session_deduction_ledger l
                            JOIN ClassSession cs ON cs.id = l.class_session_id
                            WHERE LOWER(cs.Status) = 'cancelled'
                            GROUP BY l.student_class_id, l.class_session_id
                            HAVING IF(SUM(l.minutes IS NULL) = 0,
                                      SUM(CASE l.event_type WHEN 'deduct' THEN l.minutes WHEN 'reverse' THEN -l.minutes ELSE 0 END),
                                      SUM(CASE l.event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END)) > 0) u",
            ],
            [
                // in-app #685: that extra lesson kept the student's new contract out of the slot (student_slot_conflict).
                // contract_schedule_occupancy sums it with contracts below their count, and reads one-on-one only.
                'key' => 'used_up_contract_with_future_lesson',
                'label' => 'Open standalone count contracts, and shared lesson-count plans by the plan balance (`shared_plans` in detail), with no lessons left that still hold a scheduled lesson from today on',
                'issue' => '#6576', 'enforced' => false,
                'census' => ContractScheduleUsedUpCensus::class,
            ],
            [
                // remaining_sessions_diverges_from_derived compares two stored columns; this one compares with the lesson records.
                'key' => 'single_contract_balance_vs_recount',
                'label' => 'Active standalone count contracts whose stored lessons left differ from the recount of their records',
                'issue' => '#6612', 'enforced' => false,
                'census' => LessonBalanceSingleCensus::class,
            ],
            [
                'key' => 'plan_member_balance_vs_plan',
                'label' => 'Active shared-plan members whose own stored lessons left are filled and differ from the plan (misleads a screen that reads the column)',
                'issue' => '#6612', 'enforced' => false,
                'census' => LessonBalanceMemberCensus::class,
            ],
            [
                // #6590 item 2: broader than count_bill_above_charge_paid_in_full (which only catches bill > charge when the fee
                // itself is fully paid). Catches any standalone count course whose lone live, header-only, underpaid positive bill
                // belonging to the same student differs from StudentClass.Charge (either higher or lower). Observe-only.
                'key' => 'count_bill_total_vs_contract_charge',
                'label' => 'Standalone count courses with a single same-student live, header-only, not-yet-fully-paid positive bill whose total differs from the contract fee (payment rows are truth; overlaps count_bill_above_charge_paid_in_full)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM Invoice i
                          JOIN StudentClass sc ON sc.ID = i.StudentClassID AND i.StudentID = sc.StudentID
                          WHERE COALESCE(sc.ScheduleMode, 'count') <> 'date'
                            AND COALESCE(sc.PackageID, 0) = 0
                            AND LOWER(TRIM(COALESCE(sc.ClassType, ''))) <> 'tutoring'
                            AND COALESCE(sc.closed_reason, '') NOT IN ('waived', 'refunded')
                            AND COALESCE(sc.Charge, 0) > 0
                            AND LOWER(TRIM(COALESCE(i.Status, ''))) NOT IN ('void', 'cancelled', 'estimate')
                            AND COALESCE(i.TotalAmount, 0) > 0
                            AND ABS(i.TotalAmount - sc.Charge) >= 0.01
                            AND " . Invoice::netPaidSql('i') . " < i.TotalAmount
                            AND NOT EXISTS (SELECT 1 FROM InvoiceItem it WHERE it.InvoiceID = i.id)
                            AND NOT EXISTS (
                                SELECT 1 FROM Invoice i2
                                WHERE i2.id <> i.id
                                  AND i2.StudentID = sc.StudentID
                                  AND LOWER(TRIM(COALESCE(i2.Status, ''))) NOT IN ('void', 'cancelled', 'estimate')
                                  AND (i2.StudentClassID = sc.ID
                                       OR EXISTS (SELECT 1 FROM InvoiceItem ii2 WHERE ii2.InvoiceID = i2.id AND ii2.StudentClassID = sc.ID))
                            )",
            ],
            [
                // #6590 item 5: distinct lessons carrying more than one live student sign-in row.
                // Observe-only; voided rows and non-student PersonType rows are excluded.
                'key' => 'session_signed_in_twice',
                'label' => 'Distinct lessons with more than one live (non-voided) student sign-in record',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT si.ClassSessionID
                            FROM StudentSingIn si
                            JOIN ClassSession cs ON cs.id = si.ClassSessionID
                            WHERE si.VoidedAt IS NULL
                              AND LOWER(TRIM(COALESCE(NULLIF(si.PersonType, ''), 'student'))) IN ('student', 's')
                            GROUP BY si.ClassSessionID
                            HAVING COUNT(*) > 1
                          ) d",
            ],
            [
                'key' => 'teacher_tomorrow_capacity_conflict',
                'label' => 'Teachers with a cross-site clash or an impossible simultaneous load tomorrow (Taipei)',
                'issue' => '#6590', 'enforced' => false,
                'census' => TeacherCapacityCensus::class,
            ],
            [
                // #6665: the same query ClassSession's save guard refuses by, so this counts what predates or bypassed it.
                'key' => 'student_two_held_lessons_same_slot',
                'label' => 'Pairs of held lessons of one student that overlap in time, on any contracts (same-start subjects of one group plan excluded)',
                'issue' => '#6665', 'enforced' => false,
                'census' => HeldClassSessionOverlap::class,
            ],
            [
                // #6590 item 9: the future half of student_two_held_lessons_same_slot. One student booked into two scheduled
                // lessons that overlap from today on (any contracts). Two subjects of one group plan that start together are one
                // lesson (FR-003) and are not counted. Observe-only; a count of pairs.
                'key' => 'student_two_scheduled_lessons_overlap',
                'label' => 'Pairs of scheduled lessons from today on that one student has at overlapping times, on any contracts (same-start subjects of one group plan excluded)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM ClassSession a
                          JOIN StudentClass ac ON ac.ID = a.StudentClassID
                          JOIN StudentClass bc ON bc.StudentID = ac.StudentID
                          JOIN ClassSession b ON b.StudentClassID = bc.ID AND b.SessionDate = a.SessionDate AND b.id > a.id
                          WHERE a.SessionDate >= CAST(:app_today AS DATE)
                            AND LOWER(TRIM(COALESCE(a.Status, ''))) = 'scheduled'
                            AND LOWER(TRIM(COALESCE(b.Status, ''))) = 'scheduled'
                            AND SUBSTRING(b.StartTime, 1, 5) < SUBSTRING(a.EndTime, 1, 5)
                            AND SUBSTRING(b.EndTime, 1, 5) > SUBSTRING(a.StartTime, 1, 5)
                            AND NOT (COALESCE(ac.PackageID, 0) > 0
                                     AND COALESCE(bc.PackageID, 0) = COALESCE(ac.PackageID, 0)
                                     AND SUBSTRING(a.StartTime, 1, 5) = SUBSTRING(b.StartTime, 1, 5)
                                     AND EXISTS (SELECT 1 FROM course_packages gp WHERE gp.id = ac.PackageID
                                                 AND LOWER(TRIM(COALESCE(gp.class_type, ''))) IN ('" . implode("','", SharedPackagePlanningService::GROUP_CLASS_TYPES) . "')))",
            ],
            [
                // #6590 item 10: after a fixed weekly slot is changed, scheduled lessons from today on that still sit on the old
                // weekday or time. Standalone one-on-one count courses that are running, with every slot pair complete; lessons
                // moved off their original occurrence or marked as an exception are not counted. Observe-only; lessons.
                'key' => 'scheduled_lesson_off_fixed_slot',
                'label' => 'Scheduled lessons from today on that sit on neither weekday-and-time of the course\'s fixed weekly slots (standalone one-on-one, not moved by hand)',
                'issue' => '#6590', 'enforced' => false,
                'sql' => self::scheduledLessonOffFixedSlotSql(),
            ],
            [
                // #6590 item 8: shared count-package held lessons (on or after the 2026-04-15 package ledger launch)
                // carrying no net package_session_ledger debit. Group packages debit once per (SessionDate, HH:MM) slot
                // (FR-003), matching PackageDeductionService::slotNet (including ledger entries whose original member
                // later left the package); non-group packages debit per lesson. Monthly and disabled packages are excluded.
                // An attended or late lesson must be debited, except one a matched swipe made up on a day without a lesson
                // (Note 'manual-match', PendingSwipeController::createSessionFromSwipe): that is self-study. A `completed` one
                // may be left uncharged on purpose too (a matched swipe, or a lesson moved into the package; whether `completed`
                // debits is an open billing decision). Both count only when the course ledger still carries their debit:
                // charged on the course, missing on the package. That debit must be the lesson's own contract's
                // (PackageDeductionService::chargedLessons); it is net minutes when every event records them, else the event count
                // (a NULL means a whole lesson), so a part-lesson give-back mixed with NULL minutes is NOT covered.
                'key' => 'package_under_debit',
                'label' => 'Shared count-package attended/late (or course-debited completed) lessons/group slots since 2026-04-15 with no net package_session_ledger debit',
                'issue' => '#6590', 'enforced' => false,
                'sql' => "SELECT COUNT(*) AS c FROM (
                            SELECT
                              p.id AS package_id,
                              CASE WHEN LOWER(TRIM(COALESCE(p.class_type, ''))) IN ('one_on_two','one_on_three','one_on_many','tutoring')
                                   THEN CONCAT('g:', cs.SessionDate, ' ', COALESCE(SUBSTRING(cs.StartTime, 1, 5), ''))
                                   ELSE CONCAT('s:', cs.id)
                              END AS charge_unit,
                              CASE WHEN LOWER(TRIM(COALESCE(p.class_type, ''))) IN ('one_on_two','one_on_three','one_on_many','tutoring')
                                   THEN 1 ELSE 0
                              END AS is_group,
                              cs.SessionDate AS session_date,
                              COALESCE(SUBSTRING(cs.StartTime, 1, 5), '') AS start_hm,
                              MIN(cs.id) AS sample_session_id
                            FROM course_packages p
                            JOIN StudentClass sc ON sc.PackageID = p.id
                            JOIN ClassSession cs ON cs.StudentClassID = sc.ID
                            WHERE COALESCE(p.enabled, 1) = 1
                              AND LOWER(TRIM(COALESCE(NULLIF(p.billing_mode, ''), 'count'))) = 'count'
                              AND cs.SessionDate >= '2026-04-15'
                              AND ((LOWER(TRIM(COALESCE(cs.Status, ''))) IN ('attended', 'late') AND TRIM(COALESCE(cs.Note, '')) <> 'manual-match')
                                   OR (LOWER(TRIM(COALESCE(cs.Status, ''))) IN ('attended', 'late', 'completed')
                                       AND (SELECT IF(SUM(d.minutes IS NULL) = 0,
                                                       SUM(CASE d.event_type WHEN 'deduct' THEN d.minutes WHEN 'reverse' THEN -d.minutes ELSE 0 END),
                                                       SUM(CASE d.event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END))
                                            FROM session_deduction_ledger d
                                            WHERE d.class_session_id = cs.id AND d.student_class_id = cs.StudentClassID) > 0))
                            GROUP BY p.id, charge_unit, is_group, cs.SessionDate, start_hm
                          ) u
                          WHERE (
                            u.is_group = 0
                            AND COALESCE((
                              SELECT SUM(l.delta)
                              FROM package_session_ledger l
                              WHERE l.package_id = u.package_id
                                AND l.class_session_id = u.sample_session_id
                            ), 0) >= 0
                          ) OR (
                            u.is_group = 1
                            AND COALESCE((
                              SELECT SUM(l.delta)
                              FROM package_session_ledger l
                              JOIN ClassSession cs2 ON cs2.id = l.class_session_id
                              WHERE l.package_id = u.package_id
                                AND cs2.SessionDate = u.session_date
                                AND COALESCE(SUBSTRING(cs2.StartTime, 1, 5), '') = u.start_hm
                            ), 0) >= 0
                          )",
            ],
        ];
    }

    /**
     * The census must never take the other conditions down with it: any failure (database error included) makes
     * this one condition INCOMPLETE with `census_error` = 1. Only the exception class goes to the server log.
     *
     * @return array<string,mixed>
     */
    private function census(string $class): array
    {
        try {
            return ['census_error' => 0] + app($class)->run();
        } catch (\Throwable $e) {
            Log::warning($class === InvoiceAmountParityCensus::class ? 'amount_parity.census_error' : 'reproduction.census_error', ['error' => $e::class, 'census' => class_basename($class)]);

            return ['census_error' => 1, 'mismatch_count' => 0, 'unevaluated' => 0, 'truncated' => false];
        }
    }

    public function handle(): int
    {
        $results = [];
        $regressed = 0;

        $conditions = $this->conditions();
        // One list of condition keys (SchedulerEvidence): the failed-run evidence reader accepts exactly this set, so
        // a condition added here without registering it there must not ship.
        if (array_column($conditions, 'key') !== SchedulerEvidence::BUG_CONDITION_CODES) {
            throw new \LogicException('bugs:verify-reproductions conditions differ from SchedulerEvidence::BUG_CONDITION_CODES');
        }
        if (array_column(array_filter($conditions, static fn (array $c): bool => $c['enforced']), 'key') !== SchedulerEvidence::BUG_ENFORCED_CODES) {
            throw new \LogicException('bugs:verify-reproductions enforced flags differ from SchedulerEvidence::BUG_ENFORCED_CODES');
        }

        foreach ($conditions as $cond) {
            $detail = isset($cond['sql']) ? null : $this->census($cond['census']);
            $overlap = null;
            if ($cond['key'] === CrossContractSubjects::KEY) {
                $overlap = CrossContractSubjects::counts(DB::cursor(...AppClockSql::bind($cond['sql'])));
                $count = array_sum($overlap);
            } else {
                $count = $detail === null ? (int) (DB::selectOne(...AppClockSql::bind($cond['sql']))->c ?? 0) : $detail['mismatch_count'];
            }
            // Known-baseline allowance (config/reproduction_baselines.php): an enforced condition fails only above it;
            // a listed null means the baseline is not measured yet (reported, never failing).
            $baseline = config('reproduction_baselines.' . $cond['key'], 0);
            $pending = $cond['enforced'] && $baseline === null;
            $isRegression = $cond['enforced'] && !$pending && $count > (int) $baseline;
            // An enforced census that could not run proves nothing: fail it instead of reporting 0.
            $isRegression = $isRegression || ($cond['enforced'] && ($detail['census_error'] ?? 0) > 0);
            if ($isRegression) {
                $regressed++;
            }
            $results[] = [
                'key' => $cond['key'],
                'issue' => $cond['issue'],
                'enforced' => $cond['enforced'],
                'count' => $count,
                'baseline' => $baseline,
                'state' => $cond['enforced']
                    ? ($isRegression ? 'REGRESSED' : ($count === 0 ? 'FIXED-OK' : ($pending ? 'BASELINE-PENDING' : 'WITHIN-BASELINE')))
                    // A census cut short by a bound, or with a bill it could not evaluate, proves nothing about those bills.
                    : ($count > 0 ? 'OPEN' : (($detail['truncated'] ?? false) || ($detail['unevaluated'] ?? 0) > 0 || ($detail['census_error'] ?? 0) > 0 ? 'INCOMPLETE' : 'OPEN-CLEARED')),
                'label' => $cond['label'],
            ] + ($overlap === null ? [] : ['overlap_counts' => $overlap]) + ($detail === null ? [] : [
                'unevaluated' => $detail['unevaluated'],
                'census_error' => $detail['census_error'],
                'detail' => $detail,
            ]) + (($detail['truncated'] ?? false) ? ['truncated' => true] : []);
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'as_of' => now()->toIso8601String(),
                'regressed' => $regressed,
                'conditions' => $results,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->table(
                ['condition', 'issue', 'enforced', 'count', 'state'],
                array_map(fn ($r) => [$r['key'], $r['issue'], $r['enforced'] ? 'yes' : 'no', $r['count'], $r['state']], $results)
            );
            if ($regressed > 0) {
                $this->error(sprintf('%d FIXED bug(s) regressed in production — investigate + reopen.', $regressed));
            } else {
                $this->info('No FIXED bug has regressed. Open divergences are tracked by their issue.');
            }
        }

        // Non-zero exit when a verified-fixed bug reappears: the auto-reopen / alert signal.
        return $regressed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
