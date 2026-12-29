<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\DunningEvent;
use App\Services\DunningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class DunningController extends Controller
{
    use ChecksCampusAccess;

    public function rules(): JsonResponse
    {
        $rules = [];
        foreach (DunningService::RULES as $key => $rule) {
            $rules[] = array_merge($rule, ['key' => $key]);
        }
        return response()->json(['rules' => $rules]);
    }

    public function history(Request $request): JsonResponse
    {
        $campusIds = $this->selectedCampuses($request);
        if ($campusIds === []) {
            return $this->forbidden();
        }
        if (!Schema::hasTable('dunning_events')) {
            return response()->json(['events' => [], 'summary' => []]);
        }

        $scoped = DunningEvent::query();
        if ($campusIds !== null) {
            $scoped->whereIn('campus_id', $campusIds);
        }
        $query = (clone $scoped)->orderByDesc('sent_at');

        if ($request->filled('rule_key')) {
            $query->where('rule_key', $request->input('rule_key'));
        }

        $limit = min(200, max(1, (int) $request->input('limit', 50)));
        $events = $query->limit($limit)->get();

        $summary = $scoped
            ->selectRaw('rule_key, COUNT(*) as total, MAX(sent_at) as last_sent')
            ->groupBy('rule_key')
            ->get()
            ->keyBy('rule_key');

        return response()->json([
            'events' => $events->map(fn ($e) => [
                'id' => (int) $e->id,
                'student_id' => (int) $e->student_id,
                'student_class_id' => (int) $e->student_class_id,
                'campus_id' => (int) $e->campus_id,
                'rule_key' => $e->rule_key,
                'channel' => $e->channel,
                'sent_at' => $e->sent_at->toIso8601String(),
            ])->values(),
            'summary' => $summary,
        ]);
    }

    public function trigger(Request $request): JsonResponse
    {
        $campusIds = $this->selectedCampuses($request);
        if ($campusIds === []) {
            return $this->forbidden();
        }
        if ($campusIds !== null && count($campusIds) > 1) {
            return response()->json(['message' => '請指定要催繳的分校'], 422);
        }
        $campusId = $campusIds[0] ?? null;
        $service = new DunningService();
        $events = $service->evaluateAll($campusId);

        return response()->json([
            'triggered' => count($events),
            'events' => $events,
        ]);
    }

    /** @return list<int>|null Only headquarters may omit campus for all campuses. */
    private function selectedCampuses(Request $request): ?array
    {
        $request->validate(['campus_id' => 'nullable|integer', 'branch_id' => 'nullable|integer']);
        $id = $request->input('campus_id') ?? $request->input('branch_id');
        if ($id !== null) {
            if ($request->filled('branch_id') && (int) $request->input('branch_id') !== (int) $id) {
                return [];
            }
            return $this->campusAllowed($request, (int) $id) ? [(int) $id] : [];
        }
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return null;
        }

        $ids = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}
