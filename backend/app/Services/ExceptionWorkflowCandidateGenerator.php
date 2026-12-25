<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Support\DeadlockRetry;
use App\Support\SessionStatus;
use App\Models\StudentClass;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ExceptionWorkflowCandidateGenerator
{
    public function __construct(private ExceptionWorkflowService $workflowService)
    {
    }

    /**
     * Compute conflict-free makeup candidates without modifying the database.
     *
     * @param  (callable(array<string, mixed>): bool)|null  $accept
     * @return array<int, array<string, mixed>>
     */
    public function preview(
        ExceptionWorkflow $workflow,
        string $startDate,
        string $endDate,
        int $limit = 10,
        ?int $teacherOverrideId = null,
        ?string $preferredStartTime = null,
        ?callable $accept = null,
    ): array {
        $workflow->loadMissing(['studentClass', 'classSession']);
        $course = $workflow->studentClass;
        $sourceSession = $workflow->classSession;
        if (!$course || !$sourceSession) {
            throw new \InvalidArgumentException('Workflow is missing course or session context.');
        }

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        if ($end->lt($start)) {
            throw new \InvalidArgumentException('end_date must be after start_date.');
        }

        // A makeup lesson replaces the missed lesson; it cannot be offered
        // before that lesson happened. Enforce this server-side as well as in
        // the dashboard so old clients cannot reintroduce an earlier date.
        $sourceDate = Carbon::parse($sourceSession->SessionDate)->startOfDay();
        $start = $start->max($sourceDate->copy()->addDay());

        $durationMinutes = $this->durationMinutes($sourceSession, $course);
        $durationSlots = max(1, (int) ceil($durationMinutes / 30));
        $teacherId = ($teacherOverrideId !== null && $teacherOverrideId > 0)
            ? $teacherOverrideId
            : (int) ($course->TeacherID ?? 0);
        $teachingCampusId = (int) ($course->teaching_campus_id ?? 0) ?: (int) $workflow->campus_id;
        $guard = app(ScheduleGuardService::class);
        $occupancy = $this->buildOccupancy($workflow, $teacherId, $teachingCampusId, $start, $end, $guard);
        // Candidate generation is only a recommendation, but it must not offer
        // a slot that the final ClassSession guard will reject for this student
        // under another contract. Keep this read-side snapshot aligned with
        // the write boundary while the confirmation path remains authoritative.
        $studentBusySlots = $this->buildStudentBusySlots($workflow, $start, $end, $teachingCampusId);
        // Keep the candidate set flexible across the whole window. A simple
        // date-first limit can fill every result with one morning's slots,
        // which makes a multi-day makeup window look artificially narrow.
        $candidateBuckets = [];
        $rank = 1;
        $now = Carbon::now();

        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $date = $cursor->toDateString();
            $dayOccupancy = $occupancy['entries_by_date'][$date] ?? [];
            for ($slot = $this->slotIndex('09:00'); $slot <= $this->slotIndex('21:00') - $durationSlots; $slot += 1) {
                $available = true;

                for ($offset = 0; $offset < $durationSlots; $offset += 1) {
                    if (!empty($studentBusySlots[$date][$slot + $offset])) {
                        $available = false;
                        break;
                    }
                }

                if (!$available) {
                    continue;
                }

                $startTime = $this->slotTime($slot);
                $endTime = $this->slotTime($slot + $durationSlots);
                $overlaps = array_values(array_filter($dayOccupancy, fn (array $entry) =>
                    $this->overlaps($startTime, $endTime, (string) $entry['start_time'], (string) $entry['end_time'])));
                $decision = $guard->teacherCapacityDecision(
                    (string) ($course->ClassType ?? 'one_on_one'),
                    ['day_of_week' => $cursor->dayOfWeekIso, 'start_time' => $startTime, 'end_time' => $endTime],
                    $overlaps,
                    $occupancy['incoming_trial_target'],
                );
                if (!$decision['allowed']) {
                    continue;
                }
                $count = $decision['distinct_students'];
                $names = [];
                foreach ($overlaps as $entry) {
                    $studentId = (int) ($entry['student_id'] ?? 0);
                    if ($studentId > 0 && !empty($occupancy['names'][$studentId])) {
                        $names[$studentId] = $occupancy['names'][$studentId];
                    }
                }
                $candidateBuckets[$date][] = [
                    'rank' => $rank,
                    'candidate_date' => $date,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'teacher_id' => $teacherId > 0 ? $teacherId : null,
                    'room_id' => $course->room_id ?? null,
                    'status' => $count === 0 ? 'available' : 'warning',
                    'score' => max(0, 100 - ($count * 15) - (($rank - 1) * 2)),
                    'reasons' => array_values(array_filter([
                        $count === 0 ? '老師此時段無其他學生' : '老師此時段尚有容量',
                        !empty($names) ? '同時段學生：' . implode('、', $names) : null,
                    ])),
                    'expires_at' => Carbon::parse("{$date} {$startTime}")->subMinutes(10)->toDateTimeString(),
                ];
                $rank += 1;
            }
        }

        if ($preferredStartTime !== null && preg_match('/^\d{2}:\d{2}/', $preferredStartTime) === 1) {
            $preferredMinutes = $this->minutesOfDay(substr($preferredStartTime, 0, 5));
            foreach ($candidateBuckets as &$dayCandidates) {
                usort($dayCandidates, function (array $a, array $b) use ($preferredMinutes): int {
                    $diffA = abs($this->minutesOfDay((string) $a['start_time']) - $preferredMinutes);
                    $diffB = abs($this->minutesOfDay((string) $b['start_time']) - $preferredMinutes);
                    if ($diffA !== $diffB) {
                        return $diffA <=> $diffB;
                    }

                    return $this->minutesOfDay((string) $a['start_time']) <=> $this->minutesOfDay((string) $b['start_time']);
                });
            }
            unset($dayCandidates);
        }

        // Round-robin by date: show at least one option per available day,
        // then fill each day with additional times until the requested limit.
        $candidates = [];
        $otherCampusBusy = [];
        $added = true;
        while ($added && count($candidates) < $limit) {
            $added = false;
            foreach ($candidateBuckets as $date => &$dayCandidates) {
                if (count($candidates) >= $limit) {
                    break;
                }
                while ($dayCandidates !== []) {
                    $candidate = array_shift($dayCandidates);
                    if ($teacherId > 0 && $teachingCampusId > 0 && Carbon::parse($date . ' ' . $candidate['end_time'])->gt($now)) {
                        $otherCampusBusy[$date] ??= $guard->otherCampusBusyIntervals(
                            $teacherId, $teachingCampusId, $date, (int) $workflow->student_id ?: null
                        );
                        foreach ($otherCampusBusy[$date] as [$otherStart, $otherEnd]) {
                            if ($this->overlaps($candidate['start_time'], $candidate['end_time'], $otherStart, $otherEnd)) {
                                continue 2;
                            }
                        }
                    }
                    if ($accept !== null && !$accept($candidate)) {
                        continue;
                    }
                    $candidate['rank'] = count($candidates) + 1;
                    $candidates[] = $candidate;
                    $added = true;
                    break;
                }
            }
            unset($dayCandidates);
        }

        return $candidates;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function generate(ExceptionWorkflow $workflow, string $startDate, string $endDate, int $limit = 10): array
    {
        $candidates = $this->preview($workflow, $startDate, $endDate, $limit);

        DB::transaction(function () use ($workflow, $candidates) {
            // A stale screen must not reopen a closed case or wipe the slots a parent is choosing from.
            $locked = ExceptionWorkflow::query()->whereKey($workflow->getKey())->lockForUpdate()->firstOrFail();
            $blocked = $locked->directorBlockedReason();
            if ($blocked !== null) {
                throw new ExceptionWorkflowStageException($blocked, 409, 'case_not_open');
            }
            $this->workflowService->replaceCandidates($locked, $candidates);
            $locked->status = 'candidate_ready';
            $locked->save();
        }, DeadlockRetry::ATTEMPTS);

        return $candidates;
    }

    /**
     * @return array{entries_by_date: array<string, array<int, array<string, mixed>>>, names: array<int, string>, incoming_trial_target: ?string}
     */
    private function buildOccupancy(ExceptionWorkflow $workflow, int $teacherId, int $teachingCampusId, Carbon $start, Carbon $end, ScheduleGuardService $guard): array
    {
        if ($teacherId <= 0) {
            return [
                'entries_by_date' => [],
                'names' => [],
                'incoming_trial_target' => null,
            ];
        }

        // #3639: ScheduleGuardService is the single source of truth for "is the teacher
        // busy" (Stop, voided/leave, branch, stale/leave schedule rows, TD-076 makeups).
        // Self-exclusions match validateCourseOccurrence: same course and same student.
        $courseId = (int) $workflow->getAttribute('student_class_id');
        $studentId = (int) $workflow->getAttribute('student_id');
        $entriesByDate = [];
        $studentIds = [];
        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $date = $cursor->toDateString();
            $entriesByDate[$date] = $guard->buildTeacherDateOccupancyEntries(
                $teacherId,
                $teachingCampusId,
                $date,
                null,
                $studentId ?: null,
                $courseId ?: null,
            );
            foreach ($entriesByDate[$date] as $entry) {
                $studentIds[(int) ($entry['student_id'] ?? 0)] = true;
            }
        }
        $isSuper = app()->bound('request') && request()->attributes->get('auth_role') === 'super_admin';
        $visible = $isSuper ? [] : (array_map('intval', (array) (app()->bound('request') ? request()->attributes->get('auth_campus_ids', []) : [])) ?: ((int) $workflow->campus_id > 0 ? [(int) $workflow->campus_id] : []));
        $names = DB::table('Student')->whereIn('id', array_keys($studentIds))->get(['id', 'name', 'CampusID'])->mapWithKeys(fn ($s) => [(int) $s->id => ($visible && !in_array((int) $s->CampusID, $visible, true)) ? '合作分校學生' : (string) $s->name])->all();

        $context = $guard->prepareTeacherCapacityContext($entriesByDate, $courseId ?: null);

        return [...$context, 'names' => $names];
    }

    private function overlaps(string $startA, string $endA, string $startB, string $endB): bool
    {
        return $this->minutesOfDay($startA) < $this->minutesOfDay($endB)
            && $this->minutesOfDay($endA) > $this->minutesOfDay($startB);
    }

    private function minutesOfDay(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    /**
     * Return 30-minute cells occupied by the same student in another active
     * contract. This mirrors the materializer's future reservation rule so a
     * cross-contract collision is removed during preview, not after confirm.
     *
     * @return array<string, array<int, true>>
     */
    private function buildStudentBusySlots(ExceptionWorkflow $workflow, Carbon $start, Carbon $end, int $teachingCampusId = 0): array
    {
        $workflow->loadMissing('studentClass');
        $course = $workflow->relationLoaded('studentClass')
            ? $workflow->getRelation('studentClass')
            : null;
        $studentId = (int) $workflow->getAttribute('student_id');
        $courseId = (int) $workflow->getAttribute('student_class_id');
        if ($course instanceof StudentClass) {
            $studentId = $studentId ?: (int) $course->getAttribute('StudentID');
            $courseId = $courseId ?: (int) $course->getKey();
        }
        $packageId = $course instanceof StudentClass
            ? (int) $course->getAttribute('PackageID')
            : 0;
        if ($studentId <= 0 || $courseId <= 0) {
            return [];
        }
        $trial = $course instanceof StudentClass && strtolower(trim((string) $course->ClassType)) === 'trial';
        $targetCampus = $teachingCampusId > 0 ? $teachingCampusId : ($course instanceof StudentClass ? $course->teachingCampusId() : (int) $workflow->campus_id);

        $busy = [];
        $sessions = ClassSession::query()
            ->from('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->leftJoin('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where('sc.StudentID', $studentId)
            ->where('cs.StudentClassID', '!=', $courseId)
            ->where(function ($query) {
                $query->where('sc.Stop', 0)
                    ->orWhereNull('sc.Stop')
                    ->orWhere('sc.Stop', 1); // kept only while it has lessons left: withoutUsedUpContracts()
            })
            ->whereNotIn('cs.Status', SessionStatus::futureReservationExclusionStatuses())
            ->where(fn ($q) => $q->whereRaw(StudentClass::teachingCampusSql().' <> ?', [$targetCampus])->when(!$trial, fn ($l) => $l->orWhereRaw("LOWER(COALESCE(sc.ClassType, '')) <> ?", ['trial'])))
            ->when($packageId > 0, function ($query) use ($packageId, $targetCampus) {
                $query->where(function ($packageQuery) use ($packageId, $targetCampus) {
                    $packageQuery->whereNull('sc.PackageID')
                        ->orWhere('sc.PackageID', '!=', $packageId)
                        ->orWhereRaw(StudentClass::teachingCampusSql().' <> ?', [$targetCampus]);
                });
            })
            ->whereDate('cs.SessionDate', '>=', $start->toDateString())
            ->whereDate('cs.SessionDate', '<=', $end->toDateString())
            ->where('cs.id', '!=', (int) $workflow->getAttribute('class_session_id'))
            ->get(['cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'sc.ID as contract_id', 'sc.Stop as contract_stop']);

        foreach ($this->withoutUsedUpContracts($sessions, $courseId) as $session) {
            $this->markBusySlots(
                $busy,
                Carbon::parse($session->SessionDate)->toDateString(),
                (string) $session->StartTime,
                (string) $session->EndTime,
            );
        }

        // A scheduled row can exist before ClassSession materialization. It is
        // still a reservation and must not be offered as a makeup candidate.
        $schedules = DB::table('schedules as s')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 's.student_course_id')
            ->leftJoin('Student as st', 'st.id', '=', 's.student_id')
            ->where('s.student_id', $studentId)
            ->where('s.status', 'scheduled')
            ->whereNull('s.original_schedule_id')
            ->where(function ($query) use ($courseId) {
                $query->whereNull('s.student_course_id')
                    ->orWhere('s.student_course_id', '!=', $courseId);
            })
            ->where(function ($query) {
                $query->whereNull('sc.ID')
                    ->orWhere('sc.Stop', 0)
                    ->orWhereNull('sc.Stop')
                    ->orWhere('sc.Stop', 1); // as above
            })
            ->where(function ($query) use ($trial, $targetCampus) {
                $query->whereRaw('COALESCE(sc.teaching_campus_id, st.CampusID, s.branch_id) <> ?', [$targetCampus])
                    ->when(!$trial, fn ($l) => $l->orWhereNull('sc.ClassType')->orWhereRaw("LOWER(sc.ClassType) <> ?", ['trial']));
            })
            ->when($packageId > 0, function ($query) use ($packageId, $targetCampus) {
                $query->where(function ($packageQuery) use ($packageId, $targetCampus) {
                    $packageQuery->whereNull('sc.PackageID')
                        ->orWhere('sc.PackageID', '!=', $packageId)
                        ->orWhereRaw('COALESCE(sc.teaching_campus_id, st.CampusID, s.branch_id) <> ?', [$targetCampus]);
                });
            })
            ->whereDate('s.schedule_date', '>=', $start->toDateString())
            ->whereDate('s.schedule_date', '<=', $end->toDateString())
            ->get(['s.schedule_date', 's.start_time', 's.end_time', 'sc.ID as contract_id', 'sc.Stop as contract_stop']);

        foreach ($this->withoutUsedUpContracts($schedules, $courseId) as $schedule) {
            $this->markBusySlots(
                $busy,
                Carbon::parse($schedule->schedule_date)->toDateString(),
                (string) $schedule->start_time,
                (string) $schedule->end_time,
            );
        }

        return $busy;
    }

    /**
     * A stopped contract's lessons hold the student's time only while it is known to have lessons left. When the case
     * belongs to a single contract, every stopped contract keeps its stored number, plan members included, so an ordinary
     * course is offered the same times as before; reading the plan there too is an open decision on #6612.
     */
    private function withoutUsedUpContracts(Collection $rows, int $courseId): Collection
    {
        $stoppedIds = $rows->filter(static fn ($row): bool => (int) $row->contract_stop === 1)->pluck('contract_id')->unique()->values()->all();
        if ($stoppedIds === []) {
            return $rows;
        }
        $lessons = app(LessonBalance::class);
        $inSharedPlan = ($lessons->forCourses([$courseId])[$courseId]['package_id'] ?? null) !== null;
        $balances = $inSharedPlan ? $lessons->forCourses($stoppedIds) : $lessons->forContracts($stoppedIds);

        return $rows->filter(static function ($row) use ($balances): bool {
            $remaining = $balances[(int) $row->contract_id]['remaining'] ?? null;

            return (int) $row->contract_stop !== 1 || ($remaining !== null && $remaining > 0);
        });
    }

    /** @param array<string, array<int, true>> $busy */
    private function markBusySlots(array &$busy, string $date, string $startTime, string $endTime): void
    {
        $startSlot = $this->slotIndex($startTime);
        $endSlot = $this->slotIndex($endTime);
        for ($slot = $startSlot; $slot < $endSlot; $slot += 1) {
            $busy[$date][$slot] = true;
        }
    }

    private function durationMinutes(ClassSession $session, StudentClass $course): int
    {
        $start = Carbon::parse($session->StartTime ?: '00:00');
        $end = Carbon::parse($session->EndTime ?: '00:00');
        if ($end->gt($start)) {
            return max(30, $start->diffInMinutes($end));
        }

        return max(30, (int) ($course->SessionDuration ?? 120));
    }

    private function slotIndex(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', substr($time ?: '00:00', 0, 5)));
        return ($hour * 2) + intdiv($minute, 30);
    }

    private function slotTime(int $slot): string
    {
        $hour = intdiv($slot, 2);
        $minute = ($slot % 2) * 30;
        return sprintf('%02d:%02d', $hour, $minute);
    }
}
