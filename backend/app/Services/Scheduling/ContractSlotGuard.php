<?php

namespace App\Services\Scheduling;

use App\Models\Student;
use App\Models\StudentClass;
use App\Models\UserCampus;
use App\Services\ClassSessionMaterializationService;
use App\Services\PackageSessionBatchService;
use App\Services\ScheduleGuardService;
use App\Services\SessionDeductionService;
use App\Services\TeacherClassCalendar;
use App\Support\ClassTypeCapacity;
use Illuminate\Support\Collection;

/** A correction and a later attendance backfill cannot disagree on whether a new slot is safe. */
final class ContractSlotGuard
{
    /** @var list<string> */
    public const AUTO_EXTEND_CLASS_TYPES = ['one_on_one', 'one_on_two', 'one_on_three'];

    public static function supportsAutoExtend(StudentClass $course): bool
    {
        return in_array((string) $course->ClassType, self::AUTO_EXTEND_CLASS_TYPES, true);
    }
    /** @return list<array{weekday:int,time:string,duration_minutes?:int}> */
    public static function weeklyPattern(StudentClass $course): array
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

        return array_values($pattern);
    }

    /** @return array<string,true> */
    public static function originalTimes(Collection $history): array
    {
        $moved = [];
        foreach ($history as $row) {
            if ($row->OriginalSessionDate && $row->OriginalStartTimeHM) {
                $moved[substr((string) $row->OriginalSessionDate, 0, 10).' '.substr((string) $row->OriginalStartTimeHM, 0, 5)] = true;
            }
        }

        return $moved;
    }

    /** Contract generators return chronological slots. An adjacent start is valid. */
    public static function overlaps(array $slots): bool
    {
        $last = '';
        foreach ($slots as $slot) {
            if ($slot['start_time'] >= $slot['end_time'] || $slot['session_date'].' '.$slot['start_time'] < $last) return true;
            $last = $slot['session_date'].' '.$slot['end_time'];
        }

        return false;
    }

    /** @param list<array{session_date:string,start_time:string,end_time:string}> $slots */
    public static function obstacle(StudentClass $course, array $slots, bool $lock): ?string
    {
        $campus = (int) Student::whereKey($course->StudentID)->when($lock, fn ($q) => $q->sharedLock())->value('CampusID');
        if (!$campus || ($course->teaching_campus_id && (int) $course->teaching_campus_id !== $campus)
            || !UserCampus::where('UserID', $course->TeacherID)->where('CampusID', $campus)
                ->where('Approved', 1)->when($lock, fn ($q) => $q->sharedLock())->first()) return 'manual';

        if (TeacherClassCalendar::hasDatedDecision((int) $course->ID, $slots, $lock)) return 'conflict';
        $guard = app(ScheduleGuardService::class);
        $materializer = app(ClassSessionMaterializationService::class);
        foreach ($slots as $slot) {
            ['session_date' => $date, 'start_time' => $start, 'end_time' => $end] = $slot;
            if ($guard->validateCourseOccurrence($course, $campus, $date, $start, $end, $lock)
                || $materializer->findStudentSlotConflict($course, $date, $start, $end, lock: $lock)
                || $guard->studentOverlapConflict($course, $date, $start, $end)) {
                return 'conflict';
            }
        }

        return null;
    }

    /**
     * Check only net additions on a previously scheduled, unpaid auto-extendable contract (1:1, 1:2, 1:3).
     * Opening attendance must not convert a fractional balance or an occupied time into a new booking.
     * @param list<array<string,mixed>> $proposed
     * @param array<string,\App\Models\ClassSession> $held
     * @return list<array{session_date:string,start_time:string,end_time:string}>|null Null blocks the extension.
     */
    public static function attendanceAdditions(StudentClass $course, array $proposed, array $held, Collection $history): ?array
    {
        if (!self::supportsAutoExtend($course) || $course->Paid || $history->isEmpty()
            || $course->PurchasedMinutes === null || $course->RemainingMinutes === null) return [];
        $slots = [];
        foreach ($proposed as $row) {
            $date = $row['SessionDate'];
            $start = substr($row['StartTime'], 0, 5);
            if (!isset($held[$date.'|'.$start])) {
                $slots[] = ['session_date' => $date, 'start_time' => $start, 'end_time' => substr($row['EndTime'], 0, 5)];
            }
        }
        if (!$slots) return [];
        if (self::overlaps($slots) || $course->isActualDurationBasis() || $course->isUsageSettlementLocked() || !self::weeklyPattern($course)) return null;
        $moved = self::originalTimes($history);
        $until = substr((string) $course->EndDate, 0, 10);
        foreach ($slots as $slot) {
            if (($until && $slot['session_date'] > $until)
                || isset($moved[$slot['session_date'].' '.$slot['start_time']])) return null;
        }
        $unit = SessionDeductionService::billingStandardMinutes($course);
        $available = (int) $course->RemainingMinutes;
        if ($available % $unit !== 0 || count($slots) > PackageSessionBatchService::MAX_SLOTS) return null;
        $need = count($held) + count($slots);
        if (($history->where('Status', 'scheduled')->count() + $need) * $unit > $available) {
            $quota = ContractSessionSchedule::partitionExcessScheduledRows($history, (int) $course->SessionCount);
            if (($quota['unrecorded_count'] + $need) * $unit > $available) return null;
        }

        return $slots;
    }

    /** Only dashboards use a prefilter. A write always rechecks the whole proposal. */
    public static function blockedPreviews(Collection $courses, array $checks): array
    {
        if (!$checks) return [];
        $candidates = $courses->only(array_keys($checks));
        $teachers = $candidates->pluck('TeacherID')->unique()->all();
        $approved = UserCampus::whereIn('UserID', $teachers)->where('Approved', 1)
            ->get(['UserID', 'CampusID'])->keyBy(fn ($r) => $r->UserID.'|'.$r->CampusID);
        $dates = array_unique(array_column(array_merge(...array_values($checks)), 'session_date'));
        $busy = TeacherClassCalendar::possibleBookingConflicts($dates, $teachers,
            $candidates->pluck('StudentID')->unique()->all(), array_keys($checks));
        $blocked = $accepted = [];
        foreach ($checks as $id => $slots) {
            $course = $candidates[$id];
            $campus = (int) $course->getAttribute('enrollment_campus');
            if (!$approved->has($course->TeacherID.'|'.$campus)
                || ($course->teaching_campus_id && (int) $course->teaching_campus_id !== $campus)) {
                $blocked[$id] = true;
                continue;
            }
            $verify = [];
            foreach ($slots as $slot) {
                if ($course->room_id || isset($busy['c'.$id])) {
                    $verify = $slots;
                    break;
                }
                $day = $slot['session_date'];
                foreach (array_merge($busy['t'.$course->TeacherID][$day] ?? [], $busy['s'.$course->StudentID][$day] ?? []) as [$start, $end]) {
                    if (!$start || !$end || ($start < $slot['end_time'] && $end > $slot['start_time'])) {
                        $verify[] = $slot;
                        break;
                    }
                }
            }
            if ($verify && self::obstacle($course, $verify, false) !== null) {
                $blocked[$id] = true;
                continue;
            }
            // The writer visits contracts in ID order. Track accepted teacher/student slots by class type
            // so 1:1 stays exclusive and 1:2/1:3 batches never exceed their capacity ceiling.
            $classType = (string) $course->ClassType;
            $studentId = (int) $course->StudentID;
            $cap = min(ClassTypeCapacity::for($classType), ScheduleGuardService::TEACHER_SLOT_ABSOLUTE_MAX);
            foreach ($slots as $slot) {
                $day = $slot['session_date'];
                $priorTeacherCount = 0;
                foreach ($accepted[$course->TeacherID][$day] ?? [] as $prior) {
                    if ($prior['start_time'] < $slot['end_time'] && $prior['end_time'] > $slot['start_time']) {
                        if ($classType === 'one_on_one' || $prior['class_type'] === 'one_on_one'
                            || $prior['student_id'] === $studentId) {
                            $blocked[$id] = true;
                            continue 3;
                        }
                        $priorTeacherCount++;
                    }
                }
                if ($priorTeacherCount > 0) {
                    $dbTeacherCount = 0;
                    foreach ($busy['t'.$course->TeacherID][$day] ?? [] as [$start, $end]) {
                        if (!$start || !$end || ($start < $slot['end_time'] && $end > $slot['start_time'])) {
                            $dbTeacherCount++;
                        }
                    }
                    if ($dbTeacherCount + $priorTeacherCount >= $cap) {
                        $blocked[$id] = true;
                        continue 2;
                    }
                }
            }
            foreach ($slots as $slot) {
                $accepted[$course->TeacherID][$slot['session_date']][] = $slot + [
                    'class_type' => $classType,
                    'student_id' => $studentId,
                ];
            }
        }

        return $blocked;
    }
}
