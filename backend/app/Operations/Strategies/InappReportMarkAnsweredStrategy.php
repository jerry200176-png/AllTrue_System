<?php

namespace App\Operations\Strategies;

use App\Models\{BugReport, BugReportComment, BugReportStatusLog};
use App\Operations\Inapp\{InappAgentClients, InappReportReplyGuard, InappReportResolveEvidence, InappSafetyHold, InappStandingPolicy};
use App\Services\BugReportService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** #6159. Reconcile an existing staff answer after human review. Never post or attribute a new message. */
final class InappReportMarkAnsweredStrategy
{
    public const OPERATION = 'inapp-report-mark-answered';

    // Founder 2026-12-15. These are references to two existing closes, never permission for a new case.
    // report => [campus, issue, original close, original comment]
    private const CASES = [
        384 => [9, 3774, 1304, 918],
        458 => [15, 4789, 1652, 1268],
    ];

    public function __construct(private readonly InappReportResolveEvidence $evidence) {}

    /** Limit draft and dry-run (including cached receipts) to this request's active in-app client. */
    public static function requireRequester(string $actor, ?string $role, array $parameters, ?string $owner = null, bool $lock = false): int
    {
        $client = $role === 'pop_machine' ? InappAgentClients::forActor($actor, $lock) : null;
        if (($owner !== null && $actor !== $owner) || !$client || InappAgentClients::denial($client, $lock) !== null
            || !in_array($parameters['campus_id'] ?? null, InappAgentClients::campusIds($client), true)) {
            throw new RuntimeException('POP answer request outside the actor scope.');
        }

        return $client->ExpiresAt->timestamp ?? 0;
    }

    /** Ignore only a known retired key. Unknown actors and temporary restrictions still fail closed. */
    public static function retiredRequester(string $actor): bool
    {
        $client = InappAgentClients::forActor($actor);

        return $client !== null && ($client->Active === false || ($client->ExpiresAt !== null && !$client->ExpiresAt->isFuture()));
    }

    /** Look up nothing about any other report, even when a caller substitutes a campus. */
    public static function isOriginalCase(array $p): bool
    {
        $case = is_int($p['bug_id'] ?? null) ? self::CASES[$p['bug_id']] ?? null : null;

        return $case !== null && ($p['campus_id'] ?? null) === $case[0]
            && ($p['github_issue_url'] ?? null) === 'https://github.com/'.config('pop_inapp.github_repo').'/issues/'.$case[1]
            && ($p['answer_comment_id'] ?? null) === $case[3];
    }

    /** The authenticated detail response carries the proof. A generic approval has no such proof. */
    public static function reviewProof(int $reviewer, string $requestId, string $sha, string $digest, ?string $presented): string
    {
        $claims = [self::OPERATION, $reviewer, $requestId, $sha, $digest];
        if ($presented === null) {
            return Crypt::encryptString(json_encode([$claims, now()->addMinutes(15)->timestamp], JSON_THROW_ON_ERROR));
        }
        try {
            $review = json_decode(Crypt::decryptString($presented), true);
            if (($review[0] ?? null) === $claims && is_int($review[1] ?? null) && $review[1] > now()->timestamp) {
                return $presented;
            }
        } catch (DecryptException) {
            // Deliberately indistinguishable from an expired or superseded review.
        }
        throw new RuntimeException('Answer review requires a fresh preview.');
    }

    public static function allowsReviewer(BugReport $bug, int $actor, bool $lock = false): bool
    {
        return ((int) $bug->reporter_user_id !== $actor || (int) $bug->id === 458)
            && \App\Models\User::whereKey($actor)->where('type', 'S')
                ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['inactive', 'suspended']))
                ->when($lock, fn ($q) => $q->sharedLock())->first(['id']) !== null;
    }

    public function plan(array $p, array $context = []): array
    {
        if (!self::isOriginalCase($p)) return ['ok' => false, 'errors' => ['historical_case_mismatch']];
        $bug = BugReport::find($p['bug_id']);
        $plan = $this->localPlan($bug, $p);
        if ($plan['ok'] && !$this->evidence->issueOwnsReport((int) basename($p['github_issue_url']), $p['bug_id'], completed: true)) {
            $plan['ok'] = false;
            $plan['errors'][] = 'completed_issue_not_verified';
        }

        return $plan;
    }

    /** Keep text in the existing comment. POP plans, approvals and receipts bind IDs and the body hash only. */
    private function localPlan(?BugReport $bug, array $p): array
    {
        $refuse = static fn (string $error) => ['ok' => false, 'errors' => [$error]];
        if (!$bug) return $refuse('report_missing');
        if (!is_string($p['request_id'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9-]{2,63}$/D', $p['request_id'])) return $refuse('request_id_invalid');
        if ((int) $bug->getAttribute('CampusID') !== ($p['campus_id'] ?? null)) return $refuse('report_outside_campus');
        $id = (int) $bug->id;
        $url = $p['github_issue_url'] ?? null;
        if (!self::isOriginalCase($p)) return $refuse('historical_case_mismatch');
        $close = BugReportService::shippableLoggedClose($id, $url);
        if (!$close || $bug->getRawOriginal('status') !== 'closed' || !BugReportService::loggedNotDoneIds([$id])) return $refuse('not_pending');
        if (self::CASES[$id][2] !== $close['id']) {
            return $refuse('historical_case_mismatch');
        }
        if (InappSafetyHold::held($bug)) return $refuse('safety_review_required');

        // The historical workflow chose an approved UserCampus administrator. That identity
        // supplies evidence only. It grants no access to the case or its approval.
        // An ordinary follow-up, the intake receipt or a self-attributed comment cannot stand in for it.
        $log = BugReportStatusLog::find($close['id']);
        $answer = BugReportComment::where('bug_report_id', $id)->where('is_internal_note', false)->latest('id')->first();
        if (!$answer || (int) $answer->id !== ($p['answer_comment_id'] ?? null)
            || (int) $answer->author_user_id === (int) $bug->reporter_user_id
            || !$log || (int) $log->changed_by !== (int) $answer->author_user_id
            || !$log->changedByUser()->where('type', 'A')->where('status', 'active')->exists()
            || !\App\Models\UserCampus::where('UserID', $log->changed_by)->where('Admin', 1)->where('Approved', 1)->exists()
            || !$log->created_at || !$answer->created_at->equalTo($log->created_at)
            || !preg_match('~'.preg_quote($url, '~').'(?![0-9a-zA-Z_/#?-])~', (string) $answer->body)
            || trim((string) $answer->body) === InappReportReplyGuard::loggedReceipt($url)
            || trim(str_replace($url, '', (string) $answer->body)) === '') return $refuse('staff_answer_not_verified');

        $binding = ['bug_id' => $id, 'campus_id' => $p['campus_id'], 'issue_url' => $url, 'close_id' => $close['id'],
            'answer_comment_id' => (int) $answer->id, 'author_id' => (int) $answer->author_user_id,
            'answer_sha256' => hash('sha256', $answer->body)];

        return ['ok' => true, 'errors' => [], ...$binding, 'digest' => hash('sha256', json_encode([self::OPERATION, (int) $bug->reporter_user_id, $binding], JSON_THROW_ON_ERROR))];
    }

    public function matchesReview(BugReport $bug, array $p, array $review): bool
    {
        $current = $this->localPlan($bug, $p);

        return $current['ok'] && ($review['ok'] ?? false) === true && $current['digest'] === ($review['digest'] ?? null);
    }

    public function execute(array $plan, array $context): array
    {
        $request = DB::table('pop_operation_requests')->where('id', $context['operation_id'] ?? '')
            ->where('operation_id', self::OPERATION)->where('strategy_id', self::class)->first();
        if (!$request || ($plan['ok'] ?? false) !== true) throw new RuntimeException('inapp_answer_not_ready');
        $p = json_decode($request->parameters, true, 512, JSON_THROW_ON_ERROR);
        $actor = InappStandingPolicy::attributionUserId($request);
        $receipt = DB::table('pop_execution_records')->where('operation_id', $request->id)
            ->where('phase', 'dry-run')->orderByDesc('attempt_no')->first();
        $review = $receipt?->result === 'succeeded' ? (json_decode($receipt->payload, true)['plan'] ?? []) : [];

        return DB::transaction(function () use ($actor, $p, $review, $plan, $request): array {
            $bug = BugReport::whereKey($p['bug_id'])->lockForUpdate()->first();
            // Same lock order as approval. A concurrent revoke must win before our check or wait until commit.
            $expiry = self::requireRequester($request->actor, 'pop_machine', $p, lock: true);
            if (!$bug || !self::allowsReviewer($bug, $actor, lock: true) || ($review['digest'] ?? null) !== ($plan['digest'] ?? null)
                || !$this->matchesReview($bug, $p, $review)) {
                return ['ok' => false, 'errors' => ['inapp_answer_changed']];
            }
            // The runner validated the signature before GitHub I/O. Exactly one human grant can authorize this request.
            $grant = DB::table('pop_approval_events')->where('operation_id', $request->id)
                ->where('approver_id', $actor)->where('approver_role', 'super_admin')->where('event_type', 'approved')
                ->where('phase', 'execute')->where('token_hash', '<>', '')->lockForUpdate()->sole(['expires_at']);
            $expiry = min($expiry, \Carbon\Carbon::parse($grant->expires_at)->timestamp);
            if (now()->timestamp >= $expiry) throw new RuntimeException('inapp_answer_authorization_expired');

            $marker = ['kind' => 'answered', 'engineering_required' => false, 'github_issue_url' => $p['github_issue_url'],
                'github_pr_url' => null, 'self_filed' => (int) $bug->reporter_user_id === $actor,
                'answer_comment_id' => $p['answer_comment_id'], 'recorded_at' => now()->toIso8601String()];
            $log = BugReportStatusLog::create(['bug_report_id' => $p['bug_id'], 'changed_by' => $actor,
                'from_status' => 'closed', 'to_status' => 'closed', 'created_at' => now(),
                'note' => BugReportService::DISPOSITION_MARKER.json_encode($marker, JSON_THROW_ON_ERROR)
                    ."\n".BugReportService::CLOSED_AS_LOGGED_NOTE."\n已回答"]);

            // An insert can itself wait. Abort the transaction instead of leaving an unauthorized marker.
            if (now()->timestamp >= $expiry) throw new RuntimeException('inapp_answer_authorization_expired');

            return [...$plan, 'answer_log_id' => (int) $log->id, 'reviewer_id' => $actor];
        });
    }

    public function verify(array $plan, array $result): array
    {
        $id = (int) ($result['bug_id'] ?? 0);
        $close = BugReportService::latestLoggedClose($id);
        $answer = BugReportComment::where('bug_report_id', $id)->where('is_internal_note', false)->latest('id')->first();
        $ok = ($result['ok'] ?? false) === true && BugReport::whereKey($id)->value('status') === 'closed'
            && ($close['id'] ?? null) === ($result['answer_log_id'] ?? false)
            && ($close['disposition']['kind'] ?? null) === 'answered'
            && ($close['disposition']['answer_comment_id'] ?? null) === ($result['answer_comment_id'] ?? false)
            && ($close['disposition']['github_issue_url'] ?? null) === ($result['issue_url'] ?? false)
            && !BugReportService::loggedNotDoneIds([$id]) && $answer
            && (int) $answer->id === ($result['answer_comment_id'] ?? null)
            && (int) $answer->author_user_id === ($result['author_id'] ?? null)
            && hash('sha256', $answer->body) === ($result['answer_sha256'] ?? null);

        return ['ok' => $ok, 'errors' => $ok ? [] : ['answer_not_verified'], 'checks' => ['answered', 'same_public_answer', 'left_logged_list']];
    }

    public function rollback(array $snapshot, array $context): array
    {
        return ['ok' => false, 'errors' => ['not_reversible']];
    }
}
