<?php

namespace App\Operations\Strategies;

use App\Models\BugReport;
use App\Models\CoursePackage;
use App\Operations\Inapp\{InappAgentClients, InappReportResolveEvidence, InappSafetyHold};
use App\Services\LessonBalance;
use App\Services\Scheduling\{ClassSessionCancelledDebit, ClassSessionHqCorrection};
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * #6663. Return only a single plan debit left behind after a cancellation. The course must already be correct.
 * The existing HQ service owns the simulation, debit, counters, audit and inverse. No standing approval.
 */
final class CancelledLessonDebitReturnStrategy
{
    public const OPERATION = 'return-cancelled-plan-debit';
    private const KEYS = ['campus_id', 'bug_id', 'issue_number', 'lesson_id', 'course_id', 'package_id'];

    public function __construct(
        private readonly ClassSessionCancelledDebit $debits,
        private readonly InappReportResolveEvidence $evidence
    ) {}

    /** @param array<string,mixed> $entry @return list<string> */
    public static function requiredRoles(array $entry): array
    {
        $required = [
            'id' => self::OPERATION, 'strategy_class' => self::class, 'parameter_keys' => self::KEYS,
            'approver_roles' => ['super_admin'], 'approval_policy' => 'founder-exact-return-cancelled-plan-debit',
            'risk' => 'critical', 'blast_radius' => 'one_cancelled_lesson_plan_debit', 'execution_authority' => 'pop-pi-local',
            'founder_approval_required' => true, 'reversible' => true, 'snapshot_required' => true, 'transaction_required' => true,
            'rollback_supported' => true, 'verification_required' => true, 'approval_required' => true,
        ];
        foreach ($required as $key => $value) {
            if (($entry[$key] ?? null) !== $value) throw new RuntimeException('Cancelled debit contract unavailable.');
        }

        return ['super_admin'];
    }

    /** @param array<string,mixed> $p */
    public static function requester(string $actor, ?string $role, array $p, ?string $owner = null, bool $lock = false): int
    {
        if (count($p) !== count(self::KEYS)) throw new RuntimeException('Unexpected request parameters.');
        foreach (self::KEYS as $key) {
            if (!is_int($p[$key] ?? null) || $p[$key] < 1) throw new RuntimeException('Expected one positive identifier per field.');
        }

        return self::client($actor, $role, $p['campus_id'], $owner, $lock);
    }

    /** The live in-app client behind the actor, inside its campuses (#6921 shares it). Returns the head-office account that issued it. */
    public static function client(string $actor, ?string $role, int $campusId, ?string $owner = null, bool $lock = false): int
    {
        $client = $role === 'pop_machine' ? InappAgentClients::forActor($actor, $lock) : null;
        if (!$client || ($owner !== null && $actor !== $owner) || InappAgentClients::denial($client, $lock) !== null
            || !in_array($campusId, InappAgentClients::campusIds($client), true)) {
            throw new RuntimeException('Cancelled debit requester outside scope.');
        }

        return (int) $client->IssuedByUserID;
    }

    /** @param array<string,mixed> $p @param array<string,mixed> $context @return array<string,mixed> */
    public function plan(array $p, array $context = []): array
    {
        $request = $this->request($context);
        $issuer = self::requester($request->actor, 'pop_machine', $p);
        if (!$this->evidence->issueOwnsReport($p['issue_number'], $p['bug_id'], open: true)) {
            return ['ok' => false, 'errors' => ['open_issue_required']];
        }

        return DB::transaction(function () use ($p, $issuer, $request): array {
            $report = $this->source($p);
            if ($report === null) return ['ok' => false, 'errors' => ['cancelled_debit_source_changed']];
            try {
                $preview = $this->debits->giveBack($p['lesson_id'], $this->basis($p), true, null, $issuer)['body'];
            } catch (\Throwable $error) {
                // safePlan converts errors to a result. Force this savepoint to roll back first:
                // Laravel otherwise unwraps a nested lock timeout while leaving the simulated writes pending.
                throw new RuntimeException('Cancelled debit preview aborted.', 0, $error);
            }
            if (!$this->exactReturn($preview, $p)) return ['ok' => false, 'errors' => ['not_one_plan_debit']];
            // Do not expose a usable HQ confirmation token in the machine response.
            return ['ok' => true, 'before' => $preview['before'], 'after' => $preview['after'],
                'digest' => $this->digest($request, $report, $preview)];
        });
    }

    /** @param array<string,mixed> $p @return array<string,mixed>|null */
    private function source(array $p): ?array
    {
        $report = BugReport::query()->whereKey($p['bug_id'])->where('CampusID', $p['campus_id'])
            ->whereIn('status', ['triaged', 'in_progress'])->lockForUpdate()->first();
        if (!$report || InappSafetyHold::held($report)) return null;
        $lesson = DB::table('ClassSession')->where('id', $p['lesson_id'])->where('StudentClassID', $p['course_id'])
            ->where('Status', 'cancelled')->lockForUpdate()->first();
        if (!$lesson || !DB::table('StudentClass')->where('ID', $p['course_id'])->where('PackageID', $p['package_id'])->lockForUpdate()->first()
            || !DB::table('course_packages')->where('id', $p['package_id'])->where('campus_id', $p['campus_id'])->lockForUpdate()->first()) return null;
        foreach (['LearningRecord' => 'ClassSessionID', 'StudentSingIn' => 'ClassSessionID',
            'session_deduction_ledger' => 'class_session_id', 'session_entitlement_transfers' => 'class_session_id'] as $table => $key) {
            if (DB::table($table)->where($key, $p['lesson_id'])->lockForUpdate()->first()) return null;
        }
        $rows = DB::table('package_session_ledger')->where('class_session_id', $p['lesson_id'])->lockForUpdate()->get();
        if ($rows->count() !== 1 || (int) $rows[0]->delta !== -1 || (int) $rows[0]->package_id !== $p['package_id']
            || (int) $rows[0]->student_class_id !== $p['course_id']) return null;

        return [$report->getAttributes(), DB::table('bug_report_comments')->where('bug_report_id', $p['bug_id'])
            ->orderBy('id')->sharedLock()->get()->all()];
    }

    /** @param array<string,mixed> $body @param array<string,mixed> $p */
    private function exactReturn(array $body, array $p): bool
    {
        return ($body['eligible'] ?? false) === true && $body['class_session_id'] === $p['lesson_id']
            && $body['before']['course']['id'] === $p['course_id'] && $body['before']['plan']['id'] === $p['package_id']
            && $body['before']['course'] === $body['after']['course']
            && $body['after']['plan']['used'] === $body['before']['plan']['used'] - 1
            && $body['after']['plan']['remaining'] === $body['before']['plan']['remaining'] + 1;
    }

    /** @param array<string,mixed> $context */
    private function request(array $context): object
    {
        return DB::table('pop_operation_requests')->where('id', $context['operation_id'] ?? '')
            ->where('operation_id', self::OPERATION)->where('strategy_id', self::class)->sole();
    }

    /** @param array<mixed> $report @param array<string,mixed> $preview */
    private function digest(object $request, array $report, array $preview): string
    {
        return hash('sha256', json_encode([$request->id, $request->parameters_hash, $report, $preview['preview_token']], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $p @return array{basis: string, basis_note: string, bug_report_id: int} */
    private function basis(array $p): array
    {
        return ['basis' => 'founder_ruling', 'basis_note' => '逐筆核准退回已取消堂次的方案扣堂 #'.$p['issue_number'], 'bug_report_id' => $p['bug_id']];
    }

    /** The one unexpired head-office approval of exactly this request, by an account that is still head office (#6921 shares it). */
    public static function approver(object $request): int
    {
        $grant = DB::table('pop_approval_events')->where('operation_id', $request->id)->where('event_type', 'approved')
            ->where('approver_role', 'super_admin')->where('phase', 'execute')->where('token_hash', '<>', '')
            ->where('parameters_hash', $request->parameters_hash)->lockForUpdate()->sole();
        $actor = (int) $grant->approver_id;
        if ($actor < 1 || $grant->approver !== 'user:'.$actor || !str_starts_with($grant->approval_reference, 'founder-go-')
            || now()->timestamp >= \Carbon\Carbon::parse($grant->expires_at)->timestamp) throw new RuntimeException('Cancelled debit requires a current human approval.');
        ClassSessionHqCorrection::assertHeadOffice($actor);

        return $actor;
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $context @return array<string,mixed> */
    public function execute(array $plan, array $context): array
    {
        $request = $this->request($context);
        $p = json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
        $dry = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'dry-run')
            ->where('result', 'succeeded')->orderByDesc('attempt_no')->first();
        $prior = $dry ? json_decode($dry->payload, true, 512, JSON_THROW_ON_ERROR)['plan'] : null;

        if (!is_array($prior) || !is_string($prior['digest'] ?? null) || $prior['digest'] !== ($plan['digest'] ?? null)) {
            return ['ok' => false, 'errors' => ['cancelled_debit_preview_stale']];
        }

        return DB::transaction(fn () => $this->applyReviewed($request, $p, $prior['digest']));
    }

    /** @param array<string,int> $p @return array<string,mixed> */
    private function applyReviewed(object $request, array $p, string $digest): array
    {
        $actor = self::approver($request);
        self::requester($request->actor, 'pop_machine', $p, lock: true);
        $report = $this->source($p);
        if ($report === null) {
            return ['ok' => false, 'errors' => ['cancelled_debit_preview_stale']];
        }
        $basis = $this->basis($p);
        $preview = $this->debits->giveBack($p['lesson_id'], $basis, true, null, $actor)['body'];
        if (!$this->exactReturn($preview, $p) || $digest !== $this->digest($request, $report, $preview)) {
            return ['ok' => false, 'errors' => ['cancelled_debit_preview_stale']];
        }
        $body = $this->debits->giveBack($p['lesson_id'], $basis, false, $preview['preview_token'], $actor)['body'];
        if (!$this->exactReturn($body, $p) || $body['after'] !== $preview['after']) {
            throw new RuntimeException('Cancelled debit diverged from preview.');
        }

        // An approval or the requesting client's scope may have expired while waiting on a write.
        self::approver($request);
        self::requester($request->actor, 'pop_machine', $p, lock: true);
        return ['ok' => true, 'snapshot' => ['request_id' => $request->id, 'correlation_id' => $body['correlation_id'],
            'before' => $body['before'], 'after' => $body['after'], 'lesson_id' => $p['lesson_id']]];
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $result @return array<string,mixed> */
    public function verify(array $plan, array $result): array
    {
        $s = $result['snapshot'] ?? null;
        if (!is_array($s) || ($result['ok'] ?? false) !== true) return ['ok' => false];
        $after = $s['after'];
        $package = CoursePackage::query()->whereKey($after['plan']['id'])->lockForUpdate()->firstOrFail();
        $row = LessonBalance::lockedPlanCounts($package);
        $ok = $row['matches_ledger'] && $row['used'] === $after['plan']['used'] && $row['remaining'] === $after['plan']['remaining']
            && LessonBalance::lockedContractCounts($after['course']['id']) === array_diff_key($after['course'], ['id' => true])
            && DB::table('ClassSession')->where('id', $s['lesson_id'])->where('StudentClassID', $after['course']['id'])->where('Status', 'cancelled')->exists()
            && DB::table('package_session_ledger')->where('class_session_id', $s['lesson_id'])->where('package_id', $after['plan']['id'])
                ->where('student_class_id', $after['course']['id'])->orderBy('id')->sharedLock()->pluck('delta')->map(fn ($v) => (int) $v)->all() === [-1, 1]
            && !DB::table('session_deduction_ledger')->where('class_session_id', $s['lesson_id'])->sharedLock()->exists()
            && DB::table('security_audit_events')->where('correlation_id', $s['correlation_id'])->where('event_type', 'cancelled_debit.returned')->exists();

        return ['ok' => $ok, 'checks' => ['exact_return' => $ok]];
    }

    /** @param array<string,mixed> $snapshot @param array<string,mixed> $context @return array<string,mixed> */
    public function rollback(array $snapshot, array $context): array
    {
        $request = $this->request($context);
        $p = json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
        if (($snapshot['request_id'] ?? null) !== $request->id || ($snapshot['lesson_id'] ?? null) !== $p['lesson_id']) return ['ok' => false];
        $actor = self::approver($request);
        $undo = fn (bool $preview, ?string $token) => $this->debits->undo($p['lesson_id'], $snapshot['correlation_id'],
            $this->basis($p), $preview, $token, $actor)['body'];
        $preview = $undo(true, null);
        if (!($preview['eligible'] ?? false) || $preview['before'] != $snapshot['after'] || $preview['after'] != $snapshot['before']) {
            return ['ok' => false, 'errors' => ['cancelled_debit_undo_stale']];
        }
        $done = $undo(false, $preview['preview_token']);
        if (!($done['eligible'] ?? false) || $done['after'] !== $preview['after']) throw new RuntimeException('Debit undo diverged.');

        self::approver($request);

        return ['ok' => true, 'correlation_id' => $done['correlation_id']];
    }
}
