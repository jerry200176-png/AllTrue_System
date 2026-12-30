<?php

namespace App\Services;

use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\FixedWeekdayHistory;
use App\Services\Scheduling\LessonNotHeld;
use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\StudentClass;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Read-only contract projection for ClassSession index / TrueFit.
 * Must not perform auto-materialization or any writes.
 */
class ClassSessionIndexProjectionService
{
    /** @param array<string, mixed>|null $diagnostic */
    public static function isCountContractCapped(?array $diagnostic): bool
    {
        return $diagnostic !== null
            && !empty($diagnostic['is_session_mode'])
            && (int) ($diagnostic['session_count'] ?? 0) > 0
            && (int) ($diagnostic['expected_used'] ?? 0) >= (int) ($diagnostic['session_count'] ?? 0);
    }

    /**
     * @param  array<string, list<object>>  $materializedByClass
     * @param  list<int>  $requestedClassIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function buildProjectedByClassForIndex(
        Request $request,
        array $materializedByClass,
        ?string $rangeStart,
        ?string $rangeEnd,
        array $requestedClassIds = [],
        bool $includeTeacherCandidates = false
    ): array {
        if (!$rangeStart || !$rangeEnd) {
            return [];
        }

        $classIds = array_values(array_unique(array_filter(array_merge(
            array_map('intval', array_keys($materializedByClass)),
            array_map('intval', $requestedClassIds)
        ), fn ($id) => $id > 0)));

        if ($includeTeacherCandidates && (string) $request->attributes->get('auth_role') === 'teacher') {
            $teacherId = (int) $request->attributes->get('auth_teacher_id');
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            $requestedCampus = (int) ($request->input('branch_id') ?? $request->input('campus_id') ?? 0);
            if ($requestedCampus > 0) {
                $campusIds = [$requestedCampus];
            }

            $candidateQuery = StudentClass::query()
                ->where('TeacherID', $teacherId)
                ->where(function ($q) {
                    $q->where('Stop', 0)->orWhereNull('Stop');
                })
                ->where(function ($q) use ($rangeStart, $rangeEnd) {
                    $q->where(function ($dates) use ($rangeEnd) {
                        $dates->whereNull('StartDate')->orWhereDate('StartDate', '<=', $rangeEnd);
                    })->where(function ($dates) use ($rangeStart) {
                        $dates->whereNull('EndDate')->orWhereDate('EndDate', '>=', $rangeStart);
                    });
                });
            if (!empty($campusIds)) {
                $candidateQuery->whereIn(\Illuminate\Support\Facades\DB::raw(StudentClass::listCampusSubquery()), $campusIds);
            }
            $classIds = array_values(array_unique(array_merge(
                $classIds,
                $candidateQuery->pluck('ID')->map(fn ($id) => (int) $id)->all()
            )));
        }
        if ($classIds === []) {
            return [];
        }

        $classesQuery = StudentClass::query()->with(['student', 'teacher', 'subjectRecord', 'room']);
        $classesQuery->whereIn('ID', $classIds);
        $classes = $classesQuery->get()->keyBy('ID');
        FixedWeekdayHistory::load($classes);
        $capacityDiagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics($classIds);
        $scheduleSince = $classes->pluck('StartDate')->filter()->map(function ($date) use ($rangeStart) {
            try {
                return Carbon::parse((string) $date)->toDateString();
            } catch (\Throwable $e) {
                return $rangeStart;
            }
        })->min() ?: $rangeStart;
        $schedules = Schedule::query()
            ->whereIn('student_course_id', $classIds)
            ->whereDate('schedule_date', '>=', $scheduleSince)
            ->whereDate('schedule_date', '<=', $rangeEnd)
            ->select('student_course_id', 'schedule_date', 'status')
            ->get();

        $leaveByClass = [];
        $scheduledByClass = [];
        foreach ($schedules as $row) {
            $id = (int) $row->student_course_id;
            $d = $row->schedule_date ? Carbon::parse($row->schedule_date)->toDateString() : null;
            if (!$d) {
                continue;
            }
            if ($row->status === Schedule::STATUS_SUPERSEDED) {
                continue;
            }
            if ($row->status === 'scheduled') {
                $scheduledByClass[$id][$d] = true;
            } else {
                $leaveByClass[$id][$d] = true;
            }
        }

        // Contract-wide cancelled ClassSession dates (any date, one batched query) are skipped by the
        // count-mode walk, matching /student-classes/session-dates.
        $cancelledByClass = ContractSessionSchedule::cancelledDatesByClass(array_map('intval', $classIds));
        // #6686: a cancelled lesson is not drawn again at the end. Such a contract may also have a lesson booked again on any
        // date, so its lessons with a row come off the total first, as /student-classes/session-dates does.
        $notRefilled = $includeTeacherCandidates ? LessonNotHeld::countByCourse(array_map('intval', $classIds)) : [];
        $liveDates = $notRefilled === [] ? [] : ClassSession::query()->whereIn('StudentClassID', array_keys($notRefilled))
            ->whereNotIn('Status', ['cancelled', 'leave'])->get(['StudentClassID', 'SessionDate'])->toBase()->groupBy('StudentClassID')
            ->map(fn ($rows) => $rows->map(fn ($row) => substr((string) $row->SessionDate, 0, 10))->unique()->all())->all();
        $movedByClass = ContractSessionSchedule::movedAwayDatesByClass($classes, $scheduledByClass); // #6582: same rule as session-dates

        $reader = app(SessionProjectionReadService::class);
        /** @var array<string, list<array<string, mixed>>> $projectedByClass */
        $projectedByClass = [];

        /** @var array<int, list<object>> $rowsByClassId */
        $rowsByClassId = [];
        foreach ($materializedByClass as $classKey => $classRows) {
            $rowsByClassId[(int) $classKey] = $classRows;
        }

        foreach ($classIds as $classId) {
            $class = $classes->get($classId);
            if (!$class) {
                continue;
            }
            if ((int) ($class->Stop ?? 0) === 1) {
                continue; // paused: no projected 預排 (real rows are returned elsewhere)
            }
            if (self::isCountContractCapped($capacityDiagnostics[$classId] ?? null)) {
                continue;
            }
            $rows = $rowsByClassId[$classId] ?? [];

            $materialized = [];
            foreach ($rows as $row) {
                $materialized[] = $reader->materializedSlot(
                    (int) $row->id,
                    $classId,
                    (string) ($row->session_date ?? ''),
                    (string) ($row->start_time ?? ''),
                    (string) ($row->end_time ?? ''),
                    (string) ($row->status ?? 'scheduled')
                );
            }

            $existingSet = [];
            foreach ($materialized as $slot) {
                $existingSet[$slot['session_date']] = true;
            }

            $effectiveDates = [];
            if ((string) ($class->ScheduleMode ?? '') === 'date') {
                $effectiveDates = ContractSessionSchedule::computeMonthlyEffectiveSessionDates(
                    $class,
                    $rangeStart,
                    $rangeEnd,
                    $leaveByClass[$classId] ?? [],
                    $scheduledByClass[$classId] ?? [],
                    $existingSet
                );
                $effectiveDates = array_values(array_diff($effectiveDates, array_keys($movedByClass[$classId] ?? [])));
                // #5069: match /student-classes/session-dates — a cancelled ClassSession consumes
                // its date so a cancelled cross-date destination cannot resurface as a projected chip.
                $cancelledDates = $cancelledByClass[(int) $classId] ?? [];
                if ($cancelledDates !== []) {
                    $effectiveDates = array_values(array_filter(
                        $effectiveDates,
                        fn (string $date): bool => !isset($cancelledDates[$date])
                    ));
                }
            } elseif (
                $includeTeacherCandidates
                && (string) ($class->ScheduleMode ?? 'count') === 'count'
                && (int) ($class->SessionCount ?? 0) > 0
                && (string) ($class->scheduling_policy ?? 'auto_recurrence') !== 'manual_occurrence'
                && (int) ($class->PackageID ?? 0) <= 0
                && $class->StartDate
            ) {
                $daysOfWeek = [];
                foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $field) {
                    $day = (int) ($class->{$field} ?? 0);
                    if ($day >= 1 && $day <= 7 && !in_array($day, $daysOfWeek, true)) {
                        $daysOfWeek[] = $day;
                    }
                }
                if ($daysOfWeek !== [] || !empty($class->fixedWeekdayHistory)) {
                    $bought = max(0, (int) $class->SessionCount - ($notRefilled[(int) $classId] ?? 0));
                    $contractDates = ContractSessionSchedule::computeEffectiveSessionDates(
                        Carbon::parse($class->StartDate)->toDateString(),
                        $bought,
                        $daysOfWeek,
                        $leaveByClass[$classId] ?? [],
                        $scheduledByClass[$classId] ?? [],
                        $cancelledByClass[(int) $classId] ?? [],
                        $movedByClass[$classId] ?? [],
                        $class->fixedWeekdayHistory ?? []
                    );
                    if (isset($notRefilled[(int) $classId])) {
                        $live = $liveDates[(int) $classId] ?? [];
                        $contractDates = array_slice(array_diff($contractDates, $live), 0, max(0, $bought - count($live)));
                    }
                    $effectiveDates = array_values(array_filter(
                        $contractDates,
                        fn ($date) => $date >= $rangeStart && $date <= $rangeEnd
                    ));
                }
            }

            $projected = $reader->buildProjectedFromEffectiveDates(
                $classId,
                $effectiveDates,
                $materialized,
                $class
            );
            if (!empty($projected)) {
                $projectedByClass[(string) $classId] = $projected;
            }
        }

        return $projectedByClass;
    }
}
