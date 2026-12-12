<?php

namespace App\Http\Controllers;

use App\Services\TeacherTodaySessions;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TeacherTodaySessionsController extends Controller
{
    public function __invoke(Request $request, TeacherTodaySessions $sessions): JsonResponse
    {
        $teacherId = (int) $request->attributes->get('auth_teacher_id');
        $campuses = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])),
            static fn ($id) => $id > 0
        )));
        if ($request->attributes->get('auth_role') !== 'teacher' || $teacherId <= 0 || !$campuses) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $today = Carbon::today('Asia/Taipei');
        return response()->json([
            'api_kind' => 'teacher_today_attendance',
            'date' => $today->toDateString(),
        ] + $sessions->read($teacherId, $campuses, $today));
    }
}
