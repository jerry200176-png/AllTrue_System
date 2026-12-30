<?php

namespace App\Operations\Inapp;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\BugReportEvidence;
use App\Models\BugReportStatusLog;
use App\Operations\Strategies\InappReportResolveAfterDeployStrategy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Publication time is separate from the original timestamp bound to native authorship receipts. */
final class RetestDelivery
{
    private const PUBLICATION = 'comment_publication';

    /** The caller holds the parent lock through both the public write and this private receipt. */
    public static function record(BugReport $bug, BugReportComment $comment, int $actor): void
    {
        if (DB::transactionLevel() < 1 || $comment->is_internal_note !== false
            || (int) $comment->getAttribute('bug_report_id') !== (int) $bug->getKey()
            || (!$comment->wasRecentlyCreated && !$comment->wasChanged('is_internal_note'))) {
            throw new \LogicException('Publication must share the transaction that made this comment public.');
        }
        // A reveal can follow a higher-ID comment within the same DB second.
        $through = $comment->wasRecentlyCreated ? $comment->getKey() : $bug->comments()->latest('id')->lockForUpdate()->value('id');
        $now = Carbon::now();
        $receipt = BugReportEvidence::query()->create([
            'bug_report_id' => $bug->getKey(), 'evidence_type' => self::PUBLICATION,
            'verified_by' => $actor, 'verified_at' => $now, 'created_at' => $now,
            'metadata' => [
                'comment_id' => (int) $comment->getKey(), 'through_id' => (int) $through, 'campus_id' => (int) $bug->CampusID,
                'author_id' => (int) $comment->getAttribute('author_user_id'), 'created' => $comment->getRawOriginal('created_at'),
                'body_sha256' => hash('sha256', (string) $comment->getAttribute('body')),
            ],
        ]);
        if (!$receipt->exists) throw new \LogicException('Comment publication was not recorded.');
    }

    /** Locate the latest receipt for this reply. The scheduler validates it with requestedAt(). */
    public static function publicationFor(BugReportComment $reply): ?BugReportEvidence
    {
        return BugReportEvidence::query()->where('bug_report_id', $reply->bug_report_id)
            ->where('evidence_type', self::PUBLICATION)
            ->where('metadata->comment_id', (int) $reply->getKey())->latest('id')->first();
    }

    /** @return array{\Illuminate\Support\Collection<int,BugReportComment>,array<int,BugReportEvidence>} */
    public static function publicReplies(BugReport $bug, ?Carbon $from = null, bool $lock = false): array
    {
        $events = $bug->evidence()->where('evidence_type', self::PUBLICATION)->orderBy('id');
        $public = $bug->comments()->where('is_internal_note', false);
        if ($lock) {
            $public->lockForUpdate();
            $events->lockForUpdate();
        }
        $byId = $events->get()->keyBy('metadata.comment_id')->all();
        if ($from) {
            $public->where(fn ($q) => $q->where('created_at', '>=', $from)->orWhereIn('id', array_keys($byId)));
        }
        $comments = $public->get()->filter(static fn (BugReportComment $c) =>
            !$from || ($byId[$c->id]->verified_at ?? $c->created_at)->gte($from));
        return [$comments->sortByDesc(static fn (BugReportComment $c) => [
            ($byId[$c->id]->verified_at ?? $c->created_at)->getTimestamp(),
            $byId[$c->id]->metadata['through_id'] ?? (int) $c->id, $byId[$c->id]->id ?? 0,
        ]), $byId];
    }

    public static function requestedAt(BugReport $bug, BugReportComment $comment, BugReportStatusLog $resolve, ?BugReportEvidence $event): ?Carbon
    {
        // Old public flags cannot distinguish a posted reply from a draft revealed yesterday.
        // An exact POP verification is still required for a legacy template, even after a reveal.
        if (!$event) return self::verifiedAt($bug, $comment, $resolve);
        $m = $event->getAttribute('metadata');
        $at = $event->verified_at;
        if (!$at || !$at->equalTo($event->getAttribute('created_at')) || $at->lt($comment->created_at)
            || ($m['campus_id'] ?? null) !== (int) $bug->CampusID || ($m['comment_id'] ?? null) !== (int) $comment->getKey()
            || !is_int($m['through_id'] ?? null) || $m['through_id'] < $comment->getKey()
            || ($m['author_id'] ?? null) !== (int) $comment->getAttribute('author_user_id')
            || ($m['created'] ?? null) !== $comment->getRawOriginal('created_at')
            || ($m['body_sha256'] ?? null) !== hash('sha256', (string) $comment->getAttribute('body'))) return null;
        // Detail shows public replies in ID order. A reveal above the last displayed reply cannot supersede it.
        if ($m['through_id'] > $comment->getKey() && $bug->comments()->where('is_internal_note', false)
            ->where('id', '>', $comment->getKey())->exists()) return null;
        if (!InappRetestReply::usesLegacyFormat((string) $comment->getAttribute('body'))) return $at;
        $checked = self::verifiedAt($bug, $comment, $resolve);

        return $checked ? $checked->max($at) : null;
    }

    private static function verifiedAt(BugReport $bug, BugReportComment $comment, BugReportStatusLog $resolve): ?Carbon
    {
        // This producer inserts a fresh public reply and resolves in the same transaction.
        // The latest public reply cannot be hidden while that resolve remains in effect.
        $origin = InappSupportCommentOrigin::receipts($bug, [$comment])[$comment->id] ?? null;
        $operation = InappReportResolveAfterDeployStrategy::OPERATION;
        $id = $origin['receipt']['operation_id'] ?? null;
        if (!$origin || $origin['operation'] !== $operation || !is_string($id)
            || ($origin['receipt']['status'] ?? null) !== 'resolved' || $comment->is_internal_note !== false
            || (int) $resolve->changed_by !== (int) $comment->author_user_id
            || !str_ends_with((string) $resolve->note, "\npop $operation $id")) return null;

        try {
            // Use the successful post-write verification, never just the draft's creation time.
            $events = DB::table('pop_execution_records')->where('operation_id', $id)
                ->whereIn('phase', ['execute', 'verify'])->get();
            $execute = $events->firstWhere('phase', 'execute');
            $verify = $events->firstWhere('phase', 'verify');
            if ($events->count() !== 2 || !$execute || !$verify || $execute->result !== 'succeeded'
                || $execute->execution_id !== $origin['receipt']['execution_id'] || $verify->result !== 'succeeded'
                || !is_string($execute->created_at) || !is_string($verify->created_at)) return null;

            $resolved = $resolve->getAttribute('created_at');
            $posted = $comment->getAttribute('created_at');
            if (!($resolved instanceof Carbon) || !($posted instanceof Carbon)) return null;
            $sent = Carbon::createFromFormat('Y-m-d H:i:s', $execute->created_at);
            $checked = Carbon::createFromFormat('Y-m-d H:i:s', $verify->created_at);
            if ($sent->toDateTimeString() !== $execute->created_at || $checked->toDateTimeString() !== $verify->created_at
                || $sent->lt($resolved) || $sent->lt($posted) || $checked->lt($sent)) return null;

            return $checked;
        } catch (Throwable) {
            return null;
        }
    }
}
