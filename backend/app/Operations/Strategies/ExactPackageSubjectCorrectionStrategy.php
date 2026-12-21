<?php

namespace App\Operations\Strategies;

use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Operations\PopOperationService;
use App\Services\ContractScheduleMatcher;
use App\Services\CourseLeaveCascadeService;
use App\Services\PackageDeductionService;
use App\Services\Scheduling\ClassSessionDeleteGuard;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use App\Services\SubstituteScheduleService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One confirmed cross-subject correction within a single shared pool. Never infer a subject
 * from a substitute teacher. The general contract reassigner keeps its same-subject guard.
 *
 * @phpstan-type Rows array<string,array<int,array<string,mixed>>>
 */
final class ExactPackageSubjectCorrectionStrategy
{
    public const REF = 'shared-pool-lesson-correction';
    private const EVENT = 'pop.shared_pool_lesson_correction';

    // The exact IDs, dates and random nonce are delivered to the authorized operator privately.
    // Never take the expected digest from a request. POP always constructs this class with the pinned default.
    private const PIN = '6ce40706858e658dfa337050180e31d0309980bffc1dd78b8e89f0e1e9ac4a7b';

    /** @var object{campus:int,student:int,from:int,to:int,sourceTeacher:int,targetTeacher:int,
     *   sourceSubject:int,targetSubject:int,package:int,emptySlot:int,overlap:int,
     *   tail:int,previous:int,tailSlot:list<string>,previousSlot:list<string>,cancelledAt:string,
     *   reverseCharge:int,reverseDebit:int,cancelAudit:int,tailAudit:int,
     *   lessons:array<int,list<int>>,slots:array<int,list<string>>} */
    private object $case;

    public function __construct(private readonly string $expectedDigest = self::PIN)
    {
    }

    /** @param array<string,mixed> $parameters */
    private function bind(array $parameters): void
    {
        $digest = hash('sha256', json_encode(PopOperationService::canonicalParameters($parameters), JSON_THROW_ON_ERROR));
        $this->require(hash_equals($this->expectedDigest, $digest) && ($parameters['decision_reference'] ?? null) === self::REF,
            'case_parameters_mismatch');
        $this->case = (object) (['campus' => $parameters['campus_id']] + $parameters['manifest']);
    }

    /** A correction never renews or combines stale approvals. Reject the entire draft on drift.
     * @param \Illuminate\Support\Collection<int,\stdClass> $events
     */
    public static function approvalExpiry(object $request, \Illuminate\Support\Collection $events, bool $complete = true): Carbon
    {
        $count = $complete ? 2 : 1;
        if ($events->count() !== $count || $events->pluck('approver_role')->unique()->count() !== $count
            || $events->pluck('approver_id')->unique()->count() !== $count || $events->pluck('commit_sha')->unique()->count() !== 1
            || !$events->every(fn ($e) => (int) $e->approver_id > 0 && $e->approver === 'user:'.$e->approver_id
                && $e->approver !== $request->actor && in_array($e->approver_role, ['director', 'super_admin'], true)
                && $e->phase === 'execute' && $e->parameters_hash === $request->parameters_hash
                && $e->expires_at && Carbon::parse($e->expires_at)->isFuture())) {
            throw new \RuntimeException('POP correction requires separate, current approvals bound to this request.');
        }

        return Carbon::parse((string) $events->min('expires_at'));
    }

    /** Reload from the POP request, never from a caller-provided plan or snapshot. */
    private function bindRequest(string $id, bool $executing): object
    {
        $request = DB::table('pop_operation_requests')->where('id', $id)->where('operation_id', self::REF)
            ->where('strategy_id', self::class)->when($executing, fn ($q) => $q->where('status', 'approved')->lockForUpdate())
            ->first(['parameters', 'parameters_hash', 'actor']);
        $this->require($request !== null, 'approved_request_required');
        $this->bind(json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR));

        return $request;
    }

    /** @param array<string,mixed> $parameters @return array<string,mixed> */
    public function plan(array $parameters): array
    {
        try {
            $this->bind($parameters);
            $rows = $this->read(false);
            $this->validateBefore($rows);
            $pool = $rows['course_packages'][$this->case->package];
            $changes = $this->changes($rows);

            return [
                'ok' => true, 'state' => 'before', 'errors' => [],
                'digest' => $this->digest($rows + ['projected_usage' => $changes['StudentClass']]),
                'from' => $this->case->from, 'to' => $this->case->to, 'cancel_empty' => $this->case->emptySlot,
                'lessons' => $this->case->slots, 'restore' => $this->case->overlap, 'cancel_tail' => $this->case->tail,
                'tail_slot' => $this->case->tailSlot, 'restore_end' => $this->case->previousSlot[0],
                'counts' => [
                    'lessons' => count($this->case->lessons), 'retired_schedules' => count($changes['schedules']),
                    'resolve_notices' => count($changes['Notifications'] ?? []), 'empty_slots' => 2,
                    'used' => (int) $pool['used_sessions'], 'remaining' => (int) $pool['remaining_sessions'],
                    'remaining_after' => (int) $pool['remaining_sessions'] - 1,
                    'member_counters_after' => $changes['StudentClass'], 'debit_delta' => 1,
                ],
            ];
        } catch (\DomainException $e) {
            return ['ok' => false, 'state' => 'blocked', 'errors' => [$e->getMessage()]];
        }
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function execute(array $plan, array $context): array
    {
        return DB::transaction(function () use ($plan, $context): array {
            // POP re-plans at execution. Bind to the original successful preview as well as the current plan.
            $requestId = (string) ($context['operation_id'] ?? '');
            $request = $this->bindRequest($requestId, true);
            $receipt = DB::table('pop_execution_records')->where('operation_id', $requestId)
                ->where('phase', 'dry-run')->where('result', 'succeeded')->orderByDesc('attempt_no')->lockForUpdate()->value('payload');
            $preview = json_decode((string) $receipt, true);
            $rows = $this->read(true);
            $this->validateBefore($rows);
            $changes = $this->changes($rows);
            $digest = $this->digest($rows + ['projected_usage' => $changes['StudentClass']]);
            $this->require(($plan['ok'] ?? null) === true && ($plan['digest'] ?? null) === $digest
                && ($preview['plan']['ok'] ?? null) === true && ($preview['plan']['digest'] ?? null) === $digest,
                'preview_missing_or_changed');

            // The approval can expire while waiting for business row locks. Check again before any writes.
            $events = DB::table('pop_approval_events')->where('operation_id', $requestId)
                ->where('event_type', 'approved')->lockForUpdate()->get();
            self::approvalExpiry($request, $events);
            $this->require($events->whereNotNull('token_hash')->count() === 1, 'approval_missing');
            $this->require(app(SharedPackagePlanningService::class)->usedUpRefusal($this->case->package, $this->case->overlap) === null,
                'pool_exhausted');
            $snapshot = [];
            foreach ($changes as $table => $patches) {
                foreach ($patches as $id => $patch) {
                    $snapshot[$table][$id] = array_intersect_key($rows[$table][$id], $patch);
                    foreach (['VoidReason', 'Note'] as $field) {
                        if (isset($snapshot[$table][$id][$field])) {
                            $snapshot[$table][$id][$field] = Crypt::encryptString((string) $snapshot[$table][$id][$field]);
                        }
                    }
                    $rows[$table][$id] = $patch + $rows[$table][$id];
                    // Schedules, shared credits and course counters are written by their owning services.
                    if ($table === 'StudentClass') $patch = array_intersect_key($patch, ['EndDate' => true]);
                    if (!$patch || in_array($table, ['schedules', 'package_session_ledger', 'course_packages'], true)) continue;
                    $affected = DB::table($table)->where('id', $id)->update($patch);
                    $this->require($affected === 1, 'write_count_changed');
                }
            }
            foreach ($this->case->lessons as $session => [, , , , $anchor, $substitute]) {
                SubstituteScheduleService::supersedePair(
                    $this->case->campus, $this->case->from, $anchor, $substitute, $changes['schedules'][$anchor]['updated_at']
                );
                PackageDeductionService::syncReassignedSession($session, $this->case->from, $this->case->package, $this->case->to, $this->case->package, true);
                DB::table('class_session_reassignments')->insert([
                    'class_session_id' => $session, 'old_student_class_id' => $this->case->from, 'new_student_class_id' => $this->case->to,
                    'reason' => self::REF, 'performed_by' => null, 'created_at' => now(),
                ]);
            }
            // Keep the original debit and the matching credit. Only this zero-net session needs a new debit.
            $this->require(SessionDeductionService::deductForSession($this->case->to, $this->case->overlap, 'attendance', null, self::REF),
                'restore_charge_failed');
            $newDebits = [];
            foreach (['session_deduction_ledger', 'package_session_ledger'] as $table) {
                $added = DB::table($table)->where('class_session_id', $this->case->overlap)
                    ->whereNotIn('id', array_keys($rows[$table]))->lockForUpdate()->get();
                $entry = $added->first();
                $this->require($added->count() === 1 && $entry && (int) $entry->student_class_id === $this->case->to
                    && ($table === 'session_deduction_ledger'
                        ? $entry->event_type === 'deduct' && $entry->source === 'attendance' && $entry->minutes === null
                        : (int) $entry->package_id === $this->case->package && (int) $entry->delta === -1), 'restore_ledger_mismatch');
                $rows[$table][$entry->id] = (array) $entry;
                $newDebits[$table] = $entry->id;
            }
            ClassSession::resetSettlementLockCache();
            SessionDeductionService::recomputeCounters($this->case->to);
            SessionDeductionService::recomputeCounters($this->case->from);
            $courseUsage = SessionDeductionService::batchExpectedUsedSessions([$this->case->to, $this->case->from]);
            foreach ([$this->case->to, $this->case->from] as $course) {
                $this->require((int) DB::table('StudentClass')->where('ID', $course)->value('UsedSessions') === $courseUsage[$course],
                    'course_recount_failed');
            }
            // Historical completions count above but did not all draw from this package. The shared
            // pool owns member display balances, including the weekly template seat eligibility.
            PackageDeductionService::fullRecompute($this->case->package);
            $correlationId = (string) Str::uuid();
            SecurityAuditEvent::append(self::EVENT, 'success', [
                'actor_type' => 'pop-runner', 'campus_id' => $this->case->campus, 'subject_type' => 'course_package',
                'subject_id' => (string) $this->case->package, 'correlation_id' => $correlationId,
            ], [
                'reason_code' => self::REF, 'pop_operation_id' => $requestId,
                'source' => 'sc'.$this->case->from.'->sc'.$this->case->to, 'row_count' => count($this->case->lessons), 'outcome' => 'success',
            ], true);

            $result = [
                'ok' => true, 'updated' => count($this->case->lessons), 'snapshot' => $snapshot, 'course_usage' => $courseUsage,
                'restored_debits' => $newDebits,
                'operation_id' => $requestId, 'repair_correlation_id' => $correlationId, 'after_digest' => $this->digest($rows),
            ];
            $this->checkAfter($result, true);

            return $result;
        });
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $result @return array<string,mixed> */
    public function verify(array $plan, array $result): array
    {
        try {
            $this->bindRequest((string) ($result['operation_id'] ?? ''), false);
            $this->checkAfter($result, false);

            return ['ok' => true, 'errors' => [], 'checks' => ['exact_rows' => true, 'audit' => true]];
        } catch (\DomainException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()], 'checks' => []];
        }
    }

    /** @param array<string,mixed> $result */
    private function checkAfter(array $result, bool $lock): void
    {
        $this->require(!empty($result['snapshot']) && ($result['ok'] ?? null) === true
            && $this->digest($this->read($lock)) === ($result['after_digest'] ?? ''), 'post_state_mismatch');
        $usage = SessionDeductionService::batchExpectedUsedSessions([$this->case->to, $this->case->from]);
        foreach ([$this->case->to, $this->case->from] as $course) {
            $this->require(($result['course_usage'][$course] ?? null) === $usage[$course], 'course_usage_changed');
        }
        $logs = DB::table('class_session_reassignments')->whereIn('class_session_id', array_keys($this->case->lessons))->get();
        $this->require($logs->count() === 4 && $logs->pluck('class_session_id')->unique()->count() === 4
            && $logs->every(fn ($row) => (int) $row->old_student_class_id === $this->case->from
                && (int) $row->new_student_class_id === $this->case->to && $row->reason === self::REF)
            && DB::table('security_audit_events')->where('correlation_id', $result['repair_correlation_id'] ?? '')
                ->where('event_type', self::EVENT)->where('campus_id', $this->case->campus)->where('outcome', 'success')->exists(), 'audit_mismatch');
    }

    private function require(bool $condition, string $code): void
    {
        if (!$condition) throw new \DomainException($code);
    }

    /** @return Rows */
    private function read(bool $lock): array
    {
        $get = static function (Builder $query, string $key = 'id') use ($lock): array {
            return $query->orderBy($key)->when($lock, fn ($q) => $q->lockForUpdate())->get()
                ->keyBy($key)->map(fn ($row) => (array) $row)->all();
        };
        $rows['Student'] = $get(DB::table('Student')->select('id', 'CampusID')->where('id', $this->case->student));
        $rows['StudentClass'] = $get(DB::table('StudentClass')->where('PackageID', $this->case->package), 'ID');
        $rows['course_packages'] = $get(DB::table('course_packages')->where('id', $this->case->package));
        $rows['Subject'] = $get(DB::table('Subject')->select('id', 'Subject_Name', 'CampusID')->whereIn('id', [$this->case->sourceSubject, $this->case->targetSubject]));
        $ids = [...array_keys($this->case->lessons), $this->case->emptySlot, $this->case->tail];
        $courses = [$this->case->from, $this->case->to];
        $lessons = $get(DB::table('ClassSession')->whereIn('id', $ids));
        $this->require(count($lessons) === 6, 'missing_session');
        $dates = array_unique(array_column($lessons, 'SessionDate'));
        $this->require(count($dates) === 5, 'unexpected_dates');
        $rows['previous'] = $get(DB::table('ClassSession')->where('StudentClassID', $this->case->from)
            ->where('SessionDate', '>=', $this->case->previousSlot[0])->where('id', '!=', $this->case->tail)
            ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'cancelled')));
        $rows['schedule_audit_logs'] = $get(DB::table('schedule_audit_logs')->whereIn('session_id', [$this->case->overlap, $this->case->tail]));
        $rows['ClassSession'] = $lessons;
        $this->require(!$get(DB::table('ClassSession')->whereIn('StudentClassID', $courses)->whereIn('SessionDate', $dates)
            ->whereNotIn('id', $ids)->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'cancelled'))), 'other_booking');
        $rows['StudentSingIn'] = $get(DB::table('StudentSingIn')->whereIn('ClassSessionID', $ids)
            ->orWhere(fn ($q) => $q->where('StudentID', $this->case->student)->whereIn('SignInDT', array_map(
                fn ($s) => $s['SessionDate'].' '.$this->time($s['StartTime']), $lessons
            ))));
        $rows['LearningRecord'] = $get(DB::table('LearningRecord')->whereIn('ClassSessionID', $ids)
            ->orWhere(fn ($q) => $q->whereIn('StudentClassID', $courses)->whereIn('SessionDate', $dates)));
        $rows['session_deduction_ledger'] = $get(DB::table('session_deduction_ledger')->whereIn('class_session_id', $ids));
        $rows['package_session_ledger'] = $get(DB::table('package_session_ledger')->where('package_id', $this->case->package)
            ->orWhereIn('class_session_id', $ids));
        $scheduleIds = [...array_column($this->case->lessons, 4), ...array_column($this->case->lessons, 5)];
        $rows['schedules'] = SubstituteScheduleService::relatedRowsForCorrection($courses, $dates, $scheduleIds, $lock);
        // An unresolved substitute:<id> enables "restore original teacher" even after the old schedule is retired.
        $keys = array_map(fn ($id) => 'substitute:'.$id, $ids);
        $rows['Notifications'] = $get(DB::table('Notifications')->whereIn('SourceKey', $keys)
            ->select('id', 'CampusID', 'Type', 'SourceKey', 'SourceType', 'SourceID', 'ResolvedAt'));
        foreach ($rows['Notifications'] as $notice) {
            $this->require((int) $notice['CampusID'] === $this->case->campus && $notice['Type'] === 'substitute'
                && $notice['SourceType'] === 'ClassSession' && isset($this->case->lessons[$notice['SourceID']])
                && $notice['SourceKey'] === 'substitute:'.$notice['SourceID'], 'substitution_notice_mismatch');
        }

        // Also check references which carry only a schedule or assessment ID, and no session ID.
        $this->require(!$get(DB::table('schedule_change_log')->whereIn('schedule_id', $scheduleIds)), 'schedule_history');
        $recordIds = array_column($this->case->lessons, 1);
        $this->require(!$get(DB::table('LearningRecord')->select('id')->whereIn('CheckOfRecordID', $recordIds)), 'linked_assessment');
        $this->require(!$get(DB::table('student_plan_units')->select('id')->whereIn('completed_record_id', $recordIds)
            ->orWhereIn('completed_session_id', $ids)), 'plan_completion');
        $this->require(!$get(DB::table('session_corrections')->select('id')->whereIn('preserved_learning_record_id', $recordIds)
            ->orWhereIn('keeper_learning_record_id', $recordIds)), 'correction_history');
        foreach (['learning_record_feedbacks', 'learning_record_teacher_comments', 'learning_record_teacher_changes',
            'learning_record_author_snapshots', 'feedback_push_log'] as $table) {
            $this->require(!$get(DB::table($table)->select('id')->whereIn('learning_record_id', $recordIds)), 'assessment_history');
        }
        $this->require(!ClassSessionDeleteGuard::referencedSessionIds($ids, $lock, [
            'StudentSingIn', 'LearningRecord', 'session_deduction_ledger', 'package_session_ledger', 'class_session_reassignments',
        ]), 'unexpected_session_history');
        $this->require(!$get(DB::table('class_session_reassignments')->whereIn('class_session_id', [$this->case->emptySlot, $this->case->tail])), 'slot_history');

        return $rows;
    }

    /** @param Rows $rows */
    private function validateBefore(array $rows): void
    {
        $this->require((int) ($rows['Student'][$this->case->student]['CampusID'] ?? 0) === $this->case->campus
            && count($rows['StudentClass']) === 2 && isset($rows['StudentClass'][$this->case->to], $rows['StudentClass'][$this->case->from]),
            'package_members');
        $package = $rows['course_packages'][$this->case->package] ?? [];
        $this->require($package && (int) $package['student_id'] === $this->case->student && (int) $package['campus_id'] === $this->case->campus
            && (int) $package['enabled'] === 1 && !(int) $package['stop'] && $package['billing_mode'] === 'count', 'package_owner');
        foreach ([$this->case->from => [$this->case->sourceSubject, $this->case->sourceTeacher], $this->case->to => [$this->case->targetSubject, $this->case->targetTeacher]] as $course => [$subject, $teacher]) {
            $c = $rows['StudentClass'][$course];
            $this->require((int) $c['StudentID'] === $this->case->student && (int) ($c['teaching_campus_id'] ?? $this->case->campus) === $this->case->campus
                && (int) $c['SubjectID'] === $subject && (int) $c['TeacherID'] === $teacher && (int) $c['by1'] === 1
                && !$c['Stop'] && $c['closed_reason'] === null && $c['settlement_locked_at'] === null
                && $c['ScheduleMode'] === 'count' && $c['deduction_basis'] === 'fixed_session'
                && (int) $c['SessionCount'] === (int) $package['total_sessions']
                && (int) $c['SessionDuration'] === 120 && $c['agreed_renewal_price'] === null, 'course_changed');
            $this->require(trim((string) ($rows['Subject'][$subject]['Subject_Name'] ?? '')) !== ''
                && (int) ($rows['Subject'][$subject]['CampusID'] ?? $this->case->campus) === $this->case->campus, 'subject_missing');
        }
        $this->require($rows['Subject'][$this->case->sourceSubject]['Subject_Name'] !== $rows['Subject'][$this->case->targetSubject]['Subject_Name'], 'ambiguous_subject');
        $used = 0;
        $debits = 0;
        foreach ($rows['package_session_ledger'] as $entry) {
            $this->require((int) $entry['package_id'] === $this->case->package && isset($rows['StudentClass'][$entry['student_class_id']]), 'ledger_scope');
            $used -= (int) $entry['delta'];
            if (isset($rows['ClassSession'][$entry['class_session_id']])) ++$debits;
        }
        $this->require($debits === 5 && $used > 0 && (int) $package['remaining_sessions'] > 0 && $used === (int) $package['used_sessions']
            && $used + (int) $package['remaining_sessions'] === (int) $package['total_sessions'], 'pool_balance');
        $this->require(count($rows['StudentSingIn']) === 4 && count($rows['LearningRecord']) === 4
            && count($rows['session_deduction_ledger']) === 5 && count($rows['schedules']) === 8, 'unexpected_mirror_count');
        $this->require(!DB::table('class_session_reassignments')->whereIn('class_session_id', array_keys($this->case->lessons))->exists(), 'prior_reassignment');

        $blank = $rows['ClassSession'][$this->case->emptySlot];
        $this->require((int) $blank['StudentClassID'] === $this->case->to && $blank['Status'] === 'scheduled'
            && $blank['SubjectID'] === null && $blank['session_charge'] === null && !$blank['IsContractException']
            && $blank['OriginalSessionDate'] === $blank['SessionDate'] && trim((string) ($blank['Note'] ?? '')) === ''
            && $this->slot($blank) === $this->slot($rows['ClassSession'][$this->case->overlap]), 'slot_no_longer_empty');
        foreach ($this->case->lessons as $id => $refs) {
            $this->validateLesson($rows, $id, $refs);
        }
        $this->validateCancellation($rows);
    }

    /** @param Rows $rows */
    private function validateCancellation(array $rows): void
    {
        $c = $this->case;
        [$signIn, $record] = $c->lessons[$c->overlap];
        $si = $rows['StudentSingIn'][$signIn];
        $lr = $rows['LearningRecord'][$record];
        $who = (int) $si['VoidedByUserID'];
        $this->require($who > 0 && $who === (int) $lr['VoidedByUserID'] && trim((string) $si['VoidReason']) !== ''
            && $si['VoidReason'] === $lr['VoidReason'], 'void_mismatch');
        $charge = $rows['session_deduction_ledger'][$c->reverseCharge] ?? [];
        $debit = $rows['package_session_ledger'][$c->reverseDebit] ?? [];
        foreach ([$charge, $debit] as $r) {
            $this->require($r && (int) $r['class_session_id'] === $c->overlap && (int) $r['student_class_id'] === $c->from
                && $r['created_at'] === $c->cancelledAt, 'reversal_mismatch');
        }
        $this->require($charge['event_type'] === 'reverse' && $charge['source'] === 'status_adjust' && $charge['minutes'] === null
            && (int) $charge['created_by'] === $who && (int) $debit['recorded_by'] === $who && (int) $debit['delta'] === 1,
            'reversal_mismatch');
        $tail = $rows['ClassSession'][$c->tail];
        $previous = $rows['previous'][$c->previous] ?? [];
        $this->require($this->slot($tail) === $c->tailSlot && $tail['SessionDate'] > now()->toDateString()
            && (int) $tail['StudentClassID'] === $c->from && $tail['Status'] === 'scheduled' && !$tail['IsContractException']
            && $tail['OriginalSessionDate'] === $tail['SessionDate'] && $tail['SubjectID'] === null && $tail['session_charge'] === null
            && $tail['Note'] === CourseLeaveCascadeService::buildAutoExtendedNote($c->slots[$c->overlap][0], $c->overlap)
            && $tail['created_at'] === $c->cancelledAt && $tail['updated_at'] === $c->cancelledAt
            && $rows['StudentClass'][$c->from]['EndDate'] === $c->tailSlot[0].' 00:00:00'
            && count($rows['previous']) === 1 && $previous && $this->slot($previous) === $c->previousSlot
            && $previous['Status'] === 'scheduled', 'extension_mismatch');
        foreach ([$c->overlap => $c->cancelAudit, $c->tail => $c->tailAudit] as $id => $auditId) {
            $r = $rows['schedule_audit_logs'][$auditId] ?? [];
            $s = $rows['ClassSession'][$id];
            $after = json_decode($r['new_data'] ?? '', true);
            $before = json_decode($r['old_data'] ?? '', true);
            $this->require($r && (int) $r['session_id'] === $id && (int) $r['operator_id'] === $who
                && (int) $r['branch_id'] === $c->campus && $r['created_at'] === $c->cancelledAt
                && $s['updated_at'] === $c->cancelledAt && is_array($after) && !isset($after['source'])
                && ($after['Status'] ?? null) === $s['Status'] && ($after['Note'] ?? null) === $s['Note']
                && (int) ($after['StudentClassID'] ?? 0) === $c->from && $this->slot($after) === $this->slot($s)
                && ($id === $c->tail ? $r['action_type'] === 'create' : $r['action_type'] === 'update'
                    && ($before['Status'] ?? null) === 'attended' && (int) ($before['StudentClassID'] ?? 0) === $c->from
                    && $this->slot($before) === $this->slot($s)), 'cancellation_audit');
            $this->require(!collect($rows['schedule_audit_logs'])->contains(fn ($a) =>
                (int) $a['session_id'] === $id && (int) $a['id'] > $auditId), 'later_schedule_change');
        }
    }

    /** @param Rows $rows @param list<int> $refs */
    private function validateLesson(array $rows, int $id, array $refs): void
    {
        [$signIn, $record, $charge, $debit, $anchor, $child] = $refs;
        $s = $rows['ClassSession'][$id];
        $slot = $this->slot($s);
        $restore = $id === $this->case->overlap;
        $voided = $restore ? $this->case->cancelledAt : null;
        $this->require($slot === $this->case->slots[$id] && $s['Status'] === ($restore ? 'cancelled' : 'attended') && (int) $s['StudentClassID'] === $this->case->from
            && $s['SubjectID'] === null && $s['session_charge'] === null && $s['IsContractException']
            && $s['OriginalSessionDate'] !== null && $s['OriginalSessionDate'] !== $s['SessionDate']
            && strtotime($slot[2]) - strtotime($slot[1]) === 7200, 'session_mismatch');
        $a = $rows['StudentSingIn'][$signIn] ?? [];
        $this->require($a && (int) $a['ClassSessionID'] === $id && (int) $a['StudentClassID'] === $this->case->from
            && (int) $a['CampusID'] === $this->case->campus && (int) $a['StudentID'] === $this->case->student && (int) $a['SubjectID'] === $this->case->sourceSubject
            && (int) $a['TeacherID'] === $this->case->targetTeacher && (int) $a['RecordedByUserID'] === $this->case->targetTeacher && (int) $a['Get1byID'] === 1
            && (int) $a['Hours'] === 2 && (int) $a['SessionDeducted'] === 1 && $a['Status'] === 'present'
            && $a['VoidedAt'] === $voided && $a['SignInDT'] === $slot[0].' '.$slot[1] && $a['SignOutDT'] === $slot[0].' '.$slot[2], 'attendance_mismatch');
        $lr = $rows['LearningRecord'][$record] ?? [];
        $this->require($lr && (int) $lr['ClassSessionID'] === $id && (int) $lr['StudentClassID'] === $this->case->from
            && in_array($lr['StudentID'], [0, $this->case->student], true) && (int) $lr['TeacherID'] === $this->case->targetTeacher && $this->slot($lr) === $slot
            && $lr['Status'] === 'pending' && $lr['ApprovedAt'] === null && $lr['ApprovedBy'] === null
            && $lr['VoidedAt'] === $voided && $lr['CheckOfRecordID'] === null && !$lr['SessionDeducted'] && !$lr['ExcludeFromSubjectCount']
            && in_array($lr['Subject'], [null, '', $rows['Subject'][$this->case->sourceSubject]['Subject_Name']], true), 'assessment_mismatch');
        $c = $rows['session_deduction_ledger'][$charge] ?? [];
        $p = $rows['package_session_ledger'][$debit] ?? [];
        $this->require($c && (int) $c['class_session_id'] === $id && (int) $c['student_class_id'] === $this->case->from
            && $c['event_type'] === 'deduct' && $c['source'] === 'attendance' && $c['minutes'] === null
            && $p && (int) $p['class_session_id'] === $id && (int) $p['student_class_id'] === $this->case->from
            && (int) $p['delta'] === -1, 'deduction_mismatch');
        foreach ([$anchor, $child] as $scheduleId) {
            $r = $rows['schedules'][$scheduleId] ?? [];
            $original = $scheduleId === $anchor;
            $this->require($r && (int) $r['student_id'] === $this->case->student && (int) $r['branch_id'] === $this->case->campus
                && (int) $r['student_course_id'] === $this->case->from && (int) $r['teacher_id'] === ($original ? $this->case->sourceTeacher : $this->case->targetTeacher)
                && $r['type'] === 'normal' && $r['status'] === ($original ? 'rescheduled' : 'scheduled')
                && (int) $r['deduction'] === ($original ? 0 : 1) && $r['original_schedule_id'] === ($original ? null : $anchor)
                && $r['original_schedule_date'] === null && (float) $r['duration_hours'] === 2.0
                && [$r['schedule_date'], $this->time($r['start_time']), $this->time($r['end_time'])] === $slot, 'substitution_mismatch');
        }
    }

    private function time(string $value): string
    {
        return strlen($value) === 5 ? $value.':00' : $value;
    }

    /** @param array<string,mixed> $row @return array{string,string,string} */
    private function slot(array $row): array
    {
        return [$row['SessionDate'], $this->time($row['StartTime']), $this->time($row['EndTime'])];
    }

    /** @param Rows $rows @return Rows */
    private function changes(array $rows): array
    {
        $target = (new StudentClass())->newFromBuilder($rows['StudentClass'][$this->case->to]);
        $matcher = app(ContractScheduleMatcher::class);
        $now = now()->toDateTimeString();
        // Release the single overlapping, unreferenced prebooking before the active-slot unique index is checked.
        $changes['ClassSession'][$this->case->emptySlot] = ['Status' => 'cancelled', 'updated_at' => $now];
        $changes['ClassSession'][$this->case->tail] = ['Status' => 'cancelled', 'updated_at' => $now];
        foreach ($this->case->lessons as $id => [$attendance, $record, $charge, $debit, $anchor, $child]) {
            [$date, $start, $end] = $this->slot($rows['ClassSession'][$id]);
            $changes['ClassSession'][$id] = [
                'StudentClassID' => $this->case->to, 'updated_at' => $now,
                'IsContractException' => (int) !$matcher->matchesContract($date, $start, $end, $target),
            ];
            $changes['StudentSingIn'][$attendance] = ['StudentClassID' => $this->case->to, 'SubjectID' => $this->case->targetSubject];
            $changes['LearningRecord'][$record] = ['StudentClassID' => $this->case->to, 'Subject' => $rows['Subject'][$this->case->targetSubject]['Subject_Name']];
            if ($id === $this->case->overlap) {
                $changes['ClassSession'][$id] += ['Status' => 'attended', 'Note' => trim((string) $rows['ClassSession'][$id]['Note'].'; recovered-cancelled', '; ')];
                $restore = ['VoidedAt' => null, 'VoidedByUserID' => null, 'VoidReason' => null];
                $changes['StudentSingIn'][$attendance] += $restore;
                $changes['LearningRecord'][$record] += $restore;
                $changes['session_deduction_ledger'][$this->case->reverseCharge] = ['student_class_id' => $this->case->to];
                $changes['package_session_ledger'][$this->case->reverseDebit] = ['student_class_id' => $this->case->to];
            }
            $changes['session_deduction_ledger'][$charge] = ['student_class_id' => $this->case->to];
            $changes['package_session_ledger'][$debit] = ['student_class_id' => $this->case->to];
            foreach ([$anchor, $child] as $scheduleId) {
                $changes['schedules'][$scheduleId] = ['status' => Schedule::STATUS_SUPERSEDED, 'deduction' => 0, 'updated_at' => $now];
            }
        }
        foreach ($rows['Notifications'] as $id => $notice) {
            if ($notice['ResolvedAt'] === null) $changes['Notifications'][$id] = ['ResolvedAt' => $now];
        }
        // R127: course usage includes historical completions even when they never spent pool credit.
        // Preview the fixed-session projection only. A different result from either canonical recount aborts.
        $usage = SessionDeductionService::batchExpectedUsedSessionDiagnostics([$this->case->from, $this->case->to]);
        $pool = $rows['course_packages'][$this->case->package];
        $changes['course_packages'][$this->case->package] = ['used_sessions' => (int) $pool['used_sessions'] + 1, 'remaining_sessions' => (int) $pool['remaining_sessions'] - 1];
        foreach ([$this->case->from => 1 - count($this->case->lessons), $this->case->to => count($this->case->lessons)] as $course => $delta) {
            $stats = $usage[$course];
            $total = $stats['session_count'];
            $held = min($total, $stats['uncapped_used'] + $delta);
            $debited = -(int) collect($rows['package_session_ledger'])->where('student_class_id', $course)->sum('delta') + $delta;
            $this->require($total > 0 && !$stats['has_partial'] && $held >= 0 && $debited >= 0, 'unsupported_member_usage');
            $minutes = (int) $rows['StudentClass'][$course]['SessionDuration'];
            $changes['StudentClass'][$course] = [
                'UsedSessions' => $debited, 'RemainingSessions' => (int) $pool['remaining_sessions'] - 1,
                'PurchasedMinutes' => $total * $minutes, 'RemainingMinutes' => ($total - $held) * $minutes,
            ];
        }

        $changes['StudentClass'][$this->case->from]['EndDate'] = $this->case->previousSlot[0].' 00:00:00';
        return $changes;
    }

    /** Hash even untouched fields, including assessment bodies. Never put their values in a preview or snapshot.
     * @param Rows $rows
     */
    private function digest(array $rows): string
    {
        foreach ($rows as $table => $records) {
            foreach ($records as $id => $fields) {
                // Generated by MySQL from Status, and the Eloquent package timestamp respectively.
                if ($table === 'ClassSession') unset($fields['ActiveSlotFlag']);
                if ($table === 'course_packages') unset($fields['updated_at']);
                ksort($fields);
                $rows[$table][$id] = $fields;
            }
        }

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
