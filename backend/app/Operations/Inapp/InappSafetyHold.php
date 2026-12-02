<?php

namespace App\Operations\Inapp;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\User;
use App\Services\BugSafetyScreen;

/**
 * Whether automation must leave a report to a person (`safety_review_required`), and the Founder's way out of a false match.
 *
 * BugSafetyScreen holds a report on its wording alone, so an ordinary request can match (in-app #625: "put the lesson numbers in date
 * order" read as a lesson-count change). A super admin who has read the report releases it with an internal note matching
 * RELEASE_PATTERN. Only a super admin can write an internal note (BugReportController::addComment), and no automation writes one. The
 * release covers what the person read: the title, the description and the reporter's comments up to the last comment id that was
 * on the person's screen (carried in the note). Anything newer, including a comment that arrived before the click, is screened again.
 */
final class InappSafetyHold
{
    /** Body of a release note: the marker plus the id of the last comment the person had on screen (0 = none). */
    public const RELEASE_PATTERN = '/^\[safety_release:(\d{1,18})\]$/';

    public static function held(BugReport $bug): bool
    {
        $seen = self::releasedThroughCommentId($bug);
        $own = BugReportComment::query()->where('bug_report_id', $bug->getKey())->where('author_user_id', $bug->getAttribute('reporter_user_id'))
            ->when($seen !== null, fn ($q) => $q->where('id', '>', $seen))->get();
        // A reply automation wrote under the same account (a super admin reporting through the shared support user) is not the reporter's
        // text: in-app #619/#620 were held by our own "please do not adjust the lesson count" reply. Only receipt-proven comments are dropped.
        $ours = InappSupportCommentOrigin::ids($bug, $own);
        $own = $own->reject(fn (BugReportComment $c) => isset($ours[(int) $c->id]))->pluck('body')->all();

        return BugSafetyScreen::screenReport($seen === null ? $bug->title : null, $seen === null ? $bug->description : null, $own)['flagged'];
    }

    /** The comment id the latest release covers, when its author is an active super admin now; null = no release. */
    public static function releasedThroughCommentId(BugReport $bug): ?int
    {
        $note = BugReportComment::query()->where('bug_report_id', $bug->getKey())->where('is_internal_note', true)
            ->where('body', 'like', '[safety_release:%')->latest('id')->first(['id', 'author_user_id', 'body']);
        if (!$note || preg_match(self::RELEASE_PATTERN, (string) $note->body, $m) !== 1) return null;
        $author = User::query()->find($note->author_user_id);

        // Never past the note itself: a typed-in future id cannot pre-approve comments nobody has read.
        return $author instanceof User && $author->type === 'S' && !in_array(strtolower(trim((string) $author->status)), ['inactive', 'suspended'], true)
            ? min((int) $m[1], (int) $note->id) : null;
    }
}
