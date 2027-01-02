<?php

namespace App\Services\Billing;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\StudentClassPricingService;
use App\Support\SessionStatus;
use Carbon\Carbon;

/** Called under both row locks, before a move loses the duration that explains the old fee. */
final class HourlyReschedule
{
    public static function prepare(StudentClass $course, ClassSession $session, string $date, string $start, string $end): bool
    {
        if (!HourlyContractHours::governs($course)) {
            return true;
        }
        $minutes = HourlyContractHours::lessonMinutes($start, $end);
        $status = strtolower(trim((string) $session->Status));
        if ($minutes === 0 || in_array($status, [...ContractScheduleQuota::excludedStatuses(), SessionStatus::VOIDED], true)) {
            return false;
        }

        $before = app(HourlyContractHours::class)->forCourses([$course])[$course->getKey()] ?? null;
        if (!$before || $before['locked'] || $before['review']) {
            return false;
        }
        // This includes exact fees at enrollment, even if the whole-hour column was rounded
        // and the adjustment has not been persisted yet. Leave Charge to the final settlement.
        $held = $before['stored_adjustment'];
        if ($session->session_charge !== null) {
            // The pre-move check established an automatic editor fee. Its delta is relative
            // to the weekday's lesson length, which can also change on a move.
            $rate = (float) $course->Rate;
            $standard = static fn (string $day): int => StudentClassPricingService::hourlyLessonCharge(
                $rate, $course->resolveSessionDurationForWeekday(Carbon::parse($day)->isoWeekday())
            );
            $newFee = StudentClassPricingService::hourlyLessonCharge($rate, $minutes);
            $held += ((int) $session->session_charge - $standard((string) $session->SessionDate)) - ($newFee - $standard($date));
            $session->session_charge = $newFee;
        }
        if ((int) $course->actual_hours_adjustment !== $held) {
            $course->forceFill(['actual_hours_adjustment' => $held])->save();
        }

        return true;
    }
}
