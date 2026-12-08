<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\StudentClass;
use App\Services\MonthlyBillingService;

/**
 * The step before the first money lands on a monthly ('date') bill: price it from its period's billable sessions and
 * freeze that evidence on the bill. Shared by confirm() and the receipt move (#5113), so both write the same total the
 * resolver projected; without it the bill keeps its stale stored total once a payment makes it no longer repriceable.
 */
final class MonthlyBillFreeze
{
    public function __construct(private MonthlyBillingService $monthlyBilling)
    {
    }

    /**
     * Sets TotalAmount (in memory; the caller's next save persists it) and, on a repriceable bill without evidence yet,
     * the period snapshot (saved here). Call only for a date-mode course, under the bill's lock.
     *
     * @param array<string, mixed>|null $projection the bill's resolver projection before this payment; null = a bill just issued
     * @param string|null $period the month the caller already priced the bill by (the resolver's), used when the bill names none
     */
    public function priceBeforeFirstPayment(Invoice $invoice, StudentClass $sc, ?array $projection, mixed $paymentDate, ?string $period = null): void
    {
        $billingPeriod = preg_match('/^\d{4}-\d{2}$/', (string) $invoice->billing_period)
            ? (string) $invoice->billing_period
            : (preg_match('/^\d{4}-\d{2}$/', (string) $period) ? (string) $period : $this->monthlyBilling->defaultPeriodFor($sc, $paymentDate));
        $billing = $this->monthlyBilling->summarizePeriod($sc, $billingPeriod);
        $repriced = false;

        if (
            (string) ($invoice->Status ?? 'unpaid') === 'unpaid'
            && (int) ($projection['net_applied'] ?? 0) === 0
            && (!$projection || $projection['computed_total_amount'] !== null)
            && $billing['source'] === 'billable_sessions'
            && (!$projection || $projection['repriceable'])
        ) {
            $invoice->TotalAmount = (int) $billing['charge'];
            $repriced = true;
            // A one-member package month bill is repriced like any single-course bill, so its stored lessons follow the new
            // price (the receipt reads them); persisted by the same caller save as TotalAmount.
            if (PackageMonthBill::isOf($invoice)) {
                $invoice->billing_snapshot = array_merge($invoice->billing_snapshot, [
                    'final_amount' => (int) $billing['charge'], 'charge' => (int) $billing['charge'],
                    'period_sessions' => (int) $billing['period_sessions'],
                    'sessions' => $this->monthlyBilling->billableSessionDetailsForPeriod($sc, $billingPeriod),
                ]);
            }
        }

        // A fixed (non-repriceable) bill keeps its own evidence: never snapshot today's sessions onto it (#3888 review).
        // #3949: a lesson snapshot left from a payment that was reversed is replaced when the bill is repriced again.
        $staleLessonSnapshot = $repriced && ($invoice->billing_snapshot['source'] ?? null) === 'monthly_billable_sessions';
        if ((empty($invoice->billing_snapshot) || $staleLessonSnapshot) && (!$projection || $projection['repriceable'])) {
            $invoice->billing_period = $billingPeriod;
            $invoice->billing_snapshot = [
                'version' => 1,
                'source' => 'monthly_billable_sessions',
                'billing_period' => $billingPeriod,
                'period_start' => $billing['period_start'],
                'period_end' => $billing['period_end'],
                'period_sessions' => (int) $billing['period_sessions'],
                'charge' => (int) $billing['charge'],
                'sessions' => $this->monthlyBilling->billableSessionDetailsForPeriod($sc, $billingPeriod),
            ];
            $invoice->save();
        }
    }
}
