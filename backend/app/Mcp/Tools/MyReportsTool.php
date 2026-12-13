<?php

namespace App\Mcp\Tools;

use App\Services\BugReportService;
use App\Models\BugReportComment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('my_reports')]
#[Description('查自己回報的進度與最後回覆時間，不含內文，不標已讀。logged_not_done=true 表示已記錄、還沒做。resolved 是待驗收，closed 只表示結案，不能據此認定已修好。')]
#[IsReadOnly]
class MyReportsTool extends AuditedTool
{
    protected array $args = ['limit'];

    protected function run(Request $request, HttpRequest $http): array
    {
        $userId = (int) $http->attributes->get('auth_user')->id;
        $limit = min(max((int) ($request->get('limit') ?? 10), 1), 20);
        // Same call and campus rule as BugReportController::index: a campus the user has left hides its reports; super_admin passes [].
        $campusIds = $http->attributes->get('auth_role') === 'super_admin' ? [] : array_map('intval', (array) $http->attributes->get('auth_campus_ids', []));
        $rows = collect(BugReportService::listForUser($userId, $campusIds, [], $limit)['data']);
        $lastReply = BugReportComment::query()->whereIn('bug_report_id', $rows->pluck('id'))->where('is_internal_note', false)
            ->where('author_user_id', '!=', $userId)->groupBy('bug_report_id')->selectRaw('bug_report_id, MAX(created_at) as last_at')
            ->pluck('last_at', 'bug_report_id');

        return ['reports' => $rows->map(fn ($r) => [
            'id' => (int) $r['id'], 'status' => (string) $r['status'], 'logged_not_done' => (bool) $r['logged_not_done'],
            'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            'last_staff_reply_at' => isset($lastReply[$r['id']]) ? \Illuminate\Support\Carbon::parse($lastReply[$r['id']])->toIso8601String() : null,
        ])->all()];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(20)->description('最多幾筆，預設 10')];
    }
}
