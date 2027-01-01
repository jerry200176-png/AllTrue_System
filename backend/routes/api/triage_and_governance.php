<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 3): schedule discrepancies, bug reports, read-only AI triage token endpoints, admin triage/POP client controls, duplicate sessions P2 review, and W31 parent bindings.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdminDuplicateSessionController;
use App\Http\Controllers\BindingController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\ClassSessionController;
use App\Http\Controllers\PopInappApiClientController;
use App\Http\Controllers\ScheduleDiscrepancyController;
use App\Http\Controllers\StudentClassLookupController;
use App\Http\Controllers\TriageBillingSnapshotController;
use App\Http\Controllers\TriageBugReportController;
use App\Http\Controllers\TriageContractLinkController;
use App\Http\Controllers\TriageFulltimePayrollController;
use App\Http\Controllers\TriageTokenController;

// ── Schedule Discrepancies (課表回報管理) ─────────────────────────────────
// FR-008: Routes were accidentally removed by Claude Code on 2026-04-17. Re-added here.
// NOTE: Static paths (/my, /summary, /active-for-session) MUST be registered before the
// dynamic path (/{id}) to prevent Laravel's router from treating them as model IDs.
Route::middleware(['role:director,teacher', 'require_campus', 'require_password_change'])->group(function () {
    Route::post('schedule-discrepancies', [ScheduleDiscrepancyController::class, 'store']);
    Route::post('schedule-discrepancies/{id}/withdraw', [ScheduleDiscrepancyController::class, 'withdraw']);
    Route::get('schedule-discrepancies/my', [ScheduleDiscrepancyController::class, 'mine']);
    Route::get('schedule-discrepancies/active-for-session', [ScheduleDiscrepancyController::class, 'activeForSession']);
});
Route::middleware(['role:director', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('schedule-discrepancies', [ScheduleDiscrepancyController::class, 'index']);
    Route::get('schedule-discrepancies/summary', [ScheduleDiscrepancyController::class, 'summary']);
    Route::put('schedule-discrepancies/{id}', [ScheduleDiscrepancyController::class, 'updateStatus']);
    Route::get('reports/teacher-learning-fill-rates', [ClassSessionController::class, 'directorTeacherLearningFillRates']);
});

// ── Bug Reports (director + teacher: submit & view own; super_admin: branch queue + status) ──
Route::middleware(['role:director,teacher', 'require_campus', 'require_password_change'])->group(function () {
    Route::post('bugs', [BugReportController::class, 'store'])->middleware('throttle:bug-report');
    Route::get('bugs', [BugReportController::class, 'index']);
    Route::get('bugs/unread-badge', [BugReportController::class, 'unreadBadge']);
    Route::get('bugs/open-on-page', [BugReportController::class, 'openOnPage']);
    Route::get('bugs/{id}', [BugReportController::class, 'show']);
    Route::post('bugs/{id}/comments', [BugReportController::class, 'addComment'])->middleware('throttle:bug-comment');
    Route::post('bugs/{id}/reporter-verify', [BugReportController::class, 'reporterVerify'])->middleware('throttle:bug-comment');
});
Route::middleware(['super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::post('bugs/{id}/status', [BugReportController::class, 'updateStatus']);
    Route::patch('bugs/{id}/comments/{commentId}/visibility', [BugReportController::class, 'updateCommentVisibility']);
    Route::post('bugs/mark-inbox-seen', [BugReportController::class, 'markInboxSeen']);
});

// ── Read-only AI triage token (config/triage_tokens.php; Founder GO 2026-10-13) ──
// GET only. RestrictAccessTokenScope closes every other route to the token.
Route::middleware(['triage_token', 'throttle:120,1'])->prefix('triage')->group(function () {
    Route::get('bug-reports', [TriageBugReportController::class, 'index'])->name('triage.bug-reports.index');
    Route::get('bug-reports/{id}', [TriageBugReportController::class, 'show'])
        ->whereNumber('id')->name('triage.bug-reports.show');
    Route::get('bug-reports/{id}/attachments/{attachmentId}', [TriageBugReportController::class, 'attachment'])
        ->whereNumber(['id', 'attachmentId'])->name('triage.bug-reports.attachment');
    // #4100: ONE super-admin-linked contract of an open report; triage_tokens.billing_snapshot_enabled (default off, 待 Founder 核准).
    Route::get('student-classes/{id}/billing-snapshot', [TriageBillingSnapshotController::class, 'show'])
        ->whereNumber('id')->name('triage.student-classes.billing-snapshot');
    // Founder GO 2026-11-15: the 正職薪資要件 report of ONE campus and month, IDs and numbers only; triage_tokens.fulltime_payroll_enabled.
    // Each call recomputes a whole campus-month, so it has its own, much lower limit than the group's (own
    // prefix: without one it would share the group's counter and count every call twice).
    Route::get('fulltime-payroll', [TriageFulltimePayrollController::class, 'show'])->middleware('throttle:20,1,triage-payroll')->name('triage.fulltime-payroll.report');
    Route::get('fulltime-campus-hours', [TriageFulltimePayrollController::class, 'campusHours'])->middleware('throttle:20,1,triage-payroll')->name('triage.fulltime-payroll.campus-hours');
    // Founder GO 2026-11-16: rows of the business tables, numbers / dates / status codes only (no names, phones, notes or
    // credentials; sign-in tables unreachable); triage_tokens.db_read_enabled. Own, lower rate limit.
    // Founder GO 2026-11-27: school names + head counts of ONE campus and its 段考 periods; triage_tokens.school_names_enabled.
    Route::get('school-names', [\App\Http\Controllers\TriageSchoolNamesController::class, 'show'])->middleware('throttle:20,1,triage-schools')->name('triage.school-names');
    Route::middleware('throttle:60,1,triage-db')->group(function () {
        Route::get('db', [\App\Http\Controllers\TriageDbReadController::class, 'tables'])->name('triage.db.tables');
        Route::get('db/{table}', [\App\Http\Controllers\TriageDbReadController::class, 'rows'])->where('table', '[A-Za-z0-9_]+')->name('triage.db.rows');
        // Read-only: whether the one reviewed settled-receipt correction still matches its evidence (line numbers only).
        Route::get('settled-receipt-check', [\App\Http\Controllers\TriageDbReadController::class, 'settledReceiptCheck'])->name('triage.settled-receipt-check');
    });
});
Route::middleware(['super_admin', 'require_password_change'])->group(function () {
    Route::get('admin/triage-tokens', [TriageTokenController::class, 'index']);
    Route::post('admin/triage-tokens', [TriageTokenController::class, 'store']);
    Route::delete('admin/triage-tokens/{id}', [TriageTokenController::class, 'destroy'])->whereNumber('id');
    // ADR-POP-015 §3: pop_inapp_agent POP requester credential (draft + dry-run of in-app operations only).
    Route::get('admin/pop-inapp-agent-clients', [PopInappApiClientController::class, 'index']);
    Route::post('admin/pop-inapp-agent-clients', [PopInappApiClientController::class, 'store']);
    Route::delete('admin/pop-inapp-agent-clients/{id}', [PopInappApiClientController::class, 'destroy'])->whereNumber('id');
    // #4100: link ONE open report to ONE contract for the triage billing snapshot (session only; never the token).
    Route::post('admin/triage-contract-links', [TriageContractLinkController::class, 'store']);
    Route::delete('admin/triage-contract-links/{id}', [TriageContractLinkController::class, 'destroy'])->whereNumber('id');
    // #3868: readable rows for engineering contract ids (read-only, <= 50 ids, audited).
    Route::get('admin/student-classes/lookup', [StudentClassLookupController::class, 'index']);
    // #6627: super_admin-only dry-run-by-default resolution for manual_review duplicate-session groups.
    Route::post('admin/duplicate-sessions/p2-review/{groupId}/manual-resolve', [AdminDuplicateSessionController::class, 'manualResolveP2Review']);
    Route::post('admin/duplicate-sessions/p2-review/{groupId}/manual-resolve/undo', [AdminDuplicateSessionController::class, 'undoManualResolveP2Review']);
    // #6665: head-office corrections of held lessons, previews by default.
    Route::post('admin/lessons/keep-one', [\App\Http\Controllers\ClassSessionHqCorrectionController::class, 'keepOne']);
    Route::post('admin/lessons/{id}/move-from-waived', [\App\Http\Controllers\ClassSessionHqCorrectionController::class, 'moveFromWaived'])->whereNumber('id');
    Route::post('admin/lessons/{id}/move-from-waived/undo', [\App\Http\Controllers\ClassSessionHqCorrectionController::class, 'undoMoveFromWaived'])->whereNumber('id');
    Route::post('admin/lessons/{id}/return-cancelled-debit', [\App\Http\Controllers\ClassSessionHqCorrectionController::class, 'returnCancelledDebit'])->whereNumber('id');
    Route::post('admin/lessons/{id}/return-cancelled-debit/undo', [\App\Http\Controllers\ClassSessionHqCorrectionController::class, 'undoReturnCancelledDebit'])->whereNumber('id');
});

// ── Duplicate Sessions P2 Review (director + super_admin) ──
Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('admin/duplicate-sessions/p2-review', [AdminDuplicateSessionController::class, 'p2Review']);
    Route::patch('admin/duplicate-sessions/p2-review/{groupId}', [AdminDuplicateSessionController::class, 'patchP2Review']);
});

// ── W31 Parent Binding Management ──
Route::middleware(['require_auth', 'role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('bindings', [BindingController::class, 'index']);
    Route::get('bindings/metrics', [BindingController::class, 'metrics']);
    Route::get('bindings/stats', [BindingController::class, 'stats']);
    Route::get('bindings/{id}', [BindingController::class, 'show'])->whereNumber('id');
    Route::post('bindings', [BindingController::class, 'store']);
    Route::delete('bindings/{id}', [BindingController::class, 'destroy'])->whereNumber('id');
    // PB-06 (#1442): parents' own requests, decided by their campus.
    Route::get('binding-requests', [\App\Http\Controllers\BindingRequestController::class, 'index']);
    Route::get('binding-requests/pending-count', [\App\Http\Controllers\BindingRequestController::class, 'pendingCount']);
    Route::post('binding-requests/students', [\App\Http\Controllers\BindingRequestController::class, 'students']);
    Route::post('binding-requests/review', [\App\Http\Controllers\BindingRequestController::class, 'review']);
});
