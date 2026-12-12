<?php

namespace App\Services;

use App\Models\Invoice;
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
        // Monthly contracts with no session limit do not produce a course alert.
        // An older paid bill cannot settle a month with uncovered lessons.
        $review = $courses->contains(static function ($course) use ($statuses): bool {
            $state = $statuses[(int) $course->ID] ?? [];
            return $course->ScheduleMode === 'date' && ($state['status'] ?? '') === 'review_required'
                && (($state['uncovered_sessions'] ?? 0) > 0
                    || collect($state['periods'] ?? [])->contains('status', 'review_required'));
        });
        try {
            $this->amounts->preloadSessions($monthly);
            foreach ($invoices as $invoice) {
                $id = (int) $invoice->StudentClassID;
                $course = $courses->get($id);
                $amount = $this->amounts->resolve($invoice, $course);
                $hasBill = $hasBill || !$amount['is_estimate'];
                $due = $amount['outstanding_amount'];
                if ($due > 0 && (($statuses[$id]['status'] ?? '') === 'free'
                    || strtolower(trim((string) $invoice->Status)) === 'paid'
                    || BillingPayableResolver::isAmountPendingConfirmation($course, $statuses[$id] ?? []))) {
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

    public static function unavailable(): array
    {
        return [
            'invoices' => [], 'invoices_available' => false,
            'amount_due' => null, 'amount_due_status' => 'review_required',
            'amount_due_count' => 0, 'amount_due_date' => null,
        ];
    }
}
