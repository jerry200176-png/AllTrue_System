<?php

namespace App\Http\Controllers;

use App\Models\StudentClass;
use App\Models\Student;
use App\Services\Billing\LessonPriceChange;
use App\Services\ContractAmendmentService;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ContractAmendmentController extends Controller
{
    public function __construct(private ContractAmendmentService $service)
    {
    }

    public function preview(Request $request, StudentClass $studentClass)
    {
        if ($error = $this->authorizeCourse($studentClass)) {
            return $error;
        }
        $data = $request->validate(['new_session_count' => ['required', 'integer', 'min:1']]);
        try {
            return response()->json($this->service->preview($studentClass, (int) $data['new_session_count']));
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?: '無法預覽合約調整',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function execute(Request $request, StudentClass $studentClass)
    {
        if ($error = $this->authorizeCourse($studentClass)) {
            return $error;
        }
        $data = $request->validate([
            'new_session_count' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $actor = $request->attributes->get('auth_user');
        try {
            return response()->json($this->service->execute(
                $studentClass,
                (int) $data['new_session_count'],
                (int) ($actor->id ?? 0),
                (string) $data['reason']
            ));
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?: '合約調整失敗',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function revertPreview(StudentClass $studentClass)
    {
        return $this->guarded($studentClass, fn () => $this->service->revertPreview($studentClass));
    }

    public function priceOptions(StudentClass $studentClass, LessonPriceChange $price)
    {
        return $this->guardedLesson($studentClass, function () use ($studentClass, $price) {
            $offer = $price->options($studentClass);
            if (!$offer['available']) {
                $offer += app(\App\Services\StudentClassPricingService::class)->slipBreakdown($studentClass, (int) $studentClass->Charge);
            }

            return $offer;
        });
    }

    public function changePrice(Request $request, StudentClass $studentClass, LessonPriceChange $price)
    {
        return $this->guardedLesson($studentClass, function () use ($request, $studentClass, $price) {
            $type = ['required', Rule::in(StudentClass::TRIAL_TARGET_CLASS_TYPES)];
            $data = $request->validate([
                'version' => ['required', 'string', 'size:64'],
                'class_session_id' => ['required', 'integer', 'min:1'],
                'first_type' => $type, 'next_type' => $type,
                'next_rate' => ['required', 'integer', 'between:1,999999'],
                'expected_charge' => ['required', 'integer', 'between:1,999999'],
            ]);
            return $price->apply($studentClass, $data, (int) $request->attributes->get('auth_user')->id,
                $this->lessonCampusIds($request));
        });
    }

    public function previewLesson(Request $request, StudentClass $studentClass)
    {
        return $this->guardedLesson($studentClass, function () use ($request, $studentClass) {
            $data = $request->validate(['class_session_id' => ['required', 'integer', 'min:1']]);

            return $this->service->previewLesson($studentClass, (int) $data['class_session_id'], $this->lessonCampusIds($request));
        });
    }

    public function executeLesson(Request $request, StudentClass $studentClass)
    {
        return $this->guardedLesson($studentClass, function () use ($request, $studentClass) {
            $data = $request->validate([
                'class_session_id' => ['required', 'integer', 'min:1'],
                'preview_token' => ['required', 'string', 'max:2048'],
                'reason' => ['required', 'string', 'max:255'],
            ]);
            $actor = $request->attributes->get('auth_user');

            return $this->service->executeLesson($studentClass, (int) $data['class_session_id'],
                (string) $data['preview_token'], (int) ($actor->id ?? 0), (string) $data['reason'], $this->lessonCampusIds($request));
        });
    }

    private function lessonCampusIds(Request $request): ?array
    {
        return $request->attributes->get('auth_role') === 'super_admin'
            ? null : array_map('intval', $request->attributes->get('auth_campus_ids', []));
    }

    private function guardedLesson(StudentClass $course, callable $run)
    {
        $role = request()->attributes->get('auth_role');
        if ($role !== 'super_admin' && ($role !== 'director' || request()->attributes->get('auth_campus_ids', []) === [])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        try {
            return $this->guarded($course, $run);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?: '合約調整失敗',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    public function revert(Request $request, StudentClass $studentClass)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $actor = $request->attributes->get('auth_user');
        return $this->guarded($studentClass, fn () => $this->service->revert($studentClass, (int) ($actor->id ?? 0), (string) $data['reason']));
    }

    private function guarded(StudentClass $course, callable $run)
    {
        if ($error = $this->authorizeCourse($course)) {
            return $error;
        }
        try {
            return response()->json($run());
        } catch (HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    private function authorizeCourse(StudentClass $course)
    {
        $role = request()->attributes->get('auth_role');
        if ($role === 'teacher' && (int) $course->getAttribute('TeacherID') !== (int) request()->attributes->get('auth_teacher_id')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $campusIds = $role === 'super_admin' ? [] : request()->attributes->get('auth_campus_ids', []);
        if ($campusIds !== [] && !Student::query()->whereIn('CampusID', $campusIds)->where('id', $course->getAttribute('StudentID'))->exists()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        return null;
    }
}
