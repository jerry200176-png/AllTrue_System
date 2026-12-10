<?php

namespace App\Services\Billing;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\StudentClass;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;

/**
 * Contract Money Verdict: the one place that answers "what does this contract owe / what is applied / what is
 * its status / which period is current / which lessons are covered". Truth (Founder 1A): invoices + Payment rows;
 * the legacy StudentClass.Paid flag only when the course has no non-void invoice at all.
 *
 * Implementation today = BillingPayableResolver (course status) + InvoiceAmountReconciliationService (per-invoice
 * kernel) + MonthlyBillingService (lesson coverage). Callers move onto this one at a time (ARCH2).
 */
final class ContractMoneyVerdict
{
    public function __construct(
        private BillingPayableResolver $resolver,
        private InvoiceAmountReconciliationService $invoiceAmounts,
    ) {
    }

    public function forCourse(StudentClass $course): ?ContractVerdict
    {
        return $this->forCourses([$course])[(int) $course->getKey()] ?? null;
    }

    /**
     * @param iterable<StudentClass> $courses
     * @return array<int, ContractVerdict> keyed by StudentClass ID
     */
    public function forCourses(iterable $courses, bool $activeOwnedOnly = false): array
    {
        $courses = collect($courses)->keyBy(fn (StudentClass $c) => (int) $c->getKey());
        $out = [];
        $ids = $courses->keys()->all();
        $statuses = $activeOwnedOnly ? $this->resolver->activeOwnedCourseStatuses($ids, $courses)
            : $this->resolver->courseStatusesByStudentClassIds($ids, $courses);
        foreach ($statuses as $id => $s) {
            $periods = $s['periods'];
            $invoiceId = $s['current_invoice_id'];
            $current = $invoiceId === null ? null : collect($periods)->first(fn ($p) => in_array($invoiceId, $p['invoice_ids'], true));
            $out[$id] = new ContractVerdict(
                $id, (string) $s['status'], (int) $s['payable_total'], (int) $s['applied'], (int) $s['outstanding'],
                (int) $s['overpaid'], (string) $s['source'], $invoiceId, $current['billing_period'] ?? null, $periods,
            );
        }

        return $out;
    }

    /**
     * Every lesson of one contract tagged paid | partial | unpaid | no_invoice (best state wins when invoices overlap).
     *
     * @return list<array<string, mixed>> ClassSession::sessionsForPaymentSlip rows plus `payment`
     */
    public function lessons(StudentClass $course): array
    {
        $courseId = (int) $course->getKey();
        $invoices = Invoice::with(['items', 'studentClass', 'payments:id,InvoiceID,Amount,Method'])
            ->where(fn ($q) => $q->where('StudentClassID', $courseId)
                ->orWhereHas('items', fn ($items) => $items->where('StudentClassID', $courseId)))
            ->whereNotIn('Status', ['void', 'cancelled', Invoice::STATUS_ESTIMATE]) // an estimate bill pays for no lesson
            ->get();

        $rank = ['unpaid' => 1, 'partial' => 2, 'paid' => 3];
        $paymentBySession = [];
        // An item may link this course to an invoice issued for another course. Batch all monthly heads.
        $monthlyIds = $invoices->count() > 1 ? $invoices->pluck('studentClass')->filter(fn ($c) => $c?->ScheduleMode === 'date')
            ->pluck('ID')->unique()->values()->all() : [];
        $monthlyBilling = $this->invoiceAmounts->preloadSessions($monthlyIds);
        try {
            foreach ($invoices as $invoice) {
                $projection = $this->invoiceAmounts->resolve($invoice, $invoice->getRelationValue('studentClass'));
                $state = ($projection['outstanding_amount'] <= 0 && $projection['total_amount'] > 0) || $invoice->freeGiftHolds($invoice->getRelationValue('studentClass'))
                    ? 'paid' // #3991: a marked 免費／贈送 term is settled
                    : ($projection['net_applied'] > 0 ? 'partial' : 'unpaid');
                foreach ($monthlyBilling->invoiceCoveredSessions($invoice, $projection) as $row) {
                    $id = (int) ($row['class_session_id'] ?? 0);
                    if ($id > 0 && ($rank[$paymentBySession[$id] ?? ''] ?? 0) < $rank[$state]) {
                        $paymentBySession[$id] = $state;
                    }
                }
            }
        } finally {
            $this->invoiceAmounts->forgetPreloadedSessions();
        }

        return array_map(function (array $row) use ($paymentBySession) {
            $row['payment'] = $paymentBySession[$row['class_session_id']] ?? 'no_invoice';

            return $row;
        }, ClassSession::sessionsForPaymentSlip([$courseId]));
    }
}
