<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\StudentClass;
use App\Models\StudentClassPricingAmendment;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Read-only period attribution; a legacy Paid flag cannot settle another period. */
final class MonthlyPeriodPaymentService
{
    public function __construct(private InvoiceAmountReconciliationService $amounts, private MonthlyBillingService $billing) {}

    public function batch(Collection $courses, bool $activeOwnedOnly = false): array
    {
        $courses = $courses->filter(fn ($course) => (string) $course->getAttribute('ScheduleMode') === 'date');
        if ($courses->isEmpty()) return [];
        $ids = $courses->pluck('ID')->all();
        $invoices = Invoice::query()
            ->when($activeOwnedOnly, fn ($query) => $query->forLinkedCourseOwner()->activeBill(), fn ($query) => $query->notVoided())
            ->whereIn('StudentClassID', $ids)
            ->with(['payments', 'items'])->orderBy('id')->get()->groupBy('StudentClassID');
        $sessions = ClassSession::query()->whereIn('StudentClassID', $ids)
            ->whereNotIn('Status', ['cancelled', 'voided', 'leave', 'rescheduled'])
            ->orderBy('SessionDate')->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'session_charge'])->groupBy('StudentClassID');
        $amendments = StudentClassPricingAmendment::query()->whereIn('student_class_id', $ids)->get()->groupBy('student_class_id');
        // #5061 (Sentry PHP-LARAVEL-3R/40/4S): resolve() and summarizePeriod() below read each bill's period lessons;
        // one read for every course instead of one per bill. Both services filter it exactly as their own query would.
        $this->amounts->preloadSessions($ids);
        $this->billing->preloadSessions($ids);
        $result = [];
        try {
            foreach ($courses as $course) {
                $hadPricing = $course->relationLoaded('pricingAmendments');
                $originalPricing = $hadPricing ? $course->getRelation('pricingAmendments') : null;
                $course->setRelation('pricingAmendments', $amendments->get($course->getAttribute('ID'), collect()));
                $result[(int) $course->getAttribute('ID')] = $this->summarize($course, $invoices->get($course->getAttribute('ID'), collect()), $sessions->get($course->getAttribute('ID'), collect()));
                if ($hadPricing) $course->setRelation('pricingAmendments', $originalPricing);
                else $course->unsetRelation('pricingAmendments');
            }
        } finally {
            $this->amounts->forgetPreloadedSessions();
            $this->billing->forgetPreloadedSessions();
        }
        return $result;
    }

    /** One line, or every line has a range and each starts no later than the day after the previous ones end. */
    private function itemRangesContinuous(Collection $items): bool
    {
        if ($items->count() <= 1) return true;
        $end = null;
        foreach ($items->sortBy(fn ($item) => (string) $item->PeriodStart) as $item) {
            if (!$item->PeriodStart || !$item->PeriodEnd) return false;
            $start = substr((string) $item->PeriodStart, 0, 10);
            if ($end !== null && $start > Carbon::parse($end)->addDay()->toDateString()) return false;
            $end = max((string) $end, substr((string) $item->PeriodEnd, 0, 10));
        }
        return true;
    }

    private function summarize(StudentClass $course, Collection $invoices, Collection $sessions): array
    {
        $periods = [];
        $ambiguous = false;
        $attributionAmbiguous = false;
        $reasons = [];
        foreach ($invoices as $invoice) {
            $period = (string) $invoice->billing_period;
            // IssueDate is the invoice creation date, not proof of service period.
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
                $ambiguous = true;
                $reasons[] = 'billing_period_invalid';
                continue;
            }
            $month = Carbon::createFromFormat('!Y-m', $period);
            $items = $invoice->items->filter(fn ($item) => (int) $item->StudentClassID === (int) $course->getAttribute('ID'));
            $amount = $this->amounts->resolve($invoice, $course);
            $paid = $invoice->payments->isEmpty() ? max(0, (int) $invoice->PaidAmount) : $amount['net_applied'];
            // #4803 (Founder 2026-11-03): a bill covering several courses or lines is normal once fully paid; only an owing one is reviewed.
            // Payment rows only, like BillingPayableResolver: a legacy PaidAmount alone cannot settle the course, so it keeps the review.
            $fullyPaid = $amount['total_amount'] > 0 && $invoice->payments->isNotEmpty() && $amount['net_applied'] >= $amount['total_amount'];
            // Founder 2026-12-03 (#5866): the one bill of this course's monthly package month. Its header course (the anchor)
            // owes the whole bill; the other lines are its package siblings, so it is not an ambiguous shared bill.
            $ownPackageMonth = \App\Services\Billing\PackageMonthBill::isOf($invoice, (int) $course->getAttribute('PackageID') ?: -1);
            if (!$ownPackageMonth && ($invoice->items->count() !== $items->count() || $items->count() > 1)) {
                // A paid one is settled, but which month each line belongs to is still unclear to month reports.
                $attributionAmbiguous = true;
                // A paid bill still needs its own lines to run without a gap (Aug + Oct lines leave September unbilled).
                if (!$fullyPaid || !$this->itemRangesContinuous($items)) { $ambiguous = true; $reasons[] = 'shared_or_multi_line_bill'; }
            }
            $start = $items->whereNotNull('PeriodStart')->min('PeriodStart') ?: $month->copy()->startOfMonth()->toDateString();
            $end = $items->whereNotNull('PeriodEnd')->max('PeriodEnd') ?: $month->copy()->endOfMonth()->toDateString();
            // #5382: a total that pays the whole month covers the lessons its older line dates leave out. Two bills for the month stay in review.
            if ($invoices->where('billing_period', $period)->count() === 1 && $sessions->contains(fn ($s) => str_starts_with((string) $s->SessionDate, $period) && (substr((string) $s->SessionDate, 0, 10) < $start
                || substr((string) $s->SessionDate, 0, 10) > $end)) && $this->billing->billsWholeMonth($invoice, $course, $period)) {
                [$start, $end] = MonthlyBillingService::boundByContract($course, $month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString());
            }
            $contractStart = substr((string) $course->getAttribute('StartDate'), 0, 10);
            // #4799 (Founder A): a mid-month start billed for that whole first month is normal; an item that starts in an earlier month is not.
            if ($start > $end || ($items->isNotEmpty() && (($start < $contractStart && substr($start, 0, 7) !== substr($contractStart, 0, 7))
                || $end > substr((string) $course->getAttribute('EndDate'), 0, 10)))) { $ambiguous = true; $reasons[] = 'item_period_outside_contract'; }
            $existing = $periods[$period] ?? ['billing_period' => $period, 'period_start' => $start, 'period_end' => $end,
                'charge' => 0, 'paid_amount' => 0, 'invoice_ids' => [], 'source' => 'invoice', 'amount_discrepancy' => false];
            if ($existing['period_start'] !== $start || $existing['period_end'] !== $end) { $ambiguous = true; $reasons[] = 'period_mismatch'; }
            // Founder 2026-11-19: an unpaid bill whose period is over is already shown and collected at its held-lesson
            // total (repriceable), so the issue-time total is not a mismatch to review. Stays in review: no held lesson
            // (NT$0), a legacy paid amount, and a month with a second live bill (each would be repriced to the whole
            // month's lessons, so the month would be owed twice).
            $reprices = $amount['amount_discrepancy'] && $amount['repriceable'] && $paid === 0
                && (int) ($amount['computed_total_amount'] ?? 0) > 0
                && $invoices->where('billing_period', $invoice->billing_period)->count() === 1;
            $repriced = $reprices && $end < Carbon::now('Asia/Taipei')->toDateString();
            // Founder 2026-12-19 (in-app #680, option A): a course stopped inside a running month with no lesson left to
            // decide waits for month end, where the rule above prices it at the held lessons. Until then the month is open:
            // not a review, not owed, not collectable. Stop=1 is also a plain pause whose lessons a resume restores, so it
            // never settles early.
            $monthOpen = $reprices && !$repriced && (int) $course->getAttribute('Stop') === 1 && !$sessions->contains(fn ($s) =>
                in_array(strtolower(trim((string) $s->Status)), ['', 'scheduled', 'leave_requested'], true) // same undecided set as MonthlyEstimateFinalizer
                && substr((string) $s->SessionDate, 0, 10) >= $start && substr((string) $s->SessionDate, 0, 10) <= $end);
            $amount['amount_discrepancy'] = $amount['amount_discrepancy'] && !$repriced && !$monthOpen;
            $existing['amount_discrepancy'] = $existing['amount_discrepancy'] || $amount['amount_discrepancy'];
            $existing['stored_charge'] = ($existing['stored_charge'] ?? 0) + (int) $amount['stored_total_amount'];
            // in-app #510 / #518: kept as data only; forDisplay() reads it. Guards keep using amount_discrepancy unchanged.
            // A month still running is not a mismatch only while the bill EQUALS what the month's schedule is worth:
            // held lessons (computed) plus the lessons still scheduled, priced the same way. Overbilled or underbilled
            // against the full schedule stays a mismatch; nothing here changes what a guard or a repricing reads.
            // Decided per BILL: a month can hold several bills, and one waiting on its remaining lessons must not hide
            // another bill's real mismatch, so a bill that cannot be deferred raises amount_undeferrable for the month.
            $deferrable = $amount['amount_discrepancy']
                && ($amount['computed_total_amount'] ?? null) !== null
                && $amount['period_start'] && $amount['period_end']
                && $this->hasUpcomingScheduledLesson($sessions, $start, $end)
                && $amount['computed_total_amount'] + ($this->billing->remainingScheduledCharge($course, $amount['period_start'], $amount['period_end']) ?? PHP_INT_MAX)
                    === $amount['stored_total_amount'];
            $existing['amount_deferred'] = ($existing['amount_deferred'] ?? false) || $deferrable;
            $existing['amount_undeferrable'] = ($existing['amount_undeferrable'] ?? false) || ($amount['amount_discrepancy'] && !$deferrable);
            // Founder 2026-12-06: an estimate bill covers its month but is not money owed (charge stays 0 until it is finalized).
            $existing['charge'] += $amount['is_estimate'] || $monthOpen ? 0 : $amount['total_amount'];
            $existing['estimate'] = ($existing['estimate'] ?? false) || $amount['is_estimate'];
            $existing['month_open'] = ($existing['month_open'] ?? false) || $monthOpen;
            $existing['month_open_charge'] = ($existing['month_open_charge'] ?? 0) + ($monthOpen ? $amount['total_amount'] : 0);
            $existing['paid_amount'] += $paid;
            $existing['invoice_ids'][] = (int) $invoice->id;
            $periods[$period] = $existing;
        }
        $uncoveredMonths = [];
        foreach ($sessions as $session) {
            $date = substr((string) $session->SessionDate, 0, 10);
            $covered = collect($periods)->contains(fn ($period) => $date >= $period['period_start'] && $date <= $period['period_end']);
            if (!$covered) $uncoveredMonths[substr($date, 0, 7)] = true;
        }
        $start = substr((string) $course->getAttribute('StartDate'), 0, 10);
        $end = substr((string) $course->getAttribute('EndDate'), 0, 10);
        if ($invoices->isNotEmpty() && $start && $end) {
            // Check explicit range coverage, including a next period with no
            // sessions yet. Do not manufacture calendar-month invoices.
            $cursor = Carbon::parse($start);
            foreach (collect($periods)->sortBy('period_start') as $period) {
                if ($period['period_end'] < $cursor->toDateString()) continue;
                if ($period['period_start'] > $cursor->toDateString()) break;
                $cursor = Carbon::parse($period['period_end'])->addDay();
            }
            if ($cursor->toDateString() <= $end) { $ambiguous = true; $reasons[] = 'contract_not_covered_to_end'; }
        }
        $singlePeriod = $start && $end && substr($start, 0, 7) === substr($end, 0, 7);
        if ($invoices->isEmpty() && $singlePeriod && count($uncoveredMonths) <= 1
            && ($uncoveredMonths === [] || isset($uncoveredMonths[substr($start, 0, 7)]))) {
            $period = substr($start, 0, 7);
            // A monthly package member's stored Charge is 0: its month is priced from its own lessons (#3892 D4, in-app #478).
            // in-app #635: once an unbilled month is over it is worth its held lessons, the only amount 登記收款 accepts
            // (PaymentReportController::directorRecord); the planned Charge made the list ask for a sum the form refused.
            $priceFromLessons = (int) $course->getAttribute('PackageID') > 0 || ((string) $course->getAttribute('ScheduleMode') === 'date'
                && !$course->isEffectivelyPaid() && $end < Carbon::now('Asia/Taipei')->toDateString());
            $charge = $priceFromLessons
                ? (int) $this->billing->summarizePeriod($course, $period)['charge'] : max(0, (int) $course->getAttribute('Charge'));
            // Founder 2026-11-19: an ended month with no held lesson (NT$0) is reviewed, never read as settled (0 paid of 0).
            if ($charge <= 0 && (int) $course->getAttribute('PackageID') <= 0 && (int) $course->getAttribute('Charge') > 0) {
                $charge = (int) $course->getAttribute('Charge');
                $ambiguous = true;
                $reasons[] = 'no_held_lesson';
            }
            $periods[$period] = ['billing_period' => $period, 'period_start' => $start, 'period_end' => $end,
                'charge' => $charge, 'paid_amount' => $course->isEffectivelyPaid() ? $charge : 0, // a package marked paid counts (Codex P2 on #4867)
                'invoice_ids' => [], 'source' => 'single_period_legacy'];
            $uncoveredMonths = [];
        }
        if ($periods === [] && $uncoveredMonths === []) $uncoveredMonths[$start ? substr($start, 0, 7) : 'unknown'] = true;
        foreach (array_keys($uncoveredMonths) as $period) {
            if (isset($periods[$period])) { $ambiguous = true; $reasons[] = 'month_double_counted'; continue; }
            $periods[$period] = ['billing_period' => $period, 'period_start' => null, 'period_end' => null,
                'charge' => null, 'paid_amount' => null, 'invoice_ids' => [], 'source' => 'unattributed'];
        }
        ksort($periods);
        foreach ($periods as &$period) {
            $period['amount_discrepancy'] ??= false;
            $period['payment_status'] = $period['source'] === 'unattributed' ? 'unknown'
                : (($period['estimate'] ?? false) && $period['charge'] === 0 ? 'estimate' : (($period['month_open'] ?? false) ? 'month_open'
                : ($period['paid_amount'] >= $period['charge'] ? 'paid' : ($period['paid_amount'] > 0 ? 'partial' : 'unpaid'))));
            $period['outstanding_amount'] = $period['charge'] === null ? null : max(0, $period['charge'] - $period['paid_amount']);
        }
        unset($period);
        $rows = array_values($periods);
        $sessionReview = $sessions->groupBy(fn ($session) => substr((string) $session->SessionDate, 0, 7))
            ->map(function ($monthlySessions, $month) use ($course, $rows, $start, $end) {
                $estimate = $this->billing->reviewSessions($course, $monthlySessions);
                $estimate['calendar_month'] = $month;
                $estimate['uncovered_sessions'] = $monthlySessions->filter(function ($session) use ($rows) {
                    $date = substr((string) $session->SessionDate, 0, 10);
                    return !collect($rows)->contains(fn ($row) => $row['invoice_ids'] !== []
                        && $date >= $row['period_start'] && $date <= $row['period_end']);
                })->count();
                $estimate['outside_contract_sessions'] = $monthlySessions->filter(function ($session) use ($start, $end) {
                    $date = substr((string) $session->SessionDate, 0, 10);
                    return ($start && $date < $start) || ($end && $date > $end);
                })->count();
                return $estimate;
            })->values()->all();
        $review = collect($rows)->contains('amount_discrepancy', true) || collect($sessionReview)->contains(fn ($row) => $row['outside_contract_sessions'] > 0) || $ambiguous || collect($rows)->contains('payment_status', 'unknown');
        // A month held open is the verdict only when nothing else is to review; otherwise its bill stays today's mismatch.
        if ($review) {
            foreach ($rows as &$row) {
                if (!($row['month_open'] ?? false)) continue;
                $row['month_open'] = false;
                $row['amount_discrepancy'] = $row['amount_undeferrable'] = true;
                $row['charge'] += $row['month_open_charge'];
                $row['payment_status'] = $row['paid_amount'] >= $row['charge'] ? 'paid' : ($row['paid_amount'] > 0 ? 'partial' : 'unpaid');
                $row['outstanding_amount'] = max(0, $row['charge'] - $row['paid_amount']);
            }
            unset($row);
        }
        if (collect($rows)->contains('amount_discrepancy', true)) $reasons[] = 'amount_discrepancy';
        if (collect($sessionReview)->contains(fn ($row) => $row['outside_contract_sessions'] > 0)) $reasons[] = 'outside_contract_sessions';
        if (collect($rows)->contains('payment_status', 'unknown')) $reasons[] = 'unbilled_month';
        $selected = collect($rows)->first(fn ($row) => in_array($row['payment_status'], ['unpaid', 'partial'], true))
            ?? collect($rows)->firstWhere('payment_status', 'unknown') ?? end($rows);
        return ['periods' => $rows, 'billing_period' => $selected['billing_period'],
            'payment_status' => $review ? 'review_required' : $selected['payment_status'], 'review_required' => $review,
            'review_reasons' => array_values(array_unique($reasons)),
            'attribution_ambiguous' => $review || $attributionAmbiguous,
            'contract_start' => $start ?: null, 'contract_end' => $end ?: null,
            'registered_paid_amount' => $invoices->isEmpty() ? null : (int) $invoices->sum(fn ($invoice) => $invoice->payments->isEmpty()
                ? max(0, (int) $invoice->PaidAmount) : $this->amounts->resolve($invoice, $course)['net_applied']),
            'session_review' => $sessionReview];
    }

    /**
     * in-app #510 / #518, DISPLAY ONLY (course list / course manager; never feed this to a money guard): a running period
     * whose held-lesson total is still below the bill because lessons remain scheduled is not 需核對. batch() itself is unchanged.
     *
     * @param array<string, mixed> $summary one batch() entry
     * @return array<string, mixed>
     */
    public function forDisplay(array $summary): array
    {
        $rows = $summary['periods'] ?? [];
        $defers = fn ($p) => !empty($p['amount_deferred']) && empty($p['amount_undeferrable']);
        if (!collect($rows)->contains($defers)) return $summary;
        foreach ($rows as &$row) {
            if (!$defers($row)) continue;
            // A deferred bill may have been repriced to the (0) lesson total; show the stored bill, which is what is owed.
            $row['amount_discrepancy'] = false;
            $row['charge'] = $row['stored_charge'];
            $row['payment_status'] = $row['paid_amount'] >= $row['charge'] ? 'paid' : ($row['paid_amount'] > 0 ? 'partial' : 'unpaid');
            $row['outstanding_amount'] = max(0, $row['charge'] - $row['paid_amount']);
        }
        unset($row);
        $reasons = array_values(array_filter($summary['review_reasons'] ?? [], fn ($r) => $r !== 'amount_discrepancy'
            || collect($rows)->contains('amount_discrepancy', true)));
        $review = $reasons !== [] || collect($rows)->contains('payment_status', 'unknown');
        $selected = collect($rows)->first(fn ($row) => in_array($row['payment_status'], ['unpaid', 'partial'], true))
            ?? collect($rows)->firstWhere('payment_status', 'unknown') ?? end($rows);

        return ['periods' => $rows, 'review_reasons' => $reasons, 'review_required' => $review,
            'payment_status' => $review ? 'review_required' : $selected['payment_status'],
            'billing_period' => $selected['billing_period'],
            'attribution_ambiguous' => $review || ($summary['attribution_ambiguous'] ?? false)] + $summary;
    }

    /** A running period only defers while a scheduled lesson (not cancelled/voided/held) is still to come inside it. */
    private function hasUpcomingScheduledLesson(Collection $sessions, string $start, string $end): bool
    {
        $today = Carbon::now('Asia/Taipei')->toDateString();

        return $end >= $today && $sessions->contains(function ($session) use ($start, $end, $today) {
            $date = substr((string) $session->SessionDate, 0, 10);
            return (string) $session->Status === 'scheduled' && $date >= max($start, $today) && $date <= $end;
        });
    }
}
