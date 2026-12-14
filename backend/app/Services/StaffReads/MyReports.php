<?php

namespace App\Services\StaffReads;

use App\Models\BugReportComment;
use App\Operations\Inapp\InappSupportCommentOrigin;
use App\Services\BugReportService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;

final class MyReports implements ReadOperation
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 20;

    public function read(Request $actor, array $input): array
    {
        $userId = (int) $actor->attributes->get('auth_user')->id;
        $limit = min(max((int) ($input['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
        // listForUser treats [] as all campuses. Only the super admin may use that convention.
        $all = $actor->attributes->get('auth_role') === 'super_admin';
        $campusIds = $all ? [] : array_map('intval', (array) $actor->attributes->get('auth_campus_ids', []));
        if (!$all && $campusIds === []) {
            return ['has_more' => false, 'reports' => []];
        }
        $page = BugReportService::listForUser($userId, $campusIds, [], $limit, page: 1);
        $rows = collect($page['data']);
        $lastReply = $this->lastStaffReplies($rows->pluck('id')->all(), $userId);

        return ['has_more' => $page['last_page'] > 1, 'reports' => $rows->map(fn ($r) => [
            'id' => (int) $r['id'], 'status' => (string) $r['status'], 'logged_not_done' => (bool) $r['logged_not_done'],
            'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            'last_staff_reply_at' => isset($lastReply[$r['id']]) ? \Illuminate\Support\Carbon::parse($lastReply[$r['id']])->toIso8601String() : null,
        ])->all()];
    }

    /**
     * Only consult the public comments on the caller's already scoped page. A staff member can
     * be the reporter too. Use the same evidence as the detail view, never the reply text alone.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function lastStaffReplies(array $ids, int $userId): array
    {
        $public = BugReportComment::query()->whereIn('bug_report_id', $ids)->where('is_internal_note', false);
        $last = (clone $public)->where('author_user_id', '!=', $userId)
            ->groupBy('bug_report_id')->selectRaw('bug_report_id, MAX(created_at) as last_at')
            ->pluck('last_at', 'bug_report_id')->all();

        // An older acknowledgement cannot replace a later staff reply. Limit proof work per batch.
        $public->where('author_user_id', $userId)->with('bugReport:id,CampusID,reporter_user_id')
            ->chunkById(100, static function ($batch) use (&$last, $userId) {
                foreach ($batch->groupBy('bug_report_id') as $id => $mine) {
                    $report = $mine->first()->bugReport;
                    if (!$report || (int) $report->reporter_user_id !== $userId) {
                        continue;
                    }
                    $newer = $mine->filter(static fn ($comment) => !isset($last[$id]) || $comment->created_at->gt($last[$id]));
                    if ($newer->isEmpty()) {
                        continue;
                    }
                    $support = InappSupportCommentOrigin::ids($report, $newer);
                    $at = $newer->filter(static fn ($comment) => isset($support[$comment->id]))->max('created_at');
                    if ($at !== null) {
                        $last[$id] = $at->toDateTimeString();
                    }
                }
            });

        return $last;
    }

    public function input(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::DEFAULT_LIMIT)];
    }

    public function output(JsonSchema $schema): array
    {
        return ['has_more' => $schema->boolean()->required(), 'reports' => $schema->array()->max(self::MAX_LIMIT)->items($schema->object([
            'id' => $schema->integer()->required(),
            'status' => $schema->string()->required(),
            'logged_not_done' => $schema->boolean()->required(),
            'created_at' => $schema->string()->nullable()->required(),
            'updated_at' => $schema->string()->nullable()->required(),
            'last_staff_reply_at' => $schema->string()->nullable()->required(),
        ])->withoutAdditionalProperties())->required()];
    }
}
