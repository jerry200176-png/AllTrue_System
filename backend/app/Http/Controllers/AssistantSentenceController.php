<?php

namespace App\Http\Controllers;

use App\Helpers\FeatureFlag;
use App\Models\AssistantSentence;
use App\Services\RescheduleChainPlanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * #6468: keeps the shape of each sentence typed to the assistant and how it ended. The screen never sends the sentence, and
 * only the closed fields below are read, so any text that is sent is dropped. It changes no lesson. `understood` and
 * `outcome` are what the screen reports: they show which kind needs a rule and are not proof that a lesson changed.
 * That proof is the schedule's own audit log.
 */
class AssistantSentenceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|min:1',
            'intent' => ['required', Rule::in(AssistantSentence::INTENTS)],
            'has_student' => 'present|nullable|boolean',
            'date_kind' => ['required', Rule::in(AssistantSentence::DATE_KINDS)],
            'has_time' => 'required|boolean',
            'has_teacher' => 'required|boolean',
            'has_subject' => 'required|boolean',
            'understood' => 'present|nullable|boolean',
            'action' => ['nullable', Rule::in([...AssistantSentence::DIALOGS, ...AssistantSentence::PAGES])],
        ]);
        if (!$this->mayUse($request, (int) $data['branch_id'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $row = AssistantSentence::create([
            'campus_id' => (int) $data['branch_id'],
            'role' => (string) $request->attributes->get('auth_role'),
            'intent' => $data['intent'],
            'has_student' => $data['has_student'],
            'date_kind' => $data['date_kind'],
            'has_time' => $data['has_time'],
            'has_teacher' => $data['has_teacher'],
            'has_subject' => $data['has_subject'],
            'understood' => $data['understood'],
            'action' => $data['action'] ?? null,
            'created_on' => now()->toDateString(),
        ]);

        return response()->json(['id' => $row->id, 'key' => $this->key($request, (int) $row->id)], 201);
    }

    /** Only the person who typed it, once. A save may still replace "cancelled": the dialog can close before the server answers. */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => 'required|integer|min:1',
            'outcome' => ['required', Rule::in(AssistantSentence::OUTCOMES)],
            'key' => 'required|string',
        ]);
        if (!$this->mayUse($request, (int) $data['branch_id'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if (!hash_equals($this->key($request, $id), $data['key'])) {
            return response()->json(['message' => '找不到這句話'], 404);
        }
        $saved = in_array($data['outcome'], ['confirmed', 'changed'], true);
        $updated = AssistantSentence::query()->whereKey($id)
            ->where('campus_id', (int) $data['branch_id'])
            ->whereIn('action', AssistantSentence::DIALOGS)
            ->where(fn ($q) => $q->whereNull('outcome')->when($saved, fn ($open) => $open->orWhere('outcome', 'cancelled')))
            ->update(['outcome' => $data['outcome']]);

        return $updated ? response()->json(['saved' => true]) : response()->json(['message' => '找不到這句話'], 404);
    }

    /** The same campuses that see the assistant: the person's own, and only where the pilot is on. */
    private function mayUse(Request $request, int $campusId): bool
    {
        $own = $request->attributes->get('auth_role') === 'super_admin'
            || in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);

        return $own && FeatureFlag::enabled(RescheduleChainPlanner::FLAG, $campusId);
    }

    /** Ties the outcome to the person who typed the sentence without storing who that was. */
    private function key(Request $request, int $id): string
    {
        $userId = (int) ($request->attributes->get('auth_user')->id ?? 0);

        return hash_hmac('sha256', "assistant-sentence:{$id}:{$userId}", (string) config('app.key'));
    }
}
