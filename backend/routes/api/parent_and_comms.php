<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 3): leave-cases teacher stage, teacher profiles/branches, parent portal/feedback/study/exams, LINE/Telegram messaging, and staff chat.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BindingRequestController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\LearningRecordFeedbackController;
use App\Http\Controllers\LineWebhookController;
use App\Http\Controllers\ParentExamResultController;
use App\Http\Controllers\ParentFeedbackController;
use App\Http\Controllers\ParentPortalController;
use App\Http\Controllers\ParentStudyTaskController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SystemTrustController;
use App\Http\Controllers\TeacherBranchController;
use App\Http\Controllers\TelegramBindCodeController;
use App\Http\Controllers\TelegramBindingReviewController;

// #6224 v1: teacher stage of the parent leave case (own lessons; director/super_admin by campus).
Route::middleware(['role:teacher,director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('leave-cases/pending', [\App\Http\Controllers\LeaveTeacherStageController::class, 'teacherIndex']);
    Route::get('leave-cases/{id}/suggested-slots', [\App\Http\Controllers\LeaveTeacherStageController::class, 'teacherSuggestedSlots'])->whereNumber('id');
    Route::post('leave-cases/{id}/teacher-confirm', [\App\Http\Controllers\LeaveTeacherStageController::class, 'teacherConfirm'])->whereNumber('id');
});

// ── Teacher Management (Profiles) ────────────────────────────────
Route::middleware(['role:director', 'require_campus', 'require_password_change'])->group(function () {
    Route::post('profiles', [ProfileController::class, 'store']);
    Route::post('profiles/bulk-teachers', [ProfileController::class, 'bulkTeachers']);
    Route::post('profiles/{id}/reset-password', [ProfileController::class, 'resetPassword']);
    Route::put('profiles/{id}', [ProfileController::class, 'update']);
    Route::delete('profiles/{id}', [ProfileController::class, 'destroy']);
    // #4433: a pending campus link is decided by that campus's director (or super_admin).
    Route::post('profiles/{id}/campus-links/{campusId}/approve', [ProfileController::class, 'approveCampusLink'])->whereNumber('id')->whereNumber('campusId');
    Route::post('profiles/{id}/campus-links/{campusId}/reject', [ProfileController::class, 'rejectCampusLink'])->whereNumber('id')->whereNumber('campusId');

    Route::get('teacher_branches', [TeacherBranchController::class, 'index']);
    Route::post('teacher_branches', [TeacherBranchController::class, 'store']);
    Route::delete('teacher_branches', [TeacherBranchController::class, 'destroy']);
});

// (pay-report public endpoints removed — reconciliation is now director-only)

// PRD-B: rate-limit parent login to mitigate credential stuffing (5 attempts/10min per IP).
Route::post('parent/login', [ParentPortalController::class, 'login'])
    ->middleware('throttle:5,10');
Route::post('parent/telegram-bind-code', [TelegramBindCodeController::class, 'issue'])
    ->middleware('throttle:5,10');
// PB-06 (#1442): authenticated in the controller by the encrypted ticket from the parent's own LINE chat.
Route::get('parent/binding-requests', [BindingRequestController::class, 'parentShow'])->middleware('throttle:60,1');
Route::post('parent/binding-requests', [BindingRequestController::class, 'parentStore'])->middleware('throttle:20,1');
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
