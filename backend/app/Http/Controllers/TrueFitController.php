<?php

namespace App\Http\Controllers;

use App\Services\TrueFit\TrueFitLessonPrepService;
use App\Services\TrueFit\TrueFitObservationService;
use App\Services\TrueFit\TrueFitDiagnosisService;
use App\Services\TrueFit\TrueFitRemediationService;
use App\Services\TrueFit\TrueFitMasteryService;
use App\Services\TrueFit\TrueFitStudentContextService;
use App\Services\TrueFitService;
use App\Services\TrueFitTodaySessionsReadService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TrueFitController extends Controller
{
    /**
     * Pure-read today view for the authenticated teacher's eligible sessions.
     * Merges materialized ClassSession rows with contract projections and
     * schedule-exception slots without invoking index auto-materialization.
     */
    public function todaySessions(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');
        if ($branchDenied = $this->denyUnlessBranchAllowed($request)) {
            return $branchDenied;
        }

        $allowedCampuses = $this->allowedTrueFitCampuses($request);
        $scopedRequest = clone $request;
        $scopedRequest->attributes->set('auth_campus_ids', $allowedCampuses);

        $payload = app(TrueFitTodaySessionsReadService::class)->fetchTodaySessions($scopedRequest, $teacherId);
        $payload['data'] = array_values(array_filter(
            $payload['data'],
            static fn (array $row): bool => in_array((int) ($row['branch_id'] ?? 0), $allowedCampuses, true)
        ));
        $payload['meta']['count'] = count($payload['data']);

        return response()->json($payload);
    }

    /**
     * Pure-read student learning context for a TrueFit session: recent assessments,
     * exam scores, learning plan / weekly study tasks, and prior TrueFit diagnosis/remediation.
     */
    public function studentContext(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitStudentContextService::class)->fetchForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload);
    }

    /**
     * Synthetic material/unit catalog for Teacher Brief generation.
     */
    public function materialUnits(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $subjectHint = trim((string) $request->input('subject_hint', ''));
        $units = app(TrueFitLessonPrepService::class)->listMaterialUnits(
            $subjectHint !== '' ? $subjectHint : null
        );

        return response()->json([
            'meta' => [
                'catalog' => 'synthetic',
                'count' => count($units),
            ],
            'data' => $units,
        ]);
    }

    /**
     * Read the teacher's LessonPrep + structured Teacher Brief for a session.
     */
    public function showLessonPrep(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitLessonPrepService::class)->getPrepForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload);
    }

    /**
     * Generate (or regenerate) a fixture Teacher Brief for a session + material unit.
     */
    public function generateLessonPrep(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitLessonPrepService::class)->generateForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload, 201);
    }

    /**
     * Read the teacher's structured Teacher Observation for a session.
     */
    public function showObservation(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitObservationService::class)->getForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload);
    }

    /**
     * Upsert a teacher-entered structured Teacher Observation for a session.
     */
    public function upsertObservation(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitObservationService::class)->upsertForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload, 201);
    }

    /**
     * Read the teacher's structured Error Diagnosis for a session.
     */
    public function showDiagnosis(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitDiagnosisService::class)->getForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload);
    }

    /**
     * Upsert a teacher-confirmed Error Diagnosis for a session.
     */
    public function upsertDiagnosis(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitDiagnosisService::class)->upsertForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload, 201);
    }


    public function showRemediation(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitRemediationService::class)->getForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload);
    }

    public function upsertRemediation(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitRemediationService::class)->upsertForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload, 201);
    }

    public function showMasteryEvidence(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitMasteryService::class)->getForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload);
    }

    public function upsertMasteryEvidence(Request $request)
    {
        if ($denied = $this->denyUnlessTeacherTrueFit($request)) {
            return $denied;
        }

        $teacherId = (int) $request->attributes->get('auth_teacher_id');

        try {
            $payload = app(TrueFitMasteryService::class)->upsertForTeacher($request, $teacherId);
        } catch (ValidationException $e) {
            return response()->json(['message' => 'Invalid request', 'errors' => $e->errors()], 422);
        }

        return response()->json($payload, 201);
    }

    private function denyUnlessTeacherTrueFit(Request $request)
    {
        if (!TrueFitService::enabled()) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $role = (string) $request->attributes->get('auth_role');
        if ($role !== 'teacher') {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $teacherId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
        if ($teacherId <= 0) {
            return response()->json(['message' => 'Teacher not linked'], 403);
        }

        if ($this->allowedTrueFitCampuses($request) === []) {
            return response()->json([
                'message' => 'TrueFit is not enabled for your campus',
                'code' => 'truefit_campus_not_enabled',
            ], 403);
        }

        return null;
    }

    private function denyUnlessBranchAllowed(Request $request)
    {
        $allowedCampuses = $this->allowedTrueFitCampuses($request);
        if ($allowedCampuses === []) {
            return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
        }

        $requestedCampus = (int) ($request->input('branch_id') ?? $request->input('campus_id') ?? 0);
        if ($requestedCampus > 0 && !in_array($requestedCampus, $allowedCampuses, true)) {
            return response()->json(['message' => 'Forbidden: branch not accessible'], 403);
        }

        return null;
    }

    /** @return list<int> */
    private function allowedTrueFitCampuses(Request $request): array
    {
        $campusIds = $request->attributes->get('auth_campus_ids', []);

        return TrueFitService::allowedCampusesFor(is_array($campusIds) ? $campusIds : []);
    }
}
