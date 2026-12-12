<?php

namespace App\Http\Controllers;

use App\Services\PackageSessionBatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PackageSessionBatchController extends Controller
{
    public function __construct(private readonly PackageSessionBatchService $service) {}

    public function check(Request $request, int $id): JsonResponse
    {
        return $this->evaluate($request, $id, false);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        return $this->evaluate($request, $id, true);
    }

    private function evaluate(Request $request, int $id, bool $write): JsonResponse
    {
        $data = $request->validate([
            'sessions' => ['required', 'array', 'list', 'min:1', 'max:'.PackageSessionBatchService::MAX_SLOTS],
            'sessions.*' => ['required', 'array:student_class_id,date,start_time,join_session_id'],
            'sessions.*.join_session_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'sessions.*.student_class_id' => ['required', 'integer', 'min:1'],
            'sessions.*.date' => ['required', 'date_format:Y-m-d'],
            'sessions.*.start_time' => ['required', 'date_format:H:i'],
            'preview_digest' => $write ? ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'] : ['prohibited'],
        ]);
        $actor = (int) $request->attributes->get('auth_user')?->id;
        abort_if($actor <= 0, 403);
        $campuses = $request->attributes->get('auth_role') === 'super_admin' ? null
            : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        $slots = array_map(fn ($s) => ['student_class_id' => (int) $s['student_class_id'],
            'date' => $s['date'], 'start_time' => $s['start_time'],
            'join_session_id' => isset($s['join_session_id']) ? (int) $s['join_session_id'] : null], $data['sessions']);
        $result = $this->service->evaluate($id, $slots, $actor, $campuses, $write ? $data['preview_digest'] : null);
        $status = !$write ? 200 : (!$result['can_book'] ? 409 : ($result['created_count'] ? 201 : 200));

        return response()->json($result, $status)->header('Cache-Control', 'private, no-store');
    }
}
