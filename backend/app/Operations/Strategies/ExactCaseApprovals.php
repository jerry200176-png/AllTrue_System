<?php

namespace App\Operations\Strategies;

use Carbon\Carbon;

final class ExactCaseApprovals
{
    public static function requiredFor(string $operationId): bool
    {
        return in_array($operationId, [ExactPackageSubjectCorrectionStrategy::REF, MisfiledAssessmentCorrection::REF], true);
    }

    /** @param array<string,mixed> $parameters */
    public static function beforeApproval(object $request, array $parameters): void
    {
        if ($request->operation_id === MisfiledAssessmentCorrection::REF) {
            app(MisfiledAssessmentCorrection::class)->assertCurrentApproval($request, $parameters);
        }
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
}
