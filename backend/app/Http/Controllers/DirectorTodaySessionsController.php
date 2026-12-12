<?php

namespace App\Http\Controllers;

use App\Services\DirectorTodaySessions;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DirectorTodaySessionsController extends Controller
{
    public function __invoke(Request $request, DirectorTodaySessions $sessions): JsonResponse
    {
        $branchId = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];
        $role = (string) $request->attributes->get('auth_role');
        $campuses = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if ($role !== 'super_admin' && ($role !== 'director' || !in_array($branchId, $campuses, true))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $today = Carbon::today('Asia/Taipei');
        return response()->json([
            'api_kind' => 'director_today',
            'date' => $today->toDateString(),
            'branch_id' => $branchId,
            'completeness' => 'full',
            'data' => $sessions->read($branchId, $today, $role, $campuses),
        ]);
    }
}
