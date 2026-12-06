<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\StudentClass;
use App\Services\InvoiceAmountReconciliationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Founder 2026-12-06: a monthly renewal bill is an 預估 until its month is held. Once the month has ended this turns the SAME
 * bill into the formal one: priced from the period's held lessons by the existing resolver (leave / make-up rules, no new rule),
 * frozen like a bill about to take its first payment, issued today, due 7 days later. Never creates a bill; idempotent.
 */
final class MonthlyEstimateFinalizer
{
    public const DUE_DAYS = 7;

    public function __construct(private InvoiceAmountReconciliationService $amounts, private MonthlyBillFreeze $freeze)
    {
    }

    /** @return array{finalized: int, voided: int, skipped: int} */
    public function run(?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now('Asia/Taipei'))->copy()->startOfDay();
        $out = ['finalized' => 0, 'voided' => 0, 'skipped' => 0];
        foreach (Invoice::query()->where('Status', Invoice::STATUS_ESTIMATE)->orderBy('id')->pluck('id') as $id) {
            $out[$this->finalize((int) $id, $today)]++;
        }

        return $out;
    }

    /** @return 'finalized'|'voided'|'skipped' */
    public function finalize(int $invoiceId, Carbon $today): string
    {
        return DB::transaction(function () use ($invoiceId, $today) {
            $courseId = (int) Invoice::query()->whereKey($invoiceId)->value('StudentClassID');
            // Course before invoice: the lock order every bill writer uses.
            $course = $courseId > 0 ? StudentClass::query()->whereKey($courseId)->lockForUpdate()->first() : null;
            $invoice = Invoice::query()->with('items')->whereKey($invoiceId)->lockForUpdate()->first();
            if (!$course || !$invoice || !$invoice->isEstimate()) {
                return 'skipped'; // already finalized, voided or gone: a second run changes nothing
            }
            $period = (string) $invoice->billing_period;
            $end = substr((string) ($invoice->items->whereNotNull('PeriodEnd')->max('PeriodEnd')
                ?: (preg_match('/^\d{4}-\d{2}$/', $period) ? date('Y-m-t', strtotime($period . '-01')) : '')), 0, 10);
            if ($end === '' || $end >= $today->toDateString()) {
                return 'skipped'; // the month is not over yet
            }
            // One live bill per course + billing period: never make a second one for a month another bill already carries.
            if ($period !== '' && Invoice::query()->notVoided()->where('StudentClassID', $courseId)->where('billing_period', $period)
                ->whereKeyNot($invoiceId)->exists()) {
                Log::warning('monthly_estimate_period_has_other_bill', ['invoice_id' => $invoiceId, 'course_id' => $courseId, 'billing_period' => $period]);

                return 'skipped';
            }
            if ($course->isTerminalMoneyClosure()) {
                return $this->void($invoice, '合約已確認不收或退費，預估帳單作廢');
            }

            // Priced like any unpaid month bill: held lessons, existing leave / make-up rules (the resolver reprices only 'unpaid').
            $invoice->Status = 'unpaid';
            $invoice->setRelation('payments', collect()); // an estimate never takes money
            if ((string) $course->ScheduleMode === 'date') {
                $this->freeze->priceBeforeFirstPayment($invoice, $course, $this->amounts->resolve($invoice, $course), $today, $period ?: null);
            }
            $total = max(0, (int) $invoice->TotalAmount);
            // #3991 / #4018: a bill is never an unmarked NT$0. No held lesson means nothing to bill: void it, and the month then
            // shows as 需核對 (no_held_lesson) for staff instead of being read as settled.
            if ($total <= 0) {
                return $this->void($invoice, '該月沒有實際上課，預估帳單作廢');
            }
            $invoice->forceFill([
                'TotalAmount' => $total,
                'IssueDate' => $today->toDateString(),
                'DueDate' => $today->copy()->addDays(self::DUE_DAYS)->toDateString(),
            ])->save();
            if ($invoice->items->count() === 1) { // the one month line follows the bill, as a bill the resolver reprices does
                $invoice->items->first()->forceFill(['Amount' => $total])->save();
            }

            return 'finalized';
        });
    }

    private function void(Invoice $invoice, string $note): string
    {
        $invoice->forceFill(['Status' => 'void', 'Note' => trim((string) $invoice->Note . ' ' . $note)])->save();

        return 'voided';
    }
}
