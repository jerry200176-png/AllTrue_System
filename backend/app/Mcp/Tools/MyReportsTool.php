<?php

namespace App\Mcp\Tools;

use App\Models\BugReport;
use App\Models\BugReportComment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('my_reports')]
#[Description('使用者自己在系統內送出的意見與回報：編號、處理狀態、送出與更新時間、客服最後回覆時間。只有自己的，不含內容。')]
#[IsReadOnly]
class MyReportsTool extends AuditedTool
{
    protected function run(Request $request, HttpRequest $http): array
    {
        $userId = (int) $http->attributes->get('auth_user')->id;
        $limit = min(max((int) ($request->get('limit') ?? 10), 1), 20);
        $reports = BugReport::query()->where('reporter_user_id', $userId)->orderByDesc('id')->limit($limit)->get(['id', 'status', 'created_at', 'updated_at']);
        $lastReply = BugReportComment::query()->whereIn('bug_report_id', $reports->pluck('id'))->where('is_internal_note', false)
            ->where('author_user_id', '!=', $userId)->groupBy('bug_report_id')->selectRaw('bug_report_id, MAX(created_at) as last_at')
            ->pluck('last_at', 'bug_report_id');

        return ['reports' => $reports->map(fn ($r) => [
            'id' => (int) $r->id, 'status' => (string) $r->status,
            'created_at' => $r->created_at?->toIso8601String(), 'updated_at' => $r->updated_at?->toIso8601String(),
            'last_staff_reply_at' => isset($lastReply[$r->id]) ? \Illuminate\Support\Carbon::parse($lastReply[$r->id])->toIso8601String() : null,
        ])->all()];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(20)->description('最多幾筆，預設 10')];
    }
}
