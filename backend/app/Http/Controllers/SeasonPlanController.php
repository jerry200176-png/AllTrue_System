<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Models\SeasonPlanDecision;
use App\Services\SeasonPlan\SeasonPlanService;
use App\Services\SeasonPlan\SeasonPlanSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** 寒假加課 (director of the campus, head office). Off per campus until season_plan.campus_ids names it. */
class SeasonPlanController extends Controller
{
    use ChecksCampusAccess;

    public function index(Request $request, SeasonPlanService $plans): JsonResponse
    {
        $branch = $this->branch($request);

        return $branch ? response()->json($plans->plan($branch)) : $this->forbidden();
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
        ]);
        $saved = SeasonPlanSettings::enabledFor($branch) ? $plans->decide($branch, (int) $data['student_id'], (int) $data['course_id'],
            $data['decision'], $data['parent_answer'], (int) $request->attributes->get('auth_user')->id) : null;

        return $saved ? response()->json($saved) : response()->json(['message' => '這位學生的這一科不在目前的建議名單，請重新整理。'], 404);
    }

    public function result(Request $request, SeasonPlanService $plans): JsonResponse
    {
        if (!$branch = $this->branch($request)) {
            return $this->forbidden();
        }

        return SeasonPlanSettings::enabledFor($branch) ? response()->json($plans->result($branch)) : response()->json(['message' => '這個分校還沒有開放。'], 404);
    }

    /** The asked campus, or null when this user may not see it. */
    private function branch(Request $request): ?int
    {
        $branch = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];

        return $this->isDirector($request) && $this->campusAllowed($request, $branch) ? $branch : null;
    }
}
