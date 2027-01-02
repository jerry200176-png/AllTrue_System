<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\Subject;
use App\Models\SubjectCreditTransfer;
use App\Support\AccountingCourseClarity;
use App\Support\DeadlockRetry;
use App\Services\Billing\BillingPeriodInvoiceExists;
use App\Services\Billing\InvoiceCorrectionLink;
use App\Services\Billing\InvoiceIssuer;
use App\Services\Billing\FirstBillAutoVoid;
use App\Services\Billing\MonthlyBillFreeze;
use App\Services\Billing\PackagePaidMarks;
use App\Services\Billing\CollectionTarget;
use App\Services\Billing\CountCourseReceiptCalendar;
use App\Services\Billing\PackageMonthBill;
use App\Services\Billing\PaymentReceiptDelivery;
use App\Services\Billing\RecordGate;
use App\Services\Billing\ContractMoneyState;
use App\Services\LessonBalance;
use App\Services\MonthlyBillingService;
use App\Services\PaymentReportTokenService;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentReportController extends Controller
{
    public function __construct(private MonthlyBillingService $monthlyBilling, private RecordGate $recordGate)
    {
    }

    /**
     * POST /api/v1/payment-reports/generate-link
     * Director generates a payment report link for a student class.
     */
    public function generateLink(Request $request, PaymentReportTokenService $tokenService)
    {
        $data = $request->validate([
            'student_class_id' => 'required|integer',
        ]);

        $sc = StudentClass::query()->with(['student', 'subjectRecord'])->whereKey($data['student_class_id'])->first();
        if (!$sc) {
            abort(404);
        }
        if ($blockedTutoringPayment = $this->tutoringPaymentBlocked($sc)) {
            return $blockedTutoringPayment;
        }
        if ($refusal = ContractMoneyState::waivedRefusal($sc, '此合約已確認不收，不能產生繳費連結', 'course_waived')) {
            return $refusal;
        }

        $branchId = $sc->student->CampusID ?? 0;
        $result = $tokenService->generate($sc->ID, $branchId);

        $baseUrl = rtrim(config('app.url', $request->getSchemeAndHttpHost()), '/');
        $link = $baseUrl . '/pay-report?token=' . urlencode($result['token']);

        $subjectName = $sc->subjectRecord->Subject_Name ?? '課程';
        $billingPeriod = $this->linkBillingPeriod($sc);
        $billing = $billingPeriod
            ? $this->monthlyBilling->summarizePeriod($sc, $billingPeriod)
            : null;
        $charge = $billing['charge'] ?? ($sc->Charge ?? 0);

        $periodStart = null;
        $periodEnd = null;
        if ($sc->getAttribute('ScheduleMode') === 'date') {
            $periodStart = $billing['period_start'] ?? Carbon::today()->startOfMonth()->toDateString();
            $periodEnd = $billing['period_end'] ?? Carbon::today()->endOfMonth()->toDateString();
        } else {
            $periodStart = $sc->StartDate;
            $periodEnd = $sc->EndDate;
        }

        return response()->json([
            'link'              => $link,
            'token'             => $result['token'],
            'token_hash'        => $result['token_hash'],
            'expires_at'        => $result['expires_at']->toIso8601String(),
            'student_name'      => $sc->student->name ?? '',
            'subject'           => $subjectName,
            'session_count'     => $sc->SessionCount,
            'remaining_sessions' => $sc->RemainingSessions,
            'charge'            => $charge,
            'billing_period'    => $billingPeriod,
            'period_sessions'   => $billing['period_sessions'] ?? null,
            'sessions'          => $billingPeriod
                ? $this->monthlyBilling->billableSessionDetailsForPeriod($sc, $billingPeriod)
                : [],
            'period_start'      => $periodStart,
            'period_end'        => $periodEnd,
        ]);
    }

    /**
     * GET /api/v1/pay-report?token=xxx
     * Public endpoint - parent fetches form data via token.
     */
    public function formData(Request $request, PaymentReportTokenService $tokenService)
    {
        $token = $request->query('token', '');
        $payload = $tokenService->verify($token);

        if (!$payload) {
            return response()->json(['message' => '連結已失效或無效，請聯繫老師重新產生'], 403);
        }

        $tokenHash = $tokenService->hash($token);
        $existing = PaymentReport::where('report_token_hash', $tokenHash)
            ->where('status', '!=', 'rejected')
            ->first();
        if ($existing) {
            return response()->json(['message' => '此連結已提交過繳費回報，請勿重複提交'], 409);
        }

        $sc = StudentClass::query()->with(['student', 'subjectRecord'])->whereKey($payload['scid'])->first();
        if (!$sc || !$sc->student) {
            return response()->json(['message' => '課程資料不存在'], 404);
        }
        if ($blockedTutoringPayment = $this->tutoringPaymentBlocked($sc)) {
            return $blockedTutoringPayment;
        }
        if ($refusal = ContractMoneyState::waivedRefusal($sc, '此合約已確認不收，無須繳費回報', 'course_waived')) {
            return $refusal;
        }

        $subjectName = $sc->subjectRecord->Subject_Name ?? '課程';

        $periodStart = null;
        $periodEnd = null;
        $billingPeriod = $this->linkBillingPeriod($sc);
        $billing = $billingPeriod
            ? $this->monthlyBilling->summarizePeriod($sc, $billingPeriod)
            : null;
        if ($sc->ScheduleMode === 'date') {
            $periodStart = $billing['period_start'] ?? Carbon::today()->startOfMonth()->format('Y/m/d');
            $periodEnd = $billing['period_end'] ?? Carbon::today()->endOfMonth()->format('Y/m/d');
        } else {
            $periodStart = $sc->StartDate ? Carbon::parse($sc->StartDate)->format('Y/m/d') : null;
            $periodEnd = $sc->EndDate ? Carbon::parse($sc->EndDate)->format('Y/m/d') : null;
        }

        return response()->json([
            'student_name'       => $sc->student->name,
            'subject'            => $subjectName,
            'session_count'      => $sc->SessionCount,
            'remaining_sessions' => $sc->RemainingSessions,
            'charge'             => $billing['charge'] ?? ($sc->Charge ?? 0),
            'period_sessions'    => $billing['period_sessions'] ?? null,
            'billing_period'     => $billingPeriod,
            'sessions'           => $billingPeriod
                ? $this->monthlyBilling->billableSessionDetailsForPeriod($sc, $billingPeriod)
                : [],
            'period_start'       => $periodStart,
            'period_end'         => $periodEnd,
            'schedule_mode'      => $sc->ScheduleMode,
            'class_type'         => $sc->ClassType,
        ]);
    }

    /**
     * POST /api/v1/pay-report
     * Public endpoint - parent submits payment report.
     */
    public function submit(Request $request, PaymentReportTokenService $tokenService)
    {
        $data = $request->validate([
            'token'          => 'required|string',
            'payment_date'   => 'required|date|before_or_equal:today',
            'payment_method' => 'required|in:transfer,cash',
            'reported_amount' => 'required|integer|min:1|max:999999',
            'account_last5'  => 'nullable|string|max:5|regex:/^[0-9]*$/',
        ]);

        if ($data['payment_method'] === 'transfer' && empty($data['account_last5'])) {
            return response()->json(['message' => '匯款繳費請填寫帳號後5碼'], 422);
        }

        $payload = $tokenService->verify($data['token']);
        if (!$payload) {
            return response()->json(['message' => '連結已失效或無效，請聯繫老師重新產生'], 403);
        }

        $tokenHash = $tokenService->hash($data['token']);

        $existing = PaymentReport::where('report_token_hash', $tokenHash)
            ->where('status', '!=', 'rejected')
            ->first();
        if ($existing) {
            return response()->json(['message' => '此連結已提交過繳費回報，請勿重複提交'], 409);
        }

        $sc = StudentClass::with('student')->find($payload['scid']);
        if (!$sc || !$sc->student) {
            return response()->json(['message' => '課程資料不存在'], 404);
        }
        if ($blockedTutoringPayment = $this->tutoringPaymentBlocked($sc)) {
            return $blockedTutoringPayment;
        }

        // Founder 2026-12-06: a parent cannot report payment on an estimate bill (it is shown, not owed); nor (2026-12-19)
        // on a month still open, settled at month end.
        if (in_array($blocked = $this->courseMoneyBlockReason((int) $sc->getKey(), 0), ['estimate', 'month_open'], true)) {
            return $this->duplicateCoursePaymentResponse($blocked, $sc);
        }

        // 確認不收（waived）為終態：鎖課程後再建立回報，避免與 waive 競爭。
        $refusal = null;
        $report = DB::transaction(function () use ($sc, $data, $tokenHash, $payload, &$refusal) {
            $locked = StudentClass::query()->whereKey($sc->getKey())->lockForUpdate()->first();
            if (!$locked || $locked->isTerminalMoneyClosure()) {
                return null;
            }
            // Same target confirm() will pick; cap against that bill, not the course total (#3864 hotfix P1-a).
            $target = $this->pickOpenInvoice((int) $locked->getKey(), $locked);
            $refusal = $this->recordGate->monthOpenBillRefusal($target) ?? ($target && $this->invoiceCoveredByPayments($target, $locked)
                ? $this->invoiceAlreadyCoveredResponse($target)
                : $this->amountExceedsInvoiceResponse($target, $locked, (float) $data['reported_amount']));
            if ($refusal) {
                return null;
            }

            return PaymentReport::create([
                'StudentID'        => $sc->StudentID,
                'StudentClassID'   => $sc->ID,
                'InvoiceID'        => null,
                'reported_by_name' => $sc->student->name,
                'payment_date'     => $data['payment_date'],
                'payment_method'   => $data['payment_method'],
                'reported_amount'  => $data['reported_amount'],
                'account_last5'    => $data['account_last5'] ?? null,
                'status'           => 'pending',
                'report_token_hash' => $tokenHash,
                'token_expires_at' => Carbon::createFromTimestamp($payload['exp']),
            ]);
        });
        if ($refusal) {
            return $refusal;
        }
        if (!$report) {
            return response()->json(['message' => '此課程已確認不收，無需繳費'], 422);
        }

        Log::info('PaymentReport submitted', [
            'report_id'       => $report->id,
            'student_class_id' => $sc->ID,
            'amount'          => $data['reported_amount'],
            'method'          => $data['payment_method'],
        ]);

        return response()->json([
            'message' => '繳費回報已送出，分校對到帳後才會開收據',
            'report_id' => $report->id,
        ], 201);
    }

    /**
     * GET /api/v1/payment-reports
     * Director views pending/confirmed/rejected payment reports.
     */
    public function index(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));

        $query = PaymentReport::with([
            'student', 'studentClass.subjectRecord', 'confirmedByUser', 'invoice.payments', 'invoice.items',
        ]);

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($bid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->whereHas('student', fn ($q) => $q->where('CampusID', $bid));
        } elseif (!empty($campusIds)) {
            $query->whereHas('student', fn ($q) => $q->whereIn('CampusID', $campusIds));
        }

        if ($request->filled('student_class_id')) {
            $scId = (int) $request->input('student_class_id');
            $sc = \App\Models\StudentClass::with('student')->find($scId);
            if (!$sc || !$sc->student) {
                return response()->json(['message' => 'Not found'], 404);
            }
            $studentCampus = (int) ($sc->student->CampusID ?? 0);
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($studentCampus, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->where('StudentClassID', $scId);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $reports = $query->orderByRaw("FIELD(status, 'pending', 'confirmed', 'rejected')")
            ->orderBy('created_at', 'desc')
            ->paginate(30);

        $invoiceAmounts = app(InvoiceAmountReconciliationService::class);
        $payableResolver = app(BillingPayableResolver::class);
        $reports->getCollection()->transform(function ($r) use ($invoiceAmounts, $payableResolver) {
            $subjectName = $r->studentClass?->subjectRecord?->Subject_Name ?? '課程';
            $estimatedAmount = $r->studentClass?->Charge ?? 0;
            $payable = $r->invoice
                ? (function () use ($r, $invoiceAmounts) {
                    $projection = $invoiceAmounts->resolve($r->invoice, $r->studentClass);
                    return [
                        'payable_amount' => $projection['total_amount'],
                        'payable_outstanding' => $projection['outstanding_amount'],
                        'payable_status' => 'invoiced',
                        'payable_source' => 'invoice',
                        'payable_invoice_id' => (int) $r->invoice->id,
                        'billing_period' => $projection['billing_period'],
                    ];
                })()
                : $payableResolver->unbilled();
            return [
                'id'               => $r->id,
                'student_name'     => $r->student?->name ?? $r->reported_by_name,
                'student_id'       => $r->StudentID,
                'student_class_id' => $r->StudentClassID,
                'subject'          => $subjectName,
                'payment_date'     => $r->payment_date->format('Y-m-d'),
                'payment_method'   => $r->payment_method,
                'reported_amount'  => (float) $r->reported_amount,
                'account_last5'    => $r->account_last5,
                'note'             => (string) ($r->note ?? ''),
                'status'           => $r->status,
                'confirmed_by_name' => $r->confirmedByUser?->Name ?? null,
                'confirmed_at'     => $r->confirmed_at?->toIso8601String(),
                'rejection_note'   => $r->rejection_note,
                'charge'           => $estimatedAmount,
                'estimated_amount' => $estimatedAmount,
                'charge_semantics' => 'estimate_only',
                ...$payable,
                'created_at'       => $r->created_at?->toIso8601String(),
            ];
        });

        return response()->json($reports);
    }

    /**
     * PUT /api/v1/payment-reports/{id}/confirm
     * Director confirms a payment report → creates Payment, updates Invoice.
     * $legacyFlagBackfill (Founder GO 2026-10-21; never from the route) is set only by recordLegacyFlagBackfill() after
     * legacyFlagRefusal() proved `paid` rests on the legacy Paid flag alone: it skips just the "already paid" guards that
     * flag trips; every other guard, the bill cap and the ledger writes stay this one confirm path.
     */
    public function confirm(Request $request, $id)
    {
        return $this->confirmReport($request, $id);
    }

    /** The legacy backfill must pass the scope already locked by its outer transaction. */
    private function confirmReport(Request $request, $id, bool $legacyFlagBackfill = false, ?array $courseLocks = null)
    {
        $found = PaymentReport::findOrFail($id);
        if ($denied = $this->studentCampusRefusal($request, (int) $found->getAttribute('StudentID'))) {
            return $denied; // #4142: also covers confirm-batch, which forwards the caller's auth attributes
        }

        $userId = $request->attributes->get('auth_user_id') ?? $request->attributes->get('auth_user')?->id; // bearer auth sets only auth_user
        $confirmationNote = trim((string) $request->input('note', ''));
        // Routing id only — must not run inside the transaction (would start an RR
        // consistent-read snapshot before waiting on the course lock).
        $courseId = $this->resolveReportCourseId((int) $id);
        $studentId = (int) $found->StudentID;
        $courseLocks ??= $this->paymentCourseLockIds($courseId, $studentId);

        return DB::transaction(function () use ($id, $courseId, $userId, $confirmationNote, $legacyFlagBackfill, $courseLocks, $studentId) {
            // Global lock order with BillingCorrection::applyCountCorrection and void:
            // StudentClass → payment_reports (never report-first). Serializes confirm retries
            // after a lost response so a second Payment cannot be created.
            [$sc, $report, $lockedCourses] = $this->lockCourseThenReport((int) $id, $courseId, $courseLocks);

            if ((int) $report->StudentID !== $studentId || ($sc && (int) $sc->StudentID !== $studentId)) {
                return response()->json(['message' => '回報與課程的學生不一致，請重新核對。沒有變更帳款。', 'code' => 'invoice_owner_changed'], 409);
            }
            if ($report->status !== 'pending') {
                return response()->json(['message' => '此回報已處理過'], 422);
            }
            // Payment.Amount is whole NT$; a fractional legacy report would be truncated (0.50 → a NT$0 Payment).
            if (fmod((float) $report->reported_amount, 1.0) !== 0.0) {
                return response()->json([
                    'message' => '回報金額有小數，收款只能是整數元；請退回這筆回報後重新登記。沒有登記任何款項。',
                    'code' => 'fractional_amount',
                ], 422);
            }

            $note = $confirmationNote !== ''
                ? $confirmationNote
                : trim((string) ($report->note ?? ''));
            // Waived / refunded / tutoring / zero-fee, then a month another course's bill already carries (Codex P1 on #4867):
            // one rule set, shared with the receipt move (#5113).
            if ($refusal = CollectionTarget::gate($sc, empty($report->InvoiceID) ? null : (int) $report->InvoiceID, $report->payment_date)) {
                return $refusal;
            }
            // #4132 Codex P1: recheck package membership on confirm (convert already blocks payment_reports).
            $isCorrectionReport = DB::table('invoice_corrections')
                ->where('payment_report_id', (int) $report->id)
                ->exists();
            if ($isCorrectionReport && $sc && $sc->isPartOfPackage()) {
                return response()->json([
                    'message' => '這筆更正回報建立後，課程已加入共用方案；請先解除方案歸屬或作廢此回報後再處理。沒有登記任何款項。',
                    'code' => 'correction_reissue_joined_package',
                ], 422);
            }
            $package = $sc ? $this->lockPackageForCourse($sc) : null;

            if ($sc && !$legacyFlagBackfill && ($blockReason = $this->courseMoneyBlockReason((int) $sc->getKey(), (int) ($sc->getAttribute('Paid') ?? 0)))) {
                return $this->duplicateCoursePaymentResponse($blockReason, $sc);
            }
            // Founder 2026-12-06: the legacy 補登 path skips the check above, but an estimate bill never takes money either,
            // nor (2026-12-19) a month still open.
            if ($sc && $legacyFlagBackfill && in_array($blocked = $this->courseMoneyBlockReason((int) $sc->getKey(), 0), ['estimate', 'month_open'], true)) {
                return $this->duplicateCoursePaymentResponse($blocked, $sc);
            }
            if ($sc && !$legacyFlagBackfill && ($over = $this->amountExceedsOutstandingResponse((int) $sc->getKey(), (float) $report->reported_amount))) {
                return $over;
            }

            $invoice = null;
            if (!empty($report->InvoiceID)) {
                $invoice = Invoice::where('id', (int) $report->InvoiceID)
                    ->where('StudentClassID', $report->StudentClassID)
                    ->lockForUpdate()
                    ->first();
                // A stored Status=paid does not decide: the Payment-row projection below does (#3875).
                if ($invoice && (string) $invoice->Status === 'void') {
                    return response()->json([
                        'message' => '作廢帳單不可重新入帳，請使用目前有效帳單或讓系統建立新的對應帳單。',
                        'code' => 'void_invoice_cannot_confirm',
                    ], 422);
                }
                if ($invoice && $invoice->isEstimate()) {
                    return response()->json(['message' => Invoice::ESTIMATE_REFUSAL, 'code' => 'estimate_bill_not_collectible'], 422);
                }
            }

            if (! $invoice) {
                // in-app #666: a report stamped with its month follows the new-entry rule; the month check below still refuses
                // any other month, so a waiting report never moves. An unstamped report keeps the older rule.
                $invoice = $this->recordGate->pickOpenInvoice((int) $report->StudentClassID, $sc, true, $report->billing_period !== null);
            }
            // #4597 Codex P1: a count package owes one obligation; a payment through another member pays its open bill.
            if (! $invoice && $sc && $this->isSharedPackageObligation($package, $sc)) {
                $invoice = $this->pickOpenPackageInvoice($package, $sc);
            }
            if ($invoice && (int) $invoice->StudentID !== (int) $report->StudentID) {
                return response()->json(['message' => '回報與帳單的學生不一致，請重新核對。沒有變更帳款。', 'code' => 'invoice_owner_changed'], 409);
            }
            if ($monthOpen = $this->recordGate->monthOpenBillRefusal($invoice)) { // named or picked bill, legacy path too (#680)
                return $monthOpen;
            }
            $lineCourses = $invoice ? CollectionTarget::lockInvoiceLineCourses($invoice, $lockedCourses, $courseLocks) : collect();

            if ($invoice && $this->invoiceCoveredByPayments($invoice, $sc instanceof StudentClass ? $sc : null)) {
                return $this->invoiceAlreadyCoveredResponse($invoice);
            }
            if ($over = $this->amountExceedsInvoiceResponse($invoice, $sc, (float) $report->reported_amount)) {
                return $over;
            }

            $hasPaidInvoice = false;
            if (! $invoice) {
                $hasPaidInvoice = Invoice::where('StudentClassID', $report->StudentClassID)
                    ->where('Status', 'paid')
                    ->exists();
            }

            if (! $invoice && $sc && !$legacyFlagBackfill && ($partly = $this->monthlyBilling->partlyBilledMonth($sc))) {
                return response()->json($partly, 422); // #5703: same rule as directorRecord
            }
            if (! $invoice && $sc && !$legacyFlagBackfill && ((int) ($sc->Paid ?? 0) === 1 || $hasPaidInvoice) && !$this->unbilledMonthStillOwed($sc, $hasPaidInvoice)) {
                return $this->duplicateCoursePaymentResponse('paid', $sc);
            }

            $monthlyProjection = null;
            $period = null;
            if ($sc && $sc->ScheduleMode === 'date') {
                $period = $invoice && preg_match('/^\d{4}-\d{2}$/', (string) $invoice->billing_period)
                    ? (string) $invoice->billing_period : $this->monthlyBilling->collectionPeriodFor($sc, $report->payment_date);
                if (!$invoice && ($outside = $this->lessonsOutsideContractRefusal($sc))) {
                    return $outside;
                }
                // #4574: the month moved since 登記收款 (attendance or bills changed); never bill this payment to another month.
                if ($report->billing_period !== null && $report->billing_period !== $period) {
                    return response()->json(['message' => sprintf('登記時收的是 %s，現在要先收 %s（出席或帳單有變動）。這筆沒有入帳，請退回後重新登記。',
                        Carbon::createFromFormat('!Y-m', $report->billing_period)->format('Y 年 n 月'), Carbon::createFromFormat('!Y-m', $period)->format('Y 年 n 月')),
                        'code' => 'monthly_period_changed', 'billing_period' => $period, 'recorded_billing_period' => $report->billing_period], 422);
                }
                $actual = $this->monthlyBilling->summarizePeriod($sc, $period);
                $monthlyProjection = $invoice ? $this->invoiceProjection($invoice, $sc) : null;
                // A pending forecast must be rechecked before any ledger write.
                // Partial receipts remain allowed; explicit cross-month cycles keep their invoice authority.
                // Paid so far = Payment rows, never the stored PaidAmount (#3864 hotfix P1-b).
                $limit = max(0, (int) $actual['charge'] - (int) ($monthlyProjection['net_applied'] ?? 0));
                if ($actual['source'] === 'billable_sessions' && (!$invoice || ($monthlyProjection['computed_total_amount'] !== null && $monthlyProjection['repriceable']))
                    && (int) $report->reported_amount > $limit) {
                    return response()->json(['message' => '月結已上堂次或應收已變動，請重新核對回報金額。',
                        'code' => 'monthly_amount_stale', 'expected_amount' => $limit, 'billing_period' => $period,
                        'period_sessions' => (int) $actual['period_sessions']], 422);
                }
            }

            // #4597 (Founder 6A, RFC_SHARED_PACKAGE_COLLECTION §R4 Q5): a count package with no bill owes its package price,
            // not whatever was entered; the Payment records only what was received. X unknown → bill the entered amount, never mark paid.
            $billAmount = (int) $report->reported_amount;
            $enteredOnlyPackageBill = false;
            $packageBillSnapshot = null;
            if (!$invoice && $this->isSharedPackageObligation($package, $sc) && !$this->packageHasLiveBill($package)) {
                $packagePrice = $this->packagePrice($package);
                if ($packagePrice !== null && $billAmount > $packagePrice) {
                    return response()->json(['message' => sprintf('方案總價為 NT$%d，收款金額不可超過。沒有登記任何款項。', $packagePrice),
                        'code' => 'amount_exceeds_package_price', 'expected_amount' => $packagePrice], 422);
                }
                $enteredOnlyPackageBill = $packagePrice === null;
                $billAmount = $packagePrice ?? $billAmount;
                // #4766: the bill remembers it is this package's obligation, so a later rate change cannot hide it from a sibling payment.
                $packageBillSnapshot = $packagePrice === null ? null
                    : ['version' => 1, 'source' => 'package_obligation', 'package_id' => (int) $package->id, 'package_price' => $packagePrice];
            }

            // In-app #531 / #5160 (Founder 2026-11-11): a standalone count course with no bill owes its contract Charge, not what was typed.
            // Same authority as the over-entry refusal above (resolver `unbilled` = Charge); the Payment below still records only what came in.
            if (!$invoice && $packageBillSnapshot === null && !$legacyFlagBackfill && $sc && $this->isStandaloneCountCourse($sc)) {
                $firstBill = $this->contractChargeFirstBill($sc, $billAmount, (int) $report->id);
                if ($firstBill instanceof JsonResponse) {
                    return $firstBill;
                }
                if ($firstBill !== null) {
                    [$billAmount, $packageBillSnapshot] = $firstBill;
                }
            }

            if (!$invoice) {
                try {
                $invoice = app(InvoiceIssuer::class)->issue([
                    'StudentID'      => $report->StudentID,
                    'StudentClassID' => $report->StudentClassID,
                    'IssueDate'      => Carbon::today()->toDateString(),
                    'TotalAmount'    => $billAmount,
                    'ScheduleModeAtIssue' => $sc->ScheduleMode ?? null,
                    'billing_period' => $period, // in-app #432: the month checked above (date mode), else null
                    'billing_snapshot' => $packageBillSnapshot,
                ], [], true);
                } catch (BillingPeriodInvoiceExists) {
                    // Defense in depth: the lookup above attaches to any live invoice, so this is a race backstop.
                    return response()->json([
                        'message' => '此課程該月份已有有效帳單，請勿重複建立。',
                        'code' => 'billing_period_invoice_exists',
                    ], 409);
                }
            }

            if ($sc && $sc->ScheduleMode === 'date') {
                app(MonthlyBillFreeze::class)->priceBeforeFirstPayment($invoice, $sc, $monthlyProjection, $report->payment_date);
            }

            $payment = Payment::create([
                'InvoiceID'         => $invoice->id,
                'Amount'            => (int) $report->reported_amount,
                'PaidAt'            => $report->payment_date,
                'Method'            => $report->payment_method === 'transfer' ? 'transfer' : 'cash',
                'Note'              => $note ?: "繳費回報核帳確認 (report #{$report->id})",
                'payment_report_id' => $report->id,
            ]);

            // Recompute from Payment rows (now including this one), never stored PaidAmount + new (#3864 hotfix P1-b).
            $after = $this->invoiceProjection($invoice, $sc);
            $newPaid = (int) $after['net_applied'];
            $status = Invoice::statusFromProjection($after);
            $invoice->update([
                'PaidAmount'     => $newPaid,
                'Status'         => $status,
                'reconciled_at'  => Carbon::now(),
                'reconciled_by'  => $userId,
            ]);

            // Course Paid and the shared package mark: one rule set, shared with the receipt move (#5113).
            CollectionTarget::settle($sc, $package, $status, $enteredOnlyPackageBill, $report->payment_date);
            CollectionTarget::syncInvoiceLineCourses($invoice, $lineCourses, false);

            $report->update([
                'status'       => 'confirmed',
                'confirmed_by' => $userId,
                'confirmed_at' => Carbon::now(),
                'payment_id'   => $payment->id,
                'InvoiceID'    => $invoice->id,
            ]);

            Log::info('PaymentReport confirmed', [
                'report_id'  => $report->id,
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
                'user_id'    => $userId,
            ]);

            return response()->json([
                'message'    => '已確認入帳',
                'report_id'  => $report->id,
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
            ]);
        }, DeadlockRetry::ATTEMPTS); // #3986: a shared-package lock cycle with the other writer re-runs instead of a 500
    }

    /**
     * POST /api/v1/payment-reports/director-record
     * Admin/director records a claimed payment (LINE / verbal). Without `post` it does not mark Paid
     * or issue a receipt — accounting confirm does that (#1827 Phase 1). With `post` (#6124 item 2) the
     * record and that confirm are one transaction.
     */
    public function directorRecord(Request $request)
    {
        $data = $request->validate([
            'student_class_id' => 'required|integer',
            'invoice_id'       => 'nullable|integer',
            'payment_date'     => 'required|date|before_or_equal:today',
            'payment_method'   => 'required|in:transfer,cash',
            // Whole NT$ only: Payment/Invoice amounts are integer columns (#3875 review).
            'amount'           => 'required|integer|min:0|max:999999',
            'account_last5'    => 'nullable|string|max:5|regex:/^[0-9]*$/',
            'note'             => 'nullable|string|max:500',
            'free_gift'        => 'sometimes|boolean',
            // Founder D3/B1 (#4132): this payment settles a new bill that corrects a voided one; both notes cross-reference.
            'replaces_invoice_id' => 'nullable|integer|min:1',
            'correction_reason' => 'required_with:replaces_invoice_id|string|min:3|max:80',
            'idempotency_key'   => 'required_with:replaces_invoice_id|uuid',
            // in-app #666: the month the form quoted (monthly). When sent, another month is refused, even at the same price.
            'billing_period'    => 'nullable|date_format:Y-m',
            'expected_unbilled_amount' => 'sometimes|integer|min:0',
            // #6124 item 2: the director's own record posts in this request (record + 確認入帳, one transaction).
            'post'              => 'sometimes|boolean',
        ]);
        $freeGift = (bool) ($data['free_gift'] ?? false);
        $post = (bool) ($data['post'] ?? false);
        if ($post) {
            $request->validate(['idempotency_key' => 'required|uuid']);
        }

        $sc = StudentClass::with('student')->findOrFail($data['student_class_id']);
        if (!$sc->student) {
            return response()->json(['message' => '課程資料不存在'], 404);
        }

        $userId = $request->attributes->get('auth_user_id') ?? $request->attributes->get('auth_user')?->id; // bearer auth sets only auth_user
        // Founder GO 2026-10-21: 已收過，補登收款 for a legacy-flag-only course (Paid=1, no payment record).
        if ($request->boolean('legacy_flag_backfill')) {
            if ($freeGift || !empty($data['replaces_invoice_id'])) {
                return response()->json(['message' => '補登收款不能同時指定更正或標記免費。沒有登記任何款項。', 'code' => 'legacy_backfill_conflict'], 422);
            }
            $request->validate(['idempotency_key' => 'required|uuid']);
            $actorId = $request->attributes->get('auth_user')?->id;

            return $this->recordLegacyFlagBackfill($request, $data, (int) $sc->getKey(), $actorId === null ? null : (int) $actorId, empty($data['invoice_id']) ? null : (int) $data['invoice_id']);
        }
        // #4132 Codex P1: feature gate + campus auth before tutoring/zero-fee classification.
        if (!empty($data['replaces_invoice_id'])) {
            if (!config('billing.receipt_correction_reissue_enabled', false)) {
                return response()->json(['message' => '更正帳單收款功能尚未開放', 'code' => 'correction_reissue_disabled'], 404);
            }
            if ($freeGift || !empty($data['invoice_id'])) {
                return response()->json(['message' => '更正帳單不能同時指定其他帳單或標記免費。沒有登記任何款項。', 'code' => 'correction_reissue_conflict'], 422);
            }

            $actorId = $request->attributes->get('auth_user')?->id; // the auth_user_id attribute is not set on this route
            return $sc instanceof StudentClass ? $this->recordCorrectionReissue($request, $data, $sc, $actorId === null ? null : (int) $actorId)
                : response()->json(['message' => '課程資料不存在'], 404);
        }

        // #4142 (was free/gift only, #3991): authorize the campus before classifying, for every payment record
        // and the batch route. Legacy backfill and correction reissue above keep their own scope checks.
        if ($denied = $this->studentCampusRefusal($request, (int) $sc->getAttribute('StudentID'))) {
            return $denied;
        }
        // #3991: an explicit 免費／贈送 mark skips the generic zero-fee guard (it is not a payment); tutoring stays refused.
        if ($blockedTutoringPayment = $this->tutoringPaymentBlocked($sc, $freeGift)) {
            return $blockedTutoringPayment;
        }

        // #1096 (in-app #190): a date-mode (月結) course billed at NT$0 is nonsensical —
        // the reported "金額顯示0應該顯示3000" came from an unset monthly fee. Block a NT$0
        // record for date-mode and point staff to set the fee first. Count-mode is untouched,
        // so legitimately-free (0-fee) tutoring courses still settle at 0.
        if ($freeGift && (int) $data['amount'] !== 0) {
            return response()->json([
                'message' => '標記為「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」時金額必須是 NT$0。沒有登記任何款項。',
                'code' => 'free_gift_requires_zero',
            ], 422);
        }
        if (!$freeGift && $sc->getAttribute('ScheduleMode') === 'date' && (float) ($data['amount'] ?? 0) <= 0) {
            return response()->json([
                'message' => '月結課程的繳費金額不可為 0；若月費顯示為 0，請先於課程管理設定正確月費金額後再登記。'
                    . '若這門課確定免費，請勾選「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」。',
                'code' => 'monthly_fee_unset',
            ], 422);
        }
        if ($freeGift) {
            return $this->recordFreeGiftBill((int) $data['student_class_id'], $data, $userId);
        }

        // The scope 確認入帳 locks, read before the transaction and taken first, in its order (course ids ascending).
        $postLocks = $post ? $this->paymentCourseLockIds((int) $sc->getKey(), (int) $sc->getAttribute('StudentID')) : null;
        $postHash = $post ? hash('sha256', 'director-post|' . $sc->getKey() . '|' . $data['idempotency_key']) : null;

        return DB::transaction(function () use ($request, $data, $sc, $userId, $postLocks, $postHash) {
            $invoice = null;
            if ($postLocks !== null) {
                StudentClass::query()->whereIn('ID', $postLocks)->orderBy('ID')->lockForUpdate()->get(['ID']);
                // A resend of the same key (the first answer was lost) gets the first result; nothing is recorded twice.
                $replay = PaymentReport::query()->where('StudentClassID', $sc->getKey())->where('report_token_hash', $postHash)->first();
                if ($replay) {
                    return $replay->status === 'confirmed' && (int) $replay->reported_amount === (int) $data['amount']
                        && $replay->payment_method === $data['payment_method'] && $replay->payment_date?->toDateString() === Carbon::parse($data['payment_date'])->toDateString()
                        ? response()->json(['message' => '這筆收款已經入帳', 'report_id' => $replay->id, 'payment_id' => $replay->payment_id,
                            'invoice_id' => $replay->InvoiceID, 'status' => $replay->status, 'replayed' => true])
                        : response()->json(['message' => '這筆收款剛才已經送出過，和現在填的不同或已被更正。請重新載入後核對。沒有再登記任何款項。', 'code' => 'post_key_reused'], 409);
                }
            }
            $lockedCourse = StudentClass::query()->whereKey($sc->getKey())->lockForUpdate()->first();
            if (!$lockedCourse) {
                return response()->json(['message' => '找不到此課程'], 404); // deleted concurrently
            }
            if ($refusal = ContractMoneyState::waivedRefusal($lockedCourse, '此合約已確認不收，不能登記收款')) {
                return $refusal;
            }
            // #3892: package membership from the locked row, so a concurrent convertToPackage is never missed.
            $package = $this->lockPackageForCourse($lockedCourse);

            if ($shared = $this->sharedBillRefusal($lockedCourse, $data)) {
                return $shared;
            }
            // RecordGate (D, E, F): the same refusals the ledger shows as record_block; the amount checks stay between them.
            if ($refusal = $this->recordGate->courseRefusal($lockedCourse, (int) ($sc->getAttribute('Paid') ?? 0))) {
                return $refusal;
            }
            // Old clients posting a partial payment must first reload a new two-price agreement.
            $quote = $data['expected_unbilled_amount'] ?? ($postLocks !== null && empty($data['invoice_id']) ? $data['amount'] : null);
            if ($over = $this->amountExceedsOutstandingResponse((int) $sc->getKey(), (float) $data['amount'], $quote)) {
                return $over;
            }

            if (!empty($data['invoice_id'])) {
                $invoice = Invoice::where('id', (int) $data['invoice_id'])
                    ->where('StudentClassID', $sc->ID)
                    ->lockForUpdate()
                    ->first();

                if (!$invoice) {
                    return response()->json(['message' => '指定帳單不存在或不屬於此課程'], 404);
                }
                // A stored Status=paid does not decide: the Payment-row projection below does (#3875).
                if ((string) $invoice->Status === 'void') {
                    return response()->json([
                        'message' => '作廢帳單不可重新登記，請讓系統建立新的對應帳單。',
                        'code' => 'void_invoice_cannot_record',
                    ], 422);
                }
                if ($invoice->isEstimate()) {
                    return response()->json(['message' => Invoice::ESTIMATE_REFUSAL, 'code' => 'estimate_bill_not_collectible'], 422);
                }
            }

            // 沒指定帳單：用名單上顯示的那張（月結＝最早未繳清的一期；Founder 2026-10-13，取代 FR-006 當月優先）
            if (! $invoice) {
                $invoice = $this->recordGate->pickOpenInvoice((int) $sc->ID, $lockedCourse, true, true);
            }
            if ($monthOpen = $this->recordGate->monthOpenBillRefusal($invoice)) { // Founder 2026-12-19 (#680): named or picked
                return $monthOpen;
            }

            if ($invoice && ($covered = $this->recordGate->coveredRefusal($invoice, $lockedCourse, true))) {
                return $covered;
            }
            if ($over = $this->amountExceedsInvoiceResponse($invoice, $lockedCourse, (float) $data['amount'])) {
                return $over;
            }
            if (! $invoice && ($refusal = $this->recordGate->noBillRefusal($lockedCourse, (int) ($sc->Paid ?? 0)))) {
                return $refusal;
            }

            if ($sc->getAttribute('ScheduleMode') === 'date') {
                $billingPeriod = $invoice && preg_match('/^\d{4}-\d{2}$/', (string) $invoice->billing_period)
                    ? (string) $invoice->billing_period
                    : $this->monthlyBilling->collectionPeriodFor($lockedCourse, $data['payment_date']);
                $billing = $this->monthlyBilling->summarizePeriod($sc, $billingPeriod);
                // Paid so far = Payment rows, never the stored PaidAmount (#3864 hotfix P1-b). A non-repriceable bill
                // (paid/partial/has payments) keeps its fixed total: owe its projected outstanding (#3888 review).
                $projection = $invoice ? $this->invoiceProjection($invoice, $lockedCourse) : null;
                $expectedAmount = $projection && !$projection['repriceable'] ? (int) $projection['outstanding_amount']
                    : max(0, (int) $billing['charge'] - (int) ($projection['net_applied'] ?? 0));
                if (!empty($data['billing_period']) && $data['billing_period'] !== $billingPeriod) {
                    return response()->json([
                        'message' => sprintf('畫面上是 %s，現在要先收 %s（出席或帳單有變動）。沒有登記任何款項，請核對期別和應收金額後再登記。',
                            Carbon::createFromFormat('!Y-m', $data['billing_period'])->format('Y 年 n 月'),
                            Carbon::createFromFormat('!Y-m', $billingPeriod)->format('Y 年 n 月')),
                        'code' => 'monthly_period_changed',
                        'billing_period' => $billingPeriod,
                        'expected_amount' => $expectedAmount,
                    ], 422);
                }
                if ((int) $data['amount'] !== $expectedAmount) {
                    $month = Carbon::createFromFormat('!Y-m', $billingPeriod)->format('Y 年 n 月');
                    return response()->json([
                        'message' => $expectedAmount === 0
                            ? "{$month}沒有應收款。請核對這筆付款的月份。"
                            : sprintf('月結這次要收 %s，應收 NT$%d，請重新載入繳費通知後再登記。', $month, $expectedAmount),
                        'code' => 'monthly_amount_stale',
                        'expected_amount' => $expectedAmount,
                        'billing_period' => $billingPeriod,
                        'period_sessions' => (int) $billing['period_sessions'],
                    ], 422);
                }
            }

            // #3753: a shared CoursePackage is one obligation, so one pending report covers every member. The package row
            // lock (held above) serializes member records; locking the sibling's report after it would invert confirm()'s
            // report -> package order and deadlock (#3892 review), so package members read without a row lock.
            // Monthly ('date') package members are recorded per member against their own period subtotal, so they keep
            // the per-course pending check (#3892 review); only count-mode packages share one obligation.
            $existingPending = $this->isSharedPackageObligation($package, $lockedCourse)
                ? PaymentReport::query()->whereIn('StudentClassID', PaymentReport::pendingScopeCourseIds((int) $lockedCourse->getKey()))
                    ->where('status', 'pending')->first()
                : PaymentReport::where('StudentClassID', $sc->ID)->where('status', 'pending')->lockForUpdate()->first();
            if ($existingPending) {
                return response()->json([
                    'message' => ((int) $existingPending->StudentClassID === (int) $lockedCourse->getKey() ? '此課程' : '同一共用方案')
                        . '已有待確認入帳的回報。請先「確認入帳」或「退回」，再登記。',
                    'code' => 'pending_report_exists',
                    'report_id' => $existingPending->id,
                ], 422);
            }

            // #4574: keep the month checked above (monthly, no bill yet) so confirm can refuse if it moves.
            $report = $this->createPendingReport($lockedCourse, $data, $invoice?->id, $postHash, $invoice ? null : ($billingPeriod ?? null));
            if ($postLocks !== null) {
                $confirmed = $this->confirmReport($request, $report->id, false, $postLocks);
                if (!$confirmed instanceof JsonResponse || $confirmed->getStatusCode() !== 200) {
                    throw new HttpResponseException($confirmed); // roll the pending report back with the refusal: nothing is recorded
                }

                return response()->json(['status' => 'confirmed'] + $confirmed->getData(true));
            }

            Log::info('PaymentReport director-record pending', [
                'report_id'  => $report->id,
                'invoice_id' => $invoice?->id,
                'user_id'    => $userId,
            ]);

            return response()->json([
                'message'    => '已送出，待確認入帳',
                'report_id'  => $report->id,
                'payment_id' => null,
                'invoice_id' => $invoice?->id,
                'status'     => 'pending',
            ]);
        }, DeadlockRetry::ATTEMPTS); // #3986: a shared-package lock cycle with the other writer re-runs instead of a 500
    }

    /**
     * Founder GO 2026-10-21 (§只有舊「已收」標記): the director says the money of a legacy-flag-only course was received.
     * No separate money rule: the same pending report director-record writes, then confirmReport() (the 確認入帳 path:
     * bill pick or issue, Payment, projection, receipt) in this one transaction. Paid stays 1; the course now has payment
     * evidence, so the #4114 rule stops showing 需核對. A replay of the same idempotency key returns the first result.
     *
     * @param array<string, mixed> $data
     */
    private function recordLegacyFlagBackfill(Request $request, array $data, int $courseId, ?int $userId, ?int $invoiceId = null)
    {
        $tokenHash = hash('sha256', "legacy-flag-backfill|{$courseId}|" . $data['idempotency_key']);
        // Routing read and campus refusal before the transaction, so a caller outside the campus never takes a lock.
        $routing = StudentClass::query()->whereKey($courseId)->first(['ID', 'StudentID', 'PackageID']);
        if ($denied = $this->legacyFlagAccessRefusal($request, $routing)) {
            return $denied;
        }
        $lockIds = $this->legacyFlagCourseIds($routing);
        $paymentCourseIds = $this->paymentCourseLockIds($courseId, (int) $routing->StudentID);

        return DB::transaction(function () use ($request, $data, $courseId, $userId, $tokenHash, $lockIds, $invoiceId, $paymentCourseIds) {
            [$course, $package, $standingReport] = $this->lockLegacyFlagCourses($courseId, $lockIds, $paymentCourseIds);
            if ($denied = $this->legacyFlagAccessRefusal($request, $course)) { // again on the locked row
                return $denied;
            }
            $replay = PaymentReport::query()->where('StudentClassID', $courseId)->where('report_token_hash', $tokenHash)->first();
            if ($replay && (int) $replay->reported_amount === (int) $data['amount'] && $replay->payment_method === $data['payment_method'] && $replay->payment_date?->toDateString() === Carbon::parse($data['payment_date'])->toDateString()) {
                return response()->json(['message' => '這筆補登已經完成', 'report_id' => $replay->id, 'payment_id' => $replay->payment_id,
                    'invoice_id' => $replay->InvoiceID, 'status' => $replay->status, 'replayed' => true]);
            }
            if ($shared = $this->sharedBillRefusal($course, ['invoice_id' => $invoiceId] + $data)) {
                return $shared;
            }
            if ($refusal = $this->legacyFlagRefusal($course, $standingReport)) {
                return $refusal;
            }
            // #4367: pay the bill the director saw, not whichever pickOpenInvoice() finds first; it must be this course's, live and owing.
            $picked = $invoiceId === null ? null : Invoice::query()->where("id", $invoiceId)->where("StudentClassID", $courseId)->lockForUpdate()->first();
            if ($invoiceId !== null && (!$picked || (string) $picked->Status === 'void' || (int) $this->invoiceProjection($picked, $course)['outstanding_amount'] <= 0)) {
                return response()->json(['message' => '指定的帳單不存在、已作廢或已收齊，請重新載入後再補登。沒有登記任何款項。', 'code' => 'legacy_backfill_invoice_stale'], 422);
            }
            if ((int) $data['amount'] <= 0) {
                return response()->json(['message' => '補登金額必須大於 0，請填實際收到的金額。沒有登記任何款項。', 'code' => 'zero_amount_with_balance'], 422);
            }
            if ($course->getAttribute('ScheduleMode') === 'date' && $this->pickOpenInvoice($courseId, $course) === null) {
                // #5703: a month that already has a bill gets no second one; say so instead of capping at a whole-month charge.
                if ($partly = $this->monthlyBilling->partlyBilledMonth($course)) {
                    return response()->json($partly, 422);
                }
                // No bill to cap the amount (confirm() caps only session-based periods): a new bill never exceeds the charge of the
                // month confirm() will bill (the same collectionPeriodFor: oldest unbilled month, else the payment date's).
                $limit = (int) $this->monthlyBilling->summarizePeriod($course, $this->monthlyBilling->collectionPeriodFor($course, $data['payment_date']))['charge'];
                if ((int) $data['amount'] > $limit) {
                    return response()->json(['message' => sprintf('月結本期應收為 NT$%d，補登金額不可超過。沒有登記任何款項。', $limit),
                        'code' => 'monthly_amount_stale', 'expected_amount' => $limit], 422);
                }
            }
            $report = $this->createPendingReport($course, $data, $picked?->id, $tokenHash);
            $confirmed = $this->confirmReport($request, $report->id, true, $paymentCourseIds);
            if (!$confirmed instanceof JsonResponse || $confirmed->getStatusCode() !== 200) {
                throw new HttpResponseException($confirmed); // roll the pending report back with the refusal
            }
            // Money still owed on this course or, in a shared package, on any member's bill: drop the mark, as void() does.
            $statuses = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds($lockIds);
            $owes = ($statuses[$courseId]['status'] ?? null) !== 'paid'
                || collect($lockIds)->contains(fn ($id) => in_array($statuses[$id]['status'] ?? null, ['unpaid', 'partial'], true));
            if ($owes) {
                $this->dropLegacyPaidMarks($course->refresh(), $package);
            }
            $this->auditLegacyFlag($course, $userId, 'student_class.legacy_paid_flag_backfill', ['reason_code' => 'legacy_paid_flag_backfill']);

            return response()->json(['status' => 'confirmed'] + (array) $confirmed->getData(true));
        }, DeadlockRetry::ATTEMPTS); // a deadlock with a concurrent confirm re-runs: the replay key makes that safe
    }

    /**
     * POST /api/v1/payment-reports/legacy-flag-clear — Founder GO 2026-10-21: 其實沒收，改成未繳.
     * Clears only the legacy flag (Paid=0, Pay=0, PayDate=null) of a legacy-flag-only course; never touches invoices or
     * payments. Repeating it on a course already back to Paid=0 changes nothing (idempotent).
     */
    public function clearLegacyFlag(Request $request)
    {
        $data = $request->validate([
            'student_class_id' => 'required|integer|min:1',
            'reason' => 'required|string|min:2|max:200',
        ]);
        $courseId = (int) $data['student_class_id'];
        $actorId = $request->attributes->get('auth_user')?->id;

        // Routing read and campus refusal before the transaction, so a caller outside the campus never takes a lock.
        $routing = StudentClass::query()->whereKey($courseId)->first(['ID', 'StudentID', 'PackageID']);
        if ($denied = $this->legacyFlagAccessRefusal($request, $routing)) {
            return $denied;
        }
        $lockIds = $this->legacyFlagCourseIds($routing);

        return DB::transaction(function () use ($request, $data, $courseId, $actorId, $lockIds) {
            [$course, $package, $standingReport] = $this->lockLegacyFlagCourses($courseId, $lockIds);
            if ($denied = $this->legacyFlagAccessRefusal($request, $course)) { // again on the locked row
                return $denied;
            }
            $hasPayment = isset(app(BillingPayableResolver::class)->validPaymentEvidence([$courseId])['classes'][$courseId]);
            if (!$course->isEffectivelyPaid() && !$hasPayment) { // a member can be paid by its package's mark alone
                return response()->json(['message' => '這門課已經是未繳，不需要再改', 'student_class_id' => $courseId, 'replayed' => true]);
            }
            if ($refusal = $this->legacyFlagRefusal($course, $standingReport)) {
                return $refusal;
            }
            $cleared = $this->dropLegacyPaidMarks($course, $package);
            // What is owed now: an open bill's balance (the resolver's), else the contract amount (as AlertController).
            $status = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$courseId])[$courseId] ?? [];
            $owed = ($status['source'] ?? null) === 'invoice' ? (int) $status['outstanding'] : (int) ($course->Charge ?? 0);
            $this->auditLegacyFlag($course, $actorId === null ? null : (int) $actorId, 'student_class.legacy_paid_flag_cleared', [
                'reason_code' => 'legacy_paid_flag_cleared',
                'reason_hash' => hash('sha256', trim((string) $data['reason'])),
                'outstanding_amount' => $owed,
                'row_count' => $cleared, // courses whose mark came off: more than 1 only for a shared package
            ]);

            return response()->json(['message' => '已改成未繳', 'student_class_id' => $courseId]);
        }, DeadlockRetry::ATTEMPTS);
    }

    /**
     * #4142: a director may record, confirm or reject only for students in their own campuses
     * (`require_campus` checks only that the caller has some campus). super_admin is not limited.
     */
    private function studentCampusRefusal(Request $request, int $studentId)
    {
        if ($request->attributes->get('auth_role') === 'super_admin') {
            return null;
        }
        $campusId = (int) DB::table('Student')->where('id', $studentId)->value('CampusID');
        $allowed = $campusId > 0
            && in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);

        return $allowed ? null : response()->json(['message' => 'Forbidden'], 403);
    }

    /** Campus authorization for the legacy-flag actions (404 for a missing course, 403 outside the caller's campuses). */
    private function legacyFlagAccessRefusal(Request $request, ?StudentClass $course)
    {
        $campusId = $course ? (int) DB::table('Student')->where('id', $course->StudentID)->value('CampusID') : 0;
        if (!$course || $campusId <= 0) {
            return response()->json(['message' => '找不到此課程'], 404);
        }
        $allowed = $request->attributes->get('auth_role') === 'super_admin'
            || in_array($campusId, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true);

        return $allowed ? null : response()->json(['message' => 'Forbidden'], 403);
    }

    /**
     * Both legacy-flag actions apply to a course of any mode (count or monthly, single or in a shared package) whose `paid`
     * rests on the legacy Paid / package paid mark alone: marked paid, no net payment on any non-void bill of it or its
     * package (BillingPayableResolver::validPaymentEvidence, the #4114 rule) and no pending or confirmed payment report
     * on it or its package. Caller holds the locks of lockLegacyFlagCourses() and passes the report it returned.
     */
    private function legacyFlagRefusal(StudentClass $course, ?PaymentReport $standingReport)
    {
        $id = (int) $course->getKey();
        $refuse = fn (string $message, string $code) => response()->json(['message' => $message . '沒有變更任何資料。', 'code' => $code], 422);
        if ($blocked = $this->tutoringPaymentBlocked($course)) {
            return $blocked;
        }
        if ($waived = ContractMoneyState::waivedRefusal($course, '此合約已確認不收，不能變更繳費狀態')) {
            return $waived;
        }
        if ((int) ($course->Charge ?? 0) <= 0 && (float) ($course->Rate ?? 0) <= 0) { // 0 元 courses are out of scope
            return $refuse('這門課沒有設定收費金額，不需要補登或改未繳；若要收費請先到課程管理設定費用。', 'legacy_flag_zero_fee');
        }
        if ($course->isTrialFeeRecordedByDate()) {
            return $refuse('這是已記錄繳費日期的試聽費，依設計不開帳單，不是舊資料，不需要補登或改未繳。', 'legacy_flag_trial_fee');
        }
        if (!$course->isEffectivelyPaid()) { // Paid=1, or the shared package's paid mark
            return $refuse('這門課沒有「已收」標記，請重新整理。', 'legacy_flag_not_set');
        }
        if (isset(app(BillingPayableResolver::class)->validPaymentEvidence([$id])['classes'][$id])) {
            return $refuse('這門課已有收款紀錄，不是只有舊標記；請重新整理後在學生帳務核對。', 'legacy_flag_has_payment');
        }
        // A package's members share one paid mark, so a report on any of them counts (read under lock by lockLegacyFlagCourses).
        $report = $standingReport;
        if ($report) {
            return $report->status === 'pending'
                ? $refuse('這門課有待核對的繳費回報，請先確認入帳或退回那筆回報。', 'pending_report_exists')
                : $refuse('這門課已有確認過的收款回報，請在學生帳務核對那筆收款。', 'confirmed_report_exists');
        }

        return null;
    }

    /**
     * The course plus its same-student package siblings, ascending: PackagePaidMarks::mark() flags them all, so they share one
     * legacy mark. $lock = a locking recheck on the already locked course.
     *
     * @return int[]
     */
    private function legacyFlagCourseIds(StudentClass $course, bool $lock = false): array
    {
        return PackagePaidMarks::courseIds($course, $lock);
    }

    /**
     * Everything a legacy-flag decision reads, locked before the first plain read, in confirm()'s order: the course and (shared
     * package) its same-student siblings by id, their pending/confirmed reports, the package row, then their live bills. A
     * concurrent confirm/void/record on any member has either committed before the checks run or waits for this transaction.
     * $ids come from a routing read before the transaction (a plain read inside it would fix the snapshot before the waits),
     * after the campus check on that read: a caller outside the campus never reaches these locks.
     *
     * @param int[] $ids legacyFlagCourseIds() of the routing read
     * @return array{0: ?StudentClass, 1: ?CoursePackage, 2: ?PaymentReport} course (null = missing), package, a standing report
     */
    private function lockLegacyFlagCourses(int $courseId, array $ids, array $paymentCourseIds = []): array
    {
        StudentClass::query()->whereIn('ID', array_unique([...$ids, ...$paymentCourseIds]))->orderBy('ID')->lockForUpdate()->pluck('ID');
        $course = StudentClass::query()->whereKey($courseId)->lockForUpdate()->first(); // a lone model, as the callers always used
        if (!$course) {
            return [null, null, null];
        }
        if ($this->legacyFlagCourseIds($course, true) !== $ids) { // the package changed between the routing read and the locks
            throw new HttpResponseException(response()->json(['message' => '這門課的共用方案剛被變更，請重新整理後再試。沒有變更任何資料。', 'code' => 'legacy_flag_membership_changed'], 409));
        }
        $reports = PaymentReport::query()->whereIn('StudentClassID', $ids)->whereIn('status', ['pending', 'confirmed'])->orderBy('id')->lockForUpdate()->get();
        $package = $this->lockPackageForCourse($course);
        Invoice::query()->whereIn('StudentClassID', $ids)->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->orderBy('id')->lockForUpdate()->pluck('id');
        // A stale PackageID can point at another student's or campus's package: its paid mark is not this caller's to change.
        if ($package && ((int) $package->student_id !== (int) $course->StudentID
            || (int) $package->campus_id !== (int) DB::table('Student')->where('id', $course->StudentID)->value('CampusID'))) {
            throw new HttpResponseException(response()->json(['message' => '這門課指向的共用方案不屬於同一位學生或分校，請先核對課程的方案歸屬。沒有變更任何資料。', 'code' => 'legacy_flag_package_mismatch'], 422));
        }

        return [$course, $package, $reports->firstWhere('status', 'pending') ?? $reports->first()];
    }

    /** The legacy mark off (void()/撤銷收款 semantics): the course and, for a package, its paid mark and every member's. @return int courses changed */
    private function dropLegacyPaidMarks(StudentClass $course, ?CoursePackage $package): int
    {
        return PackagePaidMarks::drop($course, $package);
    }

    /** @param array<string, int|string> $metadata no free text: a reason is stored only as its hash */
    private function auditLegacyFlag(StudentClass $course, ?int $actorId, string $event, array $metadata): void
    {
        SecurityAuditEvent::append($event, 'success', [
            'campus_id' => DB::table('Student')->where('id', $course->StudentID)->value('CampusID'),
            'actor_type' => 'user', 'actor_id' => $actorId,
            'subject_type' => 'student_class', 'subject_id' => (int) $course->getKey(),
        ], $metadata + ['outcome' => 'success'], true); // required: an audit failure rolls the billing write back
    }

    /** The 已回報、待核對 report director-record writes (also the first step of the legacy-flag backfill). @param array<string, mixed> $data */
    private function createPendingReport(StudentClass $sc, array $data, ?int $invoiceId, ?string $tokenHash = null, ?string $billingPeriod = null): PaymentReport
    {
        return PaymentReport::create([
            'StudentID'         => $sc->StudentID,
            'StudentClassID'    => $sc->ID,
            'InvoiceID'         => $invoiceId,
            'billing_period'    => $billingPeriod,
            'reported_by_name'  => (string) $sc->student?->name,
            'payment_date'      => $data['payment_date'],
            'payment_method'    => $data['payment_method'],
            'reported_amount'   => $data['amount'],
            'account_last5'     => $data['account_last5'] ?? null,
            'note'              => trim((string) ($data['note'] ?? '')) ?: null,
            'status'            => 'pending',
            'report_token_hash' => $tokenHash ?? hash('sha256', 'director-' . $sc->ID . '-' . now()->timestamp),
            'token_expires_at'  => Carbon::now()->addDays(30),
        ]);
    }

    /** Receipt-intent reissue; confirmation separately settles the pending report. @param array<string, mixed> $data */
    private function recordCorrectionReissue(Request $request, array $data, StudentClass $sc, ?int $userId)
    {
        $link = app(InvoiceCorrectionLink::class);
        return DB::transaction(function () use ($request, $data, $sc, $userId, $link) {
            // Fresh authorization and ownership, locked student → course → invoices.
            $student = Student::query()->whereKey($sc->StudentID)->lockForUpdate()->first();
            $course = StudentClass::query()->whereKey($sc->getKey())->lockForUpdate()->first();
            $campusAllowed = $student && ($request->attributes->get('auth_role') === 'super_admin'
                || in_array((int) $student->CampusID, array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])), true));
            if (!$student || !$course || (int) $course->StudentID !== (int) $student->getKey() || !$campusAllowed) {
                return response()->json(['message' => '找不到此課程', 'code' => 'replaces_invoice_not_found'], 404);
            }
            // Course-classifying guards only after campus auth.
            if ($blockedTutoringPayment = $this->tutoringPaymentBlocked($course)) {
                return $blockedTutoringPayment;
            }
            if ($refusal = ContractMoneyState::waivedRefusal($course, '此合約已確認不收，不能登記收款')) {
                return $refusal;
            }
            if ((string) ($course->ScheduleMode ?? 'count') !== 'count' || $course->isPartOfPackage()) {
                return response()->json(['message' => '目前只有單一堂數制課程可以登記更正帳單。沒有登記任何款項。', 'code' => 'correction_reissue_count_only'], 422);
            }
            $replaced = Invoice::query()->whereKey((int) $data['replaces_invoice_id'])->lockForUpdate()->first();
            $check = $link->precheck($replaced, $course, true, (string) $data['correction_reason'], (int) $data['amount'], (string) $data['idempotency_key']);
            if ($check['refusal']) {
                return $check['refusal'];
            }
            if ($replay = $check['replay']) {
                $report = PaymentReport::query()->whereKey((int) $replay->payment_report_id)->first();
                if (!$report || (int) $report->InvoiceID !== (int) $replay->replacement_invoice_id
                    || (int) $report->StudentClassID !== (int) $course->getKey()
                    || (int) $report->StudentID !== (int) $student->getKey()
                    || (float) $report->reported_amount !== (float) $data['amount']
                    || $report->payment_date?->toDateString() !== Carbon::parse($data['payment_date'])->toDateString()
                    || $report->payment_method !== $data['payment_method']
                    || (string) $report->account_last5 !== (string) ($data['account_last5'] ?? '')
                    || (string) $report->note !== (string) (trim((string) ($data['note'] ?? '')) ?: null)) {
                    return response()->json(['message' => '更正回報資料與原請求不同，請重新核對帳務。', 'code' => 'correction_replay_incompatible'], 409);
                }
                return response()->json(['message' => '這筆更正已經送出過', 'report_id' => $report->id, 'payment_id' => null, 'correction_id' => (int) $replay->id,
                    'invoice_id' => (int) $replay->replacement_invoice_id, 'status' => $report->status ?? 'pending', 'replayed' => true]);
            }
            if ((int) $data['amount'] <= 0) {
                return response()->json(['message' => '更正帳單的金額必須大於 0。沒有登記任何款項。', 'code' => 'correction_amount_invalid'], 422);
            }
            if ($blockReason = $this->courseMoneyBlockReason((int) $course->getKey(), (int) ($course->getAttribute('Paid') ?? 0))) {
                return $this->duplicateCoursePaymentResponse($blockReason);
            }
            if ($over = $this->amountExceedsOutstandingResponse((int) $course->getKey(), (float) $data['amount'])) {
                return $over;
            }
            if ($this->pickOpenInvoice((int) $course->getKey(), $course)) {
                return response()->json(['message' => '此課程還有未作廢的帳單，請直接登記那張帳單。沒有登記任何款項。', 'code' => 'open_invoice_exists'], 422);
            }
            // Confirmation locks report → course; course lock already serializes new reports.
            if ($pending = PaymentReport::query()->where('StudentClassID', $course->getKey())->where('status', 'pending')->first()) {
                return response()->json(['message' => '此課程已有待確認入帳的回報。請先「確認入帳」或「退回」，再登記。',
                    'code' => 'pending_report_exists', 'report_id' => $pending->id], 422);
            }

            $invoice = app(InvoiceIssuer::class)->issue([
                'StudentID' => $course->StudentID, 'StudentClassID' => $course->getKey(), 'IssueDate' => Carbon::today()->toDateString(),
                'TotalAmount' => (int) $data['amount'], 'ScheduleModeAtIssue' => 'count',
            ], [['StudentClassID' => $course->getKey(), 'Description' => '更正帳單', 'Amount' => (int) $data['amount']]]);
            $correctionId = $link->link($replaced, $invoice, $userId, (string) $data['correction_reason'], (string) $data['idempotency_key']);

            /** @var PaymentReport $report */
            $report = PaymentReport::query()->create([
                'StudentID' => $student->getKey(), 'StudentClassID' => $course->getKey(), 'InvoiceID' => $invoice->id,
                'reported_by_name' => $student->name, 'payment_date' => $data['payment_date'],
                'payment_method' => $data['payment_method'], 'reported_amount' => $data['amount'],
                'account_last5' => $data['account_last5'] ?? null, 'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'status' => 'pending', 'report_token_hash' => hash('sha256', 'director-' . $course->getKey() . '-' . now()->timestamp),
                'token_expires_at' => Carbon::now()->addDays(30),
            ]);
            DB::table('invoice_corrections')->where('id', $correctionId)->update(['payment_report_id' => $report->getKey()]);
            Log::info('PaymentReport director-record correction reissue', ['report_id' => $report->getKey(), 'invoice_id' => $invoice->id,
                'replaces_invoice_id' => $replaced->id, 'user_id' => $userId]);

            return response()->json(['message' => '已開更正帳單並送出，待確認入帳', 'report_id' => $report->getKey(), 'payment_id' => null,
                'invoice_id' => (int) $invoice->id, 'status' => 'pending', 'correction_id' => $correctionId]);
        });
    }

    /** #3991 (Founder 2026-10-13): an audited NT$0 免費／贈送 bill for a course with no fee; a bill, not a payment.
     * @param array<string, mixed> $data */
    private function recordFreeGiftBill(int $studentClassId, array $data, mixed $userId)
    {
        return DB::transaction(function () use ($studentClassId, $data, $userId) {
            $course = StudentClass::query()->whereKey($studentClassId)->lockForUpdate()->first();
            if (!$course) {
                return response()->json(['message' => '找不到此課程'], 404);
            }
            if ($refusal = ContractMoneyState::waivedRefusal($course, '此合約已確認不收，不能登錄帳單')) {
                return $refusal;
            }
            if (Invoice::courseHasFee($course)) {
                return response()->json([
                    'message' => '這門課有設定費用（或費用在套裝上），不能登錄為「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」。沒有登記任何款項。',
                    'code' => 'free_gift_course_has_fee',
                ], 422);
            }
            // #4012: a pending report must be confirmed or rejected first; the NT$0 mark would make the course `free`,
            // which drops it from the collection queue while the zero-fee guard blocks confirming that report.
            if (PaymentReport::query()->where('StudentClassID', $course->ID)->where('status', 'pending')->exists()) {
                return response()->json([
                    'message' => '這門課還有一筆待確認入帳的付款回報，請先確認或退回那筆回報，再標記「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」。沒有登記任何款項。',
                    'code' => 'free_gift_pending_report',
                ], 422);
            }
            $freeNote = trim(Invoice::ZERO_REASON_FREE_GIFT_LABEL . ' ' . trim((string) ($data['note'] ?? '')));
            $named = !empty($data['invoice_id']);
            $period = !$named && $course->getAttribute('ScheduleMode') === 'date'
                ? $this->monthlyBilling->defaultPeriodFor($course, $data['payment_date']) : null;
            $query = Invoice::query();
            if ($named) {
                $query->whereKey((int) $data['invoice_id']);
            }
            if ($period !== null) {
                $query->where('billing_period', $period);
            }
            $matches = $query->where('StudentClassID', $course->ID)
                ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->orderBy('id')->lockForUpdate()->get();
            if ($matches->count() > 1) { // #3991 review: never pick one of several live bills for the same term
                return response()->json(['message' => '這期有多張有效帳單，請先在學生帳務更正。沒有登記任何款項。', 'code' => 'free_gift_invoice_ambiguous'], 409);
            }
            $invoice = $matches->first();
            if (!$invoice && $named) {
                return response()->json(['message' => '指定帳單不存在、已作廢或不屬於此課程'], 404);
            }

            if ($invoice && (int) $invoice->StudentID !== (int) $course->StudentID) {
                // #3991 review: never relabel a bill that belongs to another student.
                return response()->json([
                    'message' => '這張帳單不屬於這門課的學生，不能改成「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」。請先在學生帳務更正帳單。沒有登記任何款項。',
                    'code' => 'free_gift_invoice_owner_mismatch',
                    'invoice_id' => (int) $invoice->id,
                ], 422);
            }
            if ($invoice && $invoice->billing_period === null && $course->getAttribute('ScheduleMode') === 'date') { // #3991 review: never guess the month
                return response()->json(['message' => '這張月結帳單沒有月份，請先在學生帳務更正帳單月份。沒有登記任何款項。', 'code' => 'free_gift_invoice_unperiodized'], 422);
            }
            if ($invoice) {
                $projection = $this->invoiceProjection($invoice, $course);
                if ((int) $projection['total_amount'] > 0 || (int) $projection['net_applied'] > 0 || (int) $invoice->TotalAmount !== 0
                    || $invoice->payments()->exists() || PaymentReport::query()->where('InvoiceID', $invoice->id)->exists()) {
                    return response()->json([
                        'message' => sprintf('這期已有 NT$%d 的帳單或收款，不能改成「%s」。沒有登記任何款項。', $projection['total_amount'], Invoice::ZERO_REASON_FREE_GIFT_LABEL),
                        'code' => 'free_gift_invoice_has_amount',
                        'invoice_id' => (int) $invoice->id,
                    ], 422);
                }
                $invoice->fill(['zero_amount_reason' => Invoice::ZERO_REASON_FREE_GIFT, 'Status' => 'paid', 'PaidAmount' => 0] + ($invoice->isMarkedFreeGift() ? [] : ['reconciled_at' => now(), 'reconciled_by' => $userId ?: null]) + [ // #4018: who granted it; a repeat request keeps the first approver
                    'Note' => mb_substr(trim($invoice->Note . ' ' . $freeNote), 0, 255)])->save();
            } else {
                try {
                    $invoice = app(InvoiceIssuer::class)->issue(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                        'IssueDate' => $data['payment_date'], 'TotalAmount' => 0, 'Status' => 'paid', 'ScheduleModeAtIssue' => $course->getAttribute('ScheduleMode'),
                        'Note' => mb_substr($freeNote, 0, 255), // Invoice.Note is VARCHAR(255)
                        'billing_period' => $period, 'zero_amount_reason' => Invoice::ZERO_REASON_FREE_GIFT,
                        'reconciled_at' => now(), 'reconciled_by' => $userId ?: null], [], true);
                } catch (BillingPeriodInvoiceExists) {
                    return response()->json(['message' => '此課程該月份已有有效帳單，請重新整理後再試。', 'code' => 'billing_period_invoice_exists'], 409);
                }
            }

            Log::info('PaymentReport director-record free-gift bill', ['invoice_id' => (int) $invoice->id, 'student_class_id' => (int) $course->ID, 'user_id' => $userId]);

            return response()->json([
                'message' => '已登錄 NT$0「' . Invoice::ZERO_REASON_FREE_GIFT_LABEL . '」帳單（不是收款，不用確認入帳）',
                'report_id' => null, 'payment_id' => null, 'invoice_id' => (int) $invoice->id,
                'status' => Invoice::ZERO_REASON_FREE_GIFT,
                'zero_amount_reason' => Invoice::ZERO_REASON_FREE_GIFT,
            ]);
        });
    }

    /**
     * POST /api/v1/payment-reports/director-record-batch
     */
    public function directorRecordBatch(Request $request)
    {
        $data = $request->validate([
            'payment_date'   => 'required|date|before_or_equal:today',
            'payment_method' => 'required|in:transfer,cash',
            'note'           => 'nullable|string|max:500',
            'entries'        => 'required|array|min:1|max:40',
            'entries.*.student_class_id' => 'required|integer',
            'entries.*.amount'           => 'required|integer|min:0|max:999999',
            'entries.*.account_last5'    => 'nullable|string|max:5|regex:/^[0-9]*$/',
            'entries.*.invoice_id'       => 'nullable|integer',
            'entries.*.expected_unbilled_amount' => 'sometimes|integer|min:0',
            'post'            => 'sometimes|boolean', // #6124 item 2: each entry posts in its own transaction
            'idempotency_key' => 'required_if:post,true|uuid',
        ]);
        $post = (bool) ($data['post'] ?? false);

        $results = [];
        $accepted = 0;
        foreach ($data['entries'] as $index => $entry) {
            $payload = [
                'student_class_id' => $entry['student_class_id'],
                'payment_date'     => $data['payment_date'],
                'payment_method'   => $data['payment_method'],
                'amount'           => $entry['amount'],
            ];
            if (isset($entry['expected_unbilled_amount'])) {
                $payload['expected_unbilled_amount'] = $entry['expected_unbilled_amount'];
            }
            if (!empty($entry['account_last5'])) {
                $payload['account_last5'] = $entry['account_last5'];
            }
            if (!empty($entry['invoice_id'])) {
                $payload['invoice_id'] = $entry['invoice_id'];
            }
            if (!empty($data['note'])) {
                $payload['note'] = $data['note'];
            }
            if ($post) {
                $payload += ['post' => true, 'idempotency_key' => $data['idempotency_key']]; // the per-course hash keeps entries apart
            }

            $inner = Request::create('/api/v1/payment-reports/director-record', 'POST', $payload);
            $inner->headers->set('Accept', 'application/json');
            foreach (['auth_user', 'auth_user_id', 'auth_role', 'auth_campus_ids'] as $key) { // auth_user: bearer auth sets only this, and it names who confirmed
                $inner->attributes->set($key, $request->attributes->get($key));
            }

            try {
                $resp = $this->directorRecord($inner);
            } catch (HttpResponseException $e) {
                $resp = $e->getResponse(); // a posting that was refused and rolled back: this entry recorded nothing
            }
            $body = json_decode($resp->getContent(), true) ?: [];
            $http = $resp->getStatusCode();
            if ($http < 300) {
                $accepted++;
            }
            $results[] = [
                'index' => $index,
                'student_class_id' => (int) $entry['student_class_id'],
                'http_status' => $http,
                'report_id' => $body['report_id'] ?? null,
                'status' => $body['status'] ?? null,
                'message' => $body['message'] ?? null,
                'code' => $body['code'] ?? null,
            ];
        }

        return response()->json([
            'message' => ($post ? '已收' : '已送出') . " {$accepted} / " . count($data['entries']) . ' 筆' . ($post ? '' : '，待確認入帳'),
            'accepted' => $accepted,
            'results' => $results,
        ], $accepted === count($data['entries']) ? 200 : 207);
    }

    /**
     * POST /api/v1/payment-reports/confirm-batch
     */
    public function confirmBatch(Request $request)
    {
        $data = $request->validate([
            'ids'  => 'required|array|min:1|max:40',
            'ids.*' => 'integer',
            'note' => 'nullable|string|max:500',
        ]);

        $results = [];
        $accepted = 0;
        foreach (array_values(array_unique($data['ids'])) as $id) {
            $inner = Request::create('/api/v1/payment-reports/' . $id . '/confirm', 'PUT', [
                'note' => $data['note'] ?? '',
            ]);
            $inner->headers->set('Accept', 'application/json');
            foreach (['auth_user', 'auth_user_id', 'auth_role', 'auth_campus_ids'] as $key) { // auth_user: bearer auth sets only this, and it names who confirmed
                $inner->attributes->set($key, $request->attributes->get($key));
            }
            try {
                $resp = $this->confirm($inner, $id);
            } catch (HttpResponseException $e) {
                // The individual transaction has rolled back; another entry may already have committed.
                $resp = $e->getResponse();
            }
            $body = json_decode($resp->getContent(), true) ?: [];
            $http = $resp->getStatusCode();
            if ($http < 300) {
                $accepted++;
            }
            $results[] = [
                'id' => (int) $id,
                'http_status' => $http,
                'message' => $body['message'] ?? null,
                'code' => $body['code'] ?? null,
            ];
        }

        return response()->json([
            'message' => "已確認收款 {$accepted} / " . count($results) . ' 筆',
            'accepted' => $accepted,
            'results' => $results,
        ], $accepted === count($results) ? 200 : 207);
    }

    private function unbilledMonthStillOwed(StudentClass $sc, bool $hasPaidInvoice): bool
    {
        return $this->recordGate->unbilledMonthStillOwed($sc, $hasPaidInvoice);
    }

    /**
     * Plain routing lookup — call only outside DB::transaction.
     * A non-locking SELECT inside the write txn would establish the REPEATABLE-READ
     * consistent-read snapshot before this connection waits on the course lock, so a
     * peer confirm that commits while we wait would be invisible to later resolver
     * non-locking reads (invoice/payments) even though locking invoice reads see it.
     */
    private function resolveReportCourseId(int $reportId): int
    {
        $courseId = (int) PaymentReport::query()->whereKey($reportId)->value('StudentClassID');
        if ($courseId <= 0) {
            abort(404);
        }

        return $courseId;
    }

    /** @return list<int> The reported course and positive item courses on its candidate bills. */
    private function paymentCourseLockIds(int $courseId, int $studentId): array
    {
        $course = StudentClass::query()->whereKey($courseId)->where('StudentID', $studentId)->first(['ID', 'StudentID', 'PackageID']);
        $headers = $course ? $this->legacyFlagCourseIds($course) : [$courseId];
        $bills = Invoice::query()->where('StudentID', $studentId)->whereIn('StudentClassID', $headers)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([$courseId, ...CollectionTarget::invoiceLineCourseIds($bills)]));
    }

    /**
     * Shared course-first confirm/void lock prefix — must stay aligned with
     * BillingCorrection::applyCountCorrection (course, then payment_reports).
     * $courseId must already be resolved outside the transaction; after both locks,
     * re-check report StudentClassID / presence (status checked by callers).
     *
     * @param list<int> $courseLocks the routing scope computed before the transaction
     * @return array{0: ?StudentClass, 1: PaymentReport, 2: \Illuminate\Database\Eloquent\Collection<int, StudentClass>}
     */
    private function lockCourseThenReport(int $reportId, int $courseId, array $courseLocks): array
    {
        $courses = StudentClass::query()->whereIn('ID', $courseLocks)->orderBy('ID')->lockForUpdate()->get()->keyBy('ID');
        $report = PaymentReport::query()->whereKey($reportId)->lockForUpdate()->first();
        if (!$report instanceof PaymentReport) {
            abort(404);
        }
        if ((int) $report->getAttribute('StudentClassID') !== $courseId) {
            abort(response()->json([
                'message' => '課程歸屬已變更，請重新整理',
                'code' => 'report_course_changed',
            ], 409));
        }

        return [$courses->get($courseId), $report, $courses];
    }

    private function courseMoneyBlockReason(int $studentClassId, int $coursePaid): ?string
    {
        return $this->recordGate->courseMoneyBlockReason($studentClassId, $coursePaid);
    }

    /**
     * F7 S6: a partial course (or an unpaid one with an invoice) cannot take more than the resolver's outstanding,
     * so a second report for the same balance cannot over-collect. Count and date mode alike.
     */
    private function amountExceedsOutstandingResponse(int $studentClassId, float $amount, ?int $quote = null)
    {
        try {
            $row = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$studentClassId])[$studentClassId] ?? null;
        } catch (\Throwable) {
            return $this->duplicateCoursePaymentResponse('unknown');
        }
        // In-app #461: a count course with no bill yet owes its contract Charge; a larger entry would be billed as typed.
        $unbilledCount = ($row['status'] ?? '') === 'unbilled' && StudentClass::query()->whereKey($studentClassId)
            ->where(fn ($q) => $q->whereNull('ScheduleMode')->orWhere('ScheduleMode', '!=', 'date'))
            ->where(fn ($q) => $q->whereNull('PackageID')->orWhere('PackageID', 0))->exists();
        $review = ($row['status'] ?? '') === 'review_required';
        $changed = $quote !== null && (($row['source'] ?? '') === 'invoice' || ($unbilledCount && $quote !== (int) $row['outstanding']));
        if (($review || $changed)
            && ($course = StudentClass::query()->find($studentClassId)) && \App\Services\Billing\LessonPriceChange::hasSplit($course)) {
            return response()->json(['message' => $review ? '分段計價的扣堂紀錄需要核對，沒有登記收款。' : '課程金額已變更，請重新載入核對，沒有登記收款。',
                'code' => $review ? 'lesson_usage_review' : 'lesson_price_changed'], $review ? 422 : 409);
        }
        if (!$row || !(($row['status'] ?? '') === 'partial' || (($row['status'] ?? '') === 'unpaid' && ($row['source'] ?? '') === 'invoice') || $unbilledCount)) {
            return null;
        }
        $outstanding = (int) $row['outstanding'];
        if ($amount <= $outstanding) {
            return null;
        }

        return response()->json([
            'message' => sprintf('金額超過此課程未繳餘額 NT$%d，請重新核對後再登記。', $outstanding),
            'code' => 'amount_exceeds_outstanding',
            'expected_amount' => $outstanding,
        ] + $this->correctablePointer($studentClassId), 422);
    }

    private function lockPackageForCourse(StudentClass $studentClass): ?CoursePackage
    {
        $packageId = (int) ($studentClass->PackageID ?? 0);
        if ($packageId <= 0) {
            return null;
        }

        return CoursePackage::where('id', $packageId)->lockForUpdate()->first();
    }

    /**
     * #3753 / #3892: a CoursePackage is one shared payment obligation only for count-mode members. Monthly ('date')
     * members are billed and settled per member against their own period subtotal.
     *
     * @phpstan-assert-if-true CoursePackage $package
     */
    private function isSharedPackageObligation(?CoursePackage $package, StudentClass $course): bool
    {
        return $package !== null && strtolower((string) ($course->getAttribute('ScheduleMode') ?? 'count')) !== 'date';
    }

    /**
     * The oldest live, still-owing full-price package bill (#4597) of another member, locked. Older per-member bills keep their
     * own amounts, so only a bill for the whole package price is the package's obligation.
     */
    private function pickOpenPackageInvoice(CoursePackage $package, StudentClass $sc): ?Invoice
    {
        $price = $this->packagePrice($package);
        if ($price === null) {
            return null;
        }
        if ((int) $sc->getAttribute('StudentID') !== (int) $package->student_id) {
            return null; // a stale PackageID on another student's course never pays the owner's bill
        }
        $memberIds = StudentClass::where('PackageID', $package->id)->where('StudentID', $package->student_id)
            ->where('ID', '!=', $sc->getKey())->orderBy('ID')->pluck('ID');
        foreach ($memberIds as $memberId) {
            $member = StudentClass::query()->find($memberId);
            $open = $member ? $this->pickOpenInvoice((int) $memberId, $member) : null;
            // #4766: a bill stamped as this package's obligation matches even after the rate changed; older bills match by current price.
            $snapshot = $open ? $open->billing_snapshot : null;
            $stamped = is_array($snapshot) && ($snapshot['source'] ?? null) === 'package_obligation' && (int) ($snapshot['package_id'] ?? 0) === (int) $package->id;
            if ($open && ($stamped || (int) $open->TotalAmount === $price) && (int) $this->invoiceProjection($open, $member)['outstanding_amount'] > 0) {
                return $open;
            }
        }

        return null;
    }

    /** #4597 Codex P2: a payment through one package member may pay a sibling's package bill; its reversal may undo it there. */
    private function ownerPackageSiblingBill(Invoice $invoice, StudentClass $sc): bool
    {
        $packageId = (int) ($sc->getAttribute('PackageID') ?? 0);

        return $packageId > 0
            && CoursePackage::query()->whereKey($packageId)->where('student_id', $sc->getAttribute('StudentID'))->exists()
            && StudentClass::query()->whereKey($invoice->StudentClassID)->where('PackageID', $packageId)
                ->where('StudentID', $sc->getAttribute('StudentID'))->exists();
    }

    /** RFC §R2: a member already has a live bill, so the package obligation is already billed (no second full-price bill). */
    private function packageHasLiveBill(CoursePackage $package): bool
    {
        return Invoice::whereIn('StudentClassID', StudentClass::where('PackageID', $package->id)->where('StudentID', $package->student_id)->pluck('ID'))
            ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->exists();
    }

    /** RFC §R4: round(rate × total_sessions) for a per-session count package; null when it cannot be determined. */
    private function packagePrice(CoursePackage $package): ?int
    {
        return CollectionTarget::packagePrice($package);
    }

    private function invoiceCoveredByPayments(Invoice $invoice, ?StudentClass $sc): bool
    {
        return $this->recordGate->invoiceCoveredByPayments($invoice, $sc, true);
    }

    private function invoiceProjection(Invoice $invoice, ?StudentClass $sc): array
    {
        return $this->recordGate->invoiceProjection($invoice, $sc, true);
    }

    /**
     * Invoice to collect against when the caller named none: the bill the collection list shows (Founder 2026-10-13),
     * i.e. the resolver's collection order (monthly: oldest period first). Every non-void bill is a candidate and its
     * Payment-row projection decides whether it still owes, whatever its stored Status (#3875: stored paid can still
     * owe). None owes → the first not-stored-paid one, so the caller refuses it as covered; never another bill.
     */
    /** Pay-link month: the owing bill submit/confirm will pay (pickOpenInvoice), else the oldest unbilled month (in-app #432). */
    private function linkBillingPeriod(StudentClass $sc): ?string
    {
        if ($sc->getAttribute('ScheduleMode') !== 'date') {
            return null;
        }
        $open = (string) ($this->pickOpenInvoice((int) $sc->ID, $sc)->billing_period ?? '');

        return preg_match('/^\d{4}-\d{2}$/', $open) ? $open : $this->monthlyBilling->collectionPeriodFor($sc);
    }

    private function lessonsOutsideContractRefusal(\Illuminate\Database\Eloquent\Model $course): ?JsonResponse
    {
        return $this->recordGate->lessonsOutsideContractRefusal($course);
    }

    private function pickOpenInvoice(int $studentClassId, ?StudentClass $sc): ?Invoice
    {
        return $this->recordGate->pickOpenInvoice($studentClassId, $sc, true);
    }

    /**
     * A monthly course's month that another course's non-void bill already carries an item for (a shared bill is headed by one
     * course): collecting it again through this course would bill the same lessons twice. Refuses with 422 period_on_shared_bill.
     *
     * @param array<string, mixed> $data
     */
    private function sharedBillRefusal(StudentClass $course, array $data): ?JsonResponse
    {
        return CollectionTarget::sharedBillRefusal($course, empty($data['invoice_id']) ? null : (int) $data['invoice_id'], $data['payment_date'] ?? null);
    }

    /**
     * #3864 hotfix P1-a: the amount is capped by the TARGET invoice's own outstanding (Payment-row projection), not the
     * course-wide total — otherwise a payment owed to another bill lands on this one as an overpayment.
     * #3875: a NT$0 bill takes no positive amount (that would overpay it at once), and NT$0 is not a report against a bill
     * that still owes. NT$0 on a NT$0 bill stays allowed (free courses settle at 0).
     */
    private function amountExceedsInvoiceResponse(?Invoice $invoice, ?StudentClass $sc, float $amount)
    {
        if (!$invoice) {
            // Unbilled charge-bearing contract: NT$0 is not a report either (free courses never reach here, #3888 review).
            return $amount <= 0 && ((int) ($sc->Charge ?? 0) > 0 || (float) ($sc->Rate ?? 0) > 0) ? response()->json([ // #3991: a Rate is a fee too
                'message' => '這門課要收費，金額不可為 0；請填實際收到的金額。沒有登記任何款項。',
                'code' => 'zero_amount_with_balance',
            ], 422) : null;
        }
        $projection = $this->invoiceProjection($invoice, $sc);
        $outstanding = (int) $projection['outstanding_amount'];
        // NT$0 on a stored NT$0 bill of a course that charges is an erroneous bill, not a free settlement (#3888 review).
        $erroneousZero = (int) $projection['stored_total_amount'] <= 0 && ((int) ($sc->Charge ?? 0) > 0 || (float) ($sc->Rate ?? 0) > 0);
        if ($amount <= 0 && ($outstanding > 0 || $erroneousZero)) {
            return response()->json([
                'message' => $erroneousZero ? '這張帳單金額是 NT$0，但這門課要收費；請先在學生帳務更正帳單金額。沒有登記任何款項。'
                    : sprintf('這張帳單還欠 NT$%d，金額不可為 0；請填實際收到的金額。沒有登記任何款項。', $outstanding),
                'code' => 'zero_amount_with_balance',
                'expected_amount' => $outstanding,
                'invoice_id' => (int) $invoice->id,
            ], 422);
        }
        // A monthly bill repriced to NT$0 by held sessions is refused by the monthly_amount_stale guard with its own sentence.
        if ($amount <= $outstanding
            || ((int) $projection['total_amount'] <= 0 && $projection['amount_source'] === 'billable_sessions')) {
            return null;
        }

        return response()->json([
            'message' => (int) $projection['total_amount'] <= 0
                ? '這張帳單金額是 NT$0，不能登記收款；請先在學生帳務更正帳單金額。沒有登記任何款項。'
                : sprintf('這張帳單只欠 NT$%d，請改成 %d 以下，或分到其他帳單。', $outstanding, $outstanding),
            'code' => 'amount_exceeds_outstanding',
            'expected_amount' => $outstanding,
            'invoice_id' => (int) $invoice->id,
        ] + $this->correctablePointer((int) $invoice->StudentClassID, $invoice), 422);
    }

    /** @return array{correctable_invoice_id?:int} the bill a director may correct (更正帳單), only where the campus is on */
    private function correctablePointer(int $courseId, ?Invoice $invoice = null): array
    {
        $id = \App\Services\Billing\BillCorrection::correctableInvoiceId($courseId, $invoice);

        return $id === null ? [] : ['correctable_invoice_id' => $id];
    }

    private function invoiceAlreadyCoveredResponse(Invoice $invoice)
    {
        return $this->recordGate->invoiceAlreadyCoveredResponse($invoice);
    }

    private function duplicateCoursePaymentResponse(string $reason, ?\Illuminate\Database\Eloquent\Model $course = null)
    {
        return $this->recordGate->duplicateCoursePaymentResponse($reason, $course);
    }

    /**
     * PUT /api/v1/payment-reports/{id}/reject
     * Director rejects a payment report with a reason.
     */
    public function reject(Request $request, $id)
    {
        $report = PaymentReport::findOrFail($id);
        if ($denied = $this->studentCampusRefusal($request, (int) $report->getAttribute('StudentID'))) {
            return $denied; // #4142
        }

        if ($report->status !== 'pending') {
            return response()->json(['message' => '此回報已處理過'], 422);
        }

        $data = $request->validate([
            'rejection_note' => 'required|string|max:500',
        ]);

        $userId = $request->attributes->get('auth_user_id');

        $report->update([
            'status'         => 'rejected',
            'confirmed_by'   => $userId,
            'confirmed_at'   => Carbon::now(),
            'rejection_note' => $data['rejection_note'],
        ]);

        Log::info('PaymentReport rejected', [
            'report_id' => $report->id,
            'user_id'   => $userId,
            'reason'    => $data['rejection_note'],
        ]);

        return response()->json(['message' => '已退回此回報', 'report_id' => $report->id]);
    }

    /**
     * PUT /api/v1/payment-reports/{id}/void
     * Director voids a confirmed payment report — reverses Payment, Invoice, StudentClass.
     */
    public function void(Request $request, $id)
    {
        $report = PaymentReport::with('student')->findOrFail($id);
        if ($denied = $this->studentCampusRefusal($request, (int) $report->getAttribute('StudentID'))) {
            return $denied; // #4142 review: before the status 422 and validation, which would reveal the report's state
        }

        if ($report->status !== 'confirmed') {
            $msg = $report->status === 'voided'
                ? '此收款已撤銷過'
                : '此回報尚未確認，無法撤銷';
            return response()->json(['message' => $msg], 422);
        }

        // in-app #522: a missing reason is a named refusal the screen can explain (was a bare field error).
        $reasonInput = $request->input('void_reason');
        if (!is_string($reasonInput) || trim($reasonInput) === '') {
            return response()->json(['message' => '請先寫下撤銷原因', 'code' => 'void_reason_required'], 422);
        }
        $data = $request->validate(
            ['void_reason' => 'required|string|max:500'],
            ['void_reason.max' => '撤銷原因請寫在 500 字以內']
        );

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));

        $userId = $request->attributes->get('auth_user_id');
        // Routing id only — outside the write transaction so waiting on the course
        // lock cannot inherit a stale REPEATABLE-READ snapshot from a plain SELECT.
        $courseId = $this->resolveReportCourseId((int) $id);
        $courseLocks = $this->paymentCourseLockIds($courseId, (int) $report->StudentID);

        return DB::transaction(function () use ($id, $courseId, $userId, $data, $role, $campusIds, $courseLocks) {
            // Align with BillingCorrection (StudentClass → payment_reports).
            // A delayed request must not reuse its pre-transaction status.
            [$sc, $report, $lockedCourses] = $this->lockCourseThenReport((int) $id, $courseId, $courseLocks);
            if ($report->getAttribute('status') !== 'confirmed') {
                return response()->json(['message' => '此收款已處理過，請重新整理'], 422);
            }
            $campusId = (int) DB::table('Student')->where('id', $report->getAttribute('StudentID'))->value('CampusID');
            if ($campusId <= 0 || ($role !== 'super_admin' && !in_array($campusId, $campusIds, true))) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $originalAmount = (int) abs((float) $report->getAttribute('reported_amount'));
            $reportStudentId = (int) $report->getAttribute('StudentID');

            // Ownership before any write: course must exist and match the report student.
            // Non-null InvoiceID that cannot be loaded must refuse (do not clear Paid on a missing bill).
            // Legitimate null-InvoiceID legacy path is allowed only when course/report ownership already matches.
            if (!$sc || (int) $sc->StudentID !== $reportStudentId) {
                return $this->voidMismatchRefusal($sc ? 'course_other_student' : 'course_not_found', $report);
            }

            if ((string) $sc->getAttribute('closed_reason') === 'refunded') {
                // #4843: the refund already took money back; reversing the full receipt would take it twice.
                return response()->json(['message' => '這門課已退費，收款不能再撤銷。', 'code' => 'void_course_refunded'], 422);
            }

            $invoiceId = $report->getAttribute('InvoiceID');
            $invoice = null;
            $lineCourses = collect();
            $alreadyReversed = false;
            $autoVoided = false;
            if ($invoiceId === null) {
                // Legacy receipt headers can omit InvoiceID while their cash still backs this course.
                // Do not guess a linkage or let flag-only cancellation bypass an outstanding credit move.
                $headers = Invoice::where('StudentClassID', $sc->ID)->where('StudentID', $reportStudentId)->orderBy('id')->lockForUpdate()->get(['id']);
                foreach ($headers as $header) {
                    $rows = Payment::where('InvoiceID', $header->id)->orderBy('id')->lockForUpdate()->get();
                    if ((int) $rows->filter(fn ($p) => Payment::isCreditMovement($p))->sum('Amount') < 0) {
                        return $this->voidTransferredCreditRefusal();
                    }
                }
            }
            // Strict non-null: InvoiceID=0 must not take the legacy null path (truthy check would).
            if ($invoiceId !== null) {
                $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
                if (!$invoice
                    || ((int) $invoice->StudentClassID !== (int) $sc->ID && !$this->ownerPackageSiblingBill($invoice, $sc))
                    || (int) $invoice->StudentID !== $reportStudentId) {
                    return $this->voidMismatchRefusal($invoice ? 'invoice_other_owner' : 'invoice_not_found', $report);
                }
                $lineCourses = CollectionTarget::lockInvoiceLineCourses($invoice, $lockedCourses, $courseLocks);
                $payments = $invoice->payments()->lockForUpdate()->get();
                // Current locked rows, as Invoice::netPaidSql; never a pre-wait snapshot.
                $net = $payments->sum(fn ($p) => (int) $p->Amount > 0 && (string) $p->Method !== 'void' ? (int) $p->Amount : -abs((int) $p->Amount));
                if ((string) $invoice->Status === 'void' && \App\Services\Billing\BillCorrection::isCorrected((int) $invoice->id)) {
                    // 更正帳單 moved this bill's money to a newer bill: take it back from there (RFC_MONTHLY_BILL_LIFECYCLE §3.6.1).
                    if ($refusal = app(\App\Services\Billing\BillCorrection::class)->reverseReceipt($invoice, (int) $report->getKey(), $originalAmount, $data['void_reason'])) {
                        return response()->json($refusal['body'], $refusal['status']);
                    }
                    $alreadyReversed = true;
                } elseif ((string) $invoice->Status === 'void') {
                    // In-app #436: 更正並作廢 voided the bill and reversed all of its money but left this receipt
                    // confirmed. Undo the receipt alone; a second reversal would take the money back twice.
                    // A void bill that still holds money stays refused (Invoice::netPaidSql rule).
                    if ($net > 0) {
                        return $this->voidMismatchRefusal('invoice_void_holds_money', $report);
                    }
                    $alreadyReversed = true;
                } else {
                    // In-app #521: every reversal points at the entry it reverses (payment_report_id), so the check is exact.
                    // Both reads are of the locked rows above. A reversal already linked to this report: skip (idempotent).
                    $reportId = (int) $report->getKey();
                    $alreadyReversed = $payments->contains(fn ($p) => Payment::reversesReport($p, $reportId));
                    // A legacy unlinked void row (negative or void, no report, not a transfer_out/refund) cannot be matched to its
                    // receipt: a second reversal might cancel another receipt's money. Refuse until the repair links it.
                    $legacyUnlinked = $payments->contains(fn ($p) => Payment::isUnlinkedLegacyReversal($p));
                    if (!$alreadyReversed && $legacyUnlinked) {
                        return response()->json([
                            'message' => '這張帳單有舊的沖銷紀錄還沒對帳，請先找系統管理員處理',
                            'code' => 'legacy_reversal_unreconciled',
                        ], 409);
                    }
                }
                $transferNet = (int) $payments->filter(fn ($p) => Payment::isCreditMovement($p))->sum('Amount');
                if (!$alreadyReversed && $transferNet < 0 && $originalAmount > $net) {
                    return $this->voidTransferredCreditRefusal();
                }
            }

            if ($invoice && !$alreadyReversed) {
                Payment::create([
                    'InvoiceID'         => $invoice->id,
                    'Amount'            => -$originalAmount,
                    'PaidAt'            => Carbon::today()->toDateString(),
                    'Method'            => 'void',
                    'Note'              => $data['void_reason'],
                    'payment_report_id' => $report->getAttribute('id'),
                ]);

                $newPaid = max(0, (int) $invoice->PaidAmount - $originalAmount);
                $invoiceStatus = Invoice::statusAfterReversal($newPaid, (int) $invoice->TotalAmount);
                $invoice->update([
                    'PaidAmount' => $newPaid,
                    'Status'     => $invoiceStatus,
                ]);
                // In-app #531 / #5160: the only receipt of a bill this confirmation auto-issued is gone, so the bill goes with it.
                $autoVoided = $this->voidAutoIssuedFirstBill($invoice, $report, $payments, $sc, $userId);
            }
            // #4597: money taken back from a count package's bill reopens the package (its mark and every owner member's).
            $package = $invoice && !$alreadyReversed && (string) $invoice->Status !== 'paid' ? $this->lockPackageForCourse($sc) : null;
            // F7 S7: recompute from the resolver; no invoice or no longer paid (partial or unpaid) clears the flag.
            // A reversed void bill (#436) clears it too unless a live bill backs the settlement: with no live bill the
            // resolver would read the stale flag itself as paid.
            // $sc already required above (missing/mismatched course returns void_invoice_mismatch).
            // An auto-voided bill no longer backs the course, but another live bill may: then the resolver decides, as below.
            $ledgerBacked = $invoice
                ? ((!$autoVoided && !$alreadyReversed) || Invoice::courseHasLiveBill($courseId))
                : Invoice::standaloneCountLineBills([$courseId])->exists();
            $scPaid = CollectionTarget::unsettle($sc, $package, $ledgerBacked); // shared with the receipt move (#5113)
            if ($invoice) {
                CollectionTarget::syncInvoiceLineCourses($invoice, $lineCourses, true);
            }

            $report->update([
                'status'      => 'voided',
                'voided_by'   => $userId,
                'voided_at'   => Carbon::now(),
                'void_reason' => $data['void_reason'],
            ]);

            Log::info('[PaymentVoid]', [
                'report_id'        => $report->getAttribute('id'),
                'payment_id'       => $report->getAttribute('payment_id'),
                'user_id'          => $userId,
                'void_reason'      => $data['void_reason'],
                'student_class_id' => $report->getAttribute('StudentClassID'),
                'amount'           => $originalAmount,
            ]);

            return response()->json([
                'message'            => '已撤銷收款',
                'report_id'          => $report->getAttribute('id'),
                'invoice_status'     => $invoice->Status ?? null,
                'student_class_paid' => $scPaid,
            ]);
        });
    }

    private function voidTransferredCreditRefusal()
    {
        return response()->json(['message' => '這筆收款的部分額度已轉用，請先還原轉用後再撤銷原收款。', 'code' => 'void_transferred_credit'], 409);
    }

    private function isStandaloneCountCourse(StudentClass $sc): bool
    {
        return (string) $sc->getAttribute('ScheduleMode') !== 'date' && (int) ($sc->getAttribute('PackageID') ?? 0) <= 0;
    }

    public const FIRST_BILL_SOURCE = 'contract_charge_first_bill';

    /**
     * In-app #531 / #5160 (Founder 2026-11-11). For a standalone count course whose resolver verdict is `unbilled`, the first bill is
     * the contract Charge (the resolver's payable_total, the same authority amountExceedsOutstandingResponse uses). Any other verdict
     * (free, review_required, paid, partial...) returns null and keeps the existing behaviour. The snapshot is the marker the void path reads.
     *
     * @return array{0: int, 1: array<string, mixed>}|JsonResponse|null
     */
    private function contractChargeFirstBill(StudentClass $sc, int $enteredAmount, int $reportId): array|JsonResponse|null
    {
        try {
            $courseId = (int) $sc->getKey();
            $row = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$courseId])[$courseId] ?? null;
        } catch (\Throwable) {
            return $this->duplicateCoursePaymentResponse('unknown'); // fail closed, like the over-entry guard
        }
        $charge = (int) ($row['payable_total'] ?? 0);
        if (($row['status'] ?? '') !== 'unbilled' || $charge <= 0) {
            return null;
        }
        if ($enteredAmount > $charge) {
            return response()->json([
                'message' => sprintf('金額超過此課程未繳餘額 NT$%d，請重新核對後再登記。', $charge),
                'code' => 'amount_exceeds_outstanding',
                'expected_amount' => $charge,
            ], 422);
        }

        return [$charge, ['version' => 1, 'source' => self::FIRST_BILL_SOURCE, 'payment_report_id' => $reportId, 'contract_charge' => $charge]];
    }

    /**
     * Voids $invoice when, and only when, it is the bill that $report's confirmation auto-issued at the contract Charge and
     * $report's receipt was its only money row: marker names this report, total still the stamped Charge, no items, no
     * correction link, and the locked payments before this reversal are exactly the one original receipt. Called inside void()'s
     * transaction (course, report, invoice locked in the existing order), after the reversal row exists.
     *
     * @param \Illuminate\Support\Collection<int, Payment> $paymentsBeforeReversal
     */
    private function voidAutoIssuedFirstBill(Invoice $invoice, PaymentReport $report, $paymentsBeforeReversal, StudentClass $sc, mixed $userId): bool
    {
        return FirstBillAutoVoid::apply($invoice, (int) $report->getKey(), $report->getAttribute('payment_id') === null ? null : (int) $report->getAttribute('payment_id'),
            collect($paymentsBeforeReversal), (int) $sc->getKey(), $userId);
    }

    /**
     * in-app #522: the void guard's refusals keep one code (void_invoice_mismatch) but say which shape it is.
     * Only the wording and the `reason` field are new; when a void is refused is unchanged.
     */
    private function voidMismatchRefusal(string $reason, ?PaymentReport $report = null): \Illuminate\Http\JsonResponse
    {
        // Receipt self-correction PR 1 (#5113): count refusals by shape and age. Log only, IDs only; no behaviour change.
        try {
            $createdAt = $report?->getAttribute('created_at');
            $ageDays = null;
            try {
                $ageDays = $createdAt ? (int) Carbon::parse($createdAt)->diffInDays(Carbon::now()) : null;
            } catch (\Throwable) {
                $ageDays = null;
            }
            Log::warning('[ReceiptMismatch]', [
                'reason'      => $reason,
                'report_id'   => $report ? (int) $report->getKey() : null,
                'student_id'  => $report ? (int) $report->getAttribute('StudentID') : null,
                'invoice_id'  => $report && $report->getAttribute('InvoiceID') !== null ? (int) $report->getAttribute('InvoiceID') : null,
                'age_days'    => $ageDays,
            ]);
        } catch (\Throwable) {
            // Telemetry must never change the refusal the caller gets.
        }

        $messages = [
            'course_other_student' => '這張收據記在別位學生的課程上，這裡不能撤銷。請聯絡總部對帳，確認收據該歸誰。',
            'course_not_found' => '這張收據對應的課程已經找不到，這裡不能撤銷。請聯絡總部對帳，確認收據該歸哪門課。',
            'invoice_not_found' => '這張收據綁的帳單已經找不到，這裡不能撤銷。請聯絡總部對帳，確認收據該歸哪張帳單。',
            'invoice_other_owner' => '這張收據綁在別位學生或別門課的帳單上（例如兄弟姊妹合開的帳單），這裡不能撤銷。請聯絡總部對帳，確認收據該歸哪張帳單。',
            'invoice_void_holds_money' => '這張收據的原帳單已作廢，但帳單上還有收款沒沖回，這裡不能撤銷。請聯絡總部對帳後再處理。',
        ];

        return response()->json([
            'message' => $messages[$reason] ?? $messages['invoice_not_found'],
            'code' => 'void_invoice_mismatch',
            'reason' => $reason,
        ], 422);
    }

    /**
     * GET /api/v1/payment-reports/{id}/receipt
     * Returns receipt data for Canvas rendering.
     */
    public function receipt(Request $request, $id)
    {
        return $this->receiptResponse($request, $id, null);
    }

    public function sendReceiptToParents(Request $request, $id): JsonResponse
    {
        $data = $request->validate(['snapshot' => ['required', 'string', 'size:64']]);
        if (!$request->isJson() || array_diff(array_keys($request->all()), ['snapshot'])) {
            return response()->json(['message' => '請直接從收據預覽確認傳送。'], 422);
        }

        return $this->receiptResponse($request, $id, $data['snapshot']);
    }

    // Preview and delivery use the same campus check, payment and calendar projection.
    private function receiptResponse(Request $request, $id, ?string $confirmedSnapshot): JsonResponse
    {
        return app(PaymentReceiptDelivery::class)->respond(fn () => $this->receiptData($request, $id), $confirmedSnapshot);
    }

    /** The callback is rerun between sends. Never reuse the first recipient's cached relations. */
    private function receiptData(Request $request, $id): JsonResponse|array
    {
        $report = PaymentReport::with(['student', 'studentClass.subjectRecord', 'confirmedByUser', 'invoice', 'payment'])
            ->findOrFail($id);

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        $studentCampusId = (int) ($report->student?->CampusID ?? 0);
        if ($role !== 'super_admin' && ($studentCampusId <= 0 || !in_array($studentCampusId, $campusIds, true))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        // #3942 Older confirmations may name the bill only through their payment.
        if ($report->InvoiceID === null && $report->payment) {
            $report->setRelation('invoice', Invoice::find((int) $report->payment->InvoiceID));
        }
        if (($report->studentClass && (int) $report->studentClass->StudentID !== (int) $report->StudentID)
            || ($report->invoice && (int) $report->invoice->StudentID !== (int) $report->StudentID)
            || ($report->payment && (int) $report->payment->InvoiceID !== (int) $report->invoice?->id)) {
            return response()->json(['message' => '收據、課程與帳單的歸屬不一致，請先核對。'], 403);
        }
        if ($report->status !== 'confirmed') {
            return response()->json(['message' => '尚未核帳確認，無法產生收據'], 422);
        }

        $sc = $report->studentClass;
        if ($sc && ($originalQuantity = SubjectCreditTransfer::originalReceiptQuantity($report, $sc)) !== null) {
            $sc = clone $sc; // Receipt rendering only: never rewrite the current contract or the issued money rows.
            $sc->SessionCount = $originalQuantity;
        }
        $subjectName = $sc?->displaySubjectName() ?? ($sc?->subjectRecord?->Subject_Name ?? '課程');

        $periodStart = null;
        $periodEnd = null;
        $attendedDates = [];
        $invoice = $report->getRelationValue('invoice');
        if (! $invoice instanceof Invoice) {
            $invoice = null;
        }
        $invoiceBillingSnapshot = $invoice ? $invoice->getAttribute('billing_snapshot') : null;
        $billingSnapshot = is_array($invoiceBillingSnapshot)
            ? $invoiceBillingSnapshot
            : null;
        $invoiceBillingPeriod = $invoice ? $invoice->getAttribute('billing_period') : null;
        $snapshotSessionRows = is_array($billingSnapshot['sessions'] ?? null)
            ? $billingSnapshot['sessions']
            : [];
        $subjects = array_values(array_unique(array_filter(array_column($snapshotSessionRows, 'subject'), 'is_string')));
        $receiptSubject = implode('、', array_filter($subjects)) ?: $subjectName;
        $sourceVerified = $invoice && $sc && (int) $invoice->StudentClassID === (int) $sc->ID;
        $sharedCalendar = null;
        $billed = $invoice ? BillingController::collectStudentClassIdsFromInvoice($invoice) : [];
        if ($invoice && $sc && (!$sourceVerified || count($billed) > 1 || in_array($billingSnapshot['source'] ?? null,
            ['package_obligation', PackageMonthBill::SOURCE], true))) {
            $package = $this->receiptPackage($invoice, $sc, $studentCampusId);
            $sourceVerified = $package !== null;
            if ($package && $sc->ScheduleMode === 'date') {
                $covered = ClassSession::whereIn('id', array_column($snapshotSessionRows, 'class_session_id'))
                    ->whereIn('StudentClassID', $billed)->whereHas('studentClass', fn ($q) => $q
                        ->where('StudentID', $sc->StudentID)->where('PackageID', $package->id)->where('ScheduleMode', 'date'))
                    ->pluck('StudentClassID')->all();
                $sourceVerified = count($covered) === count($snapshotSessionRows) && !array_diff($billed, $covered);
            } elseif ($package) {
                $sharedCalendar = app(CountCourseReceiptCalendar::class)->readShared($package, $sc, $billed);
                $sourceVerified = $sharedCalendar !== null;
            }
        }
        // (#554) 收據上課日期：除了已上課（attended）日期外，堂數制再補列「已購但尚未上課」
        // 的預期堂次，補足到已購堂數，讓家長看到的堂數與實付堂數一致。
        // session_dates 保留每堂的日期、起訖時間與預計標記。attended_dates 仍只列已上課日期。
        $sessionDates = [];
        if ($sc && $sc->ScheduleMode !== 'date') {
            $calendar = $sharedCalendar ?? app(CountCourseReceiptCalendar::class)->read($sc, $report);
            $receiptSubject = $calendar['subject'] ?? $subjectName;
            $attendedDates = $calendar['attended_dates']; $sessionDates = $calendar['session_dates'];
            $periodStart = $calendar['period_start']; $periodEnd = $calendar['period_end'];
        } elseif ($sc && $billingSnapshot) {
            $formatSnapshotDate = static function ($date): ?string {
                if (!is_string($date) || !preg_match('~^(\d{4})[-/](\d{2})[-/](\d{2})(?:[T ]|$)~', $date, $parts)
                    || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                    return null;
                }
                return "{$parts[1]}/{$parts[2]}/{$parts[3]}";
            };
            $periodStart = $formatSnapshotDate($billingSnapshot['period_start'] ?? null);
            $periodEnd = $formatSnapshotDate($billingSnapshot['period_end'] ?? null);
            $seen = [];
            foreach ($snapshotSessionRows as $row) {
                $sessionId = (int) ($row['class_session_id'] ?? 0);
                if (($sessionId > 0 && isset($seen[$sessionId]))
                    || (isset($row['status']) && !in_array($row['status'], ClassSession::HELD_STATUSES, true))
                    || !empty($row['expected'])) {
                    $sourceVerified = false;
                }
                $seen[$sessionId] = true;
            }
            $actual = count($snapshotSessionRows);
            if ((int) ($billingSnapshot['period_sessions'] ?? $actual) !== $actual) $sourceVerified = false;
            // Multi-subject snapshots restart numbering for each subject. Keep each original time and
            // subject while ordering and numbering the receipt once, across the entire paid period.
            $sessionDates = collect($snapshotSessionRows)
                ->map(fn ($session) => [
                    'date' => $formatSnapshotDate($session['date'] ?? null) ?? '日期未記錄',
                    'start_time' => $session['start_time'] ?? null,
                    'end_time' => $session['end_time'] ?? null,
                    'subject' => $session['subject'] ?? $subjectName,
                    'expected' => false,
                ])
                ->when(count($subjects) > 1, fn ($rows) => $rows->sortBy([['date'], ['start_time']]))
                ->values()
                ->map(fn ($session, $index) => $session + ['lesson' => $index + 1])
                ->all();
            $attendedDates = array_values(array_map(
                fn (array $session) => $session['date'],
                $sessionDates
            ));
        } elseif ($sc) {
            $reportedDate = Carbon::make($report->payment_date);
            // No snapshot: the bill's service period (#3888), slip precedence: this course's items, a single item, else billing_period.
            [$itemStart, $itemEnd] = $invoice && $reportedDate ? $this->monthlyBilling->serviceRangeForCourse($invoice, (int) $sc->ID) : [null, null];
            $invoiceBillingPeriod = $invoice ? $this->monthlyBilling->invoiceSlipBillingPeriod($invoice, null) : null;
            $anchor = $invoiceBillingPeriod ? Carbon::createFromFormat('!Y-m', $invoiceBillingPeriod) : $reportedDate;
            if (!$invoiceBillingPeriod && (!$itemStart || !$itemEnd)) $sourceVerified = false;
            [$from, $to] = $itemStart !== null && $itemEnd !== null ? [Carbon::parse($itemStart), Carbon::parse($itemEnd)]
                : [$anchor?->copy()->startOfMonth(), $anchor?->copy()->endOfMonth()];
            $periodStart = $from?->format('Y/m/d');
            $periodEnd = $to?->format('Y/m/d');

            $sessionQuery = ClassSession::where('StudentClassID', $sc->ID)
                ->whereIn('Status', ClassSession::HELD_STATUSES);

            if ($reportedDate !== null) {
                $sessionQuery->whereDate('SessionDate', '>=', $from->toDateString())->whereDate('SessionDate', '<=', $to->toDateString());
            }

            if ($sc->StartDate) {
                $sessionQuery->whereDate('SessionDate', '>=', Carbon::parse($sc->StartDate)->toDateString());
            }
            if ($sc->EndDate) {
                $sessionQuery->whereDate('SessionDate', '<=', Carbon::parse($sc->EndDate)->toDateString());
            }

            $sessionDates = CountCourseReceiptCalendar::sessionRows($sessionQuery);
            $attendedDates = array_column($sessionDates, 'date');
        }

        $campusName = '';
        if ($report->student) {
            $campus = \App\Models\Campus::find($report->student->CampusID);
            $campusName = $campus->name ?? '';
        }

        $sessionMeta = ['first_live' => null, 'first_any' => null];
        if ($sc) {
            $sessionMetaRow = \App\Models\ClassSession::query()
                ->selectRaw("MIN(CASE WHEN Status <> 'cancelled' THEN SessionDate END) as first_live, MIN(SessionDate) as first_any")
                ->where('StudentClassID', $sc->ID)
                ->first();
            $sessionMeta = [
                'first_live' => $sessionMetaRow?->getAttribute('first_live') ? substr((string) $sessionMetaRow->getAttribute('first_live'), 0, 10) : null,
                'first_any' => $sessionMetaRow?->getAttribute('first_any') ? substr((string) $sessionMetaRow->getAttribute('first_any'), 0, 10) : null,
            ];
        }
        $course = $sc instanceof StudentClass ? $sc : null;
        // #6612: a shared plan's course is finished when the plan is used up, not when its own column says so.
        $planBalance = $course !== null && (int) $course->PackageID > 0 ? (app(LessonBalance::class)->forCourses([(int) $course->ID])[(int) $course->ID] ?? null) : null;
        $life = AccountingCourseClarity::lifecycle($course, null, $planBalance);
        $first = AccountingCourseClarity::firstSession($sessionMeta, $course, $planBalance);
        $classType = $course !== null ? (string) $course->getAttribute('ClassType') : '';
        $amount = (float) $report->reported_amount;

        $receipt = [
            'receipt_no'       => 'R-' . str_pad((string) $report->id, 6, '0', STR_PAD_LEFT),
            'student_name'     => $report->student?->name ?? $report->reported_by_name,
            'campus_name'      => $campusName,
            'subject'          => $receiptSubject,
            'session_count'    => $sharedCalendar['session_count'] ?? $sc?->SessionCount,
            'period_sessions'  => $billingSnapshot['period_sessions'] ?? ($sc?->ScheduleMode === 'date' ? count($sessionDates) : null),
            'billing_period'   => $billingSnapshot['billing_period'] ?? $invoiceBillingPeriod,
            'period_start'     => $periodStart,
            'period_end'       => $periodEnd,
            'attended_dates'   => $attendedDates,
            'session_dates'    => $sessionDates,
            'payment_date'     => $report->payment_date->format('Y/m/d'),
            'payment_method'   => $report->payment_method,
            'note'             => $report instanceof PaymentReport ? $report->displayNote() : '',
            'amount'           => $amount,
            'confirmed_at'     => $report->confirmed_at?->format('Y/m/d'),
            'confirmed_by'     => $report->confirmedByUser?->Name ?? '系統',
            'class_type'       => $classType,
            'class_type_label' => AccountingCourseClarity::classTypeLabel($classType),
            'schedule_mode'    => $sc?->ScheduleMode,
            'course_lifecycle' => $life['code'],
            'course_lifecycle_label' => $life['label'],
            'first_session_date' => $first['date'],
            'first_session_display' => $first['display'],
            'first_session_source' => $first['source'],
            'first_session_note' => $first['note'],
            'is_backfilled'    => !empty($report->backfill_note),
            'backfill_note'    => $report->backfill_note,
            // #934: course's billing mode (count/date) changed since this receipt
            // was issued — the amount/period shown may no longer reflect the
            // current contract. Display-only flag; no ledger figure is touched.
            'billing_mode_changed' => (bool) $invoice?->billingModeChangedSinceIssue(),
        ];

        return [$report, $receipt, $studentCampusId, (string) ($campus->messaging_channel_token ?? ''),
            (int) ($request->attributes->get('auth_user')->id ?? 0), $sourceVerified];
    }

    private function receiptPackage(Invoice $invoice, StudentClass $sc, int $campusId): ?CoursePackage
    {
        // #4597 Prove the current owner and anchor even when the payment came through the anchor itself.
        if (!$this->ownerPackageSiblingBill($invoice, $sc)) return null;
        $package = $sc->coursePackage;
        if (!$package || (int) $package->campus_id !== $campusId) return null;
        if ($sc->ScheduleMode === 'date') {
            return PackageMonthBill::isOf($invoice, (int) $package->id)
                && (int) $invoice->StudentClassID === (int) $sc->ID ? $package : null;
        }
        if ($package->billing_mode !== CoursePackage::BILLING_MODE_SESSION || PackageMonthBill::isOf($invoice)) return null;
        $stamp = $invoice->billing_snapshot;
        if (is_array($stamp) && ($stamp['source'] ?? null) === 'package_obligation') {
            return (int) ($stamp['package_id'] ?? 0) === (int) $sc->PackageID ? $package : null;
        }

        // Legacy collections via a sibling are package payments only at the entire package price.
        return (int) $invoice->TotalAmount === $this->packagePrice($package) ? $package : null;
    }

    private function tutoringPaymentBlocked($course, bool $explicitFreeGift = false)
    {
        return CollectionTarget::tutoringRefusal($course, $explicitFreeGift);
    }
}
