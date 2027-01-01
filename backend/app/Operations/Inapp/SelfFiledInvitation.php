<?php

// ABOUTME: Recognises the confirmation invitation on a report filed and resolved by one account (#6886).
// ABOUTME: Founder 2026-12-30: such a report may time out like any other once this invitation is provable.

namespace App\Operations\Inapp;

use App\Models\{BugReport, BugReportComment, BugReportEvidence, BugReportStatusLog};
use App\Services\BugReportService;

final class SelfFiledInvitation
{
    /**
     * The account id cannot tell support from reporter here, so the comment itself must be the full invitation with both
     * outcome buttons and exactly one publication receipt. It must also be the newest public comment: whatever the account
     * says after it, even in the same second, is the reporter answering. RetestDelivery::requestedAt() validates the receipt.
     */
    public static function isLatest(BugReport $bug, ?BugReportComment $latest, BugReportStatusLog $resolve): bool
    {
        $reporter = (int) $bug->reporter_user_id;
        if (!$latest || (int) $latest->author_user_id !== $reporter || (int) $resolve->changed_by !== $reporter) return false;
        $body = (string) $latest->body;
        foreach (BugReportService::RESOLVE_REPLY_OUTCOMES as $button) {
            if (!str_contains($body, $button)) return false;
        }

        return !InappRetestReply::usesLegacyFormat($body) && BugReportService::asksForRetest($body)
            && BugReportEvidence::query()->where('bug_report_id', $bug->id)->where('evidence_type', RetestDelivery::PUBLICATION)
                ->where('metadata->comment_id', (int) $latest->id)->count() === 1;
    }
}
