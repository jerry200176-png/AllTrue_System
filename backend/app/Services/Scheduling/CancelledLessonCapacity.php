<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\PackageDeductionService;
use App\Services\SharedPackagePlanningService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/** Restoring an unmarked scheduled lesson reserves one place, just like a manual booking (#6686). */
final class CancelledLessonCapacity
{
    /**
     * First statement of a new-slot transaction. Applying Student scopes here would query
     * information_schema on a cold worker and open a snapshot before the lock wait.
     * Lock the id only. Caller still checks the scoped student, campus and course.
     */
    public static function lockStudentForWrite(int $studentId): void
    {
        DB::table('Student')->where('id', $studentId)->lockForUpdate()->value('id');
    }

    /** After the lesson and course locks, before the first snapshot read in the transaction. */
    public static function lockPlan(StudentClass $course): ?CoursePackage
    {
        if ((int) $course->PackageID <= 0) {
            return null;
        }
        $campus = Student::query()->whereKey($course->StudentID)->sharedLock()->value('CampusID');
        $plan = CoursePackage::query()->whereKey($course->PackageID)->lockForUpdate()->first();
        if (!$plan || !$plan->isOwnedBy((int) $course->StudentID, $campus === null ? null : (int) $campus)) {
            throw new HttpResponseException(response()->json([
                'code' => 'plan_not_owned',
                'message' => '課程和共用方案的歸屬需要核對，這次未變更。',
            ], 409));
        }

        return $plan;
    }

    /** Count before inserting. Once saved, a new group slot could look like an existing one. */
    public static function fitsAttendance(StudentClass $course, ?CoursePackage $plan, string $date, string $time): bool
    {
        return self::allows($course, new ClassSession(['SessionDate' => $date, 'StartTime' => $time]), $plan, true);
    }

    /** Check only newly taught lessons, after the ordinary subject and paid-balance checks. */
    public static function takeAttendance(StudentClass $course, ClassSession $session, bool $fits): void
    {
        if (!$session->wasRecentlyCreated) return;
        // The other subject may have paid for this group lesson already.
        $packageId = (int) $course->PackageID;
        if (!$fits && !($packageId > 0 && PackageDeductionService::isKnownLesson($packageId, (int) $session->getKey()))) {
            throw new HttpResponseException(response()->json([
                'code' => 'booking_quota_full',
                'message' => '堂數已排滿，請核對已排課程。若是原課換時間，請先調課再點名。',
            ], 409));
        }
        ReleasedClassSession::take($course, $session);
    }

    /** Both the recovery and status routes must check the final time, not just the original group slot. */
    public static function guard(StudentClass $course, ClassSession $lesson, ?CoursePackage $plan, bool $booking = false): void
    {
        if (!self::allows($course, $lesson, $plan, $booking)) {
            throw new HttpResponseException(response()->json([
                'code' => $booking ? 'booking_quota_full' : 'restore_quota_full',
                'message' => $booking ? '堂數已排滿，請先確認已排課程。若要換時間，請用調課。'
                    : '復原後會超過可排堂數，請先核對已排的課，再決定是否復原。',
            ], 409));
        }
    }

    private static function allows(StudentClass $course, ClassSession $lesson, ?CoursePackage $plan, bool $booking): bool
    {
        // Only scheduled rows enter here. Past unmarked lessons also reserve a place (#5243).
        if ($plan !== null) {
            $day = Carbon::parse($lesson->SessionDate)->toDateString();
            // Rejoining the other subject at a group time uses no additional place.
            return !app(SharedPackagePlanningService::class)
                ->overPlanIfAdded($plan, $day, (string) $lesson->StartTime);
        }
        if ((string) ($course->ScheduleMode ?? 'count') !== 'count' || (int) $course->SessionCount <= 0) {
            return true;
        }

        // Exclude this cancellation's own hold, never the lesson that replaced it.
        $others = ClassSession::query()->where('StudentClassID', $course->getKey())
            ->when($lesson->exists, static fn ($q) => $q->whereKeyNot($lesson->getKey()))->get();
        if ($booking) {
            // Manual bookings can fill a released slot. A vacancy must never count as a second credit.
            LessonNotHeld::flag($others);
            $others = $others->whereNull('releaseMark');
        }
        $room = ContractScheduleQuota::roomForNewLessons([$course], $others);

        return ($room[(int) $course->getKey()] ?? 0) > 0;
    }
}
