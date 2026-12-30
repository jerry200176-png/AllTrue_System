<?php

namespace App\Services\Scheduling;

use App\Models\StudentClass;
use App\Services\ManualSessionBookingService;
use App\Services\TeacherClassCalendar;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Each cutoff is exclusive: dates before it use the previously saved weekdays. */
final class FixedWeekdayHistory
{
    public const TABLE = 'student_class_fixed_slot_history';

    /** @param Collection<int, StudentClass> $courses Courses already authorized by the caller. */
    public static function load(Collection $courses, array &$byCourse = []): void
    {
        $ids = array_diff($courses->pluck('ID')->all(), array_keys($byCourse));
        if ($ids && Schema::hasTable(self::TABLE)) {
            $periods = DB::table(self::TABLE)->whereIn('student_class_id', $ids)->pluck('periods', 'student_class_id');
            foreach ($ids as $id) {
                $byCourse[$id] = isset($periods[$id]) ? json_decode($periods[$id], true, 512, JSON_THROW_ON_ERROR) : [];
            }
        }
        foreach ($courses as $course) {
            $course->fixedWeekdayHistory = $byCourse[$course->ID] ?? [];
        }
    }

    /** Count extensions with no real rows may backfill a newly enrolled course, but not an edited existing one. */
    public static function hasEdits(StudentClass $course): bool
    {
        if ($course->fixedWeekdayHistory === null) {
            self::load(collect([$course]));
        }
        return !empty($course->fixedWeekdayHistory);
    }

    /** A single-course extension (e.g. a change in purchased count) has no attendance preload. */
    public static function projectedForCourse(StudentClass $course, Collection $rows, array $pending, Carbon $now): int
    {
        if ($course->isPartOfPackage() || !self::hasEdits($course)) {
            return 0;
        }
        $id = (int) $course->ID;
        return self::elapsedProjectionCounts(collect([$course]), [$id => $rows], [$id => $pending], $now)[$id] ?? 0;
    }

    /**
     * A projected past lesson can still be marked. Keep its place when attendance
     * fills the tail. Rows and dated reservations already hold their own places.
     *
     * @param Collection<int, StudentClass> $courses Already authorized, with history loaded.
     * @param array<int, iterable> $sessionsByCourse Includes cancelled and moved lessons.
     * @param array<int, array> $pendingByCourse Dated calendar bookings awaiting repair.
     * @return array<int, int>
     */
    public static function elapsedProjectionCounts(Collection $courses, array $sessionsByCourse, array $pendingByCourse, Carbon $now): array
    {
        $edited = $courses->filter(fn (StudentClass $course) => !empty($course->fixedWeekdayHistory)
            && $course->ScheduleMode === 'count' && !$course->isPartOfPackage() && $course->StartDate);
        if ($edited->isEmpty()) {
            return [];
        }
        $today = $now->toDateString();
        $reader = app(\App\Services\SessionProjectionReadService::class);
        $reserved = [];
        [$leave, $scheduled] = TeacherClassCalendar::countProjectionMarkers($edited->pluck('ID')->all());
        $moved = ContractSessionSchedule::movedAwayDatesByClass($edited, $scheduled);
        foreach ($edited as $course) {
            $id = (int) $course->ID;
            $rows = $sessionsByCourse[$id] ?? [];
            $history = $course->fixedWeekdayHistory;
            $dates = ContractSessionSchedule::computeEffectiveSessionDates(
                Carbon::parse($course->StartDate)->toDateString(), (int) $course->SessionCount, array_keys(self::weekdaySlots($course)),
                $leave[$id] ?? [], $scheduled[$id] ?? [], ContractSessionSchedule::cancelledDateSet($rows),
                $moved[$id] ?? [], $history
            );
            // A lesson can end between the edit and the first attendance read. Use the same
            // end time as the projection and the same clock as the extension plan.
            $unmarked = array_fill_keys(array_filter($dates, static fn (string $date) => $date < $today
                || ($date === $today && ContractSessionSchedule::sessionEndedByEndTime(
                    $date, $reader->resolveSlotTimesForCourseDate($course, $date)['end'], $now
                ))), true);
            foreach ([$rows, $pendingByCourse[$id] ?? []] as $existing) {
                foreach ($existing as $row) {
                    unset($unmarked[substr((string) $row->SessionDate, 0, 10)]);
                }
            }
            $reserved[$id] = count($unmarked);
        }
        return $reserved;
    }

    /** Only a full rebuild replaces the old contract. A partial sync still needs the old weekdays. */
    public static function resetAfterRebuild(StudentClass $course): void
    {
        if (Schema::hasTable(self::TABLE)) {
            DB::table(self::TABLE)->where('student_class_id', $course->ID)->delete();
        }
        $course->fixedWeekdayHistory = [];
    }

    /** Called under the course row lock; returns true for an edit or retry that must retain past lessons. */
    public static function recordEdit(StudentClass $before, StudentClass $after, string $today, \Closure $priorPackageDays): bool
    {
        $start = ContractSessionSchedule::normalizeDateString($before->StartDate);
        if (!$start || $start >= $today || $start !== ContractSessionSchedule::normalizeDateString($after->StartDate)
            || $after->scheduling_policy === ManualSessionBookingService::POLICY) {
            return false;
        }
        $old = self::weekdaySlots($before);
        $new = self::weekdaySlots($after);
        if (!Schema::hasTable(self::TABLE)) {
            if ($old !== $new) {
                throw new HttpResponseException(response()->json(['message' => '固定時段設定暫時無法儲存，請稍後再試。'], 503));
            }
            return false;
        }
        $query = DB::table(self::TABLE)->where('student_class_id', $before->ID);
        $stored = $query->value('periods');
        if ($old === $new) {
            return $stored !== null;
        }
        if ($old === [] && $stored === null && $before->isPartOfPackage() && $before->ScheduleMode === 'count'
            && $before->scheduling_policy !== ManualSessionBookingService::POLICY) {
            $reader = app(\App\Services\SessionProjectionReadService::class);
            foreach ($priorPackageDays() as $day) {
                $old[$day] = [$reader->defaultSlotTimes($before)];
            }
        }
        $history = $stored === null ? [] : json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        $history[$today] ??= $old;
        if ($history[$today] == $new) {
            unset($history[$today]);
        }
        $after->fixedWeekdayHistory = $history;
        if ($history === []) {
            $query->delete();
        } else {
            DB::table(self::TABLE)->updateOrInsert(['student_class_id' => $before->ID],
                ['periods' => json_encode($history, JSON_THROW_ON_ERROR)]);
        }
        return true;
    }

    /** @return array<int, list<array{start:string,end:string}>> Preserve slot order, including two lessons on one weekday. */
    private static function weekdaySlots(StudentClass $course): array
    {
        $days = [];
        foreach (['', '1', '2', '3', '4', '5', '6'] as $suffix) {
            $day = (int) $course->getAttribute('week' . $suffix);
            $start = substr(trim((string) $course->getAttribute('time' . $suffix)), 0, 5);
            if ($day < 1 || $day > 7 || $start === '') {
                continue;
            }
            $minutes = (int) ($course->getAttribute($suffix === '' ? 'SessionDuration' : 'duration' . $suffix) ?? $course->SessionDuration);
            $days[$day][] = ['start' => $start, 'end' => Carbon::parse($start)->addMinutes($minutes > 0 ? $minutes : 120)->format('H:i')];
        }
        ksort($days);
        return $days;
    }

    /** @return array<int, list<array{start:string,end:string}>>|null NULL means use the current schedule. */
    public static function beforeCutoff(array $history, string $date): ?array
    {
        $next = null;
        foreach ($history as $cutoff => $slots) {
            if ($date < $cutoff && ($next === null || $cutoff < $next)) {
                $next = $cutoff;
            }
        }
        return $next !== null ? $history[$next] : null;
    }
}
