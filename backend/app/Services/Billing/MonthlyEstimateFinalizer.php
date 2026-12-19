<?php

namespace App\Services\Billing;

use App\Models\ClassSession;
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

    /** @var array<int, int> course id => past lessons still unmarked, for bills left as estimate this run */
    public array $waiting = [];

    /** @var array<int, string> course id => why a bill is left as an estimate for a person to settle */
    public array $manual = [];

    /** @return array{finalized: int, voided: int, skipped: int, waiting: int, failed: int} */
    public function run(?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now('Asia/Taipei'))->copy()->startOfDay();
        $out = ['finalized' => 0, 'voided' => 0, 'skipped' => 0, 'waiting' => 0, 'failed' => 0];
        $this->waiting = [];
        $this->manual = [];
        foreach (Invoice::query()->where('Status', Invoice::STATUS_ESTIMATE)->orderBy('id')->pluck('id') as $id) {
            try { // one bad bill never stops the rest
                $out[$this->finalize((int) $id, $today)]++;
            } catch (\Throwable $e) {
                $out['failed']++;
                Log::error('monthly_estimate_finalize_failed', ['invoice_id' => (int) $id, 'error' => $e::class, 'message' => $e->getMessage()]);
            }
        }
        if ($out['waiting'] > 0) {
            Log::warning('monthly_estimate_waiting', ['unmarked_lessons' => $this->waiting, 'needs_review' => $this->manual]);
        }

        return $out;
    }

    /** @return 'finalized'|'voided'|'skipped'|'waiting' */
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
            // Founder rule: settle from the month's records, never from incomplete ones. A past lesson nobody marked yet
            // (scheduled, or a leave nobody decided yet: leave_requested; a rescheduled row is a moved-away marker, not a lesson) keeps the bill an estimate; the next night retries. Staff see it in the command output and log.
            $start = substr((string) ($invoice->items->whereNotNull('PeriodStart')->min('PeriodStart')
                ?: (preg_match('/^\d{4}-\d{2}$/', $period) ? $period . '-01' : $end)), 0, 10);
            $unmarked = ClassSession::query()->where('StudentClassID', $courseId)->whereBetween('SessionDate', [$start, $end])
                ->whereDate('SessionDate', '<', $today->toDateString())->whereIn('Status', ['scheduled', 'leave_requested'])->count();
            if ($unmarked > 0) {
                $this->waiting[$courseId] = $unmarked;

                return 'waiting';
            }
            // Every lesson is marked and none was held. Leave / cancelled only: nothing to bill, void (the month then reads 0, as
            // MonthlyBillingService's known-zero rule does). Any absence: whether it is charged is not decided by the records, and a
            // void would let the period fall back to its planned charge and be chased, so a person settles it (#6002 review).
            $statuses = ClassSession::query()->where('StudentClassID', $courseId)->whereBetween('SessionDate', [$start, $end])
                ->pluck('Status')->map(fn ($v) => strtolower(trim((string) $v)));
            if (!$statuses->contains(fn ($v) => in_array($v, \App\Services\MonthlyBillingService::BILLABLE_STATUSES, true))) {
                // No lesson at all is not evidence of zero (summarizePeriod falls back to the planned charge): a person settles it.
                if ($statuses->isNotEmpty() && $statuses->every(fn ($v) => in_array($v, ['cancelled', 'voided', 'leave', 'rescheduled'], true))) {
                    return $this->void($invoice, '該月沒有實際上課，預估帳單作廢');
                }
                $this->manual[$courseId] = '該月沒有出席紀錄（有缺席或沒有課），金額需人工核對';

                return 'waiting';
            }

            // Priced like any unpaid month bill: held lessons, existing leave / make-up rules (the resolver reprices only 'unpaid').
            $invoice->Status = 'unpaid';
            $invoice->setRelation('payments', collect()); // an estimate never takes money
            $projection = $this->amounts->resolve($invoice, $course);
            // Never charge an amount nobody verified: a bill the resolver cannot reprice from held lessons (a cross-month cycle,
            // a multi-course bill, no lesson price) stays an estimate until a person settles it.
            if ((string) $course->ScheduleMode !== 'date' || !$projection['repriceable']) {
                $this->manual[$courseId] = '金額無法依上課重算（跨月週期、多門課或沒有單價），需人工核對';

                return 'waiting';
            }
            $this->freeze->priceBeforeFirstPayment($invoice, $course, $projection, $today, $period ?: null);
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
            // The bill now owes: a course closed while it was only an estimate was filed 'settled'; it is owing money, like any
            // course closed with an open bill (CollectionTarget::unsettle).
            if ((int) $course->Stop === 1 && in_array((string) $course->closed_reason, ['settled', 'completed'], true)) {
                \App\Models\StudentClass::recordSystemEnd($course);
                $course->update(['closed_reason' => 'settled_pending']);
            }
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
