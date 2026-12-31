<?php

// ABOUTME: #6879 the one place that prices an hourly count contract on the hours of its own lessons (Founder 2026-12-30).
// ABOUTME: Reads the lessons, works out the exact-hours adjustment to Charge, and applies it only where no money is recorded.

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReport;
use App\Models\StudentClass;
use App\Services\ManualSessionBookingService;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\StudentClassPricingService;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fee = hourly rate x the summed hours of the contract's lessons, taught ones included. Cancelled and on-leave lessons
 * are not hours (ContractScheduleQuota); the lesson appended after a leave is. A lesson not scheduled yet counts at the
 * length it was sold at (TotalHours / SessionCount).
 *
 * Charge keeps everything else it already carries (G-009); a contract whose fee holds a discount or a hand-typed amount
 * is reported for review and not changed. This class only owns
 * StudentClass.actual_hours_adjustment: the signed amount inside Charge that turns Rate x TotalHours (whole hours) into
 * Rate x exact hours. settle() moves Charge by the change in that amount, so running it again changes nothing.
 */
final class HourlyContractHours
{
    /** Minutes between two times of one day; 0 when unreadable or not after the start. */
    public static function lessonMinutes(?string $start, ?string $end): int
    {
        $from = strtotime((string) $start);
        $to = strtotime((string) $end);

        return $from === false || $to === false ? 0 : max(0, intdiv($to - $from, 60));
    }

    /** Count mode, priced by the hour, on its own (no shared package), with automatic lessons and fixed-lesson debits. */
    public static function governs(StudentClass $course): bool
    {
        return (string) ($course->ScheduleMode ?? 'count') === 'count' && (string) $course->rate_unit === 'hour'
            && (float) $course->Rate > 0 && (int) $course->SessionCount > 0 && (int) $course->TotalHours > 0
            && !$course->isPartOfPackage()
            && (string) $course->scheduling_policy !== ManualSessionBookingService::POLICY
            && (string) $course->deduction_basis !== 'actual_duration';
    }

    /**
     * @param iterable<StudentClass> $courses
     * @return array<int, array{stored_hours:int, actual_minutes:int, adjustment:int, stored_adjustment:int, excluded_editor_delta:int, locked:bool, review:bool, differs:bool}>
     *         by contract id, governed contracts only. adjustment = what Charge should carry; locked = billed, paid or terminal
     *         (never changed here); review = a person must decide (never changed here either): more lessons than bought,
     *         a lesson without a readable length, a fee that is not rate x stored hours (discount, typed amount), or
     *         unscheduled lessons whose length is unknown. differs = the fee does not stand on the lessons' hours:
     *         what the lookup notes and the inventory lists.
     */
    public function forCourses(iterable $courses): array
    {
        $governed = [];
        foreach ($courses as $course) {
            if (self::governs($course)) {
                $governed[(int) $course->getKey()] = $course;
            }
        }
        if ($governed === []) {
            return [];
        }
        $ids = array_keys($governed);
        $lessons = DB::table('ClassSession')->whereIn('StudentClassID', $ids)
            ->get(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'session_charge'])
            ->groupBy('StudentClassID');
        // Money evidence as #5379 reads it: any bill naming the contract (void history included) and any payment report.
        $billed = array_flip(array_merge(
            Invoice::query()->whereIn('StudentClassID', $ids)->pluck('StudentClassID')->all(),
            InvoiceItem::query()->whereIn('StudentClassID', $ids)->pluck('StudentClassID')->all(),
            PaymentReport::query()->whereIn('StudentClassID', $ids)->pluck('StudentClassID')->all(),
        ));

        $states = [];
        foreach ($governed as $id => $course) {
            $states[$id] = $this->state($course, $lessons->get($id, collect())->all(), isset($billed[$id]));
        }

        return $states;
    }

    /** Apply the adjustment under the contract's lock. Null = not an hourly count contract; locked/review = left as is. */
    public function settle(int $courseId): ?array
    {
        return DB::transaction(function () use ($courseId): ?array {
            $course = StudentClass::query()->where('ID', $courseId)->lockForUpdate()->first();
            // Left hourly pricing: chargeAfterChange() already took the adjustment out of the fee; forget it here.
            if ($course instanceof StudentClass && (string) $course->rate_unit !== 'hour'
                && $course->actual_hours_adjustment !== null && !$course->isTerminalMoneyClosure()) {
                $course->forceFill(['actual_hours_adjustment' => null])->save();
            }
            $state = $course instanceof StudentClass ? ($this->forCourses([$course])[$courseId] ?? null) : null;
            if ($state === null || $state['locked'] || $state['review']
                || ($state['adjustment'] === $state['stored_adjustment'] && $state['adjustment'] === (int) $course->actual_hours_adjustment)) {
                return $state;
            }
            $course->forceFill([
                'Charge' => max(0, (int) $course->Charge + $state['adjustment'] - $state['stored_adjustment']),
                'actual_hours_adjustment' => $state['adjustment'],
            ])->save();

            return $state;
        });
    }

    /** Length in minutes of a lesson in the contract's weekly slots (SessionDuration where a slot has none of its own); 0 = unknown. */
    private static function plannedLessonMinutes(StudentClass $course): float
    {
        $default = (int) $course->SessionDuration;
        $lengths = (int) $course->week > 0 ? [$default] : [];
        foreach (range(1, 6) as $n) {
            if ((int) $course->{"week{$n}"} > 0) {
                $lengths[] = (int) $course->{"duration{$n}"} >= 30 ? (int) $course->{"duration{$n}"} : $default;
            }
        }

        // Slots of different lengths: which of them the missing lessons fall on is not known here.
        return $lengths === [] ? (float) $default : (count(array_unique($lengths)) === 1 ? (float) $lengths[0] : 0.0);
    }

    /** An uneven timetable may still price every lesson. Never infer this from a stale TotalHours or a prorated slip. */
    public function matchesLessonHours(StudentClass $course, int $amount): bool
    {
        if ($amount !== $course->currentContractCharge()) {
            return false;
        }
        $state = $this->forCourses([$course])[$course->ID] ?? null;

        return $state !== null && !$state['review'] && !$state['differs'];
    }

    /** The lesson editor's per-lesson difference, on the contract it has locked: fee movements stay in Billing (FIT-18). */
    public static function moveFee(StudentClass $locked, int $delta): void
    {
        $locked->forceFill(['Charge' => max(0, (int) ($locked->Charge ?? 0) + $delta)])->save();
    }

    /** settle(), then reload the caller's model so the response it builds carries the fee as stored. */
    public function settleAndRefresh(StudentClass $course): void
    {
        if ($this->settle((int) $course->getKey()) !== null) {
            $course->refresh();
        }
    }

    /**
     * @param list<object> $lessons all rows, including excluded lessons with a recorded fee
     * @return array{stored_hours:int, actual_minutes:int, adjustment:int, stored_adjustment:int, excluded_editor_delta:int, locked:bool, review:bool, differs:bool}
     */
    private function state(StudentClass $course, array $lessons, bool $billed): array
    {
        $rate = (float) $course->Rate;
        $bought = (int) $course->SessionCount;
        $minutes = 0.0;  // lessons priced by the rate alone
        $all = 0.0;      // every lesson, for the report
        $typedStandard = 0; // standard price of lessons carrying a fee that is not rate x their length (typed by hand, or an older rate)
        $alreadyInCharge = 0; // per-lesson differences the lesson editor has already put into Charge
        $unreadable = false;
        $typed = false;
        $counted = 0;
        $excludedDelta = 0;
        $skip = [...ContractScheduleQuota::excludedStatuses(), SessionStatus::VOIDED];
        foreach ($lessons as $lesson) {
            $excluded = in_array(strtolower(trim((string) $lesson->Status)), $skip, true);
            $length = self::lessonMinutes($lesson->StartTime, $lesson->EndTime);
            if (!$excluded) {
                ++$counted;
                $unreadable = $unreadable || $length <= 0;
                $all += $length;
            }
            if ($lesson->session_charge === null) {
                if (!$excluded) {
                    $minutes += $length;
                }
                continue;
            }
            $standard = StudentClassPricingService::hourlyLessonCharge($rate,
                $course->resolveSessionDurationForWeekday((int) Carbon::parse((string) $lesson->SessionDate)->isoWeekday()));
            $automatic = $length > 0 && (int) $lesson->session_charge === StudentClassPricingService::hourlyLessonCharge($rate, $length);
            if ($excluded) {
                // Leave/cancellation removes the hours, but the editor's automatic delta may still be in Charge.
                if ($automatic) {
                    $excludedDelta += (int) $lesson->session_charge - $standard;
                }
            } elseif ($automatic) {
                $minutes += $length;
                $alreadyInCharge += (int) $lesson->session_charge - $standard;
            } else {
                $typedStandard += $standard;
                $typed = true;
            }
        }
        // A lesson not scheduled yet counts at the contract's own lesson length, not at the rounded hours / lessons
        // (3 x 90 minutes is stored as 5 hours = 100 minutes each). Where that length does not reproduce the stored
        // hours, what was sold is unknown: a person decides.
        $missing = max(0, $bought - $counted);
        $length = self::plannedLessonMinutes($course);
        $knownLength = $missing === 0 || ($length > 0 && (int) round($length * $bought / 60) === (int) $course->TotalHours);
        $unscheduled = $missing * ($knownLength ? $length : (int) $course->TotalHours * 60 / $bought);
        $exact = (int) round($rate * ($minutes + $unscheduled) / 60);
        $soldAt = (int) round($rate * (int) $course->TotalHours);
        $stored = (int) $course->actual_hours_adjustment;
        $charge = (int) $course->Charge;
        // Only offset a removed lesson's automatic fee movement if the stored total still contains it.
        // The offset then lives in actual_hours_adjustment, so another settlement will not refund it twice.
        $pairedDelta = $charge - $stored === $soldAt + $alreadyInCharge + $excludedDelta ? $excludedDelta : 0;
        $alreadyInCharge += $pairedDelta;
        // Only a fee that is exactly rate x stored hours (plus what this class and the lesson editor put in) is moved.
        // A discount, a hand-typed total or a hand-typed lesson fee cannot be told from old wrong data: a person decides.
        $adjustment = $exact - ($soldAt - $typedStandard) - $alreadyInCharge;
        // How much of the adjustment Charge already holds, whatever the column says:
        //  - what the column says (settled before);
        //  - none: a whole-fee rewrite (chargeAfterChange: new rate or lesson count) restarted it from rate x stored hours;
        //  - all of it: the fee was created exact while TotalHours was rounded (enrollment: 3 x 2.5 h = 6,188, 8 h stored).
        $inCharge = match (true) {
            $charge - $stored === $soldAt + $alreadyInCharge => $stored,
            $charge === $soldAt + $alreadyInCharge => 0,
            $charge === $soldAt + $alreadyInCharge + $adjustment => $adjustment,
            default => null,
        };
        $explained = !$typed && $inCharge !== null;
        $stored = $inCharge ?? $stored;

        return [
            'stored_hours' => (int) $course->TotalHours,
            'actual_minutes' => (int) round($all + $unscheduled),
            'adjustment' => $adjustment,
            'stored_adjustment' => $stored,
            'excluded_editor_delta' => $pairedDelta,
            'locked' => $course->isTerminalMoneyClosure() || $billed
                || (int) $course->Paid === 1 || (int) $course->Pay > 0 || trim((string) $course->PayDate) !== '',
            'review' => $review = $unreadable || $counted > $bought || !$explained || !$knownLength,
            'differs' => $adjustment !== $stored
                || ($review && (int) round($all + $unscheduled) !== (int) $course->TotalHours * 60),
        ];
    }
}
