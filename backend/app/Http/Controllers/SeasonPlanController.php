<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksCampusAccess;
use App\Services\SeasonPlan\SeasonPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 寒假加課 (director of the campus, head office). Off per campus until season_plan.campus_ids names it. */
class SeasonPlanController extends Controller
{
    use ChecksCampusAccess;

    public function index(Request $request, SeasonPlanService $plans): JsonResponse
    {
        $branch = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];

        return $this->isDirector($request) && $this->campusAllowed($request, $branch)
            ? response()->json($plans->plan($branch)) : $this->forbidden();
    }
}
