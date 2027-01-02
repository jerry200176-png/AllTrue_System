<?php

namespace App\Http\Controllers;

use App\Models\Campus;
use App\Models\FeeCharge;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Billing\BillingPeriodInvoiceExists;
use App\Services\Billing\CollectionTarget;
use App\Services\Billing\ContractMoneyState;
use App\Services\Billing\InvoiceIssuer;
use App\Services\Billing\MonthlyBillFreeze;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\MonthlyBillingService;
use App\Support\DeadlockRetry;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BillingController extends Controller
{
    public function __construct(
        private InvoiceAmountReconciliationService $invoiceAmounts,
        private MonthlyBillingService $monthlyBilling
    )
    {
    }

    public function index(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));

        $query = Invoice::query();

        // 與學生列表一致：依分校／可管校區篩選（Invoice 本身無 CampusID，經 Student 關聯）
        if ($request->filled('branch_id') || $request->filled('campus_id')) {
            $cid = (int) ($request->input('branch_id') ?? $request->input('campus_id'));
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($cid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->whereHas('student', function ($q) use ($cid) {
                $q->where('CampusID', $cid);
            });
        } elseif (!empty($campusIds)) {
            $query->whereHas('student', function ($q) use ($campusIds) {
                $q->whereIn('CampusID', $campusIds);
            });
        }

        if ($request->filled('student_id')) {
            $query->where('StudentID', (int) $request->input('student_id'));
        }

        if ($request->filled('status')) {
            $query->where('Status', $request->input('status'));
        } else {
            $query->notVoided();
        }

        $invoices = $query
            ->with([
                'student',
                'studentClass',
                'payments' => fn ($payment) => $payment->select(['id', 'InvoiceID', 'Amount', 'Method']),
                'items',
                'items.studentClass',
            ])
            ->orderBy('id', 'desc')
            ->paginate(20);

        /** @var \Illuminate\Pagination\LengthAwarePaginator<int, Invoice> $invoices */
        $invoices->getCollection()->transform(function (Invoice $invoice) {
            $projection = $this->invoiceAmounts->resolve($invoice, $invoice->getRelationValue('studentClass'));
            $invoice->setAttribute('TotalAmount', $projection['total_amount']);
            $invoice->setAttribute('stored_total_amount', $projection['stored_total_amount']);
            $invoice->setAttribute('computed_total_amount', $projection['computed_total_amount']);
            $invoice->setAttribute('amount_source', $projection['amount_source']);
            $invoice->setAttribute('amount_discrepancy', $projection['amount_discrepancy']);
            $invoice->setAttribute('period_sessions', $projection['period_sessions']);
            return $invoice;
        });

        return response()->json($invoices);
    }

    public function store(Request $request, InvoiceIssuer $issuer)
    {
        $data = $request->validate([
            'StudentID' => 'required|integer',
            'StudentClassID' => 'nullable|integer',
            'IssueDate' => 'required|date',
            'DueDate' => 'nullable|date',
            'TotalAmount' => 'required|integer|min:0',
            'billing_period' => 'nullable|date_format:Y-m',
            'Note' => 'nullable|string|max:255',
            'Items' => 'nullable|array',
            'Items.*.Description' => 'required_with:Items|string|max:255',
            'Items.*.Amount' => 'required_with:Items|integer|min:0',
            'Items.*.StudentClassID' => 'nullable|integer',
            'Items.*.PeriodStart' => 'nullable|date',
            'Items.*.PeriodEnd' => 'nullable|date',
            'MonthlySplit' => 'nullable|boolean',
            'SplitStart' => 'nullable|date',
            'SplitEnd' => 'nullable|date|after_or_equal:SplitStart',
        ]);
        // #3991 (Founder 2026-10-13): a missing or 0 fee is never free by itself. The only NT$0 bill is the single-course,
        // single-term 免費／贈送 bill recorded from 登記收款 (director-record), which checks the course's fee evidence.
        if ((int) $data['TotalAmount'] === 0) {
            return response()->json([
                'message' => 'NT$0 帳單請從「登記收款」勾選「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」登錄；沒填費用的課程請先設定費用。沒有建立任何帳單。',
                'code' => 'zero_amount_unmarked',
            ], 422);
        }

        // Campus scope: the invoice student, the anchor contract and every item contract.
        $this->assertInvoiceStudentCampusAllowed($request, (int) (Student::query()->whereKey($data['StudentID'])->value('CampusID') ?? 0));
        $itemCourseIds = collect($data['Items'] ?? [])->pluck('StudentClassID')->push($data['StudentClassID'] ?? null)
            ->filter()->map(fn ($id) => (int) $id)->unique()->all();
        foreach (StudentClass::with('student:id,CampusID')->whereIn('ID', $itemCourseIds)->get() as $itemCourse) {
            $this->assertInvoiceStudentCampusAllowed($request, (int) $itemCourse->student?->CampusID);
        }

        return DB::transaction(function () use ($data, $issuer) {
            // Lock order everywhere: student, then courses, then invoices. Purge locks the student
            // first too, so an invoice can never be written for a student deleted concurrently (#3593).
            if (!Student::query()->whereKey($data['StudentID'])->lockForUpdate()->first(['id'])) {
                return response()->json(['message' => '找不到此學生，可能已被刪除'], 404);
            }
            // Lock every referenced course once, in ID order, so concurrent multi-course invoices cannot deadlock.
            $courseIds = collect([$data['StudentClassID'] ?? null])->merge(array_column($data['Items'] ?? [], 'StudentClassID'))
                ->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($courseIds !== []) {
                $found = StudentClass::query()->whereIn('ID', $courseIds)->orderBy('ID')->lockForUpdate()->get();
                if ($found->count() !== count($courseIds)) {
                    return response()->json(['message' => '找不到部分課程，可能已被刪除'], 404); // never bill a deleted contract
                }
                // #3991: a bill is fee evidence for its courses, so every course on it must belong to the billed student.
                if ($found->contains(fn (StudentClass $c) => (int) $c->getAttribute('StudentID') !== (int) $data['StudentID'])) {
                    return response()->json([
                        'message' => '帳單上的課程不屬於這位學生，不能建立帳單。沒有建立任何帳單。',
                        'code' => 'invoice_course_student_mismatch',
                    ], 422);
                }
                // #6071: an ended count contract with no bill is billed for its lessons taught at most (alone or on a shared bill).
                foreach ($found as $billedCourse) {
                    $courseId = (int) $billedCourse->ID;
                    $taughtOnly = app(\App\Services\BillingPayableResolver::class)->endedCountOwed($courseId);
                    \App\Services\Billing\LessonPriceChange::guardInvoice($billedCourse, $data, $taughtOnly);
                    // An item with no course of its own belongs to the bill's header course (InvoiceIssuer::issue), and so does
                    // whatever part of the total the items of other courses do not explain.
                    $header = (int) ($data['StudentClassID'] ?? 0);
                    $itemsOf = fn (bool $mine) => (int) collect($data['Items'] ?? [])
                        ->filter(fn ($item) => (((int) ($item['StudentClassID'] ?? 0) ?: $header) === $courseId) === $mine)->sum('Amount');
                    $asked = count($courseIds) === 1 ? (int) $data['TotalAmount']
                        : ($courseId === $header ? max($itemsOf(true), (int) $data['TotalAmount'] - $itemsOf(false)) : $itemsOf(true));
                    if ($taughtOnly !== null && $asked > $taughtOnly) {
                        return response()->json([
                            'message' => '這門課已結束，只收已上堂數：最多 NT$' . number_format($taughtOnly) . '。沒有建立任何帳單。',
                            'code' => 'ended_course_taught_only', 'max_amount' => $taughtOnly,
                        ], 422);
                    }
                }
            }
            if (!empty($data['StudentClassID'])) {
                $course = StudentClass::query()->whereKey($data['StudentClassID'])->lockForUpdate()->first();
                if ($refusal = ContractMoneyState::waivedRefusal($course, '此合約已確認不收，不能再建立帳單', 'course_waived')) {
                    return $refusal;
                }
                if ($course && strtolower(trim((string) ($course->ClassType ?? ''))) === 'tutoring') {
                    return response()->json([
                        'message' => '輔導課無須繳費，不能建立帳單或付款義務。請先檢查課程帳務資料。',
                        'code' => 'tutoring_no_payment_obligation',
                    ], 422);
                }
            }
            $tutoringItem = StudentClass::query()->whereIn('ID', $courseIds)
                ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) = 'tutoring'")->exists();
            if ($tutoringItem) {
                return response()->json([
                    'message' => '輔導課無須繳費，不能建立帳單或付款義務。請先檢查課程帳務資料。',
                    'code' => 'tutoring_no_payment_obligation',
                ], 422);
            }
            $scheduleModeAtIssue = !empty($data['StudentClassID'])
                ? StudentClass::where('ID', $data['StudentClassID'])->first()?->ScheduleMode
                : null;
            $items = $data['Items'] ?? [];

            if (empty($items) && !empty($data['MonthlySplit']) && !empty($data['SplitStart']) && !empty($data['SplitEnd'])) {
                $items = $this->buildMonthlySplitItems(
                    $data['TotalAmount'],
                    $data['SplitStart'],
                    $data['SplitEnd']
                );
            }

            try {
                $invoice = $issuer->issue([
                    'StudentID' => $data['StudentID'],
                    'StudentClassID' => $data['StudentClassID'] ?? null,
                    'IssueDate' => $data['IssueDate'],
                    'DueDate' => $data['DueDate'] ?? null,
                    'TotalAmount' => $data['TotalAmount'],
                    'ScheduleModeAtIssue' => $scheduleModeAtIssue,
                    'Note' => $data['Note'] ?? '',
                    'billing_period' => $data['billing_period'] ?? null,
                ], $items, true);
            } catch (BillingPeriodInvoiceExists) {
                return response()->json([
                    'message' => '此課程該月份已有有效帳單，請勿重複建立。',
                    'code' => 'billing_period_invoice_exists',
                ], 409);
            }

            return response()->json($invoice, 201);
        });
    }

    public function recordPayment(Request $request, Invoice $invoice)
    {
        $invoice->loadMissing('student');
        if (!$invoice->student) {
            return response()->json(['message' => 'Invoice has no linked student'], 404); // as voidInvoice(): no campus, no write
        }
        $this->assertInvoiceStudentCampusAllowed($request, (int) $invoice->student->CampusID);

        $data = $request->validate([
            'Amount' => 'required|integer|min:1',
            'PaidAt' => 'nullable|date',
            // `void` marks a reversal in the Payment-row projection; reversals go through the audited void flows only.
            'Method' => 'nullable|string|max:32|not_in:void,refund',
            'Note' => 'nullable|string|max:255',
        ]);

        $route = $this->invoiceCourseRoute($invoice);

        return DB::transaction(function () use ($invoice, $data, $route) {
            // Keep course-before-invoice ordering with invoice void and correction writers.
            $this->lockInvoiceCourses($route, true);
            // 先鎖帳單再判斷，避免與確認不收（void）競爭。
            $fresh = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->first();
            if (!$fresh || (string) $fresh->getAttribute('Status') === 'void' || $fresh->zero_amount_reason !== null) { // #3991: a 免費／贈送 bill takes no payment
                return response()->json(['message' => $fresh?->zero_amount_reason !== null ? '免費／贈送帳單不能登記收款；這門課要收費的話，請先作廢這張帳單再開立新帳單' : '作廢帳單不可登記收款'], 422);
            }
            if ($fresh->isEstimate()) { // Founder 2026-12-06: an estimate bill is shown, never collected
                return response()->json(['message' => Invoice::ESTIMATE_REFUSAL, 'code' => 'estimate_bill_not_collectible'], 422);
            }
            if ($monthOpen = app(\App\Services\Billing\RecordGate::class)->monthOpenBillRefusal($fresh)) { // Founder 2026-12-19 (#680)
                return $monthOpen;
            }
            $this->assertInvoiceOwnersUnchanged($fresh, $route, (int) $invoice->StudentID);
            $invoice = $fresh;
            // R28 (#3873 item 4), same rule as payment-report confirm: what is paid comes from Payment rows, never
            // the stored PaidAmount, and a payment may only take what the bill still owes by those rows.
            // A bill spanning several courses cannot be priced from its anchor course's lessons alone.
            $multiCourse = count($route['courses']) > 1;
            $before = $this->lockedInvoiceProjection($invoice, $multiCourse);
            $billingMonth = $invoice->billing_period;
            if ((int) $before['total_amount'] === 0 && $billingMonth !== null && $billingMonth !== ''
                && !InvoiceAmountReconciliationService::isCalendarBillingMonth($billingMonth)
                && ($invoice->studentClass->ScheduleMode ?? $invoice->ScheduleModeAtIssue) === 'date') {
                return response()->json([
                    'message' => '這張帳單的月份與收款金額需先核對。沒有登記任何款項。',
                    'code' => 'billing_period_invalid',
                ], 422);
            }
            $repriced = $before['amount_source'] === 'billable_sessions';
            // Priced from the anchor course's held lessons (unpaid, no net payment, one course): the same rule MonthlyBillFreeze uses.
            $repriceable = !$multiCourse && (bool) ($before['repriceable'] ?? false);
            // #3949 item 2: an old bill whose anchor course belongs to another student is never priced from that student's lessons.
            if ($repriceable && (int) DB::table('StudentClass')->where('ID', (int) $invoice->getAttribute('StudentClassID'))->value('StudentID') !== (int) $invoice->getAttribute('StudentID')) {
                return response()->json([
                    'message' => '這張帳單掛的課程不是這位學生的，請先在學生帳務更正帳單。沒有登記任何款項。',
                    'code' => 'invoice_course_student_mismatch',
                ], 422);
            }
            if ((int) $before['total_amount'] > 0 && (int) $before['outstanding_amount'] <= 0) {
                return response()->json([
                    'message' => '這張帳單已有確認的收款，不能再登記；若帳單狀態對不上，請在學生帳務核對收款紀錄。沒有登記任何款項。',
                    'code' => 'course_already_paid',
                ], 422);
            }
            if (((int) $before['total_amount'] > 0 || $repriced) && (int) $data['Amount'] > (int) $before['outstanding_amount']) {
                return response()->json([
                    'message' => sprintf('這張帳單只欠 NT$%d，請改成 %d 以下。', $before['outstanding_amount'], $before['outstanding_amount']),
                    'code' => 'amount_exceeds_outstanding',
                    'expected_amount' => (int) $before['outstanding_amount'],
                    'invoice_id' => (int) $invoice->id,
                ], 422);
            }
            if ($repriced) {
                // Unpaid monthly bill priced from its held lessons: keep that amount, as confirm does.
                $invoice->TotalAmount = (int) $before['total_amount'];
            }
            // #3949: the lesson evidence follows every repriceable payment (also when a swap keeps the same total); a lesson
            // snapshot left by a reversed payment is replaced, any other kind (package, discount, estimate) is never touched.
            if ($repriceable && (empty($invoice->billing_snapshot) || ($invoice->billing_snapshot['source'] ?? null) === 'monthly_billable_sessions')) {
                // Same immutable evidence confirm stores, so later session edits cannot explain the amount away.
                $period = (string) $before['billing_period'];
                $course = StudentClass::query()->where('ID', (int) $invoice->getAttribute('StudentClassID'))->firstOrFail();
                $invoice->billing_period = $period;
                $invoice->billing_snapshot = [
                    'version' => 1,
                    'source' => 'monthly_billable_sessions',
                    'billing_period' => $period,
                    'period_start' => $before['period_start'],
                    'period_end' => $before['period_end'],
                    'period_sessions' => (int) $before['period_sessions'],
                    'charge' => (int) $before['total_amount'],
                    'sessions' => $this->monthlyBilling->billableSessionDetailsForPeriod($course, $period),
                ];
                if ($repriced) {
                    MonthlyBillFreeze::syncRepricedLine($invoice, $course, $before);
                }
            }
            $payment = Payment::create([
                'InvoiceID' => $invoice->id,
                'Amount' => $data['Amount'],
                'PaidAt' => $data['PaidAt'] ?? now(),
                'Method' => $data['Method'] ?? 'cash',
                'Note' => $data['Note'] ?? '',
            ]);

            $after = $this->lockedInvoiceProjection($invoice, $multiCourse);
            $invoice->PaidAmount = (int) $after['net_applied'];
            $invoice->Status = Invoice::statusFromProjection($after);

            $invoice->save();

            self::syncStudentClassPaidFromInvoice($invoice);

            return response()->json([
                'invoice' => $invoice,
                'payment' => $payment,
            ]);
        });
    }

    /**
     * The invoice's money from its Payment rows, read under lock (the caller holds the invoice row lock).
     * A multi-course bill keeps its stored total: the held-lesson price covers only the anchor course.
     */
    private function lockedInvoiceProjection(Invoice $invoice, bool $multiCourse): array
    {
        $invoice->setRelation('payments', $invoice->payments()->lockForUpdate()->get());
        $invoice->loadMissing('items');
        $projection = $this->invoiceAmounts->resolve($invoice);
        if ($multiCourse && $projection['amount_source'] === 'billable_sessions') {
            $total = (int) $projection['stored_total_amount'];
            $net = (int) $projection['net_applied'];
            $projection = ['total_amount' => $total, 'amount_source' => 'invoice_total', 'applied_amount' => min($total, $net),
                'overpaid_amount' => max(0, $net - $total), 'outstanding_amount' => max(0, $total - $net)] + $projection;
        }

        return $projection;
    }

    /** @return array{header: int, courses: list<int>} Read before the transaction so the ledger read view starts after lock waits. */
    private function invoiceCourseRoute(Invoice $invoice): array
    {
        $headerId = (int) DB::table('Invoice')->where('id', $invoice->getKey())->value('StudentClassID');
        $courseIds = DB::table('InvoiceItem')->where('InvoiceID', $invoice->getKey())->pluck('StudentClassID')
            ->push($headerId)->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        return ['header' => $headerId, 'courses' => $courseIds];
    }

    /**
     * Unpaid void joins the header owner's count-correction mutex, or its sole
     * item owner. Payment and confirmed-money reversal use ascending course IDs,
     * the same order as transferSessions.
     *
     * @param array{header: int, courses: list<int>} $route
     * @return list<int>
     */
    private function lockInvoiceCourses(array $route, bool $allCourses = false): array
    {
        $headerId = $route['header'];
        $courses = $route['courses'];
        $lockIds = $allCourses ? $courses : ($headerId ? [$headerId] : (count($courses) === 1 ? $courses : []));
        if ($lockIds !== []) {
            StudentClass::query()->whereIn('ID', $lockIds)->orderBy('ID')->lockForUpdate()->get(['ID']);
        }

        return $lockIds;
    }

    /** Called under the fresh invoice lock; locking items bypasses an old RR snapshot. */
    private function assertInvoiceOwnersUnchanged(Invoice $invoice, array $expected, int $studentId): void
    {
        $current = DB::table('InvoiceItem')->where('InvoiceID', $invoice->getKey())->orderBy('id')
            ->lockForUpdate()->pluck('StudentClassID')->push($invoice->StudentClassID)
            ->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if ($current !== $expected['courses'] || (int) $invoice->StudentClassID !== $expected['header'] || (int) $invoice->StudentID !== $studentId) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => '帳單所屬課程已變更，請重新載入後再操作。沒有變更帳款。',
                'code' => 'invoice_owner_changed',
            ], 409));
        }
    }

    public function voidInvoice(Request $request, Invoice $invoice)
    {
        $invoice->loadMissing('student');
        if (!$invoice->student) {
            return response()->json(['message' => 'Invoice has no linked student'], 404);
        }
        $this->assertInvoiceStudentCampusAllowed($request, (int) $invoice->student->CampusID);

        $data = $request->validate([
            'reason' => 'required|string|min:2|max:255', // two characters: 「重複」「開錯」 are whole reasons in Chinese
        ]);

        $route = $this->invoiceCourseRoute($invoice);

        return DB::transaction(function () use ($request, $invoice, $data, $route) {
            $studentId = (int) $invoice->StudentID;
            $this->lockInvoiceCourses($route);
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $this->assertInvoiceOwnersUnchanged($invoice, $route, $studentId);
            $status = strtolower((string) ($invoice->Status ?? ''));

            if ($status === 'void') {
                return response()->json(['message' => '此帳單已作廢。'], 422);
            }

            $netApplied = $this->invoiceNetAppliedAmount((int) $invoice->id);

            $freeGiftOnly = $invoice->zero_amount_reason !== null && (int) $invoice->TotalAmount === 0 && !$invoice->payments()->exists(); // #3991: wrong-period mark is correctable
            // Founder 2026-11-16: an unmarked NT$0 bill marked paid, with no money on it and no confirmed receipt left, is an
            // old 「0 元」 登記, not a settlement: voidable like an unpaid bill (a confirmed receipt is undone first, which
            // takes the bill with it).
            // Not a refunded bill (also NT$0 and paid, but money moved on it: its history stays), and not a package member
            // (a package's settlement is reconciled by the receipt path, which locks the package).
            // Read under the lock lockInvoiceCourses() took, so the flag cleared below is the current one.
            $zeroBillCourse = StudentClass::query()->whereKey((int) $invoice->StudentClassID)->lockForUpdate()->first();
            $emptyZeroBill = $invoice->zero_amount_reason === null && (int) $invoice->TotalAmount === 0
                && $zeroBillCourse !== null && (int) ($zeroBillCourse->PackageID ?? 0) === 0
                && !$invoice->payments()->where('Amount', '!=', 0)->exists()
                // A confirmed receipt is undone first; a pending one or a correction link still needs this bill.
                && !PaymentReport::query()->where('InvoiceID', (int) $invoice->id)->whereIn('status', ['confirmed', 'pending'])->exists()
                && !DB::table('invoice_corrections')->where(fn ($q) => $q->where('original_invoice_id', (int) $invoice->id)->orWhere('replacement_invoice_id', (int) $invoice->id))->exists();
            if ((in_array($status, ['paid', 'partial'], true) && !$freeGiftOnly && !$emptyZeroBill) || (int) ($invoice->PaidAmount ?? 0) > 0 || $netApplied > 0) {
                return response()->json([
                    'message' => '此帳單已有收款紀錄，請先走收款撤銷/沖銷流程，不可直接作廢帳單。',
                ], 422);
            }

            $authUser = $request->attributes->get('auth_user');
            $reason = trim((string) $data['reason']);
            $note = trim((string) ($invoice->Note ?? ''));
            // in-app #514: a re-keyed invoice carries [invno_period:YYYY-MM] (its issued number); VARCHAR(255) keeps it AND the audit tag,
            // so a long reason is cut to what is left, never the number tag.
            $keep = preg_match('/\[' . \App\Services\Billing\InvoiceNumber::TAG . ':\d{4}-\d{2}\]/', $note, $kept) ? $kept[0] : '';
            $actor = $authUser?->id ?? 'system';
            $frame = sprintf('[void: ; user_id=%s; at=%s]', $actor, now()->format('Y-m-d H:i:s'));
            if ($keep !== '') {
                $reason = trim(mb_substr($reason, 0, max(0, 254 - mb_strlen($keep) - mb_strlen($frame) - 1)));
            }
            $audit = sprintf(
                '[void: %s; user_id=%s; at=%s]',
                str_replace(["\r", "\n", '[', ']'], ' ', $reason), // D3: user text cannot forge a note tag
                $actor,
                now()->format('Y-m-d H:i:s')
            );

            $invoice->Status = 'void';
            // VARCHAR(255): keep the whole audit tag and the invoice-number tag
            $free = trim(str_replace($keep, '', $note));
            $invoice->Note = implode(' ', array_filter([trim(mb_substr($free, 0, max(0, 253 - mb_strlen($audit) - mb_strlen($keep)))), $keep, $audit], fn ($p) => $p !== ''));
            $invoice->save();
            // With its last bill gone the stale 已繳 flag would read as paid by itself and block 登記收款: clear it, as undoing
            // a receipt does (CollectionTarget::unsettle). Only on the NT$0 path above; an unpaid bill never backed the flag.
            if ($emptyZeroBill && $status === 'paid' && !Invoice::courseHasOwnLiveBill((int) $zeroBillCourse->ID)) {
                $id = (int) $zeroBillCourse->ID;
                $paid = (int) $zeroBillCourse->Paid;
                $closedReason = $zeroBillCourse->closed_reason;
                if (CollectionTarget::unsettle($zeroBillCourse, null, Invoice::courseHasLiveBill($id)) === 0) {
                    Log::info('[InvoiceVoid] paid flag cleared with the last (NT$0) owner bill', ['invoice_id' => $invoice->id, 'student_class_id' => $id,
                        'paid_before' => $paid, 'closed_reason_before' => $closedReason, 'user_id' => $authUser?->id]);
                }
            }

            Log::info('[InvoiceVoid] invoice voided', [
                'invoice_id' => $invoice->id,
                'student_id' => $invoice->StudentID,
                'student_class_id' => $invoice->StudentClassID,
                'campus_id' => $invoice->student?->CampusID,
                'user_id' => $authUser?->id,
            ]);

            return response()->json([
                'message' => '帳單已作廢。',
                'invoice' => [
                    'id' => (int) $invoice->id,
                    'status' => $invoice->Status,
                    'note' => \App\Services\Billing\InvoiceNumber::visibleNote($invoice->Note),
                ],
            ]);
        });
    }

    public function exceptionVoidInvoice(Request $request, Invoice $invoice)
    {
        $invoice->loadMissing('student');
        if (!$invoice->student) {
            return response()->json(['message' => 'Invoice has no linked student'], 404);
        }
        $this->assertInvoiceStudentCampusAllowed($request, (int) $invoice->student->CampusID);

        $data = $request->validate([
            'reason' => 'required|string|min:2|max:255', // two characters: 「重複」「開錯」 are whole reasons in Chinese
        ]);

        // Routing read before the transaction. Unpaid void still only needs the header lock.
        $route = $this->invoiceCourseRoute($invoice);
        $hasMoney = Invoice::query()->whereKey($invoice->id)->whereRaw(Invoice::netPaidSql() . ' > 0')->exists();

        return DB::transaction(function () use ($request, $invoice, $data, $hasMoney, $route) {
            $studentId = (int) $invoice->StudentID;
            $lockIds = $this->lockInvoiceCourses($route, $hasMoney);
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $this->assertInvoiceOwnersUnchanged($invoice, $route, $studentId);
            $status = strtolower((string) ($invoice->Status ?? ''));

            if ($status === 'void') {
                return response()->json(['message' => '此帳單已作廢。'], 422);
            }

            // In-app #436: voiding the bill under a confirmed receipt left the receipt counted and impossible to undo.
            // A locking (current) read: a plain read keeps this transaction's earlier snapshot and could miss a receipt
            // confirmed while this request waited for the course lock.
            if (PaymentReport::query()->where('InvoiceID', $invoice->id)->where('status', 'confirmed')->lockForUpdate()->get(['id'])->isNotEmpty()
                || \App\Services\Billing\BillCorrection::chainHasConfirmedReceipt((int) $invoice->id)) { // 更正帳單: the receipt stays on the replaced bill
                return response()->json([
                    'message' => '這張帳單還有已確認的收據，請先在收款紀錄撤銷收據，再作廢帳單。',
                    'code' => 'confirmed_receipt_on_invoice',
                ], 422);
            }

            $payments = Payment::where('InvoiceID', $invoice->id)
                ->lockForUpdate()
                ->orderBy('id')
                ->get();
            $positiveTotal = (int) $payments
                ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) > 0 && (string) ($payment->Method ?? '') !== 'void')
                ->sum(fn ($payment) => (int) ($payment->Amount ?? 0));
            $voidedTotal = abs((int) $payments
                ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) < 0 || (string) ($payment->Method ?? '') === 'void')
                ->sum(fn ($payment) => (int) ($payment->Amount ?? 0)));
            $netApplied = max(0, $positiveTotal - $voidedTotal);
            $lockedCourses = collect();
            $lineCourses = collect();
            if ($netApplied > 0) {
                // A payment may have landed while the routing read waited for the header. Never write a sibling
                // outside the original course-lock scope, even though its invoice items are already locked.
                $lockedCourses = StudentClass::query()->whereIn('ID', $lockIds)->get()->keyBy('ID');
                $lineCourses = CollectionTarget::lockInvoiceLineCourses($invoice, $lockedCourses, $lockIds);
            }

            $authUser = $request->attributes->get('auth_user');
            $reason = trim((string) $data['reason']);
            $positivePaymentIds = $payments
                ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) > 0 && (string) ($payment->Method ?? '') !== 'void')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            $auditType = $netApplied > 0 || (int) ($invoice->PaidAmount ?? 0) > 0 ? 'exception-void' : 'void';
            $audit = sprintf(
                '[%s: %s; user_id=%s; at=%s; positive_payments=%s; net=%s]',
                $auditType,
                str_replace(["\r", "\n"], ' ', $reason),
                $authUser?->id ?? 'system',
                now()->format('Y-m-d H:i:s'),
                implode(',', $positivePaymentIds),
                $netApplied
            );

            $reversalPayment = null;
            if ($netApplied > 0) {
                $reversalPayment = Payment::create([
                    'InvoiceID' => $invoice->id,
                    'Amount' => -$netApplied,
                    'PaidAt' => now(),
                    'Method' => 'void',
                    'Note' => mb_substr('帳單例外沖銷作廢：' . $reason, 0, 255),
                ]);
            }

            $note = trim((string) ($invoice->Note ?? ''));
            $invoice->Status = 'void';
            $invoice->PaidAmount = 0;
            $invoice->Note = mb_substr(trim($note . ' ' . $audit), 0, 255);
            $invoice->save();
            CollectionTarget::syncInvoiceLineCourses($invoice, $lineCourses, true);
            $headerId = (int) $invoice->StudentClassID;
            $header = $lockedCourses->get($headerId);
            if ($header?->Paid && (int) $header->StudentID === $studentId && (int) $header->PackageID === 0
                && (string) ($header->ScheduleMode ?? 'count') === 'count' && !$header->isTerminalMoneyClosure()
                && (int) $invoice->TotalAmount > 0 && $invoice->items()->where('Amount', '>', 0)
                    ->where('StudentClassID', '>', 0)->where('StudentClassID', '!=', $headerId)->exists()) {
                // The shared bill backed the header even when its other items were ineligible for a paid mark.
                CollectionTarget::unsettle($header, null, Invoice::courseHasLiveBill($headerId));
            }

            Log::info('[InvoiceExceptionVoid] invoice reversed and voided', [
                'invoice_id' => $invoice->id,
                'student_id' => $invoice->StudentID,
                'student_class_id' => $invoice->StudentClassID,
                'campus_id' => $invoice->student?->CampusID,
                'user_id' => $authUser?->id,
                'net_applied' => $netApplied,
                'reversal_payment_id' => $reversalPayment?->id,
            ]);

            return response()->json([
                'message' => '帳單已沖銷作廢。',
                'invoice' => [
                    'id' => (int) $invoice->id,
                    'status' => $invoice->Status,
                    'paid_amount' => (int) $invoice->PaidAmount,
                    'note' => \App\Services\Billing\InvoiceNumber::visibleNote($invoice->Note),
                ],
                'reversal_payment' => $reversalPayment ? [
                    'id' => (int) $reversalPayment->id,
                    'amount' => (int) $reversalPayment->Amount,
                    'method' => (string) $reversalPayment->Method,
                ] : null,
            ]);
        }, DeadlockRetry::ATTEMPTS);
    }

    public function slipData(Invoice $invoice, Request $request)
    {
        $invoice->load([
            'student',
            'studentClass',
            'payments' => fn ($payment) => $payment->select(['id', 'InvoiceID', 'Amount', 'Method']),
            'items',
            'items.studentClass',
        ]);

        if (!$invoice->student) {
            return response()->json(['message' => 'Invoice has no linked student'], 404);
        }
        $this->assertInvoiceStudentCampusAllowed($request, (int) $invoice->student->CampusID);

        // Founder D2 (#4121 review): the 繳費明細 ledger reads this payload for its class dates, so it never fails. An
        // unpaid bill on a 金額待確認 course carries no amounts and the flag; the parent slip refuses to render it.
        $slipCourse = $invoice->getRelationValue('studentClass');
        $courseAmountPending = false;
        if ($slipCourse instanceof StudentClass) {
            $slipCourseId = (int) $slipCourse->getAttribute('ID');
            $slipVerdict = app(BillingPayableResolver::class)
                ->courseStatusesByStudentClassIds([$slipCourseId], [$slipCourse])[$slipCourseId] ?? [];
            $courseAmountPending = BillingPayableResolver::isAmountPendingConfirmation($slipCourse, $slipVerdict)
                || BillingPayableResolver::isMonthOpenBill($slipVerdict, (int) $invoice->id); // Founder 2026-12-19: no amount before month end
        }

        $campus = null;
        if ($invoice->student->CampusID) {
            $campus = Campus::find($invoice->student->CampusID);
        }

        $projection = $this->invoiceAmounts->resolve($invoice, $invoice->getRelationValue('studentClass'));
        $totalAmount = $projection['total_amount'];
        $paidAmount = $projection['net_applied'];
        $remaining = $projection['outstanding_amount'];
        $singleItem = $invoice->items->count() === 1 ? $invoice->items->first() : null;
        $coverageCourse = $slipCourse;
        if (!$slipCourse && !$invoice->StudentClassID) {
            // A bill can name its only course on the line. Use it for
            // service coverage, without treating it as a repriceable invoice header.
            $lineCourse = $singleItem?->getRelationValue('studentClass');
            if ($lineCourse instanceof StudentClass && $lineCourse->ScheduleMode === 'date'
                && (int) $lineCourse->StudentID === (int) $invoice->StudentID) {
                $coverageCourse = $lineCourse;
            }
        }
        $sessions = $this->monthlyBilling->invoiceCoveredSessions($invoice, $projection, $coverageCourse);
        $wholeInvoiceTotal = $coverageCourse?->ScheduleMode === 'date' && !$projection['repriceable'];

        $singleCourseItem = $singleItem !== null
            && ($invoice->getRelationValue('studentClass') !== null
                || (int) ($singleItem->StudentClassID ?? 0) > 0);
        $useReconciledItem = $singleCourseItem
            && $projection['amount_discrepancy']
            && $projection['amount_source'] === 'billable_sessions'
            && $projection['period_start'] !== null
            && $projection['period_end'] !== null;

        // Align a stale line only when it covers the lessons backing a positive verified total.
        $itemCourseId = (int) ($singleItem->StudentClassID ?? 0);
        $alignItemAmount = $useReconciledItem || (
            $singleCourseItem
            && ($itemCourseId === 0 || $itemCourseId === (int) $invoice->StudentClassID)
            && !$projection['amount_discrepancy']
            && $projection['repriceable']
            && $totalAmount > 0
            && $projection['computed_total_amount'] === $totalAmount
            && count($sessions) === $projection['period_sessions']
            && collect($sessions)->every(
                fn (array $session): bool => $session['date'] >= ($singleItem->PeriodStart ?? $projection['period_start'])
                    && $session['date'] <= ($singleItem->PeriodEnd ?? $projection['period_end'])
            )
        );

        if (!$wholeInvoiceTotal) {
            $invoice->items->loadMissing('studentClass.pricingAmendments');
        }

        $items = $invoice->items->map(function ($item) use ($invoice, $projection, $useReconciledItem, $alignItemAmount, $wholeInvoiceTotal) {
            $itemAmount = $alignItemAmount ? $projection['total_amount'] : (int) $item->Amount;
            $itemDescription = (string) $item->Description;
            $itemPeriodStart = $item->PeriodStart;
            $itemPeriodEnd = $item->PeriodEnd;

            if ($useReconciledItem) {
                $itemPeriodStart = $projection['period_start'];
                $itemPeriodEnd = $projection['period_end'];

                $course = $invoice->getRelationValue('studentClass') ?? $item->getRelationValue('studentClass');
                $subject = $course?->displaySubjectName() ?: '課程';
                $billingPeriod = (string) ($projection['billing_period'] ?? '');
                $periodLabel = preg_match('/^(\d{4})-(\d{2})$/', $billingPeriod, $matches)
                    ? sprintf('%s年%d月', $matches[1], (int) $matches[2])
                    : $billingPeriod;
                $itemDescription = sprintf(
                    '%s月結費用 %s（%d堂）',
                    $subject,
                    $periodLabel,
                    (int) ($projection['period_sessions'] ?? 0)
                );
            }

            // in-app #445: a stored monthly line (「月結費用 2026年10月」) names no subject; every slip names the course it bills.
            $itemCourse = $item->getRelationValue('studentClass') ?? $invoice->getRelationValue('studentClass');
            $itemSubject = $itemCourse?->displaySubjectName();
            if ($itemSubject && $itemSubject !== '課程' && str_starts_with($itemDescription, '月結費用')) {
                $itemDescription = $itemSubject . $itemDescription;
            }

            return [
                'description' => $itemDescription,
                'amount'      => $itemAmount,
                'stored_amount' => (int) $item->Amount,
                'period_start' => $itemPeriodStart,
                'period_end'   => $itemPeriodEnd,
                // 單價 (Founder 2026-11-16), display only: the price of the course this line bills, over the line's dates.
                // A line with no course of its own on a bill of several lines gets none.
                ...(!$wholeInvoiceTotal && ($lineCourse = $item->getRelationValue('studentClass') ?? ($invoice->items->count() === 1 ? $invoice->getRelationValue('studentClass') : null)) instanceof StudentClass
                    ? app(\App\Services\StudentClassPricingService::class)->slipUnitPrice($lineCourse, $itemPeriodStart ? (string) $itemPeriodStart : null, $itemPeriodEnd ? (string) $itemPeriodEnd : null)
                    : ['unit_price' => null, 'unit_price_unit' => 'session']),
            ];
        });

        $amountPending = $courseAmountPending && $remaining > 0; // a paid bill on the same course keeps its amounts
        if ($amountPending) {
            $items = $items->map(fn (array $item) => array_merge($item, ['amount' => null, 'stored_amount' => null, 'unit_price' => null]));
        }

        $authUser = $request->attributes->get('auth_user');
        Log::info('[InvoiceSlip] generated', [
            'user_id' => $authUser?->id,
            'invoice_id' => $invoice->id,
            'student_id' => $invoice->StudentID,
            'campus_id' => $invoice->student->CampusID ?? null,
        ]);

        $payload = [
            'invoice_id'   => $invoice->id,
            // #6573: the send button is always there; the screen says up front when no parent can receive it.
            ...app(\App\Services\Line\ParentLinePush::class)->slipRecipients((int) $invoice->student->getKey(), (int) $invoice->student->CampusID),
            'student_name' => $invoice->student->name ?? '—',
            'campus_name'  => $campus->name ?? '',
            'issue_date'   => $invoice->IssueDate,
            'due_date'     => $invoice->DueDate,
            'whole_invoice_total' => $wholeInvoiceTotal,
            'billing_period' => $this->monthlyBilling->invoiceSlipBillingPeriod($invoice, $projection['billing_period']),
            'amount_pending_confirmation' => $amountPending,
            'total_amount' => $amountPending ? null : $totalAmount,
            'stored_total_amount' => $amountPending ? null : $projection['stored_total_amount'],
            'computed_total_amount' => $amountPending ? null : $projection['computed_total_amount'],
            'amount_source' => $projection['amount_source'],
            'amount_discrepancy' => $projection['amount_discrepancy'],
            'period_sessions' => $projection['period_sessions'],
            'paid_amount'  => $amountPending ? null : $paidAmount,
            'remaining'    => $amountPending ? null : $remaining,
            'status'       => $invoice->Status,
            'note'         => \App\Services\Billing\InvoiceNumber::visibleNote($invoice->Note),
            'items'        => $items,
            'sessions' => $sessions,
        ] + FeeCharge::slipBlock( // #439: beside tuition, never in it
            (int) $invoice->student->id,
            (int) $invoice->student->CampusID,
            $invoice->billing_period ?: substr((string) $invoice->IssueDate, 0, 7),
        );

        $pricedCourse = $singleItem?->getRelationValue('studentClass') ?? $slipCourse;
        if (!$amountPending && $pricedCourse instanceof StudentClass && $pricedCourse->ScheduleMode === 'count'
            && (int) $pricedCourse->StudentID === (int) $invoice->StudentID
            && (!$invoice->StudentClassID || (int) $invoice->StudentClassID === (int) $pricedCourse->ID)
            && ($invoice->items->isEmpty() || ($singleItem && (int) $singleItem->Amount === $totalAmount))) {
            $payload += app(\App\Services\StudentClassPricingService::class)->slipBreakdown($pricedCourse, $totalAmount);
            if (!empty($payload['price_segments'])) {
                $payload['subject'] = $pricedCourse->displaySubjectName();
            }
        }

        // #6573: the picture is drawn from this payload; a send must come back with the same snapshot.
        return response()->json($payload + ['send_snapshot' => self::slipSnapshot($payload)]);
    }

    /**
     * The version of a slip: everything the picture is drawn from (identity, period, totals, paid, items, lessons, due
     * date, 代收款). A send must come back with it, so a picture never goes out beside newer figures (#6573).
     * Recipients are checked separately at delivery. They are not printed on the document.
     */
    public static function slipSnapshot(array $payload): string
    {
        unset($payload['delivery_channels'], $payload['recipient_count'], $payload['parent_line_bound'], $payload['recipient_snapshot'], $payload['send_snapshot']);

        return md5(json_encode(json_decode(json_encode($payload), true))); // as the client receives it: models and dates flattened
    }

    /**
     * #6425: a director presses one button to push this bill to the student's verified parent LINE accounts
     * (Founder 2026-12-19: never automatic, one person-pressed send per bill). The wording is built here from the
     * same payload the printed slip uses, so the amount rules (month still open, 金額待確認, paid, void) are not
     * re-decided; the client never supplies text.
     */
    public function sendToParents(Request $request, Invoice $invoice)
    {
        // The slip picture the director is looking at (Founder 2026-12-23: parents get the picture). LINE's preview
        // limit is 1MB and one file serves both fields, as for swipe photos. The amounts in the text stay the server's.
        $request->validate(['image' => 'sometimes|file|mimes:jpeg,png|max:1024', 'snapshot' => 'required_with:image|string|max:64']);
        $snapshot = $request->input('snapshot'); // a picture always comes with the version it was drawn from (#6573)
        $invoice->loadMissing('student');
        if (!$invoice->student) {
            return response()->json(['message' => 'Invoice has no linked student'], 404);
        }
        $this->assertInvoiceStudentCampusAllowed($request, (int) $invoice->student->CampusID);

        $slip = $this->slipData($invoice, $request)->getData(true);
        $remaining = $slip['remaining'] ?? null;
        if (($slip['status'] ?? null) === 'void' || ($slip['amount_pending_confirmation'] ?? false) || $remaining === null || (int) $remaining <= 0) {
            return response()->json(['message' => '這張帳單現在不需要請家長繳費（已收清、已作廢，或金額還沒確認），所以沒有傳送。'], 422);
        }

        if ($snapshot !== null && $snapshot !== ($slip['send_snapshot'] ?? null)) {
            return self::slipChanged();
        }

        $lines = ['親愛的家長您好，', '', "{$slip['student_name']} 同學的繳費單："];
        array_push($lines, ...self::slipTuitionLines($slip, $slip['items']));
        // Same facts as the printed slip: a part-paid bill says what was paid; 代收款 is listed apart, never added in.
        if ((int) ($slip['paid_amount'] ?? 0) > 0) {
            $lines[] = '應繳總額 NT$ ' . number_format((int) $slip['total_amount']) . '，已繳 NT$ ' . number_format((int) $slip['paid_amount']);
        }
        $lines[] = '待繳金額：NT$ ' . number_format((int) $remaining);
        array_push($lines, ...self::slipClosingLines($slip));

        // One debt, one send. The bill's own key always. Beside it, the key a slip with no bill uses (#6573): only for
        // the bill's own count contract outside any package, the one shape that can be sent before its bill exists.
        // Monthly bills never share a key: two months of one course at the same amount are two debts.
        $text = implode("\n", $lines);
        $keys = ['invoice_send_parents:' . $invoice->id . ':' . md5($text)];
        $contract = $invoice->StudentClassID ? StudentClass::find((int) $invoice->StudentClassID) : null;
        if ($contract && ($contract->ScheduleMode ?? 'count') === 'count' && !$contract->isPartOfPackage()) {
            $keys[] = self::courseDebtKey((int) $contract->ID, (int) $remaining);
        }

        return $this->pushSlipToParents($request, (int) $invoice->student->getKey(), (int) $invoice->student->CampusID, $text, 'invoice', (int) $invoice->id, $keys);
    }

    public static function courseDebtKey(int $studentClassId, int $amount): string
    {
        return "slip_debt_sent:class:{$studentClassId}:{$amount}";
    }

    public static function slipChanged()
    {
        return response()->json(['message' => '這張繳費單的金額剛剛有變動，沒有傳送。請看更新後的金額再按一次。', 'code' => 'slip_changed'], 409);
    }

    public static function slipTuitionLines(array $slip, array $items): array
    {
        if (empty($slip['price_segments'])) {
            return array_map(fn ($item) => '．' . $item['description'] . ($item['amount'] !== null ? '　NT$ ' . number_format((int) $item['amount']) : ''), $items);
        }

        return array_map(fn ($line) => sprintf('．%s・%s %d 堂 × %s 元 ＝ %s 元', $slip['subject'],
            \App\Support\AccountingCourseClarity::classTypeLabel($line['class_type']),
            $line['sessions'], number_format($line['unit_price']), number_format($line['amount'])), $slip['price_segments']);
    }

    /** The end of every parent slip message: unpaid 代收款 listed apart, the due date, the closing line. */
    public static function slipClosingLines(array $slip): array
    {
        $lines = [];
        $unpaidFees = array_filter($slip['pass_through'] ?? [], fn ($fee) => ($fee['status'] ?? '') !== 'paid');
        if ($unpaidFees !== []) {
            $lines[] = '';
            $lines[] = '代收款（非學費，另計）：';
            foreach ($unpaidFees as $fee) {
                $lines[] = '．' . $fee['title'] . '　NT$ ' . number_format((int) $fee['amount']);
            }
        }
        if (!empty($slip['due_date'])) {
            $lines[] = '繳費期限：' . substr((string) $slip['due_date'], 0, 10);
        }
        $lines[] = '';
        $lines[] = '如已繳費請忽略此訊息，謝謝！';

        return $lines;
    }

    /**
     * #6573: one delivery path for a slip sent by its bill and a slip sent by its course (no bill yet): same binding
     * check, replay guard, picture store and audit record. The caller has authorized the campus and built the text.
     */
    public function pushSlipToParents(Request $request, int $studentId, int $campusId, string $text, string $subjectType, int $subjectId, array $replayKeys)
    {
        $parents = app(\App\Services\Line\ParentLinePush::class);
        [$route, $bindings, $token, $block] = $parents->paymentPlan($studentId, $campusId);
        $total = $route->total ?? $bindings->count();
        if ($block !== null) {
            return response()->json($block, 422);
        }

        // Older clients lack these fields. They can never choose a recipient.
        $expected = $request->validate([
            'expected_parent_count' => 'sometimes|integer|min:1',
            'recipient_snapshot' => 'sometimes|string|size:64',
        ]);
        if (($route && !isset($expected['expected_parent_count'], $expected['recipient_snapshot']))
            || (isset($expected['expected_parent_count']) && (int) $expected['expected_parent_count'] !== $total)
            || (isset($expected['recipient_snapshot']) && !hash_equals($route->digest ?? $parents->recipientSnapshot($bindings), $expected['recipient_snapshot']))) {
            return response()->json(['code' => 'slip_recipients_changed', 'message' => '收件人有變動，請重新查詢後再確認。'], 409);
        }

        // Same replay guard as ParentPortalController::sendPaymentMessage(): a lost response or a second director
        // must not message parents twice. Every key is taken or none; released below when nothing was delivered.
        $taken = [];
        foreach ($replayKeys as $key) {
            if (!\Illuminate\Support\Facades\Cache::add($key, 1, now()->addMinutes(10))) {
                array_map(fn ($k) => \Illuminate\Support\Facades\Cache::forget($k), $taken);

                return response()->json(['message' => '這張繳費單正在傳送或剛傳過，10 分鐘內不會重複傳。'], 409);
            }
            $taken[] = $key;
        }
        $release = fn () => array_map(fn ($k) => \Illuminate\Support\Facades\Cache::forget($k), $taken);

        $messages = [['type' => 'text', 'text' => $text]];
        if ($request->hasFile('image') && (!$route || $route->channels['line'])) {
            // Same private store and 7-day signed link as swipe photos (SwipeRfidController::showPhoto serves it).
            // Pruned here too: a campus with no card reader never uploads a swipe photo.
            $file = \Illuminate\Support\Str::uuid() . '.' . ($request->file('image')->extension() === 'png' ? 'png' : 'jpg');
            try {
                SwipeRfidController::prunePhotos("swipe-photos/{$campusId}");
                $stored = $request->file('image')->storeAs("swipe-photos/{$campusId}", $file, 'local');
            } catch (\Throwable $e) { // a throwing disk must not leave the replay guard set: nothing was sent
                Log::error('[InvoiceSendToParents] image store failed', ['error' => class_basename($e)]);
                $stored = false;
            }
            if ($stored === false) {
                $release(); // nothing went out: a retry must be possible

                return response()->json(['code' => 'slip_store_failed', 'message' => '繳費單圖片存不起來，沒有傳送。請稍後再試，或改用下載圖片。'], 500);
            }
            $url = rtrim((string) config('app.url'), '/') . \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'swipe-photo.show', now()->addDays(7), ['campus' => $campusId, 'file' => $file], false);
            array_unshift($messages, ['type' => 'image', 'originalContentUrl' => $url, 'previewImageUrl' => $url]);
        }

        ['sent' => $sent, 'uncertain' => $uncertain] = $route
            ? $route->deliver('tuition_bill_manual', $messages, $request->file('image'))
            : $parents->deliverPayment($bindings, $studentId, $campusId, 'tuition_bill_manual', $token, $messages);
        $actorId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        Log::info('[InvoiceSendToParents]', ['subject' => $subjectType, 'subject_id' => $subjectId, 'user_id' => $actorId, 'bindings' => $total, 'sent' => $sent]);
        // Who pressed it, for which bill: same durable record as ParentPortalController::sendPaymentMessage().
        \App\Models\SecurityAuditEvent::append('invoice_slip.manual_send', $uncertain ? 'unknown' : ($sent > 0 ? 'success' : 'failure'), [
            'campus_id' => $campusId, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'actor_type' => 'user', 'actor_id' => $actorId,
        ], ['row_count' => $sent, 'method' => $request->hasFile('image') ? 'text_and_image' : 'text',
            'delivery_status' => $uncertain ? 'unknown' : ($sent === $total ? 'delivered' : ($sent ? 'partial' : 'failed'))]);

        if ($uncertain) {
            return response()->json(['code' => 'delivery_unknown', 'message' => '部分傳送結果未確認。請先核對，勿重複傳送。',
                'sent' => $sent, 'total' => $total], 502);
        }
        if ($sent === 0) {
            $release();

            return response()->json(['code' => 'delivery_rejected', 'message' => '未傳送。請核對通知設定後再試，或改用「複製文字」。', 'sent' => 0, 'total' => $total], 502);
        }

        return response()->json(['sent' => $sent, 'total' => $total]);
    }

    /**
     * Decision matrix: Invoice payment → StudentClass.Paid / PayDate sync.
     *
     * | Scenario                            | Paid  | PayDate                  |
     * |-------------------------------------|-------|--------------------------|
     * | Invoice fully paid (PaidAmount>=Total)| 1    | MAX(Payment.PaidAt)      |
     * | Invoice partially paid              | (unchanged) | (unchanged)        |
     * | Director explicitly marks unpaid    | 0     | (preserved via PUT API)  |
     *
     * F7 S7: Paid=1 only when BillingPayableResolver says the course is `paid` over all its non-void
     * invoices; a partial payment leaves the flag as is. Called inside the recordPayment transaction.
     */
    public static function syncStudentClassPaidFromInvoice(Invoice $invoice): void
    {
        $classIds = self::collectStudentClassIdsFromInvoice($invoice);
        if (empty($classIds)) {
            return;
        }

        $paidAt = DB::table('Payment')
            ->where('InvoiceID', $invoice->id)
            ->max('PaidAt');
        $paidDate = $paidAt ? substr($paidAt, 0, 10) : now()->toDateString();

        foreach ($classIds as $classId) {
            $sc = StudentClass::where('ID', $classId)->first();
            if (!$sc || (int) $sc->StudentID !== (int) $invoice->StudentID) {
                continue;
            }
            if ($classId !== (int) $invoice->StudentClassID && $sc->isTerminalMoneyClosure()) {
                continue;
            }
            if ((app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $classId])[(int) $classId]['status'] ?? null) !== 'paid') {
                continue;
            }
            $oldPaid = (int) ($sc->Paid ?? 0);
            $oldPayDate = $sc->PayDate;

            $sc->Paid = 1;
            if (empty($sc->PayDate)) {
                $sc->PayDate = $paidDate;
            }
            $sc->save();

            Log::info('[PaymentSync] StudentClass paid status synced', [
                'invoice_id' => $invoice->id,
                'student_class_id' => $classId,
                'old_paid' => $oldPaid,
                'new_paid' => 1,
                'old_pay_date' => $oldPayDate,
                'new_pay_date' => $sc->PayDate,
            ]);
        }
    }

    public static function collectStudentClassIdsFromInvoice(Invoice $invoice): array
    {
        $ids = [];
        if ((int) ($invoice->StudentClassID ?? 0) > 0) {
            $ids[] = (int) $invoice->StudentClassID;
        }
        $invoice->loadMissing('items');
        foreach ($invoice->getRelationValue('items') as $item) {
            $itemClassId = (int) ($item->StudentClassID ?? 0);
            if ($itemClassId > 0 && (int) $item->Amount > 0) {
                $ids[] = $itemClassId;
            }
        }
        return array_values(array_unique($ids));
    }

    private function assertInvoiceStudentCampusAllowed(Request $request, int $studentCampusId): void
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        if (!empty($campusIds) && !in_array($studentCampusId, $campusIds, true)) {
            abort(403);
        }
    }

    private function buildMonthlySplitItems(int $totalAmount, string $start, string $end): array
    {
        $startDate = Carbon::parse($start)->startOfMonth();
        $endDate = Carbon::parse($end)->startOfMonth();

        $months = [];
        $cursor = $startDate->copy();

        while ($cursor->lte($endDate)) {
            $months[] = $cursor->copy();
            $cursor->addMonth();
        }

        $count = max(count($months), 1);
        $base = intdiv($totalAmount, $count);
        $remainder = $totalAmount - ($base * $count);

        $items = [];

        foreach ($months as $index => $month) {
            $amount = $base + ($index === ($count - 1) ? $remainder : 0);
            // Whole months in between; the first and last items keep the
            // requested endpoints (amounts are still split evenly per month).
            $periodStart = max($month->copy()->startOfMonth()->toDateString(), Carbon::parse($start)->toDateString());
            $periodEnd = min($month->copy()->endOfMonth()->toDateString(), Carbon::parse($end)->toDateString());
            $items[] = [
                'Description' => 'Monthly tuition ' . $month->format('Y-m'),
                'Amount' => $amount,
                'PeriodStart' => $periodStart,
                'PeriodEnd' => $periodEnd,
            ];
        }

        return $items;
    }

    private function invoiceNetAppliedAmount(int $invoiceId): int
    {
        $payments = Payment::where('InvoiceID', $invoiceId)->get(['Amount', 'Method']);
        $positiveTotal = (int) $payments
            ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) > 0 && (string) ($payment->Method ?? '') !== 'void')
            ->sum(fn ($payment) => (int) ($payment->Amount ?? 0));
        $voidedTotal = abs((int) $payments
            ->filter(fn ($payment) => (int) ($payment->Amount ?? 0) < 0 || (string) ($payment->Method ?? '') === 'void')
            ->sum(fn ($payment) => (int) ($payment->Amount ?? 0)));

        return max(0, $positiveTotal - $voidedTotal);
    }
}
