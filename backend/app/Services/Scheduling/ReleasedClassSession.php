<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\ScheduleAuditLog;
use App\Models\StudentClass;
use App\Services\SharedPackagePlanningService;
use Illuminate\Support\Collection;

/**
 * #6686: a lesson a person cancelled is released: it goes back to the contract unplanned, and only a person books it again.
 * The cancellation's audit row carries the mark (`source`), next to LessonNotHeld's own; LessonNotHeld::flag() answers
 * "do not refill" for both, so every automatic planner reads one flag. Cancellations without a mark (all older ones, and
 * those the system makes) keep being refilled.
 * Whoever adds a lesson by hand calls take(), which writes on that same row which lesson took the place (`rebooked_by`).
 * Nothing is worked out afterwards from notes or from the order of events.
 */
final class ReleasedClassSession
{
    public const SOURCE = 'released';
    /** The place was taken for good: the lesson booked again went on leave (its make-up lesson has the place) or was not held (its own mark has it). */
    private const SPENT = 'released_spent';
    /** On the mark: the lesson that took the place. It holds only while that lesson is not cancelled. */
    public const REBOOKED_BY = 'rebooked_by';

    /**
     * Marks the cancellation that was just saved. A cancelled leave is not marked: its make-up lesson already took its place.
     * Nor is one that leaves nothing to refill (a duplicate, or one lesson too many): holding a lesson back for it would
     * plan one too few after a renewal. Nor is a lesson that took the place of a release: that release is open again.
     */
    public static function mark(StudentClass $course, ClassSession $session): void
    {
        $audit = ScheduleAuditLog::query()->where('session_id', $session->getKey())->where('action_type', 'update')->latest('id')->first();
        if ($audit === null || !$audit->recordsNamedCancellation() || data_get($audit->getAttribute('new_data'), 'source') !== null) {
            return;
        }
        $others = self::othersInGroupSlot($course, $session);
        $marks = self::marks(self::releasedRows($course));
        $own = self::replacedBy($marks, $session);
        if ($others !== [] || !$audit->recordsRestorableCancellation()) {
            self::settle($own, $others);
        }
        $rebooked = $own->isNotEmpty()
            || $marks->contains(static fn (ScheduleAuditLog $mark): bool => in_array(self::rebookedBy($mark), $others, true));
        if (!$rebooked && $audit->recordsRestorableCancellation() && self::wouldRefill($course)) {
            self::write([$audit], ['source' => self::SOURCE]);
        }
    }

    /** The lesson was just cancelled as not held, with a mark of its own: a release whose place it took is not open again beside it. */
    public static function replacementNotHeld(ClassSession $session): void
    {
        $course = StudentClass::query()->whereKey($session->StudentClassID)->firstOrFail();
        self::settle(self::replacedBy(self::marks(self::releasedRows($course)), $session), self::othersInGroupSlot($course, $session));
    }

    /**
     * Records that a lesson a person just added takes the place of the oldest open release of its contract or shared plan.
     * Call it in the transaction that adds the lesson. In a group plan one date and time is one lesson: joining one that
     * another subject already has takes no place, and a cancelled one is open only when no subject has it any more.
     * A lesson moved here ($movedFrom: as it was) is no new one. It can only take the place of the group slot it left empty,
     * which another subject had cancelled: that group lesson is the one here now.
     */
    public static function take(StudentClass $course, ClassSession $lesson, ?ClassSession $movedFrom = null): void
    {
        $group = self::isGroupMember($course);
        if (($movedFrom !== null && !$group) || self::othersInGroupSlot($course, $lesson) !== []) {
            return;
        }
        $oldest = self::releasedRows($course)->where('notHeld', true)->sortBy('releaseMark')
            ->filter(static fn (ClassSession $row): bool => $movedFrom === null || self::slot($row) === self::slot($movedFrom))
            ->groupBy(static fn (ClassSession $row): string => $group ? implode(' ', self::slot($row)) : (string) $row->getKey())
            ->first(static fn (Collection $rows): bool => self::othersInGroupSlot($course, $rows->firstOrFail()) === []);
        if ($oldest !== null) {
            self::write(self::marks($oldest), [self::REBOOKED_BY => (int) $lesson->getKey()]);
        }
    }

    /**
     * Whether a person still has a released lesson of this contract, or of its plan, to book. A contract that was reduced
     * since, so that its lessons (leave aside) fill it, has none; a plan's own budget is checked where the lesson is added.
     * Another subject's release does not count while its group slot still has a lesson, or got one back.
     */
    public static function awaitsBooking(StudentClass $course): bool
    {
        if (!self::releasedRows($course)->where('notHeld', true)->contains(static fn (ClassSession $row): bool =>
            (int) $row->StudentClassID === (int) $course->getKey() || self::othersInGroupSlot($course, $row) === [])) {
            return false;
        }

        return (int) $course->PackageID > 0 || (int) $course->SessionCount <= 0
            || ContractScheduleQuota::purchasedRows(ClassSession::query()->where('StudentClassID', $course->getKey())->get())->count() < (int) $course->SessionCount;
    }

    /** Whether another subject of the group plan has a lesson at this one's date and time too. */
    public static function sharesGroupSlot(StudentClass $course, ClassSession $lesson): bool
    {
        return self::othersInGroupSlot($course, $lesson) !== [];
    }

    private static function wouldRefill(StudentClass $course): bool
    {
        $pool = ContractSessionSchedule::sharedPoolUnplanned($course);
        if ($pool !== null) {
            return $pool > 0;
        }
        $rows = ClassSession::query()->where('StudentClassID', $course->getKey())->get();
        $room = ContractScheduleQuota::roomForNewLessons([$course], $rows)[(int) $course->getKey()] ?? null;

        return ($room ?? (int) $course->SessionCount - ContractScheduleQuota::purchasedRows($rows)->count()) > 0;
    }

    /** @return Collection<int, ClassSession> released lessons of the contract or plan; $notHeld is true on those still open */
    private static function releasedRows(StudentClass $course): Collection
    {
        return LessonNotHeld::cancelledRows(self::courseIds($course))
            ->filter(static fn (ClassSession $row): bool => $row->releaseMark !== null)->values();
    }

    /** @return list<int> the contract itself, or this student's courses in its plan */
    private static function courseIds(StudentClass $course): array
    {
        return (int) $course->PackageID > 0
            ? array_values(StudentClass::query()->where('PackageID', $course->PackageID)->where('StudentID', $course->StudentID)
                ->pluck('ID')->map(static fn ($id): int => (int) $id)->all())
            : [(int) $course->getKey()];
    }

    /** @return list<int> in a group plan: the other subjects' lessons at the same date and time, cancelled and leave rows aside */
    private static function othersInGroupSlot(StudentClass $course, ClassSession $lesson): array
    {
        if (!self::isGroupMember($course)) {
            return [];
        }
        [$date, $start] = self::slot($lesson);

        return array_values(ClassSession::query()->whereIn('StudentClassID', self::courseIds($course))->where('id', '<>', $lesson->getKey())
            ->where('SessionDate', $date)->where('StartTime', 'like', $start . '%')
            ->whereNotIn('Status', ContractScheduleQuota::excludedStatuses())
            ->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    private static function isGroupMember(StudentClass $course): bool
    {
        return (int) $course->PackageID > 0 && in_array((string) CoursePackage::query()->whereKey($course->PackageID)->value('class_type'),
            SharedPackagePlanningService::GROUP_CLASS_TYPES, true);
    }

    /** @return array{0: string, 1: string} the date and HH:MM, as LessonNotHeld::inPool() counts them */
    private static function slot(ClassSession $row): array
    {
        return [substr((string) $row->SessionDate, 0, 10), substr((string) $row->StartTime, 0, 5)];
    }

    /**
     * @param Collection<int, ScheduleAuditLog> $marks
     * @return Collection<int, ScheduleAuditLog> those whose place this lesson took
     */
    private static function replacedBy(Collection $marks, ClassSession $lesson): Collection
    {
        return $marks->filter(static fn (ScheduleAuditLog $mark): bool => self::rebookedBy($mark) === (int) $lesson->getKey());
    }

    /**
     * The lesson that took these places is gone, and they stay taken: by another subject's lesson in the same slot, or for good.
     *
     * @param Collection<int, ScheduleAuditLog> $marks
     * @param list<int> $others
     */
    private static function settle(Collection $marks, array $others): void
    {
        self::write($marks, $others !== [] ? [self::REBOOKED_BY => $others[0]] : ['source' => self::SPENT]);
    }

    private static function rebookedBy(ScheduleAuditLog $mark): int
    {
        return (int) data_get($mark->getAttribute('new_data'), self::REBOOKED_BY);
    }

    /**
     * @param Collection<int, ClassSession> $rows
     * @return Collection<int, ScheduleAuditLog>
     */
    private static function marks(Collection $rows): Collection
    {
        return ScheduleAuditLog::query()->whereIn('id', $rows->pluck('releaseMark')->all())->get()->toBase();
    }

    /**
     * @param iterable<ScheduleAuditLog> $marks
     * @param array<string, int|string> $values
     */
    private static function write(iterable $marks, array $values): void
    {
        foreach ($marks as $mark) {
            $mark->update(['new_data' => $values + (array) $mark->getAttribute('new_data')]);
        }
    }
}
