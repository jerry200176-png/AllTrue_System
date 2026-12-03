<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\StudentClass;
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
            ->chunkByIdDesc(max(1, (int) config('amount_parity.chunk')), function (Collection $bills) use (&$result, $rowCap, $deadline): bool {
                foreach ($bills as $bill) {
                    if ($result['scanned_bills'] >= $rowCap || microtime(true) >= $deadline) {
                        $result['truncated'] = true;

                        return false;
                    }
                    $result['scanned_bills']++;
                    $this->compareLines($bill, $result, $deadline);
                    if ($result['truncated']) {
                        return false;
                    }
                }

                return true;
            });

        return $result;
    }

    /** @param array{mismatch_count: int, unevaluated: int, scanned_bills: int, truncated: bool} $result */
    private function compareLines(Invoice $bill, array &$result, float $deadline): void
    {
        $period = $bill->billing_period;
        $packageId = (int) ($bill->billing_snapshot['package_id'] ?? 0);
        if ($packageId <= 0 || !InvoiceAmountReconciliationService::isCalendarBillingMonth($period)) {
            $result['unevaluated'] += $bill->items->count();

            return;
        }

        $bill->load('items.studentClass');
        $linesByCourse = $bill->items->countBy('StudentClassID');
        foreach ($bill->items as $line) {
            if (microtime(true) >= $deadline) {
                $result['truncated'] = true;

                return;
            }
            $course = $line->studentClass;
            if (!$course || $linesByCourse->get($line->StudentClassID) !== 1
                || (int) $course->StudentID !== (int) $bill->StudentID || (int) $course->PackageID !== $packageId
                || $course->ScheduleMode !== 'date') {
                $result['unevaluated']++;

                continue;
            }

            $currentAmount = $this->comparableAmount($course, $period);
            if ($currentAmount === null) {
                $result['unevaluated']++;

                continue;
            }

            $result['mismatch_count'] += (int) ($currentAmount !== (int) $line->Amount);
        }
    }

    private function comparableAmount(StudentClass $course, string $period): ?int
    {
        $summary = $this->billing->summarizePeriod($course, $period);
        if ($summary['source'] !== 'billable_sessions') {
            return null;
        }
        if ($summary['period_sessions'] === 0) {
            return 0;
        }

        // The issue-time calculator can return a partial charge when some lessons lack a usable rate or duration.
        $sessions = $this->billing->billableSessionsForPeriod($course, $period);
        $review = $this->billing->reviewSessions($course, $sessions);
        if ($review['completed_sessions'] !== $summary['period_sessions'] || $review['estimated_charge'] !== $summary['charge']) {
            return null;
        }

        return $summary['charge'];
    }
}
