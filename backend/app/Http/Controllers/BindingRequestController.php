<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\BindingRequest;
use App\Models\Campus;
use App\Services\Line\LinePush;
use App\Services\ParentBinding\BindingRequestService;
use App\Services\ParentBinding\LinePairingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** PB-06 (#1442): parents ask by sending a message from their own LINE (LineWebhookController); the campus decides here. */
class BindingRequestController extends Controller
{
    use ChecksCampusAccess;

    public function __construct(private readonly BindingRequestService $requests) {}

    /** Public: which campus the form is for and which LINE account to send it to. Nothing about any student. */
    public function form(Request $request): JsonResponse
    {
        $campusId = (int) $request->validate(['campus_id' => ['required', 'integer', 'min:1']])['campus_id'];
        $campus = BindingRequestService::enabled($campusId) ? Campus::query()->find($campusId) : null;
        if (!$campus) {
            return response()->json(['message' => 'Not found'], 404);
        }
        $lineId = app(LinePairingService::class)->basicId($campus);

        return $lineId === null ? response()->json(['message' => 'LINE unavailable'], 503)
            : response()->json(['campus_name' => $campus->name, 'line_id' => $lineId]);
    }

    // ── Campus ─────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $campusId = (int) $request->validate(['campus_id' => ['required', 'integer', 'min:1']])['campus_id'];
        if (!$this->campusAllowed($request, $campusId)) {
            return $this->forbidden();
        }
        $enabled = BindingRequestService::enabled($campusId);

        return response()->json(['enabled' => $enabled, 'data' => $enabled ? $this->requests->pending($campusId) : []]);
    }

    public function pendingCount(Request $request): JsonResponse
    {
        $campusId = (int) $request->validate(['campus_id' => ['required', 'integer', 'min:1']])['campus_id'];

        return $this->campusAllowed($request, $campusId)
            ? response()->json(['pending' => $this->requests->pendingCount($campusId)]) : $this->forbidden();
    }

    /** POST so the child's name stays out of the address and the access log. Changes nothing. */
    public function students(Request $request): JsonResponse
    {
        $in = $request->validate(['campus_id' => ['required', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:50']]);
        $campusId = (int) $in['campus_id'];
        if (!$this->campusAllowed($request, $campusId)) {
            return $this->forbidden();
        }

        return response()->json(['data' => BindingRequestService::enabled($campusId) ? $this->requests->searchStudents($campusId, $in['name']) : []]);
    }

    public function review(Request $request): JsonResponse
    {
        $in = $request->validate([
            'campus_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'items' => ['required', 'array', 'min:1', 'max:' . BindingRequestService::REVIEW_CAP],
            'items.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.student_id' => ['required_if:action,approve', 'nullable', 'integer', 'min:1'],
            'items.*.check' => ['required_if:action,approve', 'nullable', 'string', 'max:32'],
            'confirmed' => ['sometimes', 'boolean'],
        ]);
        $campusId = (int) $in['campus_id'];
        if (!$this->campusAllowed($request, $campusId)) {
            return $this->forbidden();
        }
        if (!BindingRequestService::enabled($campusId)) {
            return response()->json(['message' => '這間分校還沒開放家長自助綁定。'], 404);
        }
        // "I checked this one by hand" can only be said about one request.
        $confirmed = (bool) ($in['confirmed'] ?? false);
        if ($confirmed && count($in['items']) !== 1) {
            return response()->json(['message' => '需要個別確認的申請，請一筆一筆處理。'], 422);
        }

        $actorId = (int) $request->attributes->get('auth_user')->id;
        $campus = Campus::query()->find($campusId);
        $results = [];
        $lineUp = true;
        foreach ($in['items'] as $item) {
            $id = (int) $item['id'];
            try {
                $done = $in['action'] === 'approve'
                    ? $this->requests->approve($campusId, $id, (int) $item['student_id'], (string) $item['check'], $confirmed, $actorId)
                    : $this->requests->reject($campusId, $id, $confirmed, $actorId);
            } catch (\Throwable $e) {
                // One failed row must not hide what already happened to the others.
                Log::error('line.binding_request.review_failed', ['id' => $id, 'campus_id' => $campusId, 'error_class' => $e::class]);
                $done = ['result' => 'failed'];
            }
            $told = null;
            if (isset($done['request'])) {
                // After one timeout the rest are not tried: 50 waits would outlast the request.
                $told = $lineUp ? $this->tellParent($campus, $done['request'], $done['student']->name ?? null) : false;
                $lineUp = $lineUp && $told !== null;
            }
            $results[] = ['id' => $id, 'result' => $done['result'], 'notified' => $told === true];
        }

        return response()->json(['results' => $results]);
    }

    // ── Helpers ────────────────────────────────────────────

    /** The decision stands whether or not LINE takes the message; the screen says when it did not. Null: LINE did not answer. */
    private function tellParent(?Campus $campus, BindingRequest $request, ?string $studentName): ?bool
    {
        $token = (string) ($campus->messaging_channel_token ?? '');
        if ($token === '') {
            return false;
        }
        $message = $request->status === BindingRequest::APPROVED
            ? app(LineWebhookController::class)->portalMessage('✅ 綁定成功！', "{$studentName} 的帳號已連結至 {$campus->name}，點選下方按鈕查看學習狀況 📚", $campus)
            : ['type' => 'text', 'text' => "{$campus->name} 還無法完成您的綁定申請，請直接在這裡傳訊息跟分校確認孩子的資料。"];
        try {
            return app(LinePush::class)->send($token, $request->line_user_id, [$message], 5)->successful();
        } catch (\Throwable $e) {
            Log::warning('line.binding_request.push_failed', ['id' => $request->id, 'error_class' => $e::class]);

            return null;
        }
    }
}
