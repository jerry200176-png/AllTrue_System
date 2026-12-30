<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 1): director campus operations (students, courses, billing, finance, exceptions, RFID).

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LearningRecordController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\PartTimeRateCardController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\PendingSwipeController;
use App\Http\Controllers\ExceptionWorkflowController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentGuardianController;
use App\Http\Controllers\TempRfidController;
use App\Http\Controllers\BackfillController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ActionInboxController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\PaymentReportController;
use App\Http\Controllers\AccountingController;
use App\Http\Controllers\TeacherEligibilityController;
use App\Http\Controllers\TeacherEligibilityInputController;
use App\Http\Controllers\SchoolDirectoryController;

Route::middleware(['role:director', 'require_campus', 'require_password_change'])->group(function () {
    // Curated read-only school directory (in-app #296). No admin write API in V1.
    Route::get('schools', [SchoolDirectoryController::class, 'index']);
    Route::get('students', [StudentController::class, 'index']);
    Route::post('students', [StudentController::class, 'store']);
    Route::post('students/bulk-delete', [StudentController::class, 'bulkDestroy']);
    // Static paths must precede {student} or "export"/"import" are captured as IDs (#1812).
    Route::post('students/import', [ImportController::class, 'students']);
    Route::get('students/export', [ExportController::class, 'students']);
    Route::get('grade-promotions/preview', [\App\Http\Controllers\GradePromotionController::class, 'preview']);
    Route::post('grade-promotions/confirm', [\App\Http\Controllers\GradePromotionController::class, 'confirm']);
    Route::get('students/{student}', [StudentController::class, 'show'])->whereNumber('student');
    Route::put('students/{student}', [StudentController::class, 'update'])->whereNumber('student');
    Route::delete('students/{student}', [StudentController::class, 'destroy'])->whereNumber('student');
    Route::post('students/{student}/bind-card', [StudentController::class, 'bindCard'])->whereNumber('student');
    Route::delete('students/{student}/bind-card', [StudentController::class, 'unbindCard'])->whereNumber('student');
    Route::get('students/{student}/line-bindings', [StudentController::class, 'lineBindings'])->whereNumber('student');
    Route::delete('students/{student}/line-bindings/{binding}', [StudentController::class, 'removeLineBinding'])->whereNumber('student');
    Route::get('students/{student}/line-pairing-codes', [StudentController::class, 'linePairingCodes'])->whereNumber('student');
    Route::post('students/{student}/line-pairing-codes', [StudentController::class, 'issueLinePairingCode'])->whereNumber('student');
    Route::delete('students/{student}/line-pairing-codes/{code}', [StudentController::class, 'revokeLinePairingCode'])->whereNumber(['student', 'code']);
    Route::get('students/{student}/guardians', [StudentGuardianController::class, 'index'])->whereNumber('student');
    Route::post('students/{student}/guardians', [StudentGuardianController::class, 'store'])->whereNumber('student');
    Route::put('students/{student}/guardians/{studentGuardian}', [StudentGuardianController::class, 'update'])->whereNumber('student')->whereNumber('studentGuardian');
    Route::delete('students/{student}/guardians/{studentGuardian}', [StudentGuardianController::class, 'destroy'])->whereNumber('student')->whereNumber('studentGuardian');

    Route::post('student-classes/import', [ImportController::class, 'studentClasses']);
    Route::get('student-classes/export', [ExportController::class, 'studentClasses']);
    Route::post('enrollments', [EnrollmentController::class, 'store']);

    Route::get('invoices', [BillingController::class, 'index']);
    Route::post('invoices', [BillingController::class, 'store']);
    Route::get('invoices/{invoice}/slip-data', [BillingController::class, 'slipData']);
    Route::post('invoices/{invoice}/send-to-parents', [BillingController::class, 'sendToParents'])->whereNumber('invoice');
    Route::post('invoices/{invoice}/payments', [BillingController::class, 'recordPayment']);
    Route::post('invoices/{invoice}/void', [BillingController::class, 'voidInvoice']);
    Route::post('invoices/{invoice}/exception-void', [BillingController::class, 'exceptionVoidInvoice']);
    Route::get('invoices/export', [ExportController::class, 'invoices']);

    // In-app #439: pass-through fees (代收) and payouts (代付), a ledger separate from tuition.
    Route::get('fee-ledger', [\App\Http\Controllers\FeeLedgerController::class, 'index']);
    Route::post('fee-charges', [\App\Http\Controllers\FeeLedgerController::class, 'storeCharges']);
    Route::post('fee-charges/{id}/pay', [\App\Http\Controllers\FeeLedgerController::class, 'pay'])->whereNumber('id');
    Route::post('fee-charges/{id}/void', [\App\Http\Controllers\FeeLedgerController::class, 'voidCharge'])->whereNumber('id');
    Route::post('fee-payouts', [\App\Http\Controllers\FeeLedgerController::class, 'storePayout']);
    Route::post('fee-payouts/{id}/void', [\App\Http\Controllers\FeeLedgerController::class, 'voidPayout'])->whereNumber('id');

    Route::post('learning-records/{learningRecord}/approve', [LearningRecordController::class, 'approve']);
    Route::get('learning-records/{learningRecord}/author-snapshots', [\App\Http\Controllers\LearningRecordAuthorSnapshotController::class, 'index'])->middleware('role:director,super_admin');
    Route::patch('learning-records/{learningRecord}/teacher', [LearningRecordController::class, 'updateTeacher']);
    Route::post('learning-records/{learningRecord}/rollback-approval', [LearningRecordController::class, 'rollbackApproval']);
    Route::post('learning-records/{learningRecord}/request-changes', [LearningRecordController::class, 'requestChanges']);
    Route::post('learning-records/{learningRecord}/reject', [LearningRecordController::class, 'reject']);
    Route::post('learning-records/backdoor-approve', [LearningRecordController::class, 'backdoorApprove']);
    Route::post('learning-records/bulk-backdoor-approve', [LearningRecordController::class, 'bulkBackdoorApprove']);
    Route::post('learning-records/batch-approve', [LearningRecordController::class, 'batchApprove']);
    Route::post('learning-records/batch-reject', [LearningRecordController::class, 'batchReject']);
    Route::post('learning-records/batch-request-changes', [LearningRecordController::class, 'batchRequestChanges']);
    Route::post('learning-records/reschedule-session', [LearningRecordController::class, 'rescheduleSession']);
    // #6468: the wanted slot is taken → propose which other lesson moves; nothing is written before apply.
    Route::get('schedule-chain', [\App\Http\Controllers\RescheduleChainController::class, 'show']);
    Route::post('schedule-chain/plan', [\App\Http\Controllers\RescheduleChainController::class, 'plan'])->middleware('throttle:30,1');
    Route::post('schedule-chain/apply', [\App\Http\Controllers\RescheduleChainController::class, 'apply'])->middleware('throttle:30,1');
    Route::post('assistant-sentences', [\App\Http\Controllers\AssistantSentenceController::class, 'store'])->middleware('throttle:60,1');
    Route::patch('assistant-sentences/{id}', [\App\Http\Controllers\AssistantSentenceController::class, 'update'])->whereNumber('id')->middleware('throttle:60,1');
    // #6440: parent questions from LINE. The reply goes out only when a director presses 送出.
    Route::get('parent-messages', [\App\Http\Controllers\ParentMessageController::class, 'index']);
    Route::post('parent-messages/{id}/reply', [\App\Http\Controllers\ParentMessageController::class, 'reply'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('parent-messages/{id}/close', [\App\Http\Controllers\ParentMessageController::class, 'close'])->whereNumber('id');
    Route::get('scheduling-notes', [\App\Http\Controllers\RescheduleChainController::class, 'indexNotes']);
    Route::post('scheduling-notes', [\App\Http\Controllers\RescheduleChainController::class, 'storeNote']);
    Route::delete('scheduling-notes/{id}', [\App\Http\Controllers\RescheduleChainController::class, 'destroyNote'])->whereNumber('id');
    Route::post('learning-records/ensure-past', [LearningRecordController::class, 'ensurePastRecords']);

    Route::get('finance/summary', [FinanceController::class, 'summary']);
    Route::get('finance/revenue', [FinanceController::class, 'revenue']);
    Route::get('finance/outstanding', [FinanceController::class, 'outstanding']);
    Route::get('finance/teacher-payroll', [FinanceController::class, 'teacherPayroll'])->middleware('require_pin'); // #769 Phase C：薪資敏感
    Route::get('finance/teacher-eligibility', [TeacherEligibilityController::class, 'index'])->middleware('require_pin');
    Route::get('finance/teacher-eligibility/inputs', [TeacherEligibilityInputController::class, 'index'])->middleware('require_pin');
    Route::post('finance/teacher-eligibility/achievements', [TeacherEligibilityInputController::class, 'storeAchievement'])->middleware('require_pin');
    Route::put('finance/teacher-eligibility/achievements/{id}', [TeacherEligibilityInputController::class, 'updateAchievement'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/achievements/{id}/withdraw', [TeacherEligibilityInputController::class, 'withdrawAchievement'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/deductions', [TeacherEligibilityInputController::class, 'storeDeduction'])->middleware('require_pin');
    Route::put('finance/teacher-eligibility/deductions/{id}', [TeacherEligibilityInputController::class, 'updateDeduction'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/deductions/{id}/withdraw', [TeacherEligibilityInputController::class, 'withdrawDeduction'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/achievements/{id}/verify', [TeacherEligibilityInputController::class, 'verifyAchievement'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/deductions/{id}/confirm', [TeacherEligibilityInputController::class, 'confirmDeduction'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/deductions/{id}/approve', [TeacherEligibilityInputController::class, 'approveDeduction'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/admin-allowances', [TeacherEligibilityInputController::class, 'storeAdminAllowance'])->middleware('require_pin');
    Route::put('finance/teacher-eligibility/admin-allowances/{id}', [TeacherEligibilityInputController::class, 'updateAdminAllowance'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/admin-allowances/{id}/withdraw', [TeacherEligibilityInputController::class, 'withdrawAdminAllowance'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/admin-allowances/{id}/confirm', [TeacherEligibilityInputController::class, 'confirmAdminAllowance'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/admin-allowances/{id}/approve', [TeacherEligibilityInputController::class, 'approveAdminAllowance'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/cash-adjustments', [TeacherEligibilityInputController::class, 'storeCashAdjustment'])->middleware('require_pin');
    Route::put('finance/teacher-eligibility/cash-adjustments/{id}', [TeacherEligibilityInputController::class, 'updateCashAdjustment'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/cash-adjustments/{id}/withdraw', [TeacherEligibilityInputController::class, 'withdrawCashAdjustment'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/cash-adjustments/{id}/confirm', [TeacherEligibilityInputController::class, 'confirmCashAdjustment'])->whereNumber('id')->middleware('require_pin');
    Route::post('finance/teacher-eligibility/cash-adjustments/{id}/approve', [TeacherEligibilityInputController::class, 'approveCashAdjustment'])->whereNumber('id')->middleware('require_pin');
    Route::get('finance/ar-aging', [FinanceController::class, 'arAging']);
    Route::get('finance/gl-export', [FinanceController::class, 'glExport']);
    Route::get('finance/consolidated-summary', [FinanceController::class, 'consolidatedSummary']);
    Route::get('finance/periods', [\App\Http\Controllers\AccountingPeriodController::class, 'index']);
    Route::post('finance/periods/close', [\App\Http\Controllers\AccountingPeriodController::class, 'close']);
    Route::post('finance/periods/reopen', [\App\Http\Controllers\AccountingPeriodController::class, 'reopen']);

    Route::post('finance/teacher-eligibility/lock', [TeacherEligibilityController::class, 'lock'])->middleware('require_pin');
    Route::post('finance/teacher-eligibility/reopen', [TeacherEligibilityController::class, 'reopen'])->middleware('require_pin');
    Route::get('finance/teacher-eligibility/export', [TeacherEligibilityController::class, 'export'])->middleware('require_pin');
    // Founder 2026-11-20: full-time teachers' hours of one calendar month, split by campus (JSON, or format=csv).
    Route::get('finance/teacher-eligibility/campus-hours', [TeacherEligibilityController::class, 'campusHours'])->middleware('require_pin');

    // ── Dunning (#400) ──
    Route::get('dunning/rules', [\App\Http\Controllers\DunningController::class, 'rules']);
    Route::get('dunning/history', [\App\Http\Controllers\DunningController::class, 'history']);
    Route::post('dunning/trigger', [\App\Http\Controllers\DunningController::class, 'trigger']);

    // ── Bank Reconciliation (#397) ──
    Route::get('bank-reconciliation', [\App\Http\Controllers\BankReconciliationController::class, 'index']);
    Route::post('bank-reconciliation/import', [\App\Http\Controllers\BankReconciliationController::class, 'importCsv']);
    Route::get('bank-reconciliation/{id}/suggest', [\App\Http\Controllers\BankReconciliationController::class, 'suggestMatches']);
    Route::post('bank-reconciliation/{id}/reconcile', [\App\Http\Controllers\BankReconciliationController::class, 'reconcile']);

    // finance/subject-units is intentionally registered in the role:director,teacher group below
    // so that teachers can also call this endpoint for their own hours view (FR-008).
    Route::get('finance/duplicate-courses', [FinanceController::class, 'duplicateCourses']);

    // #769 Phase C：兼職薪資（parttime-payroll 頁）+ 費率卡為敏感 API，掛 require_pin（soft）。
    Route::get('finance/parttime-payroll', [FinanceController::class, 'parttimePayroll'])->middleware('require_pin');
    Route::get('finance/parttime-payroll/rules', [FinanceController::class, 'parttimePayrollRules'])->middleware('require_pin');
    Route::put('finance/parttime-payroll/rules', [FinanceController::class, 'parttimePayrollRulesUpdate'])->middleware('require_pin');
    Route::get('finance/parttime-payroll/teacher-rules', [FinanceController::class, 'parttimePayrollTeacherRules'])->middleware('require_pin');
    Route::put('finance/parttime-payroll/teacher-rules', [FinanceController::class, 'parttimePayrollTeacherRulesUpdate'])->middleware('require_pin');
    Route::delete('finance/parttime-payroll/teacher-rules', [FinanceController::class, 'parttimePayrollTeacherRulesDelete'])->middleware('require_pin');
    // #767: part-time teacher rate cards (class-size-based rates) — 薪資費率，同屬敏感（#769 Phase C）。
    Route::get('part-time-rate-cards', [PartTimeRateCardController::class, 'index'])->middleware('require_pin');
    Route::post('part-time-rate-cards', [PartTimeRateCardController::class, 'store'])->middleware('require_pin');
    Route::put('part-time-rate-cards/{id}', [PartTimeRateCardController::class, 'update'])->whereNumber('id')->middleware('require_pin');
    Route::delete('part-time-rate-cards/{id}', [PartTimeRateCardController::class, 'destroy'])->whereNumber('id')->middleware('require_pin');
    Route::put('finance/parttime-payroll/admin-bonus', [\App\Http\Controllers\ParttimePayrollAdminBonusController::class, 'upsert'])->middleware('require_pin');
    Route::delete('finance/parttime-payroll/admin-bonus', [\App\Http\Controllers\ParttimePayrollAdminBonusController::class, 'destroy'])->middleware('require_pin');
    Route::get('finance/parttime-payroll/export', [FinanceController::class, 'parttimePayrollExport'])->middleware('require_pin');
    Route::get('finance/parttime-payroll/{teacherId}/sessions', [FinanceController::class, 'parttimePayrollSessions'])->whereNumber('teacherId')->middleware('require_pin');
    Route::post('finance/parttime-payroll/lock', [FinanceController::class, 'parttimePayrollLock'])->middleware('require_pin');
    Route::post('finance/parttime-payroll/reopen', [FinanceController::class, 'parttimePayrollReopen'])->middleware('require_pin');
    Route::post('backfill/register-subject-units', [BackfillController::class, 'registerSubjectUnits']);

    Route::get('alerts/tuition', [AlertController::class, 'tuition']);
    Route::post('accounting/bills/export', [\App\Http\Controllers\BillExportController::class, 'export']);
    Route::get('alerts/tuition-slip/{studentClassId}', [AlertController::class, 'tuitionSlipData']);
    Route::post('alerts/tuition-slip/{studentClassId}/send-to-parents', [AlertController::class, 'sendTuitionSlip'])->whereNumber('studentClassId');

    // ── Payment Reports (學收核銷) ──────────────────────────────
    Route::get('accounting/ledger', [AccountingController::class, 'ledger']);
    Route::get('accounting/monthly-roster', [\App\Http\Controllers\MonthlyRosterController::class, 'index']); // 月對帳表 (Founder 2026-11-17)
    // #3836: append-only billing notes. GET and POST only; there is deliberately no PUT/PATCH/DELETE.
    Route::get('accounting/notes', [\App\Http\Controllers\BillingNoteController::class, 'index']);
    Route::post('accounting/notes', [\App\Http\Controllers\BillingNoteController::class, 'store']);
    Route::get('accounting/contracts/{studentClass}/sessions', [\App\Http\Controllers\ContractSessionCoverageController::class, 'show']);
    // 帳務中心（tuition-collect）前端不掛 PIN 覆蓋層，避免整頁空白。
    // 收據流水／已結清與催繳、ledger 同頁，不可單獨 require_pin，否則 423 卻沒輸入框。
    Route::get('accounting/monthly-drafts', [AccountingController::class, 'monthlyDrafts']);
    Route::get('accounting/settled-courses', [AccountingController::class, 'settledCourses']);
    Route::post('accounting/courses/{id}/waive', [AccountingController::class, 'waiveCourse'])->whereNumber('id');
    Route::get('accounting/payments', [AccountingController::class, 'payments']);
    Route::get('accounting/payments/export', [AccountingController::class, 'paymentsExport']);
    Route::post('payment-reports/director-record', [PaymentReportController::class, 'directorRecord']);
    Route::post('payment-reports/director-record-batch', [PaymentReportController::class, 'directorRecordBatch']);
    // Founder GO 2026-10-21: 其實沒收，改成未繳 for a legacy-flag-only course (§只有舊「已收」標記).
    Route::post('payment-reports/legacy-flag-clear', [PaymentReportController::class, 'clearLegacyFlag']);
    Route::post('payment-reports/confirm-batch', [PaymentReportController::class, 'confirmBatch']);
    Route::get('payment-reports', [PaymentReportController::class, 'index']);
    Route::put('payment-reports/{id}/confirm', [PaymentReportController::class, 'confirm']);
    Route::put('payment-reports/{id}/reject', [PaymentReportController::class, 'reject']);
    Route::put('payment-reports/{id}/void', [PaymentReportController::class, 'void']);
    Route::get('payment-reports/{id}/receipt', [PaymentReportController::class, 'receipt']);
    Route::post('payment-reports/{id}/receipt/send-to-parents', [PaymentReportController::class, 'sendReceiptToParents'])
        ->whereNumber('id')->middleware('throttle:30,1');
    // #5113 (in-app #522): move a confirmed receipt to the correct bill (preview: true = read-only plan; otherwise apply).
    Route::get('payment-reports/{id}/reassign-targets', [\App\Http\Controllers\ReceiptReassignController::class, 'targets'])->whereNumber('id');
    Route::post('payment-reports/{id}/reassign', [\App\Http\Controllers\ReceiptReassignController::class, 'reassign'])->whereNumber('id');

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/sync', [NotificationController::class, 'sync']);
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{notificationId}/read', [NotificationController::class, 'markRead']);
    Route::post('notifications/{notificationId}/tuition-paid', [NotificationController::class, 'markTuitionPaid']);
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);

    // Action Inbox (B-lite + D): read-model only — aggregates Notifications + open leave workflows.
    Route::get('action-inbox', [ActionInboxController::class, 'index']);
    Route::get('action-inbox/count', [ActionInboxController::class, 'count']);
    Route::get('action-inbox/cases/{id}', [ActionInboxController::class, 'showCase'])->whereNumber('id');

    Route::get('exception-workflows', [ExceptionWorkflowController::class, 'index']);
    Route::get('exception-workflows/{id}', [ExceptionWorkflowController::class, 'show'])->whereNumber('id');
    Route::post('exception-workflows/{id}/generate-candidates', [ExceptionWorkflowController::class, 'generateCandidates'])->whereNumber('id');
    Route::post('exception-workflows/{id}/confirm-candidate', [ExceptionWorkflowController::class, 'confirmCandidate'])->whereNumber('id');
    Route::post('exception-workflows/{id}/waive', [ExceptionWorkflowController::class, 'waive'])->whereNumber('id');
    Route::post('exception-workflows/{id}/reject', [ExceptionWorkflowController::class, 'reject'])->whereNumber('id');

    Route::get('temp-rfid', [TempRfidController::class, 'show']);
    Route::post('temp-rfid/consume', [TempRfidController::class, 'consume']);

    Route::get('recent-unknown-rfids', [PendingSwipeController::class, 'recentUnknownRfids']);
    Route::get('pending-swipes', [PendingSwipeController::class, 'index']);
    Route::post('pending-swipes/{pendingSwipe}/assign-student', [PendingSwipeController::class, 'assignStudent']);
    Route::post('pending-swipes/{pendingSwipe}/match', [PendingSwipeController::class, 'match']);
    Route::delete('pending-swipes/{pendingSwipe}', [PendingSwipeController::class, 'destroy']);

});
