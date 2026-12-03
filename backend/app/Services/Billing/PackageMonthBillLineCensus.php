<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\MonthlyBillingService;
use Illuminate\Support\Collection;

/** Observe differences from issued package month bills without changing what the family owes. */
final class PackageMonthBillLineCensus
{
    public function __construct(private MonthlyBillingService $billing) {}

    /** @return array{mismatch_count: int, unevaluated: int, scanned_bills: int, truncated: bool} */
    public function run(): array
    {
        $result = ['mismatch_count' => 0, 'unevaluated' => 0, 'scanned_bills' => 0, 'truncated' => false];
        $rowCap = max(0, (int) config('amount_parity.row_cap'));
        $deadline = microtime(true) + max(0, (int) config('amount_parity.time_limit_seconds'));

        Invoice::query()
            ->where(fn ($query) => $query->whereNull('Status')->orWhereNotIn('Status', ['void', 'cancelled']))
            ->where('billing_snapshot->source', PackageMonthBill::SOURCE)
            ->whereHas('items', null, '>=', 2)
            ->with('items.studentClass.pricingAmendments')
            ->chunkByIdDesc(max(1, (int) config('amount_parity.chunk')), function (Collection $bills) use (&$result, $rowCap, $deadline): bool {
                $courseIds = $bills->flatMap(fn (Invoice $bill) => $bill->items->pluck('StudentClassID'))->filter()->unique()->values()->all();
                $this->billing->preloadSessions($courseIds);
                try {
                    foreach ($bills as $bill) {
                        if ($result['scanned_bills'] >= $rowCap || microtime(true) >= $deadline) {
                            $result['truncated'] = true;

                            return false;
                        }
                        $result['scanned_bills']++;
                        $this->compareLines($bill, $result);
                    }
                } finally {
                    $this->billing->forgetPreloadedSessions();
                }

                return true;
            });

        return $result;
    }

    /** @param array{mismatch_count: int, unevaluated: int, scanned_bills: int, truncated: bool} $result */
    private function compareLines(Invoice $bill, array &$result): void
    {
        $period = $bill->billing_period;
        $packageId = (int) ($bill->billing_snapshot['package_id'] ?? 0);
        if ($packageId <= 0 || !InvoiceAmountReconciliationService::isCalendarBillingMonth($period)) {
            $result['unevaluated'] += $bill->items->count();

            return;
        }

        $linesByCourse = $bill->items->countBy('StudentClassID');
        foreach ($bill->items as $line) {
            $course = $line->studentClass;
            if (!$course || $linesByCourse->get($line->StudentClassID) !== 1
                || (int) $course->StudentID !== (int) $bill->StudentID || (int) $course->PackageID !== $packageId
                || $course->ScheduleMode !== 'date') {
                $result['unevaluated']++;

                continue;
            }

            $summary = $this->billing->summarizePeriod($course, $period);
            if ($summary['period_sessions'] === 0) {
                // A fresh quote would omit the line once the member has no held lessons in the month.
                $currentAmount = 0;
            } elseif ($summary['source'] === 'billable_sessions') {
                $currentAmount = (int) $summary['charge'];
            } else {
                $result['unevaluated']++;

                continue;
            }

            $result['mismatch_count'] += (int) ($currentAmount !== (int) $line->Amount);
        }
    }
}
