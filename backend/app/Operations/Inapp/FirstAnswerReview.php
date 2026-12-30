<?php

namespace App\Operations\Inapp;

use App\Console\Commands\BugAutoIntakeCommand;
use App\Operations\Strategies\InappReportFollowupCommentStrategy;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FirstAnswerReview
{
    public const INTAKE_MESSAGES = [BugAutoIntakeCommand::ACK_TEXT, BugAutoIntakeCommand::SAFETY_ACK_TEXT];

    /** True for the replies that need the issuing super admin when a person approves them. A reissue may use the standing policy instead. */
    public static function required(object $request, array $parameters): bool
    {
        return $request->operation_id === InappReportFollowupCommentStrategy::OPERATION
            && in_array($parameters['expected_status'] ?? null, ['new', 'resolved'], true);
    }

    public static function check(object $request, string $role, ?int $approver, bool $byPolicy, Closure $preview): void
    {
        // InappStandingPolicy::evaluate() has just run the same preview and every policy check.
        if ($byPolicy && self::allowsStandingApproval($request)) return;
        if ($byPolicy || $role !== 'super_admin' || !$approver
            || app(InappRequesterGuard::class)->attributionUserId($request) !== $approver)
            throw new RuntimeException('POP first reply or retest reissue requires review by the issuing super admin.');
        if (!($preview()['ok'] ?? false)) throw new RuntimeException('POP first reply or retest reissue requires a current preview.');
    }

    /** Founder 2026-12-30 (#6886): only a replacement confirmation invitation, never a first answer. */
    private static function allowsStandingApproval(object $request): bool
    {
        return (json_decode((string) $request->parameters, true)['expected_status'] ?? null) === 'resolved';
    }

    public static function hasExplanation(string $reply, string $url): bool
    {
        $message = str_replace([$url, '追蹤進度', '追蹤連結', '追蹤', ...self::INTAKE_MESSAGES], '', $reply);
        $words = preg_replace('/[^\p{L}\p{N}]/u', '', $message);
        return $words !== null && !in_array($words, ['', '收到', '已收到', '處理中', '正在查'], true);
    }

    /** Called inside the report transaction. Order follows the existing manual answer review. */
    public static function requireLiveApproval(object $request, int $actor, int $campusId): void
    {
        $client = InappAgentClients::forActor((string) $request->actor, lock: true);
        if (!$client || InappAgentClients::denial($client, lockIssuer: true) !== null
            || (int) $client->IssuedByUserID !== $actor || !in_array($campusId, InappAgentClients::campusIds($client), true))
            throw new RuntimeException('inapp_followup_requester_changed');

        // The caller has already checked the policy kill switches; this adds expiry and the live requester above.
        if (self::allowsStandingApproval($request) && DB::table('pop_approval_events')->where('operation_id', $request->id)
            ->where('event_type', 'approved')->where('approver_role', 'policy')
            ->where('expires_at', '>', now())->sharedLock()->exists()) return;

        $human = DB::table('pop_approval_events')->where('operation_id', $request->id)
            ->where('event_type', 'approved')->where('approver_role', 'super_admin')->where('approver_id', $actor)
            ->where('expires_at', '>', now())->sharedLock()->first();
        if (!$human || InappStandingPolicy::policyApprovers($request->id)->isNotEmpty())
            throw new RuntimeException('inapp_followup_human_review_required');
    }

    /** Keep the policy's daily counter and this human approval serialized on the same write connection. */
    public static function transaction(bool $firstReply, Closure $record): array
    {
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
}
