<?php

namespace App\Http\Controllers;

use App\Helpers\FeatureFlag;
use App\Services\RescheduleChainPlanner;
use App\Services\ScheduleSentenceModel;
use App\Support\AssistantModelUsage;
use App\Support\AssistantPilot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** #6468: the home-page assistant's second reading of a sentence its rules did not understand. Changes no lesson, logs no text. */
class ScheduleSentenceController extends Controller
{
    private const PER_MINUTE = 10;

    public function parse(Request $request, ScheduleSentenceModel $model): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|min:1',
            'sentence' => 'required|string|max:200',
            'students' => 'sometimes|array|max:500', 'students.*' => 'string|max:60',
            'teachers' => 'sometimes|array|max:200', 'teachers.*' => 'string|max:60',
            'subjects' => 'sometimes|array|max:50', 'subjects.*' => 'string|max:60',
        ]);
        if (!$this->mayUse($request, (int) $data['branch_id'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $userId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $campusId = (int) $data['branch_id'];
        if (!AssistantPilot::allows($userId, $campusId) || !ScheduleSentenceModel::configured()) {
            return response()->json(['available' => false, 'reason' => 'off']);
        }
        if (!RateLimiter::attempt("assistant-model:{$userId}", self::PER_MINUTE, static fn () => true)) {
            return response()->json(['message' => '請稍後再試。'], 429);
        }

        return response()->json($model->read($userId, $campusId, $data['sentence'], [
            'students' => array_values($data['students'] ?? []),
            'teachers' => array_values($data['teachers'] ?? []),
            'subjects' => array_values($data['subjects'] ?? []),
        ]));
    }

    /** HQ only (route): this month's use and the last error. Says whether a key is set, never the key. */
    public function usage(): JsonResponse
    {
        return response()->json([
            'configured' => ScheduleSentenceModel::configured(),
            'pilot_enabled' => AssistantPilot::enabled(),
            'cap' => AssistantPilot::limits(),
        ] + AssistantModelUsage::current());
    }

    /** The same campuses that see the assistant: the person's own, and only where the pilot is on. */
    private function mayUse(Request $request, int $campusId): bool
    {
        $own = $request->attributes->get('auth_role') === 'super_admin'
            || in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);

        return $own && FeatureFlag::enabled(RescheduleChainPlanner::FLAG, $campusId);
    }
}
