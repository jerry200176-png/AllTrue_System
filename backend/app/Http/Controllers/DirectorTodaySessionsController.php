<?php

namespace App\Http\Controllers;

use App\Services\DirectorTodaySessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DirectorTodaySessionsController extends Controller
{
    public function __invoke(Request $request, DirectorTodaySessions $sessions): JsonResponse
    {
        $branchId = (int) $request->validate(['branch_id' => 'required|integer|min:1'])['branch_id'];
        $snapshot = $sessions->snapshot($request, $branchId);

        return $snapshot === null ? response()->json(['message' => 'Forbidden'], 403) : response()->json($snapshot);
    }
}
