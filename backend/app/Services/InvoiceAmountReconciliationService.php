<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\StudentClass;

/**
 * Read-only invoice amount projection used by every billing surface.
 *
 * Persisted TotalAmount remains the audit value. For an unpaid legacy
 * monthly invoice with no applied payment, the canonical display amount is
 * calculated from the invoice's own billing period and billable sessions.
 * Paid or partially-paid invoices keep their persisted amount until an
 * explicitly approved accounting repair is performed.
 */
class InvoiceAmountReconciliationService
{
    public function __construct(private MonthlyBillingService $monthlyBilling)
    {
    }

    public static function isCalendarBillingMonth(?string $period): bool
    {
        return $period !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1;
    }

    /** Batch the session lookups for a many-invoice response; always pair with forgetPreloadedSessions(). */
    public function preloadSessions(array $courseIds): MonthlyBillingService
    {
        $this->monthlyBilling->preloadSessions($courseIds);
        return $this->monthlyBilling;
    }

    public function forgetPreloadedSessions(): void
    {
        $this->monthlyBilling->forgetPreloadedSessions();
    }

    /**
     * @return array{
     *   total_amount:int,
     *   stored_total_amount:int,
     *   computed_total_amount:int|null,
     *   amount_source:string,
     *   amount_discrepancy:bool,
     *   repriceable:bool,
     *   period_sessions:int|null,
     *   period_start:string|null,
     *   period_end:string|null,
     *   billing_period:string|null,
     *   net_applied:int,
     *   voided_amount:int,
     *   applied_amount:int,
     *   overpaid_amount:int,
     *   outstanding_amount:int,
     *   is_estimate:bool
     * }
     */
    public function resolve(Invoice $invoice, ?StudentClass $course = null): array
    {
        $course ??= $invoice->relationLoaded('studentClass')
            ? $invoice->getRelationValue('studentClass')
            : StudentClass::query()->where('ID', (int) $invoice->getAttribute('StudentClassID'))->first();

        $storedTotalAmount = max(0, (int) ($invoice->getAttribute('TotalAmount') ?? 0));
        $payments = $invoice->relationLoaded('payments')
            ? $invoice->getRelationValue('payments')
            : $invoice->payments()->get(['Amount', 'Method']);
        $positiveTotal = (int) $payments
            ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) > 0 && (string) ($payment->Method ?? '') !== 'void')
            ->sum(fn ($payment) => (int) ($payment->Amount ?? 0));
        // Reversals come as a negative row OR a positive Method=void row: abs each one, never net them first.
        $voidedTotal = (int) $payments
            ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) < 0 || (string) ($payment->Method ?? '') === 'void')
            ->sum(fn ($payment) => abs((int) ($payment->Amount ?? 0)));
        $netApplied = max(0, $positiveTotal - $voidedTotal);

        $totalAmount = $storedTotalAmount;
        $computedTotalAmount = null;
        $amountSource = 'invoice_total';
        $amountDiscrepancy = false;
        // Whether this invoice follows the held-session pricing policy at all
        // (unpaid, nothing applied, single-month date course priced per lesson).
        // When false its stored amount is fixed (paid, partly paid, void,
        // cross-month cycle, or no lesson price to compute from).
        $repriceable = false;
        $periodSessions = null;
        $periodStart = null;
        $periodEnd = null;
        $billingPeriod = (string) ($invoice->getAttribute('billing_period')
            ?: substr((string) ($invoice->getAttribute('IssueDate') ?? ''), 0, 7));
        // An invalid legacy month must keep the invoice total. Carbon would
        // otherwise roll it into a different month and price unrelated lessons.
        $hasBillingMonth = self::isCalendarBillingMonth($billingPeriod);
        $items = $course && (string) $course->ScheduleMode === 'date'
            ? ($invoice->relationLoaded('items') ? $invoice->getRelationValue('items') : $invoice->items()->get())
            : collect();
        // An explicit service cycle spanning calendar months cannot be priced
        // from only the billing_period's calendar month. Retain its agreed
        // invoice amount until a reviewed accounting correction is requested.
        $hasCrossMonthServiceRange = $items->contains(fn ($item) => $item->PeriodStart && $item->PeriodEnd
            && $course->StartDate && $course->EndDate
            && (string) $item->PeriodStart >= substr((string) $course->StartDate, 0, 10)
            && (string) $item->PeriodEnd <= substr((string) $course->EndDate, 0, 10)
            && (string) $item->PeriodStart <= (string) $item->PeriodEnd
            && substr((string) $item->PeriodStart, 0, 7) !== substr((string) $item->PeriodEnd, 0, 7));
        if ($course && !$hasCrossMonthServiceRange && $items->isNotEmpty()) {
            // MonthlySplit stores one item per month: judge the course's whole span.
            [$spanStart, $spanEnd] = $this->monthlyBilling->serviceRangeForCourse($invoice, (int) $course->getKey());
            $hasCrossMonthServiceRange = $spanStart !== null && $spanEnd !== null
                && $course->StartDate && $course->EndDate
                && $spanStart >= substr((string) $course->StartDate, 0, 10)
                && $spanEnd <= substr((string) $course->EndDate, 0, 10)
                && substr($spanStart, 0, 7) !== substr($spanEnd, 0, 7);
        }
        // A cycle that only starts a few days before its billing month (a renewal dated the day after the last lesson),
        // runs to the end of that month or of the contract, and has no lesson in those days is that month's bill: priced
        // from held lessons like any other one, paid or not (a lesson held after a payment is flagged, as on every month
        // bill). Only a bill of one line; a split or multi-course bill keeps its agreed total.
        if ($hasCrossMonthServiceRange && $hasBillingMonth && $items->count() === 1) {
            [$spanStart, $spanEnd] = $this->monthlyBilling->serviceRangeForCourse($invoice, (int) $course->getKey());
            $monthStart = $billingPeriod . '-01';
            $monthEnd = date('Y-m-t', strtotime($monthStart));
            $startsDaysEarly = $spanStart !== null && $spanEnd !== null && $spanStart < $monthStart
                && $spanStart >= date('Y-m-d', strtotime($monthStart . ' -7 days'))
                && $spanEnd <= $monthEnd && $spanEnd >= min($monthEnd, substr((string) $course->EndDate, 0, 10));
            // The mirror case: the cycle starts in its month and only runs a few days past it, to the contract end (a contract
            // ending on the 5th of the next month). With no lesson in those days it is that month's bill too (#6999).
            $nextDay = date('Y-m-d', strtotime($monthEnd . ' +1 day'));
            $endsDaysLate = $spanStart !== null && $spanEnd !== null && $spanStart >= $monthStart && $spanEnd > $monthEnd
                && $spanEnd <= date('Y-m-d', strtotime($monthEnd . ' +7 days'))
                && $spanEnd === substr((string) $course->EndDate, 0, 10);
            $hasCrossMonthServiceRange = $startsDaysEarly
                ? $this->monthlyBilling->hasLessonBefore($course, $spanStart, $monthStart)
                : (!$endsDaysLate || $this->monthlyBilling->hasLessonBefore($course, $nextDay, date('Y-m-d', strtotime($spanEnd . ' +1 day'))));
        }

        if (
            $course
            && !$hasCrossMonthServiceRange
            && (string) ($course->ScheduleMode ?? 'count') === 'date'
            && $hasBillingMonth
        ) {
            $billing = $this->monthlyBilling->summarizePeriod($course, $billingPeriod);
            $computedTotalAmount = (int) $billing['charge'];
            $periodSessions = (int) $billing['period_sessions'];
            $periodStart = $billing['period_start'];
            $periodEnd = $billing['period_end'];
            // A multi-course bill keeps its stored total: one course's lesson price covers only its own share, so it is
            // neither repriced nor a discrepancy (in-app #478).
            $multiCourse = ($invoice->relationLoaded('items') ? $invoice->getRelationValue('items') : $invoice->items()->get())
                ->pluck('StudentClassID')->filter()->unique()->count() > 1;
            $amountDiscrepancy = !$multiCourse && $billing['source'] === 'billable_sessions'
                && $computedTotalAmount !== $storedTotalAmount
                && !($invoice->isFullDiscount() && $invoice->freeGiftHolds($course)); // #4018: an evidenced full discount is NT$0 by decision, not a discrepancy

            $repriceable = !$multiCourse && $billing['source'] === 'billable_sessions'
                && (string) ($invoice->getAttribute('Status') ?? '') === 'unpaid'
                && $netApplied === 0;
            if ($amountDiscrepancy && $repriceable) {
                $totalAmount = $computedTotalAmount;
                $amountSource = 'billable_sessions';
            }
        }

        // Founder 2026-12-06: an estimate keeps its issued amount for display; it is neither a discrepancy to review nor money owed.
        $isEstimate = (string) ($invoice->getAttribute('Status') ?? '') === Invoice::STATUS_ESTIMATE;
        $amountDiscrepancy = $amountDiscrepancy && !$isEstimate;

        return [
            'is_estimate' => $isEstimate,
            'total_amount' => $totalAmount,
            'stored_total_amount' => $storedTotalAmount,
            'computed_total_amount' => $computedTotalAmount,
            'amount_source' => $amountSource,
            'amount_discrepancy' => $amountDiscrepancy,
            'repriceable' => $repriceable,
            'period_sessions' => $periodSessions,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'billing_period' => $hasBillingMonth ? $billingPeriod : null,
            'net_applied' => $netApplied,
            'voided_amount' => $voidedTotal,
            // Capped at the total; the excess is overpaid. Void-status handling stays with the caller.
            'applied_amount' => min($totalAmount, $netApplied),
            'overpaid_amount' => max(0, $netApplied - $totalAmount),
            'outstanding_amount' => $isEstimate ? 0 : max(0, $totalAmount - $netApplied),
        ];
    }
}
