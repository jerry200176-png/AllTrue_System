<?php

namespace App\Http\Controllers;

use App\Models\ExceptionWorkflow;
use App\Services\ExceptionWorkflowStageException;
use App\Services\LeaveTeacherStageService;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** #6224 v1: teacher confirm (staff) and parent slot pick (ParentSession) for the leave teacher stage. */
class LeaveTeacherStageController extends Controller
{
    public function __construct(private readonly LeaveTeacherStageService $stage)
    {
    }

    public function teacherIndex(Request $request): JsonResponse
    {
        $items = $this->stage->pendingFor(
            (string) $request->attributes->get('auth_role'),
            (int) $request->attributes->get('auth_user')->id,
            array_map('intval', $request->attributes->get('auth_campus_ids', [])),
        )->map(fn (ExceptionWorkflow $w) => $this->serializeCase($w));

        return response()->json(['data' => $items]);
    }

    public function teacherSuggestedSlots(Request $request, int $id): JsonResponse
    {
        return $this->run(fn () => [
            'suggested_slots' => $this->stage->suggestSlotsFor(
                $id,
                (string) $request->attributes->get('auth_role'),
                (int) $request->attributes->get('auth_user')->id,
                array_map('intval', $request->attributes->get('auth_campus_ids', [])),
            ),
        ]);
    }

    public function teacherConfirm(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'request_key' => 'required|string|max:64',
            'slots' => 'nullable|array|max:' . LeaveTeacherStageService::MAX_SLOTS,
            'slots.*.date' => 'required|date',
            'slots.*.start_time' => 'required|date_format:H:i',
            'slots.*.end_time' => 'required|date_format:H:i',
        ]);

        return $this->run(fn () => $this->serializeCase($this->stage->teacherConfirm(
            $id,
            (string) $request->attributes->get('auth_role'),
            (int) $request->attributes->get('auth_user')->id,
            array_map('intval', $request->attributes->get('auth_campus_ids', [])),
            $data['request_key'],
            $data['slots'] ?? [],
        )));
    }

    public function parentSlots(Request $request, int $id): JsonResponse
    {
        $session = app(ParentGuardianAccessService::class)->liveSession($request->bearerToken());
        if (!$session) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $this->run(function () use ($id, $session) {
            $r = $this->stage->slotsForParent($id, (int) $session->StudentID);

            return [
                'case' => ['id' => (int) $r['workflow']->id, 'status' => $r['workflow']->status],
                'slots' => $r['slots']->map(fn ($c) => [
                    'id' => (int) $c->id,
                    'date' => $c->candidate_date->toDateString(),
                    'start_time' => substr((string) $c->start_time, 0, 5),
                    'end_time' => substr((string) $c->end_time, 0, 5),
                ])->values(),
            ];
        });
    }

    public function parentPick(Request $request, int $id): JsonResponse
    {
        $session = app(ParentGuardianAccessService::class)->liveSession($request->bearerToken());
        if (!$session) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'request_key' => 'required|string|max:64',
            'slot_id' => 'required|integer',
        ]);

        return $this->run(fn () => [
            'case' => ['id' => $id, 'status' => $this->stage->parentPick($id, (int) $session->StudentID, (int) $data['slot_id'], $data['request_key'])->status],
        ]);
    }

    private function run(callable $fn): JsonResponse
    {
        try {
            return response()->json(['data' => $fn()]);
        } catch (ExceptionWorkflowStageException $e) {
            return response()->json(['code' => $e->errorCode, 'message' => $e->getMessage()], $e->status);
        }
    }

    private function serializeCase(ExceptionWorkflow $w): array
    {
        $payload = $w->payload ?? [];

        return [
            'id' => (int) $w->id,
            'status' => $w->status,
            'due_at' => optional($w->due_at)->toIso8601String(),
            'student_name' => $w->student?->name,
            'is_late' => (bool) ($payload['is_late'] ?? false),
            'lesson' => $w->classSession ? [
                'date' => substr((string) $w->classSession->SessionDate, 0, 10),
                'start_time' => substr((string) $w->classSession->StartTime, 0, 5),
                'end_time' => substr((string) $w->classSession->EndTime, 0, 5),
            ] : null,
        ];
    }
}
