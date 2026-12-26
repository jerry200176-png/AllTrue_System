<?php

namespace App\Http\Controllers;

use App\Helpers\FeatureFlag;
use App\Models\AssistantSentence;
use App\Services\AssistantSentenceText;
use App\Services\RescheduleChainPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * #6468: keeps each sentence typed to the assistant, with the people taken out, and how it ended. It changes no lesson and
 * returns no sentence. `understood` and `outcome` are what the screen reports: they show which wording needs a rule and are
 * not proof that a lesson changed. That proof is the schedule's own audit log.
 */
class AssistantSentenceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|min:1',
            'sentence' => 'required|string|max:200',
            'understood' => 'present|nullable|boolean',
            'action' => ['nullable', Rule::in([...AssistantSentence::DIALOGS, ...AssistantSentence::PAGES])],
        ]);
        if (!$this->mayUse($request, (int) $data['branch_id'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $row = AssistantSentence::create([
            'campus_id' => (int) $data['branch_id'],
            'created_by' => $this->userId($request),
            'role' => (string) $request->attributes->get('auth_role'),
            'sentence' => AssistantSentenceText::masked($data['sentence']),
            'understood' => $data['understood'],
            'action' => $data['action'] ?? null,
        ]);

        return response()->json(['id' => $row->id], 201);
    }

    /** Only the person who typed it, once. A save may still replace "cancelled": the dialog can close before the server answers. */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|min:1',
            'outcome' => 'required|in:confirmed,changed,cancelled,not_opened',
        ]);
        if (!$this->mayUse($request, (int) $data['branch_id'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $saved = in_array($data['outcome'], ['confirmed', 'changed'], true);
        $updated = AssistantSentence::query()->whereKey($id)
            ->where('campus_id', (int) $data['branch_id'])->where('created_by', $this->userId($request))
            ->whereIn('action', AssistantSentence::DIALOGS)
            ->where(fn ($q) => $q->whereNull('outcome')->when($saved, fn ($open) => $open->orWhere('outcome', 'cancelled')))
            ->update(['outcome' => $data['outcome'], 'outcome_at' => now()]);

        return $updated ? response()->json(['saved' => true]) : response()->json(['message' => '找不到這句話'], 404);
    }

    /** The same campuses that see the assistant: the person's own, and only where the pilot is on. */
    private function mayUse(Request $request, int $campusId): bool
    {
        $own = $request->attributes->get('auth_role') === 'super_admin'
            || in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);

        return $own && FeatureFlag::enabled(RescheduleChainPlanner::FLAG, $campusId);
    }

    private function userId(Request $request): int
    {
        return (int) ($request->attributes->get('auth_user')->id ?? 0);
    }
}
