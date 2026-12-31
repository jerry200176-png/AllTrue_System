<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\BindingRequest;
use App\Models\Campus;
use App\Models\SecurityAuditEvent;
use App\Services\Line\LinePush;
use App\Services\ParentBinding\BindingRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * PB-06 (#1442): parents ask, the campus decides.
 * The parent side is authenticated by the encrypted ticket from their own LINE chat and never says whether a student exists.
 */
class BindingRequestController extends Controller
{
    use ChecksCampusAccess;

    public function __construct(private readonly BindingRequestService $requests) {}

    // ── Parent ─────────────────────────────────────────────

    public function parentShow(Request $request): JsonResponse
    {
        $who = $this->ticket($request);

        return $who === null ? $this->expired() : $this->mine($who);
    }

    public function parentStore(Request $request): JsonResponse
    {
        $who = $this->ticket($request);
        if ($who === null) {
            return $this->expired();
        }
        $request->merge(['phone' => preg_replace('/[\s\-]/', '', (string) $request->input('phone'))]);
        $in = $request->validate([
            'student_name' => ['required', 'string', 'max:32'],
            'relationship' => ['required', Rule::in(BindingRequestService::RELATIONSHIPS)],
            'phone' => ['required', 'regex:/\A09[0-9]{8}\z/'],
        ], [
            'student_name.*' => '請填孩子的姓名。',
            'relationship.*' => '請選您和孩子的關係。',
            'phone.*' => '手機請填 09 開頭的 10 個數字。',
        ]);
        if (!$this->requests->submit($who['campus_id'], $who['line_user_id'], trim($in['student_name']), $in['relationship'], $in['phone'])) {
            return response()->json(['message' => '您已經送出好幾筆申請，請等分校審核完再送。'], 422);
        }

        return $this->mine($who);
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

    public function summary(Request $request): JsonResponse
    {
        $campusId = (int) $request->validate(['campus_id' => ['required', 'integer', 'min:1']])['campus_id'];

        return $this->campusAllowed($request, $campusId)
            ? response()->json(['pending' => $this->requests->pendingCount($campusId)]) : $this->forbidden();
    }

    public function review(Request $request): JsonResponse
    {
        $in = $request->validate([
            'campus_id' => ['required', 'integer', 'min:1'],
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'items' => ['required', 'array', 'min:1', 'max:' . BindingRequestService::REVIEW_CAP],
            'items.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.student_id' => ['required_if:action,approve', 'nullable', 'integer', 'min:1'],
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
                    ? $this->requests->approve($campusId, $id, (int) $item['student_id'], $confirmed, $actorId)
                    : $this->requests->reject($campusId, $id, $actorId);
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

    /** @return array{campus_id:int,line_user_id:string}|null */
    private function ticket(Request $request): ?array
    {
        return $this->requests->readTicket((string) $request->header('X-Bind-Ticket'));
    }

    private function expired(): JsonResponse
    {
        return response()->json(['message' => '這個連結已經過期。請回到分校 LINE，傳「綁定孩子」取得新的連結。'], 401);
    }

    /** @param array{campus_id:int,line_user_id:string} $who */
    private function mine(array $who): JsonResponse
    {
        return response()->json([
            'campus_name' => Campus::query()->whereKey($who['campus_id'])->value('name'),
            'requests' => $this->requests->mine($who['campus_id'], $who['line_user_id'])->map(fn (BindingRequest $r) => [
                'id' => (int) $r->id, 'student_name' => $r->claimed_name, 'status' => $r->status,
            ])->all(),
        ]);
    }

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
