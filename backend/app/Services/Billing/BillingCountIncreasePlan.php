<?php

namespace App\Services\Billing;

use App\Models\StudentClass;
use App\Services\PackageSessionBatchService;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\Scheduling\ContractSlotGuard;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\SessionDeductionService;
use App\Services\TeacherClassCalendar;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** The new tail of an eligible unpaid correction. No gap filling, swaps or counter writes. */
final class BillingCountIncreasePlan
{
    /** @return array{effects:array, history:Collection, reserved:int} */
    public function forCourse(StudentClass $course, Collection $history, int $newCount, int $observedUsed, array $quota, bool $lock = false): array
    {
        $id = (int) $course->ID;
        $pending = TeacherClassCalendar::pendingCountReservations([$id], $lock)[$id] ?? [];
        $history = $history->concat($pending);
        $quota['unrecorded_count'] += count($pending);

        return [
            'effects' => $this->effects($course, $history, $newCount, $observedUsed, $quota, $lock),
            'history' => $history,
            'reserved' => $quota['unrecorded_count'],
        ];
    }

    /**
     * Use the same attendance and leave partition as the locked reduction.
     * @param array{recorded_count:int, unrecorded_count:int, ...} $quota
     * @return array{sessions: list<array{session_date: string, start_time: string, end_time: string}>, covered: int, unplanned: int, reason: ?string}
     */
    private function effects(StudentClass $course, Collection $history, int $newCount, int $observedUsed, array $quota, bool $lock): array
    {
        $delta = max(0, $newCount - (int) $course->SessionCount);
        // Old deductions can be detached or still labelled "scheduled". Only count them once.
        $unit = SessionDeductionService::billingStandardMinutes($course);
        $minutes = max(0, SessionDeductionService::currentUsedMinutes((int) $course->ID, $unit));
        $taken = ContractScheduleQuota::occupied(
            $quota['recorded_count'], $quota['unrecorded_count'], $observedUsed, $minutes, $unit
        );
        $needed = min($delta, max(0, $newCount - $taken));
        $result = ['sessions' => [], 'covered' => $delta - $needed, 'unplanned' => $needed, 'reason' => null];
        if (!$needed) return $result;
        $unplanned = ['reason' => 'manual'] + $result;
        // #6345: 1-on-2 / 1-on-3 share ContractSlotGuard -> ScheduleGuardService capacity checks (2/3 students max).
        if ($needed > PackageSessionBatchService::MAX_SLOTS || (!$quota['recorded_count'] && !$quota['unrecorded_count'])
            || $course->isActualDurationBasis() || $minutes % $unit !== 0
            || $course->ScheduleMode !== 'count'
            || !in_array((string) $course->ClassType, ['one_on_one', 'one_on_two', 'one_on_three'], true)
            || ($course->scheduling_policy ?? 'auto_recurrence') !== 'auto_recurrence'
            || $course->isPartOfPackage() || $course->isUsageSettlementLocked()
            || $course->Stop || $course->Paid || (int) $course->TeacherID <= 0) return $unplanned;

        $slots = $this->tail($course, $history, $needed);
        if (count($slots) !== $needed || ContractSlotGuard::overlaps($slots)) return $unplanned;
        $reason = ContractSlotGuard::obstacle($course, $slots, $lock);
        if ($reason !== null) return ['reason' => $reason] + $result;

        return ['sessions' => $slots, 'unplanned' => 0] + $result;
    }

    /** @return list<array{session_date: string, start_time: string, end_time: string}> */
    private function tail(StudentClass $course, Collection $history, int $needed): array
    {
        $pattern = ContractSlotGuard::weeklyPattern($course);
        if (!$pattern) return [];
        $now = Carbon::now();
        $last = $history->max(fn ($s) => substr((string) $s->SessionDate, 0, 10).' '.substr((string) $s->EndTime, 0, 5));
        $moved = ContractSlotGuard::originalTimes($history);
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
        foreach ($candidates as $slot) {
            $date = $slot['SessionDate'];
            $start = substr($slot['StartTime'], 0, 5);
            $end = substr($slot['EndTime'], 0, 5);
            if ($date.' '.$start <= $now->format('Y-m-d H:i') || $date.' '.$start < $last || isset($moved[$date.' '.$start])) continue;
            if ($until && $date > $until) return [];
            $sessions[] = ['session_date' => $date, 'start_time' => $start, 'end_time' => $end];
            if (count($sessions) === $needed) break;
        }

        return $sessions;
    }
}
