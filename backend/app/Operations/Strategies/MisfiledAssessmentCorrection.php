<?php

namespace App\Operations\Strategies;

use App\Models\LearningRecord;
use App\Models\LearningRecordAuthorSnapshot;
use App\Models\LearningRecordTeacherChange;
use App\Models\SecurityAuditEvent;
use App\Operations\PopOperationService;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One reviewed pair. The public repository holds neither the manifest nor any class or person identifiers. */
final class MisfiledAssessmentCorrection
{
    public const REF = 'misfiled-assessment-correction';
    private const EVENT = 'pop.assessment_body_corrected';
    private const PIN = '610e23d16708b1bf809952e3419e97b52e3980311abb1ad1a83e782a6de3d783';

    public function __construct(private readonly string $expectedDigest = self::PIN)
    {
    }

    /** @param array<string,mixed> $parameters */
    private function bind(array $parameters): MisfiledAssessmentCase
    {
        MisfiledAssessmentCase::check(is_array($parameters['manifest'] ?? null), 'case_mismatch');
        unset($parameters['manifest']['draft_version']);
        $digest = hash('sha256', json_encode(PopOperationService::canonicalParameters($parameters), JSON_THROW_ON_ERROR));
        MisfiledAssessmentCase::check(hash_equals($this->expectedDigest, $digest)
            && ($parameters['decision_reference'] ?? null) === self::REF, 'case_mismatch');

        return new MisfiledAssessmentCase($parameters['campus_id'], $parameters['manifest']);
    }

    /** Bind the first authenticated draft to the rows, before its first dry run and independent of timestamp precision.
     * @param array<string,mixed> $parameters @return array<string,mixed>
     */
    public function freeze(array $parameters, string $actor, ?int $actorId, ?string $role): array
    {
        if (!$actorId || $actorId < 1 || $actor !== 'user:'.$actorId || !in_array($role, ['director', 'super_admin'], true)
            || !is_array($parameters['manifest'] ?? null) || array_key_exists('draft_version', $parameters['manifest'])) {
            throw new \RuntimeException('POP assessment requires an authenticated human and the original case file.');
        }
        try {
            $case = $this->bind($parameters);
            $parameters['manifest']['draft_version'] = DB::transaction(fn () => $case->read(true, true)['version']);

            return PopOperationService::canonicalParameters($parameters);
        } catch (DomainException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /** @param array<string,mixed> $parameters @return array<string,mixed> */
    public function plan(array $parameters): array
    {
        try {
            $case = $this->bind($parameters);
            $state = DB::transaction(fn () => $case->read(true, true));
            MisfiledAssessmentCase::check(($parameters['manifest']['draft_version'] ?? null) === $state['version'], 'draft_changed');

            return [
                'ok' => true, 'errors' => [], 'digest' => $state['version'],
                'source' => (int) $state['from']->id, 'destination' => (int) $state['to']->id,
                'destination_status' => 'pending', 'source_status' => 'pending',
                'preserve_author' => true, 'move_body' => true, 'debit_delta' => 0, 'attendance_changes' => 0,
            ];
        } catch (DomainException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }

    /** @param array<string,mixed> $parameters */
    public function assertCurrentApproval(object $request, array $parameters): void
    {
        $dry = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'dry-run')
            ->orderByDesc('attempt_no')->lockForUpdate()->first();
        $payload = json_decode((string) ($dry->payload ?? ''), true);
        if ($request->strategy_id !== self::class || $request->status !== 'awaiting_approval'
            || ($dry->result ?? null) !== 'succeeded' || ($payload['plan']['ok'] ?? false) !== true
            || ($payload['plan']['digest'] ?? null) !== ($parameters['manifest']['draft_version'] ?? null)
            || !$this->plan($parameters)['ok']) {
            throw new \RuntimeException('POP assessment approval requires a current preview. Recheck both records.');
        }
    }

    /** After interruption, allow only explicit verification of the committed local execution. */
    public static function canResumeVerification(object $request, string $phase): bool
    {
        return $phase === 'verify' && $request->operation_id === self::REF && $request->strategy_id === self::class
            && $request->status === 'verifying'
            && DB::table('pop_execution_records')->where('operation_id', $request->id)
                ->where('phase', 'execute')->where('actor', 'pop-pi-local')->where('result', 'succeeded')
                ->whereNotNull('snapshot')->exists()
            && !DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'verify')->exists();
    }

    /** @return array{0:object,1:MisfiledAssessmentCase,2:int,3:string} */
    private function request(string $id, bool $lock): array
    {
        $request = DB::table('pop_operation_requests')->where('id', $id)->where('operation_id', self::REF)
            ->where('strategy_id', self::class)->when($lock, fn ($q) => $q->where('status', 'approved')->lockForUpdate())->first();
        MisfiledAssessmentCase::check($request !== null
            && preg_match('/^user:[1-9][0-9]*$/D', (string) $request->actor) === 1, 'bound_request_required');
        $params = json_decode($request->parameters, true, flags: JSON_THROW_ON_ERROR);

        $case = $this->bind($params);
        $digest = hash('sha256', json_encode(PopOperationService::canonicalParameters($params), JSON_THROW_ON_ERROR));
        MisfiledAssessmentCase::check(hash_equals($digest, (string) $request->parameters_hash)
            && is_string($params['manifest']['draft_version'] ?? null), 'bound_request_required');

        return [$request, $case, $params['manifest']['from']['teacher'], $params['manifest']['draft_version']];
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function execute(array $plan, array $context): array
    {
        return DB::transaction(function () use ($plan, $context): array {
            MisfiledAssessmentCase::check(($context['actor'] ?? null) === 'pop-pi-local', 'local_executor_required');
            $id = (string) ($context['operation_id'] ?? '');
            [$request, $case, $teacher, $initial] = $this->request($id, true);
            $dry = DB::table('pop_execution_records')->where('operation_id', $id)->where('phase', 'dry-run')
                ->orderByDesc('attempt_no')->lockForUpdate()->first();
            $preview = json_decode((string) ($dry->payload ?? ''), true);
            $state = $case->read(true, true);
            MisfiledAssessmentCase::check(($dry->result ?? null) === 'succeeded' && ($preview['plan']['ok'] ?? false) === true
                && $initial === $state['version'] && ($plan['ok'] ?? false) === true && ($plan['digest'] ?? null) === $state['version']
                && ($preview['plan']['digest'] ?? null) === $state['version'], 'preview_changed');

            $events = DB::table('pop_approval_events')->where('operation_id', $id)
                ->where('event_type', 'approved')->lockForUpdate()->get();
            ExactCaseApprovals::approvalExpiry($request, $events);
            MisfiledAssessmentCase::check($events->whereNotNull('token_hash')->count() === 1, 'approval_missing');
            $from = $state['from'];
            $to = $state['to'];
            $author = (int) $from->TeacherID;
            $before = Crypt::encryptString(json_encode([
                'operation_id' => $id, 'from' => $from->getAttributes(), 'to' => $to->getAttributes(),
            ], JSON_THROW_ON_ERROR));
            $this->move($from, $to, $teacher);
            $change = LearningRecordTeacherChange::create([
                'learning_record_id' => $from->id, 'old_teacher_id' => $author, 'new_teacher_id' => $teacher,
                'changed_by' => (int) substr($request->actor, 5), 'reason' => self::REF.' '.$id,
            ]);
            $auditId = (string) Str::uuid();
            SecurityAuditEvent::append(self::EVENT, 'success', [
                'actor_type' => 'pop-runner', 'campus_id' => $case->campus, 'subject_type' => 'learning_record',
                'subject_id' => (string) $from->id, 'correlation_id' => $auditId,
            ], ['reason_code' => self::REF, 'pop_operation_id' => $id, 'row_count' => 2, 'outcome' => 'success'], true);
            $after = $case->read(false, true);
            MisfiledAssessmentCase::check($after['protected'] === $state['protected'], 'lesson_or_usage_changed');
            $history = LearningRecordAuthorSnapshot::where('learning_record_id', $from->id)
                ->where('author_teacher_id', $author)->where('new_teacher_id', 0)->orderByDesc('id')->lockForUpdate()->first();
            MisfiledAssessmentCase::check($history !== null, 'author_history_missing');
            $result = [
                'ok' => true, 'operation_id' => $id, 'updated' => 2, 'debit_delta' => 0, 'change_id' => $change->id,
                'author_snapshot_id' => $history->id, 'snapshot' => ['before' => $before],
                'repair_correlation_id' => $auditId, 'after_digest' => $after['version'],
            ];
            $this->checkReceipt($case, $after['from'], $after['to'], $result);

            return $result;
        });
    }

    private function move(LearningRecord $from, LearningRecord $to, int $teacherId): void
    {
        $fields = array_intersect_key($from->getAttributes(), array_flip(MisfiledAssessmentCase::FIELDS));
        $to->fill($fields + ['Status' => 'pending', 'ApprovedAt' => null, 'ApprovedBy' => null]);
        $to->save();
        // Existing model hook archives the previous author's complete work before clearing that record.
        $from->fill(['Content' => '', 'TeacherID' => $teacherId] + array_fill_keys(MisfiledAssessmentCase::FIELDS, null));
        $from->save();
        $actual = $to->fresh();
        foreach ($fields as $name => $value) {
            MisfiledAssessmentCase::check($actual && $actual->getRawOriginal($name) === $value, 'body_mismatch');
        }
    }

    /** @param array<string,mixed> $result */
    private function checkReceipt(MisfiledAssessmentCase $case, LearningRecord $from, LearningRecord $to, array $result): void
    {
        $encrypted = $result['snapshot']['before'] ?? null;
        MisfiledAssessmentCase::check(is_string($encrypted) && $encrypted !== '', 'snapshot_missing');
        try {
            $before = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
            throw new DomainException('snapshot_unreadable');
        }
        MisfiledAssessmentCase::check(($before['operation_id'] ?? null) === $result['operation_id']
            && ($before['from']['id'] ?? null) === $from->id && ($before['to']['id'] ?? null) === $to->id
            && ($before['from']['TeacherID'] ?? null) === $to->TeacherID && ($before['to']['Status'] ?? null) === 'approved'
            && !empty($before['to']['ApprovedBy']) && !empty($before['to']['ApprovedAt']), 'snapshot_mismatch');
        $history = LearningRecordAuthorSnapshot::whereKey($result['author_snapshot_id'])
            ->where('learning_record_id', $from->id)->where('author_teacher_id', $to->TeacherID)->where('new_teacher_id', 0)->first();
        MisfiledAssessmentCase::check($history !== null && LearningRecordTeacherChange::whereKey($result['change_id'])
            ->where('learning_record_id', $from->id)->where('old_teacher_id', $to->TeacherID)->where('new_teacher_id', $from->TeacherID)
            ->where('reason', self::REF.' '.$result['operation_id'])->exists()
            && DB::table('security_audit_events')->where('correlation_id', $result['repair_correlation_id'])
                ->where('event_type', self::EVENT)->where('campus_id', $case->campus)
                ->where('subject_ref', SecurityAuditEvent::ref('learning_record', (string) $from->id))->where('outcome', 'success')->exists(), 'receipt_mismatch');
        foreach (MisfiledAssessmentCase::FIELDS as $field) {
            MisfiledAssessmentCase::check(array_key_exists($field, $before['from'])
                && $before['from'][$field] === $to->getRawOriginal($field), 'snapshot_body_mismatch');
            MisfiledAssessmentCase::check(($history->payload[$field] ?? null) === $to->getAttribute($field), 'author_history_mismatch');
        }
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $result @return array<string,mixed> */
    public function verify(array $plan, array $result): array
    {
        try {
            [, $case] = $this->request((string) ($result['operation_id'] ?? ''), false);
            $after = DB::transaction(fn () => $case->read(false, false));
            MisfiledAssessmentCase::check($after['version'] === ($result['after_digest'] ?? null), 'changed_since_move');
            $this->checkReceipt($case, $after['from'], $after['to'], $result);

            return ['ok' => true, 'errors' => [], 'checks' => ['pair' => true, 'audit' => true]];
        } catch (DomainException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }
}
