<?php

namespace App\Operations\Inapp;

use App\Models\{BugReport, BugReportComment, BugReportStatusLog};
use App\Services\BugReportService;
use Carbon\Carbon;

/** Reuse the scheduler's eligibility rules. A replacement never backdates a deadline. */
final class RetestReissue
{
    public static function blockers(BugReport $bug): array
    {
        $log = BugReportStatusLog::where('bug_report_id', $bug->id)->where('to_status', 'resolved')->latest('id')->first();
        $resolved = Carbon::make($log?->created_at);
        if (!$log || !$resolved || $resolved->isFuture()
            || (!str_contains((string) $log->note, BugReportService::RESOLUTION_EVIDENCE_MARKER)
                && !BugReportService::hasValidAppendOnlyResolutionEvidence((int) $bug->id, $resolved))) {
            return ['resolve_evidence_missing'];
        }
        [$public, $events] = RetestDelivery::publicReplies($bug, $resolved->copy()->subDay());
        $support = InappSupportCommentOrigin::ids($bug, $public);
        $latest = null;
        foreach ($public as $comment) {
            if ((int) $comment->author_user_id === (int) $bug->reporter_user_id && !isset($support[$comment->id])) {
                if (($events[$comment->id]->verified_at ?? $comment->created_at)->gte($resolved)) {
                    return ['reporter_reply_pending'];
                }
                continue;
            }
            $latest ??= $comment;
        }
        if ($latest && BugReportService::asksForRetest((string) $latest->body)
            && RetestDelivery::requestedAt($bug, $latest, $log, $events[$latest->id] ?? null)) {
            return ['retest_already_invited'];
        }
        return [];
    }

    public static function verified(int $bugId, BugReportComment $reply): bool
    {
        $days = BugReportService::REPORTER_TIMEOUT_MIN_DAYS;
        $receipt = RetestDelivery::publicationFor($reply);
        $published = $receipt?->verified_at;
        if (!$receipt || !$published || $published->isFuture()) return false;
        $eligible = BugReportService::listEligibleForReporterTimeout(
            $days, $published->copy()->addDays($days), onlyBugId: $bugId, onlyPublicationId: (int) $receipt->getKey()
        );
        foreach ($eligible as $item) {
            if ($item['bug_id'] === $bugId) {
                return $published->equalTo(Carbon::parse($item['retest_requested_at']));
            }
        }
        return false;
    }
}
