<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\ScheduleAuditLog;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\ClassSessionContractReflowService;
use App\Services\ClassSessionMaterializationService;
use App\Services\ManualSessionBookingService;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contract schedule -> ClassSession rows (extracted from StudentClassController, ADR-003 / #966).
 *
 * Behaviour-preserving move, sliced across several PRs. Pure helpers are static;
 * DB-writing reconcilers are instance methods.
 */
class ContractSessionSchedule
{
    /**
     * Statuses that are NOT a status-locked lesson: 'scheduled' (the sync moves it), one-off 'rescheduled' rows
     * and 停課 'suspended' (off the contract on purpose), and SessionStatus::futureReservationExclusionStatuses()
     * (cancelled, voided, approved leave: no slot held). Every other status, including attendance outcomes from
     * AttendanceStatus::META, a pending leave and any status added later, keeps the lesson where it is.
     */
    private const NOT_STATUS_LOCKED_STATUSES = [SessionStatus::SCHEDULED, 'rescheduled', 'suspended'];

    public function __construct(private ClassSessionContractReflowService $contractSessionReflowService)
    {
    }

    public static function normalizeDateString($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Normalize a weekday value to ISO-8601 (1=Mon … 7=Sun).
     * Accepts both ISO 1-7 and legacy JS 0-6 (0=Sunday → 7).
     */
    public static function isoWeekday($weekday): int
    {
        $weekday = (int) $weekday;

        return $weekday === 0 ? 7 : $weekday;
    }

    public static function normalizeSessionTime($value, string $fallback = '16:00:00'): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            $raw = $fallback;
        }
        try {
            if (preg_match('/^\d{1,2}:\d{2}$/', $raw)) {
                return Carbon::createFromFormat('H:i', $raw)->format('H:i:s');
            }
            if (preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $raw)) {
                return Carbon::createFromFormat('H:i:s', $raw)->format('H:i:s');
            }
            return Carbon::parse($raw)->format('H:i:s');
        } catch (\Throwable $e) {
            try {
                return Carbon::parse($fallback)->format('H:i:s');
            } catch (\Throwable $ignore) {
                return '16:00:00';
            }
        }
    }

    public static function sessionEndedByEndTime(string $sessionDate, string $endTime, ?Carbon $now = null): bool
    {
        $now = $now ?: Carbon::now();
        $sessionEndAt = Carbon::parse($sessionDate . ' ' . $endTime);
        return $sessionEndAt->lte($now);
    }

    /**
     * Dates with a cancelled session. A cancelled row beside a live row in the same slot (date + start) is a
     * duplicate/placeholder (e.g. reschedule collision), not a cancelled lesson.
     *
     * @return array<string, bool>
     */
    public static function cancelledDateSet(iterable $sessionRows): array
    {
        $cancelledSlots = [];
        $liveSlots = [];
        foreach ($sessionRows as $row) {
            if (!$row->SessionDate) {
                continue;
            }
            $slot = Carbon::parse($row->SessionDate)->toDateString() . '|' . substr((string) ($row->StartTime ?? ''), 0, 5);
            if (strtolower((string) ($row->Status ?? '')) === 'cancelled') {
                $cancelledSlots[$slot] = true;
            } else {
                $liveSlots[$slot] = true;
            }
        }
        $set = [];
        foreach (array_keys(array_diff_key($cancelledSlots, $liveSlots)) as $slot) {
            $set[strstr($slot, '|', true)] = true;
        }

        return $set;
    }

    /**
     * Contract-wide cancelled dates per class (any date, one query), for count-mode recurrence walks.
     *
     * @param  list<int>  $classIds
     * @return array<int, array<string, bool>>
     */
    public static function cancelledDatesByClass(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }
        $rows = ClassSession::query()
            ->whereIn('StudentClassID', $classIds)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('ClassSession as c2')
                ->whereColumn('c2.StudentClassID', 'ClassSession.StudentClassID')
                ->whereColumn('c2.SessionDate', 'ClassSession.SessionDate')
                ->whereRaw('LOWER(c2.Status) = ?', ['cancelled']))
            ->get(['StudentClassID', 'SessionDate', 'StartTime', 'Status']);

        $out = [];
        foreach ($rows->groupBy('StudentClassID') as $classId => $classRows) {
            $out[(int) $classId] = self::cancelledDateSet($classRows);
        }

        return $out;
    }

    /**
     * #6582: original day => new day of lessons moved off the weekly schedule, per class (any date, one query). The
     * lesson row keeps its original slot, so that day has no row and must not be planned again. Anything uncertain
     * keeps the day, because hiding a real planned lesson is worse than one extra date:
     * - now on a contract weekday: a weekday edit re-dates lessons in place and looks the same (R165), and one date
     *   cannot show both that day's own lesson and the moved one;
     * - not every fixed time of the original day was moved away, or the course has no fixed time there;
     * - a schedules row plans something on the original day.
     *
     * @param  iterable<StudentClass>  $classes
     * @param  array<int|string, array<string, bool>>  $scheduledByClass  course id => dates with a scheduled schedules row
     * @return array<int, array<string, string>>
     */
    public static function movedAwayDatesByClass(iterable $classes, array $scheduledByClass): array
    {
        $historyById = [];
        $slotsById = []; // course id => contract weekday => fixed times
        $individualCount = [];
        foreach ($classes as $class) {
            $slots = [];
            foreach (['', '1', '2', '3', '4', '5', '6'] as $n) {
                $time = substr(trim((string) ($class->{'time' . $n} ?? '')), 0, 5);
                $slots[(int) ($class->{'week' . $n} ?? 0)] ??= [];
                if ($time !== '') {
                    $slots[(int) ($class->{'week' . $n} ?? 0)][$time] = true;
                }
            }
            $individualCount[(int) $class->ID] = ($class->ScheduleMode ?? null) === 'count' && (int) ($class->PackageID ?? 0) === 0;
            $slotsById[(int) $class->ID] = $slots;
            $historyById[(int) $class->ID] = $class->fixedWeekdayHistory ?? [];
        }
        if ($slotsById === []) {
            return [];
        }
        [$rows, $singleException] = MovedLessonRecords::forClasses($individualCount);
        $movedTimes = [];
        $newDays = [];
        foreach ($rows as $row) {
            $classId = (int) $row->StudentClassID;
            $newDay = substr((string) $row->SessionDate, 0, 10);
            $destination = FixedWeekdayHistory::beforeCutoff($historyById[$classId], $newDay) ?? $slotsById[$classId];
            if (isset($destination[Carbon::parse($newDay)->dayOfWeekIso])) {
                continue;
            }
            $original = substr((string) $row->OriginalSessionDate, 0, 10);
            $movedTimes[$classId][$original][substr((string) $row->OriginalStartTimeHM, 0, 5)] = true;
            // Two lessons can share one original day, which stands for one of them. Pair it with a new day no
            // schedules row plans, so the walk still counts the other one.
            if (!isset($newDays[$classId][$original]) || !isset($scheduledByClass[$classId][$newDay])) {
                $newDays[$classId][$original] = $newDay;
            }
        }

        $out = [];
        foreach ($movedTimes as $classId => $dates) {
            foreach ($dates as $date => $times) {
                $day = Carbon::parse($date)->dayOfWeekIso;
                $prior = FixedWeekdayHistory::beforeCutoff($historyById[$classId], $date);
                $slots = $prior !== null ? array_flip(array_column($prior[$day] ?? [], 'start')) : ($slotsById[$classId][$day] ?? []);
                if ($slots !== [] && array_diff_key($slots, $times) === [] && !isset($scheduledByClass[$classId][$date])) {
                    $out[$classId][$date] = $newDays[$classId][$date];
                } elseif (count($slots) === 1 && $singleException[$classId][$date] && !isset($scheduledByClass[$classId][$date])) {
                    // A single exception with only a date accounts for this day's only slot.
                    // This is a display rule. Never persist an inferred minute or use it to move a lesson.
                    $out[$classId][$date] = $newDays[$classId][$date];
                }
            }
        }

        return $out;
    }

    /**
     * 堂數制：從第一堂日開始，依排課星期與請假/調課/加課，算出恰好 N 堂的有效日期（請假會讓結束日往後推）。
     *
     * @param  array<string, string>  $moved  one class of movedAwayDatesByClass(). A moved lesson is one of the N once:
     *                                        its original day is walked, its new day is not, then the original day is
     *                                        left out (the lesson's own row shows the new day).
     */
    public static function computeEffectiveSessionDates(string $startDate, int $n, array $daysOfWeek, array $leaveSet, array $scheduledSet, array $cancelledSet = [], array $moved = [], array $weekdayHistory = []): array
    {
        if ($moved !== []) {
            $dates = self::computeEffectiveSessionDates($startDate, $n, $daysOfWeek, $leaveSet, array_diff_key($scheduledSet, array_flip($moved)), $cancelledSet, [], $weekdayHistory);
            // An original day outside the walk uses none of the N, so its new day must count as before.
            $walked = array_intersect_key($moved, array_flip($dates));

            return count($walked) === count($moved)
                ? array_values(array_diff($dates, array_keys($moved)))
                : self::computeEffectiveSessionDates($startDate, $n, $daysOfWeek, $leaveSet, $scheduledSet, $cancelledSet, $walked, $weekdayHistory);
        }

        $list = [];
        $d = Carbon::parse($startDate . ' 12:00:00');
        $end = $d->copy()->addYears(2);
        while ($d <= $end && count($list) < $n) {
            $ymd = $d->toDateString();
            $dow = $d->dayOfWeekIso;
            $prior = FixedWeekdayHistory::beforeCutoff($weekdayHistory, $ymd);
            $isRegular = $prior !== null ? isset($prior[$dow]) : in_array($dow, $daysOfWeek, true);
            $isCancelled = isset($cancelledSet[$ymd]);
            $isLeave = isset($leaveSet[$ymd]) || $isCancelled;
            $isScheduledExtra = isset($scheduledSet[$ymd]);

            if ($isRegular && !$isLeave) {
                $list[] = $ymd;
            } elseif ($isScheduledExtra && !$isRegular && !$isCancelled) {
                // A same-day leave marker beside a schedule-only make-up keeps the make-up (R13/R114);
                // only a cancelled ClassSession on that date removes it.
                $list[] = $ymd;
            }
            $d->addDay();
        }
        return array_slice($list, 0, $n);
    }

    public static function buildSessionsFromWeeklySchedule(
        int $studentClassId,
        string $startDate,
        string $endDate,
        array $slots,
        int $durationMinutes,
        bool $includeStartDate = false
    ): array {
        $sessions = [];
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $matchingSlots = array_values(array_filter($slots, function ($slot) use ($date) {
                // Slots arrive in two conventions: ISO 1-7 (DB week columns, day_time_slots)
                // and legacy JS 0-6 (ScheduleSlots param). Both agree on Mon-Sat (1-6);
                // Sunday is 7 (ISO) or 0 (JS). Comparing raw dayOfWeek (0-6) silently
                // dropped every ISO-Sunday slot (GitHub #1096: 0-amount monthly invoices).
                return (int) $date->dayOfWeekIso === self::isoWeekday($slot['weekday']);
            }));

            // Monthly courses have an explicit opening date that is the first lesson,
            // even when recurrence starts on a different fixed weekday. Keep the
            // default false so date-based imports/rebuilds retain their old contract.
            if ($includeStartDate && $date->isSameDay($start) && empty($matchingSlots) && !empty($slots)) {
                $matchingSlots = [$slots[0]];
            }

            foreach ($matchingSlots as $slot) {
                    $startTime = Carbon::parse($date->toDateString() . ' ' . $slot['time']);
                    $slotDur = !empty($slot['duration_minutes']) ? (int) $slot['duration_minutes'] : $durationMinutes;
                    $endTime = $startTime->copy()->addMinutes($slotDur);

                    $sessions[] = [
                        'StudentClassID' => $studentClassId,
                        'SessionDate' => $startTime->toDateString(),
                        'StartTime' => $startTime->format('H:i:s'),
                        'EndTime' => $endTime->format('H:i:s'),
                        'Status' => 'scheduled',
                        'Note' => '',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
            }
        }

        return $sessions;
    }

    /**
     * 堂數制：排定共 sessionCount 堂。
     * 第 1 堂固定為「首堂日」startDate（不論星期幾），使用該日匹配的所有時段；
     * 第 2～N 堂從 startDate 的隔天起，依序取「星期符合 slots」的日期。
     * 支援同日多時段（如週六 13:00 + 17:00 各算一堂）。
     */
    public static function buildSessionsForCount(
        int $studentClassId,
        string $startDate,
        int $sessionCount,
        array $slots,
        int $durationMinutes
    ): array {
        $sessions = [];
        if ($sessionCount < 1 || empty($slots)) {
            return $sessions;
        }

        $slotsByWeekday = [];
        foreach ($slots as $s) {
            // #4994: legacy JS 0 = Sunday, same as buildSessionsFromWeeklySchedule; a missing weekday is still skipped.
            if (!isset($s['weekday']) || $s['weekday'] === '') {
                continue;
            }
            $wd = self::isoWeekday($s['weekday']);
            if ($wd < 1 || $wd > 7) {
                continue;
            }
            $slotsByWeekday[$wd][] = $s;
        }
        foreach ($slotsByWeekday as &$group) {
            usort($group, fn ($a, $b) => strcmp((string) ($a['time'] ?? ''), (string) ($b['time'] ?? '')));
        }
        unset($group);

        $slotWeekdays = array_keys($slotsByWeekday);
        $firstSlot = $slots[0];
        $firstTime = $firstSlot['time'] ?? '16:00';

        $appendSessionsForDate = function (Carbon $dateObj) use (
            $studentClassId, $durationMinutes, $slotsByWeekday,
            $firstTime, $sessionCount, &$sessions
        ) {
            $isoDow = (int) $dateObj->dayOfWeekIso;
            $daySlots = $slotsByWeekday[$isoDow] ?? [['time' => $firstTime]];
            foreach ($daySlots as $slot) {
                if (count($sessions) >= $sessionCount) {
                    return;
                }
                $time = $slot['time'] ?? $firstTime;
                $dur = (!empty($slot['duration_minutes']) && (int) $slot['duration_minutes'] >= 30)
                    ? (int) $slot['duration_minutes']
                    : $durationMinutes;
                $start = Carbon::parse($dateObj->toDateString() . ' ' . $time);
                $end = $start->copy()->addMinutes($dur);
                $sessions[] = [
                    'StudentClassID' => $studentClassId,
                    'SessionDate' => $start->toDateString(),
                    'StartTime' => $start->format('H:i:s'),
                    'EndTime' => $end->format('H:i:s'),
                    'Status' => 'scheduled',
                    'Note' => '',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        };

        $firstDate = Carbon::parse($startDate)->startOfDay();
        $appendSessionsForDate($firstDate);

        $date = Carbon::parse($startDate)->addDay()->startOfDay();
        $maxDate = Carbon::parse($startDate)->addYears(2);
        while (count($sessions) < $sessionCount && $date->lte($maxDate)) {
            $isoDow = (int) $date->dayOfWeekIso;
            if (isset($slotsByWeekday[$isoDow])) {
                $appendSessionsForDate($date);
            }
            $date->addDay();
        }

        return $sessions;
    }

    /**
     * 月結制詳情顯示：以固定星期/時段推算查詢月份的日期，再與既有 ClassSession/schedules 合併。
     * Legacy 月結課可能沒有 EndDate/monthly_sessions，但仍有 week/time 契約欄位。
     *
     * @param  array<string, bool>  $leaveSet
     * @param  array<string, bool>  $scheduledSet
     * @param  array<string, bool>  $existingSet
     * @return array<int, string>
     */
    public static function computeMonthlyEffectiveSessionDates(StudentClass $class, string $rangeStart, string $rangeEnd, array $leaveSet, array $scheduledSet, array $existingSet): array
    {
        $start = max(self::normalizeDateString($class->StartDate) ?: $rangeStart, $rangeStart);
        $end = min(self::normalizeDateString($class->EndDate) ?: $rangeEnd, $rangeEnd);

        $weekdays = [];
        foreach (['', '1', '2', '3', '4', '5', '6'] as $suffix) {
            $weekday = (int) ($class->{'week' . $suffix} ?? 0);
            $time = trim((string) ($class->{'time' . $suffix} ?? ''));
            if ($weekday >= 1 && $weekday <= 7 && $time !== '') {
                $weekdays[$weekday] = true;
            }
        }

        $weekdayHistory = $class->fixedWeekdayHistory ?? [];
        $set = $existingSet;
        $cursor = Carbon::parse($start . ' 12:00:00');
        $last = Carbon::parse($end . ' 12:00:00');
        while ($cursor->lte($last)) {
            $ymd = $cursor->toDateString();
            $dow = (int) $cursor->dayOfWeekIso;
            $activeWeekdays = FixedWeekdayHistory::beforeCutoff($weekdayHistory, $ymd) ?? $weekdays;
            if (isset($activeWeekdays[$dow]) && !isset($leaveSet[$ymd])) {
                $set[$ymd] = true;
            }
            if (isset($scheduledSet[$ymd])) {
                $set[$ymd] = true;
            }
            $cursor->addDay();
        }

        foreach (array_keys($set) as $date) {
            if ($date < $rangeStart || $date > $rangeEnd) {
                unset($set[$date]);
            }
        }

        $list = array_keys($set);
        sort($list);
        return $list;
    }

    /**
     * @param  array<int, mixed>  $slots
     * @return array<int, array{day_of_week: int, start_time: string, end_time: string}>
     */
    public static function recurringSlotsFor(array $slots, StudentClass $course): array
    {
        $recurring = [];
        foreach ($slots as $slot) {
            $weekday = (int) data_get($slot, 'weekday', 0);
            $start = substr((string) data_get($slot, 'time', ''), 0, 5);
            $duration = max(30, (int) data_get($slot, 'duration_minutes', $course->getAttribute('SessionDuration') ?: 120));
            if ($weekday >= 1 && $weekday <= 7 && $start !== '') {
                $recurring[] = ['day_of_week' => $weekday, 'start_time' => $start, 'end_time' => Carbon::createFromFormat('H:i', $start)->addMinutes($duration)->format('H:i')];
            }
        }
        return $recurring;
    }

    /**
     * @param  array<int, array<string, mixed>>  $providedSlots
     * @return array<int, array{weekday:int,time:string,duration_minutes?:int}>
     */
    public static function resolveScheduleSlotsForRebuild(StudentClass $studentClass, array $providedSlots = []): array
    {
        $slots = [];

        if (!empty($providedSlots)) {
            foreach ($providedSlots as $slot) {
                $weekday = (int) ($slot['weekday'] ?? 0);
                if ($weekday < 1 || $weekday > 7) {
                    continue;
                }
                $time = self::normalizeSessionTime($slot['time'] ?? null, '16:00');
                $entry = [
                    'weekday' => $weekday,
                    'time' => substr($time, 0, 5),
                ];
                if (!empty($slot['duration_minutes']) && (int) $slot['duration_minutes'] >= 30) {
                    $entry['duration_minutes'] = (int) $slot['duration_minutes'];
                }
                $slots[] = $entry;
            }
        }

        if (empty($slots)) {
            $globalDur = (int) ($studentClass->SessionDuration ?? 0);
            $candidates = [
                ['week', 'time', null],
                ['week1', 'time1', 'duration1'],
                ['week2', 'time2', 'duration2'],
                ['week3', 'time3', 'duration3'],
                ['week4', 'time4', 'duration4'],
                ['week5', 'time5', 'duration5'],
                ['week6', 'time6', 'duration6'],
            ];
            foreach ($candidates as [$weekField, $timeField, $durField]) {
                $weekday = (int) ($studentClass->{$weekField} ?? 0);
                if ($weekday < 1 || $weekday > 7) {
                    continue;
                }
                $time = self::normalizeSessionTime($studentClass->{$timeField} ?? null, $studentClass->time ?? '16:00');
                $entry = [
                    'weekday' => $weekday,
                    'time' => substr($time, 0, 5),
                ];
                $perDayDur = $durField !== null ? (int) ($studentClass->{$durField} ?? 0) : 0;
                if ($perDayDur >= 30) {
                    $entry['duration_minutes'] = $perDayDur;
                } elseif ($globalDur >= 30) {
                    $entry['duration_minutes'] = $globalDur;
                }
                $slots[] = $entry;
            }
            $slots = self::dedupeIdenticalConsecutiveScheduleSlots($slots);
        }

        usort($slots, function ($a, $b) {
            $c = ($a['weekday'] <=> $b['weekday']);

            return $c !== 0 ? $c : strcmp((string) ($a['time'] ?? ''), (string) ($b['time'] ?? ''));
        });

        return $slots;
    }

    /** Legacy fixed-slot columns for an explicit weekly schedule. */
    public static function fixedSlotColumns(?array $slots): array
    {
        if (!$slots) {
            return [];
        }
        $cols = [];
        foreach (['week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6'] as $i => $weekCol) {
            $timeCol = $i === 0 ? 'time' : "time{$i}";
            $slot = $slots[$i] ?? null;
            $cols[$weekCol] = $slot ? (int) $slot['weekday'] : null;
            $cols[$timeCol] = $slot ? $slot['time'] . ':00' : null;
            if ($i > 0) {
                $cols["duration{$i}"] = $slot ? (int) $slot['duration_minutes'] : null;
            }
        }

        return $cols;
    }

    /**
     * @param  array<int, array{weekday:int,time:string,duration_minutes?:int}>  $slots
     * @return array<int, array{weekday:int,time:string,duration_minutes?:int}>
     */
    public static function dedupeIdenticalConsecutiveScheduleSlots(array $slots): array
    {
        if (count($slots) < 2) {
            return $slots;
        }
        $out = [$slots[0]];
        for ($i = 1; $i < count($slots); $i++) {
            $prev = $out[count($out) - 1];
            $cur = $slots[$i];
            if ((int) ($prev['weekday'] ?? 0) === (int) ($cur['weekday'] ?? 0)
                && (string) ($prev['time'] ?? '') === (string) ($cur['time'] ?? '')
                && (int) ($prev['duration_minutes'] ?? 0) === (int) ($cur['duration_minutes'] ?? 0)
            ) {
                continue;
            }
            $out[] = $cur;
        }

        return $out;
    }

    /**
     * 對齊堂數制契約序列：優先補中間缺口，再取消多出的尾端 scheduled 堂次。
     *
     * NOTE: public for cross-controller invocation (see cancelExcessScheduledSessions).
     * Must never delete/rebuild locked history; only create missing contract rows
     * and cancel unlocked scheduled rows outside the first N contract slots.
     */
    /**
     * @param  \Illuminate\Support\Collection<int, ClassSession>|null  $preloadedExistingSessions  When the
     *         caller already batch-fetched this class's existing ClassSession rows (e.g. TD-018-style
     *         batch preload across many classes in one query), pass them here to skip the per-class
     *         query. Pass null (default) to have this method query them itself, as before.
     * @param  int|array<string, true>|null  $futureCap  Future (not yet ended) lessons it may add: at most N (int), or
     *         only these "Y-m-d|H:i" slots (array, from fillSharedPool). Null: a shared count package member is capped at
     *         the pool's unplanned remainder, anything else is uncapped.
     */
    public function extendSessionsIfNeeded(StudentClass $studentClass, int $newCount, ?\Illuminate\Support\Collection $preloadedExistingSessions = null, int|array|null $futureCap = null, ?array $attendanceBookings = null, ?int $priorProjections = null, ?Carbon $now = null): void
    {
        $plan = self::extensionPlan($studentClass, $newCount, $preloadedExistingSessions, $futureCap, attendanceBookings: $attendanceBookings, priorProjections: $priorProjections, now: $now);
        if ($plan === null) {
            return;
        }
        if ($plan === []) {
            SessionDeductionService::syncCounters($studentClass);
            return;
        }
        $this->applyExtension($studentClass, $newCount, $plan);
    }

    /**
     * The director preview and the writer must agree on every missing time, including a second
     * lesson on one date. A preview never performs a swap or a counter sync.
     *
     * @param \Illuminate\Support\Collection<int, ClassSession> $history All rows, including cancellations.
     * @return array{sessions:list<array<string,mixed>>, check:array}
     */
    public static function previewAttendanceExtension(StudentClass $course, \Illuminate\Support\Collection $history, array $attendanceBookings, ?int $room = null, ?int $priorProjections = null, ?Carbon $now = null): array
    {
        $plan = self::extensionPlan($course, (int) $course->SessionCount, $history, null, true, $attendanceBookings, $room, $priorProjections, $now);

        return ['sessions' => $plan['newSessions'] ?? [], 'check' => $plan['check'] ?? []];
    }

    /**
     * Read only. Null means no operation, an empty plan means only the counters need syncing.
     * @param \Illuminate\Support\Collection<int, ClassSession>|null $preloadedExistingSessions
     * @param int|array<string, true>|null $futureCap
     * @return array{newSessions: list<array<string, mixed>>, expectedKeys: array<string, true>, nonQuotaStatuses: list<string>, now: Carbon, check:array, poolCap: ?int}|array{}|null
     */
    private static function extensionPlan(StudentClass $studentClass, int $newCount, ?\Illuminate\Support\Collection $preloadedExistingSessions, int|array|null $futureCap, bool $preview = false, ?array $attendanceBookings = null, ?int $room = null, ?int $priorProjections = null, ?Carbon $now = null): ?array
    {
        if ((string) ($studentClass->scheduling_policy ?? 'auto_recurrence') === ManualSessionBookingService::POLICY) {
            return null;
        }
        $now ??= Carbon::now();
        $classId = (int) $studentClass->ID;
        $nonQuotaStatuses = ContractScheduleQuota::excludedStatuses();

        // 計算現有「實際堂次數」：排除 cancelled 與 leave/excused（請假不佔用購買額度）
        // 與 cancelExcessScheduledSessions 的計算口徑保持一致
        $slots = self::resolveScheduleSlotsForRebuild($studentClass);
        if (empty($slots)) {
            return null;
        }

        $globalDur = max(30, (int) ($studentClass->SessionDuration ?? 120));
        $startFrom = self::normalizeDateString($studentClass->StartDate ?? null)
            ?: $now->toDateString();
        $expectedSessions = self::buildSessionsForCount($classId, $startFrom, $newCount, $slots, $globalDur);
        if (empty($expectedSessions)) {
            return null;
        }

        $expectedKeys = [];
        foreach ($expectedSessions as $session) {
            $date = self::normalizeDateString($session['SessionDate'] ?? null);
            $start = substr((string) ($session['StartTime'] ?? ''), 0, 5);
            if ($date && $start !== '') {
                $expectedKeys[$date . '|' . $start] = true;
            }
        }

        $existingSessions = $preloadedExistingSessions ?? ClassSession::where('StudentClassID', $classId)
            ->orderBy('SessionDate')
            ->orderBy('StartTime')
            ->orderBy('id')
            ->get();
        LessonNotHeld::flag($existingSessions);
        $existingQuotaKeys = [];
        $occupiedKeys = [];
        $currentCount = 0;
        $hasScheduledOutsideContract = false;
        $replaceableOutside = 0;
        $hasLockedQuotaSession = false;
        $hasLockedQuotaOutsideContract = false;
        foreach ($existingSessions as $session) {
            $date = self::normalizeDateString($session->SessionDate ?? null);
            $start = substr((string) ($session->StartTime ?? ''), 0, 5);
            if (!$date || $start === '') {
                continue;
            }
            $key = $date . '|' . $start;
            $status = strtolower((string) ($session->Status ?? ''));
            // Cancelled sessions must still occupy the calendar key; otherwise we
            // treat the slot as empty and refill from the contract sequence —
            // recreating the same date/time (classic "取消了又補回" on count-mode courses).
            $occupiedKeys[$key] = true;
            // #6627: "not held" gets no make-up lesson. fillSharedPool (futureCap) takes them off its budget.
            if ($futureCap === null && $session->notHeld === true) {
                $currentCount++;
            }
            if (!in_array($status, $nonQuotaStatuses, true)) {
                $existingQuotaKeys[$key] = true;
                $currentCount++;
                if ($status !== 'scheduled') {
                    $hasLockedQuotaSession = true;
                }
            }
            if ($status === 'scheduled'
                && !isset($expectedKeys[$key])
                && empty($session->IsContractException)
                // An ended, unmarked lesson is history awaiting 點名, not a slot to swap: replacing it would
                // plan new lessons and cancel one that was taught (in-app #524, StartDate edit on a used-up course).
                && !self::sessionEndedByEndTime($date, (string) ($session->EndTime ?? '18:00:00'), $now)
            ) {
                $hasScheduledOutsideContract = true;
                $replaceableOutside++;
            } elseif (!in_array($status, $nonQuotaStatuses, true)
                && !isset($expectedKeys[$key])
            ) {
                $hasLockedQuotaOutsideContract = true;
            }
        }

        // #6673: $newCount is what the whole pool bought, so a pool member is short of what the pool has unplanned, whatever its own row count.
        $poolCap = $futureCap === null ? self::sharedPoolUnplanned($studentClass) : null;
        $futureCap ??= $poolCap; // auto-fill never pre-plans past what was bought; a director can still add by hand
        // #6802: single-course extensions use the same budget as batched attendance and its preview.
        $priorProjections ??= $currentCount >= $newCount ? 0
            : FixedWeekdayHistory::projectedForCourse($studentClass, $existingSessions, $attendanceBookings ?? [], $now);
        $quotaShortfall = max(0, $newCount - $currentCount - $priorProjections, $poolCap ?? 0);
        if ($quotaShortfall === 0
            && ($priorProjections > 0 || $attendanceBookings !== null || $preview || $hasLockedQuotaSession || $hasLockedQuotaOutsideContract || !$hasScheduledOutsideContract)) {
            return [];
        }

        $newSessions = [];
        // In-app #619 (#5803): a course that already has lessons never gets an ended slot filled in. An empty weekly
        // slot in its past is a lesson that was moved or skipped, not one that was taught; filling it as `completed`
        // used up bought lessons nobody took. Only a course with no rows yet (created with a past start date) backfills.
        $hasHistory = $existingSessions->isNotEmpty() || FixedWeekdayHistory::hasEdits($studentClass);
        foreach ($expectedSessions as $session) {
            $date = self::normalizeDateString($session['SessionDate'] ?? null);
            $start = substr((string) ($session['StartTime'] ?? ''), 0, 5);
            if (!$date || $start === '') {
                continue;
            }
            $key = $date . '|' . $start;
            if (isset($existingQuotaKeys[$key]) || isset($occupiedKeys[$key])) {
                continue;
            }
            if ($hasHistory && self::sessionEndedByEndTime($date, (string) ($session['EndTime'] ?? '18:00:00'), $now)) {
                continue;
            }
            $newSessions[] = $session;
            // Never plan more than was bought (shortfall) or than the swapped-out future rows (in-app #524).
            if (count($newSessions) >= ($quotaShortfall > 0 ? $quotaShortfall : $replaceableOutside)) {
                break;
            }
        }

        // With the ended gaps skipped, the contract dates may hold fewer free slots than were bought: the rest goes on the tail.
        $missing = $quotaShortfall - count($newSessions);
        if ($quotaShortfall > 0 && (empty($newSessions) || ($hasHistory && $missing > 0))) {
            // No contract gap was found; append after the last row as the legacy extension path.
            // The first item in buildSessionsForCount is intentionally allowed to be the
            // supplied start date (that is required for a course's首堂日).  That behaviour
            // is unsafe here: appendFrom is normally the day after an existing session,
            // so a Saturday course could otherwise materialize a Sunday/Monday tail.
            $lastDate = $preview ? $existingSessions->max('SessionDate') : ClassSession::where('StudentClassID', $classId)
                ->orderByDesc('SessionDate')->orderByDesc('StartTime')->first()?->SessionDate;
            $appendFromDate = $lastDate
                ? Carbon::parse($lastDate)->addDay()->startOfDay()
                : Carbon::parse($startFrom)->startOfDay();
            if ($hasHistory) { // the tail goes after today and after the gaps just picked, not into the weeks since the last lesson
                $picked = $newSessions === [] ? null : max(array_map(fn (array $s): string => (string) self::normalizeDateString($s['SessionDate'] ?? null), $newSessions));
                $appendFromDate = $appendFromDate->max($now->copy()->startOfDay())->max($picked ? Carbon::parse($picked)->addDay() : $now->copy()->startOfDay())->startOfDay();
            }
            $validWeekdays = array_map(
                fn (array $slot): int => self::isoWeekday((int) $slot['weekday']),
                $slots
            );
            $appendGuard = 0;
            while (!in_array((int) $appendFromDate->dayOfWeekIso, $validWeekdays, true)
                && $appendGuard++ < 14
            ) {
                $appendFromDate->addDay();
            }
            if ($appendGuard >= 14) {
                return null;
            }
            $newSessions = array_merge($newSessions, self::buildSessionsForCount(
                $classId,
                $appendFromDate->toDateString(),
                $missing + ($hasHistory ? count($slots) : 0), // spares: each of today's slots may already be over (dropped just below)
                $slots,
                $globalDur
            ));
        }

        if ($hasHistory) { // today's slot may already be over
            $newSessions = array_values(array_filter($newSessions, static fn (array $s): bool => !self::sessionEndedByEndTime(
                (string) ($s['SessionDate'] ?? ''), (string) ($s['EndTime'] ?? '18:00:00'), $now)));
            if ($quotaShortfall > 0) {
                $newSessions = array_slice($newSessions, 0, $quotaShortfall);
            }
        }
        // A standalone contract: usage without a lesson row (a sign-in only) is missing from the row count above (#6576).
        if ($futureCap === null && $newSessions !== []) {
            $room ??= ContractScheduleQuota::roomForNewLessons([$studentClass], $existingSessions, $newCount)[$classId] ?? null;
            // A swap (nothing short) gives back the future rows it replaces.
            $futureCap = $room === null ? null : $room + ($quotaShortfall > 0 ? 0 : $replaceableOutside);
        }
        if ($futureCap !== null) {
            $newSessions = array_values(array_filter($newSessions, static function (array $s) use (&$futureCap, $now): bool {
                if (self::sessionEndedByEndTime((string) ($s['SessionDate'] ?? ''), (string) ($s['EndTime'] ?? '18:00:00'), $now)) {
                    return true;
                }

                return is_array($futureCap)
                    ? isset($futureCap[self::normalizeDateString($s['SessionDate'] ?? null) . '|' . substr((string) ($s['StartTime'] ?? ''), 0, 5)])
                    : $futureCap-- > 0;
            }));
        }

        $check = [];
        if ($attendanceBookings !== null && $newSessions) {
            // A dated booking holds credit, but is not yet history. Preserve the regular
            // first backfill (including its status and conflict order) on an exact match.
            $held = [];
            foreach ($attendanceBookings as $booking) {
                $held[self::normalizeDateString($booking->SessionDate).'|'.substr($booking->StartTime, 0, 5)] = $booking;
            }
            if ($held) {
                $free = max(0, min($quotaShortfall, $room ?? $quotaShortfall) - count($held));
                $newSessions = array_values(array_filter($newSessions, static function (array $slot) use ($held, &$free): bool {
                    $key = $slot['SessionDate'].'|'.substr($slot['StartTime'], 0, 5);
                    // A changed duration belongs to the dated repair. Never restore the weekly end over it.
                    return isset($held[$key])
                        ? substr($held[$key]->EndTime, 0, 5) === substr($slot['EndTime'], 0, 5)
                        : $free-- > 0;
                }));
                if (!$newSessions) return null;
            }
            if ($quotaShortfall > 0) {
                $check = ContractSlotGuard::attendanceAdditions($studentClass, $newSessions, $held, $existingSessions);
                if ($check === null || (!$preview && $check && ContractSlotGuard::obstacle($studentClass, $check, false) !== null)) return null;
            }
        }

        return compact('newSessions', 'expectedKeys', 'nonQuotaStatuses', 'now', 'check', 'poolCap');
    }

    /** @param array{newSessions: list<array<string, mixed>>, expectedKeys: array<string, true>, nonQuotaStatuses: list<string>, now: Carbon, poolCap: ?int} $plan */
    private function applyExtension(StudentClass $studentClass, int $newCount, array $plan): void
    {
        $classId = (int) $studentClass->ID;
        ['newSessions' => $newSessions, 'expectedKeys' => $expectedKeys,
            'nonQuotaStatuses' => $nonQuotaStatuses, 'now' => $now] = $plan;
        $teacherId = (int) ($studentClass->TeacherID ?? 0);
        $subjectName = DB::table('Subject')->where('id', $studentClass->SubjectID)->value('Subject_Name')
            ?? DB::table('BaseData')->where('Name', '課程')->where('id', $studentClass->SubjectID)->value('Val')
            ?? '評量';

        foreach ($newSessions as $session) {
            $sessionDate = $session['SessionDate'] ?? null;
            $endTime = $session['EndTime'] ?? '18:00:00';
            if (!$sessionDate) {
                continue;
            }
            $isEnded = self::sessionEndedByEndTime($sessionDate, $endTime, $now);
            $session['Status'] = $isEnded ? 'completed' : 'scheduled';
            if ($isEnded && empty($session['Note'])) {
                $session['Note'] = '系統補建堂次（增加已購堂數）';
            }

            $classSession = app(ClassSessionMaterializationService::class)->upsertSlot($session)['session'];

            if ($isEnded) {
                LearningRecord::create([
                    'StudentClassID' => $classId,
                    'ClassSessionID' => (int) $classSession->id,
                    'TeacherID' => $teacherId,
                    'Content' => '',
                    'Subject' => $subjectName,
                    'SessionDate' => $classSession->SessionDate,
                    'StartTime' => $classSession->StartTime,
                    'EndTime' => $classSession->EndTime,
                    'Status' => 'pending',
                ]);
            }
        }

        $activeCount = ClassSession::where('StudentClassID', $classId)
            ->whereNotIn('Status', $nonQuotaStatuses)
            ->count();
        if ($plan['poolCap'] === null && $activeCount > $newCount) { // a pool is trimmed pool-wide (sharedPoolExcess), never per subject (#6673)
            $excess = $activeCount - $newCount;
            $extraScheduled = ClassSession::where('StudentClassID', $classId)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->orderBy('StartTime')
                ->orderBy('id')
                ->get()
                ->filter(function ($session) use ($expectedKeys, $now) {
                    if (!empty($session->IsContractException)
                        || self::sessionEndedByEndTime((string) self::normalizeDateString($session->SessionDate ?? null), (string) ($session->EndTime ?? '18:00:00'), $now)) {
                        return false;
                    }
                    $date = self::normalizeDateString($session->SessionDate ?? null);
                    $start = substr((string) ($session->StartTime ?? ''), 0, 5);
                    return $date && $start !== '' && !isset($expectedKeys[$date . '|' . $start]);
                })
                ->values();

            foreach ($extraScheduled as $session) {
                if ($excess <= 0) {
                    break;
                }
                $session->Status = 'cancelled';
                $session->save();
                $excess--;
            }
        }

        SessionDeductionService::syncCounters($studentClass);
    }

    /**
     * Pre-plan a shared count package's members in date order, so subjects alternate the way the
     * lessons happen, up to the pool's unplanned remainder (bought − used − already planned).
     *
     * @param  array<int, StudentClass>  $members
     */
    public function fillSharedPool(CoursePackage $package, array $members, int $count): void
    {
        $planning = app(SharedPackagePlanningService::class)->summarize($package);
        $budget = max(0, $planning['remaining_sessions'] - $planning['future_planned_sessions'] - LessonNotHeld::inPool($package));
        $shared = app(SharedPackagePlanningService::class)->isSharedPackage($package);
        $isGroup = in_array((string) ($package->class_type ?? ''), SharedPackagePlanningService::GROUP_CLASS_TYPES, true);
        $now = Carbon::now();
        $candidates = [];
        $rowsByKey = [];
        $slotPlanned = []; // group slots already in future_planned_sessions cost nothing to join (#4455)
        $today = Carbon::today()->toDateString();
        FixedWeekdayHistory::load(collect($members));
        $takenBy = [];
        $groupRows = []; // key => a sibling's planned group lesson (date, start)
        $endedSlots = [];
        foreach ($members as $member) {
            $classId = (int) $member->ID;
            $takenBy[$classId] = [];
            foreach (ClassSession::where('StudentClassID', $classId)->get(['SessionDate', 'StartTime', 'EndTime', 'Status']) as $row) {
                $date = (string) self::normalizeDateString($row->SessionDate);
                $key = $date . '|' . substr((string) $row->StartTime, 0, 5);
                $takenBy[$classId][$key] = true;
                if ($isGroup && $date >= $today && in_array((string) $row->Status, ['scheduled', 'rescheduled', 'leave_requested'], true)) {
                    $slotPlanned[$key] = true;
                    $groupRows[$key] ??= [$date, (string) $row->StartTime];
                }
            }
        }
        foreach ($members as $member) {
            $classId = (int) $member->ID;
            $taken = $takenBy[$classId];
            $slots = self::resolveScheduleSlotsForRebuild($member);
            if ($slots === [] || (string) ($member->scheduling_policy ?? '') === ManualSessionBookingService::POLICY) {
                continue;
            }
            $startFrom = self::normalizeDateString($member->StartDate ?? null) ?: Carbon::today()->toDateString();
            // Longer than $count so a member whose contract dates are taken still offers the next weekly dates.
            $sequence = self::buildSessionsForCount($classId, SharedPoolFill::candidateStart($slots, $startFrom, $taken !== [] || !empty($member->fixedWeekdayHistory)), $count + count($taken), $slots, max(30, (int) ($member->SessionDuration ?? 120)));
            // #4757: extendSessionsIfNeeded() backfills a new member's contract dates that already ended as completed
            // lessons, whatever the pool says. They use bought lessons too, so they come out of the budget first.
            // ponytail: only a member with no lessons yet (package create); a later raise appends after its last lesson.
            if ($taken === [] && empty($member->fixedWeekdayHistory)) {
                foreach (array_slice($sequence, 0, $count) as $s) {
                    if (self::sessionEndedByEndTime((string) $s['SessionDate'], (string) ($s['EndTime'] ?? '18:00:00'), $now)) {
                        $key = self::normalizeDateString($s['SessionDate']) . '|' . substr((string) $s['StartTime'], 0, 5);
                        // #4767: a sibling's confirmed_dates already debited this group slot (summarize() counts it); a cancelled or
                        // credited-back one has no net debit, so it still costs a bought lesson here.
                        if ($isGroup && \App\Services\PackageDeductionService::slotNet((int) $package->id, explode('|', $key)) < 0) {
                            continue;
                        }
                        $endedSlots[$isGroup ? $key : $classId . '#' . $key] = true; // a group slot is one lesson for all members
                    }
                }
            }
            // A sibling's group lesson on this member's weekly pattern, from its start date on, even one moved past that
            // sequence, is a candidate too (it costs nothing below, #4733), with this member's own lesson length.
            // Off-pattern rows (a sibling's own make-up) are not joined.
            $minutes = max(30, (int) ($member->SessionDuration ?? 120));
            $pattern = [];
            foreach ($slots as $slot) {
                $pattern[$slot['weekday'] . '|' . substr($slot['time'], 0, 5)] = (int) ($slot['duration_minutes'] ?? 0) >= 30 ? (int) $slot['duration_minutes'] : $minutes;
            }
            foreach ($groupRows as [$date, $start]) {
                $length = $date >= $startFrom ? ($pattern[Carbon::parse($date)->dayOfWeekIso . '|' . substr($start, 0, 5)] ?? null) : null;
                if ($length !== null) {
                    $at = Carbon::parse($date . ' ' . $start);
                    $sequence[] = ['StudentClassID' => $classId, 'SessionDate' => $date, 'StartTime' => $at->format('H:i:s'),
                        'EndTime' => $at->copy()->addMinutes($length)->format('H:i:s'), 'Status' => 'scheduled', 'Note' => '',
                        'created_at' => now(), 'updated_at' => now()];
                }
            }
            foreach ($sequence as $s) {
                $key = self::normalizeDateString($s['SessionDate'] ?? null) . '|' . substr((string) ($s['StartTime'] ?? ''), 0, 5);
                if (!isset($taken[$key]) && !isset($rowsByKey[$classId][$key]) && !self::sessionEndedByEndTime((string) $s['SessionDate'], (string) ($s['EndTime'] ?? '18:00:00'), $now)) {
                    $candidates[] = [$key, $classId];
                    $rowsByKey[$classId][$key] = $s;
                }
            }
        }
        $budget -= count($endedSlots);
        sort($candidates); // "Y-m-d|H:i" keys: date, then time
        $share = [];
        foreach ($candidates as [$key, $classId]) {
            $free = $isGroup && isset($slotPlanned[$key]);
            if (!$free && $budget <= 0) {
                continue;
            }
            $budget -= $free ? 0 : 1;
            $slotPlanned[$key] = true;
            $share[$classId][$key] = true;
        }
        foreach ($members as $member) {
            $classId = (int) $member->ID;
            $picked = $share[$classId] ?? [];
            // #6673: a shared pool member with lessons gets its picked slots only; the pool's budget is the cap and nothing is cancelled.
            $isRunning = $shared && $takenBy[$classId] !== [];
            if (!$isRunning) { // The selected slots themselves, not a count: a member with a moved lesson would fill different dates (#4730).
                $this->extendSessionsIfNeeded($member, $count, null, $picked);
            }
            // That walks only the first $count contract dates; a selected slot past them (a member missing rows) is added here.
            SharedPoolFill::place($member, array_intersect_key($rowsByKey[$classId] ?? [], $picked), $isRunning ? null : $count);
        }
    }

    /**
     * Shared count package member: how many more lessons its pool may auto-plan (ledger remaining, minus lessons planned
     * from today on, minus past lessons not yet marked, over all running members). Null for anything else.
     */
    public static function sharedPoolUnplanned(StudentClass $studentClass): ?int
    {
        $packageId = (int) ($studentClass->PackageID ?? 0);
        $package = $packageId > 0 ? CoursePackage::find($packageId) : null;
        $planning = app(SharedPackagePlanningService::class);
        if ($package === null || $package->billing_mode !== CoursePackage::BILLING_MODE_SESSION || !$planning->isSharedPackage($package)) {
            return null;
        }
        $p = $planning->summarize($package);
        // A past lesson of ANY running member that nobody marked yet still holds a pool lesson: it can be marked late, and
        // the pool is debited then (#4515 for one course; #5243 review for siblings). Same rule as the single-course path
        // (partitionExcessScheduledRows: rows already deducted or on leave do not count).
        $pastUnrecorded = self::countPoolPastUnrecorded($packageId);

        // ponytail: a group slot a sibling already planned (or left unmarked) still costs 1 here (under-fills, never over-fills); fillSharedPool is exact.
        return max(0, $p['remaining_sessions'] - $p['future_planned_sessions'] - $pastUnrecorded - LessonNotHeld::inPool($package));
    }

    /**
     * Past lessons of a package's running members that nobody marked yet, as ONE count query (no rows loaded): the
     * `past_unrecorded` set of partitionExcessScheduledRows($rows, 0) over those members. Keep the two in step; the
     * parity test (ForwardSessionGenerationTest) fails when they differ.
     */
    public static function countPoolPastUnrecorded(int $packageId): int
    {
        return (int) self::poolPastUnrecordedQuery($packageId)->count();
    }

    /** @param  int|list<int>  $packageId */
    public static function poolPastUnrecordedQuery(int|array $packageId): \Illuminate\Database\Query\Builder
    {
        return self::pastUnrecordedQuery()->whereIn('sc.PackageID', (array) $packageId)
            ->whereRaw('(COALESCE(sc.Stop, 0) = 0 OR ' . StudentClass::isClosedMakeupSessionSql('sc', 'cs') . ')');
    }

    /** Every past lesson nobody marked yet (`cs`, `sc`); the caller limits it to a plan or a campus. */
    public static function pastUnrecordedQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereRaw("LOWER(cs.Status) = 'scheduled'")
            ->whereRaw('cs.SessionDate < ?', [Carbon::today()->toDateString()])
            ->whereNotExists(static function ($q): void {
                $q->select(DB::raw(1))->from('StudentSingIn as si')
                    ->whereColumn('si.ClassSessionID', 'cs.id')->whereNull('si.VoidedAt')
                    ->where(static fn ($w) => $w->where('si.SessionDeducted', 1)->orWhereIn(
                        DB::raw('LOWER(si.Status)'),
                        [SessionStatus::LEAVE, SessionStatus::EXCUSED, SessionStatus::LEAVE_REQUESTED]
                    ));
            })
            ->whereRaw("COALESCE((SELECT SUM(CASE WHEN l.event_type = 'deduct' THEN 1 ELSE -1 END)
                                  FROM session_deduction_ledger l WHERE l.class_session_id = cs.id), 0) <= 0");
    }

    /**
     * When SessionCount is reduced, cancel scheduled sessions beyond the new limit.
     * Only cancels sessions whose Status is 'scheduled'; attended/late/absent sessions are untouched.
     *
     * NOTE: public for cross-controller invocation (e.g. CoursePackageController::update
     * synchronising SessionCount across shared-package members). Do not integrate through
     * StudentClassController::update() to avoid triggering Charge preserved_delta path.
     */
    public function cancelExcessScheduledSessions(int $classId, int $newCount): void
    {
        $allActive = ClassSession::where('StudentClassID', $classId)
            ->whereNotIn('Status', ContractScheduleQuota::excludedStatuses())
            ->orderBy('SessionDate')
            ->orderBy('StartTime')
            ->orderBy('id')
            ->get();

        $this->cancelExcessScheduledSessionsFromRows($allActive, $newCount);
    }

    /**
     * Cancel only unlocked scheduled rows outside the retained count. Callers
     * that already hold ClassSession locks use this variant so a correction and
     * concurrent attendance update cannot interleave.
     */
    public function cancelExcessScheduledSessionsFromRows($allActive, int $newCount): void
    {
        $allActive = self::purchasedQuotaSessionRows($allActive);

        if ($allActive->count() <= $newCount) {
            return;
        }

        $excess = $allActive->slice($newCount);
        foreach ($excess as $session) {
            if ($session->Status === 'scheduled') {
                $session->Status = 'cancelled';
                $session->save();
            }
        }
    }

    /**
     * Return future scheduled rows that would fall after a reduced count.
     * This is a read-only preflight; it deliberately does not cancel anything.
     *
     * @return array<int, array{session_id:int, session_date:string, start_time:string, end_time:string, status:string}>
     */
    public function scheduledSessionsBeyondCount(int $classId, int $newCount): array
    {
        return self::describeRetirableSessions($this->excessScheduledSessionsBeyondCount($classId, $newCount)['retirable']);
    }

    /** @return array<int, array{session_id:int, session_date:string, start_time:string, end_time:string, status:string}> */
    public static function scheduledSessionsBeyondCountFromRows($allActive, int $newCount): array
    {
        return self::describeRetirableSessions(self::retirableScheduledRowsBeyondCount($allActive, $newCount));
    }

    /**
     * Read-only preflight for a reduced count: the excess `scheduled` rows
     * split by the same rule the locked write uses (see partitionExcessScheduledRows).
     *
     * @return array{retirable: \Illuminate\Support\Collection<int, ClassSession>, past_unrecorded: \Illuminate\Support\Collection<int, ClassSession>, recorded_count: int, unrecorded_count: int}
     */
    public function excessScheduledSessionsBeyondCount(int $classId, int $newCount): array
    {
        $allActive = ClassSession::query()
            ->where('StudentClassID', $classId)
            ->where(function ($query) {
                $query->whereNull('Status')
                    ->orWhereNotIn('Status', ContractScheduleQuota::excludedStatuses());
            })
            ->orderBy('SessionDate')
            ->orderBy('StartTime')
            ->orderBy('id')
            ->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'Status']);

        return self::partitionExcessScheduledRows($allActive, $newCount);
    }

    /**
     * The single eligibility rule for a reduced count, shared by the billing
     * correction preview, its confirmation token and its locked write:
     * purchased-quota rows are counted in two passes. Authoritatively used rows
     * (any recorded status, or a `scheduled` row with an active deducted
     * sign-in or a positive ledger net, the same evidence observed-used counts)
     * reserve quota first; the remaining `scheduled` rows then fill what is left
     * in date order, and the overflow is the excess. A `scheduled` row with an
     * active leave sign-in (the legacy leave record, as LearningRecord's pending
     * filter and ScheduleController::undoLeaveBySession read it) is a leave: it
     * consumes no quota and is never excess. The excess splits by date against
     * today in the app timezone (Asia/Taipei):
     *  - retirable: dated today or later; the correction cancels exactly these.
     *  - past_unrecorded: dated before today with attendance never recorded;
     *    the correction must refuse (fail closed) while any of these exist,
     *    so history is never cancelled and the contract is never left over quota.
     *
     * @return array{retirable: \Illuminate\Support\Collection<int, ClassSession>, past_unrecorded: \Illuminate\Support\Collection<int, ClassSession>, recorded_count: int, unrecorded_count: int}
     */
    public static function partitionExcessScheduledRows($allActive, int $newCount): array
    {
        $today = Carbon::today()->toDateString();
        $usage = ContractScheduleQuota::split($allActive);
        $reserved = $usage['recorded']->count();
        $unrecorded = $usage['unrecorded'];
        [$retirable, $past] = $unrecorded->slice(max(0, $newCount - $reserved))->partition(
            static fn (ClassSession $session): bool => substr((string) $session->getAttribute('SessionDate'), 0, 10) >= $today
        );

        return [
            'retirable' => $retirable->values(), 'past_unrecorded' => $past->values(),
            'recorded_count' => $reserved, 'unrecorded_count' => $unrecorded->count(),
        ];
    }

    /** Today-or-later excess `scheduled` rows; see partitionExcessScheduledRows(). */
    public static function retirableScheduledRowsBeyondCount($allActive, int $newCount)
    {
        return self::partitionExcessScheduledRows($allActive, $newCount)['retirable'];
    }

    /** @return array<int, array{session_id:int, session_date:string, start_time:string, end_time:string, status:string}> */
    public static function describeRetirableSessions($sessions): array
    {
        return $sessions
            ->map(static fn (ClassSession $session): array => [
                'session_id' => (int) $session->getKey(),
                'session_date' => substr((string) $session->getAttribute('SessionDate'), 0, 10),
                'start_time' => substr((string) $session->getAttribute('StartTime'), 0, 5),
                'end_time' => substr((string) $session->getAttribute('EndTime'), 0, 5),
                'status' => (string) $session->getAttribute('Status'),
            ])
            ->values()
            ->all();
    }

    /**
     * Keep the correction preview, its locked confirmation, and the write path
     * on the same purchased-session sequence. Historical cancellation and leave
     * rows remain in the token snapshot for stale-state detection, but never
     * consume a retained contract slot or shift which future reservation is
     * selected for cancellation.
     */
    public static function purchasedQuotaSessionRows($sessions)
    {
        return ContractScheduleQuota::purchasedRows($sessions);
    }

    /**
     * @param  array<int, array{weekday:int,time:string,duration_minutes?:int}>  $slots
     * @return array<int, list<array{time:string,dur:int}>>
     */
    public static function buildSlotsByWeekdayMap(array $slots, int $durationMinutes): array
    {
        $slotsByWeekday = [];
        foreach ($slots as $slot) {
            $weekday = (int) ($slot['weekday'] ?? 0);
            $time = (string) ($slot['time'] ?? '');
            if ($weekday < 1 || $weekday > 7 || $time === '') {
                continue;
            }
            $dur = (!empty($slot['duration_minutes']) && (int) $slot['duration_minutes'] >= 30)
                ? (int) $slot['duration_minutes']
                : $durationMinutes;
            $slotsByWeekday[$weekday][] = ['time' => substr($time, 0, 5), 'dur' => $dur];
        }
        foreach ($slotsByWeekday as &$list) {
            usort($list, fn ($a, $b) => strcmp($a['time'], $b['time']));
        }
        unset($list);

        return $slotsByWeekday;
    }

    /**
     * Nearest calendar day around $ymd whose ISO weekday exists in the contract map.
     * Prefer closer days first; on equal distance prefer earlier day to avoid skipping
     * the immediate week when changing weekday (e.g. Sun -> Sat should pick previous day).
     * Never return a date earlier than today.
     */
    public static function snapDateToContractWeekday(string $ymd, array $slotsByWeekday, bool $notBeforeAnchor = false): string
    {
        if ($ymd === '' || empty($slotsByWeekday)) {
            return $ymd;
        }
        $anchor = Carbon::parse($ymd)->startOfDay();
        $today = Carbon::today()->startOfDay();

        if (isset($slotsByWeekday[(int) $anchor->dayOfWeekIso]) && $anchor->greaterThanOrEqualTo($today)) {
            return $anchor->toDateString();
        }

        if ($notBeforeAnchor) {
            for ($offset = 1; $offset <= 7; $offset++) {
                $next = $anchor->copy()->addDays($offset);
                if ($next->greaterThanOrEqualTo($today) && isset($slotsByWeekday[(int) $next->dayOfWeekIso])) {
                    return $next->toDateString();
                }
            }
        }

        for ($offset = 1; $offset <= 7; $offset++) {
            $prev = $anchor->copy()->subDays($offset);
            $next = $anchor->copy()->addDays($offset);

            if ($prev->greaterThanOrEqualTo($today) && isset($slotsByWeekday[(int) $prev->dayOfWeekIso])) {
                return $prev->toDateString();
            }
            if ($next->greaterThanOrEqualTo($today) && isset($slotsByWeekday[(int) $next->dayOfWeekIso])) {
                return $next->toDateString();
            }
        }

        return $ymd;
    }

    public static function hasSessionStartDateMismatch(int $studentClassId, string $startDate): bool
    {
        if ($studentClassId <= 0 || $startDate === '') {
            return false;
        }
        $firstActive = ClassSession::where('StudentClassID', $studentClassId)
            ->where('Status', '!=', 'cancelled')
            ->orderBy('SessionDate', 'asc')
            ->orderBy('StartTime', 'asc')
            ->first();
        if (!$firstActive) {
            return false;
        }
        $firstDate = self::normalizeDateString($firstActive->SessionDate ?? null);
        return $firstDate !== null && $firstDate !== $startDate;
    }

    /**
     * Check if a session's (date, startTime, duration) falls within the contract slots.
     */
    public static function hasImmutableSessionHistory(int $studentClassId): bool
    {
        if ($studentClassId <= 0) {
            return false;
        }

        // 已作廢的 StudentSignIn 不算歷史記錄，排除後再判斷
        if (StudentSignIn::where('StudentClassID', $studentClassId)->whereNull('VoidedAt')->exists()) {
            return true;
        }

        if (LearningRecord::where('StudentClassID', $studentClassId)->where('Status', 'approved')->whereNull('VoidedAt')->exists()) {
            return true;
        }
        return false;
    }

    /** Statuses a person marked; shared with ClassSessionDeleteGuard. */
    public const ATTENDANCE_MARKED_STATUSES = ['attended', 'late', 'leave', 'excused', 'absent'];

    /** Attendance-marked sessions are history: a slot-only edit must never delete-and-rebuild them. */
    public static function hasAttendanceMarkedSessions(int $studentClassId): bool
    {
        return DB::table('ClassSession')
            ->where('StudentClassID', $studentClassId)
            ->whereIn('Status', self::ATTENDANCE_MARKED_STATUSES)
            ->exists();
    }

    /**
     * Whether the mapped payload contains any schedule-related field changes
     * (week/time slots or duration).  Used to decide if reconcile should be
     * skipped after an update that could not touch ClassSession rows.
     */
    public static function scheduleFieldsPresentInMapped(array $mapped): bool
    {
        static $fields = [
            'week', 'week1', 'week2', 'week3', 'week4', 'week5', 'week6',
            'time', 'time1', 'time2', 'time3', 'time4', 'time5', 'time6',
            'duration1', 'duration2', 'duration3', 'duration4', 'duration5', 'duration6',
            'SessionDuration',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $mapped)) {
                return true;
            }
        }
        return false;
    }

    /**
     * When fixed weekdays change (e.g. 週六 → 週日), future ClassSession rows may still sit on
     * the old weekday; time-only sync cannot move them. Reassign dates/times in order using
     * the same cadence as buildSessionsForCount.
     *
     * @param  \Illuminate\Support\Collection<int, ClassSession>  $unlockedSorted
     * @param  array<int, array{weekday:int,time:string,duration_minutes?:int}>  $slots
     * @param  string|null  $contractStartDate  The course start date, when known.
     * @param  string|null  $contractEndDate  Date-mode (monthly) courses only: no row is moved past it.
     */
    public function remapFutureScheduledSessionsToContract(
        $unlockedSorted,
        array $slots,
        int $durationMinutes,
        array $skipOccupiedTargetKeys = [],
        ?string $contractStartDate = null,
        ?string $contractEndDate = null
    ): int
    {
        if ($unlockedSorted->count() <= 0) {
            return 0;
        }
        $rows = $unlockedSorted->map(fn ($session) => [
            'id' => (int) $session->id,
            'date' => self::normalizeDateString($session->SessionDate ?? null),
            'start' => (string) $session->StartTime,
            'end' => (string) $session->EndTime,
        ])->values()->all();
        $targets = self::planRemapTargets($rows, $slots, $durationMinutes, $skipOccupiedTargetKeys, $contractStartDate, $contractEndDate);

        // Collect only the rows whose slot actually changes.
        $reflowIds = [];
        foreach ($unlockedSorted as $s) {
            $reflowIds[(int) $s->id] = true;
        }

        $moves = [];
        foreach ($unlockedSorted as $session) {
            if (!isset($targets[(int) $session->id])) {
                continue;
            }
            $t = $targets[(int) $session->id];
            $moves[] = [
                'session'       => $session,
                'oldDate'       => self::normalizeDateString($session->SessionDate ?? null),
                'oldStartShort' => $session->StartTime ? substr((string) $session->StartTime, 0, 5) : null,
                'newDate'       => $t['date'],
                'newStart'      => $t['start'],
                'newEnd'        => $t['end'],
            ];
        }

        if (empty($moves)) {
            return 0;
        }

        $courseId = (int) $unlockedSorted->first()->StudentClassID;
        // #1163: a bulk reflow remaps unlocked[i] -> proposed[i]; a mixed/swap
        // permutation cannot move in place (moving one row onto a not-yet-moved
        // sibling's slot 1062s under uq_class_session_slot). Guard external
        // occupants up front, then move in two phases (park to sentinel slots,
        // then place) inside a transaction so nothing is stranded on failure.
        //
        // External-occupant pre-check (before any write): a target held by a
        // non-reflow live session (e.g. a locked/attended row) cannot be reflowed
        // onto — surface a clean 422 instead of a raw 1062.
        return $this->contractSessionReflowService->move($courseId, $reflowIds, $moves);
    }

    /**
     * Sessions of a course that a schedule edit must leave in place: an approved LearningRecord or any
     * StudentSignIn points at them. Shared with StudentClassController::syncFutureScheduledSessionTimes().
     *
     * @return array<int, true> class_session_id => true
     */
    public static function lockedClassSessionIds(int $studentClassId): array
    {
        $locked = [];
        $ids = LearningRecord::query()->where('StudentClassID', $studentClassId)->where('Status', 'approved')->whereNotNull('ClassSessionID')->pluck('ClassSessionID')
            ->merge(StudentSignIn::query()->where('StudentClassID', $studentClassId)->whereNotNull('ClassSessionID')->pluck('ClassSessionID'));
        foreach ($ids as $id) {
            if ((int) $id > 0) {
                $locked[(int) $id] = true;
            }
        }

        return $locked;
    }

    /**
     * The same-day pairing of StudentClassController::syncFutureScheduledSessionTimes(), as a pure function so the
     * sync and the course-edit guard cannot drift. Times are compared on their H:i prefix (H:i and H:i:s both work).
     * - An exception row exactly on a slot is adopted (becomes regular); other exception rows are left alone.
     * - A locked regular row stays; any slot starting at its start time is consumed (unique course/date/start key).
     * - Unlocked regular rows sorted by start pair in order with the remaining slots (sorted by start); a duplicate
     *   target start is skipped; rows beyond the slot count keep their time.
     *
     * @param  array<int, array{id:int, start:string, end:string, exception:bool}>  $rowsOnDate  'scheduled' rows of one course on one date
     * @param  array<int, array<string, mixed>>  $daySlots  contract slots of that weekday, each with 'start' and 'end'
     * @param  array<int, true>  $lockedIds
     * @return array{adopted: array<int, true>, moves: array<int, array<string, mixed>>} moves: id => target slot (as passed); every other row stays
     */
    public static function planSameDayRemap(array $rowsOnDate, array $daySlots, array $lockedIds): array
    {
        $hm = fn ($t) => substr((string) $t, 0, 5);
        $at = fn ($r, $s) => $hm($r['start']) === $hm($s['start']) && $hm($r['end']) === $hm($s['end']);
        usort($daySlots, fn ($a, $b) => strcmp($hm($a['start']), $hm($b['start'])));

        $adopted = [];
        $locked = [];
        $free = [];
        foreach ($rowsOnDate as $r) {
            if ($r['exception']) {
                if (!array_filter($daySlots, fn ($s) => $at($r, $s))) {
                    continue;
                }
                $adopted[(int) $r['id']] = true;
            }
            if (isset($lockedIds[(int) $r['id']])) {
                $locked[] = $r;
            } else {
                $free[] = $r;
            }
        }
        usort($free, fn ($a, $b) => strcmp($hm($a['start']), $hm($b['start'])));
        // A locked row holds its (course, date, start) key (uq_class_session_slot): any slot starting there is consumed.
        $slots = array_values(array_filter($daySlots, fn ($s) => !array_filter($locked, fn ($l) => $hm($l['start']) === $hm($s['start']))));

        $moves = [];
        $claimed = [];
        foreach (array_slice($free, 0, count($slots)) as $idx => $r) {
            $slot = $slots[$idx];
            if (isset($claimed[$hm($slot['start'])])) {
                continue;
            }
            $claimed[$hm($slot['start'])] = true;
            if (!$at($r, $slot)) {
                $moves[(int) $r['id']] = $slot;
            }
        }

        return ['adopted' => $adopted, 'moves' => $moves];
    }

    /**
     * Whether syncFutureScheduledSessionTimes() takes the global remap branch (every unlocked row re-laid on the
     * contract cadence) instead of the per-date planSameDayRemap(). Unlocked = not locked and regular, counting an
     * adopted exception as regular. Remap when an unlocked row sits on a weekday the contract dropped, a date has
     * fewer unlocked rows than that weekday's slots, or a contract weekday has no unlocked row.
     *
     * @param  array<string, array<int, array{id:int, start:string, end:string, exception:bool}>>  $rowsByDate  future 'scheduled' rows by Y-m-d
     * @param  array<int, array<int, array<string, mixed>>>  $daySlotsByDow  ISO weekday => slots with 'start' and 'end'
     * @param  array<int, true>  $lockedIds
     * @param  array<int, true>  $adoptedIds  planSameDayRemap()['adopted'] across all dates
     */
    public static function needsGlobalRemap(array $rowsByDate, array $daySlotsByDow, array $lockedIds, array $adoptedIds): bool
    {
        $countByDate = [];
        foreach ($rowsByDate as $date => $rows) {
            foreach ($rows as $r) {
                if (self::isUnlockedRegular($r, $lockedIds, $adoptedIds)) {
                    $countByDate[$date] = ($countByDate[$date] ?? 0) + 1;
                }
            }
        }
        if ($countByDate === []) {
            return false;
        }
        $weekdays = [];
        foreach ($countByDate as $date => $count) {
            $dow = (int) Carbon::parse($date)->dayOfWeekIso;
            if (empty($daySlotsByDow[$dow]) || count($daySlotsByDow[$dow]) > $count) {
                return true;
            }
            $weekdays[$dow] = true;
        }

        return (bool) array_diff_key(array_filter($daySlotsByDow), $weekdays);
    }

    /** @param  array{id:int, exception:bool}  $row */
    private static function isUnlockedRegular(array $row, array $lockedIds, array $adoptedIds): bool
    {
        return !isset($lockedIds[(int) $row['id']]) && (!$row['exception'] || isset($adoptedIds[(int) $row['id']]));
    }

    /**
     * Where the global remap puts each unlocked row: the contract cadence from the first row (or a later contract
     * start), skipping targets held by rows that stay. Pure; remapFutureScheduledSessionsToContract() applies it.
     *
     * @param  array<int, array{id:int, date:?string, start:string, end:string}>  $unlockedSorted  by date, then start
     * @param  array<int, array{weekday:int,time:string,duration_minutes?:int}>  $slots
     * @param  array<string, true>  $skipOccupiedTargetKeys  'Y-m-d|H:i' held by staying rows
     * @return array<int, array{date:string, start:string, end:string}> only rows whose slot changes
     */
    public static function planRemapTargets(array $unlockedSorted, array $slots, int $durationMinutes, array $skipOccupiedTargetKeys = [], ?string $contractStartDate = null, ?string $contractEndDate = null): array
    {
        $k = count($unlockedSorted);
        if ($k <= 0) {
            return [];
        }
        $firstSessionDate = $unlockedSorted[0]['date'] ?? null;
        $anchor = $firstSessionDate;
        $startDateIsAnchor = false;
        if ($contractStartDate !== null && $contractStartDate !== '') {
            $anchor = max($firstSessionDate ?: $contractStartDate, $contractStartDate);
            $startDateIsAnchor = $firstSessionDate === null || $contractStartDate > $firstSessionDate;
        }
        if ($anchor === null || $anchor === '') {
            return [];
        }
        $slotsByWeekday = self::buildSlotsByWeekdayMap($slots, $durationMinutes);
        if (empty($slotsByWeekday)) {
            return [];
        }
        $snapped = self::snapDateToContractWeekday($anchor, $slotsByWeekday, $startDateIsAnchor);
        // A pure removal may compress an unlocked removed-day row onto a
        // retained locked row (e.g. Wed+Thu -> Wed). That is not a new
        // booking conflict. Generate enough cadence candidates to skip the
        // retained occurrence and place the row on the next valid occurrence.
        do {
        $retained = 0;
        $candidateCount = $k + count($skipOccupiedTargetKeys);
        $candidateSessions = self::buildSessionsForCount(0, $snapped, $candidateCount, $slots, $durationMinutes);
        $proposed = [];
        foreach ($candidateSessions as $candidate) {
            $date = self::normalizeDateString($candidate['SessionDate'] ?? null);
            $start = self::normalizeSessionTime($candidate['StartTime'] ?? null, '16:00:00');
            if (!$date || isset($skipOccupiedTargetKeys["{$date}|" . substr($start, 0, 5)])) {
                continue;
            }
            // A monthly contract is bounded by EndDate: rows that do not fit stay where they are (in-app #506).
            if ($contractEndDate !== null && $date > $contractEndDate) {
                break;
            }
            $proposed[] = $candidate;
            if (count($proposed) >= $k) {
                break;
            }
        }
        // Rows the end date leaves in place keep their slot: no earlier row may be moved onto it.
        if ($contractEndDate !== null && count($proposed) < $k) {
            foreach (array_slice(array_values($unlockedSorted), count($proposed)) as $stay) {
                $key = ($stay['date'] ?? '') . '|' . substr($stay['start'], 0, 5);
                if (!isset($skipOccupiedTargetKeys[$key])) {
                    $skipOccupiedTargetKeys[$key] = true;
                    $retained++;
                }
            }
        }
        } while ($retained > 0);

        $targets = [];
        foreach (array_values($unlockedSorted) as $i => $row) {
            if (!isset($proposed[$i])) {
                break;
            }
            $p = $proposed[$i];
            $newDate = self::normalizeDateString($p['SessionDate'] ?? null);
            $newStart = self::normalizeSessionTime($p['StartTime'] ?? null, '16:00:00');
            $newEnd = self::normalizeSessionTime($p['EndTime'] ?? null, '18:00:00');
            if ($newDate === null || $newDate === '') {
                continue;
            }
            if ($row['date'] === $newDate && $row['start'] === $newStart && $row['end'] === $newEnd) {
                continue; // already on the contract slot
            }
            $targets[(int) $row['id']] = ['date' => $newDate, 'start' => $newStart, 'end' => $newEnd];
        }

        return $targets;
    }

    /**
     * The whole decision of syncFutureScheduledSessionTimes() without writing: which exceptions it adopts, whether
     * it takes the global remap, and where every moved row lands. ScheduleGuardService predicts an edit with exactly
     * this (#3502), so guard and sync cannot drift.
     *
     * @param  iterable<ClassSession|object>  $sessions  futureScheduledSessions()
     * @param  array<int, array{weekday:int,time:string,duration_minutes?:int}>  $slots
     * @param  array<int, true>  $lockedIds
     * @return array{adopted: array<int, true>, remap: bool, unlocked: array<int, true>, skip_keys: array<string, true>, moves: array<int, array{date:string, start:string, end:string}>}
     */
    public static function planFutureSync(iterable $sessions, array $slots, int $durationMinutes, array $lockedIds, ?string $contractStartDate, ?string $contractEndDate = null): array
    {
        $daySlotsByDow = array_map(fn ($daySlots) => array_map(function ($slot) {
            $start = self::normalizeSessionTime($slot['time'], '16:00:00');
            $end = Carbon::createFromFormat('H:i:s', $start)->addMinutes(max(30, $slot['dur']))->format('H:i:s');
            return ['start' => $start, 'end' => $end];
        }, $daySlots), self::buildSlotsByWeekdayMap($slots, $durationMinutes));

        $rowsByDate = [];
        $ordered = [];
        foreach ($sessions as $session) {
            $date = self::normalizeDateString($session->SessionDate ?? null);
            if ($date) {
                $row = [
                    'id' => (int) $session->id,
                    'start' => (string) $session->StartTime,
                    'end' => (string) $session->EndTime,
                    'exception' => !empty($session->IsContractException),
                ];
                $rowsByDate[$date][] = $row;
                $ordered[] = $row + ['date' => $date];
            }
        }
        $adopted = [];
        $sameDayMoves = [];
        foreach ($rowsByDate as $date => $rows) {
            $plan = self::planSameDayRemap($rows, $daySlotsByDow[(int) Carbon::parse($date)->dayOfWeekIso] ?? [], $lockedIds);
            $adopted += $plan['adopted'];
            // #3512: a row outside the contract window stays put, like the remap path's end-date rule; the guard
            // checks occupancy only inside that window, so moving such a row would skip the check.
            $inWindow = ($contractStartDate === null || $contractStartDate === '' || $date >= $contractStartDate)
                && ($contractEndDate === null || $contractEndDate === '' || $date <= $contractEndDate);
            foreach ($inWindow ? $plan['moves'] : [] as $id => $slot) {
                $sameDayMoves[$id] = ['date' => $date, 'start' => $slot['start'], 'end' => $slot['end']];
            }
        }

        $unlockedRows = array_values(array_filter($ordered, fn ($r) => self::isUnlockedRegular($r, $lockedIds, $adopted)));
        $unlocked = [];
        foreach ($unlockedRows as $r) {
            $unlocked[$r['id']] = true;
        }
        $remap = self::needsGlobalRemap($rowsByDate, $daySlotsByDow, $lockedIds, $adopted);
        if (!$remap) {
            return ['adopted' => $adopted, 'remap' => false, 'unlocked' => $unlocked, 'skip_keys' => [], 'moves' => $sameDayMoves];
        }
        $skipKeys = [];
        foreach ($ordered as $r) {
            if (!isset($unlocked[$r['id']]) && $r['start'] !== '') {
                $skipKeys[$r['date'] . '|' . substr($r['start'], 0, 5)] = true;
            }
        }

        return [
            'adopted' => $adopted,
            'remap' => true,
            'unlocked' => $unlocked,
            'skip_keys' => $skipKeys,
            'moves' => self::planRemapTargets($unlockedRows, $slots, $durationMinutes, $skipKeys, $contractStartDate, $contractEndDate),
        ];
    }

    /** The rows syncFutureScheduledSessionTimes() works on: the course's 'scheduled' sessions from today, in order. */
    public static function futureScheduledSessions(int $studentClassId)
    {
        return ClassSession::where('StudentClassID', $studentClassId)
            ->where('Status', 'scheduled')
            ->whereDate('SessionDate', '>=', Carbon::today()->toDateString())
            ->orderBy('SessionDate')
            ->orderBy('StartTime')
            ->get();
    }

    /**
     * Sync only future scheduled sessions' times by weekday mapping.
     * Keeps historical/locked sessions untouched.
     * Supports same-day multi-slot (e.g. Saturday 13:00 + 17:00): pairs
     * sessions and slots positionally (both sorted by time) per date.
     *
     * If the contract weekdays no longer include a future session's weekday (e.g. removed 週六),
     * remaps SessionDate (and times) in chronological order to match buildSessionsForCount cadence.
     *
     * @param  array<int, array{weekday:int,time:string,duration_minutes?:int}>  $slots
     */
    public function syncFutureScheduledSessionTimes(
        int $studentClassId,
        array $slots,
        int $durationMinutes,
        array $previousScheduleSlots = []
    ): int
    {
        if ($studentClassId <= 0 || empty($slots)) {
            return 0;
        }

        if (empty(self::buildSlotsByWeekdayMap($slots, $durationMinutes))) {
            return 0;
        }

        return DB::transaction(function () use (
            $studentClassId,
            $slots,
            $durationMinutes
        ) {
        $sessions = self::futureScheduledSessions($studentClassId);
        $contract = DB::table('StudentClass')->where('ID', $studentClassId)->first(['StartDate', 'EndDate', 'ScheduleMode']);
        $contractStartDate = self::normalizeDateString($contract->StartDate ?? null);
        $contractEndDate = ($contract->ScheduleMode ?? null) === 'date' ? self::normalizeDateString($contract->EndDate ?? null) : null;
        // One plan, shared with ScheduleGuardService so the course-edit guard predicts exactly this.
        $plan = self::planFutureSync($sessions, $slots, $durationMinutes, self::lockedClassSessionIds($studentClassId), $contractStartDate, $contractEndDate);
        $sessionsById = $sessions->keyBy(fn ($s) => (int) $s->id);
        // Safe adoption / regularization: an exception now exactly on a contract slot joins the regular contract.
        foreach (array_keys($plan['adopted']) as $id) {
            $sessionsById[$id]->IsContractException = 0;
            $sessionsById[$id]->save();
        }

        if ($plan['remap']) {
            // Same inputs planFutureSync() used, so the executor lands every row on the planned target.
            return $this->remapFutureScheduledSessionsToContract(
                $sessions->filter(fn ($s) => isset($plan['unlocked'][(int) $s->id]))->values(),
                $slots,
                $durationMinutes,
                $plan['skip_keys'],
                $contractStartDate,
                $contractEndDate
            );
        }

        // Permutation-safe move list: same-day time shifts would hit uq_class_session_slot 1062 if updated
        // in place onto a sibling's not-yet-vacated StartTime (Sentry PHP-LARAVEL-25 / #1384).
        $moves = [];
        foreach ($plan['moves'] as $sessionId => $t) {
            $session = $sessionsById[$sessionId];
            $moves[] = [
                'session'       => $session,
                'oldDate'       => self::normalizeDateString($session->SessionDate ?? null),
                'oldStartShort' => $session->StartTime ? substr((string) $session->StartTime, 0, 5) : null,
                'newDate'       => $t['date'],
                'newStart'      => $t['start'],
                'newEnd'        => $t['end'],
            ];
        }
        $reflowIds = array_fill_keys(array_keys($plan['moves']), true);

        if (empty($moves)) {
            return 0;
        }

        $courseId = (int) ($moves[0]['session']->StudentClassID ?? 0);
        try {
            return $this->contractSessionReflowService->move($courseId, $reflowIds, $moves);
        } catch (\App\Exceptions\SlotOccupiedException $e) {
            // Soft sync must not 500 the course update: skip colliding moves
            // one-by-one so compatible rows still realign.
            $updated = 0;
            foreach ($moves as $move) {
                $sid = (int) $move['session']->id;
                try {
                    $updated += $this->contractSessionReflowService->move(
                        $courseId,
                        [$sid => true],
                        [$move]
                    );
                } catch (\App\Exceptions\SlotOccupiedException $ignored) {
                    continue;
                }
            }
            return $updated;
        }
        });
    }

    /**
     * 月結課程以 EndDate + 固定星期/時段為契約；課程管理詳情則讀 ClassSession。
     * 續約或編輯後補齊未來缺少的實體堂次，讓 UI 能立即顯示預排課程。
     *
     * @param  array<int, array<string, mixed>>  $providedSlots
     * @return array<string, mixed>
     */
    public function ensureMonthlyFutureScheduledSessions(StudentClass $studentClass, array $providedSlots = [], bool $preserveRebuildLimit = false): array
    {
        if ((string) ($studentClass->ScheduleMode ?? 'count') !== 'date') {
            return ['created_sessions' => 0, 'reason' => 'not_monthly'];
        }
        if ((int) ($studentClass->Stop ?? 0) === 1) {
            return ['created_sessions' => 0, 'reason' => 'inactive_course'];
        }

        $endDate = self::normalizeDateString($studentClass->EndDate ?? null);
        if (!$endDate) {
            return ['created_sessions' => 0, 'reason' => 'end_date_missing'];
        }

        $today = Carbon::today()->toDateString();
        $startDate = self::normalizeDateString($studentClass->StartDate ?? null) ?: $today;
        if ($startDate < $today) {
            $startDate = $today;
        }
        if ($endDate < $startDate) {
            return ['created_sessions' => 0, 'reason' => 'date_range_elapsed'];
        }

        $slots = self::resolveScheduleSlotsForRebuild($studentClass, $providedSlots);
        if (empty($slots)) {
            return ['created_sessions' => 0, 'reason' => 'schedule_slots_missing'];
        }

        $durationMinutes = max(30, (int) ($studentClass->SessionDuration ?? 120));
        $proposedSessions = self::buildSessionsFromWeeklySchedule(
            (int) $studentClass->ID,
            $startDate,
            $endDate,
            $slots,
            $durationMinutes
        );
        if (empty($proposedSessions)) {
            return ['created_sessions' => 0, 'reason' => 'no_matching_dates'];
        }

        $existingKeys = [];
        $existingRows = ClassSession::where('StudentClassID', (int) $studentClass->ID)
            ->whereDate('SessionDate', '>=', $startDate)
            ->whereDate('SessionDate', '<=', $endDate)
            ->get(['SessionDate', 'StartTime']);
        foreach ($existingRows as $row) {
            $date = self::normalizeDateString($row->SessionDate ?? null);
            $start = substr((string) ($row->StartTime ?? ''), 0, 5);
            if ($date && $start !== '') {
                $existingKeys[$date . '|' . $start] = true;
            }
        }

        // The full rebuild sliced to SessionCount (#512). Retained lessons occupy its slots.
        $free = null;
        if ($preserveRebuildLimit && (int) $studentClass->SessionCount > 0) {
            $held = ClassSession::where('StudentClassID', $studentClass->ID)->whereNotIn('Status', ContractScheduleQuota::excludedStatuses())->count();
            $free = max(0, (int) $studentClass->SessionCount - $held);
        }
        $created = 0;
        $now = Carbon::now();
        foreach ($proposedSessions as $session) {
            if ($free !== null && $created >= $free) {
                break;
            }
            $sessionDate = self::normalizeDateString($session['SessionDate'] ?? null);
            $start = substr((string) ($session['StartTime'] ?? ''), 0, 5);
            $endTime = self::normalizeSessionTime($session['EndTime'] ?? null, '18:00:00');
            if (!$sessionDate || $start === '') {
                continue;
            }
            if (self::sessionEndedByEndTime($sessionDate, $endTime, $now)) {
                continue;
            }
            $key = $sessionDate . '|' . $start;
            if (isset($existingKeys[$key])) {
                continue;
            }

            $upsert = app(ClassSessionMaterializationService::class)->upsertSlot($session);
            if ($upsert['created']) {
                $existingKeys[$key] = true;
                $created++;
            }
        }

        return [
            'created_sessions' => $created,
            'reason' => $created > 0 ? 'monthly_future_sessions_created' : 'already_complete',
        ];
    }

    /**
     * After an update, optionally align week/time DB fields with **future**
     * scheduled ClassSession rows (same cadence as index drift detection).
     *
     * Does **not** fall back to completed/attended history: one-off substitute
     * slots (e.g. 週二代課) must not overwrite the contract when the user removes
     * that weekday and there are no upcoming scheduled sessions left.
     */
    public function reconcileWeekTimeFieldsFromSessions(StudentClass $studentClass): void
    {
        $classId = (int) $studentClass->ID;
        $today = Carbon::today()->toDateString();
        $activeSessionsQuery = ClassSession::where('StudentClassID', $classId)
            ->where('Status', 'scheduled')
            ->whereDate('SessionDate', '>=', $today)
            ->orderBy('SessionDate')
            ->orderBy('StartTime');

        // One-off 調課／補課 must not rewrite series week/time (SaaS: this occurrence only).
        if (Schema::hasColumn('ClassSession', 'IsContractException')) {
            $activeSessionsQuery->where(function ($q) {
                $q->whereNull('IsContractException')->orWhere('IsContractException', 0);
            });
        }

        $activeSessions = $activeSessionsQuery->get(['SessionDate', 'StartTime', 'EndTime']);

        if ($activeSessions->isEmpty()) {
            return;
        }

        $slotsByWeekday = [];
        foreach ($activeSessions as $cs) {
            $date = self::normalizeDateString($cs->SessionDate ?? null);
            if (!$date) {
                continue;
            }
            $isoDow = (int) Carbon::parse($date)->dayOfWeekIso;
            $start = substr((string) ($cs->StartTime ?? ''), 0, 5);
            if ($start === '') {
                continue;
            }
            $endRaw = (string) ($cs->EndTime ?? '');
            $durMin = 0;
            if ($endRaw && $start) {
                $startM = ((int) substr($start, 0, 2)) * 60 + (int) substr($start, 3, 2);
                $endM = ((int) substr($endRaw, 0, 2)) * 60 + (int) substr($endRaw, 3, 2);
                $durMin = max(0, $endM - $startM);
            }
            $key = $isoDow . '|' . $start;
            if (!isset($slotsByWeekday[$key])) {
                $slotsByWeekday[$key] = [
                    'weekday' => $isoDow,
                    'start' => $start,
                    'dur' => $durMin > 0 ? $durMin : null,
                ];
            }
        }

        $uniqueSlots = array_values($slotsByWeekday);
        usort($uniqueSlots, fn ($a, $b) => $a['weekday'] <=> $b['weekday'] ?: strcmp($a['start'], $b['start']));

        if (empty($uniqueSlots)) {
            return;
        }

        $updates = [];
        $globalDur = (int) ($studentClass->SessionDuration ?? 0);
        $updates['week'] = $uniqueSlots[0]['weekday'];
        $updates['time'] = $uniqueSlots[0]['start'] . ':00';

        for ($i = 1; $i <= 6; $i++) {
            if (isset($uniqueSlots[$i])) {
                $updates['week' . $i] = $uniqueSlots[$i]['weekday'];
                $updates['time' . $i] = $uniqueSlots[$i]['start'] . ':00';
                $dur = $uniqueSlots[$i]['dur'];
                $updates['duration' . $i] = ($dur && $dur !== $globalDur) ? $dur : null;
            } else {
                $updates['week' . $i] = null;
                $updates['time' . $i] = null;
                $updates['duration' . $i] = null;
            }
        }

        $changed = false;
        foreach ($updates as $field => $value) {
            $current = $studentClass->{$field} ?? null;
            if ($field === 'time' || preg_match('/^time\d$/', $field)) {
                $currentNorm = $current ? substr((string) $current, 0, 5) : null;
                $newNorm = $value ? substr((string) $value, 0, 5) : null;
                if ($currentNorm !== $newNorm) {
                    $changed = true;
                    break;
                }
            } elseif ((string) ($current ?? '') !== (string) ($value ?? '')) {
                $changed = true;
                break;
            }
        }

        if ($changed) {
            $studentClass->fill($updates);
            $studentClass->save();
        }
    }

    public function countUnalignedFutureContractSessions(StudentClass $studentClass): int
    {
        $query = ClassSession::query()->where('StudentClassID', (int) $studentClass->getKey())
            ->where('Status', 'scheduled')
            ->whereDate('SessionDate', '>=', Carbon::today()->toDateString());

        return $this->countOffContractSessions($studentClass, $query);
    }

    /**
     * Not-yet-started lessons that a fixed-slot edit left off the saved contract slots because of their status.
     * syncFutureScheduledSessionTimes() moves only 'scheduled' rows, so a lesson in any status outside
     * NOT_STATUS_LOCKED_STATUSES and the reservation exclusions (already marked, pending leave, an unknown status)
     * keeps its old time. Zero rows moved by the sync is not evidence of a lock: an unchanged slot needs no move (#4435).
     */
    public function countStatusLockedFutureContractSessions(StudentClass $studentClass): int
    {
        $now = Carbon::now();
        $today = $now->toDateString();
        $query = ClassSession::query()->where('StudentClassID', (int) $studentClass->getKey())
            ->whereNotIn('Status', array_merge(self::NOT_STATUS_LOCKED_STATUSES, SessionStatus::futureReservationExclusionStatuses()))
            ->where(function ($q) use ($today, $now) {
                $q->whereDate('SessionDate', '>', $today)
                    ->orWhere(fn ($sameDay) => $sameDay->whereDate('SessionDate', $today)->where('StartTime', '>', $now->format('H:i:s')));
            });

        return $this->countOffContractSessions($studentClass, $query);
    }

    /**
     * Regular (non-exception) rows of $query (a ClassSession query) whose weekday, start and end are not one of
     * the course's contract slots.
     */
    private function countOffContractSessions(StudentClass $studentClass, $query): int
    {
        $slots = self::resolveScheduleSlotsForRebuild($studentClass);
        $contractKeys = [];
        $defaultDuration = max(30, (int) ($studentClass->SessionDuration ?? 120));
        foreach ($slots as $slot) {
            $day = (int) data_get($slot, 'weekday', 0);
            $start = substr((string) data_get($slot, 'time', ''), 0, 5);
            if ($day < 1 || $day > 7 || $start === '') {
                continue;
            }
            $duration = max(30, (int) (data_get($slot, 'duration_minutes') ?: $defaultDuration));
            $end = Carbon::createFromFormat('H:i', $start)->addMinutes($duration)->format('H:i');
            $contractKeys["{$day}|{$start}|{$end}"] = true;
        }

        if (Schema::hasColumn('ClassSession', 'IsContractException')) {
            $query->where(function ($q) {
                $q->whereNull('IsContractException')->orWhere('IsContractException', 0);
            });
        }
        return $query->get(['SessionDate', 'StartTime', 'EndTime'])->filter(function ($session) use ($contractKeys) {
            $date = self::normalizeDateString($session->SessionDate ?? null);
            if (!$date) {
                return false;
            }
            $day = (int) Carbon::parse($date)->dayOfWeekIso;
            $start = substr((string) ($session->StartTime ?? ''), 0, 5);
            $end = substr((string) ($session->EndTime ?? ''), 0, 5);
            return !isset($contractKeys["{$day}|{$start}|{$end}"]);
        })->count();
    }
}
