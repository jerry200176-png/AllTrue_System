<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617): parent portal, parent feedback, LINE payment copy, chat, schedule discrepancies, bug reports.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\LearningRecordFeedbackController;
use App\Http\Controllers\ParentFeedbackController;
use App\Http\Controllers\ParentPortalController;
use App\Http\Controllers\ParentStudyTaskController;
use App\Http\Controllers\ParentExamResultController;
use App\Http\Controllers\LineWebhookController;
use App\Http\Controllers\TelegramBindCodeController;
use App\Http\Controllers\TelegramBindingReviewController;
use App\Http\Controllers\ClassSessionController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\ScheduleDiscrepancyController;
use App\Http\Controllers\SystemTrustController;

// (pay-report public endpoints removed — reconciliation is now director-only)

// PRD-B: rate-limit parent login to mitigate credential stuffing (5 attempts/10min per IP).
Route::post('parent/login', [ParentPortalController::class, 'login'])
    ->middleware('throttle:5,10');
Route::post('parent/telegram-bind-code', [TelegramBindCodeController::class, 'issue'])
    ->middleware('throttle:5,10');
Route::get('parent/dashboard', [ParentPortalController::class, 'dashboard']);
Route::post('parent/switch-student', [ParentPortalController::class, 'switchStudent']);
Route::post('parent/sessions/{sessionId}/leave', [ParentPortalController::class, 'requestLeave']);
Route::get('parent/leave-cases/{id}/slots', [\App\Http\Controllers\LeaveTeacherStageController::class, 'parentSlots'])->whereNumber('id');
Route::post('parent/leave-cases/{id}/pick', [\App\Http\Controllers\LeaveTeacherStageController::class, 'parentPick'])->whereNumber('id');
Route::post('parent/events', [ParentPortalController::class, 'recordParentEvent']);
Route::get('parent/notification-preferences', [ParentPortalController::class, 'getNotificationPreferences']);
Route::put('parent/notification-preferences', [ParentPortalController::class, 'setNotificationPreferences'])
    ->middleware('throttle:20,1');
Route::get('parent/system-trust-summary', [SystemTrustController::class, 'parentSummary']);
Route::get('parent/learning-records/{learningRecord}/feedback', [LearningRecordFeedbackController::class, 'parentShow']);
Route::put('parent/learning-records/{learningRecord}/feedback', [LearningRecordFeedbackController::class, 'parentUpsert'])
    ->middleware('throttle:20,1');
Route::post('parent/learning-records/{learningRecord}/feedback/reply', [LearningRecordFeedbackController::class, 'parentReply'])
    ->middleware('throttle:20,1');

// ── Parent: billing history (#401) ──────────────────────────────────
Route::get('parent/billing-history', [ParentPortalController::class, 'billingHistory']);

// ── Parent: this week's study tasks, read only (#5269 step 4; scoping in the controller docblock) ──
Route::get('parent/study-tasks', [ParentStudyTaskController::class, 'week'])->middleware('throttle:60,1');

// ── Parent: 段考分數和老師的話, closed rounds only, read only (scoping in the controller docblock) ──
Route::get('parent/exam-results', [ParentExamResultController::class, 'index'])->middleware('throttle:60,1');
// #6225: family fills in 段考 scores (same row the teacher uses; never overwrites another source).
Route::get('parent/exam-reportable', [ParentExamResultController::class, 'reportable'])->middleware('throttle:60,1');
Route::post('parent/exam-rounds/{examRound}/self-report', [ParentExamResultController::class, 'report'])->middleware('throttle:30,1');

// ── Parent: 家長建議回饋（parent token 驗證在 Controller 內）────────────────
Route::post('parent/feedback', [ParentFeedbackController::class, 'store'])
    ->middleware('throttle:20,1');

// ── Super Admin: 家長回饋管理 ─────────────────────────────────────────────
Route::middleware(['super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('parent-feedback/unread-count', [ParentFeedbackController::class, 'unreadCount']);
    Route::get('parent-feedback', [ParentFeedbackController::class, 'index']);
    Route::post('parent-feedback/{id}/mark-read', [ParentFeedbackController::class, 'markRead']);
});

// ── Teacher/Director: 家長回饋 inbox + 回覆 (#409, #410) ─────────────────
// 安全收斂：原本這四個端點在任何 role/require_campus 群組之外，僅有全域 AttachAuthUser，
// 等同未強制認證/授權。改納入 role:teacher,director,super_admin + require_campus，
// 移除未認證即可呼叫的暴露；controller 另以 feedback row 的 student/campus
// 驗證 teacher ownership 與 director campus scope（TD-056 / PR #1056）。
Route::middleware(['role:teacher,director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('parent-feedback/for-teacher', [ParentFeedbackController::class, 'forTeacher']);
    Route::post('parent-feedback/{id}/read', [ParentFeedbackController::class, 'markReadByTeacher']);
    Route::post('parent-feedback/{id}/reply', [ParentFeedbackController::class, 'reply']);
    Route::get('parent-feedback/{id}/replies', [ParentFeedbackController::class, 'replies']);
});

// ── Director: payment message for LINE copy ──────────────────────────
// require_campus: these act on one campus's LINE channel or students, so a director without a campus has nothing here.
Route::middleware(['role:director', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('parent/payment-message/{studentId}', [ParentPortalController::class, 'paymentMessage']);
    Route::post('parent/payment-message/{studentId}/send', [ParentPortalController::class, 'sendPaymentMessage']);
    Route::get('line/status', [LineWebhookController::class, 'status']);
    Route::get('telegram/bindings', [TelegramBindingReviewController::class, 'index']);
    Route::post('telegram/bindings/unbind', [TelegramBindingReviewController::class, 'unbind']);
    Route::post('line/settings', [LineWebhookController::class, 'saveSettings']);
    Route::get('line/notify-settings', [LineWebhookController::class, 'notifySettings']);
    Route::put('line/notify-settings', [LineWebhookController::class, 'saveNotifySettings']);
});

// ── Chat (director + teacher) ─────────────────────────────────────
Route::middleware(['role:director,teacher', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('chat/threads', [ChatController::class, 'threads']);
    Route::post('chat/threads/dm', [ChatController::class, 'createDm']);
    Route::post('chat/threads/group', [ChatController::class, 'createGroup']);
    Route::get('chat/threads/{threadId}/messages', [ChatController::class, 'messages']);
    Route::post('chat/threads/{threadId}/messages', [ChatController::class, 'sendMessage']);
    Route::post('chat/threads/{threadId}/attachments', [ChatController::class, 'uploadAttachment']);
    Route::get('chat/threads/{threadId}/messages/{messageId}/attachment-url', [ChatController::class, 'attachmentUrl'])
        ->whereNumber(['threadId', 'messageId']);
    Route::post('chat/threads/{threadId}/read', [ChatController::class, 'markRead']);
    Route::delete('chat/threads/{threadId}', [ChatController::class, 'deleteThread']);
    Route::get('chat/threads/{threadId}/members', [ChatController::class, 'getMembers']);
    Route::patch('chat/threads/{threadId}', [ChatController::class, 'updateThread']);
    Route::post('chat/threads/{threadId}/members', [ChatController::class, 'addMembers']);
    Route::delete('chat/threads/{threadId}/members/{userId}', [ChatController::class, 'removeMember']);
    Route::post('chat/threads/{threadId}/leave', [ChatController::class, 'leaveThread']);
    Route::post('chat/threads/{threadId}/transfer-owner', [ChatController::class, 'transferOwner']);
    Route::post('chat/threads/{threadId}/pin', [ChatController::class, 'pinThread']);
    Route::post('chat/threads/{threadId}/typing', [ChatController::class, 'typing']);
    Route::delete('chat/messages/{messageId}', [ChatController::class, 'deleteMessage']);
    Route::get('chat/unread-count', [ChatController::class, 'unreadCount']);
});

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
