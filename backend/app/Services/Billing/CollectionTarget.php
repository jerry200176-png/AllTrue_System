<?php

namespace App\Services\Billing;

use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\StudentClass;
use App\Services\BillingPayableResolver;
use App\Services\MonthlyBillingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One home for the rules of money landing on a course, so every path that records a payment applies the same ones
 * (confirm(), and the receipt move of #5113): which courses may take money at all ({@see gate()}), and what a payment
 * settles afterwards ({@see settle()}: the course Paid flag and a shared package's paid mark). Extracted unchanged from
 * PaymentReportController.
 */
final class CollectionTarget
{
    /**
     * confirm()'s course gate, in confirm()'s order: a waived or refunded contract, a tutoring or zero-fee course, and a month
     * another course's live bill already carries take no money. Null = the money may land; otherwise the exact refusal
     * confirm() answers. $invoiceId is the bill the money would land on (null = none named yet).
     */
    public static function gate(?StudentClass $sc, ?int $invoiceId = null, mixed $paymentDate = null): ?JsonResponse
    {
        // Founder 2026-12-06: an estimate bill takes no money, by confirm or by a receipt move.
        $estimate = $invoiceId !== null && Invoice::query()->whereKey($invoiceId)->where('Status', Invoice::STATUS_ESTIMATE)->exists()
            ? response()->json(['message' => Invoice::ESTIMATE_REFUSAL, 'code' => 'estimate_bill_not_collectible'], 422) : null;

        // Founder 2026-12-19 (in-app #680): nor a bill whose month is still open (settled at month end).
        $monthOpen = $estimate === null && $invoiceId !== null ? app(RecordGate::class)->monthOpenBillRefusal(Invoice::query()->find($invoiceId)) : null;

        return self::courseGate($sc) ?? $estimate ?? $monthOpen ?? ($sc ? self::sharedBillRefusal($sc, $invoiceId, $paymentDate) : null);
    }

    /** The course half of {@see gate()} (waived / refunded, then tutoring / zero-fee), for callers that batch the shared-month half. */
    public static function courseGate(?StudentClass $sc): ?JsonResponse
    {
        return ContractMoneyState::waivedRefusal($sc, '此合約已確認不收，不能再確認回報') ?? ($sc ? self::tutoringRefusal($sc) : null);
    }

    /** A monthly month already on another course's live (shared) bill is collected there, never again on this course (#4867). */
    public static function sharedBillRefusal(StudentClass $course, ?int $invoiceId, mixed $paymentDate): ?JsonResponse
    {
        if ($course->getAttribute('ScheduleMode') !== 'date') {
            $standaloneCount = (string) ($course->ScheduleMode ?? 'count') === 'count' && (int) $course->PackageID === 0;
            if (!$standaloneCount) {
                return null;
            }
            $carrier = Invoice::standaloneCountLineBills([(int) $course->ID])->orderBy('Invoice.id')->value('Invoice.id');
            if ($carrier === null) {
                return null;
            }
            $ownOpenBill = Invoice::query()->where('StudentClassID', $course->ID)->where('StudentID', $course->StudentID)
                ->notVoided()->where('TotalAmount', '>', 0)
                ->when($invoiceId !== null, fn ($q) => $q->whereKey($invoiceId))
                ->whereRaw('Invoice.TotalAmount > ' . Invoice::netPaidSql())->exists();

            return $ownOpenBill ? null : response()->json([
                'message' => sprintf('這門課的費用已列在帳單 #%d，請在原帳單處理收款。沒有新增任何收款。', $carrier),
                'code' => 'course_on_shared_bill', 'invoice_id' => (int) $carrier,
            ], 422);
        }
        $id = (int) $course->getKey();
        $own = $invoiceId === null ? null : Invoice::where('id', $invoiceId)->where('StudentClassID', $id)->value('billing_period');
        $carriers = Invoice::query()->notVoided()->where('StudentClassID', '!=', $id)
            ->whereHas('items', fn ($q) => $q->where('StudentClassID', $id))->orderBy('id')->get();
        $shared = self::carrierOf($course, $own, $paymentDate, $carriers);

        return $shared === null ? null : response()->json([
            'message' => sprintf('這個月的課已經在另一門課的帳單上（帳單 #%d），請從那門課的帳單收款，不能再收一次。沒有新增任何收款。', $shared->id),
            'code' => 'period_on_shared_bill', 'invoice_id' => (int) $shared->id,
        ], 422);
    }

    /** @param list<int> $invoiceIds @return list<int> Candidate item course locks before the report or invoice locks. */
    public static function invoiceLineCourseIds(array $invoiceIds): array
    {
        return $invoiceIds === [] ? [] : DB::table('InvoiceItem')
            ->whereIn('InvoiceID', $invoiceIds)->where('Amount', '>', 0)->where('StudentClassID', '>', 0)
            ->distinct()->pluck('StudentClassID')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Call with the invoice already locked, and only course rows acquired before any report or bill lock.
     * Recheck the current positive items before the payment rows; a stale scope rolls the transaction back.
     *
     * @param Collection<int, StudentClass> $lockedCourses
     * @param list<int> $courseLockIds The IDs taken to the locking query, including references to deleted courses
     */
    public static function lockInvoiceLineCourses(Invoice $invoice, Collection $lockedCourses, array $courseLockIds): Collection
    {
        if ((int) $invoice->TotalAmount <= 0) {
            return collect();
        }
        $ids = $invoice->items()->where('Amount', '>', 0)->where('StudentClassID', '>', 0)
            ->orderBy('id')->lockForUpdate()->pluck('StudentClassID')->map(fn ($id) => (int) $id)->unique();
        $lineIds = $ids->reject(fn ($id) => $id === (int) $invoice->StudentClassID);
        if ($lineIds->diff($courseLockIds)->isNotEmpty()) {
            abort(response()->json([
                'message' => '帳單所屬課程已變更，請重新載入後再試。沒有變更帳款。',
                'code' => 'invoice_owner_changed',
            ], 409));
        }
        return $lockedCourses->only($lineIds->all())->filter(fn (StudentClass $course) => (int) $course->StudentID === (int) $invoice->StudentID
            && (int) $course->PackageID === 0 && (string) ($course->ScheduleMode ?? 'count') === 'count'
            && !$course->isTerminalMoneyClosure());
    }

    /** @param Collection<int, StudentClass> $lineCourses from lockInvoiceLineCourses() in this transaction */
    public static function syncInvoiceLineCourses(Invoice $invoice, Collection $lineCourses, bool $reversal): void
    {
        foreach ($lineCourses as $course) {
            if ($reversal) {
                if ($course->Paid) {
                    $id = (int) $course->ID;
                    self::unsettle($course, null, Invoice::courseHasLiveBill($id));
                }
            } else {
                self::settle($course, null, (string) $invoice->Status, false, null);
            }
        }
    }

    /**
     * {@see sharedBillRefusal()} for many bills at once, one query for every carrier (the receipt-move picker, #5113).
     *
     * @param iterable<Invoice> $invoices each bill's own course is $courses[StudentClassID]
     * @param Collection<int, StudentClass> $courses
     * @return list<int> ids of the bills whose month another course's live bill already carries
     */
    public static function sharedBillRefusedIds(iterable $invoices, Collection $courses, mixed $paymentDate): array
    {
        $dated = collect($invoices)->filter(fn (Invoice $i) => $courses->get((int) $i->StudentClassID)?->getAttribute('ScheduleMode') === 'date');
        if ($dated->isEmpty()) {
            return [];
        }
        $ids = $dated->pluck('StudentClassID')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $carriers = Invoice::query()->notVoided()->with('items')->whereHas('items', fn ($q) => $q->whereIn('StudentClassID', $ids))->orderBy('id')->get();
        $refused = [];
        foreach ($dated as $invoice) {
            $id = (int) $invoice->StudentClassID;
            $mine = $carriers->filter(fn (Invoice $c) => (int) $c->StudentClassID !== $id && $c->items->contains(fn ($item) => (int) $item->StudentClassID === $id));
            if (self::carrierOf($courses->get($id), $invoice->billing_period, $paymentDate, $mine) !== null) {
                $refused[] = (int) $invoice->id;
            }
        }

        return $refused;
    }

    /** @param Collection<int, Invoice> $carriers live bills of other courses with an item of $course, ascending id */
    private static function carrierOf(StudentClass $course, ?string $ownPeriod, mixed $paymentDate, Collection $carriers): ?Invoice
    {
        $monthlyBilling = app(MonthlyBillingService::class);
        $id = (int) $course->getKey();
        $period = preg_match('/^\d{4}-\d{2}$/', (string) $ownPeriod) ? (string) $ownPeriod : $monthlyBilling->collectionPeriodFor($course, $paymentDate);
        $from = Carbon::createFromFormat('!Y-m', $period)->startOfMonth()->toDateString();
        $to = Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->toDateString();

        return $carriers->first(function (Invoice $invoice) use ($id, $period, $from, $to, $monthlyBilling) {
            // #4874: each dated item of this course counts on its own, so a gap between two items (B's Aug + Oct) is not
            // refused; same rule as MonthlyBillingService::oldestUncoveredMonth.
            $dated = $invoice->loadMissing('items')->getRelationValue('items')
                ->filter(fn ($item) => (int) ($item->StudentClassID ?? 0) === $id && $item->PeriodStart && $item->PeriodEnd);
            if ($dated->isNotEmpty()) {
                return $dated->contains(fn ($item) => Carbon::parse($item->PeriodStart)->toDateString() <= $to
                    && Carbon::parse($item->PeriodEnd)->toDateString() >= $from);
            }
            [$start, $end] = $monthlyBilling->serviceRangeForCourse($invoice, $id);

            return $start !== null ? $start <= $to && $end >= $from : (string) $invoice->billing_period === $period;
        });
    }

    /** A tutoring course, or one the resolver calls `free` (#3203), has no payment obligation; fail open on a resolver error. */
    public static function tutoringRefusal(mixed $course, bool $explicitFreeGift = false): ?JsonResponse
    {
        if (!$course instanceof StudentClass) {
            return null;
        }

        if (strtolower(trim((string) ($course->ClassType ?? ''))) === 'tutoring') {
            return response()->json([
                'message' => '輔導課無須繳費，不能建立付款回報、收款或付款義務。請先檢查課程帳務資料。',
                'code' => 'tutoring_no_payment_obligation',
            ], 422);
        }
        // #3203: any course the resolver calls `free` (e.g. a 0-total trial) has no payment obligation either.
        // Only 0-charge courses can be free; paid courses skip this and keep the later fail-closed guards.
        if ((int) ($course->Charge ?? 0) > 0 || $explicitFreeGift) {
            return null;
        }
        $id = (int) $course->getKey();
        try {
            $free = (app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id])[$id]['status'] ?? null) === 'free';
        } catch (\Throwable $e) {
            $free = false; // the duplicate-payment guard below fails closed on its own
        }
        if ($free) {
            return response()->json([
                'message' => '這門課金額為 0，無須繳費，不能建立付款回報、收款或付款義務。',
                'code' => 'zero_fee_no_payment_obligation',
            ], 422);
        }

        return null;
    }

    /** A monthly pause stored as a close before #6456 (no recorded end): paid, it stays resumable (`completed`), not 結案. */
    private static function isOldMonthlyPause(StudentClass $sc): bool
    {
        return (string) ($sc->getAttribute('ScheduleMode') ?? 'count') !== 'count' && !StudentClass::hasRecordedEnd((int) $sc->getKey());
    }

    /**
     * What a payment settles once its bill is recomputed. F7 S7: only the resolver (all non-void invoices) may settle the
     * course; a partial leaves Paid=0. A count package is one shared obligation; a monthly ('date') member settles only itself
     * (#3892 D4, in-app #478); a bill billed at the entered amount because the package price is unknown never marks it (#4597).
     */
    public static function settle(?StudentClass $sc, ?CoursePackage $package, string $billStatus, bool $enteredOnlyPackageBill, mixed $paymentDate): void
    {
        if ($sc && !$sc->Paid && self::resolvedPaid($sc)) {
            $sc->update([
                'Paid' => 1,
                'PayDate' => Carbon::today()->toDateString(),
                'closed_reason' => $sc->getAttribute('closed_reason') === 'settled_pending'
                    ? (self::isOldMonthlyPause($sc) ? 'completed' : 'settled')
                    : $sc->getAttribute('closed_reason'),
            ]);
        }
        if ($package && $billStatus === 'paid' && !$enteredOnlyPackageBill && $sc->getAttribute('ScheduleMode') !== 'date') {
            $paidAt = Carbon::make($paymentDate)?->toDateString()
                ?? Carbon::today()->toDateString();
            PackagePaidMarks::mark($package, $paidAt);
        }
    }

    /**
     * As Invoice::mayOweSql (#3891): a stored-paid bill of a PAID shared package stays settled (待核對) and takes no more money;
     * an unpaid package holds nothing.
     *
     * @param list<int>|null $paidPackageCourseIds
     */
    public static function packagePaidHold(int $courseId, string $billStatus, ?array $paidPackageCourseIds = null): bool
    {
        // $paidPackageCourseIds: a batch caller's paidPackageCourseIds() result for many courses (null = look this one up).
        return $billStatus === 'paid' && in_array($courseId, $paidPackageCourseIds ?? self::paidPackageCourseIds([$courseId]), true);
    }

    /**
     * The courses (of $courseIds) whose shared package is marked paid: the lookup behind {@see packagePaidHold()}, one query for many.
     *
     * @param list<int> $courseIds
     * @return list<int>
     */
    public static function paidPackageCourseIds(array $courseIds): array
    {
        return $courseIds === [] ? [] : StudentClass::query()->join('course_packages', 'course_packages.id', '=', 'StudentClass.PackageID')
            ->whereIn('StudentClass.ID', $courseIds)->where('course_packages.paid', true)->pluck('StudentClass.ID')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * void()'s rule for what taking money back unsettles: a count package whose bill is no longer paid reopens (its mark and
     * every owner member's, #4597); the course keeps Paid only while a live bill backs it and the resolver still says paid
     * (F7 S7, #436, G-009). $package is the course's locked package when the bill is no longer paid, else null.
     *
     * @return int the course's Paid flag afterwards
     */
    public static function unsettle(StudentClass $sc, ?CoursePackage $package, bool $ledgerBacked): int
    {
        if ($package !== null && strtolower((string) ($sc->getAttribute('ScheduleMode') ?? 'count')) !== 'date' && (int) $package->student_id === (int) $sc->StudentID) {
            PackagePaidMarks::drop($sc, $package);
        }
        if ($ledgerBacked && self::resolvedPaid($sc)) {
            return (int) $sc->Paid;
        }
        StudentClass::recordSystemEnd($sc); // an ended course that owes again stays ended
        $reopen = $sc->getAttribute('closed_reason') === 'settled' ? ['closed_reason' => 'settled_pending'] : [];
        $sc->update(['Paid' => 0, 'PayDate' => null] + $reopen);

        return 0;
    }

    /** RFC §R4: round(rate × total_sessions) for a per-session count package; null when it cannot be determined. */
    public static function packagePrice(CoursePackage $package): ?int
    {
        $rate = (float) ($package->rate ?? 0);
        $total = (int) ($package->total_sessions ?? 0);

        return ($package->rate_unit ?? null) === 'session' && $rate > 0 && $total > 0 ? (int) round($rate * $total) : null;
    }

    private static function resolvedPaid(StudentClass $sc): bool
    {
        $id = (int) $sc->ID;

        return (app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$id])[$id]['status'] ?? null) === 'paid';
    }
}
