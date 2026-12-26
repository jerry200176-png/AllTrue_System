<?php

namespace App\Http\Controllers;

use App\Models\StudentClass;
use App\Services\StudentClassStartDateCorrection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** #6627: move a contract's StartDate earlier, or put a recorded correction back. Lessons are never rebuilt. */
final class StudentClassStartDateController extends Controller
{
    public function __construct(private readonly StudentClassStartDateCorrection $service)
    {
    }

    public function correct(Request $request, StudentClass $studentClass): JsonResponse
    {
        return $this->run($request, $studentClass, false);
    }

    /** super_admin only (route middleware). */
    public function undo(Request $request, StudentClass $studentClass): JsonResponse
    {
        return $this->run($request, $studentClass, true);
    }

    private function run(Request $request, StudentClass $studentClass, bool $undo): JsonResponse
    {
        // null = every campus (super_admin); an empty list grants none. The service checks it again under lock.
        $campusIds = $request->attributes->get('auth_role') === 'super_admin' ? null
            : array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
        if (!StudentClassStartDateCorrection::inScope($campusIds, $studentClass->student?->CampusID)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $actorId = $request->attributes->get('auth_user')?->id;
        $result = $undo
            ? $this->service->undo($studentClass, $request->validate(StudentClassStartDateCorrection::UNDO_RULES), $campusIds, $actorId)
            : $this->service->correct($studentClass, $request->validate(StudentClassStartDateCorrection::RULES), $campusIds, $actorId);

        return response()->json($result['body'], $result['status']);
    }
}
