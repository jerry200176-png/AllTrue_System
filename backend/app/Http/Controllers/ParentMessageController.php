<?php

namespace App\Http\Controllers;

use App\Models\LineParentMessage;
use App\Services\Line\ParentMessageInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** #6440 step 4: 「家長訊息」 on the director's home. A reply is sent only by the director's own button. */
class ParentMessageController extends Controller
{
    public function __construct(private readonly ParentMessageInbox $inbox) {}

    public function index(Request $request): JsonResponse
    {
        $campusId = $this->campus($request);
        $enabled = $this->inbox->enabled($campusId);

        return response()->json(['enabled' => $enabled] + ($enabled ? $this->inbox->open($campusId) : ['total' => 0, 'items' => []]));
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $message = $this->message($request, $id);
        $data = $request->validate(['text' => 'required|string|max:1000', 'draft' => 'present|nullable|string|max:5000']);
        $this->inbox->reply($message, $data['text'], $data['draft'], $this->actorId($request));

        return response()->json(['ok' => true]);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $this->inbox->close($this->message($request, $id), $this->actorId($request));

        return response()->json(['ok' => true]);
    }

    /** The chosen campus, when this account may act for it. */
    private function campus(Request $request): int
    {
        $campusId = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];
        $mine = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        abort_unless($request->attributes->get('auth_role') === 'super_admin' || in_array($campusId, $mine, true), 403, 'Forbidden');

        return $campusId;
    }

    private function message(Request $request, int $id): LineParentMessage
    {
        $campusId = $this->campus($request);
        abort_unless($this->inbox->enabled($campusId), 404, '這個分校還沒有開啟家長訊息。');

        return LineParentMessage::query()->where('campus_id', $campusId)->findOrFail($id);
    }

    private function actorId(Request $request): int
    {
        return (int) ($request->attributes->get('auth_user')->id ?? 0);
    }
}
