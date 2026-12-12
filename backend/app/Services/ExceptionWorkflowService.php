<?php

namespace App\Services;

use App\Models\ExceptionWorkflow;
use App\Models\ClassSession;
use App\Support\DeadlockRetry;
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
                return $existing->isClosed() ? $this->reopen($existing, $attributes) : $existing;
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
                'teacher_user_id',
            ] as $key) {
                if (array_key_exists($key, $attributes)) {
                    $payload[$key] = $attributes[$key];
                }
            }

            return ExceptionWorkflow::create($payload);
        });
    }

    /**
     * A new leave request for a lesson whose earlier case was closed (rejected, then asked again). One case per lesson,
     * so it starts over instead of staying closed where nobody sees it; the old outcome is kept in payload.previous.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function reopen(ExceptionWorkflow $case, array $attributes): ExceptionWorkflow
    {
        $old = $case->payload ?? [];
        $payload = array_merge($attributes['payload'] ?? [], [
            'previous' => ['payload' => array_diff_key($old, ['previous' => 0])] + $case->only(['status', 'closed_at', 'closed_reason']),
        ]);
        // 撤銷請假 puts the lesson back but leaves the booked makeup. While that makeup stands, the director decides: the
        // teacher stage would let the family book a second one unseen.
        $makeupId = (int) ($old['confirmed_class_session_id'] ?? $old['existing_makeup']['class_session_id'] ?? 0);
        $makeup = $makeupId > 0 ? ClassSession::query()->find($makeupId) : null;
        if ($makeup && !in_array(strtolower((string) $makeup->Status), SessionStatus::futureReservationExclusionStatuses(), true)) {
            $attributes = ['status' => 'open', 'teacher_user_id' => null] + $attributes;
            $payload['existing_makeup'] = [
                'class_session_id' => $makeupId, 'date' => substr((string) $makeup->SessionDate, 0, 10), 'start_time' => substr((string) $makeup->StartTime, 0, 5),
            ];
        }
        $case->candidates()->delete();
        $case->fill(array_merge([
            'status' => 'open', 'closed_at' => null, 'closed_reason' => null, 'teacher_user_id' => null, 'teacher_confirmed_at' => null,
            'offered_at' => null, 'failed_picks' => 0, 'escalated_at' => null, 'escalation_reason' => null,
        ], $attributes, ['payload' => $payload]))->save();

        return $case;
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
            // Checked under the lock: a parent may have booked a makeup while the director was pressing 不補課.
            if ($locked->isClosed()) {
                throw new \InvalidArgumentException('此補課案件已結案，無法再標記為不補課');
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
        }, DeadlockRetry::ATTEMPTS);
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
            if ($locked->isClosed()) {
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
        }, DeadlockRetry::ATTEMPTS);
    }

    private function appendNote(?string $note, string $suffix): string
    {
        $current = trim((string) $note);
        if ($current === '') return $suffix;
        if (str_contains($current, $suffix)) return $current;
        return $current . '|' . $suffix;
    }
}
