<?php

namespace App\Services\Billing;

use App\Models\Student;
use App\Models\StudentClass;
use App\Models\UserCampus;
use App\Services\ClassSessionMaterializationService;
use App\Services\PackageSessionBatchService;
use App\Services\ScheduleGuardService;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\SessionDeductionService;
use App\Services\TeacherClassCalendar;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** The new tail of an eligible unpaid correction. No gap filling, swaps or counter writes. */
final class BillingCountIncreasePlan
{
    /**
     * Use the same attendance and leave partition as the locked reduction.
     * @param array{recorded_count:int, unrecorded_count:int, ...} $quota
     * @return array{sessions: list<array{session_date: string, start_time: string, end_time: string}>, covered: int, unplanned: int, reason: ?string}
     */
    public function forCourse(StudentClass $course, Collection $history, int $newCount, int $observedUsed, array $quota, bool $lock = false): array
    {
        $delta = max(0, $newCount - (int) $course->SessionCount);
        // Old deductions can be detached or still labelled "scheduled". Only count them once.
        $unit = SessionDeductionService::billingStandardMinutes($course);
        $minutes = max(0, SessionDeductionService::currentUsedMinutes((int) $course->ID, $unit));
        $taken = max($quota['recorded_count'], $observedUsed, intdiv($minutes, $unit)) + $quota['unrecorded_count'];
        $needed = min($delta, max(0, $newCount - $taken));
        $result = ['sessions' => [], 'covered' => $delta - $needed, 'unplanned' => $needed, 'reason' => null];
        if (!$needed) return $result;
        $unplanned = ['reason' => 'manual'] + $result;
        if ($needed > PackageSessionBatchService::MAX_SLOTS || (!$quota['recorded_count'] && !$quota['unrecorded_count'])
            || $course->isActualDurationBasis() || $minutes % $unit !== 0
            || $course->ScheduleMode !== 'count' || $course->ClassType !== 'one_on_one'
            || ($course->scheduling_policy ?? 'auto_recurrence') !== 'auto_recurrence'
            || $course->isPartOfPackage() || $course->isUsageSettlementLocked()
            || $course->Stop || $course->Paid || (int) $course->TeacherID <= 0) return $unplanned;

        $slots = $this->tail($course, $history, $needed);
        if (count($slots) !== $needed) return $unplanned;
        $campus = (int) Student::whereKey($course->StudentID)->when($lock, fn ($q) => $q->sharedLock())->value('CampusID');
        if (!$campus || ($course->teaching_campus_id && (int) $course->teaching_campus_id !== $campus)
            || !UserCampus::where('UserID', $course->TeacherID)->where('CampusID', $campus)
                ->where('Approved', 1)->when($lock, fn ($q) => $q->sharedLock())->first()) return $unplanned;

        if (TeacherClassCalendar::hasDatedDecision((int) $course->ID, $slots, $lock)) return ['reason' => 'conflict'] + $result;
        $guard = app(ScheduleGuardService::class);
        $materializer = app(ClassSessionMaterializationService::class);
        foreach ($slots as $slot) {
            ['session_date' => $date, 'start_time' => $start, 'end_time' => $end] = $slot;
            if ($guard->validateCourseOccurrence($course, $campus, $date, $start, $end, $lock)
                || $materializer->findStudentSlotConflict($course, $date, $start, $end, lock: $lock)
                || $guard->studentOverlapConflict($course, $date, $start, $end)) {
                return ['reason' => 'conflict'] + $result;
            }
        }

        return ['sessions' => $slots, 'unplanned' => 0] + $result;
    }

    /** @return list<array{session_date: string, start_time: string, end_time: string}> */
    private function tail(StudentClass $course, Collection $history, int $needed): array
    {
        // Rebuild may default old missing times to 16:00. A new booking needs a real time.
        foreach (['', '1', '2', '3', '4', '5', '6'] as $suffix) {
            $day = (int) $course->getAttribute('week'.$suffix);
            if (!$day) continue;
            $time = (string) $course->getAttribute('time'.$suffix);
            if ($day < 1 || $day > 7 || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:00)?$/D', $time)) return [];
        }
        $pattern = ContractSessionSchedule::resolveScheduleSlotsForRebuild($course);
        if (!$pattern || (int) $course->SessionDuration < 30 || (int) $course->SessionDuration > 480) return [];
        foreach ($pattern as $slot) {
            if (($slot['duration_minutes'] ?? 0) > 480) return [];
        }
        $now = Carbon::now();
        $last = $history->max(fn ($s) => substr((string) $s->SessionDate, 0, 10).' '.substr((string) $s->EndTime, 0, 5));
        $moved = [];
        foreach ($history as $row) {
            if ($row->OriginalSessionDate && $row->OriginalStartTimeHM) {
                $moved[substr((string) $row->OriginalSessionDate, 0, 10).' '.substr((string) $row->OriginalStartTimeHM, 0, 5)] = true;
            }
        }
        $anchor = max($now->toDateString(), substr($last, 0, 10), substr((string) $course->StartDate, 0, 10));
        $until = substr((string) $course->EndDate, 0, 10);
        // The shared generator accepts an off-weekday first date for a contract's first lesson.
        // A tail is always on a real weekday, including a second time on the same day.
        $from = Carbon::parse($anchor);
        $days = array_column($pattern, 'weekday');
        while (!in_array($from->dayOfWeekIso, $days, true)) $from->addDay();
        $candidates = ContractSessionSchedule::buildSessionsForCount((int) $course->ID, $from->toDateString(),
            $needed + count($pattern) + min(count($moved), $needed), $pattern, (int) $course->SessionDuration);
        $sessions = [];
        $previousEnd = $last;
        foreach ($candidates as $slot) {
            $date = $slot['SessionDate'];
            $start = substr($slot['StartTime'], 0, 5);
            $end = substr($slot['EndTime'], 0, 5);
            if ($date.' '.$start <= $now->format('Y-m-d H:i') || $date.' '.$start < $last || isset($moved[$date.' '.$start])) continue;
            if (($until && $date > $until) || $end <= $start) return [];
            if ($date.' '.$start < $previousEnd) return [];
            $previousEnd = $date.' '.$end;
            $sessions[] = ['session_date' => $date, 'start_time' => $start, 'end_time' => $end];
            if (count($sessions) === $needed) break;
        }

        return $sessions;
    }
}
