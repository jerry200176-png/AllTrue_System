<?php

namespace App\Services;

use App\Models\ExceptionWorkflow;
use App\Models\ExceptionWorkflowCandidate;
use App\Models\Schedule;
use Carbon\Carbon;
use App\Models\ClassSession;
use App\Support\SessionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ExceptionWorkflowService
{
    /**
     * Create a workflow once per source key. Repeated calls return the original
     * record so parent retries or duplicate button clicks do not fork the case.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createOrGet(array $attributes): ExceptionWorkflow
    {
        $sourceKey = trim((string) ($attributes['source_key'] ?? ''));
        if ($sourceKey === '') {
            throw new \InvalidArgumentException('source_key is required');
        }

        return DB::transaction(function () use ($sourceKey, $attributes) {
            $existing = ExceptionWorkflow::where('source_key', $sourceKey)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing;
            }

            $payload = [
                'source_key' => $sourceKey,
                'campus_id' => (int) ($attributes['campus_id'] ?? 0),
                'type' => (string) ($attributes['type'] ?? 'student_leave'),
                'status' => (string) ($attributes['status'] ?? 'open'),
                'severity' => (string) ($attributes['severity'] ?? 'medium'),
            ];

            foreach ([
                'student_id',
                'student_class_id',
                'class_session_id',
                'source_type',
                'source_id',
                'owner_user_id',
                'due_at',
                'closed_at',
                'closed_reason',
                'payload',
                'created_by_user_id',
                'parent_session_id',
            ] as $key) {
                if (array_key_exists($key, $attributes)) {
                    $payload[$key] = $attributes[$key];
                }
            }

            return ExceptionWorkflow::create($payload);
        });
    }

    /**
     * @param  array<int>  $campusIds  Empty array means all campuses.
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\ExceptionWorkflow>
     */
    public function queryForCampusIds(array $campusIds): Builder
    {
        $query = ExceptionWorkflow::query();
        $ids = array_values(array_unique(array_map('intval', $campusIds)));

        if (!empty($ids)) {
            $query->whereIn('campus_id', $ids);
        }

        return $query->orderByRaw('due_at IS NULL ASC')
            ->orderBy('due_at')
            ->orderByDesc('id');
    }

    /**
     * Replace the candidate snapshot for one workflow. The confirmation path
     * must still re-check conflicts; candidates are recommendations, not locks.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     */
    public function replaceCandidates(ExceptionWorkflow $workflow, array $candidates): void
    {
        DB::transaction(function () use ($workflow, $candidates) {
            $workflow->candidates()->delete();

            foreach ($candidates as $candidate) {
                $workflow->candidates()->create([
                    'rank' => (int) ($candidate['rank'] ?? 1),
                    'candidate_date' => $candidate['candidate_date'],
                    'start_time' => $candidate['start_time'],
                    'end_time' => $candidate['end_time'],
                    'teacher_id' => $candidate['teacher_id'] ?? null,
                    'room_id' => $candidate['room_id'] ?? null,
                    'status' => (string) ($candidate['status'] ?? 'available'),
                    'score' => (int) ($candidate['score'] ?? 0),
                    'reasons' => $candidate['reasons'] ?? null,
                    'expires_at' => $candidate['expires_at'],
                ]);
            }
        });
    }

    /** Resolve the original parent request and operational session together. */
    public function approveLeave(ExceptionWorkflow $workflow, string $closedReason, array $payload = []): ExceptionWorkflow
    {
        return DB::transaction(function () use ($workflow, $closedReason, $payload) {
            /** @var ExceptionWorkflow|null $locked */
            $locked = ExceptionWorkflow::query()
                ->where('id', (int) $workflow->getAttribute('id'))
                ->lockForUpdate()
                ->first();
            if (!$locked) {
                throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
            }
            $classSessionId = (int) $locked->getAttribute('class_session_id');
            /** @var ClassSession|null $session */
            $session = $classSessionId > 0
                ? ClassSession::query()->where('id', $classSessionId)->lockForUpdate()->first()
                : null;

            if ($session && in_array(strtolower((string) $session->getAttribute('Status')), [SessionStatus::LEAVE_REQUESTED, SessionStatus::SCHEDULED, 'rescheduled'], true)) {
                // Parent approvals are a second writer for leave. Keep them
                // on the same artifact-voiding writer as attendance/schedule
                // flows. In date mode this is deliberately leave-only: no
                // tail, no future-date move, and no EndDate change.
                CourseLeaveCascadeService::markSessionLeaveOnly($session, 'parent-leave-approved');
            }

            $locked->setAttribute('status', $closedReason === 'candidate_confirmed' ? 'confirmed' : 'waived');
            $locked->setAttribute('closed_at', now());
            $locked->setAttribute('closed_reason', $closedReason);
            $locked->setAttribute('payload', array_merge($locked->getAttribute('payload') ?? [], $payload, [
                'approved_at' => now()->toIso8601String(),
            ]));
            $locked->save();

            return $locked;
        });
    }

    /** Reject a pending parent request and restore the session to scheduled. */
    public function rejectLeave(ExceptionWorkflow $workflow, string $reason, int $operatorId = 0): ExceptionWorkflow
    {
        return DB::transaction(function () use ($workflow, $reason, $operatorId) {
            /** @var ExceptionWorkflow|null $locked */
            $locked = ExceptionWorkflow::query()
                ->where('id', (int) $workflow->getAttribute('id'))
                ->lockForUpdate()
                ->first();
            if (!$locked) {
                throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
            }
            if ($locked->getAttribute('closed_at') || in_array($locked->getAttribute('status'), ['confirmed', 'waived', 'rejected', 'closed'], true)) {
                throw new \InvalidArgumentException('此請假案件已結案，無法退回');
            }

            $classSessionId = (int) $locked->getAttribute('class_session_id');
            /** @var ClassSession|null $session */
            $session = $classSessionId > 0
                ? ClassSession::query()->where('id', $classSessionId)->lockForUpdate()->first()
                : null;
            if ($session && strtolower((string) $session->getAttribute('Status')) !== SessionStatus::LEAVE_REQUESTED) {
                throw new \InvalidArgumentException('原堂次已不是待審核請假狀態，無法退回');
            }

            if ($session) {
                $session->setAttribute('Status', SessionStatus::SCHEDULED);
                $session->setAttribute('Note', $this->appendNote($session->getAttribute('Note'), 'parent-leave-rejected'));
                $session->save();
            }

            $locked->setAttribute('status', 'rejected');
            $locked->setAttribute('closed_at', now());
            $locked->setAttribute('closed_reason', 'parent_leave_rejected');
            $locked->setAttribute('payload', array_merge($locked->getAttribute('payload') ?? [], [
                'rejected_at' => now()->toIso8601String(),
                'rejected_by_user_id' => $operatorId ?: null,
                'rejection_reason' => trim($reason),
            ]));
            $locked->save();

            return $locked;
        });
    }

    /**
     * Would the candidate slot still be free (teacher, student, room, cross-campus)? The candidate's
     * teacher/room override the course's. Callers that book must hold their own locks (see bookCandidate).
     */
    public function candidateAvailable(ExceptionWorkflow $workflow, ExceptionWorkflowCandidate $candidate): bool
    {
        $workflow->loadMissing('studentClass');
        $course = $workflow->studentClass;
        if (!$course) {
            return false;
        }

        $candidateCourse = clone $course;
        if ($candidate->getAttribute('teacher_id')) {
            $candidateCourse->TeacherID = (int) $candidate->getAttribute('teacher_id');
        }
        if ($candidate->getAttribute('room_id')) {
            $candidateCourse->room_id = (int) $candidate->getAttribute('room_id');
        }

        return app(ScheduleGuardService::class)->validateCourseOccurrence(
            $candidateCourse,
            (int) $workflow->campus_id,
            Carbon::parse($candidate->candidate_date)->toDateString(),
            $this->trimToHM($candidate->start_time),
            $this->trimToHM($candidate->end_time),
        ) === [];
    }

    /**
     * The one booking path for a makeup slot (director confirm-candidate and parent pick): creates the extra
     * schedule + session, turns the original lesson into leave, closes the workflow as confirmed. Idempotent
     * per workflow via payload ids. Course rows keep their deduction rules (no change here).
     *
     * @param  array<string, mixed>  $extraPayload merged into the workflow payload
     * @return array{0: Schedule, 1: ClassSession}
     */
    public function bookCandidate(ExceptionWorkflow $workflow, ExceptionWorkflowCandidate $candidate, array $extraPayload = []): array
    {
        $course = $workflow->studentClass;
        if (!$course) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
        }

        return DB::transaction(function () use ($workflow, $candidate, $course, $extraPayload) {
            $payload = $workflow->payload ?? [];
            $existingScheduleId = (int) ($payload['confirmed_schedule_id'] ?? 0);
            $existingSessionId = (int) ($payload['confirmed_class_session_id'] ?? 0);

            $schedule = $existingScheduleId > 0 ? Schedule::find($existingScheduleId) : null;
            $classSession = $existingSessionId > 0 ? ClassSession::find($existingSessionId) : null;
            $date = Carbon::parse($candidate->candidate_date)->toDateString();
            $startTime = $this->trimToHM($candidate->start_time);
            $endTime = $this->trimToHM($candidate->end_time);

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
        return $time ? preg_replace('/^(\d{1,2}:\d{2}).*$/', '$1', $time) : '';
    }

    private function appendNote(?string $note, string $suffix): string
    {
        $current = trim((string) $note);
        if ($current === '') return $suffix;
        if (str_contains($current, $suffix)) return $current;
        return $current . '|' . $suffix;
    }
}
