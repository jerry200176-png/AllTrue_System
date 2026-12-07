<?php

namespace App\Operations\Strategies;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\Billing\InvoiceIssuer;
use App\Services\BillingPayableResolver;
use App\Services\ClassSessionMaterializationService;
use App\Services\ContractScheduleMatcher;
use App\Services\PackageDeductionService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\SessionDeductionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Exact-case POP strategy (Founder decision 2026-12-07, campus 17, student 2219):
 * 1. Cancel all lessons on 5319 & 5339 (including duplicate 2026-11-30 completed 52818 and its blank pending
 *    LearningRecord 28420) and close both as waived.
 * 2. Cancel 3 stale past scheduled lessons (41726 on 3328, 52256 on 5244, 52264 on 5245).
 * 3. Create one 16-session multi-subject package (one_on_two, NT$1,650/session, NT$26,400 total) with two member
 *    contracts (subject 65 teacher 151: 7 future Friday slots 2026-12-11..2027-01-22; subject 66 teacher 289:
 *    7 future Monday slots 2026-12-14..2027-01-25).
 * 4. Reassign over-used attended lessons 48480 (2026-11-28, from 3328) and 48876 (2026-11-30, from 3327) into
 *    the new package members via ClassSessionContractReassigner (which preserves sign-ins, approved learning records,
 *    deduction ledgers, and syncs package_session_ledger so the new package is 2 used / 14 remaining while package
 *    170 settles cleanly at 16 / 16).
 * 5. Close settled package 170 (stop=1, closed_reason='settled') and issue one combined unpaid NT$26,400 invoice
 *    via InvoiceIssuer (two NT$13,200 line items covering both member contracts).
 * No production rollback adapter: execute snapshots all before-state and created IDs (RM-PACKAGE-REASSIGN-2219.md).
 */
final class ExactPackageReassign2219Strategy
{
    public const REF = 'package-reassign-2219-20261207';

    private const EVENT = 'pop.package_reassign_2219';
    private const PACKAGE_NAME = '英數16堂多科方案（2026/12）';
    private const INVOICE_NOTE = '英數16堂多科方案（各8堂，含11/28英文與11/30數學）';
    private const COURSE_COUNTER_COLS = ['ID', 'UsedSessions', 'RemainingSessions'];
    private const PACKAGE_COUNTER_COLS = ['id', 'used_sessions', 'remaining_sessions'];

    /** @var array<string,array<string,mixed>> */
    public const MANIFESTS = [
        self::REF => [
            'campus_id' => 17,
            'student_id' => 2219,
            'grade_id' => 7,
            'old_package_id' => 170,
            'old_english_course_id' => 3328,
            'old_math_course_id' => 3327,
            'english_subject_id' => 65,
            'english_teacher_id' => 151,
            'math_subject_id' => 66,
            'math_teacher_id' => 289,
            'moved_english_session_id' => 48480,
            'moved_english_date' => '2026-11-28',
            'moved_english_start_hm' => '10:00',
            'moved_english_end_hm' => '12:00',
            'moved_math_session_id' => 48876,
            'moved_math_date' => '2026-11-30',
            'moved_math_start_hm' => '17:00',
            'moved_math_end_hm' => '19:00',
            'close_english_course_id' => 5319,
            'close_english_session_ids' => [52762, 52763, 52764, 52765, 52766, 52767, 52768, 52769],
            'close_math_course_id' => 5339,
            'close_math_completed_session_id' => 52818,
            'close_math_blank_lr_id' => 28420,
            'close_math_scheduled_session_ids' => [52819, 52820, 52821, 52822, 52823, 52824, 52825],
            'stale_scheduled_sessions' => [
                41726 => 3328,
                52256 => 5244,
                52264 => 5245,
            ],
            'package_total_sessions' => 16,
            'rate' => 1650,
            'total_amount' => 26400,
            'per_subject_amount' => 13200,
            'duration_minutes' => 120,
            'class_type' => 'one_on_two',
            'new_english_dates' => [
                '2026-12-11', '2026-12-18', '2026-12-25', '2027-01-01',
                '2027-01-08', '2027-01-15', '2027-01-22',
            ],
            'new_english_start' => '17:00:00',
            'new_english_end' => '19:00:00',
            'new_english_week' => 5,
            'new_math_dates' => [
                '2026-12-14', '2026-12-21', '2026-12-28', '2027-01-04',
                '2027-01-11', '2027-01-18', '2027-01-25',
            ],
            'new_math_start' => '19:00:00',
            'new_math_end' => '21:00:00',
            'new_math_week' => 1,
        ],
    ];

    /** @param array<string,mixed> $parameters @return array<string,mixed> */
    public function plan(array $parameters): array
    {
        $reference = (string) ($parameters['decision_reference'] ?? '');
        $m = self::MANIFESTS[$reference] ?? null;
        if ($m === null) {
            return ['ok' => false, 'errors' => ['case_parameters_mismatch'], 'state' => 'unknown', 'snapshot' => []];
        }
        $live = $this->inspect($m);
        $ok = $live['errors'] === [];

        return [
            'ok' => $ok,
            'errors' => $live['errors'],
            'state' => $live['state'],
            'reference' => $reference,
            'counts' => $live['counts'],
            'digest' => $live['digest'],
            'snapshot' => $ok && $live['state'] === 'before' ? ['reference' => $reference] + $live['snapshot'] : [],
        ];
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function execute(array $plan, array $context): array
    {
        if (!($plan['ok'] ?? false)) {
            throw new RuntimeException('package_reassign_2219_plan_not_ready');
        }
        if (($plan['state'] ?? null) === 'after') {
            return ['ok' => true, 'already_applied' => true, 'updated' => 0, 'snapshot' => []];
        }
        $reference = (string) ($plan['reference'] ?? '');
        $m = self::MANIFESTS[$reference] ?? null;
        if ($m === null || ($plan['state'] ?? null) !== 'before') {
            throw new RuntimeException('package_reassign_2219_plan_not_ready');
        }
        $expectedDigest = is_string($plan['digest'] ?? null) ? $plan['digest'] : '';
        if ($expectedDigest === '') {
            throw new RuntimeException('package_reassign_2219_plan_digest_missing');
        }

        return DB::transaction(function () use ($m, $reference, $expectedDigest, $context): array {
            $this->lock($m);
            $live = $this->inspect($m);
            if ($live['errors'] !== [] || $live['state'] !== 'before' || $live['digest'] !== $expectedDigest) {
                $codes = $live['errors'] ?: ($live['state'] !== 'before' ? ['not_before'] : ['digest_drift']);
                throw new RuntimeException('package_reassign_2219_drift:' . implode(',', array_slice($codes, 0, 20)));
            }
            $snapshot = ['reference' => $reference] + $live['snapshot'];

            // 1. Clean up mistaken standalone courses 5319 and 5339 (+ duplicate pending LR 28420).
            $close5319Ids = $m['close_english_session_ids'];
            if (DB::table('ClassSession')->whereIn('id', $close5319Ids)->where('StudentClassID', $m['close_english_course_id'])
                ->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'updated_at' => now()]) !== count($close5319Ids)) {
                throw new RuntimeException('package_reassign_2219_cancel_5319_failed');
            }
            DB::table('StudentClass')->where('ID', $m['close_english_course_id'])->update([
                'Stop' => 1,
                'closed_reason' => 'waived',
            ]);

            $blankLr = LearningRecord::query()->whereKey((int) $m['close_math_blank_lr_id'])->firstOrFail();
            $blankLr->delete();
            if (DB::table('ClassSession')->where('id', $m['close_math_completed_session_id'])
                ->where('StudentClassID', $m['close_math_course_id'])->where('Status', 'completed')
                ->update(['Status' => 'cancelled', 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('package_reassign_2219_cancel_52818_failed');
            }
            $close5339SchedIds = $m['close_math_scheduled_session_ids'];
            if (DB::table('ClassSession')->whereIn('id', $close5339SchedIds)->where('StudentClassID', $m['close_math_course_id'])
                ->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'updated_at' => now()]) !== count($close5339SchedIds)) {
                throw new RuntimeException('package_reassign_2219_cancel_5339_failed');
            }
            SessionDeductionService::recomputeCounters((int) $m['close_english_course_id']);
            SessionDeductionService::recomputeCounters((int) $m['close_math_course_id']);
            DB::table('StudentClass')->where('ID', $m['close_math_course_id'])->update([
                'Stop' => 1,
                'closed_reason' => 'waived',
            ]);

            // 2. Cancel 3 stale past scheduled sessions (41726, 52256, 52264).
            foreach ($m['stale_scheduled_sessions'] as $sid => $cid) {
                if (DB::table('ClassSession')->where('id', (int) $sid)->where('StudentClassID', (int) $cid)
                    ->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'updated_at' => now()]) !== 1) {
                    throw new RuntimeException("package_reassign_2219_cancel_stale_{$sid}_failed");
                }
            }

            // 3. Create the new 16-session multi-subject package and its two member contracts.
            $pkg = CoursePackage::create([
                'student_id' => (int) $m['student_id'],
                'campus_id' => (int) $m['campus_id'],
                'name' => self::PACKAGE_NAME,
                'billing_mode' => 'count',
                'settlement_day' => null,
                'total_sessions' => (int) $m['package_total_sessions'],
                'remaining_sessions' => (int) $m['package_total_sessions'],
                'used_sessions' => 0,
                'rate' => (float) $m['rate'],
                'rate_unit' => 'session',
                'class_type' => (string) $m['class_type'],
                'paid' => false,
                'paid_at' => null,
                'stop' => false,
                'enabled' => true,
            ]);

            $totalSessions = (int) $m['package_total_sessions'];
            $duration = (int) $m['duration_minutes'];
            $baseCourse = [
                'StudentID' => (int) $m['student_id'],
                'GradeID' => (int) $m['grade_id'],
                'by1' => 1,
                'Period' => 4,
                'TotalHours' => 0,
                'Charge' => (int) $m['total_amount'],
                'Pay' => 0,
                'Paid' => 0,
                'PayDate' => null,
                'Disconunt' => 0,
                'Rate' => (int) $m['rate'],
                'rate_unit' => 'session',
                'deduction_basis' => 'fixed_session',
                'ScheduleMode' => 'count',
                'ClassType' => (string) $m['class_type'],
                'SessionCount' => $totalSessions,
                'RemainingSessions' => $totalSessions,
                'UsedSessions' => 0,
                'SessionDuration' => $duration,
                'PurchasedMinutes' => $totalSessions * $duration,
                'RemainingMinutes' => $totalSessions * $duration,
                'Stop' => 0,
                'PackageID' => (int) $pkg->id,
                'PackageTotalSessions' => $totalSessions,
                'PackageName' => self::PACKAGE_NAME,
            ];

            $engDates = $m['new_english_dates'];
            $mathDates = $m['new_math_dates'];
            $newEng = StudentClass::create($baseCourse + [
                'SubjectID' => (int) $m['english_subject_id'],
                'TeacherID' => (int) $m['english_teacher_id'],
                'StartDate' => (string) $m['moved_english_date'] . ' 00:00:00',
                'EndDate' => end($engDates) . ' 00:00:00',
                'week' => (int) $m['new_english_week'],
                'time' => (string) $m['new_english_start'],
                'week1' => (int) $m['new_english_week'],
                'time1' => (string) $m['new_english_start'],
                'duration1' => $duration,
            ]);
            $newMath = StudentClass::create($baseCourse + [
                'SubjectID' => (int) $m['math_subject_id'],
                'TeacherID' => (int) $m['math_teacher_id'],
                'StartDate' => (string) $m['moved_math_date'] . ' 00:00:00',
                'EndDate' => end($mathDates) . ' 00:00:00',
                'week' => (int) $m['new_math_week'],
                'time' => (string) $m['new_math_start'],
                'week1' => (int) $m['new_math_week'],
                'time1' => (string) $m['new_math_start'],
                'duration1' => $duration,
            ]);

            // Materialize 7 future lessons per subject via canonical ClassSessionMaterializationService (FIT-1).
            $materializer = app(ClassSessionMaterializationService::class);
            $createdSessionIds = [];
            foreach ([
                [(int) $newEng->ID, $engDates, (string) $m['new_english_start'], (string) $m['new_english_end']],
                [(int) $newMath->ID, $mathDates, (string) $m['new_math_start'], (string) $m['new_math_end']],
            ] as [$courseId, $dates, $start, $end]) {
                foreach ($dates as $date) {
                    $upserted = $materializer->upsertSlot([
                        'StudentClassID' => $courseId,
                        'SubjectID' => null,
                        'SessionDate' => $date,
                        'StartTime' => $start,
                        'EndTime' => $end,
                        'Status' => 'scheduled',
                        'IsContractException' => false,
                    ]);
                    if (!$upserted['created']) {
                        throw new RuntimeException("package_reassign_2219_slot_exists_{$courseId}_{$date}");
                    }
                    $createdSessionIds[] = (int) $upserted['session']->id;
                }
            }

            // 4. Reassign 48480 (11/28 English) and 48876 (11/30 Math) into the new package members.
            $reassigner = new ClassSessionContractReassigner();
            $matcher = app(ContractScheduleMatcher::class);
            foreach ([
                [(int) $m['moved_english_session_id'], (int) $newEng->ID, (string) $m['moved_english_date'], (string) $m['moved_english_start_hm'], (string) $m['moved_english_end_hm'], $newEng],
                [(int) $m['moved_math_session_id'], (int) $newMath->ID, (string) $m['moved_math_date'], (string) $m['moved_math_start_hm'], (string) $m['moved_math_end_hm'], $newMath],
            ] as [$movedId, $targetId, $date, $startHm, $endHm, $targetCourse]) {
                $reason = "POP {$reference}: reassign {$date} lesson to package {$pkg->id} contract {$targetId}";
                $moved = $reassigner->reassign($movedId, $targetId, $reason, null, false);
                if (isset($moved['error']) || isset($moved['locked'])) {
                    throw new RuntimeException("package_reassign_2219_reassign_{$movedId}_failed:" . ($moved['error'] ?? 'locked'));
                }
                $isException = !$matcher->matchesContract($date, $startHm, $endHm, $targetCourse);
                DB::table('ClassSession')->where('id', $movedId)->where('StudentClassID', $targetId)
                    ->update(['IsContractException' => $isException ? 1 : 0, 'updated_at' => now()]);
                $signIn = DB::table('StudentSingIn')->where('ClassSessionID', $movedId)
                    ->where('StudentClassID', $targetId)->whereNull('VoidedAt')->first(['id', 'Get1byID']);
                if (!$signIn) {
                    throw new RuntimeException("package_reassign_2219_signin_missing_{$movedId}");
                }
                if ((int) ($signIn->Get1byID ?? 0) !== 1) {
                    DB::table('StudentSingIn')->where('id', (int) $signIn->id)->update(['Get1byID' => 1]);
                }
            }

            // 5. Close settled old package 170 and issue one combined NT$26,400 unpaid invoice via InvoiceIssuer.
            DB::table('course_packages')->where('id', (int) $m['old_package_id'])->update([
                'stop' => 1,
                'closed_reason' => 'settled',
                'updated_at' => now(),
            ]);

            $invoice = app(InvoiceIssuer::class)->issue([
                'StudentID' => (int) $m['student_id'],
                'StudentClassID' => (int) $newEng->ID,
                'IssueDate' => now()->toDateString(),
                'TotalAmount' => (int) $m['total_amount'],
                'ScheduleModeAtIssue' => 'count',
                'Note' => self::INVOICE_NOTE,
            ], [
                [
                    'StudentClassID' => (int) $newEng->ID,
                    'Description' => '英文 8 堂（含 11/28，12/11–01/22）',
                    'Amount' => (int) $m['per_subject_amount'],
                    'PeriodStart' => (string) $m['moved_english_date'],
                    'PeriodEnd' => end($engDates),
                ],
                [
                    'StudentClassID' => (int) $newMath->ID,
                    'Description' => '數學 8 堂（含 11/30，12/14–01/25）',
                    'Amount' => (int) $m['per_subject_amount'],
                    'PeriodStart' => (string) $m['moved_math_date'],
                    'PeriodEnd' => end($mathDates),
                ],
            ]);

            ClassSession::resetSettlementLockCache();

            $after = $this->inspect($m);
            if ($after['errors'] !== [] || $after['state'] !== 'after') {
                throw new RuntimeException('package_reassign_2219_postcheck_failed:' . implode(',', array_slice($after['errors'] ?: ['not_after'], 0, 20)));
            }

            $snapshot['created'] = [
                'new_package_id' => (int) $pkg->id,
                'new_english_course_id' => (int) $newEng->ID,
                'new_math_course_id' => (int) $newMath->ID,
                'new_invoice_id' => (int) $invoice->id,
                'created_session_ids' => $createdSessionIds,
            ];

            $correlationId = (string) Str::uuid();
            SecurityAuditEvent::append(self::EVENT, 'success', [
                'actor_type' => 'pop-runner',
                'campus_id' => (int) $m['campus_id'],
                'subject_type' => 'course_package',
                'subject_id' => (string) $pkg->id,
                'correlation_id' => $correlationId,
            ], [
                'reason_code' => $reference,
                'pop_operation_id' => (string) ($context['operation_id'] ?? ''),
                'source' => "pkg{$m['old_package_id']}->pkg{$pkg->id}",
                'row_count' => count($createdSessionIds) + 2,
                'outcome' => 'success',
            ], true);
            if (!DB::table('security_audit_events')->where('correlation_id', $correlationId)->exists()) {
                throw new RuntimeException('package_reassign_2219_audit_not_persisted');
            }

            return [
                'ok' => true,
                'updated' => count($createdSessionIds) + 2,
                'new_package_id' => (int) $pkg->id,
                'new_english_course_id' => (int) $newEng->ID,
                'new_math_course_id' => (int) $newMath->ID,
                'new_invoice_id' => (int) $invoice->id,
                'snapshot' => $snapshot,
            ];
        }, 3);
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $result @return array<string,mixed> */
    public function verify(array $plan, array $result): array
    {
        $reference = (string) ($plan['reference'] ?? ($result['snapshot']['reference'] ?? ''));
        $m = self::MANIFESTS[$reference] ?? null;
        if ($m === null) {
            return ['ok' => false, 'errors' => ['case_parameters_mismatch'], 'checks' => []];
        }
        $errors = ($result['ok'] ?? false) ? [] : ['execution_result_missing'];
        if (!($result['already_applied'] ?? false) && empty($result['snapshot'])) {
            $errors[] = 'snapshot_missing';
        }
        $live = $this->inspect($m);
        array_push($errors, ...$live['errors']);
        if ($live['state'] !== 'after') {
            $errors[] = 'state_not_after';
        }

        $courseIds = [
            (int) $m['old_english_course_id'],
            (int) $m['old_math_course_id'],
            (int) $m['close_english_course_id'],
            (int) $m['close_math_course_id'],
        ];
        if (isset($live['new_english_course_id'])) {
            $courseIds[] = (int) $live['new_english_course_id'];
        }
        if (isset($live['new_math_course_id'])) {
            $courseIds[] = (int) $live['new_math_course_id'];
        }
        foreach ($courseIds as $cid) {
            $stored = (array) DB::table('StudentClass')->where('ID', $cid)->first(self::COURSE_COUNTER_COLS);
            $fresh = $this->dryRecompute(
                fn () => SessionDeductionService::recomputeCounters($cid),
                fn () => (array) DB::table('StudentClass')->where('ID', $cid)->first(self::COURSE_COUNTER_COLS)
            );
            foreach (self::COURSE_COUNTER_COLS as $col) {
                if ((string) ($stored[$col] ?? '') !== (string) ($fresh[$col] ?? '')) {
                    $errors[] = "course_counter_drift_{$cid}:{$col}";
                }
            }
        }
        $pkgIds = [(int) $m['old_package_id']];
        if (isset($live['new_package_id'])) {
            $pkgIds[] = (int) $live['new_package_id'];
        }
        foreach ($pkgIds as $pid) {
            $stored = (array) DB::table('course_packages')->where('id', $pid)->first(self::PACKAGE_COUNTER_COLS);
            $fresh = $this->dryRecompute(
                fn () => PackageDeductionService::recomputeCounters($pid),
                fn () => (array) DB::table('course_packages')->where('id', $pid)->first(self::PACKAGE_COUNTER_COLS)
            );
            foreach (self::PACKAGE_COUNTER_COLS as $col) {
                if ((string) ($stored[$col] ?? '') !== (string) ($fresh[$col] ?? '')) {
                    $errors[] = "package_counter_drift_{$pid}:{$col}";
                }
            }
        }

        if (isset($live['new_english_course_id'], $live['new_invoice_id'])) {
            $lead = StudentClass::query()->whereKey((int) $live['new_english_course_id'])->first();
            if ($lead) {
                $verdict = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $lead->ID], [$lead])[(int) $lead->ID] ?? [];
                if (BillingPayableResolver::isAmountPendingConfirmation($lead, $verdict)) {
                    $errors[] = 'new_invoice_amount_pending_confirmation';
                }
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => array_values(array_unique($errors)),
            'checks' => [
                'standalone_waived_and_cancelled',
                'stale_sessions_cancelled',
                'new_package_created_with_14_future_slots',
                'overused_lessons_reassigned_with_package_ledger',
                'combined_invoice_issued_26400',
                'counters_recomputed',
            ],
        ];
    }

    /** Lock order: Student -> StudentClass (ID asc) -> course_packages (ID asc) -> ClassSession -> LearningRecord -> StudentSingIn. */
    private function lock(array $m): void
    {
        DB::table('Student')->where('id', (int) $m['student_id'])->lockForUpdate()->first(['id']);
        $courseIds = [
            (int) $m['old_math_course_id'],
            (int) $m['old_english_course_id'],
            (int) $m['close_english_course_id'],
            (int) $m['close_math_course_id'],
            ...array_values($m['stale_scheduled_sessions']),
        ];
        $courseIds = array_values(array_unique($courseIds));
        sort($courseIds);
        DB::table('StudentClass')->whereIn('ID', $courseIds)->orderBy('ID')->lockForUpdate()->get(['ID']);
        DB::table('course_packages')->where('student_id', (int) $m['student_id'])->orderBy('id')->lockForUpdate()->get(['id']);
        $sessionIds = array_values(array_unique([
            (int) $m['moved_english_session_id'],
            (int) $m['moved_math_session_id'],
            ...$m['close_english_session_ids'],
            (int) $m['close_math_completed_session_id'],
            ...$m['close_math_scheduled_session_ids'],
            ...array_keys($m['stale_scheduled_sessions']),
        ]));
        sort($sessionIds);
        DB::table('ClassSession')->whereIn('id', $sessionIds)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('LearningRecord')->whereIn('ClassSessionID', [
            (int) $m['moved_english_session_id'],
            (int) $m['moved_math_session_id'],
            (int) $m['close_math_completed_session_id'],
        ])->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('StudentSingIn')->whereIn('ClassSessionID', [
            (int) $m['moved_english_session_id'],
            (int) $m['moved_math_session_id'],
        ])->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** @param array<string,mixed> $m @return array<string,mixed> */
    private function inspect(array $m): array
    {
        $errors = [];
        $studentId = (int) $m['student_id'];
        $campusId = (int) $m['campus_id'];
        $student = DB::table('Student')->where('id', $studentId)->first(['id', 'CampusID', 'ClassID']);
        if (!$student || (int) $student->CampusID !== $campusId) {
            $errors[] = 'student_missing_or_campus';
        }

        $oldPkg = DB::table('course_packages')->where('id', (int) $m['old_package_id'])->first();
        if (!$oldPkg || (int) $oldPkg->student_id !== $studentId || (int) $oldPkg->campus_id !== $campusId
            || (int) $oldPkg->total_sessions !== 16 || (int) $oldPkg->used_sessions !== 16 || (int) $oldPkg->remaining_sessions !== 0) {
            $errors[] = 'old_package_mismatch';
        }

        $oldEng = DB::table('StudentClass')->where('ID', (int) $m['old_english_course_id'])->first();
        $oldMath = DB::table('StudentClass')->where('ID', (int) $m['old_math_course_id'])->first();
        $sc5319 = DB::table('StudentClass')->where('ID', (int) $m['close_english_course_id'])->first();
        $sc5339 = DB::table('StudentClass')->where('ID', (int) $m['close_math_course_id'])->first();

        if (!$oldEng || (int) $oldEng->StudentID !== $studentId || (int) $oldEng->SubjectID !== (int) $m['english_subject_id']
            || (int) $oldEng->TeacherID !== (int) $m['english_teacher_id'] || (int) $oldEng->PackageID !== (int) $m['old_package_id']) {
            $errors[] = 'old_english_course_mismatch';
        }
        if (!$oldMath || (int) $oldMath->StudentID !== $studentId || (int) $oldMath->SubjectID !== (int) $m['math_subject_id']
            || (int) $oldMath->TeacherID !== (int) $m['math_teacher_id'] || (int) $oldMath->PackageID !== (int) $m['old_package_id']) {
            $errors[] = 'old_math_course_mismatch';
        }
        if (!$sc5319 || (int) $sc5319->StudentID !== $studentId || (int) $sc5319->SubjectID !== (int) $m['english_subject_id']
            || (int) $sc5319->TeacherID !== (int) $m['english_teacher_id'] || $sc5319->PackageID !== null || (int) $sc5319->Paid !== 0) {
            $errors[] = 'close_english_course_mismatch';
        }
        if (!$sc5339 || (int) $sc5339->StudentID !== $studentId || (int) $sc5339->SubjectID !== (int) $m['math_subject_id']
            || (int) $sc5339->TeacherID !== (int) $m['math_teacher_id'] || $sc5339->PackageID !== null || (int) $sc5339->Paid !== 0) {
            $errors[] = 'close_math_course_mismatch';
        }

        // Neither 5319 nor 5339 may have any invoices, invoice items, or payment reports.
        $closedTargets = [(int) $m['close_english_course_id'], (int) $m['close_math_course_id']];
        $billingOnClosed = DB::table('Invoice')->whereIn('StudentClassID', $closedTargets)->count()
            + DB::table('InvoiceItem')->whereIn('StudentClassID', $closedTargets)->count()
            + DB::table('payment_reports')->whereIn('StudentClassID', $closedTargets)->count();
        if ($billingOnClosed > 0) {
            $errors[] = 'billing_present_on_5319_or_5339';
        }

        // Check moved sessions 48480 and 48876 core identity + sign-in + approved LR + deduct ledger.
        $movedEng = DB::table('ClassSession')->where('id', (int) $m['moved_english_session_id'])->first();
        $movedMath = DB::table('ClassSession')->where('id', (int) $m['moved_math_session_id'])->first();
        if (!$movedEng || substr((string) $movedEng->SessionDate, 0, 10) !== $m['moved_english_date']
            || substr((string) $movedEng->StartTime, 0, 5) !== $m['moved_english_start_hm']
            || substr((string) $movedEng->EndTime, 0, 5) !== $m['moved_english_end_hm']
            || strtolower((string) $movedEng->Status) !== 'attended') {
            $errors[] = 'moved_english_session_mismatch';
        }
        if (!$movedMath || substr((string) $movedMath->SessionDate, 0, 10) !== $m['moved_math_date']
            || substr((string) $movedMath->StartTime, 0, 5) !== $m['moved_math_start_hm']
            || substr((string) $movedMath->EndTime, 0, 5) !== $m['moved_math_end_hm']
            || strtolower((string) $movedMath->Status) !== 'attended') {
            $errors[] = 'moved_math_session_mismatch';
        }

        $engSignIns = DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['moved_english_session_id'])->whereNull('VoidedAt')->get();
        $mathSignIns = DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['moved_math_session_id'])->whereNull('VoidedAt')->get();
        if ($engSignIns->count() !== 1 || (int) $engSignIns[0]->SessionDeducted !== 1) {
            $errors[] = 'moved_english_signin_mismatch';
        }
        if ($mathSignIns->count() !== 1 || (int) $mathSignIns[0]->SessionDeducted !== 1) {
            $errors[] = 'moved_math_signin_mismatch';
        }
        $engLrs = DB::table('LearningRecord')->where('ClassSessionID', (int) $m['moved_english_session_id'])->whereNull('VoidedAt')->get();
        $mathLrs = DB::table('LearningRecord')->where('ClassSessionID', (int) $m['moved_math_session_id'])->whereNull('VoidedAt')->get();
        if ($engLrs->count() !== 1 || (int) $engLrs[0]->TeacherID !== (int) $m['english_teacher_id']) {
            $errors[] = 'moved_english_lr_mismatch';
        }
        if ($mathLrs->count() !== 1 || (int) $mathLrs[0]->TeacherID !== (int) $m['math_teacher_id']) {
            $errors[] = 'moved_math_lr_mismatch';
        }
        $engLedgerNet = (int) (DB::table('session_deduction_ledger')->where('class_session_id', (int) $m['moved_english_session_id'])
            ->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE 0 END) - SUM(CASE WHEN event_type = 'reverse' THEN 1 ELSE 0 END) as net")
            ->value('net') ?? 0);
        $mathLedgerNet = (int) (DB::table('session_deduction_ledger')->where('class_session_id', (int) $m['moved_math_session_id'])
            ->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE 0 END) - SUM(CASE WHEN event_type = 'reverse' THEN 1 ELSE 0 END) as net")
            ->value('net') ?? 0);
        if ($engLedgerNet !== 1) {
            $errors[] = 'moved_english_ledger_mismatch';
        }
        if ($mathLedgerNet !== 1) {
            $errors[] = 'moved_math_ledger_mismatch';
        }

        // Check sessions on 5319, 5339, and stale sessions.
        $s5319 = DB::table('ClassSession')->whereIn('id', $m['close_english_session_ids'])->get()->keyBy('id');
        $s5339Sched = DB::table('ClassSession')->whereIn('id', $m['close_math_scheduled_session_ids'])->get()->keyBy('id');
        $s52818 = DB::table('ClassSession')->where('id', (int) $m['close_math_completed_session_id'])->first();
        $lr28420 = DB::table('LearningRecord')->where('id', (int) $m['close_math_blank_lr_id'])->first();
        $staleRows = DB::table('ClassSession')->whereIn('id', array_keys($m['stale_scheduled_sessions']))->get()->keyBy('id');

        if ($s5319->count() !== count($m['close_english_session_ids'])) {
            $errors[] = 'close_english_sessions_missing';
        }
        if ($s5339Sched->count() !== count($m['close_math_scheduled_session_ids']) || !$s52818 || (int) $s52818->StudentClassID !== (int) $m['close_math_course_id']) {
            $errors[] = 'close_math_sessions_missing';
        }
        if ($staleRows->count() !== count($m['stale_scheduled_sessions'])) {
            $errors[] = 'stale_sessions_missing';
        }
        foreach ($m['stale_scheduled_sessions'] as $sid => $cid) {
            $row = $staleRows->get((int) $sid);
            if ($row && (int) $row->StudentClassID !== (int) $cid) {
                $errors[] = "stale_session_{$sid}_owner_mismatch";
            }
            $activeSignIn = DB::table('StudentSingIn')->where('ClassSessionID', (int) $sid)->whereNull('VoidedAt')->exists();
            $activeLr = DB::table('LearningRecord')->where('ClassSessionID', (int) $sid)->whereNull('VoidedAt')->exists();
            if ($activeSignIn || $activeLr) {
                $errors[] = "stale_session_{$sid}_has_activity";
            }
        }
        // Duplicate 52818 must never have a sign-in or deduction ledger row.
        if (DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['close_math_completed_session_id'])->whereNull('VoidedAt')->exists()
            || DB::table('session_deduction_ledger')->where('class_session_id', (int) $m['close_math_completed_session_id'])->exists()) {
            $errors[] = 'duplicate_52818_has_attendance_activity';
        }
        // Blank LR 28420 guard if present: must be pending, unapproved, non-deducted, blank body.
        if ($lr28420) {
            $isBlank = strtolower((string) $lr28420->Status) === 'pending'
                && $lr28420->ApprovedAt === null
                && empty($lr28420->ApprovedBy)
                && $lr28420->VoidedAt === null
                && !(bool) $lr28420->SessionDeducted
                && collect([...LearningRecord::BODY_FIELDS, 'ReviewNote', 'VoidReason'])
                    ->every(fn ($f) => trim((string) ($lr28420->{$f} ?? '')) === '');
            if ((int) $lr28420->ClassSessionID !== (int) $m['close_math_completed_session_id'] || !$isBlank) {
                $errors[] = 'lr_28420_not_blank_pending';
            }
        }

        // Check for new packages beyond old_package_id.
        $newPkgs = DB::table('course_packages')->where('student_id', $studentId)
            ->where('id', '>', (int) $m['old_package_id'])->orderBy('id')->get();

        // Build BEFORE checks.
        $beforeMisses = [];
        if ($newPkgs->isNotEmpty()) {
            $beforeMisses[] = 'new_package_already_exists';
        }
        if (!$oldPkg || (int) $oldPkg->stop !== 0) {
            $beforeMisses[] = 'old_package_already_stopped';
        }
        if (!$oldEng || (int) $oldEng->UsedSessions !== 9) {
            $beforeMisses[] = 'old_english_used_not_9';
        }
        if (!$oldMath || (int) $oldMath->UsedSessions !== 9) {
            $beforeMisses[] = 'old_math_used_not_9';
        }
        if (!$movedEng || (int) $movedEng->StudentClassID !== (int) $m['old_english_course_id']) {
            $beforeMisses[] = 'moved_english_not_on_3328';
        }
        if (!$movedMath || (int) $movedMath->StudentClassID !== (int) $m['old_math_course_id']) {
            $beforeMisses[] = 'moved_math_not_on_3327';
        }
        if (!$sc5319 || (int) $sc5319->Stop !== 0 || trim((string) ($sc5319->closed_reason ?? '')) !== '') {
            $beforeMisses[] = 'course_5319_not_open';
        }
        if (!$sc5339 || (int) $sc5339->Stop !== 0 || trim((string) ($sc5339->closed_reason ?? '')) !== '') {
            $beforeMisses[] = 'course_5339_not_open';
        }
        foreach ($m['close_english_session_ids'] as $sid) {
            if (($s5319->get($sid)->Status ?? null) !== 'scheduled') {
                $beforeMisses[] = "session_{$sid}_not_scheduled";
            }
        }
        if (($s52818->Status ?? null) !== 'completed') {
            $beforeMisses[] = 'session_52818_not_completed';
        }
        if (!$lr28420) {
            $beforeMisses[] = 'lr_28420_missing';
        }
        foreach ($m['close_math_scheduled_session_ids'] as $sid) {
            if (($s5339Sched->get($sid)->Status ?? null) !== 'scheduled') {
                $beforeMisses[] = "session_{$sid}_not_scheduled";
            }
        }
        foreach (array_keys($m['stale_scheduled_sessions']) as $sid) {
            if (($staleRows->get((int) $sid)->Status ?? null) !== 'scheduled') {
                $beforeMisses[] = "stale_session_{$sid}_not_scheduled";
            }
        }
        // Guard against unexpected open unpaid invoices created before POP runs.
        if (DB::table('Invoice')->where('StudentID', $studentId)->where('Status', 'unpaid')->exists()) {
            $beforeMisses[] = 'unpaid_invoice_already_exists';
        }

        // Build AFTER checks.
        $afterMisses = [];
        $newPkg = $newPkgs->count() === 1 ? $newPkgs[0] : null;
        $newEng = null;
        $newMath = null;
        $newInvoice = null;
        if (!$newPkg || (int) $newPkg->total_sessions !== (int) $m['package_total_sessions']
            || (int) $newPkg->used_sessions !== 2 || (int) $newPkg->remaining_sessions !== 14
            || (int) round((float) $newPkg->rate) !== (int) $m['rate'] || (int) $newPkg->stop !== 0) {
            $afterMisses[] = 'new_package_not_ready';
        } else {
            $members = DB::table('StudentClass')->where('PackageID', (int) $newPkg->id)->orderBy('ID')->get();
            $newEng = $members->first(fn ($c) => (int) $c->SubjectID === (int) $m['english_subject_id']);
            $newMath = $members->first(fn ($c) => (int) $c->SubjectID === (int) $m['math_subject_id']);
            if ($members->count() !== 2 || !$newEng || !$newMath) {
                $afterMisses[] = 'new_package_members_mismatch';
            } else {
                if ((int) $newEng->UsedSessions !== 1 || (int) $newMath->UsedSessions !== 1) {
                    $afterMisses[] = 'new_package_member_used_mismatch';
                }
                if (!$movedEng || (int) $movedEng->StudentClassID !== (int) $newEng->ID) {
                    $afterMisses[] = 'moved_english_not_on_new_course';
                }
                if (!$movedMath || (int) $movedMath->StudentClassID !== (int) $newMath->ID) {
                    $afterMisses[] = 'moved_math_not_on_new_course';
                }
                if ($engSignIns->count() === 1 && ((int) $engSignIns[0]->StudentClassID !== (int) $newEng->ID || (int) $engSignIns[0]->Get1byID !== 1)) {
                    $afterMisses[] = 'moved_english_signin_not_synced';
                }
                if ($mathSignIns->count() === 1 && ((int) $mathSignIns[0]->StudentClassID !== (int) $newMath->ID || (int) $mathSignIns[0]->Get1byID !== 1)) {
                    $afterMisses[] = 'moved_math_signin_not_synced';
                }
                $engFuture = DB::table('ClassSession')->where('StudentClassID', (int) $newEng->ID)
                    ->where('Status', 'scheduled')->orderBy('SessionDate')->pluck('SessionDate')
                    ->map(fn ($d) => substr((string) $d, 0, 10))->all();
                $mathFuture = DB::table('ClassSession')->where('StudentClassID', (int) $newMath->ID)
                    ->where('Status', 'scheduled')->orderBy('SessionDate')->pluck('SessionDate')
                    ->map(fn ($d) => substr((string) $d, 0, 10))->all();
                if ($engFuture !== $m['new_english_dates']) {
                    $afterMisses[] = 'new_english_future_dates_mismatch';
                }
                if ($mathFuture !== $m['new_math_dates']) {
                    $afterMisses[] = 'new_math_future_dates_mismatch';
                }
                $pkgNet = (int) PackageSessionLedger::where('package_id', (int) $newPkg->id)->sum('delta');
                if ($pkgNet !== -2) {
                    $afterMisses[] = 'new_package_ledger_net_not_minus_2';
                }
                $invoices = DB::table('Invoice')->where('StudentID', $studentId)
                    ->where('StudentClassID', (int) $newEng->ID)->where('Status', '!=', 'void')->get();
                $newInvoice = $invoices->count() === 1 ? $invoices[0] : null;
                if (!$newInvoice || (int) $newInvoice->TotalAmount !== (int) $m['total_amount'] || (string) $newInvoice->Status !== 'unpaid') {
                    $afterMisses[] = 'new_invoice_missing_or_mismatch';
                } else {
                    $items = DB::table('InvoiceItem')->where('InvoiceID', (int) $newInvoice->id)->get();
                    if ($items->count() !== 2 || (int) $items->sum('Amount') !== (int) $m['total_amount']) {
                        $afterMisses[] = 'new_invoice_items_mismatch';
                    }
                }
            }
        }
        if (!$oldPkg || (int) $oldPkg->stop !== 1 || (string) ($oldPkg->closed_reason ?? '') !== 'settled') {
            $afterMisses[] = 'old_package_not_settled';
        }
        if (!$oldEng || (int) $oldEng->UsedSessions !== 8 || !$oldMath || (int) $oldMath->UsedSessions !== 8) {
            $afterMisses[] = 'old_courses_not_at_8_used';
        }
        if (!$sc5319 || (int) $sc5319->Stop !== 1 || (string) ($sc5319->closed_reason ?? '') !== 'waived' || (int) $sc5319->UsedSessions !== 0) {
            $afterMisses[] = 'course_5319_not_waived';
        }
        if (!$sc5339 || (int) $sc5339->Stop !== 1 || (string) ($sc5339->closed_reason ?? '') !== 'waived' || (int) $sc5339->UsedSessions !== 0) {
            $afterMisses[] = 'course_5339_not_waived';
        }
        if ($lr28420 !== null) {
            $afterMisses[] = 'lr_28420_still_present';
        }
        foreach ([...$m['close_english_session_ids'], (int) $m['close_math_completed_session_id'], ...$m['close_math_scheduled_session_ids']] as $sid) {
            $st = DB::table('ClassSession')->where('id', $sid)->value('Status');
            if ($st !== 'cancelled') {
                $afterMisses[] = "closed_session_{$sid}_not_cancelled";
            }
        }
        foreach (array_keys($m['stale_scheduled_sessions']) as $sid) {
            if (($staleRows->get((int) $sid)->Status ?? null) !== 'cancelled') {
                $afterMisses[] = "stale_session_{$sid}_not_cancelled";
            }
        }

        $state = $beforeMisses === [] ? 'before' : ($afterMisses === [] ? 'after' : 'drift');
        if ($state === 'drift') {
            $errors[] = 'state_drift';
            array_push($errors, ...$beforeMisses);
        }

        $counts = [
            'old_pkg_used' => $oldPkg ? (int) $oldPkg->used_sessions : -1,
            'old_eng_used' => $oldEng ? (int) $oldEng->UsedSessions : -1,
            'old_math_used' => $oldMath ? (int) $oldMath->UsedSessions : -1,
            'new_pkg_used' => $newPkg ? (int) $newPkg->used_sessions : 0,
            'new_pkg_remaining' => $newPkg ? (int) $newPkg->remaining_sessions : 0,
            'close_sessions' => count($m['close_english_session_ids']) + count($m['close_math_scheduled_session_ids']) + 1,
            'stale_sessions' => count($m['stale_scheduled_sessions']),
        ];
        $facts = [
            'state' => $state,
            'counts' => $counts,
            'moved_eng_course' => $movedEng ? (int) $movedEng->StudentClassID : null,
            'moved_math_course' => $movedMath ? (int) $movedMath->StudentClassID : null,
            's52818_status' => $s52818 ? strtolower((string) $s52818->Status) : null,
            'lr28420_present' => $lr28420 !== null,
            'new_pkg_id' => $newPkg ? (int) $newPkg->id : null,
            'new_invoice_id' => $newInvoice ? (int) $newInvoice->id : null,
        ];

        return [
            'state' => $state,
            'errors' => array_values(array_unique($errors)),
            'counts' => $counts,
            'digest' => hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR)),
            'new_package_id' => $newPkg ? (int) $newPkg->id : null,
            'new_english_course_id' => $newEng ? (int) $newEng->ID : null,
            'new_math_course_id' => $newMath ? (int) $newMath->ID : null,
            'new_invoice_id' => $newInvoice ? (int) $newInvoice->id : null,
            'snapshot' => [
                'old_package' => $oldPkg ? (array) $oldPkg : null,
                'old_english_course' => $oldEng ? (array) $oldEng : null,
                'old_math_course' => $oldMath ? (array) $oldMath : null,
                'course_5319' => $sc5319 ? (array) $sc5319 : null,
                'course_5339' => $sc5339 ? (array) $sc5339 : null,
                'moved_english_session' => $movedEng ? (array) $movedEng : null,
                'moved_math_session' => $movedMath ? (array) $movedMath : null,
                'session_52818' => $s52818 ? (array) $s52818 : null,
                'lr_28420' => $lr28420 ? (array) $lr28420 : null,
            ],
        ];
    }

    /** Runs $recompute and reads $read inside a rolled-back savepoint so nothing is kept. @return array<string,mixed> */
    private function dryRecompute(callable $recompute, callable $read): array
    {
        $fresh = [];
        try {
            DB::transaction(function () use ($recompute, $read, &$fresh): void {
                $recompute();
                $fresh = $read();
                throw new \LogicException('package_reassign_2219_dry_recompute');
            });
        } catch (\LogicException $e) {
            if ($e->getMessage() !== 'package_reassign_2219_dry_recompute') {
                throw $e;
            }
        }

        return $fresh;
    }
}
