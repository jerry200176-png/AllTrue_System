<?php

namespace App\Operations\Inapp;

use App\Operations\Strategies\InappReportFollowupCommentStrategy;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class FirstAnswerReview
{
    public static function required(object $request, array $parameters): bool
    {
        return $request->operation_id === InappReportFollowupCommentStrategy::OPERATION
            && ($parameters['expected_status'] ?? null) === 'new';
    }

    public static function check(object $request, string $role, ?int $approver, bool $byPolicy, Closure $preview): void
    {
        if ($byPolicy || $role !== 'super_admin' || !$approver
            || app(InappRequesterGuard::class)->attributionUserId($request) !== $approver)
            throw new RuntimeException('POP first reply requires review by the issuing super admin.');
        if (!($preview()['ok'] ?? false)) throw new RuntimeException('POP first reply requires a current preview.');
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
