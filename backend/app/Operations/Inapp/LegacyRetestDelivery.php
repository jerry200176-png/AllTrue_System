<?php

namespace App\Operations\Inapp;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\BugReportStatusLog;
use App\Operations\Strategies\InappReportResolveAfterDeployStrategy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** A former internal note has no public-since timestamp. Its wording alone cannot start a timeout. */
final class LegacyRetestDelivery
{
    public static function verifiedAt(BugReport $bug, BugReportComment $comment, BugReportStatusLog $resolve): ?Carbon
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
