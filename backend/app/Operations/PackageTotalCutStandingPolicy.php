<?php

// ABOUTME: The standing rule that may approve package-total-sessions-adjust without a person, and the weekly list and spot check that keep it honest.
// ABOUTME: Off by default. Approves only when every check passes; anything else is one denial and the request waits for a super admin.

namespace App\Operations;

use App\Models\ApiClient;
use App\Models\SecurityAuditEvent;
use App\Operations\Strategies\PackageTotalSessionsAdjustStrategy;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Authority: docs/governance/FOUNDER_STANDING_DECISIONS.md, section FSD-2026-12-30-PACKAGE-TOTAL-CUT (design: GitHub #6850).
 * "Clause N" is item N of that section. This rule only ever narrows who may skip the super admin; do not loosen a check
 * here without a change to that section first.
 *
 * What is checked where:
 *   clauses 1-5 and 10 are hard checks of PackageTotalSessionsAdjustStrategy (the plan must be ok);
 *   clauses 6 and 8 arrive as the plan's `policy_blockers`; any blocker is a denial;
 *   clause 7  capAvailable(): at most 3 standing approvals per campus and 10 for the company per Asia/Taipei day.
 *             The two numbers are constants here; a deployment setting can only lower them;
 *   clause 9  active(): the env flag (default off) and `lifecycle: active` in the policy file, both needed;
 *   clause 10 weeklyCorrections(): the runs this rule approved in the last 7 days, by id;
 *   clause 11 recordSpotCheck(): one sampled run found wrong switches the rule off (tripped()) until a new policy version;
 *             reviewOverdue(): a run nobody sampled within REVIEW_DAYS switches it off until a verdict is recorded.
 *
 * An approval is recorded through the same PopOperationService path a person's approval takes (approver_role `policy`),
 * and the executor re-checks assertKillSwitchesOpen() right before the run, so a switch thrown after approval still stops it.
 * A denial writes one `policy_denied` event; the request stays `awaiting_approval` for the catalog's super_admin.
 */
final class PackageTotalCutStandingPolicy
{
    public const ID = 'founder-standing-package-total-cut';
    public const FILE = 'package-total-cut.yaml';
    /** Stored as pop_approval_events.event_type, never pruned: a failed check must outlive audit-log retention. */
    private const SPOT_CHECK = ['pass' => 'spot_check_passed', 'fail' => 'spot_check_failed'];
    /** Clause 7. Raising either number needs a change to the clause first, then to this line; config cannot do it. */
    private const MAX_PER_CAMPUS = 3;
    private const MAX_COMPANY = 10;
    /** Clause 11 says every week, so 7 days and no slack: a longer wait here would loosen the clause. */
    private const REVIEW_DAYS = 7;

    public function __construct(private readonly PopOperationCatalog $catalog) {}

    /** The one catalog shape this rule may approve: the strategy's own pinned entry, whose human fallback is super_admin. */
    public static function governs(array $entry): bool
    {
        return PackageTotalSessionsAdjustStrategy::governs($entry);
    }

    /** @return array<string,mixed> */
    public function definition(): array
    {
        $out = [];
        $file = $this->catalog->policyFile(self::FILE);
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/^([a-z_]+):\s*(.+)$/', $line, $m)) {
                $out[$m[1]] = preg_match('/^\[(.*)\]$/', $m[2], $l) ? array_map('trim', explode(',', $l[1])) : trim($m[2]);
            }
        }

        return $out;
    }

    /** Clauses 9 and 11. Strict `=== true`: a missing or odd flag value is off. */
    public function active(): bool
    {
        if (config('pop_package_total_cut.standing_policy_enabled') !== true) return false;
        $d = $this->definition();

        return ($d['id'] ?? null) === self::ID && ($d['lifecycle'] ?? null) === 'active'
            && ctype_digit((string) ($d['version'] ?? '')) && (int) $d['version'] > 0
            && ($d['operations'] ?? null) === [PackageTotalSessionsAdjustStrategy::OPERATION]
            && !$this->tripped() && !$this->reviewOverdue();
    }

    /**
     * Clause 11, failing closed: true when a run this rule approved is older than REVIEW_DAYS and no spot-check verdict
     * has been recorded since it ran. Recording a verdict (on any run of the rule) clears it; a `fail` then trips the rule.
     */
    public function reviewOverdue(): bool
    {
        $lastVerdict = $this->lastVerdictAt();

        return DB::table('pop_execution_records as x')->join('pop_operation_requests as r', 'r.id', '=', 'x.operation_id')
            ->where('r.operation_id', PackageTotalSessionsAdjustStrategy::OPERATION)->where('x.phase', 'execute')->where('x.result', 'succeeded')
            ->where('x.created_at', '<', now()->subDays(self::REVIEW_DAYS))
            ->when($lastVerdict !== null, fn ($q) => $q->where('x.created_at', '>', $lastVerdict))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('pop_approval_events')->whereColumn('operation_id', 'r.id')
                ->where('event_type', 'approved')->where('approver_role', 'policy'))->exists();
    }

    /** When a spot-check verdict was last recorded for this rule (any version); null when never. */
    private function lastVerdictAt(): ?string
    {
        return DB::table('pop_approval_events')->whereIn('event_type', self::SPOT_CHECK)->where('approver', 'like', 'policy:' . self::ID . '@%')->max('created_at');
    }

    /** Clause 11: a failed spot check recorded against this policy version. Only a new version clears it. */
    public function tripped(): bool
    {
        return DB::table('pop_approval_events')->where('event_type', self::SPOT_CHECK['fail'])->where('approver', $this->approverRef())->exists();
    }

    public function decisionReference(): string
    {
        return (string) ($this->definition()['decision_reference'] ?? '');
    }

    public function approverRef(): string
    {
        return 'policy:' . self::ID . '@' . (int) ($this->definition()['version'] ?? 0);
    }

    /** @return list<string> denial codes; [] approves. Status, catalog and parameter hash are rechecked under lock by the service. */
    public function evaluate(object $request): array
    {
        $entry = $this->catalog->operation((string) $request->operation_id);
        if (!$this->active() || !self::governs($entry)) return ['policy_inactive_or_operation_not_governed'];
        if ((string) ($entry['lifecycle'] ?? '') !== 'active') return ['operation_not_active'];
        if ((int) ($request->catalog_version ?? 0) !== $this->catalog->version()) return ['catalog_version_stale'];
        $reasons = $this->requesterAllowed($request) ? [] : ['requester_client_unverified'];
        $params = json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR);
        $dryRun = DB::table('pop_execution_records')->where('operation_id', $request->id)->where('phase', 'dry-run')
            ->where('result', 'succeeded')->orderByDesc('created_at')->first();
        $dryDigest = $dryRun ? data_get(json_decode((string) $dryRun->payload, true), 'plan.digest') : null;
        if (!is_string($dryDigest) || $dryDigest === '') $reasons[] = 'dry_run_missing';
        // One request id, one request: a retried draft with new parameters must not ride on an earlier review.
        $rid = $params['request_id'] ?? null;
        if (!is_string($rid) || DB::table('pop_operation_requests')->where('operation_id', $request->operation_id)
            ->where('id', '!=', $request->id)->where('parameters->request_id', $rid)->exists()) $reasons[] = 'request_id_replayed';
        if (!$this->capAvailable($request)) $reasons[] = 'daily_cap_exceeded';
        if ($reasons !== []) return $reasons;
        try {
            $plan = app(PackageTotalSessionsAdjustStrategy::class)->plan($params, ['operation_id' => (string) $request->id]);
        } catch (Throwable) {
            return ['plan_failed'];
        }
        if (($plan['ok'] ?? false) !== true) {
            return ['plan_failed', ...array_map(fn ($e) => 'plan:' . $e, (array) ($plan['errors'] ?? []))];
        }
        // Clauses 6 and 8.
        if ((array) ($plan['policy_blockers'] ?? []) !== []) {
            return array_map(fn ($e) => 'plan:' . $e, (array) $plan['policy_blockers']);
        }

        return ($plan['digest'] ?? null) === $dryDigest ? [] : ['dry_run_digest_mismatch'];
    }

    /**
     * Clause 7. Counts this rule's approvals since the start of the Asia/Taipei day, the request's own aside. The service
     * calls it again inside its approval transaction while the decision lock is held, so two passes cannot both take the last slot.
     */
    public function capAvailable(object $request): bool
    {
        $campus = (int) (json_decode((string) $request->parameters, true)['campus_id'] ?? 0);
        $today = DB::table('pop_approval_events as e')->join('pop_operation_requests as r', 'r.id', '=', 'e.operation_id')
            ->where('e.event_type', 'approved')->where('e.approver_role', 'policy')->where('r.operation_id', PackageTotalSessionsAdjustStrategy::OPERATION)
            ->where('r.id', '!=', $request->id)->where('e.created_at', '>=', now('Asia/Taipei')->startOfDay()->setTimezone(config('app.timezone')))
            ->pluck('r.parameters')->map(fn ($p): int => (int) (json_decode((string) $p, true)['campus_id'] ?? 0));

        return $campus > 0 && $today->filter(fn (int $c): bool => $c === $campus)->count() < self::cap('daily_cap_per_campus', self::MAX_PER_CAMPUS)
            && $today->count() < self::cap('daily_cap_company', self::MAX_COMPANY);
    }

    /** The configured cap, never above the clause's number; anything that is not a whole number allows nothing. */
    private static function cap(string $key, int $ceiling): int
    {
        $set = config('pop_package_total_cut.' . $key, $ceiling);

        return is_int($set) ? max(0, min($set, $ceiling)) : 0;
    }

    /**
     * Checked right before a request this rule approved runs: the rule still active, same version, requester client
     * still usable, and (while the request has not run yet) every condition of the approval still true. Minutes pass
     * between approval and run; a report closed or a lesson taught in that time means no person ever agreed to this cut.
     */
    public function assertKillSwitchesOpen(string $requestId): void
    {
        $approvers = DB::table('pop_approval_events')->where('operation_id', $requestId)->where('event_type', 'approved')
            ->where('approver_role', 'policy')->pluck('approver');
        if ($approvers->isEmpty()) return;
        $request = DB::table('pop_operation_requests')->where('id', $requestId)->first();
        if (!$request || !$this->active() || !$this->requesterAllowed($request)
            || $approvers->contains(fn ($a): bool => (string) $a !== $this->approverRef())) {
            throw new RuntimeException('package_total_cut_standing_policy_kill_switch');
        }
        // Only before the write: afterwards the plan no longer matches by design (the total has changed), and
        // verifying a finished run must not be refused for it.
        if ((string) $request->status !== 'approved') return;
        try {
            $plan = app(PackageTotalSessionsAdjustStrategy::class)->plan(json_decode((string) $request->parameters, true, 512, JSON_THROW_ON_ERROR), ['operation_id' => $requestId]);
        } catch (Throwable) {
            $plan = [];
        }
        if (($plan['ok'] ?? false) !== true || (array) ($plan['policy_blockers'] ?? ['plan_unreadable']) !== []) {
            throw new RuntimeException('package_total_cut_standing_policy_conditions_changed');
        }
    }

    /** Decide each undecided request of the governed operation once. Output is ids and counts only. */
    public function approvePending(PopOperationService $service, int $limit = 1): array
    {
        if (!$this->active()) return ['status' => 'disabled', 'approved' => [], 'denied' => []];
        $own = fn () => DB::table('pop_operation_requests')->where('operation_id', PackageTotalSessionsAdjustStrategy::OPERATION);
        // The executor runs one request a minute and tokens live 15 minutes: approve only when none of ours waits.
        if ($own()->where('status', 'approved')->whereExists(fn ($q) => $q->select(DB::raw(1))->from('pop_approval_events')
            ->whereColumn('operation_id', 'pop_operation_requests.id')->where('approver_role', 'policy')
            ->where('event_type', 'approved')->where('expires_at', '>', now()))->exists()) {
            return ['status' => 'waiting_for_executor', 'approved' => [], 'denied' => []];
        }
        // One lock for every decision of this rule: the daily caps are counted and taken while it is held.
        $lockName = PopLockName::for('alltrue:pop:standing-policy:package-total-cut');
        $lock = DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false);
        if ((int) ($lock->acquired ?? 0) !== 1) return ['status' => 'busy', 'approved' => [], 'denied' => []];
        $out = ['status' => 'ok', 'approved' => [], 'denied' => []];
        try {
            $pending = $own()->where('status', 'awaiting_approval')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('pop_approval_events')
                    ->whereColumn('operation_id', 'pop_operation_requests.id')->whereIn('event_type', ['approved', 'policy_denied']))
                ->oldest('created_at')->limit($limit)->get();
            foreach ($pending as $request) {
                $reasons = $this->evaluate($request);
                $service->recordPolicyDecision((string) $request->id, $this, $reasons);
                SecurityAuditEvent::append('pop.operation.policy_decision', $reasons === [] ? 'success' : 'failure', ['actor_type' => 'policy',
                    'subject_type' => 'pop_operation', 'subject_id' => (string) $request->id], ['reason_code' => implode(',', $reasons) ?: 'approved']);
                $out[$reasons === [] ? 'approved' : 'denied'][] = (string) $request->id;
            }
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
        }

        return $out;
    }

    /**
     * Clause 10: the runs this rule approved that executed in the last 7 days, ids and counts only, plus one of the
     * not-yet-checked ones picked at random for the weekly spot check (clause 11); null when none is left to check.
     * While the review is overdue the list also reaches back to every run since the last verdict: those are the runs
     * that stopped the rule, and one of them must be offered as the sample or there would be no way to clear it.
     *
     * @return array{runs: list<array<string,mixed>>, sample: ?string}
     */
    public function weeklyCorrections(): array
    {
        $runs = [];
        $executed = DB::table('pop_execution_records as x')->join('pop_operation_requests as r', 'r.id', '=', 'x.operation_id')
            ->where('r.operation_id', PackageTotalSessionsAdjustStrategy::OPERATION)->where('x.phase', 'execute')->where('x.result', 'succeeded')
            ->where('x.created_at', '>=', $this->reviewOverdue() ? ($this->lastVerdictAt() ?? '1970-01-01 00:00:00') : now()->subDays(7))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('pop_approval_events')->whereColumn('operation_id', 'r.id')
                ->where('event_type', 'approved')->where('approver_role', 'policy'))
            ->orderBy('x.created_at')->get(['r.id', 'r.parameters', 'x.payload', 'x.created_at']);
        foreach ($executed as $row) {
            $p = json_decode((string) $row->parameters, true);
            $receipt = json_decode((string) $row->payload, true);
            $verdict = DB::table('pop_approval_events')->where('operation_id', $row->id)->whereIn('event_type', self::SPOT_CHECK)->value('event_type');
            $runs[] = ['request_id' => (string) $row->id, 'campus_id' => $p['campus_id'] ?? null, 'package_id' => $p['package_id'] ?? null,
                'from_total' => data_get($receipt, 'snapshot.from_total'), 'to_total' => $receipt['to_total'] ?? null,
                'cancelled' => count((array) ($receipt['cancelled_session_ids'] ?? [])), 'executed_at' => (string) $row->created_at,
                'spot_check' => $verdict === null ? null : array_search($verdict, self::SPOT_CHECK, true)];
        }
        $unchecked = array_values(array_filter($runs, fn (array $r): bool => $r['spot_check'] === null));

        return ['runs' => $runs, 'sample' => $unchecked === [] ? null : $unchecked[random_int(0, count($unchecked) - 1)]['request_id']];
    }

    /**
     * Clause 11: store the reviewer's verdict on one run this rule approved. A `fail` is stored against the current policy
     * version, which switches the rule off at once (tripped()). One verdict per run; it is never overwritten.
     */
    public function recordSpotCheck(string $requestId, bool $correct): void
    {
        // Under the request's row lock: two reviewers recording at once cannot both find "no verdict yet".
        DB::transaction(fn () => $this->storeSpotCheck($requestId, $correct));
    }

    private function storeSpotCheck(string $requestId, bool $correct): void
    {
        DB::table('pop_operation_requests')->where('id', $requestId)->lockForUpdate()->first();
        $approval = DB::table('pop_approval_events as e')->join('pop_operation_requests as r', 'r.id', '=', 'e.operation_id')
            ->where('r.id', $requestId)->where('r.operation_id', PackageTotalSessionsAdjustStrategy::OPERATION)
            ->where('e.event_type', 'approved')->where('e.approver_role', 'policy')->first(['e.commit_sha', 'e.parameters_hash']);
        if (!$approval || !DB::table('pop_execution_records')->where('operation_id', $requestId)->where('phase', 'execute')->where('result', 'succeeded')->exists()) {
            throw new RuntimeException('spot_check_target_is_not_a_standing_run');
        }
        if (DB::table('pop_approval_events')->where('operation_id', $requestId)->whereIn('event_type', self::SPOT_CHECK)->exists()) {
            throw new RuntimeException('spot_check_already_recorded');
        }
        DB::table('pop_approval_events')->insert(['operation_id' => $requestId, 'event_type' => self::SPOT_CHECK[$correct ? 'pass' : 'fail'],
            'approval_reference' => $this->decisionReference(), 'approver' => $this->approverRef(), 'approver_role' => 'reviewer', 'approver_id' => null,
            'commit_sha' => $approval->commit_sha, 'phase' => 'spot-check', 'parameters_hash' => $approval->parameters_hash, 'token_hash' => null,
            'expires_at' => now(), 'created_at' => now()]);
        SecurityAuditEvent::append('pop.package_total_cut.spot_check', $correct ? 'success' : 'failure', ['actor_type' => 'reviewer',
            'subject_type' => 'pop_operation', 'subject_id' => $requestId], ['reason_code' => $correct ? 'correct' : 'wrong_rule_switched_off']);
    }

    /**
     * The request was drafted by a usable control-plane machine client of the same campus. A person's draft is never
     * approved by this rule: a person asks a super admin.
     */
    private function requesterAllowed(object $request): bool
    {
        if (preg_match('/^machine:api-client:([1-9][0-9]*)$/D', (string) ($request->actor ?? ''), $m) !== 1) return false;
        $client = ApiClient::query()->whereKey((int) $m[1])->first();
        $campus = json_decode((string) ($request->parameters ?? ''), true)['campus_id'] ?? null;

        return $client !== null && $client->Active === true && $client->Purpose === 'pop_control_plane'
            && array_diff(['pop:draft', 'pop:dry-run'], (array) $client->Scopes) === []
            && is_int($campus) && (int) $client->CampusID === $campus;
    }
}
