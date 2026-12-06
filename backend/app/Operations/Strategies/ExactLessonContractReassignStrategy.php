<?php

namespace App\Operations\Strategies;

use App\Models\ClassSession;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\ClassSessionMaterializationService;
use App\Services\ContractScheduleMatcher;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Services\Scheduling\ClassSessionDeleteGuard;
use App\Services\SessionDeductionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Exact-case POP strategy (Founder decision 2026-12-07): move attended ClassSession 48562 (2026-11-09 16:00-18:00)
 * from paid one_on_three StudentClass 4804 to free tutoring StudentClass 4955 via ClassSessionContractReassigner,
 * sync StudentSingIn.Get1byID to 4955.by1, remove legacy reschedule pair 16256/16255 on 4804, restore 4804's
 * 2026-12-30 18:00-20:00 scheduled slot, cancel 4955's surplus tail 50243 (2027-01-11), align 4955 StartDate/EndDate
 * (2026-11-09..2027-01-04), and recompute counters via SessionDeductionService. Money/billing tables are untouched.
 * No production rollback adapter: execute snapshots full before-state + created_session_id (RM-LESSON-REASSIGN-48562.md).
 */
final class ExactLessonContractReassignStrategy
{
    /** @var array<string,array<string,int|string>> */
    public const MANIFESTS = [
        'reassign-lesson-48562-to-4955-20261207' => [
            'campus_id' => 9, 'student_id' => 44, 'subject_id' => 66, 'teacher_id' => 53,
            'from_course_id' => 4804, 'to_course_id' => 4955,
            'moved_session_id' => 48562, 'moved_date' => '2026-11-09', 'moved_start_hm' => '16:00', 'moved_end_hm' => '18:00',
            'restore_date' => '2026-12-30', 'restore_start' => '18:00:00', 'restore_end' => '20:00:00',
            'tail_session_id' => 50243, 'tail_date' => '2027-01-11', 'tail_start_hm' => '16:00',
            'reschedule_anchor_schedule_id' => 16255, 'reschedule_dest_schedule_id' => 16256,
            'to_start_before' => '2026-11-16', 'to_start_after' => '2026-11-09',
            'to_end_before' => '2027-01-11', 'to_end_after' => '2027-01-04',
        ],
    ];

    private const EVENT = 'pop.lesson_reassign_48562';
    private const COUNTER_COLUMNS = ['ID', 'UsedSessions', 'RemainingSessions'];
    private const MONEY_COLUMNS = ['Charge', 'Rate', 'Paid', 'Pay', 'PayDate'];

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
            'ok' => $ok, 'errors' => $live['errors'], 'state' => $live['state'], 'reference' => $reference,
            'counts' => $live['counts'], 'digest' => $live['digest'],
            'snapshot' => $ok && $live['state'] === 'before' ? ['reference' => $reference] + $live['snapshot'] : [],
        ];
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function execute(array $plan, array $context): array
    {
        if (!($plan['ok'] ?? false)) throw new RuntimeException('lesson_reassign_48562_plan_not_ready');
        if (($plan['state'] ?? null) === 'after') return ['ok' => true, 'already_applied' => true, 'updated' => 0, 'snapshot' => []];
        $reference = (string) ($plan['reference'] ?? '');
        $m = self::MANIFESTS[$reference] ?? null;
        if ($m === null || ($plan['state'] ?? null) !== 'before') throw new RuntimeException('lesson_reassign_48562_plan_not_ready');
        $expectedDigest = is_string($plan['digest'] ?? null) ? $plan['digest'] : '';
        if ($expectedDigest === '') throw new RuntimeException('lesson_reassign_48562_plan_digest_missing');

        return DB::transaction(function () use ($m, $reference, $expectedDigest, $context): array {
            $this->lock($m);
            $live = $this->inspect($m);
            if ($live['errors'] !== [] || $live['state'] !== 'before' || $live['digest'] !== $expectedDigest) {
                $codes = $live['errors'] ?: ($live['state'] !== 'before' ? ['not_before'] : ['digest_drift']);
                throw new RuntimeException('lesson_reassign_48562_drift:' . implode(',', array_slice($codes, 0, 20)));
            }
            $snapshot = ['reference' => $reference] + $live['snapshot'];
            $fromId = (int) $m['from_course_id'];
            $toId = (int) $m['to_course_id'];
            $movedId = (int) $m['moved_session_id'];

            $reason = "POP {$reference}: reassign {$m['moved_date']} lesson to tutoring contract {$toId}";
            $moved = (new ClassSessionContractReassigner())->reassign($movedId, $toId, $reason, null, false);
            if (isset($moved['error']) || isset($moved['locked'])) {
                throw new RuntimeException('lesson_reassign_48562_reassigner_refused:' . ($moved['error'] ?? 'locked'));
            }
            $toCourse = StudentClass::query()->whereKey($toId)->firstOrFail();
            $isException = !app(ContractScheduleMatcher::class)->matchesContract(
                (string) $m['moved_date'], (string) $m['moved_start_hm'], (string) $m['moved_end_hm'], $toCourse
            );
            DB::table('ClassSession')->where('id', $movedId)->where('StudentClassID', $toId)
                ->update(['IsContractException' => $isException ? 1 : 0, 'updated_at' => now()]);
            $toBy1 = (int) $toCourse->getAttribute('by1');
            $signInRow = DB::table('StudentSingIn')->where('ClassSessionID', $movedId)->where('StudentClassID', $toId)->whereNull('VoidedAt')->first(['id', 'Get1byID']);
            if (!$signInRow) throw new RuntimeException('lesson_reassign_48562_signin_by1_sync_failed');
            if ((int) ($signInRow->Get1byID ?? 0) !== $toBy1) {
                DB::table('StudentSingIn')->where('id', (int) $signInRow->id)->update(['Get1byID' => $toBy1]);
            }
            if ((int) DB::table('StudentSingIn')->where('id', (int) $signInRow->id)->value('Get1byID') !== $toBy1) {
                throw new RuntimeException('lesson_reassign_48562_signin_by1_sync_failed');
            }
            if (!ClassSessionDeleteGuard::deleteReschedulePair($fromId, (int) $m['reschedule_anchor_schedule_id'], (int) $m['reschedule_dest_schedule_id'])) {
                throw new RuntimeException('lesson_reassign_48562_schedule_cleanup_failed');
            }

            $upserted = app(ClassSessionMaterializationService::class)->upsertSlot([
                'StudentClassID' => $fromId, 'SubjectID' => null, 'SessionDate' => (string) $m['restore_date'],
                'StartTime' => (string) $m['restore_start'], 'EndTime' => (string) $m['restore_end'],
                'Status' => 'scheduled', 'IsContractException' => false,
            ]);
            if (!$upserted['created']) throw new RuntimeException('lesson_reassign_48562_restore_slot_exists');
            $restored = $upserted['session'];
            $snapshot['created_session_id'] = (int) $restored->id;

            $tailCancelled = DB::table('ClassSession')->where('id', (int) $m['tail_session_id'])
                ->where('StudentClassID', $toId)->where('Status', 'scheduled')->update(['Status' => 'cancelled', 'updated_at' => now()]);
            if ($tailCancelled !== 1) throw new RuntimeException('lesson_reassign_48562_tail_cancel_failed');

            DB::table('StudentClass')->where('ID', $toId)->update([
                'StartDate' => $m['to_start_after'] . ' 00:00:00',
                'EndDate' => $m['to_end_after'] . ' 00:00:00',
            ]);
            ClassSession::resetSettlementLockCache();
            SessionDeductionService::recomputeCounters($fromId);
            SessionDeductionService::recomputeCounters($toId);

            $after = $this->inspect($m);
            if ($after['errors'] !== [] || $after['state'] !== 'after') {
                throw new RuntimeException('lesson_reassign_48562_postcheck_failed:' . implode(',', array_slice($after['errors'] ?: ['not_after'], 0, 20)));
            }
            $snapshot['counters_after'] = DB::table('StudentClass')->whereIn('ID', [$fromId, $toId])->orderBy('ID')
                ->get(self::COUNTER_COLUMNS)->map(fn ($r) => (array) $r)->all();

            $correlationId = (string) Str::uuid();
            SecurityAuditEvent::append(self::EVENT, 'success', [
                'actor_type' => 'pop-runner', 'campus_id' => (int) $m['campus_id'],
                'subject_type' => 'class_session', 'subject_id' => (string) $movedId, 'correlation_id' => $correlationId,
            ], [
                'reason_code' => $reference,
                'pop_operation_id' => (string) ($context['operation_id'] ?? ''),
                'source' => "sc{$fromId}->sc{$toId}",
                'row_count' => 1,
                'outcome' => 'success',
            ], true);
            if (!DB::table('security_audit_events')->where('correlation_id', $correlationId)->exists()) {
                throw new RuntimeException('lesson_reassign_48562_audit_not_persisted');
            }

            return [
                'ok' => true, 'updated' => 1, 'moved_session_id' => $movedId,
                'created_session_id' => (int) $restored->id, 'cancelled_tail_session_id' => (int) $m['tail_session_id'],
                'snapshot' => $snapshot,
            ];
        }, 3);
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $result @return array<string,mixed> */
    public function verify(array $plan, array $result): array
    {
        $reference = (string) ($plan['reference'] ?? ($result['snapshot']['reference'] ?? ''));
        $m = self::MANIFESTS[$reference] ?? null;
        if ($m === null) return ['ok' => false, 'errors' => ['case_parameters_mismatch'], 'checks' => []];
        $errors = ($result['ok'] ?? false) ? [] : ['execution_result_missing'];
        if (!($result['already_applied'] ?? false) && empty($result['snapshot'])) $errors[] = 'snapshot_missing';
        $live = $this->inspect($m);
        array_push($errors, ...$live['errors']);
        if ($live['state'] !== 'after') $errors[] = 'state_not_after';
        foreach ([(int) $m['from_course_id'], (int) $m['to_course_id']] as $cid) {
            $stored = (array) DB::table('StudentClass')->where('ID', $cid)->first(self::COUNTER_COLUMNS);
            $fresh = $this->dryRecompute(fn () => SessionDeductionService::recomputeCounters($cid), fn () => (array) DB::table('StudentClass')->where('ID', $cid)->first(self::COUNTER_COLUMNS));
            foreach (self::COUNTER_COLUMNS as $col) {
                if ((string) ($stored[$col] ?? '') !== (string) ($fresh[$col] ?? '')) $errors[] = "counter_not_recomputed_{$cid}:{$col}";
            }
        }
        $snap = is_array($result['snapshot'] ?? null) ? $result['snapshot'] : [];
        foreach (['from_course' => (int) $m['from_course_id'], 'to_course' => (int) $m['to_course_id']] as $key => $cid) {
            if (!isset($snap[$key]) || !is_array($snap[$key])) continue;
            $now = (array) DB::table('StudentClass')->where('ID', $cid)->first(self::MONEY_COLUMNS);
            foreach (self::MONEY_COLUMNS as $col) {
                if ((string) ($now[$col] ?? '') !== (string) ($snap[$key][$col] ?? '')) $errors[] = "money_changed_{$cid}:{$col}";
            }
        }

        return [
            'ok' => $errors === [], 'errors' => array_values(array_unique($errors)),
            'checks' => ['reassigned', 'restored_slot', 'tail_cancelled', 'schedules_cleaned', 'counters_recomputed', 'money_untouched'],
        ];
    }

    /** @param array<string,int|string> $m */
    private function lock(array $m): void
    {
        $courseIds = [(int) $m['from_course_id'], (int) $m['to_course_id']];
        sort($courseIds);
        DB::table('StudentClass')->whereIn('ID', $courseIds)->orderBy('ID')->lockForUpdate()->get();
        DB::table('ClassSession')->whereIn('StudentClassID', $courseIds)->orderBy('id')->lockForUpdate()->get();
        DB::table('LearningRecord')->where('ClassSessionID', (int) $m['moved_session_id'])->orderBy('id')->lockForUpdate()->get();
        DB::table('StudentSingIn')->where('ClassSessionID', (int) $m['moved_session_id'])->orderBy('id')->lockForUpdate()->get();
        ClassSessionDeleteGuard::reschedulePair((int) $m['reschedule_anchor_schedule_id'], (int) $m['reschedule_dest_schedule_id'], true);
    }

    /** @param array<string,int|string> $m @return array<string,mixed> */
    private function inspect(array $m): array
    {
        $errors = [];
        [$fromId, $toId, $movedId, $tailId] = [(int) $m['from_course_id'], (int) $m['to_course_id'], (int) $m['moved_session_id'], (int) $m['tail_session_id']];
        [$anchorId, $destId] = [(int) $m['reschedule_anchor_schedule_id'], (int) $m['reschedule_dest_schedule_id']];
        $student = DB::table('Student')->where('id', (int) $m['student_id'])->first(['id', 'CampusID']);
        if (!$student || (int) $student->CampusID !== (int) $m['campus_id']) $errors[] = 'student_missing_or_campus';

        $from = DB::table('StudentClass')->where('ID', $fromId)->first();
        $to = DB::table('StudentClass')->where('ID', $toId)->first();
        $baseOk = fn (?object $c, string $type): bool => $c !== null && (int) $c->StudentID === (int) $m['student_id']
            && (int) $c->SubjectID === (int) $m['subject_id'] && (int) $c->TeacherID === (int) $m['teacher_id']
            && strtolower((string) ($c->ScheduleMode ?? '')) === 'count' && strtolower((string) ($c->ClassType ?? '')) === $type
            && $c->PackageID === null && (int) $c->Stop === 0 && trim((string) ($c->closed_reason ?? '')) === ''
            && $c->settlement_locked_at === null && (int) $c->Paid === 0 && (int) $c->SessionCount === 8;
        if (!$baseOk($from, 'one_on_three')) $errors[] = 'from_course_mismatch';
        if (!$baseOk($to, 'tutoring') || (int) $to->Charge !== 0 || (int) ($to->Rate ?? 0) !== 0 || (int) ($to->by1 ?? 0) <= 0) $errors[] = 'to_course_mismatch';

        $billing = DB::table('Invoice')->whereIn('StudentClassID', [$fromId, $toId])->count()
            + DB::table('InvoiceItem')->whereIn('StudentClassID', [$fromId, $toId])->count()
            + DB::table('payment_reports')->whereIn('StudentClassID', [$fromId, $toId])->count();
        if ($billing > 0) $errors[] = 'billing_evidence_present';

        $moved = DB::table('ClassSession')->where('id', $movedId)->first();
        if (!$moved || substr((string) $moved->SessionDate, 0, 10) !== $m['moved_date']
            || substr((string) $moved->StartTime, 0, 5) !== $m['moved_start_hm']
            || substr((string) $moved->EndTime, 0, 5) !== $m['moved_end_hm']
            || strtolower((string) $moved->Status) !== 'attended') $errors[] = 'moved_lesson_mismatch';

        $signIns = DB::table('StudentSingIn')->where('ClassSessionID', $movedId)->whereNull('VoidedAt')->orderBy('id')->get();
        if ($signIns->count() !== 1 || strtolower((string) $signIns[0]->Status) !== 'present' || (int) $signIns[0]->SessionDeducted !== 1) $errors[] = 'moved_signin_mismatch';
        $records = DB::table('LearningRecord')->where('ClassSessionID', $movedId)->whereNull('VoidedAt')->orderBy('id')->get();
        if ($records->count() !== 1 || (int) $records[0]->TeacherID !== (int) $m['teacher_id']) $errors[] = 'moved_learning_record_mismatch';
        $ledgers = DB::table('session_deduction_ledger')->where('class_session_id', $movedId)->orderBy('id')->get();
        if ($ledgers->count() !== 1 || strtolower((string) $ledgers[0]->event_type) !== 'deduct') $errors[] = 'moved_ledger_mismatch';

        $tail = DB::table('ClassSession')->where('id', $tailId)->first();
        if (!$tail || (int) $tail->StudentClassID !== $toId || substr((string) $tail->SessionDate, 0, 10) !== $m['tail_date']
            || substr((string) $tail->StartTime, 0, 5) !== $m['tail_start_hm']) $errors[] = 'tail_lesson_mismatch';
        if (DB::table('StudentSingIn')->where('ClassSessionID', $tailId)->exists() || DB::table('LearningRecord')->where('ClassSessionID', $tailId)->exists()
            || DB::table('session_deduction_ledger')->where('class_session_id', $tailId)->exists()
            || DB::table('class_session_reassignments')->where('class_session_id', $tailId)->exists()) $errors[] = 'tail_lesson_activity';
        $pair = ClassSessionDeleteGuard::reschedulePair($anchorId, $destId);
        if ($pair['has_extra_children']) {
            $errors[] = 'schedule_chain_children_present';
        }

        $notCancelled = fn ($q, string $col = 'Status') => $q->where(fn ($w) => $w->whereNull($col)->orWhere($col, '!=', 'cancelled'));
        $anchorSch = $pair['anchor'];
        $destSch = $pair['dest'];
        $reassigned = DB::table('class_session_reassignments')->where('class_session_id', $movedId)
            ->where('old_student_class_id', $fromId)->where('new_student_class_id', $toId)->exists();
        $restoredSlots = $notCancelled(DB::table('ClassSession')->where('StudentClassID', $fromId)->whereDate('SessionDate', (string) $m['restore_date']))->orderBy('id')->get();
        $toOccupied = $notCancelled(DB::table('ClassSession')->where('StudentClassID', $toId)->whereDate('SessionDate', (string) $m['moved_date'])->where('id', '!=', $movedId))->exists();
        $restoreOverlap = $notCancelled(DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->where('sc.StudentID', (int) $m['student_id'])->whereDate('cs.SessionDate', (string) $m['restore_date'])
            ->where('cs.StartTime', '<', (string) $m['restore_end'])->where('cs.EndTime', '>', (string) $m['restore_start']), 'cs.Status')->count();

        $beforeMisses = array_values(array_filter([
            !$moved || (int) $moved->StudentClassID !== $fromId ? 'moved_not_on_from_course' : null,
            $signIns->count() === 1 && (int) $signIns[0]->StudentClassID !== $fromId ? 'signin_not_on_from_course' : null,
            $records->count() === 1 && (int) $records[0]->StudentClassID !== $fromId ? 'record_not_on_from_course' : null,
            $ledgers->count() === 1 && (int) $ledgers[0]->student_class_id !== $fromId ? 'ledger_not_on_from_course' : null,
            !$tail || strtolower((string) $tail->Status) !== 'scheduled' ? 'tail_not_scheduled' : null,
            $restoredSlots->isNotEmpty() || $restoreOverlap > 0 ? 'restore_slot_occupied' : null,
            $toOccupied ? 'to_course_moved_date_occupied' : null,
            !$anchorSch || (int) $anchorSch->student_course_id !== $fromId || substr((string) $anchorSch->schedule_date, 0, 10) !== $m['restore_date'] || $anchorSch->original_schedule_id !== null ? 'reschedule_anchor_missing' : null,
            !$destSch || (int) $destSch->student_course_id !== $fromId || substr((string) $destSch->schedule_date, 0, 10) !== $m['moved_date'] || (int) $destSch->original_schedule_id !== $anchorId ? 'reschedule_dest_missing' : null,
            !$to || substr((string) $to->StartDate, 0, 10) !== $m['to_start_before'] || substr((string) $to->EndDate, 0, 10) !== $m['to_end_before'] ? 'to_course_dates_before_mismatch' : null,
        ]));
        $afterMisses = array_values(array_filter([
            !$moved || (int) $moved->StudentClassID !== $toId || (int) $moved->IsContractException !== 0 ? 'moved_not_on_to_course' : null,
            $signIns->count() === 1 && ((int) $signIns[0]->StudentClassID !== $toId || !$to || (int) $signIns[0]->Get1byID !== (int) $to->by1) ? 'signin_not_on_to_course' : null,
            $records->count() === 1 && (int) $records[0]->StudentClassID !== $toId ? 'record_not_on_to_course' : null,
            $ledgers->count() === 1 && (int) $ledgers[0]->student_class_id !== $toId ? 'ledger_not_on_to_course' : null,
            !$reassigned ? 'reassignment_row_missing' : null,
            $restoredSlots->count() !== 1 || strtolower((string) $restoredSlots[0]->Status) !== 'scheduled'
                || substr((string) $restoredSlots[0]->StartTime, 0, 5) !== substr((string) $m['restore_start'], 0, 5)
                || substr((string) $restoredSlots[0]->EndTime, 0, 5) !== substr((string) $m['restore_end'], 0, 5)
                || substr((string) ($restoredSlots[0]->OriginalSessionDate ?? ''), 0, 10) !== $m['restore_date'] ? 'restore_slot_missing' : null,
            !$tail || strtolower((string) $tail->Status) !== 'cancelled' ? 'tail_not_cancelled' : null,
            $anchorSch !== null || $destSch !== null ? 'reschedule_rows_present' : null,
            !$to || substr((string) $to->StartDate, 0, 10) !== $m['to_start_after'] || substr((string) $to->EndDate, 0, 10) !== $m['to_end_after'] ? 'to_course_dates_after_mismatch' : null,
        ]));

        $state = $beforeMisses === [] ? 'before' : ($afterMisses === [] ? 'after' : 'drift');
        if ($state === 'drift') {
            $errors[] = 'state_drift';
            array_push($errors, ...$beforeMisses);
        }
        $counts = [
            'from_used' => $from ? (int) $from->UsedSessions : -1, 'from_remaining' => $from ? (int) $from->RemainingSessions : -1,
            'to_used' => $to ? (int) $to->UsedSessions : -1, 'to_remaining' => $to ? (int) $to->RemainingSessions : -1,
            'restored_slots' => $restoredSlots->count(), 'legacy_schedules' => ($anchorSch ? 1 : 0) + ($destSch ? 1 : 0),
        ];
        $facts = [
            'state' => $state, 'counts' => $counts, 'moved_course_id' => $moved ? (int) $moved->StudentClassID : null,
            'tail_status' => $tail ? strtolower((string) $tail->Status) : null,
            'to_start' => $to ? substr((string) $to->StartDate, 0, 10) : null, 'to_end' => $to ? substr((string) $to->EndDate, 0, 10) : null,
            'schedules' => array_values(array_filter([$anchorSch ? (int) $anchorSch->id : null, $destSch ? (int) $destSch->id : null])),
        ];

        return [
            'state' => $state, 'errors' => array_values(array_unique($errors)), 'counts' => $counts,
            'digest' => hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR)),
            'snapshot' => [
                'from_course' => $from ? (array) $from : null, 'to_course' => $to ? (array) $to : null,
                'moved_session' => $moved ? (array) $moved : null, 'tail_session' => $tail ? (array) $tail : null,
                'signin' => $signIns->count() === 1 ? (array) $signIns[0] : null,
                'learning_record' => $records->count() === 1 ? (array) $records[0] : null,
                'ledger' => $ledgers->count() === 1 ? (array) $ledgers[0] : null,
                'schedules' => array_values(array_filter([$anchorSch ? (array) $anchorSch : null, $destSch ? (array) $destSch : null])),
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
                throw new \LogicException('lesson_reassign_48562_dry_recompute');
            });
        } catch (\LogicException $e) {
            if ($e->getMessage() !== 'lesson_reassign_48562_dry_recompute') throw $e;
        }

        return $fresh;
    }
}
