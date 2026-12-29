<?php

namespace App\Services;

use App\Models\StudentClass;
use App\Services\Scheduling\FixedWeekdayHistory;
use Carbon\Carbon;

/**
 * Read-only presenter: separates materialized ClassSession rows from projected slots.
 * Does not write to DB or call ClassSessionMaterializationService.
 */
class SessionProjectionReadService
{
    public const KIND_MATERIALIZED = 'materialized';

    public const KIND_PROJECTED = 'projected';

    /** @var array{from: string, to: string, ids: array<int, true>, rows: array<int, list<object>>|null}|null #5061: see preloadScheduledRows() */
    private ?array $scheduledRows = null;

    /**
     * #5061: one list's courses share one off-contract time query (loaded on first need) instead of one per course.
     * Courses outside $classIds, or dates outside [from, to], keep the per-course query.
     *
     * @param  list<int>  $classIds
     */
    public function preloadScheduledRows(array $classIds, string $from, string $to): void
    {
        $this->scheduledRows = ['from' => $from, 'to' => $to, 'ids' => array_fill_keys(array_map('intval', $classIds), true), 'rows' => null];
    }

    public function slotKey(string $sessionDate, string $startTime): string
    {
        return substr($sessionDate, 0, 10) . '|' . substr($startTime, 0, 5);
    }

    /**
     * @return array<string, mixed>
     */
    public function materializedSlot(
        int $id,
        int $studentClassId,
        string $sessionDate,
        string $startTime,
        string $endTime,
        string $status
    ): array {
        return [
            'kind' => self::KIND_MATERIALIZED,
            'id' => $id,
            'student_class_id' => $studentClassId,
            'session_date' => substr($sessionDate, 0, 10),
            'start_time' => substr($startTime, 0, 5),
            'end_time' => substr($endTime, 0, 5),
            'status' => $status,
        ];
    }

    /**
     * Projected slots intentionally omit ClassSession id.
     *
     * branch_id is required here (not just on materialized rows) -- omitting it
     * left every projected slot with an undefined branchId on the frontend,
     * which the teacher weekly view falls back to `|| 0` and renders as
     * "Branch #0" for any not-yet-materialized session (in-app #235). Callers
     * source this the same way the materialized-row query does: the student's
     * CampusID (see ClassSessionController::transformClassSessionIndexRow).
     *
     * @return array<string, mixed>
     */
    public function projectedSlot(
        int $studentClassId,
        string $sessionDate,
        string $startTime,
        string $endTime = '',
        int $branchId = 0,
        ?StudentClass $class = null
    ): array {
        $class?->loadMissing(['student', 'teacher', 'subjectRecord']);
        $student = $class?->getAttribute('student');
        $teacher = $class?->getAttribute('teacher');
        $subject = $class?->getAttribute('subjectRecord');

        return [
            'kind' => self::KIND_PROJECTED,
            'student_class_id' => $studentClassId,
            'session_date' => substr($sessionDate, 0, 10),
            'start_time' => substr($startTime, 0, 5),
            'end_time' => substr($endTime, 0, 5),
            'status' => 'projected',
            'branch_id' => $branchId,
            // A projection is a complete read model, not only a date/time chip.
            // Keep the identity fields available to consumers such as the teacher
            // workbench when the ClassSession row has not been materialized yet.
            'student_id' => $class?->getAttribute('StudentID') ? (int) $class->getAttribute('StudentID') : null,
            'student_name' => is_object($student) ? $student->getAttribute('name') : null,
            'teacher_id' => $class?->getAttribute('TeacherID') ? (int) $class->getAttribute('TeacherID') : null,
            'teacher_name' => is_object($teacher) ? $teacher->getAttribute('Name') : null,
            'subject_name' => is_object($subject) ? $subject->getAttribute('Subject_Name') : null,
            'learning_record_status' => 'missing',
        ];
    }

    /**
     * @param  iterable<object>  $sessionRows
     * @return list<array<string, mixed>>
     */
    public function collectMaterializedFromRows(
        iterable $sessionRows,
        int $classId,
        ?string $rangeStart = null,
        ?string $rangeEnd = null
    ): array {
        $out = [];
        $keys = [];
        foreach ($sessionRows as $row) {
            if ((int) ($row->StudentClassID ?? 0) !== $classId) {
                continue;
            }
            $status = strtolower((string) ($row->Status ?? ''));
            if ($status === 'cancelled') {
                continue;
            }
            $date = $row->SessionDate ? Carbon::parse($row->SessionDate)->toDateString() : null;
            if (!$date) {
                continue;
            }
            if ($rangeStart && $date < $rangeStart) {
                continue;
            }
            if ($rangeEnd && $date > $rangeEnd) {
                continue;
            }
            $start = substr((string) ($row->StartTime ?? '00:00'), 0, 5);
            $key = $this->slotKey($date, $start);
            if (isset($keys[$key])) {
                continue;
            }
            $keys[$key] = true;
            $out[] = $this->materializedSlot(
                (int) $row->id,
                $classId,
                $date,
                $start,
                substr((string) ($row->EndTime ?? ''), 0, 5),
                (string) ($row->Status ?? 'scheduled')
            );
        }

        usort($out, fn ($a, $b) => [$a['session_date'], $a['start_time']] <=> [$b['session_date'], $b['start_time']]);

        return $out;
    }

    /**
     * @param  list<string>  $effectiveDateList  Display-order dates after contract/quota logic.
     * @param  list<array<string, mixed>>  $materialized
     * @return list<array<string, mixed>>
     */
    public function buildProjectedFromEffectiveDates(
        int $classId,
        array $effectiveDateList,
        array $materialized,
        ?StudentClass $class = null
    ): array {
        if ($class?->getAttribute('scheduling_policy') === ManualSessionBookingService::POLICY) {
            return [];
        }

        $materializedDateSet = [];
        $materializedSlotSet = [];
        foreach ($materialized as $row) {
            $materializedDateSet[$row['session_date']] = true;
            $materializedSlotSet[$this->slotKey($row['session_date'], $row['start_time'])] = true;
        }

        $branchId = (int) ($class?->student?->CampusID ?? 0);

        $offContractTimes = $this->offContractScheduledTimes($classId, $class, $effectiveDateList);

        $projected = [];
        foreach ($effectiveDateList as $date) {
            if (isset($materializedDateSet[$date])) {
                continue;
            }
            $times = $offContractTimes[$date] ?? $this->resolveSlotTimesForCourseDate($class, $date);
            $slot = $this->projectedSlot($classId, $date, $times['start'], $times['end'], $branchId, $class);
            $key = $this->slotKey($slot['session_date'], $slot['start_time']);
            if (isset($materializedSlotSet[$key])) {
                continue;
            }
            $projected[] = $slot;
        }

        return $projected;
    }

    /**
     * @param  list<array<string, mixed>>  $materialized
     * @param  list<array<string, mixed>>  $projected
     * @return array{materialized: list<array<string, mixed>>, projected: list<array<string, mixed>>}
     */
    public function wrapCourseSplit(array $materialized, array $projected): array
    {
        return [
            'materialized' => $materialized,
            'projected' => $projected,
        ];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $materializedByClass
     * @return array<string, list<array<string, mixed>>>
     */
    public function buildProjectedByClassForMonthlyCourses(
        iterable $classes,
        string $rangeStart,
        string $rangeEnd,
        array $materializedByClass,
        callable $monthlyDatesResolver
    ): array {
        /** @var array<string, list<array<string, mixed>>> $projectedByClass */
        $projectedByClass = [];
        foreach ($classes as $class) {
            $classId = (int) ($class->ID ?? 0);
            if ($classId <= 0 || (string) ($class->ScheduleMode ?? '') !== 'date') {
                continue;
            }
            $classKey = (string) $classId;
            $materialized = array_key_exists($classKey, $materializedByClass)
                ? $materializedByClass[$classKey]
                : [];
            $existingDateSet = [];
            foreach ($materialized as $row) {
                $existingDateSet[$row['session_date']] = true;
            }

            $effectiveDates = $monthlyDatesResolver($class, $rangeStart, $rangeEnd, $existingDateSet);
            $projectedByClass[(string) $classId] = $this->buildProjectedFromEffectiveDates(
                $classId,
                $effectiveDates,
                $materialized,
                $class
            );
        }

        return $projectedByClass;
    }

    /**
     * in-app #516: a date that is not a contract weekday is only projected because a scheduled schedules row
     * (e.g. a cross-date reschedule destination) lives there. Show that row's time, not the contract fallback.
     *
     * @param  list<string>  $dates
     * @return array<string, array{start:string,end:string}>
     */
    private function offContractScheduledTimes(int $classId, ?StudentClass $class, array $dates): array
    {
        if (!$class || $dates === []) {
            return [];
        }
        $weekdays = [];
        foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $field) {
            $weekdays[(int) ($class->{$field} ?? 0)] = true;
        }
        $history = $class->fixedWeekdayHistory ?? [];
        $off = array_values(array_filter($dates, function ($date) use ($history, $weekdays) {
            $active = FixedWeekdayHistory::beforeCutoff($history, $date) ?? $weekdays;
            return !isset($active[Carbon::parse($date)->dayOfWeekIso]);
        }));
        if ($off === []) {
            return [];
        }

        $times = [];
        $pre = $this->scheduledRows;
        $rows = $pre !== null && isset($pre['ids'][$classId]) && min($off) >= $pre['from'] && max($off) <= $pre['to']
            ? ($this->preloadedRows()[$classId] ?? [])
            : $this->scheduledRowsQuery([$classId], min($off), max($off))->get(['schedule_date', 'start_time', 'end_time']);
        collect($rows)
            ->each(function ($row) use (&$times, $off) {
                $d = Carbon::parse($row->schedule_date)->toDateString();
                if (!in_array($d, $off, true)) {
                    return;
                }
                $start = substr((string) $row->start_time, 0, 5);
                $end = substr((string) $row->end_time, 0, 5);
                if (!isset($times[$d]) && $start !== '' && $end !== '') {
                    $times[$d] = ['start' => $start, 'end' => $end];
                }
            });

        return $times;
    }

    /** Scheduled, non-makeup rows of these courses in [from, to], earliest start first (the per-course order). */
    private function scheduledRowsQuery(array $classIds, string $from, string $to)
    {
        return \App\Models\Schedule::query()
            ->whereIn('student_course_id', $classIds)
            ->where('status', 'scheduled')
            ->where(fn ($q) => $q->whereNull('type')->orWhere('type', '!=', 'extra'))
            ->whereDate('schedule_date', '>=', $from)
            ->whereDate('schedule_date', '<=', $to)
            ->orderBy('start_time');
    }

    /** @return array<int, list<object>> course id => its rows in preloadScheduledRows()' window, per-course order kept */
    private function preloadedRows(): array
    {
        if ($this->scheduledRows['rows'] === null) {
            $rows = [];
            $this->scheduledRowsQuery(array_keys($this->scheduledRows['ids']), $this->scheduledRows['from'], $this->scheduledRows['to'])
                ->get(['student_course_id', 'schedule_date', 'start_time', 'end_time'])
                ->each(function ($row) use (&$rows) {
                    $rows[(int) $row->student_course_id][] = $row;
                });
            $this->scheduledRows['rows'] = $rows;
        }

        return $this->scheduledRows['rows'];
    }

    /**
     * @return array{start: string, end: string}
     */
    public function resolveSlotTimesForCourseDate(?StudentClass $class, string $date): array
    {
        if (!$class) {
            return ['start' => '00:00', 'end' => ''];
        }

        $dow = (int) Carbon::parse($date)->dayOfWeekIso;
        $prior = FixedWeekdayHistory::beforeCutoff($class->fixedWeekdayHistory ?? [], $date);
        if (isset($prior[$dow][0])) {
            return $prior[$dow][0];
        }
        $pairs = [
            ['week', 'time', 'SessionDuration'],
            ['week1', 'time1', 'duration1'],
            ['week2', 'time2', 'duration2'],
            ['week3', 'time3', 'duration3'],
            ['week4', 'time4', 'duration4'],
            ['week5', 'time5', 'duration5'],
            ['week6', 'time6', 'duration6'],
        ];

        foreach ($pairs as [$weekField, $timeField, $durationField]) {
            if ((int) ($class->{$weekField} ?? 0) !== $dow) {
                continue;
            }
            $start = substr(trim((string) ($class->{$timeField} ?? '')), 0, 5);
            if ($start === '') {
                continue;
            }
            $durationMinutes = (int) ($class->{$durationField} ?? $class->SessionDuration ?? 120);
            if ($durationMinutes <= 0) {
                $durationMinutes = 120;
            }

            return [
                'start' => $start,
                'end' => $this->addMinutesToHm($start, $durationMinutes),
            ];
        }

        return $this->defaultSlotTimes($class);
    }

    /** @return array{start:string,end:string} */
    public function defaultSlotTimes(StudentClass $class): array
    {
        $fallbackStart = substr(trim((string) ($class->time ?? '16:00')), 0, 5) ?: '16:00';
        $durationMinutes = (int) ($class->SessionDuration ?? 120);
        if ($durationMinutes <= 0) {
            $durationMinutes = 120;
        }

        return [
            'start' => $fallbackStart,
            'end' => $this->addMinutesToHm($fallbackStart, $durationMinutes),
        ];
    }

    private function addMinutesToHm(string $hm, int $minutes): string
    {
        if (!preg_match('/^\d{2}:\d{2}$/', $hm)) {
            return '';
        }
        [$hh, $mm] = array_map('intval', explode(':', $hm));
        $total = $hh * 60 + $mm + $minutes;
        $endH = intdiv($total, 60) % 24;
        $endM = $total % 60;

        return sprintf('%02d:%02d', $endH, $endM);
    }
}
