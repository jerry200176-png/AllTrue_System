<?php

namespace App\Services\Scheduling;

use App\Models\{ClassSession, CoursePackage, ScheduleAuditLog, StudentClass};
use App\Services\SharedPackagePlanningService;
use App\Support\SessionStatus;
use Illuminate\Support\Collection;

/** A manual cancellation stays unplanned until a person books its place. LessonNotHeld::flag resolves the latest mark. */
final class ReleasedClassSession
{
    public const SOURCE = 'released';
    public const REBOOKED_BY = 'rebooked_by';
    private const SPENT = 'released_spent';

    public static function mark(StudentClass $course, ClassSession $session, ?int $makeupId = null): void
    {
        // An orphaned lesson can still be cancelled locally. It cannot release a place in a foreign pool.
        if ((int) $course->PackageID > 0 && !CancelledLessonCapacity::lockPlan($course, forRelease: true)) return;
        $audit = ScheduleAuditLog::query()->where('session_id', $session->getKey())
            ->where('action_type', 'update')->latest('id')->first();
        if (!$audit?->recordsNamedCancellation() || data_get($audit->new_data, 'source') !== null) return;
        $makeupId ??= self::restoredMakeupId($audit);
        if ($makeupId !== null) self::write([$audit], ['cancelled_makeup_id' => $makeupId]);
        $restorable = $audit->recordsRestorableCancellation();
        if (!self::settleReplacement($course, $session, $restorable) && $restorable && self::wouldRefill($course)) {
            self::write([$audit], ['source' => self::SOURCE]);
        }
    }

    /** Only carry the preceding cancellation's link for the same lesson and slot. The calendar rechecks the schedule owner and times. */
    private static function restoredMakeupId(ScheduleAuditLog $audit): ?int
    {
        $prior = ScheduleAuditLog::query()->where('session_id', $audit->session_id)->where('action_type', 'update')
            ->where('id', '<', $audit->getKey())->where('old_data->Status', '!=', 'cancelled')
            ->where('new_data->Status', 'cancelled')->latest('id')->first();
        $id = $prior?->new_data['cancelled_makeup_id'] ?? null;
        if (!$id) return null;
        // PATCH may send HH:MM while the database returns HH:MM:SS.
        $slot = static fn (?array $row): array => [
            $row['StudentClassID'] ?? null, $row['SessionDate'] ?? null,
            ContractSlotParser::normalizeHm((string) ($row['StartTime'] ?? '')),
            ContractSlotParser::normalizeHm((string) ($row['EndTime'] ?? '')),
        ];
        $original = $slot($prior->new_data);
        if (in_array(null, $original, true)) return null;
        return $original === $slot($audit->old_data) && $original === $slot($audit->new_data) ? (int) $id : null;
    }

    public static function replacementNotHeld(ClassSession $session): void
    {
        self::settleReplacement(StudentClass::findOrFail($session->StudentClassID), $session, false);
    }

    /** A cancelled replacement reopens its original release unless another subject, a make-up or a not-held mark takes it. */
    private static function settleReplacement(StudentClass $course, ClassSession $session, bool $restorable): bool
    {
        $members = self::courseIds($course);
        $group = self::isGroupMember($course);
        $others = $group ? self::otherLessons($members, $session) : [];
        $released = self::releasedRows($members);
        $marks = self::marks($released);
        $holder = static fn (ScheduleAuditLog $mark): int => (int) data_get($mark->new_data, self::REBOOKED_BY);
        $own = $marks->filter(static fn (ScheduleAuditLog $mark): bool => $holder($mark) === (int) $session->getKey());
        if ($own->isNotEmpty()) {
            if ($others !== [] || !$restorable) {
                self::write($own, $others !== [] ? [self::REBOOKED_BY => $others[0]] : ['source' => self::SPENT]);
                return true;
            }
            // A restored sibling takes the original slot. Preserve the vacancy on this cancellation instead.
            return !$group || $released->whereIn('releaseMark', $own->pluck('id'))
                ->contains(static fn (ClassSession $original): bool => self::otherLessons($members, $original) === []);
        }
        return $marks->contains(static fn (ScheduleAuditLog $mark): bool => in_array($holder($mark), $others, true));
    }

    /** Book the oldest open release. A moved group lesson may claim only the slot it left empty. */
    public static function take(StudentClass $course, ClassSession $lesson, ?ClassSession $movedFrom = null): void
    {
        $group = self::isGroupMember($course);
        $members = self::courseIds($course);
        if ($group ? self::otherLessons($members, $lesson) !== [] : $movedFrom !== null) return;
        $origin = $movedFrom !== null ? self::slot($movedFrom) : null;
        $open = self::releasedRows($members)->where('notHeld', true);
        // inPool() already covers a matching slot, whether the lesson is restored or newly booked.
        if ($group && $open->contains(static fn (ClassSession $row): bool => self::slot($row) === self::slot($lesson))) return;
        $oldest = $open->sortBy('releaseMark')
            ->filter(static fn (ClassSession $row): bool => $origin === null
                || (self::slot($row) === $origin && (int) $row->getKey() !== (int) $lesson->getKey()))
            ->groupBy(static fn (ClassSession $row): string => $group ? implode(' ', self::slot($row)) : (string) $row->getKey())
            ->first(static fn (Collection $rows): bool => !$group || self::otherLessons($members, $rows->firstOrFail()) === []);
        if ($oldest) self::write(self::marks($oldest), [self::REBOOKED_BY => (int) $lesson->getKey()]);
    }

    /** Restore can change a released row back to scheduled before a waiting attendance writer runs. */
    public static function hasProtectedPlace(StudentClass $course): bool
    {
        $lessons = ClassSession::query()->whereIn('StudentClassID', self::courseIds($course))
            ->whereIn('Status', [SessionStatus::CANCELLED, SessionStatus::SCHEDULED, 'rescheduled', SessionStatus::LEAVE_REQUESTED])->select('id');

        return ScheduleAuditLog::query()->whereIn('session_id', $lessons)->where('action_type', 'update')
            ->whereIn('new_data->source', [self::SOURCE, self::SPENT, LessonNotHeld::SOURCE])->exists();
    }

    public static function awaitsBooking(StudentClass $course): bool
    {
        $members = self::courseIds($course);
        $open = self::releasedRows($members)->where('notHeld', true);
        if ($open->isEmpty()) return false;
        if (self::isGroupMember($course)) {
            return $open->contains(static fn (ClassSession $row): bool =>
                (int) $row->StudentClassID === (int) $course->getKey() || self::otherLessons($members, $row) === []);
        }
        return (int) $course->PackageID > 0 || (int) $course->SessionCount <= 0
            || ContractScheduleQuota::purchasedRows(ClassSession::where('StudentClassID', $course->getKey())->get())->count() < (int) $course->SessionCount;
    }

    public static function sharesGroupSlot(StudentClass $course, ClassSession $lesson): bool
    {
        return self::isGroupMember($course) && self::otherLessons(self::courseIds($course), $lesson) !== [];
    }

    private static function wouldRefill(StudentClass $course): bool
    {
        $pool = ContractSessionSchedule::sharedPoolUnplanned($course);
        if ($pool !== null) return $pool > 0;
        $rows = ClassSession::query()->where('StudentClassID', $course->getKey())->get();
        $room = ContractScheduleQuota::roomForNewLessons([$course], $rows)[(int) $course->getKey()] ?? null;

        return ($room ?? (int) $course->SessionCount - ContractScheduleQuota::purchasedRows($rows)->count()) > 0;
    }

    /** @param list<int> $members */
    private static function releasedRows(array $members): Collection
    {
        return LessonNotHeld::cancelledRows($members)->whereNotNull('releaseMark');
    }

    /** Include stopped subjects, but only those of this student in this plan. */
    private static function courseIds(StudentClass $course): array
    {
        if ((int) $course->PackageID <= 0) return [(int) $course->getKey()];
        return StudentClass::query()->where('PackageID', $course->PackageID)->where('StudentID', $course->StudentID)
            ->pluck('ID')->map(static fn ($id): int => (int) $id)->all();
    }

    private static function isGroupMember(StudentClass $course): bool
    {
        return (int) $course->PackageID > 0 && in_array((string) CoursePackage::query()->whereKey($course->PackageID)
            ->value('class_type'), SharedPackagePlanningService::GROUP_CLASS_TYPES, true);
    }

    /** The oldest active sibling succeeds a cancelled replacement. */
    private static function otherLessons(array $members, ClassSession $lesson): array
    {
        [$date, $start] = self::slot($lesson);
        return ClassSession::query()->whereIn('StudentClassID', $members)->where('id', '<>', $lesson->getKey())
            ->where('SessionDate', $date)->where('StartTime', 'like', $start . '%')
            ->whereNotIn('Status', ContractScheduleQuota::excludedStatuses())
            ->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private static function slot(ClassSession $row): array
    {
        return [substr((string) $row->SessionDate, 0, 10), substr((string) $row->StartTime, 0, 5)];
    }

    private static function marks(Collection $rows): Collection
    {
        return ScheduleAuditLog::query()->whereKey($rows->pluck('releaseMark')->all())->get();
    }

    private static function write(iterable $marks, array $values): void
    {
        foreach ($marks as $mark) $mark->update(['new_data' => $values + (array) $mark->new_data]);
    }
}
