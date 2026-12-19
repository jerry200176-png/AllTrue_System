<?php

namespace App\Services;

use App\Models\CoursePackage;
use App\Models\StudentClass;
use Illuminate\Support\Collection;

/**
 * The one server definition of 「進行中」 vs 歷史 (in-app #427): student-classes rows carry it as
 * history_reason / is_active_course; the duplicate prompt and create guard call evaluate() on the same
 * inputs (selfHealedUsage + BillingPayableResolver). Display/guard only; never decides what is owed.
 */
final class StudentClassActivity
{
    /** Resolver verdicts that mean nothing is left to collect. */
    private const SETTLED = ['paid', 'free'];

    /** Closures that always file a course under history. */
    private const HISTORY_CLOSURES = ['settled', 'settled_pending', 'waived', 'completed', 'refunded'];

    /**
     * Count-mode self-heal: purchased − actually used. Null when the stored counters stand (monthly,
     * nothing purchased, or a partial-minutes balance where minutes are authoritative, #613 A1).
     *
     * @return array{used: int, remaining: int}|null
     */
    public static function selfHealedUsage(StudentClass $course, int $observedUsed, bool $hasPartialLedger = false): ?array
    {
        $purchased = (int) ($course->SessionCount ?? 0);
        if (($course->ScheduleMode ?? 'count') !== 'count' || $purchased <= 0 || self::minutesAreAuthoritative($course, $hasPartialLedger)) {
            return null;
        }
        $used = min($purchased, $observedUsed);

        return ['used' => $used, 'remaining' => max(0, $purchased - $used)];
    }

    /**
     * Why the course is history, or null when it belongs in the course list's active section.
     * A stopped course without a closure stays there as paused unless it is clearly finished.
     *
     * @param array{status?: ?string, source?: ?string, outstanding?: ?int, overpaid?: ?int, payable_total?: ?int, current_invoice_id?: ?int}|null $settlement
     */
    public static function historyReason(
        StudentClass $course,
        int $ownRemaining,
        ?array $settlement,
        bool $hasPartialLedger = false,
        bool $amendmentReviewClear = false,
    ): ?string {
        $reason = (string) ($course->closed_reason ?? '');
        $running = empty($course->Stop);
        $settlementStatus = $settlement['status'] ?? null;
        if (in_array($reason, self::HISTORY_CLOSURES, true)) {
            return $reason;
        }
        $hasAuthoritativeRemainingMinutes = (int) ($course->RemainingMinutes ?? 0) > 0
            && self::minutesAreAuthoritative($course, $hasPartialLedger);
        if ($reason !== '') {
            if ($running) {
                return $reason;
            }

            // Keep stopped amendments accessible in the working list while a balance or review remains.
            if ($reason === ContractAmendmentService::CLOSED_REASON && $amendmentReviewClear
                && ($course->ScheduleMode ?? 'count') === 'count' && (int) ($course->PackageID ?? 0) <= 0
                && $ownRemaining === 0 && !$hasAuthoritativeRemainingMinutes
                && ($settlement['outstanding'] ?? null) === 0 && ($settlement['overpaid'] ?? null) === 0
                // An invoice can be paid in full at the original terms after the amendment changed Charge.
                && ($settlementStatus === 'free' || ($settlementStatus === 'paid'
                    && ($settlement['source'] ?? null) === 'invoice' && ($settlement['current_invoice_id'] ?? null) !== null
                    && ($settlement['payable_total'] ?? null) === (int) ($course->Charge ?? 0)))
            ) {
                return $reason;
            }

            return null;
        }
        if (($course->ScheduleMode ?? 'count') !== 'count') {
            // #6456: a monthly pause stays in the list; a stop past its contract end still owed reads as ended unpaid.
            if ($running || StudentClass::isPausedMonthly($course)) {
                return null;
            }

            return in_array($settlementStatus, self::SETTLED, true) ? 'completed' : 'settled_pending';
        }
        if ($running && (int) ($course->PackageID ?? 0) > 0) {
            return null; // FR-001: a package member draws on the shared pool.
        }
        // An authoritative minutes balance (#613 A1) is entitlement left even when it rounds to 0 lessons.
        if ($hasAuthoritativeRemainingMinutes) {
            return null;
        }
        return in_array($settlementStatus, self::SETTLED, true) && $ownRemaining <= 0 ? 'completed' : null;
    }

    /**
     * Minutes outrank lesson counts after a partial deduction (#613 A1): when the ledger recorded one
     * (even if the balance sums to whole lessons), or when the balance is not a whole number of lessons.
     */
    private static function minutesAreAuthoritative(StudentClass $course, bool $hasPartialLedger): bool
    {
        $minutes = $course->RemainingMinutes;

        return $minutes !== null && ($hasPartialLedger || (int) $minutes % max(1, (int) ($course->SessionDuration ?: 60)) !== 0);
    }

    /** 進行中 = running and not history (what the duplicate prompt and guard count). */
    public static function isActive(StudentClass $course, ?string $historyReason): bool
    {
        return empty($course->Stop) && $historyReason === null;
    }

    /**
     * Batch verdict for courses outside the list endpoint, from the same inputs the list uses.
     *
     * @param Collection<int, StudentClass> $courses
     * @return array<int, array{history_reason: ?string, is_active_course: bool, remaining_sessions: int, sessions_used: int}>
     */
    public function evaluate(Collection $courses): array
    {
        return $this->activityAndSettlements($courses)[0];
    }

    /** null means the existing activity check does not consider this course complete. */
    public function completedPaymentBasis(StudentClass $course): ?string
    {
        $id = (int) $course->ID;
        [$activity, $settlements] = $this->activityAndSettlements(collect([$course]));
        if (($activity[$id]['history_reason'] ?? null) !== 'completed') {
            return null;
        }
        $status = $settlements[$id]['status'] ?? null;
        $source = $settlements[$id]['source'] ?? null;
        return match (true) {
            $status === 'free' && (int) $course->Charge <= 0 && (float) $course->Rate <= 0 => 'zero_fee',
            $status === 'paid' && $source === 'legacy_flag' => 'legacy_flag',
            $status === 'paid' && $source === 'invoice' => 'invoice',
            default => 'other',
        };
    }

    /** Keep the exact resolver snapshot used to decide activity private to this service. */
    private function activityAndSettlements(Collection $courses): array
    {
        $ids = $courses->map(fn (StudentClass $c) => (int) $c->ID)->filter()->values()->all();
        if ($ids === []) {
            return [[], []];
        }
        $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics($ids);
        $statuses = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds($ids, $courses->all());
        $packages = CoursePackage::query()->whereIn('id', $courses->pluck('PackageID')->filter()->unique()->values()->all())
            ->get()->keyBy('id');
        $planning = app(SharedPackagePlanningService::class)->summarizeMany($packages->values());

        $out = [];
        foreach ($courses as $course) {
            $id = (int) $course->ID;
            $partial = (bool) ($diagnostics[$id]['has_partial'] ?? false);
            $healed = self::selfHealedUsage($course, (int) ($diagnostics[$id]['observed_used'] ?? 0), $partial);
            $own = $healed['remaining'] ?? (int) ($course->RemainingSessions ?? 0);
            $reason = self::historyReason($course, $own, $statuses[$id] ?? null, $partial);
            $pkg = $packages->get((int) ($course->PackageID ?? 0));
            $out[$id] = [
                'history_reason' => $reason,
                'is_active_course' => self::isActive($course, $reason),
                // The number the course card shows: the shared pool for package members.
                'remaining_sessions' => $pkg !== null
                    ? (int) ($planning[(int) $pkg->id]['remaining_sessions'] ?? max(0, (int) $pkg->getAttribute('remaining_sessions')))
                    : $own,
                'sessions_used' => $healed['used'] ?? (int) ($course->UsedSessions ?? 0),
            ];
        }

        return [$out, $statuses];
    }
}
