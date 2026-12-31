<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\SeasonPlanDecision;
use App\Services\SeasonPlan\SeasonPlanService;
use App\Services\SeasonPlan\SeasonPlanSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** 寒假加課 (director of the campus, head office). Off per campus until season_plan.campus_ids names it. */
class SeasonPlanController extends Controller
{
    use ChecksCampusAccess;

    private const CLOSED = '這個分校還沒有開放。';

    public function index(Request $request, SeasonPlanService $plans): JsonResponse
    {
        $branch = $this->branch($request);

        if (!$branch) {
            return $this->forbidden();
        }

        return response()->json($request->boolean('summary') ? $plans->summary($branch) : $plans->plan($branch));
    }

    /** Remembers the decision only: no lesson is booked and nothing is sent to the parent. */
    public function decide(Request $request, SeasonPlanService $plans): JsonResponse
    {
        if (!$branch = $this->branch($request)) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'season_key' => ['required', Rule::in([SeasonPlanSettings::season()['key']])],
            'student_id' => 'required|integer', 'course_id' => 'required|integer',
            'decision' => ['present', 'nullable', Rule::in([SeasonPlanDecision::APPROVED, SeasonPlanDecision::SKIPPED])],
            'parent_answer' => ['present', 'nullable', Rule::in(['yes', 'no'])],
            // The dates the director saw. Only an approval needs them.
            ...($request->input('decision') === SeasonPlanDecision::APPROVED ? ['slots' => 'present|array|max:' . (int) config('season_plan.max_slots'),
                'slots.*.date' => 'required|date_format:Y-m-d', 'slots.*.start_time' => 'required|date_format:H:i',
                'slots.*.end_time' => 'required|date_format:H:i', 'slots.*.shared' => 'required|boolean'] : []),
        ]);
        if (!SeasonPlanSettings::enabledFor($branch)) {
            return response()->json(['message' => self::CLOSED], 404);
        }
        $slots = array_map(fn (array $s) => ['date' => $s['date'], 'start_time' => $s['start_time'], 'end_time' => $s['end_time'], 'shared' => (bool) $s['shared']],
            array_values($data['slots'] ?? []));
        try {
            [$status, $body] = $plans->decide($branch, ['student_id' => (int) $data['student_id'], 'course_id' => (int) $data['course_id'],
                'decision' => $data['decision'], 'parent_answer' => $data['parent_answer'], 'slots' => $slots], (int) $request->attributes->get('auth_user')->id);
        } catch (LockTimeoutException) {
            [$status, $body] = [503, ['message' => '其他人正在儲存，請再試一次。']];
        }

        return response()->json($body, $status);
    }

    public function result(Request $request, SeasonPlanService $plans): JsonResponse
    {
        if (!$branch = $this->branch($request)) {
            return $this->forbidden();
        }

        return SeasonPlanSettings::enabledFor($branch) ? response()->json($plans->result($branch)) : response()->json(['message' => self::CLOSED], 404);
    }

    /** The asked campus, or null when this user may not see it. */
    private function branch(Request $request): ?int
    {
        $branch = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];

        return $this->isDirector($request) && $this->campusAllowed($request, $branch) ? $branch : null;
    }
}
