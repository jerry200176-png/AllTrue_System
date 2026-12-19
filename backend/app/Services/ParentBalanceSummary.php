<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\StudentClass;
use Illuminate\Support\Collection;

/** One scoped projection for the parent's home, bill list and detail rows. */
class ParentBalanceSummary
{
    public function __construct(private InvoiceAmountReconciliationService $amounts)
    {
    }

    /** Courses are the visible or still-owing courses in the active student / campus scope. */
    public function forDashboard(Collection $courses, Collection $studentCampuses, Collection $alerts, array $statuses): array
    {
        $courses = $courses->keyBy('ID');
        $invoices = $courses->isEmpty() ? collect() : Invoice::with(['items', 'payments'])
            ->whereIn('StudentID', $studentCampuses->keys())
            ->whereIn('StudentClassID', $courses->keys())
            ->forLinkedCourseOwner()->activeBill()
            ->orderByDesc('IssueDate')->get();

        $monthly = $courses->only($invoices->pluck('StudentClassID')->all())
            ->where('ScheduleMode', 'date')->pluck('ID')->all();
        $rows = $billed = $openIds = [];
        $totalDue = $openCount = 0;
        $earliest = null;
        $hasBill = false;
        [$review, $multiple] = $this->monthlyChecks($courses, $statuses);
        try {
            $this->amounts->preloadSessions($monthly);
            foreach ($invoices as $invoice) {
                $id = (int) $invoice->StudentClassID;
                $course = $courses->get($id);
                $amount = $this->amounts->resolve($invoice, $course);
                $hasBill = $hasBill || !$amount['is_estimate'];
                $due = $amount['outstanding_amount'];
                if ($this->needsReview($course, $invoice, $amount, $statuses[$id] ?? [], isset($multiple[$invoice->id]))) {
                    $review = true;
                    $due = null;
                } elseif ($due > 0) {
                    $billed[$id] = true;
                    $openIds[] = (int) $invoice->id;
                    $totalDue += $due;
                    $openCount++;
                    $date = substr((string) $invoice->DueDate, 0, 10);
                    if ($date !== '' && ($earliest === null || $date < $earliest)) {
                        $earliest = $date;
                    }
                }
                $campus = $studentCampuses->get((int) $invoice->StudentID);
                $rows[] = array_replace($invoice->toArray(), [
                    'campus_id' => $campus['campus_id'], 'campus_name' => $campus['campus_name'],
                    'TotalAmount' => $amount['total_amount'],
                    'amount_applied' => $amount['applied_amount'], 'amount_due' => $due,
                ]);
            }
        } finally {
            $this->amounts->forgetPreloadedSessions();
        }

        // A student may owe for a course with no bill yet. Never quote a partial sum as the total.
        $missing = array_diff($alerts->pluck('class_id')->all(), array_keys($billed));
        if ($missing && $openIds) {
            // Use the resolver's same-student, positive-line rules. Count each shared bill just once.
            $covered = Invoice::standaloneCountLineBills($missing)->whereIn('Invoice.id', $openIds)->pluck('course.ID');
            $missing = array_diff($missing, $covered->all());
        }
        $unbilled = $missing !== [];
        $status = match (true) {
            $review || ($unbilled && $openCount > 0) => 'review_required',
            $unbilled => 'unbilled',
            $openCount > 0 => 'unpaid',
            !$hasBill => 'not_due',
            default => 'paid',
        };

        return [
            'invoices' => $rows, 'invoices_available' => true,
            'amount_due' => $review || $unbilled ? null : $totalDue, 'amount_due_status' => $status,
            'amount_due_count' => $openCount, 'amount_due_date' => $earliest,
        ];
    }

    /** Unlimited monthly contracts can have no course alert, even when a month is missing. */
    private function monthlyChecks(Collection $courses, array $statuses): array
    {
        $review = false;
        $multiple = [];
        $monthly = $courses->where('ScheduleMode', 'date');
        $paused = StudentClass::unstartedPauseIds($monthly->where('Stop', 1)->pluck('ID')->all());
        foreach ($monthly as $course) {
            $id = (int) $course->ID;
            if ($course->isTerminalMoneyClosure() || isset($paused[$id])) continue;
            $state = $statuses[$id] ?? [];
            $status = $state['status'] ?? '';
            if ($status === 'unbilled' && ($state['outstanding'] ?? 0) > 0) $review = true;
            if ($status === 'review_required'
                && (($state['source'] ?? '') === 'none' || ($state['uncovered_sessions'] ?? 0) > 0)) $review = true;
            foreach ($state['periods'] ?? [] as $period) {
                if ($period['status'] === 'review_required') $review = true;
                if (count($period['invoice_ids']) > 1) {
                    foreach ($period['invoice_ids'] as $invoiceId) $multiple[$invoiceId] = true;
                }
            }
        }

        return [$review, $multiple];
    }

    private function needsReview(StudentClass $course, Invoice $invoice, array $amount, array $state, bool $multiple): bool
    {
        if ($amount['is_estimate']) return false;
        // A monthly price covers all lessons. Never charge it twice or call a repriced zero a receipt.
        if ($multiple && ($amount['repriceable'] || $amount['amount_discrepancy'])) return true;
        if ($amount['amount_discrepancy'] && $amount['total_amount'] === 0) return true;
        if ($amount['outstanding_amount'] <= 0) return false;

        return $course->isTerminalMoneyClosure() || ($state['status'] ?? '') === 'free'
            || strtolower(trim((string) $invoice->Status)) === 'paid'
            || ($invoice->payments->isEmpty() && (int) $invoice->PaidAmount > 0)
            || BillingPayableResolver::isAmountPendingConfirmation($course, $state)
            || BillingPayableResolver::isMonthOpenBill($state, (int) $invoice->id); // Founder 2026-12-19: no amount before month end
    }

    public static function unavailable(): array
    {
        return [
            'invoices' => [], 'invoices_available' => false,
            'amount_due' => null, 'amount_due_status' => 'review_required',
            'amount_due_count' => 0, 'amount_due_date' => null,
        ];
    }
}
