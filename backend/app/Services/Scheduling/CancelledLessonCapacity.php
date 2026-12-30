<?php

namespace App\Services\Scheduling;

use App\Models\{ClassSession, CoursePackage, Student, StudentClass, StudentSignIn};
use App\Services\{PackageDeductionService, SessionDeductionService, SharedPackagePlanningService, TeacherClassCalendar};
use App\Support\SessionStatus;
use Illuminate\Support\Facades\DB;

/** Restoring an unmarked scheduled lesson reserves one place, just like a manual booking (#6686). */
final class CancelledLessonCapacity
{
    /** After the lesson and course locks, before the first snapshot read in the transaction. */
    public static function lockPlan(StudentClass $course, bool $forRelease = false): ?CoursePackage
    {
        if ((int) $course->PackageID <= 0) return null;
        $campus = Student::query()->whereKey($course->StudentID)->sharedLock()->value('CampusID');
        $plan = $campus === null ? null : CoursePackage::query()->whereKey($course->PackageID)
            ->where('student_id', $course->StudentID)->where('campus_id', $campus)->lockForUpdate()->first();
        if (!$plan && !$forRelease) abort(response()->json(['code' => 'plan_not_owned', 'message' => '課程和共用方案的歸屬需要核對，這次未變更。'], 409));
        return $plan;
    }

    /** Count before inserting. Once saved, a new group slot could look like an existing one. */
    public static function fitsAttendance(StudentClass $course, ?CoursePackage $plan, string $date, string $time, string $end): bool
    {
        return self::allows($course, new ClassSession(['SessionDate' => $date, 'StartTime' => $time, 'EndTime' => $end]), $plan);
    }

    /** Check only newly taught lessons, after the ordinary subject and paid-balance checks. */
    public static function takeAttendance(StudentClass $course, ClassSession $session, bool $fits): void
    {
        if (!$session->wasRecentlyCreated) return;
        // The other subject may have paid for this group lesson already.
        if (!$fits && !((int) $course->PackageID > 0 && PackageDeductionService::isKnownLesson((int) $course->PackageID, (int) $session->getKey()))) {
            // A full timetable alone cannot block a taught lesson. Protect places released or restored by staff.
            if (!ContractSessionSchedule::sessionEndedByEndTime(substr((string) $session->SessionDate, 0, 10), (string) $session->EndTime)
                || ReleasedClassSession::hasProtectedPlace($course)) self::full(true);
        }
        ReleasedClassSession::take($course, $session);
    }

    public static function guard(StudentClass $course, ClassSession $lesson, ?CoursePackage $plan, bool $booking = false): void
    {
        if (!self::allows($course, $lesson, $plan, restoring: !$booking)) self::full($booking);
        if ($booking) return;
        LessonNotHeld::flag([$lesson]);
        if (!$lesson->notHeld) ReleasedClassSession::take($course, $lesson);
        elseif ($lesson->releaseMark !== null && $lesson->isDirty(['SessionDate', 'StartTime'])) {
            // Only a sibling's release at the original group slot can follow the moved lesson.
            ReleasedClassSession::take($course, $lesson, (clone $lesson)->setRawAttributes($lesson->getRawOriginal()));
        }
    }

    private static function full(bool $booking): never
    {
        abort(response()->json($booking
            ? ['code' => 'booking_quota_full', 'message' => '堂數已排滿，請先核對課表。若要換時間，請用調課。']
            : ['code' => 'restore_quota_full', 'message' => '復原後會超過可排堂數，請先核對已排的課，再決定是否復原。'], 409));
    }

    private static function allows(StudentClass $course, ClassSession $lesson, ?CoursePackage $plan, bool $restoring = false): bool
    {
        if ($plan !== null) {
            $slot = ReleasedClassSession::slot($lesson);
            return !app(SharedPackagePlanningService::class)->overPlanIfAdded($plan, ...$slot)
                || ($restoring && in_array($plan->class_type, SharedPackagePlanningService::GROUP_CLASS_TYPES, true)
                    && PackageDeductionService::slotNet((int) $plan->id, $slot, $lesson->id) < 0);
        }
        if (($course->ScheduleMode ?? 'count') !== 'count' || (int) $course->SessionCount <= 0) return true;

        // Booking and restoring may spend a manual release. Never spend a not-held reservation.
        $others = ClassSession::query()->where('StudentClassID', $course->getKey())
            ->when($lesson->exists, static fn ($q) => $q->whereKeyNot($lesson->getKey()))->get();
        LessonNotHeld::flag($others);
        $others = $others->whereNull('releaseMark');
        $id = (int) $course->getKey();
        // The calendar writes the makeup before materializing its lesson, in this same transaction.
        $lessonIds = $others->whereIn('Status', SessionStatus::PLANNED_STATUSES)->pluck('id')->push($lesson->getKey())->filter()->all();
        $extras = TeacherClassCalendar::reservationMakeupSlots($id, (int) $course->StudentID, $lessonIds);
        $actual = SessionDeductionService::isActualDurationActive($course) && $course->resolvedStandardLessonMinutes() !== null;
        if (!$actual && $extras->isEmpty()) return (ContractScheduleQuota::roomForNewLessons([$course], $others)[$id] ?? 0) > 0;

        $unit = SessionDeductionService::billingStandardMinutes($course);
        $reserved = static function (ClassSession $row) use ($actual, $extras, $unit): int {
            $slot = substr((string) $row->SessionDate, 0, 10).'|'.substr((string) $row->StartTime, 0, 5);
            if (!$row->StartTime || !$row->EndTime) return $unit;
            $cancelledSlot = $row->getKey().'|'.$slot.'|'.substr($row->EndTime, 0, 5);
            if (!$actual && !$extras->has($slot) && !$extras->has($cancelledSlot)) return $unit;
            return SessionDeductionService::durationMinutes($row->StartTime, $row->EndTime) ?: $unit;
        };
        $split = ContractScheduleQuota::split($others);
        $holds = $others->where('notHeld', true);
        $held = $actual ? $holds->sum($reserved) : $holds->count() * $unit;
        $booked = $split['unrecorded']->sum($reserved) + $reserved($lesson);

        // Charge each debit once. Unmatched attendance evidence still reserves its full lesson.
        $usage = ContractScheduleQuota::usage([$id])[$id] ?? null;
        if ($usage === null) return false;
        $debits = DB::table('session_deduction_ledger')->where('student_class_id', $id)
            ->whereIn('source', SessionDeductionService::USAGE_LEDGER_SOURCES)->sharedLock()
            ->selectRaw("COALESCE(class_session_id, 0) AS lesson, SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE -1 END) AS net")
            ->groupBy('lesson')->having('net', '>', 0)->pluck('net', 'lesson');
        $unpaid = $split['recorded']->whereNotIn('id', $debits->keys());
        $loose = max(0, $usage['loose'] - ($debits[0] ?? 0)); // Unlinked debits already contribute their ledger minutes.
        $pending = $unpaid->whereIn('Status', [SessionStatus::LEAVE_REQUESTED, SessionStatus::RESCHEDULED]);
        $signed = StudentSignIn::whereIn('ClassSessionID', $pending->pluck('id'))->active()->where('SessionDeducted', true);
        if ($pending->isNotEmpty()) $pending = $pending->whereNotIn('id', $signed->pluck('ClassSessionID'));
        $used = max(0, SessionDeductionService::currentUsedMinutes($id, $unit));
        $unbilled = ($unpaid->count() - $pending->count() + $loose) * $unit;

        return $used + $unbilled + $held + $booked + $pending->sum($reserved) <= (int) $course->SessionCount * $unit;
    }
}
