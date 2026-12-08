<?php

namespace App\Operations\Strategies;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\Billing\InvoiceIssuer;
use App\Services\BillingPayableResolver;
use App\Services\ClassSessionMaterializationService;
use App\Services\ContractScheduleMatcher;
use App\Services\PackageDeductionService;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\SessionDeductionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Exact-case POP strategy (Founder 2026-12-07, campus 17, student 2219): cancels/waives 5319 & 5339 (+ duplicate 52818
 * and blank pending LR 28420) + 3 stale slots, validates teacher availability via ScheduleGuardService, creates a
 * 16-session one_on_two multi-subject package (NT$1,650 x 16 = NT$26,400) with 7+7 future slots, reassigns attended
 * 48480 (11/28) & 48876 (11/30) from package 170 via ClassSessionContractReassigner (2/14 vs 16/16), settles package
 * 170, and issues one combined unpaid NT$26,400 invoice via InvoiceIssuer (RM-PACKAGE-REASSIGN-2219.md).
 */
final class ExactPackageReassign2219Strategy
{
    public const REF = 'package-reassign-2219-20261207';

    private const EVENT = 'pop.package_reassign_2219';
    private const PACKAGE_NAME = '英數16堂多科方案（2026/12）';
    private const INVOICE_NOTE = '英數16堂多科方案（各8堂，含11/28英文與11/30數學）';
    private const COURSE_COLS = ['ID', 'UsedSessions', 'RemainingSessions'];
    private const PKG_COLS = ['id', 'used_sessions', 'remaining_sessions'];

    /** @var array<string,array<string,mixed>> */
    public const MANIFESTS = [
        self::REF => [
            'campus_id' => 17, 'student_id' => 2219, 'grade_id' => 7, 'old_package_id' => 170,
            'old_english_course_id' => 3328, 'old_math_course_id' => 3327,
            'english_subject_id' => 65, 'english_teacher_id' => 151, 'math_subject_id' => 66, 'math_teacher_id' => 289,
            'moved_english_session_id' => 48480, 'moved_english_date' => '2026-11-28', 'moved_english_start_hm' => '10:00', 'moved_english_end_hm' => '12:00',
            'moved_math_session_id' => 48876, 'moved_math_date' => '2026-11-30', 'moved_math_start_hm' => '17:00', 'moved_math_end_hm' => '19:00',
            'close_english_course_id' => 5319, 'close_english_session_ids' => [52762, 52763, 52764, 52765, 52766, 52767, 52768, 52769],
            'close_math_course_id' => 5339, 'close_math_completed_session_id' => 52818, 'close_math_blank_lr_id' => 28420,
            'close_math_leave_session_id' => 52819, 'close_math_leave_signin_id' => 22138,
            'close_math_scheduled_session_ids' => [52820, 52821, 52822, 52823, 52824, 52825, 52963],
            'stale_scheduled_sessions' => [41726 => 3328, 52256 => 5244, 52264 => 5245],
            'package_total_sessions' => 16, 'rate' => 1650, 'total_amount' => 26400, 'per_subject_amount' => 13200,
            'duration_minutes' => 120, 'class_type' => 'one_on_two',
            'new_english_dates' => ['2026-12-11', '2026-12-18', '2026-12-25', '2027-01-01', '2027-01-08', '2027-01-15', '2027-01-22'],
            'new_english_start' => '17:00:00', 'new_english_end' => '19:00:00', 'new_english_week' => 5,
            'new_math_dates' => ['2026-12-14', '2026-12-21', '2026-12-28', '2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25'],
            'new_math_start' => '19:00:00', 'new_math_end' => '21:00:00', 'new_math_week' => 1,
        ],
    ];

    /** @param array<string,mixed> $parameters @return array<string,mixed> */
    public function plan(array $parameters): array
    {
        $ref = (string) ($parameters['decision_reference'] ?? '');
        $m = self::MANIFESTS[$ref] ?? null;
        if ($m === null) return ['ok' => false, 'errors' => ['case_parameters_mismatch'], 'state' => 'unknown', 'snapshot' => []];
        $live = $this->inspect($m);
        $ok = $live['errors'] === [];

        return ['ok' => $ok, 'errors' => $live['errors'], 'state' => $live['state'], 'reference' => $ref, 'counts' => $live['counts'], 'digest' => $live['digest'], 'snapshot' => $ok && $live['state'] === 'before' ? ['reference' => $ref] + $live['snapshot'] : []];
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function execute(array $plan, array $context): array
    {
        if (!($plan['ok'] ?? false)) throw new RuntimeException('package_reassign_2219_plan_not_ready');
        if (($plan['state'] ?? null) === 'after') return ['ok' => true, 'already_applied' => true, 'updated' => 0, 'snapshot' => []];
        $ref = (string) ($plan['reference'] ?? '');
        $m = self::MANIFESTS[$ref] ?? null;
        $digest = is_string($plan['digest'] ?? null) ? $plan['digest'] : '';
        if ($m === null || ($plan['state'] ?? null) !== 'before' || $digest === '') throw new RuntimeException('package_reassign_2219_plan_not_ready');

        return DB::transaction(function () use ($m, $ref, $digest, $context): array {
            $this->lock($m);
            $live = $this->inspect($m);
            if ($live['errors'] !== [] || $live['state'] !== 'before' || $live['digest'] !== $digest) {
                throw new RuntimeException('package_reassign_2219_drift:' . implode(',', array_slice($live['errors'] ?: ['drift'], 0, 20)));
            }
            $snapshot = ['reference' => $ref] + $live['snapshot'];

            // 1. Cancel & waive 5319/5339 (+ delete blank pending LR 28420) and 3 stale past slots.
            $cancel = static fn (array $ids, int $cid, string $from, string $err) => DB::table('ClassSession')
                ->whereIn('id', $ids)->where('StudentClassID', $cid)->where('Status', $from)
                ->update(['Status' => 'cancelled', 'updated_at' => now()]) === count($ids) ?: throw new RuntimeException($err);
            $cancel($m['close_english_session_ids'], (int) $m['close_english_course_id'], 'scheduled', 'cancel_5319_failed');
            $blankLr = LearningRecord::query()->whereKey((int) $m['close_math_blank_lr_id'])->firstOrFail();
            $blankLr->delete(); // through the model so its `deleting` snapshot runs (TD-074)
            $cancel([(int) $m['close_math_completed_session_id']], (int) $m['close_math_course_id'], 'completed', 'cancel_52818_failed');
            DB::table('StudentSingIn')->where('id', (int) $m['close_math_leave_signin_id'])->where('ClassSessionID', (int) $m['close_math_leave_session_id'])->whereNull('VoidedAt')
                ->update(['VoidedAt' => now(), 'VoidedByUserID' => null, 'VoidReason' => "POP {$ref}: waive mistaken course 5339"]) === 1 ?: throw new RuntimeException('void_22138_failed');
            $cancel([(int) $m['close_math_leave_session_id']], (int) $m['close_math_course_id'], 'leave', 'cancel_52819_failed');
            $cancel($m['close_math_scheduled_session_ids'], (int) $m['close_math_course_id'], 'scheduled', 'cancel_5339_failed');
            foreach ([(int) $m['close_english_course_id'], (int) $m['close_math_course_id']] as $cid) {
                SessionDeductionService::recomputeCounters($cid);
                DB::table('StudentClass')->where('ID', $cid)->update(['Stop' => 1, 'closed_reason' => 'waived']);
            }
            foreach ($m['stale_scheduled_sessions'] as $sid => $cid) $cancel([(int) $sid], (int) $cid, 'scheduled', "cancel_stale_{$sid}_failed");
            if ($conflicts = $this->teacherConflicts($m)) throw new RuntimeException('package_reassign_2219_teacher_conflict:' . implode(',', $conflicts));

            // 2. Create 16-session package, two member contracts, and 7+7 future slots (FIT-1).
            $tot = (int) $m['package_total_sessions'];
            $dur = (int) $m['duration_minutes'];
            $pkg = CoursePackage::create(['student_id' => (int) $m['student_id'], 'campus_id' => (int) $m['campus_id'], 'name' => self::PACKAGE_NAME, 'billing_mode' => 'count', 'settlement_day' => null, 'total_sessions' => $tot, 'remaining_sessions' => $tot, 'used_sessions' => 0, 'rate' => (float) $m['rate'], 'rate_unit' => 'session', 'class_type' => (string) $m['class_type'], 'paid' => false, 'paid_at' => null, 'stop' => false, 'enabled' => true]);
            $base = ['StudentID' => (int) $m['student_id'], 'GradeID' => (int) $m['grade_id'], 'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => (int) $m['total_amount'], 'Pay' => 0, 'Paid' => 0, 'PayDate' => null, 'Disconunt' => 0, 'Rate' => (int) $m['rate'], 'rate_unit' => 'session', 'deduction_basis' => 'fixed_session', 'ScheduleMode' => 'count', 'ClassType' => (string) $m['class_type'], 'SessionCount' => $tot, 'RemainingSessions' => $tot, 'UsedSessions' => 0, 'SessionDuration' => $dur, 'PurchasedMinutes' => $tot * $dur, 'RemainingMinutes' => $tot * $dur, 'Stop' => 0, 'PackageID' => (int) $pkg->id, 'PackageTotalSessions' => $tot, 'PackageName' => self::PACKAGE_NAME];
            $engDates = $m['new_english_dates'];
            $mathDates = $m['new_math_dates'];
            $newEng = StudentClass::create($base + ['SubjectID' => (int) $m['english_subject_id'], 'TeacherID' => (int) $m['english_teacher_id'], 'StartDate' => $m['moved_english_date'] . ' 00:00:00', 'EndDate' => end($engDates) . ' 00:00:00', 'week' => (int) $m['new_english_week'], 'time' => $m['new_english_start'], 'week1' => (int) $m['new_english_week'], 'time1' => $m['new_english_start'], 'duration1' => $dur]);
            $newMath = StudentClass::create($base + ['SubjectID' => (int) $m['math_subject_id'], 'TeacherID' => (int) $m['math_teacher_id'], 'StartDate' => $m['moved_math_date'] . ' 00:00:00', 'EndDate' => end($mathDates) . ' 00:00:00', 'week' => (int) $m['new_math_week'], 'time' => $m['new_math_start'], 'week1' => (int) $m['new_math_week'], 'time1' => $m['new_math_start'], 'duration1' => $dur]);
            $materializer = app(ClassSessionMaterializationService::class);
            $createdIds = [];
            foreach ([[(int) $newEng->ID, $engDates, $m['new_english_start'], $m['new_english_end']], [(int) $newMath->ID, $mathDates, $m['new_math_start'], $m['new_math_end']]] as [$cid, $dates, $st, $et]) {
                foreach ($dates as $d) {
                    $up = $materializer->upsertSlot(['StudentClassID' => $cid, 'SubjectID' => null, 'SessionDate' => $d, 'StartTime' => $st, 'EndTime' => $et, 'Status' => 'scheduled', 'IsContractException' => false]);
                    if (!$up['created']) throw new RuntimeException("slot_exists_{$cid}_{$d}");
                    $createdIds[] = (int) $up['session']->id;
                }
            }

            // 3. Reassign 48480 (11/28) and 48876 (11/30) into new package members (syncs package_session_ledger).
            $reassigner = new ClassSessionContractReassigner();
            $matcher = app(ContractScheduleMatcher::class);
            foreach ([[(int) $m['moved_english_session_id'], (int) $newEng->ID, $m['moved_english_date'], $m['moved_english_start_hm'], $m['moved_english_end_hm'], $newEng], [(int) $m['moved_math_session_id'], (int) $newMath->ID, $m['moved_math_date'], $m['moved_math_start_hm'], $m['moved_math_end_hm'], $newMath]] as [$sid, $tid, $date, $stHm, $etHm, $course]) {
                $moved = $reassigner->reassign($sid, $tid, "POP {$ref}: reassign {$date} to pkg {$pkg->id} sc {$tid}", null, false);
                if (isset($moved['error']) || isset($moved['locked'])) throw new RuntimeException("reassign_{$sid}_failed:" . ($moved['error'] ?? 'locked'));
                DB::table('ClassSession')->where('id', $sid)->where('StudentClassID', $tid)->update(['IsContractException' => $matcher->matchesContract((string) $date, (string) $stHm, (string) $etHm, $course) ? 0 : 1, 'updated_at' => now()]);
                $si = DB::table('StudentSingIn')->where('ClassSessionID', $sid)->where('StudentClassID', $tid)->whereNull('VoidedAt')->first(['id', 'Get1byID']);
                if (!$si) throw new RuntimeException("signin_missing_{$sid}");
                if ((int) ($si->Get1byID ?? 0) !== 1) DB::table('StudentSingIn')->where('id', (int) $si->id)->update(['Get1byID' => 1]);
            }

            // 4. Settle old package 170 and issue combined NT$26,400 unpaid invoice via InvoiceIssuer.
            DB::table('course_packages')->where('id', (int) $m['old_package_id'])->update(['stop' => 1, 'closed_reason' => 'settled', 'updated_at' => now()]);
            $invoice = app(InvoiceIssuer::class)->issue(
                ['StudentID' => (int) $m['student_id'], 'StudentClassID' => (int) $newEng->ID, 'IssueDate' => now()->toDateString(), 'TotalAmount' => (int) $m['total_amount'], 'ScheduleModeAtIssue' => 'count', 'Note' => self::INVOICE_NOTE],
                [['StudentClassID' => (int) $newEng->ID, 'Description' => '英文 8 堂（含 11/28，12/11–01/22）', 'Amount' => (int) $m['per_subject_amount'], 'PeriodStart' => $m['moved_english_date'], 'PeriodEnd' => end($engDates)], ['StudentClassID' => (int) $newMath->ID, 'Description' => '數學 8 堂（含 11/30，12/14–01/25）', 'Amount' => (int) $m['per_subject_amount'], 'PeriodStart' => $m['moved_math_date'], 'PeriodEnd' => end($mathDates)]]
            );
            ClassSession::resetSettlementLockCache();
            $after = $this->inspect($m);
            if ($after['errors'] !== [] || $after['state'] !== 'after') throw new RuntimeException('package_reassign_2219_postcheck_failed:' . implode(',', array_slice($after['errors'] ?: ['not_after'], 0, 20)));
            $snapshot['created'] = ['new_package_id' => (int) $pkg->id, 'new_english_course_id' => (int) $newEng->ID, 'new_math_course_id' => (int) $newMath->ID, 'new_invoice_id' => (int) $invoice->id, 'created_session_ids' => $createdIds];
            $cid = (string) Str::uuid();
            SecurityAuditEvent::append(self::EVENT, 'success', ['actor_type' => 'pop-runner', 'campus_id' => (int) $m['campus_id'], 'subject_type' => 'course_package', 'subject_id' => (string) $pkg->id, 'correlation_id' => $cid], ['reason_code' => $ref, 'pop_operation_id' => (string) ($context['operation_id'] ?? ''), 'source' => "pkg{$m['old_package_id']}->pkg{$pkg->id}", 'row_count' => count($createdIds) + 2, 'outcome' => 'success'], true);
            if (!DB::table('security_audit_events')->where('correlation_id', $cid)->exists()) throw new RuntimeException('audit_not_persisted');

            return ['ok' => true, 'updated' => count($createdIds) + 2, 'new_package_id' => (int) $pkg->id, 'new_english_course_id' => (int) $newEng->ID, 'new_math_course_id' => (int) $newMath->ID, 'new_invoice_id' => (int) $invoice->id, 'snapshot' => $snapshot];
        }, 3);
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $result @return array<string,mixed> */
    public function verify(array $plan, array $result): array
    {
        $m = self::MANIFESTS[(string) ($plan['reference'] ?? ($result['snapshot']['reference'] ?? ''))] ?? null;
        if ($m === null) return ['ok' => false, 'errors' => ['case_parameters_mismatch'], 'checks' => []];
        $errors = ($result['ok'] ?? false) ? [] : ['execution_result_missing'];
        if (!($result['already_applied'] ?? false) && empty($result['snapshot'])) $errors[] = 'snapshot_missing';
        $live = $this->inspect($m);
        array_push($errors, ...$live['errors']);
        if ($live['state'] !== 'after') $errors[] = 'state_not_after';

        foreach ([
            ['StudentClass', 'ID', self::COURSE_COLS, [(int) $m['old_english_course_id'], (int) $m['old_math_course_id'], (int) $m['close_english_course_id'], (int) $m['close_math_course_id'], $live['new_english_course_id'] ?? null, $live['new_math_course_id'] ?? null], [SessionDeductionService::class, 'recomputeCounters']],
            ['course_packages', 'id', self::PKG_COLS, [(int) $m['old_package_id'], $live['new_package_id'] ?? null], [PackageDeductionService::class, 'recomputeCounters']],
        ] as [$table, $pk, $cols, $ids, $recompute]) {
            foreach (array_filter($ids) as $id) {
                $stored = (array) DB::table($table)->where($pk, (int) $id)->first($cols);
                $fresh = $this->dryRecompute(fn () => $recompute((int) $id), fn () => (array) DB::table($table)->where($pk, (int) $id)->first($cols));
                foreach ($cols as $col) {
                    if ((string) ($stored[$col] ?? '') !== (string) ($fresh[$col] ?? '')) $errors[] = "{$table}_drift_{$id}:{$col}";
                }
            }
        }
        if (isset($live['new_english_course_id'], $live['new_invoice_id'])) {
            $lead = StudentClass::query()->whereKey((int) $live['new_english_course_id'])->first();
            if ($lead && BillingPayableResolver::isAmountPendingConfirmation($lead, app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $lead->ID], [$lead])[(int) $lead->ID] ?? [])) {
                $errors[] = 'new_invoice_amount_pending_confirmation';
            }
        }

        return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'checks' => ['standalone_waived_and_cancelled', 'stale_sessions_cancelled', 'new_package_created_with_14_future_slots', 'overused_lessons_reassigned_with_package_ledger', 'combined_invoice_issued_26400', 'counters_recomputed']];
    }

    private function lock(array $m): void
    {
        $teachers = [(int) $m['english_teacher_id'], (int) $m['math_teacher_id']];
        sort($teachers);
        DB::table('User')->whereIn('id', $teachers)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('Student')->where('id', (int) $m['student_id'])->lockForUpdate()->first(['id']);
        $cids = array_values(array_unique([(int) $m['old_math_course_id'], (int) $m['old_english_course_id'], (int) $m['close_english_course_id'], (int) $m['close_math_course_id'], ...array_values($m['stale_scheduled_sessions'])]));
        sort($cids);
        DB::table('StudentClass')->whereIn('ID', $cids)->orderBy('ID')->lockForUpdate()->get(['ID']);
        DB::table('course_packages')->where('student_id', (int) $m['student_id'])->orderBy('id')->lockForUpdate()->get(['id']);
        $sids = array_values(array_unique([(int) $m['moved_english_session_id'], (int) $m['moved_math_session_id'], ...$m['close_english_session_ids'], (int) $m['close_math_completed_session_id'], (int) $m['close_math_leave_session_id'], ...$m['close_math_scheduled_session_ids'], ...array_keys($m['stale_scheduled_sessions'])]));
        sort($sids);
        DB::table('ClassSession')->whereIn('id', $sids)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('LearningRecord')->whereIn('ClassSessionID', [(int) $m['moved_english_session_id'], (int) $m['moved_math_session_id'], (int) $m['close_math_completed_session_id'], (int) $m['close_math_leave_session_id']])->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('StudentSingIn')->whereIn('ClassSessionID', [(int) $m['moved_english_session_id'], (int) $m['moved_math_session_id'], (int) $m['close_math_leave_session_id']])->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** @param array<string,mixed> $m @return list<string> */
    private function teacherConflicts(array $m): array
    {
        $guard = app(ScheduleGuardService::class);
        $out = [];
        foreach ([['eng', (int) $m['english_teacher_id'], $m['new_english_dates'], '17:00', '19:00'], ['math', (int) $m['math_teacher_id'], $m['new_math_dates'], '19:00', '21:00']] as [$tag, $tid, $dates, $st, $et]) {
            $slots = collect($dates)->map(fn (string $d): array => ['date' => $d, 'start_time' => $st, 'end_time' => $et]);
            if ($guard->validateOccurrences(['teacher_id' => $tid, 'branch_id' => (int) $m['campus_id'], 'room_id' => null, 'class_type' => (string) $m['class_type'], 'exclude_student_id' => (int) $m['student_id']], $slots, true, true) !== []) {
                $out[] = "teacher_conflict_{$tag}";
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $m @return array<string,mixed> */
    private function inspect(array $m): array
    {
        $errors = [];
        $stuId = (int) $m['student_id'];
        $cid = (int) $m['campus_id'];
        if ((int) DB::table('Student')->where('id', $stuId)->value('CampusID') !== $cid) $errors[] = 'student_missing_or_campus';
        $oldPkg = DB::table('course_packages')->where('id', (int) $m['old_package_id'])->first();
        if (!$oldPkg || (int) $oldPkg->student_id !== $stuId || (int) $oldPkg->campus_id !== $cid || (int) $oldPkg->total_sessions !== 16 || (int) $oldPkg->used_sessions !== 16 || (int) $oldPkg->remaining_sessions !== 0) $errors[] = 'old_package_mismatch';

        $courses = DB::table('StudentClass')->whereIn('ID', [(int) $m['old_english_course_id'], (int) $m['old_math_course_id'], (int) $m['close_english_course_id'], (int) $m['close_math_course_id']])->get()->keyBy('ID');
        [$oldEng, $oldMath, $sc5319, $sc5339] = [$courses->get($m['old_english_course_id']), $courses->get($m['old_math_course_id']), $courses->get($m['close_english_course_id']), $courses->get($m['close_math_course_id'])];
        foreach ([
            [$oldEng, $m['english_subject_id'], $m['english_teacher_id'], (int) $m['old_package_id'], 'old_english_course_mismatch'],
            [$oldMath, $m['math_subject_id'], $m['math_teacher_id'], (int) $m['old_package_id'], 'old_math_course_mismatch'],
            [$sc5319, $m['english_subject_id'], $m['english_teacher_id'], null, 'close_english_course_mismatch'],
            [$sc5339, $m['math_subject_id'], $m['math_teacher_id'], null, 'close_math_course_mismatch'],
        ] as [$c, $sub, $t, $pkgExpected, $err]) {
            if (!$c || (int) $c->StudentID !== $stuId || (int) $c->SubjectID !== (int) $sub || (int) $c->TeacherID !== (int) $t || ($pkgExpected === null ? ($c->PackageID !== null || (int) $c->Paid !== 0) : (int) $c->PackageID !== $pkgExpected)) $errors[] = $err;
        }
        $closedIds = [(int) $m['close_english_course_id'], (int) $m['close_math_course_id']];
        if (DB::table('Invoice')->whereIn('StudentClassID', $closedIds)->count() + DB::table('InvoiceItem')->whereIn('StudentClassID', $closedIds)->count() + DB::table('payment_reports')->whereIn('StudentClassID', $closedIds)->count() > 0) $errors[] = 'billing_present_on_5319_or_5339';

        $movedEng = DB::table('ClassSession')->where('id', (int) $m['moved_english_session_id'])->first();
        $movedMath = DB::table('ClassSession')->where('id', (int) $m['moved_math_session_id'])->first();
        $engSignIns = DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['moved_english_session_id'])->whereNull('VoidedAt')->get();
        $mathSignIns = DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['moved_math_session_id'])->whereNull('VoidedAt')->get();
        foreach ([
            [$movedEng, $m['moved_english_session_id'], $m['moved_english_date'], $m['moved_english_start_hm'], $m['moved_english_end_hm'], $engSignIns, $m['english_teacher_id'], 'english'],
            [$movedMath, $m['moved_math_session_id'], $m['moved_math_date'], $m['moved_math_start_hm'], $m['moved_math_end_hm'], $mathSignIns, $m['math_teacher_id'], 'math'],
        ] as [$s, $sid, $d, $st, $et, $sis, $tid, $tag]) {
            if (!$s || substr((string) $s->SessionDate, 0, 10) !== $d || substr((string) $s->StartTime, 0, 5) !== $st || substr((string) $s->EndTime, 0, 5) !== $et || strtolower((string) $s->Status) !== 'attended') $errors[] = "moved_{$tag}_session_mismatch";
            if ($sis->count() !== 1 || (int) $sis[0]->SessionDeducted !== 1) $errors[] = "moved_{$tag}_signin_mismatch";
            $lrs = DB::table('LearningRecord')->where('ClassSessionID', (int) $sid)->whereNull('VoidedAt')->get();
            if ($lrs->count() !== 1 || (int) $lrs[0]->TeacherID !== (int) $tid) $errors[] = "moved_{$tag}_lr_mismatch";
            $net = (int) (DB::table('session_deduction_ledger')->where('class_session_id', (int) $sid)->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE 0 END) - SUM(CASE WHEN event_type = 'reverse' THEN 1 ELSE 0 END) as net")->value('net') ?? 0);
            if ($net !== 1) $errors[] = "moved_{$tag}_ledger_mismatch";
        }

        $s5319 = DB::table('ClassSession')->whereIn('id', $m['close_english_session_ids'])->get()->keyBy('id');
        $s5339Sched = DB::table('ClassSession')->whereIn('id', $m['close_math_scheduled_session_ids'])->get()->keyBy('id');
        $s52818 = DB::table('ClassSession')->where('id', (int) $m['close_math_completed_session_id'])->first();
        $s52819 = DB::table('ClassSession')->where('id', (int) $m['close_math_leave_session_id'])->first();
        $si22138 = DB::table('StudentSingIn')->where('id', (int) $m['close_math_leave_signin_id'])->first();
        $lr28420 = DB::table('LearningRecord')->where('id', (int) $m['close_math_blank_lr_id'])->first();
        $staleRows = DB::table('ClassSession')->whereIn('id', array_keys($m['stale_scheduled_sessions']))->get()->keyBy('id');
        if ($s5319->count() !== count($m['close_english_session_ids']) || DB::table('ClassSession')->where('StudentClassID', (int) $m['close_english_course_id'])->count() !== count($m['close_english_session_ids'])) $errors[] = 'close_english_sessions_missing';
        if ($s5339Sched->count() !== count($m['close_math_scheduled_session_ids']) || !$s52818 || (int) $s52818->StudentClassID !== (int) $m['close_math_course_id'] || !$s52819 || (int) $s52819->StudentClassID !== (int) $m['close_math_course_id'] || DB::table('ClassSession')->where('StudentClassID', (int) $m['close_math_course_id'])->count() !== count($m['close_math_scheduled_session_ids']) + 2) $errors[] = 'close_math_sessions_missing';
        if (!$si22138 || (int) $si22138->StudentClassID !== (int) $m['close_math_course_id'] || (int) $si22138->ClassSessionID !== (int) $m['close_math_leave_session_id'] || strtolower((string) $si22138->Status) !== 'leave' || (int) $si22138->SessionDeducted !== 0) $errors[] = 'leave_22138_signin_mismatch';
        if (DB::table('StudentSingIn')->whereIn('StudentClassID', $closedIds)->whereNull('VoidedAt')->where('id', '!=', (int) $m['close_math_leave_signin_id'])->exists()) $errors[] = 'unexpected_active_signin_on_5319_or_5339';
        if (DB::table('LearningRecord')->where('ClassSessionID', (int) $m['close_math_leave_session_id'])->whereNull('VoidedAt')->exists() || DB::table('session_deduction_ledger')->where('class_session_id', (int) $m['close_math_leave_session_id'])->exists()) $errors[] = 'leave_52819_has_unexpected_activity';
        if ($staleRows->count() !== count($m['stale_scheduled_sessions'])) $errors[] = 'stale_sessions_missing';
        foreach ($m['stale_scheduled_sessions'] as $sid => $owner) {
            if (($staleRows->get((int) $sid)->StudentClassID ?? 0) != $owner) $errors[] = "stale_session_{$sid}_owner_mismatch";
            if (DB::table('StudentSingIn')->where('ClassSessionID', (int) $sid)->whereNull('VoidedAt')->exists() || DB::table('LearningRecord')->where('ClassSessionID', (int) $sid)->whereNull('VoidedAt')->exists()) $errors[] = "stale_session_{$sid}_has_activity";
        }
        if (DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['close_math_completed_session_id'])->whereNull('VoidedAt')->exists() || DB::table('session_deduction_ledger')->where('class_session_id', (int) $m['close_math_completed_session_id'])->exists()) $errors[] = 'duplicate_52818_has_attendance_activity';
        if ($lr28420 && ((int) $lr28420->ClassSessionID !== (int) $m['close_math_completed_session_id'] || strtolower((string) $lr28420->Status) !== 'pending' || $lr28420->ApprovedAt !== null || !empty($lr28420->ApprovedBy) || $lr28420->VoidedAt !== null || (bool) $lr28420->SessionDeducted || !collect([...LearningRecord::BODY_FIELDS, 'ReviewNote', 'VoidReason'])->every(fn ($f) => trim((string) ($lr28420->{$f} ?? '')) === ''))) {
            $errors[] = 'lr_28420_not_blank_pending';
        }

        $newPkgs = DB::table('course_packages')->where('student_id', $stuId)->where('id', '>', (int) $m['old_package_id'])->orderBy('id')->get();
        $before = array_values(array_filter([
            $newPkgs->isNotEmpty() ? 'new_package_already_exists' : null,
            !$oldPkg || (int) $oldPkg->stop !== 0 ? 'old_package_already_stopped' : null,
            !$oldEng || (int) $oldEng->UsedSessions !== 9 ? 'old_english_used_not_9' : null,
            !$oldMath || (int) $oldMath->UsedSessions !== 9 ? 'old_math_used_not_9' : null,
            !$movedEng || (int) $movedEng->StudentClassID !== (int) $m['old_english_course_id'] ? 'moved_english_not_on_3328' : null,
            !$movedMath || (int) $movedMath->StudentClassID !== (int) $m['old_math_course_id'] ? 'moved_math_not_on_3327' : null,
            !$sc5319 || (int) $sc5319->Stop !== 0 || trim((string) ($sc5319->closed_reason ?? '')) !== '' ? 'course_5319_not_open' : null,
            !$sc5339 || (int) $sc5339->Stop !== 0 || trim((string) ($sc5339->closed_reason ?? '')) !== '' ? 'course_5339_not_open' : null,
            ($s52818->Status ?? null) !== 'completed' ? 'session_52818_not_completed' : null,
            ($s52819->Status ?? null) !== 'leave' ? 'session_52819_not_leave' : null,
            !$si22138 || $si22138->VoidedAt !== null ? 'signin_22138_not_active_leave' : null,
            !$lr28420 ? 'lr_28420_missing' : null,
            DB::table('Invoice')->where('StudentID', $stuId)->where('Status', 'unpaid')->exists() ? 'unpaid_invoice_already_exists' : null,
        ]));
        foreach ([...$m['close_english_session_ids'], ...$m['close_math_scheduled_session_ids'], ...array_keys($m['stale_scheduled_sessions'])] as $sid) {
            if ((($s5319->get($sid) ?? $s5339Sched->get($sid) ?? $staleRows->get((int) $sid))->Status ?? null) !== 'scheduled') $before[] = "session_{$sid}_not_scheduled";
        }

        $after = [];
        $newPkg = $newPkgs->count() === 1 ? $newPkgs[0] : null;
        $newEng = $newMath = $newInvoice = null;
        if (!$newPkg || (int) $newPkg->total_sessions !== 16 || (int) $newPkg->used_sessions !== 2 || (int) $newPkg->remaining_sessions !== 14 || (int) round((float) $newPkg->rate) !== (int) $m['rate'] || (int) $newPkg->stop !== 0) {
            $after[] = 'new_package_not_ready';
        } else {
            $members = DB::table('StudentClass')->where('PackageID', (int) $newPkg->id)->orderBy('ID')->get();
            $newEng = $members->first(fn ($c) => (int) $c->SubjectID === (int) $m['english_subject_id']);
            $newMath = $members->first(fn ($c) => (int) $c->SubjectID === (int) $m['math_subject_id']);
            if ($members->count() !== 2 || !$newEng || !$newMath) {
                $after[] = 'new_package_members_mismatch';
            } else {
                if ((int) $newEng->UsedSessions !== 1 || (int) $newMath->UsedSessions !== 1) $after[] = 'new_package_member_used_mismatch';
                if (!$movedEng || (int) $movedEng->StudentClassID !== (int) $newEng->ID || !$movedMath || (int) $movedMath->StudentClassID !== (int) $newMath->ID) $after[] = 'moved_sessions_not_on_new_courses';
                if ($engSignIns->count() === 1 && ((int) $engSignIns[0]->StudentClassID !== (int) $newEng->ID || (int) $engSignIns[0]->Get1byID !== 1)) $after[] = 'moved_english_signin_not_synced';
                if ($mathSignIns->count() === 1 && ((int) $mathSignIns[0]->StudentClassID !== (int) $newMath->ID || (int) $mathSignIns[0]->Get1byID !== 1)) $after[] = 'moved_math_signin_not_synced';
                $datesOf = static fn (int $c): array => DB::table('ClassSession')->where('StudentClassID', $c)->where('Status', 'scheduled')->orderBy('SessionDate')->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all();
                if ($datesOf((int) $newEng->ID) !== $m['new_english_dates'] || $datesOf((int) $newMath->ID) !== $m['new_math_dates']) $after[] = 'new_future_dates_mismatch';
                if ((int) PackageSessionLedger::where('package_id', (int) $newPkg->id)->sum('delta') !== -2) $after[] = 'new_package_ledger_net_not_minus_2';
                $invoices = DB::table('Invoice')->where('StudentID', $stuId)->where('StudentClassID', (int) $newEng->ID)->where('Status', '!=', 'void')->get();
                $newInvoice = $invoices->count() === 1 ? $invoices[0] : null;
                if (!$newInvoice || (int) $newInvoice->TotalAmount !== (int) $m['total_amount'] || (string) $newInvoice->Status !== 'unpaid' || DB::table('InvoiceItem')->where('InvoiceID', (int) $newInvoice->id)->count() !== 2 || (int) DB::table('InvoiceItem')->where('InvoiceID', (int) $newInvoice->id)->sum('Amount') !== (int) $m['total_amount']) $after[] = 'new_invoice_mismatch';
            }
        }
        if (!$oldPkg || (int) $oldPkg->stop !== 1 || (string) ($oldPkg->closed_reason ?? '') !== 'settled') $after[] = 'old_package_not_settled';
        if (!$oldEng || (int) $oldEng->UsedSessions !== 8 || !$oldMath || (int) $oldMath->UsedSessions !== 8) $after[] = 'old_courses_not_at_8_used';
        if (!$sc5319 || (int) $sc5319->Stop !== 1 || (string) ($sc5319->closed_reason ?? '') !== 'waived' || (int) $sc5319->UsedSessions !== 0 || !$sc5339 || (int) $sc5339->Stop !== 1 || (string) ($sc5339->closed_reason ?? '') !== 'waived' || (int) $sc5339->UsedSessions !== 0) $after[] = 'standalone_not_waived';
        if ($lr28420 !== null) $after[] = 'lr_28420_still_present';
        if (!$si22138 || $si22138->VoidedAt === null) $after[] = 'signin_22138_not_voided';
        foreach ([...$m['close_english_session_ids'], (int) $m['close_math_completed_session_id'], (int) $m['close_math_leave_session_id'], ...$m['close_math_scheduled_session_ids'], ...array_keys($m['stale_scheduled_sessions'])] as $sid) {
            if (DB::table('ClassSession')->where('id', (int) $sid)->value('Status') !== 'cancelled') $after[] = "session_{$sid}_not_cancelled";
        }

        $state = $before === [] ? 'before' : ($after === [] ? 'after' : 'drift');
        if ($state === 'before') array_push($errors, ...$this->teacherConflicts($m));
        elseif ($state === 'drift') { $errors[] = 'state_drift'; array_push($errors, ...$before); }

        $counts = ['old_pkg_used' => $oldPkg ? (int) $oldPkg->used_sessions : -1, 'old_eng_used' => $oldEng ? (int) $oldEng->UsedSessions : -1, 'old_math_used' => $oldMath ? (int) $oldMath->UsedSessions : -1, 'new_pkg_used' => $newPkg ? (int) $newPkg->used_sessions : 0, 'new_pkg_remaining' => $newPkg ? (int) $newPkg->remaining_sessions : 0, 'close_sessions' => count($m['close_english_session_ids']) + count($m['close_math_scheduled_session_ids']) + 2, 'stale_sessions' => count($m['stale_scheduled_sessions'])];
        $facts = ['state' => $state, 'counts' => $counts, 'moved_eng_course' => $movedEng ? (int) $movedEng->StudentClassID : null, 'moved_math_course' => $movedMath ? (int) $movedMath->StudentClassID : null, 's52818_status' => $s52818 ? strtolower((string) $s52818->Status) : null, 's52819_status' => $s52819 ? strtolower((string) $s52819->Status) : null, 'si22138_voided' => $si22138 ? ($si22138->VoidedAt !== null) : null, 'lr28420_present' => $lr28420 !== null, 'new_pkg_id' => $newPkg ? (int) $newPkg->id : null, 'new_invoice_id' => $newInvoice ? (int) $newInvoice->id : null];

        return [
            'state' => $state, 'errors' => array_values(array_unique($errors)), 'counts' => $counts,
            'digest' => hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR)),
            'new_package_id' => $newPkg ? (int) $newPkg->id : null, 'new_english_course_id' => $newEng ? (int) $newEng->ID : null,
            'new_math_course_id' => $newMath ? (int) $newMath->ID : null, 'new_invoice_id' => $newInvoice ? (int) $newInvoice->id : null,
            'snapshot' => [
                'old_package' => $oldPkg ? (array) $oldPkg : null, 'old_english_course' => $oldEng ? (array) $oldEng : null,
                'old_math_course' => $oldMath ? (array) $oldMath : null, 'course_5319' => $sc5319 ? (array) $sc5319 : null,
                'course_5339' => $sc5339 ? (array) $sc5339 : null, 'moved_english_session' => $movedEng ? (array) $movedEng : null,
                'moved_math_session' => $movedMath ? (array) $movedMath : null,
                'moved_english_signin' => $engSignIns->count() === 1 ? (array) $engSignIns[0] : null,
                'moved_math_signin' => $mathSignIns->count() === 1 ? (array) $mathSignIns[0] : null,
                'session_52818' => $s52818 ? (array) $s52818 : null, 'session_52819' => $s52819 ? (array) $s52819 : null,
                'signin_22138' => $si22138 ? (array) $si22138 : null, 'lr_28420' => $lr28420 ? (array) $lr28420 : null,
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
            if ($e->getMessage() !== 'package_reassign_2219_dry_recompute') throw $e;
        }

        return $fresh;
    }
}
