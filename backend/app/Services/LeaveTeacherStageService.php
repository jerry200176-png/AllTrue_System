<?php

namespace App\Services;

use App\Http\Controllers\ExceptionWorkflowController;
use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\ExceptionWorkflowCandidate;
use App\Models\Notification;
use App\Models\StudentClass;
use App\Support\DeadlockRetry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * #6224 v1: the teacher stage of a parent leave case.
 * teacher_pending -> (teacher confirms, optionally offering 1-5 slots) parent_choosing -> confirmed (booked by
 * ExceptionWorkflowService::bookCandidate, the same path the director uses). Exceptions end as escalated.
 */
class LeaveTeacherStageService
{
    public const MAX_SLOTS = 5;
    public const SUGGEST_WINDOW_DAYS = 14;

    public function __construct(
        private readonly ExceptionWorkflowService $workflows,
        private readonly ExceptionWorkflowController $booking,
        private readonly NotificationDeliveryService $deliveries,
        private readonly ExceptionWorkflowCandidateGenerator $candidateGenerator,
    ) {
    }

    public function enabled(int $campusId): bool
    {
        return in_array($campusId, config('leave_teacher.campus_ids', []), true);
    }

    /** Extra createOrGet attributes for a new leave case; empty (old director flow) when the campus flag is off or the leave is late. */
    public function initialAttributes(int $campusId, StudentClass $course, ClassSession $session, bool $isLate): array
    {
        if ($isLate || $this->isMonthly($course) || !$this->enabled($campusId)) {
            return [];
        }
        $teacherId = SubstituteScheduleService::effectiveInstructorUserId(
            (int) $course->ID,
            substr((string) $session->getAttribute('SessionDate'), 0, 10),
            (int) $course->TeacherID,
            substr((string) $session->getAttribute('StartTime'), 0, 5),
        );

        return ['status' => ExceptionWorkflow::TEACHER_PENDING, 'teacher_user_id' => $teacherId ?: null];
    }

    /** Monthly-billed (date mode) courses never get a makeup; the director waives them (same rule as confirm-candidate). */
    private function isMonthly(?StudentClass $course): bool
    {
        return strtolower((string) ($course->ScheduleMode ?? 'count')) === 'date';
    }

    /** @throws ExceptionWorkflowStageException */
    private function assertTeacherStageAllowed(ExceptionWorkflow $w): void
    {
        if (!empty($w->payload['is_late'])) {
            throw new ExceptionWorkflowStageException('遲請假要由主任處理', 409, 'late_leave');
        }
        if ($this->isMonthly($w->studentClass)) {
            throw new ExceptionWorkflowStageException('月結課程請假不安排補課，請主任處理', 422, 'monthly_leave_no_makeup');
        }
    }

    /** Called once for a freshly created case. */
    public function onCreated(ExceptionWorkflow $workflow): void
    {
        if ($workflow->status === ExceptionWorkflow::TEACHER_PENDING && (int) $workflow->teacher_user_id > 0) {
            $this->deliveries->record((int) $workflow->id, 'teacher', (int) $workflow->teacher_user_id);
        }
    }

    // ── Teacher ─────────────────────────────────────────────────────────

    /** @return \Illuminate\Database\Eloquent\Collection<int, ExceptionWorkflow> */
    public function pendingFor(string $role, int $userId, array $campusIds)
    {
        $q = ExceptionWorkflow::query()->with(['student', 'classSession'])
            ->where('type', 'student_leave')->where('status', ExceptionWorkflow::TEACHER_PENDING);
        if ($role === 'teacher') {
            $q->where('teacher_user_id', $userId);
        } elseif ($role !== 'super_admin') {
            $q->whereIn('campus_id', $campusIds ?: [0]);
        }

        return $q->orderBy('due_at')->limit(100)->get();
    }

    /**
     * Authorize and compute on-demand conflict-free makeup slot suggestions for a single pending case.
     *
     * @return array<int, array{date: string, start_time: string, end_time: string, note: string}>
     * @throws ExceptionWorkflowStageException
     */
    public function suggestSlotsFor(int $workflowId, string $role, int $userId, array $campusIds, int $limit = self::MAX_SLOTS): array
    {
        $w = ExceptionWorkflow::query()->with(['studentClass', 'classSession'])->whereKey($workflowId)->first();
        if (!$w || $w->type !== 'student_leave') {
            throw new ExceptionWorkflowStageException('找不到這筆請假', 404, 'not_found');
        }
        $own = $role === 'teacher'
            ? ((int) $w->teacher_user_id === $userId && in_array((int) $w->campus_id, $campusIds, true))
            : ($role === 'super_admin' || in_array((int) $w->campus_id, $campusIds, true));
        if (!$own) {
            throw new ExceptionWorkflowStageException('這筆請假不是你的課', 403, 'forbidden');
        }
        $this->assertTeacherStageAllowed($w);
        if ($w->status !== ExceptionWorkflow::TEACHER_PENDING) {
            throw new ExceptionWorkflowStageException('這筆請假已經處理過了', 409, 'not_pending');
        }

        return $this->suggestSlots($w, $limit);
    }

    /**
     * Read-only conflict-free makeup slot suggestions for the teacher to choose from.
     * Every returned slot preserves the original lesson's exact duration and passes both
     * ExceptionWorkflowCandidateGenerator and the same ScheduleGuardService teacher/room/student
     * overlap checks used at booking time (filtering before applying the result limit).
     *
     * @return array<int, array{date: string, start_time: string, end_time: string, note: string}>
     */
    public function suggestSlots(ExceptionWorkflow $w, int $limit = self::MAX_SLOTS): array
    {
        $w->loadMissing(['studentClass', 'classSession']);
        if (!$w->studentClass || !$w->classSession || $this->isMonthly($w->studentClass) || !empty($w->payload['is_late'])) {
            return [];
        }

        $tz = config('app.timezone', 'Asia/Taipei');
        $now = now($tz);
        $sourceDate = Carbon::parse($w->classSession->SessionDate, $tz)->startOfDay();
        $start = $now->copy()->startOfDay()->addDay()->max($sourceDate->copy()->addDay());
        $end = $start->copy()->addDays(self::SUGGEST_WINDOW_DAYS - 1);
        $preferredStart = substr((string) $w->classSession->StartTime, 0, 5);
        $exactDurationMinutes = $this->sourceDurationMinutes($w->classSession, $w->studentClass);

        $verified = [];
        $seen = [];
        $accept = function (array $raw) use ($w, $tz, $now, $exactDurationMinutes, &$verified, &$seen): bool {
            $date = Carbon::parse((string) $raw['candidate_date'], $tz)->toDateString();
            $startTime = substr((string) $raw['start_time'], 0, 5);
            $startAt = Carbon::parse("{$date} {$startTime}", $tz);
            $endAt = $startAt->copy()->addMinutes($exactDurationMinutes);
            if ($endAt->toDateString() !== $date) {
                return false;
            }
            $endTime = $endAt->format('H:i');
            $dedupKey = "{$date}|{$startTime}|{$endTime}";
            if (isset($seen[$dedupKey]) || $endTime <= $startTime || $startAt->lte($now)) {
                return false;
            }
            $candidate = new ExceptionWorkflowCandidate([
                'workflow_id' => $w->id,
                'candidate_date' => $date,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'teacher_id' => $w->teacher_user_id ?: null,
            ]);
            if (!$this->slotFree($w, $candidate, false)) {
                return false;
            }
            $seen[$dedupKey] = true;
            $verified[] = [
                'date' => $date,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'note' => (string) (($raw['reasons'][0] ?? null) ?: '老師與學生皆無衝堂'),
            ];

            return true;
        };

        try {
            $this->candidateGenerator->preview(
                $w,
                $start->toDateString(),
                $end->toDateString(),
                $limit,
                (int) $w->teacher_user_id > 0 ? (int) $w->teacher_user_id : null,
                $preferredStart !== '' ? $preferredStart : null,
                $accept,
            );
        } catch (\Throwable) {
            // An outage must not tell the teacher that the student has no available times.
            Log::warning('leave_teacher.suggestions_unavailable');
            throw new ExceptionWorkflowStageException('補課時段載入失敗，請再試一次。', 503, 'suggestions_unavailable');
        }

        return $verified;
    }

    private function sourceDurationMinutes(ClassSession $session, StudentClass $course): int
    {
        $startStr = substr((string) ($session->StartTime ?? ''), 0, 5);
        $endStr = substr((string) ($session->EndTime ?? ''), 0, 5);
        if ($startStr !== '' && $endStr !== '') {
            $start = Carbon::parse($startStr);
            $end = Carbon::parse($endStr);
            if ($end->gt($start)) {
                return max(1, (int) $start->diffInMinutes($end));
            }
        }

        return max(30, (int) ($course->SessionDuration ?? 120));
    }

    /**
     * @param  array<int, array{date: string, start_time: string, end_time: string}>  $slots
     * @throws ExceptionWorkflowStageException
     */
    public function teacherConfirm(int $workflowId, string $role, int $userId, array $campusIds, string $key, array $slots): ExceptionWorkflow
    {
        if (count($slots) > self::MAX_SLOTS) {
            throw new ExceptionWorkflowStageException('最多提供 5 個補課時段', 422, 'too_many_slots');
        }

        return DB::transaction(function () use ($workflowId, $role, $userId, $campusIds, $key, $slots) {
            $w = ExceptionWorkflow::query()->with('studentClass')->whereKey($workflowId)->lockForUpdate()->first();
            if (!$w || $w->type !== 'student_leave') {
                throw new ExceptionWorkflowStageException('找不到這筆請假', 404, 'not_found');
            }
            $own = $role === 'teacher'
                ? (int) $w->teacher_user_id === $userId
                : ($role === 'super_admin' || in_array((int) $w->campus_id, $campusIds, true));
            if (!$own) {
                throw new ExceptionWorkflowStageException('這筆請假不是你的課', 403, 'forbidden');
            }
            $this->assertTeacherStageAllowed($w);
            if (($w->payload['teacher_confirm_key'] ?? null) === $key) {
                return $w; // duplicate submit: same answer, nothing processed twice
            }
            if ($w->status !== ExceptionWorkflow::TEACHER_PENDING) {
                throw new ExceptionWorkflowStageException('這筆請假已經處理過了', 409, 'not_pending');
            }

            $candidates = [];
            foreach (array_values($slots) as $i => $slot) {
                $candidates[] = $this->buildSlot($w, $slot, $i + 1);
            }

            $now = now();
            $w->teacher_confirmed_at = $now;
            $payload = array_merge($w->payload ?? [], ['teacher_confirm_key' => $key, 'teacher_confirmed_by' => $userId]);
            if ($candidates) {
                $this->workflows->replaceCandidates($w, $candidates);
                $w->status = ExceptionWorkflow::PARENT_CHOOSING;
                $w->offered_at = $now;
                $this->deliveries->record((int) $w->id, 'parent', (int) $w->student_id);
            } else {
                // No slots offered: the director arranges the makeup as before.
                $w->status = ExceptionWorkflow::TEACHER_CONFIRMED;
            }
            $w->payload = $payload;
            $w->save();

            return $w;
        }, DeadlockRetry::ATTEMPTS);
    }

    /** Validate one offered slot now (teacher/student/room/cross-campus) and shape it as a candidate row. */
    private function buildSlot(ExceptionWorkflow $w, array $slot, int $rank): array
    {
        $date = Carbon::parse($slot['date'])->toDateString();
        $start = substr((string) $slot['start_time'], 0, 5);
        $end = substr((string) $slot['end_time'], 0, 5);
        $startAt = Carbon::parse("{$date} {$start}", config('app.timezone', 'Asia/Taipei'));
        if ($end <= $start || $startAt->lte(now())) {
            throw new ExceptionWorkflowStageException("時段 {$rank} 的日期或時間不正確", 422, 'bad_slot');
        }
        $candidate = new ExceptionWorkflowCandidate([
            'workflow_id' => $w->id, 'candidate_date' => $date, 'start_time' => $start, 'end_time' => $end,
            'teacher_id' => $w->teacher_user_id ?: null,
        ]);
        if (!$this->slotFree($w, $candidate)) {
            throw new ExceptionWorkflowStageException("時段 {$rank} 已經有課或被占用，請換一個", 422, 'slot_unavailable');
        }

        return [
            'rank' => $rank, 'candidate_date' => $date, 'start_time' => $start, 'end_time' => $end,
            'teacher_id' => $w->teacher_user_id ?: null, 'room_id' => null, 'status' => 'available',
            'reasons' => ['source' => 'teacher'], 'expires_at' => $startAt,
        ];
    }

    /**
     * Teacher/room/campus capacity checked via ScheduleGuardService (lock=true inside write transactions,
     * lock=false for read-only suggestion screening), plus the student's own other lessons on any campus.
     */
    private function slotFree(ExceptionWorkflow $w, ExceptionWorkflowCandidate $candidate, bool $lock = true): bool
    {
        $w->loadMissing(['studentClass', 'classSession']);
        $date = Carbon::parse($candidate->candidate_date)->toDateString();
        $start = substr((string) $candidate->start_time, 0, 5);
        $end = substr((string) $candidate->end_time, 0, 5);
        $source = $w->classSession
            ? ['date' => substr((string) $w->classSession->SessionDate, 0, 10), 'start_time' => substr((string) $w->classSession->StartTime, 0, 5)]
            : null;
        $guard = app(ScheduleGuardService::class);

        return $w->studentClass !== null
            && $guard->validateCourseOccurrence($w->studentClass, (int) $w->campus_id, $date, $start, $end, $lock, $source) === []
            && $guard->studentOverlapConflict($w->studentClass, $date, $start, $end) === null;
    }

    // ── Parent ──────────────────────────────────────────────────────────

    /** @return array{workflow: ExceptionWorkflow, slots: \Illuminate\Support\Collection<int, ExceptionWorkflowCandidate>} */
    public function slotsForParent(int $workflowId, int $studentId): array
    {
        $w = $this->ownedByStudent($workflowId, $studentId);
        $slots = $w->status === ExceptionWorkflow::PARENT_CHOOSING
            ? $w->candidates()->where('status', 'available')->where('expires_at', '>', now())->orderBy('rank')->get()
            : collect();

        return ['workflow' => $w, 'slots' => $slots];
    }

    private function ownedByStudent(int $workflowId, int $studentId): ExceptionWorkflow
    {
        $w = ExceptionWorkflow::query()->whereKey($workflowId)->where('type', 'student_leave')->first();
        if (!$w) {
            throw new ExceptionWorkflowStageException('找不到這筆請假', 404, 'not_found');
        }
        if ((int) $w->student_id !== $studentId) {
            throw new ExceptionWorkflowStageException('這不是你孩子的請假', 403, 'forbidden');
        }

        return $w;
    }

    /**
     * One transaction: lock the case, the teacher and the course, re-check the slot, then book through
     * ExceptionWorkflowService::bookCandidate. A slot taken in the meantime is a 409 and counts as a failed pick.
     *
     * @throws ExceptionWorkflowStageException
     */
    public function parentPick(int $workflowId, int $studentId, int $candidateId, string $key): ExceptionWorkflow
    {
        $this->ownedByStudent($workflowId, $studentId);

        $booked = null;
        $conflict = DB::transaction(function () use ($workflowId, $candidateId, $key, &$booked) {
            $w = ExceptionWorkflow::query()->with('studentClass')->whereKey($workflowId)->lockForUpdate()->first();
            $this->assertTeacherStageAllowed($w);
            if (($w->payload['parent_pick_key'] ?? null) === $key && $w->status === 'confirmed') {
                $booked = $w;
                return false; // duplicate submit
            }
            if ($w->status !== ExceptionWorkflow::PARENT_CHOOSING) {
                throw new ExceptionWorkflowStageException('這筆請假現在不能選時段', 409, 'not_choosing');
            }
            $candidate = ExceptionWorkflowCandidate::where('workflow_id', $w->id)->whereKey($candidateId)->first();
            if (!$candidate) {
                throw new ExceptionWorkflowStageException('沒有這個時段', 404, 'slot_not_found');
            }

            $free = $candidate->status === 'available'
                && !Carbon::make($candidate->expires_at)?->isPast()
                && $this->slotFree($w, $candidate);
            if (!$free) {
                $payload = $w->payload ?? [];
                if (($payload['failed_pick_key'] ?? null) !== $key) { // a retry of the same pick counts once
                    $w->failed_picks = (int) $w->failed_picks + 1;
                    $payload['failed_pick_key'] = $key;
                    $w->payload = $payload;
                    $w->save();
                }
                $candidate->status = 'taken';
                $candidate->save();
                return true;
            }

            $this->booking->bookCandidate($w, $candidate, $w->studentClass, ['booked_by' => 'parent', 'parent_pick_key' => $key]);
            $booked = $w;
            return false;
        }, DeadlockRetry::ATTEMPTS);

        if ($conflict) {
            throw new ExceptionWorkflowStageException('這個時段剛被排走了，請再選一個', 409, 'slot_taken');
        }

        return $booked;
    }

    // ── Escalation ──────────────────────────────────────────────────────

    /** v1: no teacher channel exists yet, so this is never the reason. v2 plugs the LINE binding in here. */
    public function noReachableChannel(ExceptionWorkflow $w): bool
    {
        return false;
    }

    /** First matching escalation reason for a case in the teacher stage, or null for a normal case. */
    public function escalationReason(ExceptionWorkflow $w, Carbon $now): ?string
    {
        $payload = $w->payload ?? [];
        if ($w->status === ExceptionWorkflow::TEACHER_PENDING) {
            if (!empty($payload['is_late'])) {
                return 'late_leave';
            }
            if ((int) $w->teacher_user_id <= 0) {
                return 'no_teacher';
            }
            if ($this->noReachableChannel($w)) {
                return 'no_channel';
            }
            $start = isset($payload['session_start_at']) ? Carbon::parse($payload['session_start_at']) : null;
            if ($start && $start->lte($now->copy()->addHours((int) config('leave_teacher.teacher_deadline_hours', 12)))) {
                return 'teacher_unconfirmed';
            }
        } elseif ($w->status === ExceptionWorkflow::PARENT_CHOOSING) {
            if (!$w->candidates()->where('status', 'available')->where('expires_at', '>', $now)->exists()) {
                return 'no_slots_left';
            }
            if ((int) $w->failed_picks >= (int) config('leave_teacher.max_failed_picks', 2)) {
                return 'failed_picks';
            }
            if ($w->offered_at && $w->offered_at->lte($now->copy()->subHours((int) config('leave_teacher.parent_choose_hours', 48)))) {
                return 'parent_no_choice';
            }
        }

        return null;
    }

    /** Mark due cases escalated and tell the director once each (SourceKey dedupe). Returns how many. */
    public function escalateDue(?Carbon $now = null): int
    {
        $now ??= now();
        $count = 0;
        $ids = ExceptionWorkflow::query()->where('type', 'student_leave')
            ->whereIn('status', [ExceptionWorkflow::TEACHER_PENDING, ExceptionWorkflow::PARENT_CHOOSING])
            ->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $now, &$count) {
                $w = ExceptionWorkflow::query()->whereKey($id)->lockForUpdate()->first();
                $reason = $w ? $this->escalationReason($w, $now) : null;
                if (!$reason) {
                    return;
                }
                $w->status = ExceptionWorkflow::ESCALATED;
                $w->escalated_at = $now;
                $w->escalation_reason = $reason;
                $w->save();
                Notification::query()->updateOrCreate(
                    ['SourceKey' => "leave-escalation:{$w->id}"],
                    [
                        'CampusID' => (int) $w->campus_id,
                        'Type' => 'leave_escalation',
                        'Severity' => 'high',
                        'Title' => '請假案件需要主任處理',
                        'Body' => '有一筆請假卡住了，請到待辦處理。',
                        'SourceType' => 'exception_workflow',
                        'SourceID' => (string) $w->id,
                        'Payload' => ['workflow_id' => (int) $w->id, 'reason' => $reason],
                        'OccurredAt' => $now,
                        'ResolvedAt' => null,
                    ]
                );
                $count++;
            });
        }

        return $count;
    }
}
