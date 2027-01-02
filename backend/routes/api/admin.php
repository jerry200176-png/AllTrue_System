<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 1): super-admin, GitHub issues, admissions, announcements.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdminCampusController;
use App\Http\Controllers\BusinessDigestController;
use App\Http\Controllers\AdminRoutingRuleController;
use App\Http\Controllers\ParentPortalTestFixtureController;
use App\Http\Controllers\ResetDataController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\TeacherDuplicateController;
use App\Http\Controllers\BranchHealthController;
use App\Http\Controllers\AdminReconcileController;
use App\Http\Controllers\GitHubIssueController;
use App\Http\Controllers\AdmissionInquiryController;
use App\Http\Controllers\TrialHoldController;

// ── Super Admin only: 清空課程／學生／老師（保留 super_admin）────────────────
Route::post('admin/reset-data', ResetDataController::class)->middleware(['role:director', 'require_password_change']);

// ── Super Admin: 分校管理 CRUD ───────────────────────────────────────────────
Route::middleware(['role:super_admin'])->group(function () {
    Route::get('admin/business-digest', [BusinessDigestController::class, 'index']);
    Route::get('accounting/bill-corrections', [\App\Http\Controllers\BillCorrectionLogController::class, 'index']); // 更正帳單 history for HQ
    Route::get('admin/branch-health', [BranchHealthController::class, 'index']);
    Route::get('admin/parent-message-weeks', \App\Http\Controllers\ParentMessageWeeksController::class); // #6440
    Route::get('admin/campuses', [AdminCampusController::class, 'index']);
    Route::get('admin/campuses/{id}/reader-status', [AdminCampusController::class, 'readerStatus'])->whereNumber('id');
    Route::post('admin/campuses', [AdminCampusController::class, 'store']);
    Route::put('admin/campuses/{id}', [AdminCampusController::class, 'update'])->whereNumber('id');
    Route::delete('admin/campuses/{id}', [AdminCampusController::class, 'destroy'])->whereNumber('id');
    // #5776: partner campuses (a course billed at one may be taught at the other); super_admin only, audited.
    Route::get('system/settings/campus-partners', [\App\Http\Controllers\CampusPartnerSettingController::class, 'show']);
    Route::put('system/settings/campus-partners', [\App\Http\Controllers\CampusPartnerSettingController::class, 'update']);

    // CRDE Phase 4 — immutable versioned routing store (create-version-only, never overwrite).
    Route::get('admin/routing-rules', [AdminRoutingRuleController::class, 'index']);
    Route::post('admin/routing-rules/versions', [AdminRoutingRuleController::class, 'store']);
    Route::post('admin/routing-rules/versions/{version}/publish', [AdminRoutingRuleController::class, 'publish'])->whereNumber('version');
    Route::get('admin/routing-rules/check', [AdminRoutingRuleController::class, 'check']);

    // ── Nightly Reconcile ──
    Route::get('admin/reconcile/latest', [AdminReconcileController::class, 'latest']);
    Route::get('admin/reconcile/latest/rows', [AdminReconcileController::class, 'rows']);
    Route::get('admin/reconcile', [AdminReconcileController::class, 'index']);
    // 帳務中心重整 G2 (Founder 2026-11-16): billing data-quality scoreboard, counts per campus, read-only.
    Route::get('admin/billing-data-quality', [\App\Http\Controllers\BillingDataQualityController::class, 'index']);
    // 帳務中心重整 G3: what AI read (triage token) and which governed data operations were requested, last 30 days.
    Route::get('admin/ai-activity', [\App\Http\Controllers\AiActivityController::class, 'index']);
    Route::get('admin/assistant-model-usage', [\App\Http\Controllers\ScheduleSentenceController::class, 'usage']); // #6468

    // ── Bug Reports (admin) ──
    Route::get('admin/bug-reports', [BugReportController::class, 'index']);

    // ── R99 (in-app #219/#223) root-cause prevention: duplicate teacher accounts ──
    Route::get('admin/teachers/duplicates', [TeacherDuplicateController::class, 'index']);
    Route::post('admin/teachers/merge-preview', [TeacherDuplicateController::class, 'preview']);
    Route::post('admin/teachers/merge', [TeacherDuplicateController::class, 'merge']);

    // Explicit privileged QA path. Test tenant rows never enter ordinary
    // campus/student selectors or operational workflows.
    Route::middleware(['require_auth', 'role:super_admin', 'require_password_change'])->prefix('admin/qa')->group(function () {
        Route::post('parent-fixture', [ParentPortalTestFixtureController::class, 'ensure']);
        Route::post('parent-fixture/session', [ParentPortalTestFixtureController::class, 'session']);
    });
});

// ── GitHub Issues (director + super_admin) ──
Route::middleware(['role:director,super_admin', 'require_password_change'])->group(function () {
    Route::get('github/issues', [GitHubIssueController::class, 'index']);
});

Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    // #6468: a sentence the assistant's rules did not understand, read by a model that gets no name. Writes nothing.
    Route::post('schedule-sentence/parse', [\App\Http\Controllers\ScheduleSentenceController::class, 'parse']);
    Route::get('admission-inquiries', [AdmissionInquiryController::class, 'index']);
    Route::get('admission-inquiries/{admissionInquiry}', [AdmissionInquiryController::class, 'show'])->whereNumber('admissionInquiry');
    Route::post('admission-inquiries/{admissionInquiry}/claim', [AdmissionInquiryController::class, 'claim'])->whereNumber('admissionInquiry');
    Route::post('admission-inquiries/{admissionInquiry}/follow-up', [AdmissionInquiryController::class, 'followUp'])->whereNumber('admissionInquiry');
    Route::post('admission-inquiries/{admissionInquiry}/contact', [AdmissionInquiryController::class, 'contact'])->whereNumber('admissionInquiry');
    Route::post('admission-inquiries/{admissionInquiry}/trial', [AdmissionInquiryController::class, 'scheduleTrial'])->whereNumber('admissionInquiry');
    Route::post('admission-inquiries/{admissionInquiry}/trial-result', [AdmissionInquiryController::class, 'recordResult'])->whereNumber('admissionInquiry');
    Route::post('admission-inquiries/{admissionInquiry}/enroll', [AdmissionInquiryController::class, 'linkEnrollment'])->whereNumber('admissionInquiry');
    // 試聽暫留 (in-app #575): reserve a teacher's slot for a trial before the student exists.
    Route::get('trial-holds', [TrialHoldController::class, 'index']);
    Route::post('trial-holds', [TrialHoldController::class, 'store']);
    Route::post('trial-holds/{trialHold}/cancel', [TrialHoldController::class, 'cancel'])->whereNumber('trialHold');
    Route::post('admission-inquiries/{admissionInquiry}/lost', [AdmissionInquiryController::class, 'markLost'])->whereNumber('admissionInquiry');
    // 公告發布 (#3922 item 5): staff write what the parent portal dashboard already reads. No hard delete.
    Route::get('announcements', [\App\Http\Controllers\AnnouncementController::class, 'index']);
    Route::get('announcements/students', [\App\Http\Controllers\AnnouncementController::class, 'students']);
    Route::post('announcements', [\App\Http\Controllers\AnnouncementController::class, 'store']);
    Route::put('announcements/{announcement}', [\App\Http\Controllers\AnnouncementController::class, 'update'])->whereNumber('announcement');
    Route::post('announcements/{announcement}/deactivate', [\App\Http\Controllers\AnnouncementController::class, 'deactivate'])->whereNumber('announcement');
    Route::post('announcements/{announcement}/activate', [\App\Http\Controllers\AnnouncementController::class, 'activate'])->whereNumber('announcement');
});
