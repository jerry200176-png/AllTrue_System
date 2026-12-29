<?php

namespace App\Operations;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\SecurityAuditEvent;
use App\Operations\Deployment\DeploymentManifest;
use App\Operations\Inapp\InappStandingPolicy;
use App\Operations\Strategies\InappReportDeclineLoggedStrategy;
use App\Operations\Strategies\InappReportMarkAnsweredStrategy;
use App\Operations\Strategies\InappReportTriageStrategy;
use App\Services\BugReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Durable request/approval/execution boundary for the POP self-hosted runner. */
final class PopOperationService
{
    /** Manual review spans both decisions. Only decline has a standing policy. */
    private const LOGGED_REVIEW_OPERATIONS = [
        InappReportDeclineLoggedStrategy::OPERATION,
        InappReportMarkAnsweredStrategy::OPERATION,
    ];

    /** The support write and its receipt must also roll back together on a nested lock timeout (#5236). */
    private const SUPPORT_ACTIONS = [
        Strategies\InappReportFollowupCommentStrategy::class,
        InappReportDeclineLoggedStrategy::class,
        InappReportMarkAnsweredStrategy::class,
    ];

    private const COMMIT_SHA_PATTERN = '/^[0-9a-f]{40}$/i';
    private const ACTOR_PATTERN = '/^[A-Za-z0-9:_-]{1,128}$/';
    private const REFERENCE_PATTERN = '/^[A-Za-z0-9_.:#\/-]{3,128}$/';

    /** The failed-receipt writer of the phase run() is in, for the one strategy whose failures leave run()'s transaction first. */
    private ?\Closure $phaseFailure = null;

    public function __construct(private readonly PopOperationCatalog $catalog, private readonly ?string $eligibilityPath = null, private readonly ?string $deploymentManifestPath = null, private readonly ?string $financialCaseAuthorizationPath = null)
    {
    }

    /** Read-only human preview, before mounting the exact final tuple. No request, approval or mutation is created. */
    public function previewPaidInvoiceAlignment(array $parameters, string $role, array $campusIds, int $userId): array
    {
        if ($userId <= 0 || !in_array($role, ['director', 'super_admin'], true)) throw new RuntimeException('Paid alignment preview requires an authenticated human director.');
        $entry = $this->catalog->operation('reviewed-paid-invoice-charge-alignment');
        if (!$this->isReviewedFinancialCase($entry) || $entry['strategy_class'] !== Strategies\PaidInvoiceChargeAlignmentStrategy::class) throw new RuntimeException('Paid alignment catalog contract is unavailable.');
        $this->assertParameterContract($entry, $parameters);
        $this->assertCampusScope($parameters, $role, $campusIds);
        return DB::transaction(fn () => app(Strategies\PaidInvoiceChargeAlignmentStrategy::class)->preview($parameters));
    }

    /** Read-only human preview of the one settled-receipt case. No request, approval or mutation is created. */
    public function previewSettledReceiptCorrection(array $parameters, string $role, array $campusIds, int $userId): array
    {
        if ($userId <= 0 || !in_array($role, ['director', 'super_admin'], true)) throw new RuntimeException('Settled receipt preview requires an authenticated human director.');
        $entry = $this->catalog->operation(Strategies\SettledReceiptCorrectionStrategy::OPERATION);
        if (!$this->isReviewedFinancialCase($entry)) throw new RuntimeException('Settled receipt catalog contract is unavailable.');
        $this->assertParameterContract($entry, $parameters);
        $this->assertCampusScope($parameters, $role, $campusIds);
        // The first preview has no hash yet, and the HTTP layer turns an empty string into null.
        if (array_key_exists('expected_state_hash', $parameters)) $parameters['expected_state_hash'] ??= '';
        return app(Strategies\SettledReceiptCorrectionStrategy::class)->preview($parameters);
    }

    /** Headquarters only, after a refused preview: source lines of every refusing evidence check. No data. */
    public function settledReceiptRefusingChecks(array $parameters, string $role): array
    {
        if ($role !== 'super_admin') return [];
        if (array_key_exists('expected_state_hash', $parameters)) $parameters['expected_state_hash'] ??= '';
        return app(Strategies\SettledReceiptCorrectionStrategy::class)->refusing($parameters);
    }

    /** @param array<string,mixed> $parameters @param array<int,int> $actorCampusIds */
    public function createDraft(
        string $operationId,
        array $parameters,
        string $idempotencyKey,
        string $actor,
        ?string $actorRole = null,
        array $actorCampusIds = [],
        ?int $actorId = null,
        ?array $context = null
    ): array {
        $entry = $this->catalog->operation($operationId);
        $this->assertActor($actor);
        if ($this->isReviewedFinancialCase($entry) && ($actorId === null || $actor !== 'user:'.$actorId || $actorRole === 'pop_machine')) throw new RuntimeException('Reviewed financial repair requires an authenticated human requester.');
        $this->assertIdempotencyKey($idempotencyKey);
        // Preserve the original six-key bug request at this new-input seam only.
        // Never default an explicit null or repair/re-hash an existing DB request.
        if ($operationId === InappReportTriageStrategy::OPERATION && !array_key_exists('disposition', $parameters)) {
            $parameters['disposition'] = InappReportTriageStrategy::DISPOSITION;
        }
        $normalized = self::canonicalParameters($parameters);
        $this->assertParameterContract($entry, $normalized);
        if ($this->isExactPastScheduledCancel($entry) && ($normalized['decision_reference'] ?? null) !== $entry['id']) {
            // One operation record and approval per case: a 2942 draft can never carry the 3380 case, or the reverse.
            throw new RuntimeException('Past scheduled cancel decision_reference must equal its operation id.');
        }
        $this->assertCampusScope($normalized, $actorRole, $actorCampusIds);
        if ($operationId === InappReportMarkAnsweredStrategy::OPERATION) {
            InappReportMarkAnsweredStrategy::requireRequester($actor, $actorRole, $normalized);
            if (!InappReportMarkAnsweredStrategy::isOriginalCase($normalized)) {
                throw new RuntimeException('POP answer case outside the actor scope.');
            }
        }
        $hash = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
        $contextHash = $this->contextHash($context);
        if ($this->isReviewedFinancialCase($entry)) {
            $this->reviewedFinancialCaseTuple($entry, $normalized, $idempotencyKey, $actor, null, null, null);
        }
        if ($this->isReviewedMonthly($entry)) {
            if ($actorRole !== 'super_admin' || $actorId === null || $actor !== 'user:' . $actorId) {
                throw new RuntimeException('Reviewed monthly repair requires an authenticated human requester.');
            }
            $this->monthlyEligibility($entry, $hash, $idempotencyKey, $actor);
        }

        return DB::transaction(function () use ($entry, $operationId, $normalized, $idempotencyKey, $actor, $actorId, $hash, $contextHash): array {
            $existing = DB::table('pop_operation_requests')
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                $this->assertIdempotencyMatch($existing, $operationId, $hash, $contextHash, $actor);

                return (array) $existing;
            }

            $id = (string) Str::uuid();
            $inserted = DB::table('pop_operation_requests')->insertOrIgnore([
                'id' => $id,
                'operation_id' => $operationId,
                'strategy_id' => (string) $entry['strategy_class'],
                'catalog_version' => $this->catalog->version(),
                'parameters' => json_encode($normalized, JSON_THROW_ON_ERROR),
                'parameters_hash' => $hash,
                'context_hash' => $contextHash,
                'idempotency_key' => $idempotencyKey,
                'status' => 'draft',
                'actor' => substr($actor, 0, 128),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $request = $inserted
                ? DB::table('pop_operation_requests')->where('id', $id)->first()
                : DB::table('pop_operation_requests')->where('idempotency_key', $idempotencyKey)->first();
            if (!$request) {
                throw new RuntimeException('POP draft was not persisted; fail closed.');
            }
            $this->assertIdempotencyMatch($request, $operationId, $hash, $contextHash, $actor);
            if (!$inserted) {
                return (array) $request;
            }
            $this->audit($request, 'draft', 'success', $normalized, $actorId);

            return (array) $request;
        });
    }

    /**
     * Record one approval. A token is issued only after every catalog-required
     * role has approved the same immutable request and commit SHA.
     *
     * @param array<int,int> $approverCampusIds
     * @return array{request_id:string,status:string,ready:bool,required_roles:array<int,string>,approved_roles:array<int,string>,token:?string,expires_at:?string}
     */
    public function approve(
        string $requestId,
        string $approvalReference,
        string $approver,
        string $approverRole,
        string $commitSha,
        ?int $approverId = null,
        array $approverCampusIds = [],
        int $ttlMinutes = 15
    ): array {
        return $this->recordApproval($requestId, $approvalReference, $approver, $approverRole, $commitSha, $approverId, $approverCampusIds, $ttlMinutes, false);
    }

    /**
     * ADR-POP-015 standing-policy decision. Approval = the human recordApproval() path (approver_role=policy,
     * atomic `approved`, token bound to the deployed SHA); a denial leaves the human quorum. @param array<int,string> $denialReasons
     */
    public function recordPolicyDecision(string $requestId, InappStandingPolicy $policy, array $denialReasons): array
    {
        $commitSha = $this->localDeploymentSha();
        if ($denialReasons === []) {
            $result = $this->recordApproval($requestId, $policy->decisionReference(), $policy->approverRef(), 'policy', $commitSha, null, [], 15, true);
            unset($result['token']); // the Pi executor rebuilds it from the stored hash

            return $result;
        }
        $request = $this->request($requestId);
        DB::table('pop_approval_events')->insert(['operation_id' => $requestId, 'event_type' => 'policy_denied',
            'approval_reference' => $policy->decisionReference(), 'approver' => $policy->approverRef(), 'approver_role' => 'policy',
            'approver_id' => null, 'commit_sha' => $commitSha, 'phase' => 'execute', 'parameters_hash' => $request->parameters_hash,
            'token_hash' => null, 'expires_at' => now(), 'created_at' => now()]);

        return ['request_id' => $requestId, 'status' => (string) $request->status, 'ready' => false];
    }

    /** @param array<int,int> $approverCampusIds */
    private function recordApproval(string $requestId, string $approvalReference, string $approver, string $approverRole,
        string $commitSha, ?int $approverId, array $approverCampusIds, int $ttlMinutes, bool $byStandingPolicy, ?string $answerProof = null): array
    {
        $request = $this->request($requestId);
        $entry = $this->catalog->operation((string) $request->operation_id);
        if ((string) $entry['lifecycle'] !== 'active') {
            throw new RuntimeException('POP operation is not active; Founder activation is required.');
        }
        $this->assertCommitSha($commitSha);
        $this->assertReference($approvalReference);
        $this->assertFounderApprovalReference($entry, $approvalReference);
        if ($byStandingPolicy && (!InappStandingPolicy::governs($entry) || $approverRole !== 'policy'
            || $approver !== (new InappStandingPolicy($this->catalog))->approverRef())) {
            throw new RuntimeException('POP standing-policy approval is not valid for this operation; fail closed.');
        }
        if (!$byStandingPolicy) $this->assertActor($approver);
        if ($ttlMinutes < 1 || $ttlMinutes > 60) {
            throw new RuntimeException('POP approval TTL is outside the allowed range.');
        }
        $requiredRoles = $byStandingPolicy ? ['policy'] : $this->approvalRoles($entry);
        if (!in_array($approverRole, $requiredRoles, true)) {
            throw new RuntimeException('POP approver role is not authorized for this operation.');
        }
        $parameters = json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR);
        if (!$byStandingPolicy) $this->assertCampusScope($parameters, $approverRole, $approverCampusIds); // the requester's scope was checked at draft
        $this->assertRequestIntegrity($request, $entry, $parameters, null, false);
        $reviewedCaseContinuation = false;
        if ($this->isReviewedFinancialCase($entry)) {
            $recovery = $this->financialRecoveryPhase($request);
            $reviewedCaseContinuation = in_array($recovery, ['recovery', 'rollback'], true);
            if ($reviewedCaseContinuation) {
                $this->assertPriorReviewedFinancialCaseApproval($request, $parameters, $entry, $approvalReference, $approver, $approverId);
            } else {
                $this->reviewedFinancialCaseTuple($entry, $parameters, (string) $request->idempotency_key, (string) $request->actor,
                    $approvalReference, $approver, $approverId, $ttlMinutes);
            }
        }
        if ($this->isReviewedMonthly($entry)) {
            $this->assertMonthlyApprover($request, $entry, $approver, $approverRole, $approverId, $approvalReference, $ttlMinutes);
        } elseif (!$this->isExactMuzhaSchedule($entry) && !$this->isExactUnpaidHiddenClosures($entry)
            && !$this->isExactMuzhaChenBillingCatchup($entry)
            && !$this->isExactUnbilledBacklogCatchup($entry)
            && !$this->isExactBillingPeriodRekey($entry)
            && !$this->isExactSharedPoolTrim($entry)
            && !$this->isExactBackfilledPastLessonsRemoval($entry)
            && !$this->isExactForwardExtraCancel($entry)
            && !$this->isExactDuplicateHistoryPinRepair($entry)
            && !$this->isExactTaughtLessonSignInRepair($entry)
            && !$this->isExactDuplicateAttendedCancel($entry)
            && !$this->isExactForwardOverdeductReassign($entry)
            && !$this->isExactTd076Repair($entry)
            && !$this->isExactPastScheduledCancel($entry)
            && !$this->isExactInvoice1997StaleValues($entry)
            && !$this->isExactInvoiceHeaderItemRepair($entry)
            && !$this->isExactLegacyVoidLink($entry)
            && !$this->isExactPackageLedgerNetRepair($entry)
            && !$this->isExactContractChargeCorrection($entry)
            && !$this->isExactUnusedLessonsCloseout($entry)
            && !$this->isExactLessonReassign48562($entry)
            && !$this->isExactPackageReassign2219($entry)
            // A reviewed financial case may be requested and approved by one person only when the mounted Founder tuple names them as both.
            && !$this->isReviewedFinancialCase($entry)
            && $approverId !== null && (string) $request->actor === 'user:' . $approverId) {
            throw new RuntimeException('POP approval requires separation of duties.');
        }
        $dryRun = $this->latest($request, 'dry-run');
        if (!$dryRun || (string) $dryRun->result !== 'succeeded') {
            throw new RuntimeException('POP approval requires a successful dry-run.');
        }
        if ($this->isReviewedFinancialCase($entry) && !$reviewedCaseContinuation
            && !(bool) ($this->safePlan($entry, $parameters, (string) $request->id)['ok'] ?? false)) {
            throw new RuntimeException('POP approval requires a current preview; refresh the case evidence and create a new draft.');
        }
        if ((int) $request->catalog_version !== $this->catalog->version()) {
            throw new RuntimeException('POP request catalog version is stale; create a new draft.');
        }

        // Recheck the live decision for both approval endpoints before acquiring either database lock.
        if (!$byStandingPolicy && in_array($request->operation_id, self::LOGGED_REVIEW_OPERATIONS, true)) {
            if ($request->operation_id === InappReportMarkAnsweredStrategy::OPERATION && !$answerProof) {
                throw new RuntimeException('Answer review requires a fresh preview.');
            }
            $operation = $request->operation_id === InappReportDeclineLoggedStrategy::OPERATION ? 'Decline' : 'Answer';
            if (!preg_match('/^founder-go-[A-Za-z0-9_.:#\/-]+$/D', $approvalReference)) throw new RuntimeException("{$operation} review requires a case reference.");
            if (!($this->safePlan($entry, $parameters, $requestId)['ok'] ?? false)) throw new RuntimeException("{$operation} review no longer eligible.");
        }

        // A first response is reviewed by a person. It still spends the same daily reply budget.
        $firstReply = $request->operation_id === Strategies\InappReportFollowupCommentStrategy::OPERATION
            && ($parameters['expected_status'] ?? null) === 'new';
        if ($firstReply) {
            if ($byStandingPolicy || $approverRole !== 'super_admin'
                || app(Inapp\InappRequesterGuard::class)->attributionUserId($request) !== $approverId || !$approverId)
                throw new RuntimeException('POP first reply requires review by the issuing super admin.');
            if (!($this->safePlan($entry, $parameters, $requestId)['ok'] ?? false))
                throw new RuntimeException('POP first reply requires a current preview.');
        }
        $record = function () use ($firstReply, $requestId, $entry, $approvalReference, $approver, $approverRole, $commitSha, $approverId, $approverCampusIds, $ttlMinutes, $parameters, $requiredRoles, $byStandingPolicy, $reviewedCaseContinuation, $answerProof): array {
            $locked = DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first();
            if (!$locked || ($byStandingPolicy && (string) $locked->status !== 'awaiting_approval')) {
                throw new RuntimeException('POP request not found; fail closed.');
            }
            // Withdrawn by its requester or revoked: no approval path may bring it back.
            if ((string) $locked->status === 'cancelled') throw new RuntimeException('POP request already cancelled; create a new draft.');
            if (($byStandingPolicy || $firstReply) && !(new InappStandingPolicy($this->catalog))->capAvailable($locked)) {
                throw new RuntimeException('POP standing-policy daily cap is exhausted; fail closed.');
            }
            $lockedParameters = json_decode((string) $locked->parameters, true, 512, JSON_THROW_ON_ERROR);
            if (!$byStandingPolicy && in_array($locked->operation_id, self::LOGGED_REVIEW_OPERATIONS, true)) {
                // Serialize every human approval path for this report before the first snapshot read.
                $bugId = (int) $lockedParameters['bug_id'];
                BugReport::whereKey($bugId)->lockForUpdate()->first();
                $current = $this->pendingLoggedReview($bugId, (int) $approverId, $approverRole, $approverCampusIds, checkAnswerProof: $answerProof ?? '');
                if (!$current || $current['request_id'] !== $requestId || $current['commit_sha'] !== $commitSha
                    || $approver !== 'user:'.$approverId) {
                    throw new RuntimeException($locked->operation_id === InappReportDeclineLoggedStrategy::OPERATION
                        ? 'Decline review changed.' : 'Answer review changed.');
                }
            }
            $this->assertRequestIntegrity($locked, $entry, $lockedParameters, null, false);
            if ($this->isExactLegacyVoidLink($entry)) {
                if ($approverId === null || $approver !== 'user:' . $approverId
                    || !DB::table('User')->where('id', $approverId)->where('type', 'S')->exists()) {
                    throw new RuntimeException('POP legacy void approval requires the authenticated Founder identity.');
                }
                if (in_array($this->financialRecoveryPhase($locked), ['recovery', 'rollback'], true)) {
                    $prior = DB::table('pop_approval_events')->where('operation_id', $locked->id)->where('event_type', 'approved')
                        ->where('phase', 'execute')->where('approver_role', 'super_admin')->where('approver', $approver)
                        ->where('approver_id', $approverId)->where('approval_reference', $approvalReference)
                        ->where('parameters_hash', $locked->parameters_hash)->where('commit_sha', $commitSha)->whereNotNull('token_hash')->exists();
                    if (!$prior) throw new RuntimeException('POP legacy void recovery requires the original exact Founder approval.');
                    app(\App\Operations\Strategies\LegacyVoidLinkStrategy::class)
                        ->assertRecoveryState((string) $locked->id, (string) ($lockedParameters['expected_digest'] ?? ''));
                } else {
                    $preview = $this->safePlan($entry, $lockedParameters, (string) $locked->id);
                    if (!preg_match('/^[0-9a-f]{64}$/D', (string) ($lockedParameters['expected_digest'] ?? ''))
                        || !($preview['ok'] ?? false)
                        || !hash_equals($lockedParameters['expected_digest'], (string) ($preview['digest'] ?? ''))) {
                        throw new RuntimeException('POP legacy void approval requires the exact current reviewed preview digest.');
                    }
                }
            }
            if ($this->isReviewedFinancialCase($entry)) {
                if ($reviewedCaseContinuation) {
                    $this->assertPriorReviewedFinancialCaseApproval($locked, $lockedParameters, $entry, $approvalReference, $approver, $approverId);
                } else {
                    $this->reviewedFinancialCaseTuple($entry, $lockedParameters, (string) $locked->idempotency_key,
                        (string) $locked->actor, $approvalReference, $approver, $approverId, $ttlMinutes);
                }
                if (!$reviewedCaseContinuation && !(bool) ($this->safePlan($entry, $lockedParameters, (string) $locked->id)['ok'] ?? false)) {
                    throw new RuntimeException('POP approval requires a current preview; refresh the case evidence and create a new draft.');
                }
            }
            if ($this->isReviewedMonthly($entry)) {
                $this->assertMonthlyApprover($locked, $entry, $approver, $approverRole, $approverId, $approvalReference, $ttlMinutes);
            }
            $recoveryPhase = $this->financialRecoveryPhase($locked);
            $renewal = $recoveryPhase !== null; $approvalPhase = $recoveryPhase ?? 'execute';
            $nativeCancel = $this->isNativePastScheduledRecovery($locked);
            if ($nativeCancel) {
                if (DB::table('pop_execution_records')->where('operation_id', $locked->id)->where('phase', 'rollback')->where('result', 'rolled_back')->exists()) {
                    throw new RuntimeException('POP session request is already rolled back.');
                }
                $reference = str_starts_with($approvalPhase, 'rollback') ? 'founder-go-past-scheduled-cancel-rollback-20261118' : 'founder-go-past-scheduled-cancel-20261118';
                if ($approvalReference !== $reference) throw new RuntimeException('POP session approval requires the exact execute or rollback reference.');
                if (str_starts_with($approvalPhase, 'rollback')) $this->assertNativeCancelSnapshot($locked);
            }
            $sameRole = $this->approvals($locked)
                ->where('approver_role', $approverRole)
                ->when($nativeCancel, fn ($q) => $q->where('phase', $approvalPhase)->where('expires_at', '>', now()))
                ->exists();
            if ($sameRole) {
                throw new RuntimeException('POP approval role has already approved this request.');
            }
            $priorCommits = DB::table('pop_approval_events')
                ->where('operation_id', $requestId)
                ->where('event_type', 'approved')
                ->pluck('commit_sha')
                ->map(fn ($sha): string => (string) $sha)
                ->unique()
                ->values()
                ->all();
            if ($priorCommits !== [] && $priorCommits !== [$commitSha]) {
                throw new RuntimeException('POP approvals must bind one exact commit SHA.');
            }

            $approvalId = DB::table('pop_approval_events')->insertGetId([
                'operation_id' => $requestId,
                'event_type' => 'approved',
                'approval_reference' => substr($approvalReference, 0, 128),
                'approver' => substr($approver, 0, 128),
                'approver_role' => $approverRole,
                'approver_id' => $approverId,
                'commit_sha' => $commitSha,
                'phase' => $approvalPhase,
                'parameters_hash' => $locked->parameters_hash,
                'token_hash' => null,
                'expires_at' => now()->addMinutes($ttlMinutes),
                'created_at' => now(),
            ]);

            $approvedRoles = $this->approvedRoles($requestId);
            $ready = array_diff($requiredRoles, $approvedRoles) === [];
            $correctionExpiry = $locked->operation_id === Strategies\ExactPackageSubjectCorrectionStrategy::REF
                ? Strategies\ExactPackageSubjectCorrectionStrategy::approvalExpiry($locked, $this->approvals($locked)->lockForUpdate()->get(), $ready) : null;
            $token = null;
            $expiresAt = null;
            if ($ready) {
                $expiresAt = $correctionExpiry ?? ($renewal && !$nativeCancel
                    ? Carbon::parse((string) $this->approvals($locked)->min('expires_at')) : now()->addMinutes($ttlMinutes));
                $token = $this->sign($locked, $approvalPhase, $commitSha, $expiresAt->timestamp);
                DB::table('pop_approval_events')
                    ->where('id', $approvalId)
                    ->whereNull('token_hash')
                    ->update(['token_hash' => hash('sha256', $token), 'expires_at' => $expiresAt]);
            }
            DB::table('pop_operation_requests')->where('id', $requestId)->update([
                'status' => $renewal && !$nativeCancel ? 'failed' : ($ready ? 'approved' : 'awaiting_approval'),
                'updated_at' => now(),
            ]);
            $this->audit($locked, 'approval', 'success', $parameters, $approverId, $approverRole);

            return [
                'request_id' => $requestId,
                'status' => $renewal && !$nativeCancel ? 'failed' : ($ready ? 'approved' : 'awaiting_approval'),
                'ready' => $ready,
                'required_roles' => $requiredRoles,
                'approved_roles' => $approvedRoles,
                'token' => $token,
                'expires_at' => $expiresAt?->toIso8601String(),
            ];
        };
        if (!$firstReply) return DB::transaction($record);
        $lockName = InappStandingPolicy::decisionLockName();
        $lock = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false);
        if ((int) ($lock->acquired ?? 0) !== 1) throw new RuntimeException('POP reply approval is busy.');
        try {
            return DB::transaction($record);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
        }
    }

    /** One current proposal per close across both actions. Old clients can only see a decline. */
    public function pendingLoggedReview(int $bugId, int $actorId, string $role, array $campusIds, bool $declinesOnly = false, ?string $checkAnswerProof = null): ?array
    {
        if ($role !== 'super_admin' || $actorId <= 0) throw new RuntimeException('Human reviewer required.');
        $bug = BugReport::find($bugId);
        if (!$bug || $bug->status !== 'closed') return null;
        $closeId = BugReportService::latestLoggedClose($bugId)['id'] ?? null;
        if (!$closeId) return null;
        $cycle = DB::table('pop_operation_requests')->whereIn('operation_id', self::LOGGED_REVIEW_OPERATIONS)
            ->where('parameters->bug_id', $bugId)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('pop_execution_records')
                ->whereColumn('operation_id', 'pop_operation_requests.id')->where('phase', 'dry-run')
                ->where('result', 'succeeded')->where('payload->plan->close_id', (int) $closeId))
            ->where('catalog_version', $this->catalog->version());
        // Retired answer keys cannot authorize a review. Keep their receipts for audit and
        // count collisions only after excluding them, even across multiple key rotations.
        $retired = static fn ($row) => $row->operation_id === InappReportMarkAnsweredStrategy::OPERATION
            && InappReportMarkAnsweredStrategy::retiredRequester((string) $row->actor);
        // One requester drafting the same proposal twice made one proposal. No one can withdraw a draft, so its repeat must not
        // block the review. Two requesters still need reconciling.
        $proposal = static function ($row): string {
            if ($row->operation_id !== InappReportMarkAnsweredStrategy::OPERATION) return (string) $row->id; // a decline posts a reply: stays strict
            $p = json_decode($row->parameters, true, 512, JSON_THROW_ON_ERROR);
            unset($p['request_id']);
            ksort($p);

            return json_encode([$row->operation_id, $row->actor, $p], JSON_THROW_ON_ERROR);
        };
        $requests = (clone $cycle)->where('status', 'awaiting_approval')->lazyById(50)
            ->reject($retired)->unique($proposal)->take(2)->collect();
        if ($requests->isEmpty()) return null;
        $deployed = $this->localDeploymentSha();
        if ($cycle->where('status', 'approved')->whereExists(fn ($q) => $q->selectRaw('1')->from('pop_approval_events')
            ->whereColumn('operation_id', 'pop_operation_requests.id')->where('event_type', 'approved')
            ->where('phase', 'execute')->where('commit_sha', $deployed)
            ->where('token_hash', '<>', '')->where('expires_at', '>', now()))
            ->lazyById(50)->reject($retired)->isNotEmpty()) return null;
        if ($requests->count() !== 1) throw new RuntimeException('Ambiguous logged review.');
        $request = $requests->first();
        if ($declinesOnly && $request->operation_id !== InappReportDeclineLoggedStrategy::OPERATION) return null;
        if ($request->operation_id === InappReportMarkAnsweredStrategy::OPERATION) {
            if (!InappReportMarkAnsweredStrategy::allowsReviewer($bug, $actorId)) return null;
        } elseif ((int) $bug->reporter_user_id === $actorId) return null;
        $entry = $this->catalog->operation($request->operation_id);
        if ($entry['lifecycle'] !== 'active' || $request->actor === 'user:'.$actorId) return null;
        $parameters = json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCampusScope($parameters, $role, $campusIds);
        $this->assertRequestIntegrity($request, $entry, $parameters, null, false);
        $receipt = $this->latest($request, 'dry-run');
        if ($receipt?->result !== 'succeeded') return null;
        $review = json_decode($receipt->payload, true)['plan'] ?? [];
        if ($request->operation_id === InappReportMarkAnsweredStrategy::OPERATION) {
            if (!app(InappReportMarkAnsweredStrategy::class)->matchesReview($bug, $parameters, $review)) return null;
            $body = BugReportComment::whereKey($parameters['answer_comment_id'])->where('bug_report_id', $bugId)
                ->where('is_internal_note', false)->value('body');
            if (!is_string($body) || hash('sha256', $body) !== ($review['answer_sha256'] ?? null)) return null;

            $locking = $checkAnswerProof !== null;
            $expiry = InappReportMarkAnsweredStrategy::requireRequester($request->actor, 'pop_machine', $parameters, lock: $locking);
            if ($locking && (!InappReportMarkAnsweredStrategy::allowsReviewer($bug, $actorId, lock: true)
                || now()->timestamp >= $expiry)) throw new RuntimeException('Answer review authority changed.');
            $proof = InappReportMarkAnsweredStrategy::reviewProof($actorId, $request->id, $deployed, $review['digest'], $checkAnswerProof);
            return ['request_id' => $request->id, 'commit_sha' => $deployed, 'existing_answer' => $body, 'answer_review_proof' => $proof];
        }
        if (!app(InappReportDeclineLoggedStrategy::class)->matchesReview($bug, $parameters, $review)) return null;

        return ['request_id' => $request->id, 'commit_sha' => $deployed, 'public_reply' => $parameters['public_reply']];
    }

    public function approveLoggedReview(int $bugId, array $input, int $actorId, string $role, array $campusIds, bool $declinesOnly = false): array
    {
        $preview = $this->pendingLoggedReview($bugId, $actorId, $role, $campusIds, $declinesOnly);
        if (!$preview || $preview['request_id'] !== $input['request_id'] || $preview['commit_sha'] !== $input['commit_sha']) {
            throw new RuntimeException('Logged review changed.');
        }
        $approval = $this->recordApproval($preview['request_id'], $input['approval_reference'], 'user:'.$actorId, $role,
            $preview['commit_sha'], $actorId, $campusIds, 15, false, $input['answer_review_proof'] ?? null);
        if (!$approval['ready']) throw new RuntimeException('Logged approval incomplete.');

        return ['request_id' => $preview['request_id'], 'status' => $approval['status']];
    }

    /** Read-only phase receipt, never parameters, snapshots, approvers or approval tokens. */
    public function statusForActor(string $requestId, string $role, array $campusIds): array
    {
        $request = $this->request($requestId);
        $p = json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
        if ($request->operation_id === InappReportMarkAnsweredStrategy::OPERATION && $role !== 'super_admin') {
            throw new RuntimeException('POP answer status outside the actor scope.');
        }
        $this->assertCampusScope($p, $role, $campusIds);
        $query = DB::table('pop_execution_records')->where('operation_id', $requestId)
            ->whereIn('phase', ['dry-run', 'execute', 'verify', 'rollback'])->select(['phase', 'result', 'execution_id', 'commit_sha']);
        // created_at has second precision: select the phase consistent with the authoritative request status.
        $phase = match ($request->status) {
            'succeeded', 'verification_failed' => 'verify', 'verifying' => 'execute', 'rolled_back' => 'rollback', default => null,
        };
        if ($phase) $query->where('phase', $phase);
        if ($request->status === 'failed') $query->where('result', 'failed');
        // Equal-second failures follow phase progression; attempt numbers are local to one phase.
        $record = $query->orderByDesc('created_at')->orderByRaw("CASE phase WHEN 'rollback' THEN 4 WHEN 'verify' THEN 3 WHEN 'execute' THEN 2 ELSE 1 END DESC")->orderByDesc('attempt_no')->first();
        return ['request_id' => $requestId, 'operation_id' => $request->operation_id, 'status' => $request->status,
            'phase' => $record?->phase, 'result' => $record?->result, 'execution_id' => $record?->execution_id,
            'commit_sha' => $record?->commit_sha];
    }

    /** Run the authenticated, read-only planning phase for the control plane. */
    /** @param array<int,int> $actorCampusIds */
    public function runDryRun(
        string $requestId,
        string $actor,
        ?int $actorId = null,
        ?string $actorRole = null,
        array $actorCampusIds = [],
        ?array $context = null
    ): array
    {
        return DB::transaction(function () use ($requestId, $actor, $actorId, $actorRole, $actorCampusIds, $context): array {
            $request = DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first();
            if (!$request) {
                throw new RuntimeException('POP request not found; fail closed.');
            }
            $parameters = json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR);
            $this->assertCampusScope($parameters, $actorRole, $actorCampusIds);

            return $this->runDryRunLocked($request, $actor, $actorId, $actorRole, $context, $parameters, microtime(true));
        });
    }

    /** @return array<string,mixed> */
    public function run(
        string $requestId,
        string $phase,
        ?string $token = null,
        ?string $commitSha = null,
        string $actor = 'pop-runner',
        ?int $actorId = null,
        ?string $actorRole = null,
        ?array $context = null
    ): array
    {
        $run = fn () => $this->runPhase($requestId, $phase, $token, $commitSha, $actor, $actorId, $actorRole, $context);
        $request = $this->request($requestId);
        if (!in_array($phase, ['execute', 'verify', 'rollback'], true) || !$this->coCommitsWithRecord((string) $request->strategy_id, $request)) return $run();
        $this->phaseFailure = null;
        $level = DB::transactionLevel();
        $isolation = $this->readCommittedForCoCommit((string) $request->strategy_id);
        try {
        try { return DB::transaction(function () use ($requestId, $phase, $run): array {
            $this->phaseFailure = null; // each retry starts clean: a refusal before the phase begins is never a failed receipt
            DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first();
            if ($phase === 'verify' && DB::table('pop_execution_records')->where('operation_id', $requestId)->where('phase', 'rollback')->exists()) throw new RuntimeException('POP verification is blocked after rollback begins.');
            $result = $run();
            $this->phaseFailure = null; // the phase returned: a failure of the commit itself is not answered with a failed receipt

            return $result;
        }, 3); } catch (Throwable $escaped) {
            // #5236 P1: that transaction is rolled back whole; only now is the failed receipt written, in its own transaction.
            // #5236 review P2: after a true deadlock MySQL has dropped the transaction with its savepoints, so a nested ROLLBACK TO
            // SAVEPOINT throws in place of PopPhaseAborted and leaves Laravel's transaction level raised. Whatever escapes once the
            // phase began ends the same way; a refusal thrown before the phase began (no writer set) is passed on unchanged.
            $record = $escaped instanceof PopPhaseAborted ? $escaped->recordFailure : $this->phaseFailure;
            if ($record === null) throw $escaped;
            if (DB::transactionLevel() > $level) DB::rollBack($level);
            return DB::transaction(function () use ($requestId, $record): array { DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first(); return $record(); });
        }
        } finally {
            if ($isolation !== null) DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        }
    }

    /**
     * #4458 Codex P1 / #5739: co-committing repairs (coCommitsWithRecord(); the re-key is not one) lock their rows inside
     * run()'s outer transaction, then read, and most of them also make plain reads a decision depends on. Under REPEATABLE
     * READ the snapshot is taken before those locks (runPhase() reads first), so a write committed while they waited stays
     * invisible to the checks. READ COMMITTED (session-wide, so every retry gets it) keeps each read current. Left at the
     * session's level: the two whose every check is a locking read (those already read the latest rows and keep their gap
     * locks under REPEATABLE READ). Returns the session's own level, read back before the switch, to restore after; null when
     * nothing was switched (not one of these, already inside a transaction, or not MySQL/MariaDB).
     */
    private function readCommittedForCoCommit(string $strategy): ?string
    {
        if (!$this->readsCommitted($strategy) || DB::transactionLevel() !== 0 || !in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) return null;
        try {
            $level = DB::selectOne('SELECT @@SESSION.transaction_isolation AS level')->level;
        } catch (\Illuminate\Database\QueryException) { // MariaDB before 11.1 knows only the old name
            $level = DB::selectOne('SELECT @@SESSION.tx_isolation AS level')->level;
        }
        $level = str_replace('-', ' ', strtoupper((string) $level));
        if (!in_array($level, ['READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE'], true)) {
            throw new RuntimeException('POP could not read the session isolation level; fail closed.');
        }
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        return $level;
    }

    /** Which strategies readCommittedForCoCommit() switches; see there. */
    private function readsCommitted(string $strategy): bool
    {
        return $this->coCommitsWithRecord($strategy) && !in_array($strategy, [
            Strategies\HistoricalOrphanInvoiceCloseoutStrategy::class, Strategies\SettledPackageRetirementStrategy::class,
        ], true);
    }

    private function runPhase(string $requestId, string $phase, ?string $token = null, ?string $commitSha = null, string $actor = 'pop-runner', ?int $actorId = null, ?string $actorRole = null, ?array $context = null): array
    {
        $request = $this->request($requestId);
        if (!in_array($phase, ['dry-run', 'execute', 'verify', 'rollback'], true)) {
            throw new RuntimeException('POP phase is invalid; fail closed.');
        }
        $this->assertActor($actor);
        $startedAt = microtime(true);

        if ($phase === 'dry-run') {
            return DB::transaction(function () use ($requestId, $actor, $actorId, $actorRole, $context, $startedAt): array {
                $locked = DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first();
                if (!$locked) {
                    throw new RuntimeException('POP request not found; fail closed.');
                }
                $parameters = json_decode((string) $locked->parameters, true, 512, JSON_THROW_ON_ERROR);

                return $this->runDryRunLocked($locked, $actor, $actorId, $actorRole, $context, $parameters, $startedAt);
            });
        }
        $entry = $this->catalog->operation((string) $request->operation_id);
        if ((int) $request->catalog_version !== $this->catalog->version()) {
            throw new RuntimeException('POP request catalog version is stale; fail closed.');
        }
        $parameters = json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR);
        $this->assertRequestIntegrity($request, $entry, $parameters, $context, false);
        if ($this->isReviewedFinancialCase($entry)) {
            $hasExecuted = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'execute')->where('result', 'succeeded')->exists();
            if ($hasExecuted && in_array($phase, ['verify', 'rollback'], true)) {
                $this->assertPriorReviewedFinancialCaseApproval($request, $parameters, $entry);
            } else {
                foreach ($this->approvals($request)->get() as $event) {
                    $this->reviewedFinancialCaseTuple($entry, $parameters, (string) $request->idempotency_key,
                        (string) $request->actor, (string) $event->approval_reference, (string) $event->approver,
                        $event->approver_id === null ? null : (int) $event->approver_id);
                }
            }
        }
        if ((string) $entry['lifecycle'] !== 'active') {
            throw new RuntimeException('POP operation is not active; Founder activation is required.');
        }
        if (!$token || !$commitSha) {
            throw new RuntimeException('POP approval token is missing; fail closed.');
        }
        $approval = $this->validApproval($request, $token, $commitSha, $phase);
        if (!$approval) {
            throw new RuntimeException('POP approval token is missing, expired, or not bound to this request.');
        }
        // Retained writes need an execute receipt; failed atomic attempts have no committed write to undo.
        if ($this->atomicFinancialRepair((string) $request->strategy_id) && DB::table('pop_execution_records')->where('operation_id', $request->id)->whereIn('phase', ['repair-proof', 'reversal-proof', 'pending-return-proof'])->where('result', 'succeeded')->exists()) {
            if (in_array($phase, ['verify', 'rollback'], true) && $this->financialRecoveryPhase($request) === 'execute-recovery') throw new RuntimeException('POP recovery requires its successful execute receipt first.');
        }
        $existing = $this->existing($request, $phase);
        if ($existing) {
            return $existing;
        }
        $plan = $this->safePlan($entry, $parameters, (string) $request->id);
        // After a successful execute, later drift (new work arriving) must not make the repair unverifiable or un-rollbackable.
        $executed = in_array($phase, ['verify', 'rollback'], true) && (DB::table('pop_execution_records')
            ->where('operation_id', $request->id)->where('phase', 'execute')->where('result', 'succeeded')->exists()
            || ($phase === 'rollback' && $this->hasRekeyJournal($request)));
        if (!(bool) ($plan['ok'] ?? false) && !$executed) {
            return $this->record($request, $entry, $parameters, $phase, [
                'ok' => false,
                'errors' => $plan['errors'] ?? ['precondition_failed'],
                'plan' => $plan,
            ], $actor, $approval, $commitSha, $this->durationMs($startedAt), 'precondition_failed');
        }

        $failed = fn (): array => $this->record($request, $entry, $parameters, $phase, [
            'ok' => false,
            'errors' => ['execution_failed'],
        ], $actor, $approval, $commitSha, $this->durationMs($startedAt), 'execution_failed');
        // #5236: Laravel skips savepoint rollback on nested lock timeouts. Let run() roll back the
        // entire phase before it writes a failure record, including for in-app support actions.
        $this->phaseFailure = (string) $entry['strategy_class'] === \App\Operations\Strategies\CourseContractChainRebalanceStrategy::class
            || in_array($entry['strategy_class'], self::SUPPORT_ACTIONS, true)
            || (string) $entry['strategy_class'] === Strategies\HistoricalOrphanInvoiceCloseoutStrategy::class
            || (string) $entry['strategy_class'] === Strategies\SettledPackageRetirementStrategy::class
            || (string) $entry['strategy_class'] === Strategies\SettledReceiptCorrectionStrategy::class
            || $this->dbOnlyExactRepair((string) $entry['strategy_class'])
            || $this->isNativePastScheduledRecovery($request) ? $failed : null;
        try {
            if ($phase === 'execute') {
                $strategy = app((string) $entry['strategy_class']);

                $executeAndRecord = fn () => $this->record(
                    $request,
                    $entry,
                    $parameters,
                    'execute',
                    $strategy->execute($plan, ['actor' => $actor, 'operation_id' => $request->id]),
                    $actor,
                    $approval,
                    $commitSha,
                    $this->durationMs($startedAt)
                );
                // A reclosed suggestion reuses an earlier comment, so its new state must have its own execution receipt.
                $reusesSupportReply = $strategy instanceof Strategies\InappReportResolveAfterDeployStrategy
                    && ($plan['answered_suggestion'] ?? null) !== null;
                if ($reusesSupportReply) {
                    return DB::transaction(function () use ($executeAndRecord): array {
                        try {
                            return $executeAndRecord();
                        } catch (Throwable $error) {
                            // Also roll back the savepoint on lock timeout. Laravel skips it for a raw nested concurrency error (#5236).
                            throw new RuntimeException('Reviewed suggestion closeout aborted', 0, $error);
                        }
                    });
                }
                return $this->coCommitsWithRecord($strategy, $request)
                    ? DB::transaction($executeAndRecord, 3)
                    : $executeAndRecord();
            }
            $execution = $this->latest($request, 'execute');
            if (!$execution && !($phase === 'rollback' && $this->hasRekeyJournal($request))) {
                throw new RuntimeException('POP cannot verify or rollback without an execution record.');
            }
            $payload = $execution ? json_decode((string) $execution->payload, true, 512, JSON_THROW_ON_ERROR) : [];
            if ($phase === 'rollback' && $this->hasRekeyJournal($request)) $payload['snapshot'] = ['rows' => []];
            $strategy = app((string) $entry['strategy_class']);
            $complete = fn () => $this->record($request, $entry, $parameters, $phase,
                $phase === 'verify' ? $strategy->verify($plan, $payload) : $strategy->rollback($payload['snapshot'] ?? [], ['actor' => $actor, 'operation_id' => $request->id]),
                $actor, $approval, $commitSha, $this->durationMs($startedAt));
            return $this->coCommitsWithRecord($strategy, $request)
                ? DB::transaction($complete, 3) : $complete();
        } catch (Throwable $error) {
            // #4458 review: a nested deadlock is not retried by the strategy's own transaction; let run()'s outer one retry it.
            if ($this->phaseFailure !== null && $this->dbOnlyExactRepair((string) $entry['strategy_class']) && \App\Support\DeadlockRetry::causedBy($error)) throw $error;
            if ($this->phaseFailure !== null) throw new PopPhaseAborted($failed);
            return $failed();
        }
    }

    /** Strategies whose writes must commit in the same transaction as their POP execution record (no committed repair without its snapshot). */
    private function coCommitsWithRecord(object|string $strategy, ?object $request = null): bool
    {
        if ($this->isRekeyStrategy($strategy)) return false;

        return $this->atomicFinancialRepair($strategy) || $this->dbOnlyExactRepair($strategy)
            || ($request !== null && $this->isNativePastScheduledRecovery($request))
            || in_array(is_object($strategy) ? get_class($strategy) : $strategy,
                [\App\Operations\Strategies\CourseContractChainRebalanceStrategy::class, ...self::SUPPORT_ACTIONS], true);
    }

    /**
     * #4458: exact repairs that only write this database (no LINE / HTTP / file). Their data change commits together with its
     * execute receipt (rollback snapshot) or not at all; any failure rolls the phase back whole and records the failure on its own.
     * Not listed: the atomicFinancialRepair() set (own recovery rules), the re-key (per-row journal, READ COMMITTED) and the retired Muzha schedule.
     */
    private function dbOnlyExactRepair(object|string $strategy): bool
    {
        return in_array(is_object($strategy) ? get_class($strategy) : $strategy, [
            Strategies\UnpaidHiddenClosuresStrategy::class, Strategies\MuzhaChenBillingCatchupStrategy::class,
            Strategies\UnbilledBacklogCatchupStrategy::class, Strategies\PastScheduledSessionsCancelStrategy::class,
            Strategies\Invoice1997StaleValuesStrategy::class, Strategies\Td076CollisionKeepersStrategy::class,
            Strategies\Td076HistoryPinsStrategy::class, Strategies\PackageLedgerNetRepairStrategy::class,
            Strategies\ContractChargeCorrectionStrategy::class, Strategies\UnusedLessonsContractCloseoutStrategy::class,
            Strategies\SharedPoolTrimStrategy::class, Strategies\DuplicateHistoryPinRepairStrategy::class,
            Strategies\TaughtLessonSignInRepairStrategy::class, Strategies\ForwardExtraCancelStrategy::class,
            Strategies\ForwardOverdeductReassignStrategy::class, Strategies\DuplicateAttendedCancelStrategy::class,
            Strategies\BackfilledPastLessonsRemovalStrategy::class,
            Strategies\ExactLessonContractReassignStrategy::class,
            Strategies\ExactPackageSubjectCorrectionStrategy::class,
            Strategies\ExactPackageReassign2219Strategy::class,
        ], true);
    }

    private function isRekeyStrategy(object|string $strategy): bool
    {
        return (is_object($strategy) ? get_class($strategy) : $strategy) === \App\Operations\Strategies\BillingPeriodRekeyStrategy::class;
    }

    private function hasRekeyJournal(object $request): bool
    {
        return $this->isRekeyStrategy((string) $request->strategy_id)
            && DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'rekey-row')->exists();
    }

    private function atomicFinancialRepair(object|string $strategy): bool
    {
        return in_array(is_object($strategy) ? get_class($strategy) : $strategy, ['App\\Operations\\Strategies\\UnpaidInvoiceChargeAlignmentStrategy', Strategies\PaidInvoiceChargeAlignmentStrategy::class, Strategies\HistoricalOrphanInvoiceCloseoutStrategy::class, Strategies\SettledPackageRetirementStrategy::class, Strategies\SettledReceiptCorrectionStrategy::class, 'App\\Operations\\Strategies\\PaymentReversalRestatementStrategy', 'App\\Operations\\Strategies\\PaymentReportPendingReturnStrategy', 'App\\Operations\\Strategies\\InvoiceHeaderItemRepairStrategy', 'App\\Operations\\Strategies\\LegacyVoidLinkStrategy', 'App\\Operations\\Strategies\\BillingPeriodRekeyStrategy'], true);
    }

    /** New exact case only; the shared strategy must not enable legacy-case recovery. */
    private function isNativePastScheduledRecovery(object $request): bool
    {
        $id = 'cancel-past-scheduled-course3380-20261118';
        if (($request->operation_id ?? null) !== $id
            || ($request->strategy_id ?? null) !== Strategies\PastScheduledSessionsCancelStrategy::class) return false;
        $entry = $this->catalog->operation($id);
        return $this->isExactPastScheduledCancel($entry)
            && ($entry['blast_radius'] ?? null) === 'seven_exact_class_sessions_status_only'
            && $this->approvalRoles($entry) === ['super_admin']
            && json_decode((string) ($request->parameters ?? ''), true, 512, JSON_THROW_ON_ERROR) === ['decision_reference' => $id];
    }

    private function nativeSnapshotRecovery(object $request): bool
    {
        return $this->atomicFinancialRepair((string) $request->strategy_id) || $this->isNativePastScheduledRecovery($request);
    }

    private function assertNativeCancelSnapshot(object $request): void
    {
        $record = DB::table('pop_execution_records')->where('operation_id', $request->id)
            ->where('phase', 'execute')->where('result', 'succeeded')->where('actor', 'pop-pi-local')->first();
        $snapshot = $record ? json_decode((string) $record->snapshot, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($snapshot) || !Strategies\PastScheduledSessionsCancelStrategy::hasNativeRecoverySnapshot($snapshot)) {
            throw new RuntimeException('POP session rollback requires its original successful execute snapshot.');
        }
    }

    /**
     * Execute the next already-approved request on the production host.
     *
     * The raw approval token is reconstructed only inside the Pi process from
     * its database hash and local APP_KEY; it is never returned or logged.
     */
    public function runApprovedLocally(?string $requestId = null, string $phase = 'execute'): array
    {
        if (!in_array($phase, ['execute', 'verify', 'rollback'], true) || ($phase !== 'execute' && $requestId === null)) throw new RuntimeException('POP recovery requires one explicit request and valid phase.');
        $lockName = PopLockName::for('alltrue:pop:executor');
        $lock = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            return ['ok' => true, 'status' => 'busy', 'processed' => 0];
        }

        try {
            return $this->claimApprovedLocally($requestId, $phase);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
        }
    }

    private function claimApprovedLocally(?string $requestId, string $phase): array
    {
        if ($requestId === null) {
            $pending = DB::table('pop_operation_requests')->where('status', 'approved');
            if (!$pending->exists()) {
                return ['ok' => true, 'status' => 'idle', 'processed' => 0];
            }
            $deployedSha = $this->localDeploymentSha();
            // Old-version or expired approvals remain immutable evidence, but
            // must not prevent a fresh approved request from reaching its lock.
            $candidate = $pending->whereExists(function ($query) use ($deployedSha): void {
                $query->select(DB::raw(1))->from('pop_approval_events')
                    ->whereColumn('operation_id', 'pop_operation_requests.id')
                    ->where('event_type', 'approved')
                    ->where('commit_sha', $deployedSha)
                    ->whereNotNull('token_hash')->where('token_hash', '<>', '')
                    ->where('expires_at', '>', now());
            })->oldest('created_at')->first();
        } else {
            $candidate = $this->request($requestId);
        }
        if (!$candidate) {
            return ['ok' => true, 'status' => 'idle', 'processed' => 0];
        }

        $lockName = PopLockName::for('alltrue:pop:' . (string) $candidate->id);
        $lock = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false);
        if ((int) ($lock->acquired ?? 0) !== 1) {
            return ['ok' => true, 'status' => 'busy', 'request_id' => (string) $candidate->id];
        }

        try {
            $request = $this->request((string) $candidate->id);
            $retry = $requestId !== null && $this->retryableFinancialExecute($request);
            $records = DB::table('pop_execution_records')->where('operation_id', $request->id);
            $recover = $requestId !== null && $this->nativeSnapshotRecovery($request)
                && ((clone $records)->where('phase', 'execute')->where('result', 'succeeded')->exists() || ($phase === 'rollback' && $this->hasRekeyJournal($request)))
                && !(clone $records)->where('phase', 'rollback')->when($phase === 'rollback', fn ($q) => $q->where('result', 'rolled_back'))->exists();
            if ($phase === 'execute' ? ((string) $request->status !== 'approved' && !$retry) : !$recover) {
                return ['ok' => true, 'status' => 'skipped', 'request_id' => (string) $request->id];
            }
            $approval = $this->localApproval($request, $phase);
            $commitSha = (string) $approval->commit_sha;
            $this->assertLocalDeployment($commitSha);
            $token = $this->reconstructToken($request, $approval, $commitSha);
            // Only this exact signed Owner rollback intent is consumed by the ordinary Pi scheduler.
            if ($phase === 'execute' && $this->isNativePastScheduledRecovery($request) && str_starts_with((string) $approval->phase, 'rollback')) $phase = 'rollback';
            if ($phase !== 'execute') return $this->localSummary($request, $this->run((string) $request->id, $phase, $token, $commitSha, 'pop-pi-local'));
            $execute = $this->run((string) $request->id, 'execute', $token, $commitSha, 'pop-pi-local');
            if (($execute['result'] ?? null) !== 'succeeded') {
                return $this->localSummary($request, $execute);
            }
            $verify = $this->run((string) $request->id, 'verify', $token, $commitSha, 'pop-pi-local');

            return $this->localSummary($request, $verify, $execute);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
        }
    }

    /** Explicit Pi-local retries only; the ordinary scheduler never requeues failed requests. */
    private function retryableFinancialExecute(object $request): bool
    {
        if (in_array((string) $request->status, ['failed', 'approved', 'awaiting_approval'], true) && $this->isNativePastScheduledRecovery($request)) {
            $records = DB::table('pop_execution_records')->where('operation_id', $request->id);
            return (clone $records)->where('phase', 'execute')->where('result', 'failed')->where('payload->failure_reason', 'execution_failed')->exists()
                && !(clone $records)->where('phase', 'execute')->where('result', 'succeeded')->exists()
                && !(clone $records)->where('phase', 'rollback')->exists();
        }
        if ((string) $request->status !== 'failed' || !$this->atomicFinancialRepair((string) $request->strategy_id)) return false;
        $executions = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'execute');
        return ((clone $executions)->where('result', 'failed')->where('payload->failure_reason', 'execution_failed')->exists()
                || DB::table('pop_execution_records')->where('operation_id', $request->id)->whereIn('phase', ['repair-proof', 'reversal-proof', 'pending-return-proof'])->where('result', 'succeeded')->exists())
            && !(clone $executions)->where('result', 'succeeded')->exists()
            && !DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'rollback')->exists();
    }

    /** @param array<string,mixed> $parameters */
    public static function canonicalParameters(array $parameters): array
    {
        ksort($parameters);
        foreach ($parameters as $key => $value) {
            if (is_array($value)) {
                $parameters[$key] = self::canonicalParameters($value);
            }
        }

        return $parameters;
    }

    private function request(string $id): object
    {
        $request = DB::table('pop_operation_requests')->where('id', $id)->first();
        if (!$request) {
            throw new RuntimeException('POP request not found; fail closed.');
        }

        return $request;
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $parameters */
    private function assertParameterContract(array $entry, array $parameters): void
    {
        $keys = array_values(array_map('strval', (array) $entry['parameter_keys']));
        $actual = array_map('strval', array_keys($parameters));
        if (array_diff($actual, $keys) !== [] || array_diff($keys, $actual) !== []) {
            throw new RuntimeException('POP parameters do not exactly match the catalog contract.');
        }
    }

    /** @param array<string,mixed> $parameters @param array<int,int> $campusIds */
    private function assertCampusScope(array $parameters, ?string $role, array $campusIds): void
    {
        if ($role === null) {
            throw new RuntimeException('POP actor role is required; fail closed.');
        }
        if ($role === 'super_admin') {
            return;
        }
        $campusId = (int) ($parameters['campus_id'] ?? 0);
        if ($campusId <= 0 || !in_array($campusId, array_map('intval', $campusIds), true)) {
            throw new RuntimeException('POP campus is outside the actor scope.');
        }
    }

    private function assertActor(string $actor): void
    {
        if (!preg_match(self::ACTOR_PATTERN, $actor)) {
            throw new RuntimeException('POP actor reference is invalid; fail closed.');
        }
    }

    private function assertIdempotencyKey(string $key): void
    {
        if (!preg_match(self::ACTOR_PATTERN, $key)) {
            throw new RuntimeException('POP idempotency key is invalid; fail closed.');
        }
    }

    private function assertReference(string $reference): void
    {
        if (!preg_match(self::REFERENCE_PATTERN, $reference)) {
            throw new RuntimeException('POP approval reference is invalid; fail closed.');
        }
    }

    /**
     * A requester withdraws its own proposal before anyone has approved it. The row and its receipts stay for audit.
     * @return array{id: string, status: string}
     */
    public function withdrawOwnRequest(string $requestId, string $actor, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($requestId, $actor, $actorId): array {
            $request = DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first();
            // A foreign or unknown id gets the same answer: never confirm that another requester's request exists.
            if (!$request || (string) $request->actor !== $actor) throw new RuntimeException('POP request outside the actor scope.');
            if (!in_array((string) $request->status, ['draft', 'awaiting_approval'], true)) {
                throw new RuntimeException('POP request already decided; it cannot be withdrawn.');
            }
            DB::table('pop_operation_requests')->where('id', $requestId)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->audit($request, 'withdraw', 'success', json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR), $actorId, 'pop_machine');

            return ['id' => $requestId, 'status' => 'cancelled'];
        });
    }

    private function assertCommitSha(string $commitSha): void
    {
        if (!preg_match(self::COMMIT_SHA_PATTERN, $commitSha)) {
            throw new RuntimeException('POP commit SHA must be an exact 40-hex commit; fail closed.');
        }
    }

    private function assertIdempotencyMatch(object $existing, string $operationId, string $hash, ?string $contextHash, string $actor): void
    {
        if ($operationId === InappReportMarkAnsweredStrategy::OPERATION && $existing->actor !== $actor) {
            throw new RuntimeException('POP answer request outside the actor scope.');
        }
        if ((string) $existing->parameters_hash !== $hash || (string) $existing->operation_id !== $operationId) {
            throw new RuntimeException('POP idempotency key is already bound to different parameters.');
        }
        if ((string) ($existing->context_hash ?? '') !== (string) ($contextHash ?? '')) {
            throw new RuntimeException('POP idempotency key is already bound to different context.');
        }
    }

    /** @param array<string,mixed> $parameters @param array<string,mixed> $entry */
    private function assertRequestIntegrity(object $request, array $entry, array $parameters, ?array $context, bool $validateContext = true): string
    {
        if ((string) ($entry['id'] ?? '') !== (string) $request->operation_id) {
            throw new RuntimeException('POP request operation identity drifted; fail closed.');
        }
        if ((string) ($entry['strategy_class'] ?? '') !== (string) $request->strategy_id) {
            throw new RuntimeException('POP request strategy identity drifted; fail closed.');
        }
        $normalized = self::canonicalParameters($parameters);
        $parametersHash = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
        if (!hash_equals((string) $request->parameters_hash, $parametersHash)) {
            throw new RuntimeException('POP request parameters hash drifted; fail closed.');
        }
        if ($this->isReviewedMonthly($entry)) {
            $this->monthlyEligibility($entry, $parametersHash, (string) $request->idempotency_key, (string) $request->actor);
        }
        $storedContextHash = (string) ($request->context_hash ?? '');
        if ($validateContext) {
            $contextHash = $this->contextHash($context);
            if ($storedContextHash !== (string) ($contextHash ?? '')) {
                throw new RuntimeException('POP retry context does not match request; fail closed.');
            }
        }
        $fingerprint = hash('sha256', json_encode([
            'operation_id' => (string) $request->operation_id,
            'strategy_id' => (string) $request->strategy_id,
            'catalog_version' => (int) $request->catalog_version,
            'parameters_hash' => (string) $request->parameters_hash,
            'context_hash' => $storedContextHash !== '' ? $storedContextHash : null,
        ], JSON_THROW_ON_ERROR));
        $priorFingerprints = DB::table('pop_execution_records')
            ->where('operation_id', $request->id)
            ->where('phase', 'dry-run')
            ->whereNotNull('request_fingerprint')
            ->pluck('request_fingerprint');
        foreach ($priorFingerprints as $priorFingerprint) {
            if (!hash_equals((string) $priorFingerprint, $fingerprint)) {
                throw new RuntimeException('POP retry request fingerprint drifted; fail closed.');
            }
        }

        return $fingerprint;
    }

    /** @param array<string,mixed> $context */
    private function contextHash(?array $context): ?string
    {
        if ($context === null) {
            return null;
        }
        if (array_key_exists('production_sha', $context)
            && (!is_string($context['production_sha']) || !preg_match(self::COMMIT_SHA_PATTERN, $context['production_sha']))) {
            throw new RuntimeException('POP production context SHA is invalid; fail closed.');
        }

        return hash('sha256', json_encode(self::canonicalParameters($context), JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $entry @return array<int,string> */
    private function approvalRoles(array $entry): array
    {
        $policy = $this->catalog->approvalPolicy($entry);
        $roles = $this->catalog->requiredApprovalRoles($entry);
        if ($policy === 'critical-dual-approval'
            && in_array('director', $roles, true)
            && in_array('super_admin', $roles, true)
        ) {
            return $roles;
        }

        if ($this->isReviewedMonthly($entry)
            && $policy === 'founder-exact-monthly-manifest'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\MonthlyAccountingCorrectionStrategy::class
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'single_student_contract'
            && ($entry['reversible'] ?? null) === false
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isReviewedFinancialCase($entry)) return $roles;

        $isFounderScopedRepair = $policy === 'founder-explicit-single-repair'
            && ($entry['id'] ?? null) === 'course-contract-repair'
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['blast_radius'] ?? null) === 'single_student_contract'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && $roles === ['super_admin'];
        if ($isFounderScopedRepair) {
            return $roles;
        }

        // #5124: one student's contract chain. Founder approval per request (founder-go reference, one super_admin, requester
        // and approver differ); never a standing or automatic approval. Any other catalog shape fails closed below.
        if ($policy === 'founder-explicit-chain-rebalance'
            && ($entry['id'] ?? null) === \App\Operations\Strategies\CourseContractChainRebalanceStrategy::OPERATION
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\CourseContractChainRebalanceStrategy::class
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'single_student_subject_contract_chain'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($policy === 'founder-exact-muzha-schedule'
            && ($entry['id'] ?? null) === 'muzha-fixed-schedule-20261001'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\MuzhaFixedScheduleStrategy::class
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'four_exact_student_classes'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($policy === 'founder-exact-unpaid-hidden-closures'
            && ($entry['id'] ?? null) === 'unpaid-hidden-closures-20261005'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\UnpaidHiddenClosuresStrategy::class
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'exact_manifest_student_classes_closed_reason_only'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($policy === 'founder-exact-muzha-chen-billing-catchup'
            && ($entry['id'] ?? null) === 'muzha-chen-billing-catchup-20261005'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\MuzhaChenBillingCatchupStrategy::class
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'one_new_contract_three_invoices_and_one_void_invoice'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactSharedPoolTrim($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'campus_scoped_unreferenced_future_scheduled_rows_deleted_or_restored'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactBackfilledPastLessonsRemoval($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'systemwide_untouched_backfilled_past_lessons_deleted_open_course_counters_recomputed'
            // No production rollback adapter (nativeSnapshotRecovery() does not cover it): undo is a new reviewed operation.
            && ($entry['reversible'] ?? null) === false
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? null) === false
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactForwardExtraCancel($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'campus_scoped_unmarked_forward_generated_scheduled_rows_cancelled'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactDuplicateHistoryPinRepair($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'campus_scoped_duplicate_history_pin_schedule_rows_deleted'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactTaughtLessonSignInRepair($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'campus_scoped_taught_lesson_sign_ins_created'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactDuplicateAttendedCancel($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'campus_scoped_duplicate_attended_lessons_cancelled_and_duplicate_packages_closed'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactForwardOverdeductReassign($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'campus_scoped_taught_forward_generated_rows_moved_to_later_contract'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if (($this->isExactUnbilledBacklogCatchup($entry) || $this->isExactBillingPeriodRekey($entry))
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === (['unbilled-backlog-catchup-20261006' => 'new_contract_invoice_item_per_uncovered_contract_month',
                'billing-period-rekey-20261107' => 'invoice_billing_period_and_note_tag_only'][$entry['id'] ?? ''] ?? null)
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactInvoice1997StaleValues($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'one_invoice_item_one_snapshot_one_course_charge'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactInvoiceHeaderItemRepair($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'three_exact_invoice_totals_and_items'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactLegacyVoidLink($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'two_exact_legacy_void_rows'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactContractChargeCorrection($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'exact_manifest_student_class_charge_only'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactUnusedLessonsCloseout($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'exact_manifest_one_course_lessons_count_charge_invoice'
            // No production rollback adapter (not a native-recovery or co-commit strategy): undo is a new reviewed operation.
            && ($entry['reversible'] ?? null) === false
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? null) === false
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactLessonReassign48562($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'exact_manifest_two_courses_lesson_reassign_schedule_align'
            // No production rollback adapter (not a native-recovery or co-commit strategy): undo is a new reviewed operation.
            && ($entry['reversible'] ?? null) === false
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? null) === false
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactPackageReassign2219($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'exact_manifest_student2219_package_reassign_and_invoice'
            // No production rollback adapter (not a native-recovery or co-commit strategy): undo is a new reviewed operation.
            && ($entry['reversible'] ?? null) === false
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? null) === false
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactPackageLedgerNetRepair($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['blast_radius'] ?? null) === 'exact_manifest_package_ledger_rows_insert_only'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactPastScheduledCancel($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && in_array($entry['blast_radius'] ?? null, ['three_exact_class_sessions_status_only', 'seven_exact_class_sessions_status_only'], true)
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if ($this->isExactTd076Repair($entry)
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['risk'] ?? null) === 'critical'
            && ($entry['reversible'] ?? false) === true
            && ($entry['snapshot_required'] ?? false) === true
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['rollback_supported'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        if (($entry['id'] ?? null) === InappReportMarkAnsweredStrategy::OPERATION
            && ($entry['strategy_class'] ?? null) === InappReportMarkAnsweredStrategy::class
            && $policy === 'founder-explicit-inapp-mark-answered'
            && ($entry['founder_approval_required'] ?? false) === true
            && ($entry['reversible'] ?? null) === false
            && ($entry['transaction_required'] ?? false) === true
            && ($entry['verification_required'] ?? false) === true
            && ($entry['approval_required'] ?? false) === true
            && ($entry['execution_authority'] ?? null) === 'pop-pi-local'
            && $roles === ['super_admin']) {
            return $roles;
        }

        // ADR-POP-015: super_admin is the fallback quorum; InappStandingPolicy may approve instead (quorumRoles).
        if (InappStandingPolicy::governs($entry) && $policy === InappStandingPolicy::ID && $roles === ['super_admin']) {
            return $roles;
        }

        throw new RuntimeException('POP approval policy is not supported by this execution slice; fail closed.');
    }

    /**
     * approver_role=policy counts only for governed operations with every ADR-POP-015 kill switch open; a tripped
     * switch cancels the unexecuted request (policy_revoked event). @param \Illuminate\Support\Collection<int,object> $approvals
     */
    private function quorumRoles(array $entry, \Illuminate\Support\Collection $approvals, string $requestId): array
    {
        if (!$approvals->contains(fn (object $row): bool => (string) $row->approver_role === 'policy')) {
            return $this->approvalRoles($entry);
        }
        try {
            if (!InappStandingPolicy::governs($entry)) throw new RuntimeException('POP standing-policy approval is not valid here.');
            InappStandingPolicy::assertKillSwitchesOpen($requestId);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($requestId, $approvals): void {
                if (DB::table('pop_operation_requests')->where('id', $requestId)->where('status', 'approved')
                    ->update(['status' => 'cancelled', 'updated_at' => now()]) === 1) {
                    $event = (array) $approvals->first(fn (object $row): bool => (string) $row->approver_role === 'policy');
                    DB::table('pop_approval_events')->insert(array_merge(array_diff_key($event, ['id' => 1]),
                        ['event_type' => 'policy_revoked', 'token_hash' => null, 'expires_at' => now(), 'created_at' => now()]));
                }
            });
            throw $exception;
        }

        return ['policy'];
    }

    /**
     * Founder 2026-10-28 A: internal append-only repairs whose workflow approves without the click after a
     * matching dry-run (scripts/governance/pop_auto_approve.py APPEND_ONLY). Operation id => workflow stem.
     */
    private const STANDING_A_AUTO = [
        'td076-r2-history-pins-20261006' => 'pop-td076-occurrence-repairs',
    ];

    /** @param array<string,mixed> $entry */
    private function assertFounderApprovalReference(array $entry, string $reference): void
    {
        if (str_starts_with(strtolower($reference), 'standing-a-auto-')) {
            $stem = self::STANDING_A_AUTO[(string) ($entry['id'] ?? '')] ?? null;
            if ($stem === null || !preg_match('/^standing-a-auto-' . preg_quote($stem, '/') . '-[0-9a-f]{12}$/D', $reference)) {
                throw new RuntimeException('Standing-A automatic approval is limited to the reviewed append-only operations; fail closed.');
            }

            return;
        }
        if (($entry['founder_approval_required'] ?? false) !== true) {
            return;
        }
        if (!str_starts_with(strtolower($reference), 'founder-go-')) {
            throw new RuntimeException('Founder-scoped POP approval requires a founder-go reference; fail closed.');
        }
    }

    /**
     * A reviewed financial approval is usable only when a protected, expiring
     * Founder decision manifest binds the operation, immutable request, requester,
     * approver and exact approval reference. The checked-in policy stays empty.
     * @param array<string,mixed> $entry @param array<string,mixed> $parameters
     */
    private function reviewedFinancialCaseTuple(array $entry, array $parameters, string $key, string $requester,
        ?string $reference, ?string $approver, ?int $approverId, ?int $ttlMinutes = null): array
    {
        $configuredPath = config('pop.reviewed_financial_cases_path');
        $path = $this->financialCaseAuthorizationPath
            ?? (is_string($configuredPath) && $configuredPath !== '' ? $configuredPath : storage_path('app/private/pop/reviewed-financial-cases.json'));
        $policy = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $cases = is_array($policy) ? ($policy['eligible_cases'] ?? null) : null;
        if (($policy['version'] ?? null) !== 1 || !is_array($cases) || !array_is_list($cases) || count($cases) !== 1) {
            throw new RuntimeException('Reviewed financial operation has no exact active Founder authorization.');
        }
        $case = $cases[0];
        $fields = ['operation_id', 'parameters_sha256', 'idempotency_sha256', 'requester_sha256', 'approver_sha256', 'approval_reference', 'valid_until'];
        if (!is_array($case) || array_diff(array_keys($case), $fields) !== [] || array_diff($fields, array_keys($case)) !== []) {
            throw new RuntimeException('Reviewed financial Founder authorization tuple is malformed.');
        }
        foreach (['parameters_sha256', 'idempotency_sha256', 'requester_sha256', 'approver_sha256'] as $field) {
            if (!is_string($case[$field]) || !preg_match('/^[0-9a-f]{64}$/', $case[$field])) {
                throw new RuntimeException('Reviewed financial Founder authorization digest is malformed.');
            }
        }
        try { $expiry = is_string($case['valid_until']) ? Carbon::parse($case['valid_until']) : null; }
        catch (Throwable) { throw new RuntimeException('Reviewed financial Founder authorization expiry is malformed.'); }
        $parametersHash = hash('sha256', json_encode(self::canonicalParameters($parameters), JSON_THROW_ON_ERROR));
        $requesterHash = hash('sha256', $requester);
        if (($case['operation_id'] ?? null) !== ($entry['id'] ?? null)) throw new RuntimeException('Reviewed financial authorization operation mismatch.');
        if (!hash_equals($case['parameters_sha256'], $parametersHash)) throw new RuntimeException('Reviewed financial authorization parameters mismatch.');
        if (!hash_equals($case['idempotency_sha256'], hash('sha256', $key))) throw new RuntimeException('Reviewed financial authorization key mismatch.');
        if (!hash_equals($case['requester_sha256'], $requesterHash)) throw new RuntimeException('Reviewed financial authorization requester mismatch.');
        if (!is_string($case['approval_reference'])
            || $case['approval_reference'] !== 'founder-go-' . $entry['id'] . '-' . substr($parametersHash, 0, 16)) {
            throw new RuntimeException('Reviewed financial authorization reference mismatch.');
        }
        if (!$expiry || $expiry->utc()->format('Y-m-d\\TH:i:s\\Z') !== $case['valid_until'] || $expiry->timestamp <= now()->timestamp) {
            throw new RuntimeException('Reviewed financial authorization expiry is invalid or expired.');
        }
        if ($reference !== null && $ttlMinutes !== null && now()->addMinutes($ttlMinutes)->timestamp > $expiry->timestamp) {
            throw new RuntimeException('Reviewed financial approval TTL exceeds the exact authorization expiry.');
        }
        if ($reference !== null && ($reference !== $case['approval_reference'] || $approverId === null
            || $approver !== 'user:' . $approverId || !hash_equals($case['approver_sha256'], hash('sha256', $approver)))) {
            throw new RuntimeException('Reviewed financial approval does not match the exact authorized case and operation.');
        }
        return $case;
    }

    /** A completed, exact authorization remains sufficient for verify/rollback after its issuance window closes. */
    private function assertPriorReviewedFinancialCaseApproval(object $request, array $parameters, array $entry,
        ?string $approvalReference = null, ?string $approver = null, ?int $approverId = null): void
    {
        if ((int) $request->catalog_version !== $this->catalog->version()) {
            throw new RuntimeException('POP request catalog version is stale; fail closed.');
        }
        $parametersHash = hash('sha256', json_encode(self::canonicalParameters($parameters), JSON_THROW_ON_ERROR));
        $reference = 'founder-go-' . $entry['id'] . '-' . substr($parametersHash, 0, 16);
        $event = DB::table('pop_approval_events')->where('operation_id', $request->id)->where('event_type', 'approved')
            ->where('approver_role', 'super_admin')->where('approval_reference', $reference)
            ->where('parameters_hash', $parametersHash)->whereNotNull('approver_id')->first();
        if (!$event || (string) $event->approver !== 'user:' . (int) $event->approver_id) {
            throw new RuntimeException('POP continuation lacks its original exact reviewed financial approval.');
        }
        if ($approvalReference !== null && ($approvalReference !== $reference || $approverId === null
            || $approver !== 'user:' . $approverId || (int) $event->approver_id !== $approverId
            || (string) $event->approver !== $approver)) {
            throw new RuntimeException('POP continuation approval must use the original exact case approver and reference.');
        }
    }

    /** Eligibility is policy, never approval: an authenticated DB event is still required. */
    private function isReviewedMonthly(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'reviewed-monthly-accounting-correction';
    }

    /** This Founder-authorized exact case has one super_admin approver. */
    private function isExactMuzhaSchedule(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'muzha-fixed-schedule-20261001'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\MuzhaFixedScheduleStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-muzha-schedule';
    }

    /** Same single-super_admin Founder-exact shape as the Muzha case. */
    private function isExactUnpaidHiddenClosures(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'unpaid-hidden-closures-20261005'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\UnpaidHiddenClosuresStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-unpaid-hidden-closures';
    }

    /** Same single-super_admin Founder-exact shape as the Muzha case. */
    private function isExactMuzhaChenBillingCatchup(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'muzha-chen-billing-catchup-20261005'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\MuzhaChenBillingCatchupStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-muzha-chen-billing-catchup';
    }

    /** #5803: expected_digest pins each run to its dry-run (Td076 pattern); system-wide, no campus parameter. */
    private function isExactBackfilledPastLessonsRemoval(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'backfilled-past-lessons-removal-5803'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\BackfilledPastLessonsRemovalStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-backfilled-past-lessons-removal'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference', 'expected_digest'];
    }

    /** #4734: campus_ids + expected_digest pin each run to its dry-run (Td076 pattern). */
    private function isExactSharedPoolTrim(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'shared-pool-trim-overplan-20261101'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\SharedPoolTrimStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-shared-pool-trim'
            && ($entry['parameter_keys'] ?? null) === ['campus_ids', 'decision_reference', 'expected_digest', 'restore_request_id'];
    }

    /** #4758: campus_id + expected_digest pin each run to its dry-run (Td076 pattern); restore_request_id undoes a cancel run (#4736 pattern). */
    private function isExactForwardExtraCancel(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'forward-extra-cancel-20261101'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\ForwardExtraCancelStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-forward-extra-cancel'
            && ($entry['parameter_keys'] ?? null) === ['campus_id', 'decision_reference', 'expected_digest', 'restore_request_id'];
    }

    /** #4901 (in-app #499): campus_id + expected_digest pin each run to its dry-run (Td076 pattern); rollback re-inserts the deleted rows from the snapshot. */
    private function isExactDuplicateHistoryPinRepair(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'duplicate-history-pin-repair-20261104'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\DuplicateHistoryPinRepairStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-duplicate-history-pin-repair'
            && ($entry['parameter_keys'] ?? null) === ['campus_id', 'decision_reference', 'expected_digest'];
    }

    /** #4925 #4927 #4931 (in-app #502, #504): campus_id + expected_digest pin each run to its dry-run; restore_request_id deletes the created sign-ins. */
    private function isExactTaughtLessonSignInRepair(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'taught-lesson-signin-repair-20261105'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\TaughtLessonSignInRepairStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-taught-lesson-signin-repair'
            && ($entry['parameter_keys'] ?? null) === ['campus_id', 'decision_reference', 'expected_digest', 'restore_request_id'];
    }

    /** #4554 #4753: hard-coded duplicate-attended lessons and duplicate packages; campus_id + expected_digest pin each run; restore_request_id undoes it. */
    private function isExactDuplicateAttendedCancel(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'duplicate-attended-cancel-20261102'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\DuplicateAttendedCancelStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-duplicate-attended-cancel'
            && ($entry['parameter_keys'] ?? null) === ['campus_id', 'decision_reference', 'expected_digest', 'restore_request_id'];
    }

    /** #4554: campus_id + expected_digest pin each run to its dry-run (Td076 pattern); restore_request_id undoes a reassign run (#4736 pattern). */
    private function isExactForwardOverdeductReassign(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'forward-overdeduct-reassign-20261101'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\ForwardOverdeductReassignStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-forward-overdeduct-reassign'
            && ($entry['parameter_keys'] ?? null) === ['campus_id', 'decision_reference', 'expected_digest', 'restore_request_id'];
    }

    /** Same single-super_admin Founder-exact shape; campus_ids + expected_digest pin each run to its dry-run. */
    private function isExactUnbilledBacklogCatchup(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'unbilled-backlog-catchup-20261006'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\UnbilledBacklogCatchupStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-unbilled-backlog-catchup'
            && ($entry['parameter_keys'] ?? null) === ['campus_ids', 'decision_reference', 'expected_digest'];
    }

    private function isExactBillingPeriodRekey(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'billing-period-rekey-20261107'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\BillingPeriodRekeyStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-billing-period-rekey'
            && ($entry['parameter_keys'] ?? null) === ['campus_ids', 'decision_reference', 'expected_digest'];
    }

    /** Prepared exact single-record repair shapes; activation and every immutable case still require Founder approval. */
    private function isReviewedFinancialCase(array $e): bool
    {
        $shapes = [
            Strategies\HistoricalOrphanInvoiceCloseoutStrategy::OPERATION => [Strategies\HistoricalOrphanInvoiceCloseoutStrategy::class,
                Strategies\HistoricalOrphanInvoiceCloseoutStrategy::KEYS, 'one_exact_historical_orphan_invoice'],
            Strategies\SettledPackageRetirementStrategy::OPERATION => [Strategies\SettledPackageRetirementStrategy::class,
                Strategies\SettledPackageRetirementStrategy::KEYS, 'one_exact_settled_package_stop_flag'],
            Strategies\SettledReceiptCorrectionStrategy::OPERATION => [Strategies\SettledReceiptCorrectionStrategy::class,
                Strategies\SettledReceiptCorrectionStrategy::KEYS, 'one_exact_settled_receipt_and_surplus_lessons'],
            'reviewed-paid-invoice-charge-alignment' => [Strategies\PaidInvoiceChargeAlignmentStrategy::class,
                ['student_id', 'course_id', 'campus_id', 'invoice_id', 'expected_invoice_total', 'expected_charge', 'decision_reference', 'expected_state_hash'], 'one_exact_paid_invoice_and_settlement'],
            'reviewed-unpaid-invoice-charge-alignment' => ['App\\Operations\\Strategies\\UnpaidInvoiceChargeAlignmentStrategy',
                ['student_id', 'course_id', 'campus_id', 'invoice_id', 'expected_invoice_total', 'expected_charge', 'decision_reference', 'expected_state_hash'], 'one_exact_unpaid_invoice_total'],
            'reviewed-legacy-reversal-restatement' => ['App\\Operations\\Strategies\\PaymentReversalRestatementStrategy',
                ['campus_id', 'plan', 'decision_reference'], 'one_exact_unlinked_negative_posting'],
            'reviewed-mismatched-pending-return' => [Strategies\PaymentReportPendingReturnStrategy::class,
                ['campus_id', 'student_id', 'course_id', 'invoice_id', 'report_id', 'expected_reported_amount', 'expected_charge', 'expected_invoice_total', 'decision_reference', 'reason', 'expected_state_hash'], 'one_exact_mismatched_pending_report'],
        ];
        $shape = $shapes[$e['id'] ?? ''] ?? null;
        if (!$shape || [$e['strategy_class'] ?? null, $e['parameter_keys'] ?? null, $e['blast_radius'] ?? null] !== $shape) return false;
        foreach (['founder_approval_required', 'reversible', 'snapshot_required', 'transaction_required', 'rollback_supported', 'verification_required', 'approval_required'] as $key)
            if (($e[$key] ?? false) !== true) return false;
        return ($e['approver_roles'] ?? null) === ['super_admin'] && ($e['risk'] ?? null) === 'critical'
            && ($e['approval_policy'] ?? null) === 'founder-exact-reviewed-financial' && ($e['execution_authority'] ?? null) === 'pop-pi-local';
    }

    /** Same single-super_admin Founder-exact shape (GitHub #4850 / #4863, invoice header and item repair). */
    private function isExactInvoiceHeaderItemRepair(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'invoice-header-item-repair-20261104'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\InvoiceHeaderItemRepairStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-invoice-header-item-repair'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape (in-app #521, legacy void row link). */
    private function isExactLegacyVoidLink(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'legacy-void-link-20261107'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\LegacyVoidLinkStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-legacy-void-link'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference', 'expected_digest'];
    }

    /** Same single-super_admin Founder-exact shape (in-app #369, invoice 1997 stale values). */
    private function isExactInvoice1997StaleValues(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'invoice1997-stale-values-20261008'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\Invoice1997StaleValuesStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-invoice1997-stale-values'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape (GitHub #3868, StudentClass.Charge of two unbilled count contracts). */
    private function isExactContractChargeCorrection(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'contract-charge-correction-3868'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\ContractChargeCorrectionStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-contract-charge-correction'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape (GitHub #5617, one contract closed at its used lessons). */
    private function isExactUnusedLessonsCloseout(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'unused-lessons-contract-closeout-5617'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\UnusedLessonsContractCloseoutStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-unused-lessons-closeout'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape (Founder 2026-12-07, lesson 48562 reassigned from 4804 to 4955). */
    private function isExactLessonReassign48562(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'lesson-reassign-48562-20261207'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\ExactLessonContractReassignStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-lesson-reassign-48562'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape (Founder 2026-12-07, campus 17 student 2219 package + reassign + combined invoice). */
    private function isExactPackageReassign2219(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'package-reassign-2219-20261207'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\ExactPackageReassign2219Strategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-package-reassign-2219'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape (GitHub #4455, shared package ledger rows). */
    private function isExactPackageLedgerNetRepair(array $entry): bool
    {
        return ($entry['id'] ?? null) === 'package-ledger-net-repair-4455'
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\PackageLedgerNetRepairStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-package-ledger-net-repair'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** Same single-super_admin Founder-exact shape as the unpaid-hidden-closures case (in-app #341). */
    private function isExactPastScheduledCancel(array $entry): bool
    {
        return in_array($entry['id'] ?? null, ['cancel-past-scheduled-course2942-20261008', 'cancel-past-scheduled-course3380-20261118'], true)
            && ($entry['strategy_class'] ?? null) === \App\Operations\Strategies\PastScheduledSessionsCancelStrategy::class
            && ($entry['approval_policy'] ?? null) === 'founder-exact-past-scheduled-cancel'
            && ($entry['parameter_keys'] ?? null) === ['decision_reference'];
    }

    /** TD-076 Track B repairs: campus-scoped, digest-pinned, single super_admin Founder approver. */
    private function isExactTd076Repair(array $entry): bool
    {
        $strategies = [
            'td076-r1-collision-keepers-20261006' => \App\Operations\Strategies\Td076CollisionKeepersStrategy::class,
            'td076-r2-history-pins-20261006' => \App\Operations\Strategies\Td076HistoryPinsStrategy::class,
        ];

        return isset($strategies[$entry['id'] ?? ''])
            && ($entry['strategy_class'] ?? null) === $strategies[$entry['id']]
            && ($entry['approval_policy'] ?? null) === 'founder-exact-td076-occurrence-repair'
            && ($entry['parameter_keys'] ?? null) === ['campus_id', 'decision_reference', 'expected_digest'];
    }

    /** @return array<string,mixed> */
    private function monthlyEligibility(array $entry, string $parametersHash, string $key, string $requester): array
    {
        $this->approvalRoles($entry);
        if (($entry['eligibility_policy'] ?? null) !== 'operations/policies/reviewed-monthly-correction.json') {
            throw new RuntimeException('Reviewed monthly eligibility policy is unavailable.');
        }
        $path = $this->eligibilityPath ?? dirname(base_path()) . '/' . $entry['eligibility_policy'];
        $policy = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $cases = is_array($policy) ? ($policy['eligible_cases'] ?? null) : null;
        if (($policy['version'] ?? null) === 1 && $cases === []) {
            throw new RuntimeException('Reviewed monthly repair has no active eligible case.');
        }
        if (($policy['version'] ?? null) !== 1 || !is_array($cases) || !array_is_list($cases) || count($cases) !== 1) {
            throw new RuntimeException('Reviewed monthly policy must contain exactly one eligible case.');
        }
        $case = $cases[0];
        $fields = ['parameters_sha256', 'idempotency_sha256', 'requester_sha256', 'approver_sha256', 'approval_reference', 'valid_until'];
        if (!is_array($case) || array_diff(array_keys($case), $fields) !== [] || array_diff($fields, array_keys($case)) !== []) {
            throw new RuntimeException('Reviewed monthly eligibility tuple is malformed.');
        }
        foreach (array_slice($fields, 0, 4) as $field) {
            if (!is_string($case[$field]) || !preg_match('/^[0-9a-f]{64}$/', $case[$field])) {
                throw new RuntimeException('Reviewed monthly eligibility digest is malformed.');
            }
        }
        try {
            $expiry = is_string($case['valid_until']) ? Carbon::parse($case['valid_until']) : null;
        } catch (Throwable) {
            throw new RuntimeException('Reviewed monthly eligibility expiry is malformed.');
        }
        if (!hash_equals($case['requester_sha256'], $case['approver_sha256']) || !$expiry
            || $expiry->utc()->format('Y-m-d\TH:i:s\Z') !== $case['valid_until']
            || $expiry->timestamp <= now()->timestamp
            || $case['approval_reference'] !== 'founder-go-monthly-' . substr($parametersHash, 0, 16)
            || !hash_equals($case['parameters_sha256'], $parametersHash)
            || !hash_equals($case['idempotency_sha256'], hash('sha256', $key))
            || !hash_equals($case['requester_sha256'], hash('sha256', $requester))) {
            throw new RuntimeException('Reviewed monthly request is outside the eligible case or time window.');
        }
        return $case;
    }

    private function assertMonthlyApprover(object $request, array $entry, string $actor, string $role, ?int $id, string $reference, int $ttl = 0): void
    {
        $case = $this->monthlyEligibility($entry, (string) $request->parameters_hash, (string) $request->idempotency_key, (string) $request->actor);
        if ($role !== 'super_admin' || $id === null || $actor !== 'user:' . $id
            || !hash_equals($case['approver_sha256'], hash('sha256', $actor))
            || $reference !== $case['approval_reference']
            || now()->addMinutes($ttl)->timestamp > Carbon::parse($case['valid_until'])->timestamp) {
            throw new RuntimeException('Reviewed monthly approval does not match the authenticated case owner or window.');
        }
    }

    /** @param array<int,object> $approvals */
    private function assertMonthlyApprovalEvents(object $request, array $entry, array $approvals): void
    {
        if (!$this->isReviewedMonthly($entry)) return;
        foreach ($approvals as $approval) {
            $this->assertMonthlyApprover($request, $entry, (string) $approval->approver, (string) $approval->approver_role,
                $approval->approver_id === null ? null : (int) $approval->approver_id, (string) $approval->approval_reference);
        }
    }

    private function sign(object $request, string $phase, string $commitSha, int $expiresAt): string
    {
        $body = implode('|', [$request->id, $request->operation_id, $request->strategy_id, $request->parameters_hash, $phase, $commitSha, $expiresAt]);
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('POP signing key is unavailable; fail closed.');
        }

        return $expiresAt . '.' . hash_hmac('sha256', $body, $key);
    }

    private function validApproval(object $request, string $token, string $commitSha, string $phase): ?object
    {
        $this->assertCommitSha($commitSha);
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) {
            return null;
        }
        $expiresAt = (int) $parts[0];
        if ($expiresAt <= now()->timestamp) {
            return null;
        }
        $entry = $this->catalog->operation((string) $request->operation_id);
        $approvals = $this->approvals($request)->get();
        if ($request->operation_id === Strategies\ExactPackageSubjectCorrectionStrategy::REF
            && $expiresAt > Strategies\ExactPackageSubjectCorrectionStrategy::approvalExpiry($request, $approvals)->timestamp) return null;
        $requiredRoles = $this->quorumRoles($entry, $approvals, (string) $request->id);
        $this->assertMonthlyApprovalEvents($request, $entry, $approvals->all());
        $approvedRoles = $approvals->pluck('approver_role')->map(fn ($role): string => (string) $role)->unique()->values()->all();
        if (array_diff($requiredRoles, $approvedRoles) !== []) {
            return null;
        }
        $commits = $approvals->pluck('commit_sha')->map(fn ($sha): string => (string) $sha)->unique()->values()->all();
        if ($commits !== [$commitSha]) {
            return null;
        }
        $approval = $approvals->first(fn ($row): bool => (string) $row->token_hash === hash('sha256', $token));
        if (!$approval || Carbon::parse((string) $approval->expires_at)->isPast()) {
            return null;
        }
        if ($this->isNativePastScheduledRecovery($request)) {
            $rollbackIntent = str_starts_with((string) $approval->phase, 'rollback');
            if ($rollbackIntent !== ($phase === 'rollback')) return null;
            if ($rollbackIntent) {
                if ($approval->phase !== $this->nativeCancelRollbackPurpose($request)
                    || $approval->approval_reference !== 'founder-go-past-scheduled-cancel-rollback-20261118') return null;
                $this->assertNativeCancelSnapshot($request);
            }
        }
        if ((string) $approval->parameters_hash !== (string) $request->parameters_hash) {
            return null;
        }
        if (($approval->phase === 'rollback' && $phase !== 'rollback') || ($approval->phase === 'recovery' && !in_array($phase, ['verify', 'rollback'], true))) return null;
        if ($approval->phase === 'execute-recovery' && !$this->existing($request, 'execute') && ($phase !== 'execute' || $this->financialRecoveryPhase($request) !== 'execute-recovery')) return null;

        return hash_equals((string) $approval->token_hash, hash('sha256', $token))
            && hash_equals($token, $this->sign($request, (string) $approval->phase, $commitSha, $expiresAt))
            ? $approval
            : null;
    }

    private function localApproval(object $request, string $phase = 'execute'): object
    {
        $entry = $this->catalog->operation((string) $request->operation_id);
        $approvals = DB::table('pop_approval_events')
            ->where('operation_id', $request->id)
            ->where('event_type', 'approved')
            ->get();
        $current = $approvals->filter(fn ($row) => Carbon::parse((string) $row->expires_at)->isFuture());
        if ($request->operation_id === Strategies\ExactPackageSubjectCorrectionStrategy::REF)
            Strategies\ExactPackageSubjectCorrectionStrategy::approvalExpiry($request, $approvals);
        if ($this->nativeSnapshotRecovery($request) && $current->isNotEmpty()) $approvals = $current;
        if ($this->isNativePastScheduledRecovery($request)) {
            $purpose = $phase === 'verify' ? ['execute', 'execute-recovery'] : [$this->financialRecoveryPhase($request) ?? 'execute'];
            $approvals = $current->whereIn('phase', $purpose)->sortByDesc('id')->values();
            if ($approvals->isEmpty()) throw new RuntimeException('POP session recovery requires a fresh, unexpired purpose-bound approval.');
        }
        $requiredRoles = $this->quorumRoles($entry, $approvals, (string) $request->id);
        $this->assertMonthlyApprovalEvents($request, $entry, $approvals->all());
        $roles = $approvals->pluck('approver_role')->map(fn ($role): string => (string) $role)->unique()->values()->all();
        $commits = $approvals->pluck('commit_sha')->map(fn ($sha): string => (string) $sha)->unique()->values()->all();
        $approval = $approvals->first(fn ($row): bool => (string) $row->token_hash !== '');
        if (array_diff($requiredRoles, $roles) !== [] || count($commits) !== 1 || !$approval) {
            throw new RuntimeException('POP local executor found incomplete approval evidence; fail closed.');
        }
        if ((string) $approval->parameters_hash !== (string) $request->parameters_hash) {
            throw new RuntimeException('POP local executor found parameter hash drift; fail closed.');
        }
        if (Carbon::parse((string) $approval->expires_at)->isPast()) {
            throw new RuntimeException('POP local executor found an expired approval; fail closed.');
        }

        return $approval;
    }

    private function reconstructToken(object $request, object $approval, string $commitSha): string
    {
        $expiresAt = Carbon::parse((string) $approval->expires_at)->timestamp;
        $token = $this->sign($request, (string) $approval->phase, $commitSha, $expiresAt);
        if (!hash_equals((string) $approval->token_hash, hash('sha256', $token))) {
            throw new RuntimeException('POP local executor token hash mismatch; fail closed.');
        }

        return $token;
    }

    private function assertLocalDeployment(string $commitSha): void
    {
        $deployedSha = $this->localDeploymentSha();
        if (!hash_equals(strtolower($commitSha), $deployedSha)) {
            throw new RuntimeException('POP local executor deployment SHA does not match approval; fail closed.');
        }
    }

    private function localDeploymentSha(): string
    {
        $deployedSha = (string) (new DeploymentManifest($this->deploymentManifestPath ?? base_path(DeploymentManifest::RELATIVE_PATH)))->read()['backend_sha'];
        if (!preg_match(self::COMMIT_SHA_PATTERN, $deployedSha)) {
            throw new RuntimeException('POP local executor deployment SHA does not match approval; fail closed.');
        }

        return strtolower($deployedSha);
    }

    /** @return array<string,mixed> */
    private function localSummary(object $request, array $result, ?array $execute = null): array
    {
        $summary = [
            'ok' => (bool) ($result['ok'] ?? false),
            'status' => (string) ($result['result'] ?? 'failed'),
            'request_id' => (string) $request->id,
            'phase' => (string) ($result['phase'] ?? ''),
            'execution_id' => (string) ($result['execution_id'] ?? ''),
        ];
        if ($execute !== null) {
            $summary['execute_id'] = (string) ($execute['execution_id'] ?? '');
        }

        return $summary;
    }

    /** @return array<int,string> */
    private function approvedRoles(string $requestId): array
    {
        return $this->approvals($this->request($requestId))
            ->pluck('approver_role')
            ->map(fn ($role): string => (string) $role)
            ->unique()
            ->values()
            ->all();
    }

    private function financialRecoveryPhase(object $request): ?string
    {
        if (!$this->nativeSnapshotRecovery($request)) return null;
        $records = DB::table('pop_execution_records')->where('operation_id', $request->id);
        if ((clone $records)->where('phase', 'rollback')->where('result', 'rolled_back')->exists()) return null;
        if ((clone $records)->where('phase', 'execute')->where('result', 'succeeded')->exists())
            return $this->isNativePastScheduledRecovery($request) ? $this->nativeCancelRollbackPurpose($request)
                : ((clone $records)->where('phase', 'rollback')->exists() ? 'rollback' : 'recovery');
        // Session cancellation never produces or consumes financial proof/rekey recovery records.
        if ($this->isNativePastScheduledRecovery($request)) return $this->retryableFinancialExecute($request) ? 'execute-recovery' : null;
        $proof = (clone $records)->whereIn('phase', ['repair-proof', 'reversal-proof', 'pending-return-proof'])->where('result', 'succeeded')->first();
        if (!$proof && $this->retryableFinancialExecute($request)) return 'execute-recovery';
        $snapshot = $proof ? json_decode((string) $proof->snapshot, true, 512, JSON_THROW_ON_ERROR) : []; $parameters = $snapshot['parameters'] ?? $snapshot['request_parameters'] ?? [];
        return $proof && hash_equals((string) $request->parameters_hash, hash('sha256', json_encode(self::canonicalParameters($parameters), JSON_THROW_ON_ERROR)))
            && !(clone $records)->where('phase', 'rollback')->exists() ? 'execute-recovery' : null;
    }

    /** Bind each explicitly approved rollback attempt without mutating earlier approval evidence. */
    private function nativeCancelRollbackPurpose(object $request): string
    {
        $attempt = 1 + (int) DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'rollback')->max('attempt_no');
        return $attempt === 1 ? 'rollback' : 'rollback-'.$attempt;
    }

    private function approvals(object $request): \Illuminate\Database\Query\Builder
    {
        return DB::table('pop_approval_events')->where('operation_id', $request->id)->where('event_type', 'approved')
            ->when($this->financialRecoveryPhase($request) !== null, fn ($q) => $q->where('expires_at', '>', now()));
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $parameters @return array<string,mixed> */
    private function safePlan(array $entry, array $parameters, string $requestId): array
    {
        try {
            $strategy = app((string) $entry['strategy_class']);
            $plan = $strategy->plan($parameters, ['operation_id' => $requestId]);

            return is_array($plan) ? $plan : ['ok' => false, 'errors' => ['strategy_plan_invalid']];
        } catch (Throwable) {
            return ['ok' => false, 'errors' => ['strategy_plan_failed']];
        }
    }

    /** @param array<string,mixed> $parameters @param array<string,mixed> $context */
    private function runDryRunLocked(
        object $request,
        string $actor,
        ?int $actorId,
        ?string $actorRole,
        ?array $context,
        array $parameters,
        float $startedAt
    ): array {
        $this->assertActor($actor);
        if ($request->operation_id === InappReportMarkAnsweredStrategy::OPERATION) {
            InappReportMarkAnsweredStrategy::requireRequester($actor, $actorRole, $parameters, (string) $request->actor);
        }
        // A first preview moves a request to awaiting approval; a cancelled or withdrawn one must stay out.
        if ((string) $request->status === 'cancelled') throw new RuntimeException('POP request already cancelled; create a new draft.');
        $entry = $this->catalog->operation((string) $request->operation_id);
        if ((int) $request->catalog_version !== $this->catalog->version()) {
            throw new RuntimeException('POP request catalog version is stale; fail closed.');
        }
        $requestFingerprint = $this->assertRequestIntegrity($request, $entry, $parameters, $context);
        $existing = $this->existing($request, 'dry-run');
        if ($existing) {
            return $existing;
        }
        $plan = $this->safePlan($entry, $parameters, (string) $request->id);

        return $this->recordDryRun($request, $entry, $parameters, $plan, $actor, $this->durationMs($startedAt), $actorId, $actorRole, $requestFingerprint);
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $parameters @param array<string,mixed> $plan */
    private function recordDryRun(
        object $request,
        array $entry,
        array $parameters,
        array $plan,
        string $actor,
        int $durationMs,
        ?int $actorId = null,
        ?string $actorRole = null,
        ?string $requestFingerprint = null
    ): array
    {
        return $this->record($request, $entry, $parameters, 'dry-run', [
            'ok' => (bool) ($plan['ok'] ?? false),
            'plan' => $plan,
        ], $actor, null, null, $durationMs, null, $actorId, $actorRole, $requestFingerprint);
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $parameters @param array<string,mixed> $payload */
    private function record(
        object $request,
        array $entry,
        array $parameters,
        string $phase,
        array $payload,
        string $actor,
        ?object $approval,
        ?string $commitSha,
        int $durationMs,
        ?string $failureReason = null,
        ?int $actorId = null,
        ?string $actorRole = null,
        ?string $requestFingerprint = null
    ): array {
        $executionId = (string) Str::uuid();
        $correlationId = (string) Str::uuid();
        $result = $this->resultFor($phase, (bool) ($payload['ok'] ?? false), $failureReason);
        $idempotencyKey = $request->idempotency_key . ':' . $phase;
        $attemptNo = 1;
        $attemptKey = $idempotencyKey;
        if ($phase === 'dry-run' || (in_array($phase, ['execute', 'verify', 'rollback'], true) && $this->nativeSnapshotRecovery($request))) {
            $attemptNo = ((int) DB::table('pop_execution_records')
                ->where('operation_id', $request->id)
                ->where('phase', $phase)
                ->max('attempt_no')) + 1;
            $attemptKey = $attemptNo === 1 ? $idempotencyKey : $idempotencyKey . ':attempt:' . $attemptNo;
        }
        $executionRecord = [
            'schema_version' => '1.0',
            'operation_id' => (string) $request->id,
            'execution_id' => $executionId,
            'strategy' => (string) $request->strategy_id,
            'target' => $this->target($parameters),
            'actor' => $actor,
            'approver' => $approval ? (string) $approval->approver_role . ':' . (string) $approval->approver : null,
            'approval_reference' => $approval ? (string) $approval->approval_reference : null,
            'commit_sha' => $commitSha,
            'snapshot_id' => isset($payload['snapshot']) ? 'pop-snapshot:' . $executionId : null,
            'backup_reference' => null,
            'phases' => [$phase => $result],
            'invariants' => $this->invariants($phase, $payload),
            'verification' => $phase === 'verify' ? ['passed' => (bool) ($payload['ok'] ?? false), 'checks' => $payload['checks'] ?? []] : null,
            'rollback_reference' => $phase === 'rollback' ? 'pop-execution:' . (string) $request->id . ':execute' : null,
            'duration_ms' => $durationMs,
            'result' => $result,
            'audit_reference' => 'pop-execution-record:' . $executionId,
            'failure_reason' => $failureReason,
            'correlation_id' => $correlationId,
            'attempt_no' => $attemptNo,
            'request_fingerprint' => $requestFingerprint,
            'version_pins' => [
                'strategy' => (string) $request->strategy_id,
                'policy' => 'default@' . $this->catalog->policyVersion(),
                'catalog' => 'catalog@' . (string) $request->catalog_version,
                'engine' => 'pop-execution-v1',
                'invariant_packs' => array_values(array_map('strval', (array) ($entry['invariant_packs'] ?? []))),
            ],
        ];
        $storedPayload = $payload + $executionRecord;
        $inserted = DB::table('pop_execution_records')->insertOrIgnore([
            'id' => $executionId,
            'operation_id' => $request->id,
            'execution_id' => $executionId,
            'phase' => $phase,
            'attempt_no' => $attemptNo,
            'result' => $result,
            'idempotency_key' => $idempotencyKey,
            'attempt_key' => $attemptKey,
            'request_fingerprint' => $requestFingerprint,
            'correlation_id' => $correlationId,
            'commit_sha' => $commitSha,
            'approval_reference' => $approval?->approval_reference,
            'snapshot' => isset($payload['snapshot']) ? json_encode($payload['snapshot'], JSON_THROW_ON_ERROR) : null,
            'payload' => json_encode($storedPayload, JSON_THROW_ON_ERROR),
            'actor' => substr($actor, 0, 128),
            'created_at' => now(),
        ]);
        $stored = $this->findExecutionByAttemptKey($attemptKey);
        if (!$stored) {
            throw new RuntimeException('POP execution record was not persisted; fail closed.');
        }
        if ($inserted) {
            $status = $this->statusFor($phase, $result);
            if ($status !== null) {
                DB::table('pop_operation_requests')->where('id', $request->id)->update(['status' => $status, 'updated_at' => now()]);
            }
            $this->audit($request, $phase, $result === 'succeeded' || $result === 'rolled_back' ? 'success' : 'failure', $parameters, $actorId, $actorRole, $correlationId);
        }

        return json_decode((string) $stored->payload, true, 512, JSON_THROW_ON_ERROR) + ['execution_id' => $stored->execution_id, 'phase' => $phase];
    }

    private function resultFor(string $phase, bool $ok, ?string $failureReason): string
    {
        if ($ok) {
            return $phase === 'rollback' ? 'rolled_back' : 'succeeded';
        }

        return $phase === 'verify' ? 'verification_failed' : 'failed';
    }

    private function statusFor(string $phase, string $result): ?string
    {
        return match ($phase) {
            'dry-run' => $result === 'succeeded' ? 'awaiting_approval' : 'failed',
            'execute' => $result === 'succeeded' ? 'verifying' : 'failed',
            'verify' => $result === 'succeeded' ? 'succeeded' : 'verification_failed',
            'rollback' => $result === 'rolled_back' ? 'rolled_back' : 'failed',
            default => null,
        };
    }

    /** @param array<string,mixed> $parameters @return array<string,mixed> */
    private function target(array $parameters): array
    {
        $keys = [
            'student_id', 'campus_id', 'subject_id', 'source_student_class_id',
            'target_student_class_id', 'preserve_session_ids', 'transfer_session_ids',
        ];
        $target = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $parameters)) {
                $target[$key] = $parameters[$key];
            }
        }

        return $target;
    }

    /** @param array<string,mixed> $payload @return array<int,array{id:string,passed:bool}> */
    private function invariants(string $phase, array $payload): array
    {
        $errors = array_map('strval', (array) ($payload['errors'] ?? []));
        $planOk = (bool) data_get($payload, 'plan.ok', $payload['ok'] ?? false);

        return [
            ['id' => 'catalog_binding', 'passed' => true],
            ['id' => 'precondition_plan', 'passed' => $planOk],
            ['id' => 'payment_boundary', 'passed' => !in_array('payment_evidence_present', $errors, true)],
            ['id' => 'transaction_boundary', 'passed' => $phase === 'dry-run' || !in_array('execution_failed', $errors, true)],
            ['id' => 'verification', 'passed' => $phase !== 'verify' || (bool) ($payload['ok'] ?? false)],
        ];
    }

    /** @param array<string,mixed> $parameters */
    private function audit(object $request, string $phase, string $outcome, array $parameters, ?int $actorId = null, ?string $actorRole = null, ?string $correlationId = null): void
    {
        SecurityAuditEvent::append('pop.operation.' . $phase, $outcome, [
            'correlation_id' => $correlationId,
            'campus_id' => isset($parameters['campus_id']) ? (int) $parameters['campus_id'] : null,
            'actor_type' => $actorRole ?: 'pop',
            'actor_id' => $actorId,
            'subject_type' => 'pop_operation',
            'subject_id' => (string) $request->id,
        ], [
            'reason_code' => 'catalog_bound_pop_execution',
            'outcome' => $outcome,
        ]);
    }

    private function durationMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    private function existing(object $request, string $phase): ?array
    {
        if (in_array($phase, ['execute', 'verify', 'rollback'], true) && $this->nativeSnapshotRecovery($request)) {
            $row = DB::table('pop_execution_records')->where('operation_id', $request->id)
                ->where('phase', $phase)->where('result', $this->resultFor($phase, true, null))->orderByDesc('attempt_no')->first();
            return $row ? json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)
                + ['execution_id' => $row->execution_id, 'phase' => $phase] : null;
        }
        $row = $phase === 'dry-run'
            ? DB::table('pop_execution_records')
                ->where('operation_id', $request->id)
                ->where('phase', $phase)
                ->where('result', 'succeeded')
                ->orderByDesc('attempt_no')
                ->first()
            : $this->findExecutionByAttemptKey($request->idempotency_key . ':' . $phase);

        return $row ? json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR) + ['execution_id' => $row->execution_id, 'phase' => $phase] : null;
    }

    private function findExecutionByAttemptKey(string $attemptKey): ?object
    {
        return DB::table('pop_execution_records')
            ->where('attempt_key', $attemptKey)
            ->first();
    }

    private function latest(object $request, string $phase): ?object
    {
        return DB::table('pop_execution_records')
            ->where('operation_id', $request->id)
            ->where('phase', $phase)
            ->orderByDesc('attempt_no')
            ->latest('created_at')
            ->first();
    }
}
