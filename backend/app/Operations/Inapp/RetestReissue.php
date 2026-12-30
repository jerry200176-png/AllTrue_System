<?php
// ABOUTME: #6886 — rules for reissuing a retest invitation on a report that is already resolved.
// ABOUTME: Adds refusals only; the invitation predicate and the reporter-timeout list stay the single authorities.

namespace App\Operations\Inapp;

use App\Models\{BugReport, BugReportComment, BugReportStatusLog};
use App\Services\BugReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** A resolved report whose latest support reply invites nobody never reaches the reporter timeout. */
final class RetestReissue
{
    public const STATUS = 'resolved';
    public const HUMAN_REVIEW = 'retest_reissue_requires_human_review';

    /** The same reply rules as the resolve itself. A legacy template only counts with its resolve receipt, which a reissue lacks. */
    public static function replyViolations(string $reply, string $issueUrl): array
    {
        $errors = InappReportReplyGuard::violations($reply, $issueUrl, true);
        if (InappRetestReply::usesLegacyFormat($reply)) $errors[] = 'reply_legacy_retest_format';

        return $errors;
    }

    /**
     * Why this resolved report cannot take a reissued invitation; [] allows. Reads the same sources as
     * BugReportService::listEligibleForReporterTimeout() (strict mode), so a reissue is only sent when it can start that clock.
     * @return list<string>
     */
    public static function blockers(BugReport $bug): array
    {
        $id = (int) $bug->getKey();
        $resolve = BugReportStatusLog::query()->where('bug_report_id', $id)->where('to_status', self::STATUS)->orderByDesc('id')->first();
        $resolvedAt = Carbon::make($resolve?->created_at);
        if (!$resolve || $resolvedAt === null) return ['resolve_record_missing'];
        $errors = [];
        if (!str_contains((string) ($resolve->note ?? ''), BugReportService::RESOLUTION_EVIDENCE_MARKER)
            && !BugReportService::hasValidAppendOnlyResolutionEvidence($id, $resolvedAt)) $errors[] = 'resolution_evidence_missing';
        [$public, $publications] = RetestDelivery::publicReplies($bug, $resolvedAt->copy()->subDay());
        $support = InappSupportCommentOrigin::ids($bug, $public);
        $reporter = (int) $bug->getAttribute('reporter_user_id');
        $fromReporter = static fn (BugReportComment $c): bool => (int) $c->author_user_id === $reporter && !isset($support[$c->id]);
        // The reporter already answered the resolve: that needs a reply from a person, and the timeout would never fire anyway.
        if ($public->contains(static fn (BugReportComment $c): bool => $fromReporter($c)
            && ($publications[$c->id]->verified_at ?? $c->created_at)->gte($resolvedAt))) $errors[] = 'reporter_reply_pending';
        $latest = $public->first(static fn (BugReportComment $c): bool => !$fromReporter($c));
        if ($latest && BugReportService::asksForRetest((string) $latest->getAttribute('body'))
            && RetestDelivery::requestedAt($bug, $latest, $resolve, $publications[$latest->id] ?? null) !== null) {
            $errors[] = 'retest_invitation_already_pending';
        }

        return $errors;
    }

    /** Called inside the report transaction. A standing-policy approval never sends a reissue. */
    public static function requireHumanApproval(object $request, int $actor): void
    {
        $human = DB::table('pop_approval_events')->where('operation_id', $request->id)
            ->where('event_type', 'approved')->where('approver_role', 'super_admin')->where('approver_id', $actor)
            ->where('expires_at', '>', now())->sharedLock()->first();
        if (!$human || InappStandingPolicy::policyApprovers((string) $request->id)->isNotEmpty())
            throw new RuntimeException('inapp_followup_human_review_required');
    }

    /** True when the existing timeout list will pick this report up once the minimum wait has passed. */
    public static function clockStarted(int $bugId): bool
    {
        $days = BugReportService::REPORTER_TIMEOUT_MIN_DAYS;

        return in_array($bugId, array_column(
            BugReportService::listEligibleForReporterTimeout($days, Carbon::now()->addDays($days)->addMinute()), 'bug_id'), true);
    }
}
