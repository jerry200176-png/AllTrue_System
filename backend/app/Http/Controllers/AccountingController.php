<?php

namespace App\Http\Controllers;

use App\Models\BillingNote;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Billing\ContractMoneyState;
use App\Services\BillingPayableResolver;
use App\Services\InvoiceAmountReconciliationService;
use App\Services\LessonBalance;
use App\Services\MonthlyBillingService;
use App\Services\MonthlyRenewalPeriodService;
use App\Support\AccountingCourseClarity;
use App\Support\Utf8mb3SearchSanitizer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AccountingController extends Controller
{
    public function __construct(private InvoiceAmountReconciliationService $invoiceAmounts)
    {
    }

    public function payments(Request $request)
    {
        return $this->paymentResponse($request, false);
    }

    public function paymentsExport(Request $request)
    {
        return $this->paymentResponse($request, true);
    }

    /**
     * Plan B step 1: read-only proposal of monthly contracts needing next-period billing.
     * Price/period come from MonthlyRenewalPeriodService, the same code renewMonthly uses.
     * Contracts that already have the proposed renewal are excluded, not listed.
     */
    public function monthlyDrafts(Request $request)
    {
        $request->validate(['month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $monthStart = Carbon::createFromFormat('!Y-m', (string) $request->input('month', now('Asia/Taipei')->format('Y-m')), 'Asia/Taipei');
        $end = $monthStart->copy()->endOfMonth()->toDateString();

        $query = StudentClass::with(['student', 'subjectRecord'])
            ->where('Stop', 0)
            ->where('ScheduleMode', 'date')
            ->where(fn ($q) => $q->whereNull('PackageID')->orWhere('PackageID', 0))
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) NOT IN ('tutoring', 'trial')")
            ->whereNotNull('EndDate')
            ->whereDate('EndDate', '<', $end);
        if (($guard = $this->applyStudentClassCampusGuard($request, $query)) !== null) {
            return $guard;
        }

        $svc = app(MonthlyRenewalPeriodService::class);
        $rows = [];
        $totals = ['ready' => 0, 'blocked' => 0, 'lapsed_no_lessons' => 0];
        foreach ($query->orderBy('ID')->get() as $course) {
            $review = $svc->inspect($course, $end);
            if ($svc->findDuplicate($course, $review['start_date'], $end) !== null) {
                continue;
            }
            $preview = $svc->previewPeriod($course, $review['start_date'], $end);
            // #3991: renewing an unpriced term opens no bill, so it is not offered as 「確認開立」.
            $blocker = $review['blockers'][0] ?? ((int) $preview['charge'] <= 0 ? ['code' => 'renewal_unpriced', 'message' => '新一期沒有費用：請先設定月費；免費課程請續約後在登記收款勾選「免費／贈送」。'] : null);
            $oldEnd = Carbon::parse($course->getAttribute('EndDate'))->toDateString();
            $status = $blocker ? 'blocked' : ($oldEnd < $monthStart->toDateString() ? 'lapsed_no_lessons' : 'ready');
            $totals[$status]++;
            $rows[] = [
                'student_class_id' => (int) $course->getKey(),
                'student_id' => (int) $course->getAttribute('StudentID'),
                'student_name' => $course->student?->getAttribute('name'),
                'subject' => $course->subjectRecord?->getAttribute('Subject_Name'),
                'teacher_id' => (int) $course->getAttribute('TeacherID'),
                'current_end_date' => $oldEnd,
                'proposed_start_date' => $review['start_date'],
                'proposed_end_date' => $end,
                'period_sessions' => $preview['sessions'],
                'amount' => $preview['charge'],
                'due_date' => $review['due_date'],
                'status' => $status,
                'blocker_code' => $blocker['code'] ?? null,
                'blocker_message' => $blocker['message'] ?? null,
            ];
        }

        return response()->json(['month' => $monthStart->format('Y-m'), 'data' => $rows, 'totals' => $totals]);
    }

    public function settledCourses(Request $request)
    {
        // F7 S3a: stopped contracts are listed by what the resolver says they owe (or that the
        // payment period cannot be attributed), not by a closed_reason allowlist.
        $applyFilters = function ($query) use ($request) {
            $guard = $this->applyStudentClassCampusGuard($request, $query);
            if ($guard !== null) {
                return $guard;
            }
            if ($request->filled('course_id')) {
                $query->where('ID', (int) $request->input('course_id'));
            }
            if ($request->filled('student')) {
                $student = trim((string) $request->input('student'));
                $query->whereHas('student', function ($q) use ($student) {
                    Utf8mb3SearchSanitizer::applyLike($q, 'name', $student);
                });
            }
            if ($request->filled('subject')) {
                $subject = trim((string) $request->input('subject'));
                $query->whereHas('subjectRecord', fn ($q) => $q->where('Subject_Name', 'like', "%{$subject}%"));
            }

            return null;
        };

        $stopped = StudentClass::query()
            ->where('Stop', 1)
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring'])
            ->where(fn ($q) => $q->whereNull('closed_reason')->orWhere('closed_reason', '!=', 'waived'));
        if (($guard = $applyFilters($stopped)) !== null) {
            return $guard;
        }
        // Same scope, filters and ordering as the final query, capped at its 500-row limit, so the resolver
        // never sees more than 500 stopped contracts. ponytail: if more than 500 stopped contracts match, owing ones
        // past the cap are not listed until filters narrow; chunk/paginate the resolver if that ever bites.
        $stoppedCourses = $stopped->orderByDesc('PayDate')->orderByDesc('ID')->limit(500)->get();
        $stoppedStatuses = app(BillingPayableResolver::class)
            ->courseStatusesByStudentClassIds($stoppedCourses->pluck('ID')->all(), $stoppedCourses);
        $listedStopped = [];
        // In-app #440 (Founder 2026-10-29): a plain pause that never started is not owed while paused (StudentClass::unstartedPauseIds).
        $unstartedPauses = StudentClass::unstartedPauseIds($stoppedCourses->pluck('ID')->all());
        foreach ($stoppedCourses as $course) {
            $status = $stoppedStatuses[(int) $course->getAttribute('ID')] ?? null;
            if ($status !== null && !isset($unstartedPauses[(int) $course->getAttribute('ID')]) && $this->stoppedCourseVisibleState($course, $status) !== null) {
                $listedStopped[] = (int) $course->getAttribute('ID');
            }
        }

        $query = StudentClass::with(['student', 'subjectRecord'])
            ->where(function ($q) use ($listedStopped) {
                $q->where('Paid', 1)
                    ->orWhereHas('invoices', fn ($invoice) => $invoice->where('Status', 'paid'))
                    ->orWhere('closed_reason', 'waived') // 歷史 · 確認不收
                    ->orWhereIn('ID', $listedStopped);
            });
        if (($guard = $applyFilters($query)) !== null) {
            return $guard;
        }

        $courses = $query
            ->orderByDesc('PayDate')
            ->orderByDesc('ID')
            ->limit(500)
            ->get();
        $courseIds = $courses->pluck('ID')->map(fn ($id) => (int) $id)->values()->all();
        $invoiceMap = Invoice::with([
                'studentClass',
                'items',
                'payments' => fn ($q) => $q->select(['id', 'InvoiceID', 'Amount', 'PaidAt', 'Method']),
            ])
            ->whereIn('StudentClassID', $courseIds)
            ->notVoided()
            ->get()
            ->groupBy('StudentClassID');
        $reportMap = PaymentReport::query()
            ->whereIn('StudentClassID', $courseIds)
            ->where('status', 'confirmed')
            ->select(['id', 'StudentClassID', 'payment_date'])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('StudentClassID');

        // The one 舊制無帳單 evidence rule of the course list and alerts (#4114): payment on any bill of the course or of its
        // shared package, so a paid package's other members are not flagged and a flag here always has a ledger action.
        $evidence = app(BillingPayableResolver::class)->validPaymentEvidence(
            $courseIds,
            [],
            $request->attributes->get('auth_role') === 'super_admin' ? null : array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])),
        );

        // #5061 (Sentry PHP-LARAVEL-4S): invoiceTotals() / waivableAmount() price each monthly bill from its period lessons;
        // read every monthly course's lessons once instead of once per bill. Same rows, filtered in memory.
        $this->invoiceAmounts->preloadSessions($courses->filter(fn ($c) => (string) ($c->ScheduleMode ?? '') === 'date')->pluck('ID')->all());
        $rows = $courses->map(function (StudentClass $course) use ($invoiceMap, $reportMap, $stoppedStatuses, $evidence) {
            $invoices = $invoiceMap->get((int) $course->ID, collect());
            $reports = $reportMap->get((int) $course->ID, collect());
            [$invoiceTotal, $appliedTotal, $overpaidTotal, $outstandingTotal] = $this->invoiceTotals($invoices);

            // Same trial exemption as the course list and alerts (#4339): a trial fee recorded by date never gets an invoice.
            $legacyPaid = $invoices->isEmpty() && (int) ($course->Paid ?? 0) === 1 && !$course->isTrialFeeRecordedByDate()
                && !isset($evidence['classes'][(int) $course->ID]);
            $closedReason = (string) ($course->getAttribute('closed_reason') ?? '');
            $status = $stoppedStatuses[(int) $course->getAttribute('ID')] ?? null;
            $state = $status !== null && (int) $course->getAttribute('Stop') === 1 ? $this->stoppedCourseVisibleState($course, $status) : null;
            // pending_review (#4124): count as pending (amount in totals) and keep payment_review hint.
            $pendingReconciliation = $state === 'pending' || $state === 'pending_review';
            $paymentReview = $state === 'review' || $state === 'pending_review';
            if ($state === 'pending' || $state === 'review' || $state === 'pending_review') {
                $invoiceTotal = (int) $status['payable_total'];
                $appliedTotal = (int) $status['applied'];
                $outstandingTotal = (int) $status['outstanding'];
            }
            $waived = $closedReason === 'waived';
            if ($waived) {
                $outstandingTotal = 0; // 確認不收：不再算欠款（帳單與收款歷史保留）
            }
            $latestReport = $reports->first();
            $lastPaidAt = $course->PayDate ? substr((string) $course->PayDate, 0, 10) : null;
            if (!$lastPaidAt && $latestReport?->payment_date) {
                $lastPaidAt = $latestReport->payment_date->toDateString();
            }

            return [
                'student_class_id' => (int) $course->ID,
                'course_ref' => $this->courseRef((int) $course->ID),
                'student_id' => (int) $course->StudentID,
                'student_name' => (string) ($course->student?->name ?? ''),
                'subject' => $course->displaySubjectName(),
                'schedule_mode' => (string) ($course->ScheduleMode ?? ''),
                'charge' => (int) ($course->Charge ?? 0),
                'paid_amount' => $invoices->isEmpty() ? ((int) ($course->Paid ?? 0) === 1 ? (int) ($course->Charge ?? 0) : 0) : $appliedTotal,
                'invoice_total' => $invoiceTotal,
                'outstanding_amount' => $outstandingTotal,
                'waivable_amount' => $this->waivableAmount($course, $invoices, $status ?? []),
                'overpaid_amount' => $overpaidTotal,
                'invoice_count' => $invoices->count(),
                'receipt_count' => $reports->count(),
                'last_paid_at' => $lastPaidAt,
                'legacy_paid_without_invoice' => $legacyPaid,
                'has_exception' => $overpaidTotal > 0,
                'pending_reconciliation' => $pendingReconciliation,
                'payment_review_required' => $paymentReview,
                'review_reasons' => $paymentReview ? ($status['review_reasons'] ?? []) : [],
                'reconciliation_label' => $state === 'pending_review'
                    ? '課已結束，尚未收款 · 月結帳單與上課堂數不符，請核對'
                    : ($pendingReconciliation
                        ? ($closedReason === '' ? '暫停中，尚未收款' : '課已結束，尚未收款')
                        : ($paymentReview ? '月結帳單與上課堂數不符，請核對' : ($waived ? '歷史 · 確認不收' : ($closedReason === 'refunded' ? '歷史 · 已退費' : null)))),
                'closed_reason' => $course->getAttribute('closed_reason'),
            ];
        })->values();
        $this->invoiceAmounts->forgetPreloadedSessions();

        return response()->json([
            'data' => $rows,
            'summary' => [
                'course_count' => $rows->count(),
                'legacy_count' => $rows->where('legacy_paid_without_invoice', true)->count(),
                'exception_count' => $rows->where('has_exception', true)->count(),
                'pending_reconciliation_count' => $rows->where('pending_reconciliation', true)->count(),
                'payment_review_count' => $rows->where('payment_review_required', true)->count(),
                'pending_reconciliation_total' => (int) $rows->where('pending_reconciliation', true)->sum('outstanding_amount'),
                'paid_total' => (int) $rows->sum('paid_amount'),
                'overpaid_total' => (int) $rows->sum('overpaid_amount'),
            ],
        ]);
    }

    /**
     * Stopped contract: 'pending' (resolver says it still owes), 'review' (payment period unattributable),
     * 'pending_review' (#4124: review_required + issued open bill — pending totals + review hint),
     * 'history' (closed settled_pending/amended but the resolver says paid) or null.
     * waived is history with outstanding 0, never pending.
     *
     * @param array<string, mixed> $status BillingPayableResolver::courseStatusesByStudentClassIds() row
     */
    private function stoppedCourseVisibleState(StudentClass $course, array $status): ?string
    {
        if ((string) ($course->getAttribute('closed_reason') ?? '') === 'waived') {
            return null;
        }
        if ($status['status'] === 'review_required') {
            // #4124: issued open bill under review stays findable as pending (matches tuition) and keeps a review hint.
            // Review without an issued open balance stays review-only on both pages.
            return BillingPayableResolver::isAmountPendingConfirmation($course, $status) ? 'pending_review' : 'review';
        }
        // Settled by Payment rows although the invoice/closure state says otherwise: keep it in history.
        // #4832: so does a course a director marked 已核對 (the resolver verdict, not the stale invoice/Paid flags).
        if ($status['status'] === 'paid' && (!empty($status['review_checked'])
            || in_array((string) $course->getAttribute('closed_reason'), ['settled_pending', 'contract_amended', 'refunded'], true))) {
            return 'history';
        }

        return in_array($status['status'], ['unpaid', 'partial', 'unbilled'], true) && (int) $status['outstanding'] > 0 ? 'pending' : null;
    }

    /** 確認不收會沖銷的金額：所有未繳帳單的應收合計；沒有帳單時用 Charge（未開單的月結用待收金額）。 */
    private function waivableAmount(StudentClass $course, $invoices, ?array $status = null): int
    {
        if ($invoices->isEmpty()) {
            // in-app #635: an unbilled monthly contract owes what 待收 shows (the resolver's amount: held lessons once the
            // month is over), so the write-off records that figure and not the planned Charge.
            // #6071: the same holds for an ended count contract (lessons taught; nothing taught = nothing to write off).
            $status ??= app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([(int) $course->ID], [$course])[(int) $course->ID] ?? [];
            if (in_array($status['status'] ?? null, ['unbilled', 'free'], true)) {
                return (int) $status['outstanding'];
            }

            return (int) ($course->Charge ?? 0);
        }

        return (int) $invoices->filter(fn ($i) => !in_array((string) ($i->Status ?? ''), ['paid', Invoice::STATUS_ESTIMATE], true)) // an estimate bill is no write-off amount
            ->sum(fn ($i) => (int) $this->invoiceAmounts->resolve($i, $i->getRelationValue('studentClass'))['total_amount']);
    }

    /** @return array{0:int,1:int,2:int,3:int} invoice total, applied, overpaid, outstanding */
    private function invoiceTotals($invoices): array
    {
        $invoiceTotal = $appliedTotal = $overpaidTotal = $outstandingTotal = 0;
        foreach ($invoices as $invoice) {
            $projection = $this->invoiceAmounts->resolve($invoice, $invoice->getRelationValue('studentClass'));
            if ($projection['is_estimate']) {
                continue; // not billed yet
            }
            $invoiceTotal += $projection['total_amount'];
            $appliedTotal += $projection['applied_amount'];
            $overpaidTotal += $projection['overpaid_amount'];
            $outstandingTotal += $projection['outstanding_amount'];
        }

        return [$invoiceTotal, $appliedTotal, $overpaidTotal, $outstandingTotal];
    }

    /**
     * 確認不收（director）：結案待對帳且仍有欠款的合約，明確沖銷並留稽核紀錄。
     * 只改 closed_reason 與未結帳單狀態；Paid / Charge / 收款一律不動。
     */
    public function waiveCourse(Request $request, int $id)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:2', 'max:200']]);
        $reason = trim($data['reason']);
        if (mb_strlen($reason) < 2) {
            return response()->json(['message' => '請填寫確認不收的原因（至少 2 字）'], 422);
        }

        return DB::transaction(function () use ($request, $id, $reason) {
            $course = StudentClass::with('student')->whereKey($id)->lockForUpdate()->first();
            if (!$course) {
                return response()->json(['message' => '找不到此課程合約'], 404);
            }
            if ($denied = $this->authorizeCampusForStudent($request, (int) ($course->student->CampusID ?? 0))) {
                return $denied;
            }

            // #5721: the same refusals the 帳務中心 list shows as waive_block (WaiveGate), in the same order.
            if ($refused = (new \App\Services\Billing\WaiveGate())->refusals(collect([$course]), lock: true)[(int) $course->getKey()] ?? null) {
                return response()->json(['message' => $refused], 422);
            }

            $closedReason = (string) ($course->closed_reason ?? '');
            $invoices = Invoice::with(['studentClass', 'items', 'payments'])
                ->where('StudentClassID', $id)
                ->where(fn ($q) => $q->whereNull('Status')->orWhere('Status', '!=', 'void'))->lockForUpdate()->get();
            $toVoid = $invoices->filter(fn ($i) => (string) ($i->Status ?? '') !== 'paid');
            $outstanding = $this->waivableAmount($course, $invoices);
            // The director must confirm the exact amount being written off (the dialog sends what it showed).
            if (!$request->filled('expected_amount') || (int) $request->input('expected_amount') !== $outstanding) {
                return response()->json(['message' => '金額已變動，請重新整理', 'waivable_amount' => $outstanding], 409);
            }
            if ($outstanding <= 0) {
                return response()->json(['message' => '此合約已沒有欠款，不需要確認不收'], 422);
            }

            $openIds = $toVoid->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
            $actorId = (int) $request->attributes->get('auth_user_id');
            $course->setAttribute('closed_reason', 'waived');
            // 保留原結案快照（contract_amended 還原用）於 previous 欄位
            $course->setAttribute('settlement_snapshot', json_encode([
                'kind' => 'waived',
                'before' => ['closed_reason' => $closedReason, 'Paid' => $course->Paid, 'Charge' => $course->Charge, 'invoice_ids' => $openIds],
                'after' => ['closed_reason' => 'waived', 'invoice_status' => 'void'],
                'previous_snapshot' => $course->getOriginal('settlement_snapshot'),
                'outstanding_amount' => $outstanding,
                'reason' => $reason,
                'actor_user_id' => $actorId ?: null,
                'at' => now()->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $course->save();
            if ($openIds !== []) {
                Invoice::query()->whereIn('id', $openIds)->update(['Status' => 'void']);
            }
            $correlationId = (string) Str::uuid();
            SecurityAuditEvent::append('accounting.course_waived', 'success', [
                'correlation_id' => $correlationId,
                'actor_type' => 'user', 'actor_id' => $actorId ?: null,
                'subject_type' => 'student_class', 'subject_id' => $id,
                'campus_id' => (int) ($course->student->CampusID ?? 0) ?: null,
            ], [
                'outstanding_amount' => $outstanding,
                'old_type' => $closedReason, 'new_type' => 'waived',
                'reason_hash' => hash('sha256', $reason),
            ]);
            // append() swallows write failures; a waiver without its audit row must roll back.
            if (!DB::table('security_audit_events')->where('correlation_id', $correlationId)->exists()) {
                throw new \RuntimeException('確認不收稽核紀錄寫入失敗，已取消操作');
            }

            return response()->json(['message' => '已確認不收', 'student_class_id' => $id, 'outstanding_amount' => $outstanding]);
        });
    }

    public function ledger(Request $request)
    {
        $studentClassId = (int) $request->input('student_class_id', 0);
        $reportId = (int) $request->input('report_id', 0);
        // Billing redesign V4: the student list opens a student who has no alert row.
        $studentId = (int) $request->input('student_id', 0);
        if ($studentClassId <= 0 && $reportId <= 0 && $studentId > 0) {
            $studentClassId = (int) StudentClass::query()->where('StudentID', $studentId)->orderByDesc('StartDate')->orderByDesc('ID')->value('ID');
        }

        if ($studentClassId <= 0 && $reportId <= 0) {
            return response()->json(['message' => '請指定課程或收據'], 422);
        }

        $anchorReport = null;
        if ($reportId > 0) {
            $anchorReport = PaymentReport::with(['student', 'studentClass.student'])->find($reportId);
            if (!$anchorReport) {
                return response()->json(['message' => '找不到收據'], 404);
            }
            $studentClassId = $studentClassId > 0 ? $studentClassId : (int) $anchorReport->StudentClassID;
        }

        $anchorClass = $studentClassId > 0
            ? StudentClass::with(['student', 'subjectRecord'])->where('ID', $studentClassId)->first()
            : null;
        if (!$anchorClass && $anchorReport?->studentClass) {
            $anchorClass = $anchorReport->studentClass;
        }
        if (!$anchorClass) {
            return response()->json(['message' => '找不到課程'], 404);
        }

        $student = $anchorClass->student ?: Student::find($anchorClass->StudentID);
        if (!$student) {
            return response()->json(['message' => '找不到學生'], 404);
        }

        $guard = $this->authorizeCampusForStudent($request, (int) $student->CampusID);
        if ($guard !== null) {
            return $guard;
        }

        $classes = StudentClass::with(['student', 'subjectRecord', 'coursePackage'])
            ->where('StudentID', $student->id)
            ->orderByDesc('StartDate')
            ->orderByDesc('ID')
            ->get();
        $classIds = $classes->pluck('ID')->map(fn ($id) => (int) $id)->values()->all();
        $subjectNames = $this->subjectNameLookup($classes);
        $this->invoiceAmounts->preloadSessions($classIds);
        $firstSessionDates = ClassSession::query()
            ->whereIn('StudentClassID', $classIds)
            ->select('StudentClassID')
            ->selectRaw('MIN(SessionDate) AS first_session_date')
            ->groupBy('StudentClassID')
            ->pluck('first_session_date', 'StudentClassID');

        $invoices = Invoice::with(['studentClass', 'items', 'payments' => function ($query) {
                $query->select(['id', 'InvoiceID', 'Amount', 'PaidAt', 'Method', 'Note', 'payment_report_id', 'receipt_url'])
                    ->orderBy('PaidAt')
                    ->orderBy('id');
            }])
            ->where(function ($query) use ($classIds, $student) {
                $query->whereIn('StudentClassID', $classIds)
                    // BillingController::index/slipData already authorize old bills through Invoice.StudentID.
                    // Recover only this student's non-void bills whose source truly no longer exists.
                    ->orWhere(fn ($old) => $old->where('Invoice.StudentID', (int) $student->id)
                        ->where('Invoice.StudentClassID', '>', 0)->notVoided()
                        ->whereDoesntHave('studentClass')
                        ->whereDoesntHave('items.studentClass', fn ($course) => $course->where('StudentID', '!=', (int) $student->id)));
            })
            ->orderByRaw("COALESCE(billing_period, DATE_FORMAT(IssueDate, '%Y-%m')) DESC")
            ->orderByDesc('id')
            ->get();

        $reports = PaymentReport::with(['confirmedByUser', 'payment'])
            ->where('StudentID', $student->id)
            ->whereIn('status', ['pending', 'confirmed', 'voided', 'rejected'])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get();

        $restatedPaymentIds = \App\Services\Billing\PaymentReversalRestatement::recordedDispositionIds($invoices->flatMap(fn ($i) => $i->payments));
        $reportsByPaymentId = $reports->whereNotNull('payment_id')->keyBy('payment_id');
        $reportsById = $reports->keyBy('id');
        $reportsByInvoiceId = $reports->whereNotNull('InvoiceID')->groupBy('InvoiceID');
        $anomalies = [];

        // 更正帳單: the key is only present on rows of a campus where it is on (absent = no button).
        $correctCampusOn = \App\Services\Billing\BillCorrection::campusOn((int) $student->CampusID);
        // In-app #425: 金額待確認 only applies to a stopped contract (BillingPayableResolver::isAmountPendingConfirmation),
        // so the resolver runs for stopped courses only; none stopped = no extra query. Also read for a month still open (#680).
        $stoppedClasses = $classes->filter(fn (StudentClass $c) => (int) ($c->getAttribute('Stop') ?? 0) === 1)->values();
        $stoppedVerdicts = $stoppedClasses->isEmpty() ? [] : app(BillingPayableResolver::class)
            ->courseStatusesByStudentClassIds($stoppedClasses->pluck('ID')->map(fn ($id) => (int) $id)->all(), $stoppedClasses);
        $resolver = app(BillingPayableResolver::class);
        $invoiceRows = $invoices->map(function (Invoice $invoice) use ($correctCampusOn, $restatedPaymentIds, $reportsByPaymentId, $reportsById, $reportsByInvoiceId, $firstSessionDates, $subjectNames, &$anomalies, $resolver, $stoppedVerdicts) {
            $invoiceStudentClassId = (int) $invoice->getAttribute('StudentClassID');
            $invoiceStudentClass = $invoice->getRelationValue('studentClass');
            $historical = $invoiceStudentClass === null;
            $payments = $invoice->payments;
            $projection = $this->invoiceAmounts->resolve($invoice, $invoiceStudentClass);
            $totalAmount = $projection['total_amount'];
            $netApplied = $projection['net_applied'];
            $voidedAmount = $projection['voided_amount'];
            $appliedAmount = $projection['applied_amount'];
            $overpaidAmount = $projection['overpaid_amount'];
            $status = (string) ($invoice->Status ?? '');
            // 作廢帳單保留總額供稽核，但不算欠款。
            // Founder 2026-12-19 (in-app #680): a bill whose month is still open owes nothing until month end.
            $monthOpen = BillingPayableResolver::isMonthOpenBill($stoppedVerdicts[$invoiceStudentClassId] ?? [], (int) $invoice->id);
            $outstanding = $status === 'void' || $monthOpen ? 0 : $projection['outstanding_amount'];
            $paidAmount = (int) ($invoice->PaidAmount ?? 0);
            $invoiceAnomalies = [];

            // The stored amount equal to the whole payment total is the overpay above, not a second mismatch (in-app #446).
            if ($paidAmount !== $appliedAmount && !($overpaidAmount > 0 && $paidAmount === $netApplied)) {
                $invoiceAnomalies[] = $this->ledgerAnomaly(
                    'paid_amount_mismatch',
                    'warning',
                    '帳單已收金額與收款紀錄合計不一致。',
                    $invoice
                );
            }

            if ($status === 'paid' && $outstanding > 0) {
                $invoiceAnomalies[] = $this->ledgerAnomaly(
                    'paid_status_with_balance',
                    'critical',
                    '帳單顯示已繳，但依收款紀錄仍有未結清金額。',
                    $invoice
                );
            }

            if (in_array($status, ['unpaid', 'partial'], true) && $totalAmount > 0 && $outstanding === 0) {
                $invoiceAnomalies[] = $this->ledgerAnomaly(
                    'open_status_without_balance',
                    'warning',
                    '帳單仍顯示未繳或部分付款，但收款紀錄已繳足。',
                    $invoice
                );
            }

            // A receipt cancelled by a later reversal row (撤銷: Method 'void' / negative Amount, same report) is no
            // longer money on this invoice. Allocating it anyway showed an already-reversed receipt as 多收.
            $reversedReceiptIds = [];
            $transfers = $payments->filter(fn ($p) => Payment::isCreditMovement($p))->keyBy('id');
            $receiptRows = $payments->filter(fn ($p) => (int) ($p->Amount ?? 0) > 0 && (string) ($p->Method ?? '') !== 'void'
                && !$transfers->has((int) $p->id)
                && !isset($restatedPaymentIds[(int) $p->id]))->sortBy('id')->values();
            $reversalRows = $payments->filter(fn ($p) => ((int) ($p->Amount ?? 0) < 0 || (string) ($p->Method ?? '') === 'void')
                && !$transfers->has((int) $p->id)
                && !((string) ($p->Method ?? '') === 'refund' && (int) ($p->Amount ?? 0) < 0))->sortBy('id');
            foreach ($reversalRows as $reversal) {
                $reportId = (int) ($reversal->payment_report_id ?? 0);
                $amount = abs((int) ($reversal->Amount ?? 0));
                $reversedReport = $reportId > 0 ? $reportsById->get($reportId) : null;
                $match = $receiptRows->first(fn ($p) => !isset($reversedReceiptIds[(int) $p->id]) && $reportId > 0
                    && (int) $p->Amount === $amount
                    && ((int) ($p->payment_report_id ?? 0) === $reportId || (int) ($reversedReport->payment_id ?? 0) === (int) $p->id));
                // Older reversals carry no report id: pair them with an earlier receipt of the same amount whose
                // receipt was voided (or never had one), never with a receipt that is still confirmed.
                if (!$match && $reportId === 0) {
                    $match = $receiptRows->first(function ($p) use ($reversedReceiptIds, $amount, $reversal, $reportsByPaymentId, $reportsById) {
                        if (isset($reversedReceiptIds[(int) $p->id]) || (int) $p->Amount !== $amount || (int) $p->id >= (int) $reversal->id) {
                            return false;
                        }
                        $receiptReport = $reportsByPaymentId->get((int) $p->id)
                            ?? ($p->payment_report_id ? $reportsById->get((int) $p->payment_report_id) : null);
                        return !$receiptReport || $receiptReport->status === 'voided';
                    });
                }
                if ($match) {
                    $reversedReceiptIds[(int) $match->id] = true;
                }
            }

            // A refund cut the total by the same money it returned (退費), so the receipts still apply in full.
            $receiptCapacity = $totalAmount + (int) $payments->filter(fn ($p) => (string) ($p->Method ?? '') === 'refund' && (int) $p->Amount < 0)->sum(fn ($p) => -(int) $p->Amount);
            $transferNet = (int) $transfers->sum('Amount');
            $remainingTransferCredit = min($receiptCapacity, max(0, $transferNet));
            // Like a refund, outgoing credit remains accounted for by the original unchanged receipt.
            $remainingInvoiceAmount = max(0, $receiptCapacity + max(0, -$transferNet) - $remainingTransferCredit);
            $paymentRows = $payments->map(function ($payment) use ($restatedPaymentIds, $reversedReceiptIds, $reportsByPaymentId, $reportsById, $invoice, $transfers, &$remainingTransferCredit, &$invoiceAnomalies, &$remainingInvoiceAmount) {
                $report = $reportsByPaymentId->get((int) $payment->id)
                    ?? ($payment->payment_report_id ? $reportsById->get((int) $payment->payment_report_id) : null);
                $isRestatement = isset($restatedPaymentIds[(int) $payment->id]);
                $isTransfer = !$isRestatement && $transfers->has((int) $payment->id);
                // Recorded zero-value history uses the existing 已更正 chip, never an applied cash receipt.
                $isVoid = $isRestatement || (!$isTransfer && ((int) ($payment->Amount ?? 0) < 0 || (string) ($payment->Method ?? '') === 'void'));
                $amount = (int) ($payment->Amount ?? 0);
                $appliedToInvoice = 0;
                $unappliedAmount = 0;
                $isReversed = isset($reversedReceiptIds[(int) $payment->id]);
                $applicationStatus = (string) ($payment->Method ?? '') === 'refund' && (int) $payment->Amount < 0 ? 'refunded' : ($isVoid || $isReversed ? 'voided' : 'applied');

                if ($isTransfer) {
                    $applicationStatus = 'transferred';
                    if ($amount > 0) {
                        $appliedToInvoice = min($amount, $remainingTransferCredit);
                        $remainingTransferCredit -= $appliedToInvoice;
                    }
                } elseif (!$isVoid && !$isReversed && $amount > 0) {
                    $appliedToInvoice = min($amount, max(0, $remainingInvoiceAmount));
                    $remainingInvoiceAmount -= $appliedToInvoice;
                    $unappliedAmount = max(0, $amount - $appliedToInvoice);
                    if ($appliedToInvoice === 0) {
                        $applicationStatus = 'overpayment_pending_review';
                    } elseif ($unappliedAmount > 0) {
                        $applicationStatus = 'partially_applied';
                    }
                }

                // 轉課 transfer_in is a ledger carry-over, not a receipted cash payment.
                if (!$isVoid && !$report && !$isTransfer) {
                    $invoiceAnomalies[] = $this->ledgerAnomaly(
                        'payment_without_receipt',
                        'warning',
                        '收款紀錄找不到對應收據。',
                        $invoice,
                        null,
                        (int) $payment->id
                    );
                }

                return [
                    'id' => (int) $payment->id,
                    'payment_no' => $this->paymentNo((int) $payment->id, $payment->PaidAt ? substr((string) $payment->PaidAt, 0, 7) : null),
                    'paid_at' => $payment->PaidAt ? substr((string) $payment->PaidAt, 0, 10) : null,
                    'amount' => $amount,
                    'applied_amount' => $appliedToInvoice,
                    'unapplied_amount' => $unappliedAmount,
                    'application_status' => $applicationStatus,
                    'method' => (string) ($payment->Method ?? ''),
                    'note' => (string) ($payment->Note ?? ''),
                    'is_void' => $isVoid,
                    'report_id' => $report ? (int) $report->id : null,
                    'receipt_no' => $report ? $this->receiptNo((int) $report->id, $report->payment_date ? $report->payment_date->toDateString() : null) : null,
                    'report_status' => $report ? (string) $report->status : null,
                ];
            })->values();

            $invoiceReports = ($reportsByInvoiceId->get((int) $invoice->id, collect()))
                ->map(fn (PaymentReport $report) => $this->ledgerReportRow($report))
                ->values();

            if ($overpaidAmount > 0) {
                if ($historical) {
                    // Only attach report_id when every active unapplied payment row on this invoice
                    // points to the exact same receipt (never fall back to applied/reversed rows or guess).
                    $unappliedRows = $paymentRows
                        ->filter(fn (array $row) => !$row['is_void']
                            && !in_array($row['application_status'], ['voided', 'refunded'], true)
                            && ($row['unapplied_amount'] > 0 || $row['application_status'] === 'overpayment_pending_review'))
                        ->values();
                    $singleReportId = null;
                    if ($unappliedRows->isNotEmpty() && $unappliedRows->every(fn (array $row) => !empty($row['report_id']))) {
                        $overpayReportIds = $unappliedRows->pluck('report_id')->map(fn ($id) => (int) $id)->unique()->values();
                        if ($overpayReportIds->count() === 1) {
                            $singleReportId = $overpayReportIds->first();
                        }
                    }
                    array_unshift($invoiceAnomalies, $this->ledgerAnomaly(
                        'overpayment_pending_review',
                        'critical',
                        '原課程已移除，這張帳單收款超過應收金額，多出 NT$ '.number_format($overpaidAmount).'，無法在這裡撤銷或轉移。請按「回報給總部」核對這筆多收。',
                        $invoice,
                        $singleReportId
                    ));
                } else {
                    array_unshift($invoiceAnomalies, $this->ledgerAnomaly(
                        'overpayment_pending_review',
                        'critical',
                        '同一張帳單的收款超過應收金額，多出的部分請撤銷或轉到其他帳單。',
                        $invoice
                    ));
                }
            }

            foreach ($invoiceReports as $reportRow) {
                if ($reportRow['status'] === 'confirmed' && empty($reportRow['payment_id'])) {
                    $invoiceAnomalies[] = $this->ledgerAnomaly(
                        'receipt_without_payment',
                        'warning',
                        '已確認收據缺少收款紀錄，會造成收據與帳單難以對齊。',
                        $invoice,
                        (int) $reportRow['report_id']
                    );
                }
            }

            $anomalies = array_merge($anomalies, $invoiceAnomalies);
            /** @var \Illuminate\Support\Collection<int, \stdClass> $standingRows */
            $standingRows = $payments->map(fn ($p) => (object) [
                'id' => (int) $p->id, 'Amount' => $p->Amount, 'Method' => $p->Method, 'PaidAt' => $p->PaidAt, 'payment_report_id' => $p->payment_report_id,
                'report_payment_id' => $p->payment_report_id === null ? null : $reportsById->get((int) $p->payment_report_id)?->payment_id,
            ]);
            $standingPayment = $resolver->latestStandingReceipt($standingRows) ?? $this->standingCreditMovement($payments);
            // The line never shows more than the bill still has applied (refunds and moved-out credit net it; the resolver's
            // cash-receipt rule does not see them).
            $standingPayment = $standingPayment === null || $appliedAmount <= 0 ? null
                : array_replace($standingPayment, ['amount' => min((int) $standingPayment['amount'], $appliedAmount)]);

            return [
                'id' => (int) $invoice->id,
                'invoice_no' => $this->invoiceNo($invoice),
                'student_class_id' => (int) $invoice->StudentClassID,
                'course_ref' => $this->courseRef((int) $invoice->StudentClassID),
                'subject' => $invoiceStudentClass?->displaySubjectName($subjectNames) ?? ($historical ? '原課程已移除' : null),
                ...($historical ? ['historical_course_missing' => true] : []),
                'first_session_date' => $firstSessionDates->get($invoiceStudentClassId),
                'billing_period' => $invoice->billing_period,
                // Service range from the items: a 9/28–10/27 cycle is billing_period 2026-09,
                // so the panel shows the dates instead of "9月" (in-app #378).
                // Same rule as the coverage expansion: this course's own bounded items.
                'period_start' => ($range = app(\App\Services\MonthlyBillingService::class)->serviceRangeForCourse($invoice, (int) $invoice->StudentClassID))[0] ? substr((string) $range[0], 0, 10) : null,
                'period_end' => $range[1] ? substr((string) $range[1], 0, 10) : null,
                'issue_date' => $invoice->IssueDate ? substr((string) $invoice->IssueDate, 0, 10) : null,
                'due_date' => $invoice->DueDate ? substr((string) $invoice->DueDate, 0, 10) : null,
                'total_amount' => $totalAmount,
                'stored_total_amount' => $projection['stored_total_amount'],
                'computed_total_amount' => $projection['computed_total_amount'],
                'amount_source' => $projection['amount_source'],
                'amount_discrepancy' => $projection['amount_discrepancy'],
                'period_sessions' => $projection['period_sessions'],
                'paid_amount' => $paidAmount,
                'transferred_amount' => max(0, -$transferNet),
                'calculated_applied_amount' => $appliedAmount,
                'voided_amount' => $voidedAmount,
                'overpaid_amount' => $overpaidAmount,
                'outstanding_amount' => $outstanding,
                'status' => $monthOpen ? 'month_open' : $status,
                // 繳費日 line: the latest receipt still standing after reversals, by the resolver's own last-paid rule (no queries).
                'standing_payment' => $standingPayment,
                'can_direct_void' => !$historical && (!in_array($status, ['paid', 'partial', 'void'], true) || ($status === 'paid' && $invoice->zero_amount_reason !== null && $paymentRows->isEmpty())
                        // An unmarked NT$0 bill marked paid with no confirmed receipt left (an old 「0 元」 登記); same rule as BillingController::voidInvoice.
                        || ($status === 'paid' && $invoice->zero_amount_reason === null && (int) $totalAmount === 0 && !$invoiceReports->contains(fn ($r) => in_array($r['status'], ['confirmed', 'pending'], true))
                            && $payments->every(fn ($p) => (int) $p->Amount === 0) && (int) ($invoiceStudentClass->PackageID ?? 0) === 0))
                    && $paidAmount <= 0 && $netApplied <= 0,
                // In-app #436: a confirmed receipt is undone first (收款紀錄 撤銷), then the bill is voided.
                'can_exception_void' => !$historical && $status !== 'void' && ($netApplied > 0 || $paidAmount > 0)
                    && !$invoiceReports->contains(fn ($r) => $r['status'] === 'confirmed')
                    && !(\App\Services\Billing\BillCorrection::mayBeReplacement($invoice->Note) && \App\Services\Billing\BillCorrection::chainHasConfirmedReceipt((int) $invoice->id)),
                // 更正帳單 button: only where the campus is on (the preview answers the real eligibility); absent = no button.
                ...($correctCampusOn ? ['can_correct' => !$historical && $status !== 'void'] : []),
                'payments' => $paymentRows->all(),
                'reports' => $invoiceReports->all(),
                'anomalies' => $invoiceAnomalies,
                // #4115: every line belongs to this bill's own course (no multi-course or hand-entered lines).
                'single_course_items' => $invoice->items->isNotEmpty()
                    && $invoice->items->every(fn ($item) => (int) $item->StudentClassID === (int) $invoice->StudentClassID),
                // #3912: every course the bill covers (anchor + its lines), the same union BillingController uses.
                'covered_student_class_ids' => collect([(int) $invoice->StudentClassID])
                    ->merge($invoice->items->map(fn ($item) => (int) $item->StudentClassID))
                    ->filter(fn (int $id) => $id > 0)->unique()->values()->all(),
                // D3 (Founder 2026-10-15): a hand-priced bill is never compared with the contract Charge (see isHandPriced()).
                'hand_priced' => $this->isHandPriced($invoice),
            ] + ($invoice->zero_amount_reason !== null ? ['zero_amount_reason' => $invoice->zero_amount_reason] : []); // #3991: 免費／贈送 badge
        })->values();
        $this->invoiceAmounts->forgetPreloadedSessions();

        $invoiceIds = $invoices->pluck('id')->map(fn ($id) => (int) $id)->all();
        $paymentIds = $invoices->flatMap(fn ($invoice) => $invoice->payments)->pluck('id')->map(fn ($id) => (int) $id)->all();
        // Reuse the already resolved bill/report and legacy payment/report links, including mixed-course drift.
        $readOnlyReportIds = [];
        foreach ($invoiceRows as $bill) {
            if (empty($bill['historical_course_missing'])) continue;
            foreach ([...$bill['reports'], ...$bill['payments']] as $linked) {
                if (($id = (int) ($linked['report_id'] ?? 0)) > 0) $readOnlyReportIds[$id] = true;
            }
        }
        $reportRows = $reports->map(function (PaymentReport $report) use ($invoiceIds, $paymentIds, $classIds, $readOnlyReportIds, &$anomalies) {
            $row = $this->ledgerReportRow($report);
            // #5511 / in-app #576: the void endpoint cannot safely operate without this student's source course.
            $sourceCourseAvailable = in_array((int) $report->StudentClassID, $classIds, true);
            $canUseSource = $sourceCourseAvailable && !isset($readOnlyReportIds[(int) $report->id]);
            // Same read-only judgment for 收據移到正確帳單 (#5113): the move needs the source course, so history gets no entry.
            if (!$canUseSource) $row['history_read_only'] = true;
            $reviewMessage = $sourceCourseAvailable
                ? '這張收據連到原課程已移除的舊帳單，無法在這裡撤銷。請按「回報給總部」核對課程與帳單。'
                : '這張收據的課程不在本學生帳務中，無法在這裡撤銷。請按「回報給總部」核對歸屬，原收據與收款紀錄仍保留。';
            // A report without InvoiceID whose Payment sits on this student's bill is on the bill (#4847 review; the same
            // COALESCE(pr.InvoiceID, p.InvoiceID) AlertController uses), not a receipt_without_invoice.
            $linkedByPayment = !$report->InvoiceID && $report->payment_id && in_array((int) $report->payment_id, $paymentIds, true);
            if ($report->status === 'confirmed' && !$linkedByPayment && !in_array((int) $report->InvoiceID, $invoiceIds, true)) {
                $anomalies[] = [
                    'code' => 'receipt_without_invoice',
                    'severity' => 'warning',
                    'message' => $canUseSource ? '已確認收據尚未對到本學生帳單。' : $reviewMessage,
                    'invoice_id' => $report->InvoiceID ? (int) $report->InvoiceID : null,
                    'student_class_id' => (int) $report->StudentClassID,
                    'report_id' => (int) $report->id,
                    'payment_id' => $report->payment_id ? (int) $report->payment_id : null,
                    'action' => $this->ledgerAnomalyAction('receipt_without_invoice', (int) $report->id, $report->payment_id ? (int) $report->payment_id : null, $canUseSource),
                ];
            }
            if ($report->status === 'confirmed' && empty($report->payment_id)) {
                $anomalies[] = [
                    'code' => 'confirmed_receipt_without_payment',
                    'severity' => 'warning',
                    'message' => $canUseSource ? '已確認收據缺少收款紀錄。' : $reviewMessage,
                    'invoice_id' => $report->InvoiceID ? (int) $report->InvoiceID : null,
                    'student_class_id' => (int) $report->StudentClassID,
                    'report_id' => (int) $report->id,
                    'payment_id' => null,
                    'action' => $this->ledgerAnomalyAction('confirmed_receipt_without_payment', (int) $report->id, null, $canUseSource),
                ];
            }
            if ($report->payment_id && !in_array((int) $report->payment_id, $paymentIds, true)) {
                $anomalies[] = [
                    'code' => 'receipt_payment_outside_ledger',
                    'severity' => 'warning',
                    'message' => $canUseSource ? '收據對應的收款不在本學生帳單紀錄內。' : $reviewMessage,
                    'invoice_id' => $report->InvoiceID ? (int) $report->InvoiceID : null,
                    'student_class_id' => (int) $report->StudentClassID,
                    'report_id' => (int) $report->id,
                    'payment_id' => (int) $report->payment_id,
                    'action' => $this->ledgerAnomalyAction('receipt_payment_outside_ledger', (int) $report->id, (int) $report->payment_id, $canUseSource),
                ];
            }
            return $row;
        })->values();

        $uniqueAnomalies = collect($anomalies)->unique(fn ($a) => implode(':', [
            $a['code'] ?? '',
            $a['invoice_id'] ?? '',
            $a['student_class_id'] ?? '',
            $a['report_id'] ?? '',
            $a['payment_id'] ?? '',
        ]))->values();

        $appliedTotal = (int) $invoiceRows->sum('calculated_applied_amount');
        // Founder 2026-12-06: an estimate is money not billed yet; staff totals leave it out and report it apart.
        $estimateTotal = (int) $invoiceRows->where('status', 'estimate')->sum('total_amount');
        // A month still open (#680) is not billed money yet either: its amount is set at month end.
        $invoiceTotal = (int) $invoiceRows->whereNotIn('status', ['estimate', 'month_open'])->sum('total_amount');
        $openInvoiceTotal = (int) $invoiceRows->whereNotIn('status', ['void', 'estimate', 'month_open'])->sum('total_amount');

        $amountPendingIds = $stoppedClasses
            ->filter(fn (StudentClass $c) => BillingPayableResolver::isAmountPendingConfirmation($c, $stoppedVerdicts[(int) $c->ID] ?? []))
            ->map(fn (StudentClass $c) => (int) $c->ID)->values()->all();

        $outsideContract = [];
        $collectionPeriods = $this->collectionPeriods($classes, $invoices, $invoiceRows, $outsideContract);
        $recordBlocks = $this->recordBlocks($classes, $invoices, $invoiceRows, $reports);
        $collectionPeriods = array_diff_key($collectionPeriods, $recordBlocks); // never offer a whole-month amount for a blocked month
        $ownPackage = static function (StudentClass $class): ?CoursePackage {
            $pkg = $class->coursePackage;

            return $pkg && $class->student && $pkg->isOwnedBy((int) $class->StudentID, (int) $class->student->CampusID) ? $pkg : null;
        };
        // A monthly plan buys no lessons to share, so its members keep their own count.
        $planBalances = app(LessonBalance::class)->forPlans($classes->map($ownPackage)->filter()
            ->where('billing_mode', CoursePackage::BILLING_MODE_SESSION)->pluck('id')->all());

        return response()->json([
            'student' => [
                'id' => (int) $student->id,
                'name' => (string) $student->name,
                'campus_id' => (int) $student->CampusID,
            ],
            'scope' => [
                'student_class_id' => (int) $anchorClass->ID,
                'report_id' => $anchorReport ? (int) $anchorReport->id : null,
                'class_count' => count($classIds),
                // Tutoring has no payment obligation (PaymentReportController::tutoringPaymentBlocked).
                'no_payment_obligation' => $this->hasNoPaymentObligation($anchorClass),
            ],
            'summary' => [
                'invoice_total' => $invoiceTotal,
                'estimate_total' => $estimateTotal,
                'applied_total' => $appliedTotal,
                'voided_total' => (int) $invoiceRows->sum('voided_amount'),
                'overpaid_total' => (int) $invoiceRows->sum('overpaid_amount'),
                // Sum per-row balances: a void row owes 0 and its retained applications must not offset open rows.
                'outstanding_total' => (int) $invoiceRows->sum('outstanding_amount'),
                'invoice_count' => $invoiceRows->count(),
                'receipt_count' => $reportRows->where('status', 'confirmed')->count(),
                'anomaly_count' => $uniqueAnomalies->count(),
            ],
            // #4041: notes of invoices voided when their course was deleted; read-only, outside the invoice table.
            'voided_invoice_notes' => $this->deletedCourseInvoiceNotes($student),
            // #3991 review: a course settled by a 免費／贈送 NT$0 bill has nothing left to record.
            'courses' => $classes->map(function (StudentClass $class) use ($subjectNames, $invoices, $firstSessionDates, $amountPendingIds, $collectionPeriods, $outsideContract, $recordBlocks, $ownPackage, $planBalances) {
                // #3991: a 免費／贈送 mark settles the course only while it holds (Invoice::freeGiftHolds) for the current term.
                $zeroSettled = fn (bool $freeGiftOnly) => $invoices->contains(fn (Invoice $i) => (int) $i->StudentClassID === (int) $class->ID
                    && (string) $i->Status !== 'void' && (!$freeGiftOnly || $i->isMarkedFreeGift()) && $i->freeGiftHolds($class) && !$invoices->contains(fn (Invoice $o) => (int) $o->StudentClassID === (int) $class->ID && (string) $o->Status !== 'void' && (int) $o->TotalAmount > 0 && in_array((string) $o->Status, ['unpaid', 'partial'], true)) && ($i->billing_period === null || $i->billing_period >= app(\App\Services\MonthlyBillingService::class)->defaultPeriodFor($class)));
                $freeGiftSettled = $zeroSettled(true);
                // #4597: the package's paid mark counts like the course's own (isEffectivelyPaid), and then so do the package's
                // trial exemption and paid_at (isTrialFeeRecordedByDate reads the package for a Paid=0 member), the same rules
                // legacyFlagRefusal() applies, so a dated paid trial package never shows 需核對 actions the server refuses.
                // Only a package this student owns in this campus (a stale PackageID can point at another one; the resolution
                // endpoints refuse it as legacy_flag_package_mismatch).
                $ownPkg = $ownPackage($class);
                $markedPaid = (int) ($class->Paid ?? 0) === 1 || (bool) ($ownPkg->paid ?? false);
                $paidAt = $class->PayDate ?: ((int) ($class->Paid ?? 0) !== 1 && $ownPkg?->paid ? $ownPkg->paid_at : null);

                return [
                'id' => (int) $class->ID,
                // #4699: the same rule as scope.no_payment_obligation, for every course of the student-wide view.
                'no_payment_obligation' => $this->hasNoPaymentObligation($class),
                'course_ref' => $this->courseRef((int) $class->ID),
                'subject' => $class->displaySubjectName($subjectNames),
                'schedule_mode' => (string) ($class->ScheduleMode ?? ''),
                // in-app #665: lets the panel fold a used-up, paid old contract; display only. #6612: a shared plan's course is
                // used up when the plan is, not when its own column says so.
                'remaining_sessions' => $ownPkg && isset($planBalances[(int) $ownPkg->id]) ? $planBalances[(int) $ownPkg->id]['remaining']
                    : ($class->RemainingSessions !== null ? (float) $class->RemainingSessions : null),
                'charge' => (int) ($class->Charge ?? 0),
                // #4115 (Founder Q2 = A): display-only, compared with an issued bill; never rewrites a bill.
                'current_contract_charge' => $class->currentContractCharge(),
                'current_contract_rate_positive' => (float) ($class->Rate ?? 0) > 0,
                'paid' => $markedPaid || $zeroSettled(false), // #4597 package-only mark; #3991 free/gift, #4018 full-discount: current term
                // #4150: display context so the panel never reads a waiver or a valid free/gift term as a missing payment.
                'free_gift_settled' => $freeGiftSettled,
                // #4656: a current-term 全額折扣 renewal bill (#4018) settles the term; the panel shows 不用繳費, not 需核對.
                'full_discount_settled' => !$freeGiftSettled && $zeroSettled(false),
                'waived' => ContractMoneyState::isWaived($class),
                'paid_at' => $paidAt ? substr((string) $paidAt, 0, 10) : null,
                // in-app #428: server-derived (same rule as legacy_paid_flag_only); the panel shows no 需核對 for it.
                'trial_fee_recorded_by_date' => $markedPaid && $class->isTrialFeeRecordedByDate(),
                'start_date' => $class->StartDate ? substr((string) $class->StartDate, 0, 10) : null,
                'first_session_date' => $firstSessionDates->get((int) $class->getAttribute('ID')),
                'stop' => (int) ($class->Stop ?? 0) === 1,
                // #3753: members of one shared CoursePackage are one payment obligation (one action in the panel).
                // Monthly ('date') members stay separate: each is billed and recorded by its own period subtotal (#3892 review).
                'package_id' => (int) ($class->PackageID ?? 0) > 0 && strtolower((string) ($class->ScheduleMode ?? 'count')) !== 'date'
                    ? (int) $class->PackageID : null,
                // In-app #428/#438: any PackageID (monthly members too, unlike package_id above), for the legacy-flag clear
                // warning: that action clears the package and every same-student member.
                'in_package' => (int) ($class->PackageID ?? 0) > 0,
                // In-app #425: same 金額待確認 verdict as the tuition list (the bill list keeps 繳費單 disabled). Read-only.
                'amount_pending_confirmation' => in_array((int) $class->ID, $amountPendingIds, true),
                // in-app #432: the month and amount 登記收款 collects when no bill of this monthly contract still owes.
                'collection_period' => $collectionPeriods[(int) $class->ID] ?? null,
                // #4765: dates of taught lessons outside the contract dates (no bill to collect against); the card says 需核對, offers no 登記這筆.
                'lessons_outside_contract' => $outsideContract[(int) $class->ID] ?? [],
                // #5703: why 登記收款 would be refused although lessons are unbilled (their month already has a bill); null = no block.
                'record_block' => $recordBlocks[(int) $class->ID] ?? null,
                'end_date' => $class->EndDate ? substr((string) $class->EndDate, 0, 10) : null,
                ];
            })->values()->all(),
            'invoices' => $invoiceRows->all(),
            'receipts' => $reportRows->all(),
            'anomalies' => $uniqueAnomalies->all(),
            // 收據移到正確帳單 (#5113): the key is only present where the flag is on for this student's campus (absent = no button).
            ...(\App\Helpers\FeatureFlag::enabled(\App\Services\Billing\ReceiptReassignService::FLAG, (int) $student->CampusID) ? ['can_reassign_receipt' => true] : []),
        ]);
    }

    /**
     * Server decides, screen obeys: for a contract with no bill still owing, the refusal director-record (no bill named)
     * would answer (RecordGate::refusal: D/E/F, same code, sentence and fields), so the card never offers 登記這筆 that
     * the server refuses. Tutoring, waived, package members and contracts with a pending report are left to their own card
     * states. Read-only, no row locks.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recordBlocks(\Illuminate\Support\Collection $classes, \Illuminate\Support\Collection $invoices, \Illuminate\Support\Collection $invoiceRows, \Illuminate\Support\Collection $reports): array
    {
        $owing = $invoiceRows->filter(fn (array $row) => (int) $row['outstanding_amount'] > 0)->pluck('student_class_id')->map(fn ($id) => (int) $id)->all();
        $pending = $reports->where('status', 'pending')->pluck('StudentClassID')->map(fn ($id) => (int) $id)->all();
        $candidates = $classes->filter(fn (StudentClass $c) => !$this->hasNoPaymentObligation($c) && !ContractMoneyState::isWaived($c) && !$c->isPartOfPackage()
            && !in_array((int) $c->ID, $owing, true) && !in_array((int) $c->ID, $pending, true));
        if ($candidates->isEmpty()) {
            return [];
        }
        $billing = app(MonthlyBillingService::class);
        $billing->preloadSessions($candidates->pluck('ID')->all());
        // One resolver read for every candidate; each course's own loaded bills feed the partly-billed scan.
        $out = array_map(fn ($refusal) => $refusal->getData(true), (new \App\Services\Billing\RecordGate($billing))->refusals($candidates->values(), $invoices));
        $billing->forgetPreloadedSessions();

        return $out;
    }

    /**
     * in-app #432: for an unpaid monthly contract with no bill still owing, the month and amount 登記收款 collects:
     * the same MonthlyBillingService::collectionPeriodFor answer directorRecord checks. Read-only.
     *
     * @return array<int, array{billing_period: string, amount: int}>
     */
    private function collectionPeriods(\Illuminate\Support\Collection $classes, \Illuminate\Support\Collection $invoices, \Illuminate\Support\Collection $invoiceRows, array &$outsideContract = []): array
    {
        $owing = $invoiceRows->filter(fn (array $row) => (int) $row['outstanding_amount'] > 0)->pluck('student_class_id')->map(fn ($id) => (int) $id)->all();
        $candidates = $classes->filter(fn (StudentClass $c) => (string) $c->ScheduleMode === 'date' && !$c->isPartOfPackage()
            && (int) ($c->Paid ?? 0) !== 1 && !in_array((int) $c->ID, $owing, true));
        if ($candidates->isEmpty()) {
            return [];
        }
        $billing = app(MonthlyBillingService::class);
        $billing->preloadSessions($candidates->pluck('ID')->all());
        $out = [];
        foreach ($candidates as $c) {
            if ($dates = $billing->lessonsOnlyOutsideContract($c)) {
                $outsideContract[(int) $c->ID] = $dates;
                continue; // never offer the stored Charge as the amount of an empty month
            }
            $own = $invoices->filter(fn (Invoice $i) => (int) $i->StudentClassID === (int) $c->ID && (string) $i->Status !== 'void')->values();
            $period = $billing->collectionPeriodFor($c, null, $own);
            $out[(int) $c->ID] = ['billing_period' => $period, 'amount' => (int) $billing->summarizePeriod($c, $period)['charge']];
        }

        return $out;
    }

    /**
     * D3 (#4128): a bill whose amount was set by a person, not copied from the contract, so differing from the current
     * Charge is no sign that it is wrong. Signals: no line (amount typed when the payment was reported), several lines
     * (composed by hand or split), a total typed apart from its one line, a note (staff or special-path bill), or a
     * 免費／贈送 mark. Read-only.
     */
    private function isHandPriced(Invoice $invoice): bool
    {
        $items = $invoice->items;

        return $items->count() !== 1
            || (int) $items->first()->Amount !== (int) $invoice->TotalAmount
            || \App\Services\Billing\InvoiceNumber::visibleNote($invoice->Note) !== ''
            || $invoice->zero_amount_reason !== null;
    }

    private function paymentResponse(Request $request, bool $export)
    {
        [$start, $end] = $this->resolveDateRange($request);
        $status = (string) $request->input('status', 'confirmed');

        $query = PaymentReport::with(['student', 'studentClass.subjectRecord', 'confirmedByUser', 'payment'])
            ->whereDate('payment_date', '>=', $start)
            ->whereDate('payment_date', '<=', $end);

        $guard = $this->applyCampusGuard($request, $query);
        if ($guard !== null) {
            return $guard;
        }

        if ($status === 'all') {
            $query->whereIn('status', ['confirmed', 'voided']);
        } elseif ($status === 'voided') {
            $query->where('status', 'voided');
        } else {
            $query->where('status', 'confirmed');
        }

        if ($request->filled('student')) {
            $student = trim((string) $request->input('student'));
            $query->whereHas('student', function ($q) use ($student) {
                Utf8mb3SearchSanitizer::applyLike($q, 'name', $student);
            });
        }

        if ($request->filled('subject')) {
            $subject = trim((string) $request->input('subject'));
            $query->whereHas('studentClass.subjectRecord', fn ($q) => $q->where('Subject_Name', 'like', "%{$subject}%"));
        }

        if ($request->filled('payment_method')) {
            $method = (string) $request->input('payment_method');
            if (!in_array($method, ['cash', 'transfer'], true)) {
                return response()->json(['message' => '繳費方式無效'], 422);
            }
            $query->where('payment_method', $method);
        }

        $allRows = (clone $query)
            ->orderBy('payment_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit($export ? 5000 : 10000)
            ->get();
        $firstSessionMap = $this->firstSessionMetaMap($allRows->pluck('StudentClassID')->all());
        // #6612: a shared plan's course says what the plan has left. A course since moved to another student keeps its own column.
        $planBalances = app(LessonBalance::class)->forCourses($allRows->map(fn (PaymentReport $report) => $report->studentClass)->filter()
            ->filter(fn (StudentClass $sc) => (int) $sc->PackageID > 0)->pluck('ID')->unique()->all());
        $transformed = $allRows->map(fn (PaymentReport $report) => $this->transformPaymentReport($report, $firstSessionMap,
            (int) $report->studentClass?->StudentID === (int) $report->StudentID ? ($planBalances[(int) $report->StudentClassID] ?? null) : null))->values();
        $summary = $this->summarize($transformed);

        if ($export) {
            return response()->json([
                // 匯出檔不含後5碼（既有隱私規則）；畫面列表才顯示。
                'data' => $transformed->map(fn (array $row) => \Illuminate\Support\Arr::except($row, ['account_last5']))->values(),
                'summary' => $summary,
                'generated_at' => Carbon::now()->toIso8601String(),
                'filters_label' => [
                    'start' => $start,
                    'end' => $end,
                    'status' => $status,
                ],
            ]);
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = min(200, max(1, (int) $request->input('per_page', 50)));
        $pageRows = $transformed->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'data' => $pageRows,
            'summary' => $summary,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $transformed->count(),
                'last_page' => (int) max(1, ceil($transformed->count() / $perPage)),
                'filters' => [
                    'start' => $start,
                    'end' => $end,
                    'status' => $status,
                ],
            ],
        ]);
    }

    private function resolveDateRange(Request $request): array
    {
        $today = Carbon::today();
        $start = $request->filled('start')
            ? Carbon::parse((string) $request->input('start'))->toDateString()
            : $today->copy()->startOfMonth()->toDateString();
        $end = $request->filled('end')
            ? Carbon::parse((string) $request->input('end'))->toDateString()
            : $today->copy()->endOfMonth()->toDateString();

        if ($end < $start) {
            [$start, $end] = [$end, $start];
        }

        return [$start, $end];
    }

    private function applyCampusGuard(Request $request, $query)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin'
            ? []
            : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        // No campus assigned = no access (never "unrestricted"); only super_admin is cross-campus.
        if ($role !== 'super_admin' && $campusIds === []) {
            return response()->json(['message' => '沒有權限執行此操作'], 403);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
                return response()->json(['message' => '沒有權限執行此操作'], 403);
            }
            $query->whereHas('student', fn ($q) => $q->where('CampusID', $branchId));
            return null;
        }

        if (!empty($campusIds)) {
            $query->whereHas('student', fn ($q) => $q->whereIn('CampusID', $campusIds));
        }

        return null;
    }

    private function applyStudentClassCampusGuard(Request $request, $query)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin'
            ? []
            : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
        // No campus assigned = no access (never "unrestricted"); only super_admin is cross-campus.
        if ($role !== 'super_admin' && $campusIds === []) {
            return response()->json(['message' => '沒有權限執行此操作'], 403);
        }

        if ($request->filled('branch_id')) {
            $branchId = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
                return response()->json(['message' => '沒有權限執行此操作'], 403);
            }
            $query->whereHas('student', fn ($q) => $q->where('CampusID', $branchId));
            return null;
        }

        if (!empty($campusIds)) {
            $query->whereHas('student', fn ($q) => $q->whereIn('CampusID', $campusIds));
        }

        return null;
    }

    private function authorizeCampusForStudent(Request $request, int $campusId)
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin'
            ? []
            : array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));

        if ($request->filled('branch_id') && (int) $request->input('branch_id') !== $campusId) {
            return response()->json(['message' => '沒有權限執行此操作'], 403);
        }

        if ($role !== 'super_admin' && !in_array($campusId, $campusIds, true)) {
            return response()->json(['message' => '沒有權限執行此操作'], 403);
        }

        return null;
    }

    /** Same lookup order as StudentClass::displaySubjectName() (Subject, then legacy BaseData), in two queries. */
    private function subjectNameLookup($classes): array
    {
        $ids = $classes->pluck('SubjectID')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $names = DB::table('Subject')->whereIn('id', $ids)->pluck('Subject_Name', 'id')->all();
        foreach (DB::table('BaseData')->where('Name', '課程')->whereIn('id', $ids)->orderBy('id')->pluck('Val', 'id')->all() as $id => $val) {
            $names[$id] ??= $val;
        }

        return $names;
    }

    private function ledgerAnomaly(string $code, string $severity, string $message, Invoice $invoice, ?int $reportId = null, ?int $paymentId = null): array
    {
        return [
            'code' => $code,
            'severity' => $severity,
            'message' => $message,
            'invoice_id' => (int) $invoice->id,
            'student_class_id' => (int) $invoice->StudentClassID,
            'report_id' => $reportId,
            'payment_id' => $paymentId,
            'action' => $this->ledgerAnomalyAction($code, $reportId, $paymentId, $invoice->getRelationValue('studentClass') !== null),
        ];
    }

    private function ledgerAnomalyAction(string $code, ?int $reportId, ?int $paymentId, bool $sourceCourseAvailable = true): array
    {
        if (!$sourceCourseAvailable && $code === 'overpayment_pending_review') {
            return ['type' => 'manual_review', 'label' => '回報給總部核對多收', ...($reportId ? ['report_id' => $reportId] : [])];
        }
        if ($reportId && !$sourceCourseAvailable) {
            return ['type' => 'manual_review', 'label' => '回報給總部核對收據', 'report_id' => $reportId];
        }
        if ($reportId && in_array($code, ['receipt_without_invoice', 'receipt_without_payment', 'confirmed_receipt_without_payment'], true)) {
            return ['type' => 'void_report', 'label' => '撤銷收據', 'report_id' => $reportId];
        }
        if ($reportId) {
            return ['type' => 'view_receipt', 'label' => '查看收據', 'report_id' => $reportId];
        }
        if ($paymentId) {
            return ['type' => 'manual_review', 'label' => '請聯絡總部核對收款資料'];
        }
        return ['type' => 'review', 'label' => '檢視對帳明細'];
    }

    private function ledgerReportRow(PaymentReport $report): array
    {
        $receiptNo = $this->receiptNo((int) $report->id, $report->payment_date ? $report->payment_date->toDateString() : null);

        return [
            'report_id' => (int) $report->id,
            // 退回的回報從未成為收據，不給收據編號。
            'receipt_no' => (string) $report->getAttribute('status') === 'rejected' ? '' : $receiptNo,
            'student_class_id' => (int) $report->StudentClassID,
            'course_ref' => $this->courseRef((int) $report->StudentClassID),
            'invoice_id' => $report->InvoiceID ? (int) $report->InvoiceID : null,
            'payment_id' => $report->payment_id ? (int) $report->payment_id : null,
            'payment_date' => $report->payment_date ? $report->payment_date->toDateString() : null,
            'payment_method' => (string) ($report->payment_method ?? ''),
            'account_last5' => (string) ($report->account_last5 ?? ''),
            'note' => $report->displayNote(),
            'amount' => (int) round((float) $report->reported_amount),
            'status' => (string) $report->status,
            'confirmed_at' => $report->confirmed_at?->toIso8601String(),
            'confirmed_by_name' => $report->confirmedByUser?->Name,
            'voided_at' => $report->voided_at?->toIso8601String(),
            'void_reason' => (string) ($report->void_reason ?? ''),
            'is_backfilled' => !empty($report->backfill_note),
        ];
    }

    private function receiptNo(int $reportId, ?string $paymentDate = null): string
    {
        $period = preg_replace('/[^0-9]/', '', (string) substr((string) $paymentDate, 0, 7));
        return 'RCPT-' . ($period ?: 'LEGACY') . '-' . str_pad((string) $reportId, 6, '0', STR_PAD_LEFT);
    }

    private function invoiceNo(Invoice $invoice): string
    {
        return \App\Services\Billing\InvoiceNumber::for($invoice);
    }

    private function paymentNo(int $paymentId, ?string $paidPeriod): string
    {
        $period = preg_replace('/[^0-9]/', '', (string) $paidPeriod);
        return 'PAY-' . ($period ?: 'LEGACY') . '-' . str_pad((string) $paymentId, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Same access rule as the live notes panel: the caller already passed the campus guard for this
     * student's current campus; a note's write-time campus_id is not re-checked (a transfer keeps it).
     *
     * @return list<array<string, mixed>>
     */
    private function deletedCourseInvoiceNotes(Student $student): array
    {
        $invoices = BillingNote::deletedCourseVoidInvoices()->where('Invoice.StudentID', (int) $student->id)->orderByDesc('Invoice.id')->get();
        if ($invoices->isEmpty()) {
            return [];
        }
        $notes = BillingNote::query()
            ->where('subject_type', 'invoice')
            ->whereIn('subject_id', $invoices->pluck('id')->map(fn ($id) => (int) $id)->all())
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->groupBy('subject_id');

        return $invoices->map(function (Invoice $invoice) use ($notes) {
            $legacy = \App\Services\Billing\InvoiceNumber::visibleNote($invoice->Note);
            $entries = $notes->get((int) $invoice->id, collect())->map(fn (BillingNote $note) => [
                'id' => (int) $note->id,
                'body' => $note->body,
                'author_name' => (string) $note->author_name,
                'created_at' => $note->created_at?->toIso8601String(),
                'legacy' => false,
            ])->values()->all();
            if ($legacy !== '') {
                // The invoice's own note column, read-only and first, as in the live notes panel.
                array_unshift($entries, ['id' => null, 'body' => $legacy, 'author_name' => null, 'created_at' => null, 'legacy' => true]);
            }

            return $entries === [] ? null : [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => $this->invoiceNo($invoice),
                'course_ref' => $this->courseRef((int) $invoice->StudentClassID),
                'read_only' => true,
                'label' => BillingNote::VOIDED_INVOICE_LABEL,
                'notes' => $entries,
            ];
        })->filter()->values()->all();
    }

    /**
     * Ledger only: a bill paid by moved credit (轉課 transfer_in) has no cash receipt, so the resolver's last-paid rule (which
     * drives the list's 最後繳費) gives none. The card still shows the latest transfer_in while the bill's moved credit nets above 0.
     *
     * @return array{paid_at: string, amount: int, method: string}|null
     */
    private function standingCreditMovement(\Illuminate\Support\Collection $payments): ?array
    {
        $credit = $payments->filter(fn ($p) => Payment::isCreditMovement($p));
        $net = (int) $credit->sum(fn ($p) => (int) $p->Amount);
        $latest = $credit->filter(fn ($p) => (string) $p->Method === 'transfer_in' && (string) ($p->PaidAt ?? '') !== '')
            ->sortBy(fn ($p) => [(string) $p->PaidAt, (int) $p->id])->last();

        return $net > 0 && $latest ? ['paid_at' => substr((string) $latest->PaidAt, 0, 10), 'amount' => min($net, (int) $latest->Amount), 'method' => 'transfer_in'] : null;
    }

    /** Tutoring has no payment obligation (PaymentReportController::tutoringPaymentBlocked); one rule for scope and courses[]. */
    private function hasNoPaymentObligation(StudentClass $class): bool
    {
        return strtolower(trim((string) $class->getAttribute('ClassType'))) === 'tutoring';
    }

    private function courseRef(int $studentClassId): string
    {
        return 'COURSE-' . str_pad((string) $studentClassId, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return array<int, array{first_live:?string,first_any:?string}>
     */
    private function firstSessionMetaMap(array $studentClassIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentClassIds))));
        if ($ids === []) {
            return [];
        }

        $rows = ClassSession::query()
            ->selectRaw("StudentClassID as sid,
                MIN(CASE WHEN Status <> 'cancelled' THEN SessionDate END) as first_live,
                MIN(SessionDate) as first_any")
            ->whereIn('StudentClassID', $ids)
            ->groupBy('StudentClassID')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $id = (int) $row->sid;
            $map[$id] = [
                'first_live' => $row->first_live ? substr((string) $row->first_live, 0, 10) : null,
                'first_any' => $row->first_any ? substr((string) $row->first_any, 0, 10) : null,
            ];
        }

        return $map;
    }

    private function transformPaymentReport(PaymentReport $report, array $firstSessionMap, ?array $planBalance = null): array
    {
        $method = (string) ($report->payment_method ?? 'cash');
        $amount = (int) round((float) $report->reported_amount);
        $paymentDate = $report->payment_date ? $report->payment_date->toDateString() : null;
        $sc = $report->getRelationValue('studentClass');
        $sc = $sc instanceof StudentClass ? $sc : null;
        $meta = $firstSessionMap[(int) $report->StudentClassID] ?? ['first_live' => null, 'first_any' => null];
        $first = AccountingCourseClarity::firstSession($meta, $sc, $planBalance);
        $firstSessionDate = $first['date'];
        $isConfirmed = $report->status === 'confirmed';
        $classType = $sc !== null ? (string) $sc->getAttribute('ClassType') : '';
        $life = AccountingCourseClarity::lifecycle($sc, null, $planBalance);
        $sessionCount = $sc?->getAttribute('SessionCount');
        $remaining = $planBalance !== null ? $planBalance['remaining'] : $sc?->getAttribute('RemainingSessions');

        return [
            'report_id' => (int) $report->id,
            'receipt_no' => $this->receiptNo((int) $report->id, $paymentDate),
            'payment_date' => $paymentDate,
            'student_id' => (int) $report->StudentID,
            'student_name' => $report->student?->name ?? $report->reported_by_name,
            'student_class_id' => (int) $report->StudentClassID,
            'subject' => $sc?->displaySubjectName() ?? '課程',
            'class_type' => $classType,
            'class_type_label' => AccountingCourseClarity::classTypeLabel($classType),
            'session_count' => $sessionCount !== null ? (int) $sessionCount : null,
            'remaining_sessions' => $remaining !== null ? (int) $remaining : null,
            'schedule_mode' => (string) ($report->studentClass?->ScheduleMode ?? ''),
            'course_lifecycle' => $life['code'],
            'course_lifecycle_label' => $life['label'],
            'first_session_date' => $firstSessionDate,
            'first_session_display' => $first['display'],
            'first_session_source' => $first['source'],
            'first_session_note' => $first['note'],
            'contract_start_date' => AccountingCourseClarity::contractStartDate($sc),
            'is_prepaid' => $paymentDate !== null && $firstSessionDate !== null && $paymentDate < $firstSessionDate,
            'payment_method' => $method,
            'account_last5' => (string) ($report->account_last5 ?? ''),
            // 備註以收款紀錄為準（確認時可能覆寫；作廢後仍沿用），否則用回報備註。
            'note' => $report->displayNote(),
            'cash_amount' => $isConfirmed && $method === 'cash' ? $amount : 0,
            'transfer_amount' => $isConfirmed && $method === 'transfer' ? $amount : 0,
            'total_amount' => $isConfirmed ? $amount : 0,
            'zero_reason' => AccountingCourseClarity::zeroReason($amount, $classType),
            'status' => (string) $report->status,
            'confirmed_at' => $report->confirmed_at?->toIso8601String(),
            'confirmed_by_name' => $report->confirmedByUser?->Name,
            'is_backfilled' => !empty($report->backfill_note),
        ];
    }

    private function summarize($rows): array
    {
        $confirmed = $rows->where('status', 'confirmed');
        $confirmedByCourse = $confirmed->groupBy('student_class_id');
        $duplicateGroups = $confirmedByCourse->filter(fn ($group) => $group->count() > 1);

        return [
            'total_count' => $confirmed->count(),
            'unique_paid_course_count' => $confirmedByCourse->count(),
            'duplicate_payment_course_count' => $duplicateGroups->count(),
            'duplicate_payment_extra_count' => $duplicateGroups->sum(fn ($group) => max(0, $group->count() - 1)),
            'cash_total' => (int) $rows->sum('cash_amount'),
            'transfer_total' => (int) $rows->sum('transfer_amount'),
            'grand_total' => (int) $rows->sum('total_amount'),
            'prepaid_count' => $confirmed->where('is_prepaid', true)->count(),
        ];
    }
}
