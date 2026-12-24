<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\ExceptionWorkflowCandidate;
use App\Models\Schedule;
use App\Models\StudentClass;
use App\Services\CourseLeaveCascadeService;
use App\Services\ExceptionWorkflowCandidateGenerator;
use App\Services\ExceptionWorkflowService;
use App\Services\ExceptionWorkflowStageException;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ClassSessionContractReassigner;
use App\Support\DeadlockRetry;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExceptionWorkflowController extends Controller
{
    public function index(Request $request, ExceptionWorkflowService $service)
    {
        $branchId = (int) $request->query('branch_id', 0);
        $campusIds = $this->authorizedCampusIds($request, $branchId);
        if ($campusIds === null) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $query = $service->queryForCampusIds($campusIds)
            ->with(['student', 'studentClass', 'classSession']);

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        } else {
            // Oldest first with a limit: closed cases would push new leave requests off the director's list.
            $query->whereNotIn('status', ExceptionWorkflow::CLOSED_STATUSES);
        }

        $type = trim((string) $request->query('type', ''));
        if ($type !== '') {
            $query->where('type', $type);
        }

        $items = $query->limit(200)->get()->map(fn (ExceptionWorkflow $workflow) => $this->serialize($workflow));

        return response()->json([
            'data' => $items,
            'meta' => ['count' => $items->count()],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $workflow = ExceptionWorkflow::with(['student', 'studentClass', 'classSession', 'candidates'])
            ->findOrFail($id);

        if (!$this->canAccessCampus($request, (int) $workflow->campus_id)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json([
            'data' => $this->serialize($workflow, true),
        ]);
    }

    public function generateCandidates(Request $request, int $id, ExceptionWorkflowCandidateGenerator $generator)
    {
        $workflow = ExceptionWorkflow::with(['student', 'studentClass', 'classSession', 'candidates'])
            ->findOrFail($id);
        if (!$this->canAccessCampus($request, (int) $workflow->campus_id)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if ($this->isDateModeCourse($workflow)) {
            return $this->monthlyLeaveRequiresNoMakeupResponse();
        }

        $data = $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'limit' => 'nullable|integer|min:1|max:20',
        ]);

        try {
            $candidates = $generator->generate(
                $workflow,
                $data['start_date'],
                $data['end_date'],
                (int) ($data['limit'] ?? 10)
            );
        } catch (ExceptionWorkflowStageException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
        }

        $workflow->refresh()->load(['student', 'studentClass', 'classSession', 'candidates']);

        return response()->json([
            'data' => [
                'workflow_id' => (int) $workflow->getKey(),
                'generated_count' => count($candidates),
                'workflow' => $this->serialize($workflow),
                'candidates' => $workflow->candidates()
                    ->orderBy('rank')
                    ->get()
                    ->map(fn ($candidate) => $this->serializeCandidate($candidate))
                    ->values(),
            ],
        ]);
    }

    public function confirmCandidate(Request $request, int $id)
    {
        $workflow = ExceptionWorkflow::with(['student', 'studentClass', 'classSession'])
            ->findOrFail($id);

        if (!$this->canAccessCampus($request, (int) $workflow->campus_id)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'candidate_id' => 'required|integer',
        ]);

        if ($this->isDateModeCourse($workflow)) {
            return $this->monthlyLeaveRequiresNoMakeupResponse();
        }

        $candidate = ExceptionWorkflowCandidate::where('workflow_id', $workflow->id)
            ->where('id', (int) $data['candidate_id'])
            ->firstOrFail();

        if (Carbon::make($candidate->expires_at)?->isPast() && $workflow->status !== 'confirmed') {
            return response()->json(['message' => 'Candidate expired. Please regenerate candidates.'], 422);
        }

        $course = $workflow->studentClass;
        if (!$course) {
            return response()->json(['message' => 'Course not found'], 404);
        }

        // #6224: lock the case so the director and a parent pick can never book two makeups.
        $booked = DB::transaction(function () use ($workflow, $candidate, $course) {
            $locked = ExceptionWorkflow::query()->whereKey($workflow->id)->lockForUpdate()->first();
            // A confirmed case falls through: bookCandidate answers a repeated confirm with the same makeup.
            $blocked = $locked?->status === 'confirmed' ? null : $locked?->directorBlockedReason();
            if ($blocked !== null) {
                return response()->json(['message' => $blocked], 409);
            }
            $workflow->refresh();
            if ($workflow->status !== 'confirmed' && !$this->candidateStillHasCapacity($workflow, $candidate)) {
                return response()->json(['message' => 'Candidate is no longer available. Please regenerate candidates.'], 409);
            }

            return $this->bookCandidate($workflow, $candidate, $course);
        }, DeadlockRetry::ATTEMPTS);
        if ($booked instanceof \Illuminate\Http\JsonResponse) {
            return $booked;
        }
        [$schedule, $classSession] = $booked;

        return $this->confirmResponse($workflow, $candidate, $schedule, $classSession);
    }

    /**
     * The one booking path for a makeup slot (director confirm-candidate and parent pick, #6224).
     *
     * @param  array<string, mixed>  $extraPayload
     * @return array{0: Schedule, 1: ClassSession}
     */
    public function bookCandidate(ExceptionWorkflow $workflow, ExceptionWorkflowCandidate $candidate, $course, array $extraPayload = []): array
    {
        return DB::transaction(function () use ($workflow, $candidate, $course, $extraPayload) {
            $payload = $workflow->payload ?? [];
            $existingScheduleId = (int) ($payload['confirmed_schedule_id'] ?? 0);
            $existingSessionId = (int) ($payload['confirmed_class_session_id'] ?? 0);

            $schedule = $existingScheduleId > 0 ? Schedule::find($existingScheduleId) : null;
            $classSession = $existingSessionId > 0 ? ClassSession::find($existingSessionId) : null;
            $date = Carbon::parse($candidate->candidate_date)->toDateString();
            $startTime = $this->trimToHM($candidate->start_time);
            $endTime = $this->trimToHM($candidate->end_time);

            // #6530: a makeup taught by the shared pool's other teacher is booked on that teacher's course.
            if (!$schedule && !$classSession) {
                $poolRule = ClassSessionContractReassigner::ruleForTeacher($course, (int) $candidate->teacher_id);
                if (is_string($poolRule)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['message' => $poolRule], 422));
                }
                $course = $poolRule === null ? $course : StudentClass::query()->findOrFail($poolRule);
            }

            if (!$schedule) {
                $schedule = Schedule::firstOrCreate(
                    [
                        'student_course_id' => (int) $course->ID,
                        'schedule_date' => $date,
                        'start_time' => $startTime,
                        'status' => 'scheduled',
                        'type' => 'extra',
                    ],
                    [
                        'student_id' => (int) $workflow->student_id,
                        'teacher_id' => $candidate->teacher_id ? (int) $candidate->teacher_id : (int) ($course->TeacherID ?? 0),
                        'subject' => (string) ($course->SubjectID ?? ''),
                        'day_of_week' => Carbon::parse($date)->dayOfWeekIso,
                        'end_time' => $endTime,
                        'duration_hours' => $this->durationHours($startTime, $endTime),
                        'class_type' => (string) ($course->ClassType ?? 'one_on_one'),
                        'deduction' => 1,
                        'branch_id' => (int) $workflow->campus_id,
                        'original_schedule_id' => null,
                    ]
                );
            }

            if (!$classSession) {
                $classSession = ClassSession::firstOrCreate(
                    [
                        'StudentClassID' => (int) $course->ID,
                        'SessionDate' => $date,
                        'StartTime' => $startTime,
                    ],
                    [
                        'EndTime' => $endTime,
                        'Status' => 'scheduled',
                        'Note' => 'exception_workflow:' . $workflow->id,
                        'IsContractException' => true,
                        'SubjectID' => $course->SubjectID ?? null,
                    ]
                );
            }

            // A makeup confirmation also resolves the original parent request.
            // Keep the original and extra session in this transaction.
            $originalSessionId = (int) $workflow->getAttribute('class_session_id');
            if ($originalSessionId > 0) {
                $original = ClassSession::query()->whereKey($originalSessionId)->lockForUpdate()->first();
                if ($original && in_array(strtolower((string) $original->Status), ['leave_requested', 'scheduled', 'rescheduled'], true)) {
                    // #170: a nightly backfill can have already created a `pending` LearningRecord
                    // for $original while it was still 'scheduled' and already past. Void it here
                    // (same as the interactive leave path) or it's left live on a leave session.
                    CourseLeaveCascadeService::voidLiveArtifactsForLeave((int) $original->id);
                    $original->Status = 'leave';
                    $original->Note = $this->appendNote($original->Note, 'parent-leave-approved');
                    $original->save();
                }
            }

            $workflow->status = 'confirmed';
            $workflow->closed_at = now();
            $workflow->closed_reason = 'candidate_confirmed';
            $workflow->payload = array_merge($payload, $extraPayload, [
                'confirmed_candidate_id' => (int) $candidate->id,
                'confirmed_schedule_id' => (int) $schedule->id,
                'confirmed_class_session_id' => (int) $classSession->id,
                'confirmed_at' => now()->toIso8601String(),
            ]);
            $workflow->save();

            return [$schedule, $classSession];
        });
    }

    private function confirmResponse(ExceptionWorkflow $workflow, ExceptionWorkflowCandidate $candidate, Schedule $schedule, ClassSession $classSession)
    {
        $workflow->refresh()->load(['student', 'studentClass', 'classSession', 'candidates']);

        return response()->json([
            'data' => [
                'workflow' => $this->serialize($workflow),
                'candidate' => $this->serializeCandidate($candidate),
                'schedule' => $this->serializeSchedule($schedule),
                'class_session' => $this->serializeClassSession($classSession),
            ],
        ]);
    }

    /**
     * #144：學生不想補課時，主任將補課案件標記為「不補課」結案。
     *
     * 設計（對齊業界 forfeit/no-show 處理）：waive 只關閉案件、不安排補課、
     * **不額外扣堂或退堂**。原本缺席/請假堂次的扣堂與否，已在當初請假/缺勤流程
     * （CourseLeaveCascadeService / SessionDeductionService）處理，waive 不再變動，
     * 以避免重複扣堂或誤動高風險堂數邏輯。
     */
    public function waive(Request $request, int $id)
    {
        $workflow = ExceptionWorkflow::with(['studentClass', 'classSession'])->findOrFail($id);

        if (!$this->canAccessCampus($request, (int) $workflow->campus_id)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);

        $reason = trim((string) ($data['reason'] ?? ''));
        $authUserId = (int) ($request->attributes->get('auth_user')->id ?? 0);

        $payload = [
            'waived_at' => now()->toIso8601String(),
            'waived_by_user_id' => $authUserId,
            'decision' => 'approved_without_makeup',
        ];
        if ($reason !== '') {
            $payload['waive_reason'] = $reason;
        }
        try {
            $workflow = app(ExceptionWorkflowService::class)->approveLeave($workflow, 'no_makeup_needed', $payload);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'current_status' => $workflow->fresh()?->status], 422);
        }

        $workflow->refresh()->load(['student', 'studentClass', 'classSession', 'candidates']);

        return response()->json([
            'data' => [
                'workflow' => $this->serialize($workflow),
            ],
        ]);
    }

    public function reject(Request $request, int $id)
    {
        $workflow = ExceptionWorkflow::with(['studentClass', 'classSession'])->findOrFail($id);

        if (!$this->canAccessCampus($request, (int) $workflow->getAttribute('campus_id'))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate(['reason' => 'required|string|max:255']);
        $authUserId = (int) ($request->attributes->get('auth_user')->id ?? 0);

        try {
            $workflow = app(ExceptionWorkflowService::class)->rejectLeave($workflow, $data['reason'], $authUserId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $workflow->load(['student', 'studentClass', 'classSession', 'candidates']);
        return response()->json(['data' => ['workflow' => $this->serialize($workflow)]]);
    }

    private function authorizedCampusIds(Request $request, int $branchId): ?array
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return $branchId > 0 ? [$branchId] : [];
        }

        $allowed = array_values(array_unique(array_map('intval', $request->attributes->get('auth_campus_ids', []))));
        if ($branchId > 0) {
            return in_array($branchId, $allowed, true) ? [$branchId] : null;
        }

        return $allowed;
    }

    private function canAccessCampus(Request $request, int $campusId): bool
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return true;
        }

        $allowed = array_map('intval', $request->attributes->get('auth_campus_ids', []));
        return in_array($campusId, $allowed, true);
    }

    private function serialize(ExceptionWorkflow $workflow, bool $withCandidates = false): array
    {
        $session = $workflow->classSession;
        $data = [
            'id' => (int) $workflow->id,
            'type' => $workflow->type,
            'status' => $workflow->status,
            'severity' => $workflow->severity,
            'campus_id' => (int) $workflow->campus_id,
            'due_at' => optional($workflow->due_at)->toIso8601String(),
            'created_at' => optional($workflow->created_at)->toIso8601String(),
            'student' => $workflow->student ? [
                'id' => (int) $workflow->student->id,
                'name' => $workflow->student->name,
            ] : null,
            'student_class' => $workflow->studentClass ? [
                'id' => (int) $workflow->studentClass->ID,
                'subject_id' => (int) ($workflow->studentClass->SubjectID ?? 0),
                'teacher_id' => (int) ($workflow->studentClass->TeacherID ?? 0),
                'schedule_mode' => strtolower((string) ($workflow->studentClass->ScheduleMode ?? 'count')),
                'start_date' => $workflow->studentClass->StartDate
                    ? Carbon::parse($workflow->studentClass->StartDate)->toDateString()
                    : null,
                'end_date' => $workflow->studentClass->EndDate
                    ? Carbon::parse($workflow->studentClass->EndDate)->toDateString()
                    : null,
            ] : null,
            'class_session' => $session ? [
                'id' => (int) $session->id,
                'date' => (string) $session->SessionDate,
                'start_time' => $this->trimToHM($session->StartTime),
                'end_time' => $this->trimToHM($session->EndTime),
                'status' => $session->Status,
            ] : null,
            'payload' => $workflow->payload ?? [],
        ];

        if ($withCandidates) {
            $data['candidates'] = $workflow->candidates
                ->sortBy('rank')
                ->values()
                ->map(fn ($candidate) => $this->serializeCandidate($candidate))
                ->all();
        }

        return $data;
    }

    private function serializeCandidate($candidate): array
    {
        return [
            'id' => (int) $candidate->id,
            'workflow_id' => (int) $candidate->workflow_id,
            'rank' => (int) $candidate->rank,
            'candidate_date' => optional($candidate->candidate_date)->toDateString(),
            'start_time' => $this->trimToHM($candidate->start_time),
            'end_time' => $this->trimToHM($candidate->end_time),
            'teacher_id' => $candidate->teacher_id ? (int) $candidate->teacher_id : null,
            'room_id' => $candidate->room_id ? (int) $candidate->room_id : null,
            'status' => $candidate->status,
            'score' => (int) $candidate->score,
            'reasons' => $candidate->reasons ?? [],
            'expires_at' => optional($candidate->expires_at)->toIso8601String(),
        ];
    }

    private function serializeSchedule(Schedule $schedule): array
    {
        return [
            'id' => (int) $schedule->id,
            'status' => $schedule->status,
            'type' => $schedule->type,
            'schedule_date' => (string) $schedule->schedule_date,
            'start_time' => $this->trimToHM($schedule->start_time),
            'end_time' => $this->trimToHM($schedule->end_time),
        ];
    }

    private function serializeClassSession(ClassSession $session): array
    {
        return [
            'id' => (int) $session->id,
            'status' => $session->Status,
            'session_date' => (string) $session->SessionDate,
            'start_time' => $this->trimToHM($session->StartTime),
            'end_time' => $this->trimToHM($session->EndTime),
        ];
    }

    public function candidateStillHasCapacity(ExceptionWorkflow $workflow, ExceptionWorkflowCandidate $candidate): bool
    {
        $workflow->loadMissing('studentClass');
        $course = $workflow->studentClass;
        if (!$course) {
            return false;
        }

        $candidateCourse = clone $course;
        $teacherId = $candidate->getAttribute('teacher_id');
        $roomId = $candidate->getAttribute('room_id');
        if ($teacherId) {
            $candidateCourse->TeacherID = (int) $teacherId;
        }
        if ($roomId) {
            $candidateCourse->room_id = (int) $roomId;
        }

        return app(ScheduleGuardService::class)->validateCourseOccurrence(
            $candidateCourse,
            (int) $workflow->campus_id,
            Carbon::parse($candidate->candidate_date)->toDateString(),
            $this->trimToHM($candidate->start_time),
            $this->trimToHM($candidate->end_time),
        ) === [];
    }

    private function durationHours(string $startTime, string $endTime): float
    {
        $start = Carbon::parse($startTime);
        $end = Carbon::parse($endTime);
        if (!$end->gt($start)) {
            return 0.5;
        }

        return round($start->diffInMinutes($end) / 60, 2);
    }

    private function trimToHM(?string $time): string
    {
        if (!$time) {
            return '';
        }

        return preg_replace('/^(\d{1,2}:\d{2}).*$/', '$1', $time);
    }

    private function appendNote(?string $note, string $suffix): string
    {
        $current = trim((string) $note);
        if ($current === '') return $suffix;
        if (str_contains($current, $suffix)) return $current;
        return $current . '|' . $suffix;
    }

    private function isDateModeCourse($workflow): bool
    {
        $course = method_exists($workflow, 'getRelation')
            ? $workflow->getRelation('studentClass')
            : null;
        $mode = method_exists($course, 'getAttribute')
            ? $course->getAttribute('ScheduleMode')
            : null;

        return strtolower((string) ($mode ?? 'count')) === 'date';
    }

    private function monthlyLeaveRequiresNoMakeupResponse()
    {
        return response()->json([
            'code' => 'monthly_leave_no_makeup',
            'message' => '月結課程請假不安排補課；請核准不補課，系統只會標記原堂請假。',
            'next_step' => 'waive_without_makeup',
            'next_actions' => [[
                'code' => 'waive_without_makeup',
                'label' => '核准不補課',
                'available' => true,
            ]],
        ], 422);
    }
}
