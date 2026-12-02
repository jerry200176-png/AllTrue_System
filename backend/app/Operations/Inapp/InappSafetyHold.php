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
 * order" read as a lesson-count change). A super admin who has read the report releases it with an internal note whose whole body is
 * RELEASE_NOTE. Only a super admin can write an internal note (BugReportController::addComment), and no automation writes one. The
 * release covers what the person read: the title, the description and the reporter's comments up to that note. Anything the reporter
 * adds afterwards is screened again.
 */
final class InappSafetyHold
{
    public const RELEASE_NOTE = '[safety_release]';

    public static function held(BugReport $bug): bool
    {
        $released = self::releaseCommentId($bug);
        $own = BugReportComment::query()->where('bug_report_id', $bug->getKey())->where('author_user_id', $bug->getAttribute('reporter_user_id'))
            ->when($released !== null, fn ($q) => $q->where('id', '>', $released))->pluck('body')->all();

        return BugSafetyScreen::screenReport($released === null ? $bug->title : null, $released === null ? $bug->description : null, $own)['flagged'];
    }

    /** The latest release note written by a user who is an active super admin now, or null. */
    public static function releaseCommentId(BugReport $bug): ?int
    {
        $note = BugReportComment::query()->where('bug_report_id', $bug->getKey())->where('is_internal_note', true)
            ->where('body', self::RELEASE_NOTE)->latest('id')->first(['id', 'author_user_id']);
        $author = $note ? User::query()->find($note->author_user_id) : null;

        return $author instanceof User && $author->type === 'S' && !in_array(strtolower(trim((string) $author->status)), ['inactive', 'suspended'], true) ? (int) $note->id : null;
    }
}
