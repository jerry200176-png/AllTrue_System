<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617): exam rounds, learning plans, study tasks, adoption metrics, POP control plane, teacher profiles.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TeacherBranchController;
use App\Http\Controllers\AdoptionInsightsController;
use App\Http\Controllers\SystemTrustController;
use App\Http\Controllers\DirectorOperationsTrustController;
use App\Http\Controllers\DirectorTodaySessionsController;
use App\Http\Controllers\ExamRoundController;
use App\Http\Controllers\CurriculumTemplateController;
use App\Http\Controllers\StudentLearningPlanController;
use App\Http\Controllers\StudentStudyTaskBulkController;
use App\Http\Controllers\StudentStudyTaskController;
use App\Http\Controllers\StudentPlanUnitLessonController;
use App\Http\Controllers\SchoolExamPeriodController;
use App\Http\Controllers\SchoolMergeController;
use App\Http\Controllers\PopOperationController;

Route::middleware(['role:director,teacher,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('exam-rounds', [ExamRoundController::class, 'index']);
    Route::get('exam-rounds/{examRound}', [ExamRoundController::class, 'show'])->whereNumber('examRound');
    Route::get('exam-rounds/{examRound}/students', [ExamRoundController::class, 'students'])->whereNumber('examRound');
    Route::get('exam-rounds/{examRound}/history', [ExamRoundController::class, 'history'])->whereNumber('examRound');
    Route::get('exam-periods/schools', [SchoolExamPeriodController::class, 'schools']);
    Route::get('school-names', [SchoolMergeController::class, 'names']);
    Route::get('exam-periods', [SchoolExamPeriodController::class, 'index']);
    Route::get('curriculum-templates', [CurriculumTemplateController::class, 'index']);
    Route::get('curriculum-templates/{template}', [CurriculumTemplateController::class, 'show'])->whereNumber('template');
    Route::get('students/{student}/exam-periods', [SchoolExamPeriodController::class, 'forStudent'])->whereNumber('student');
    // #4970 step 4a: 學習計畫. Teachers read visible courses, write only their own (checked in the controller).
    Route::get('students/{student}/learning-plans', [StudentLearningPlanController::class, 'index'])->whereNumber('student');
    Route::post('students/{student}/learning-plans', [StudentLearningPlanController::class, 'store'])->whereNumber('student');
    Route::patch('learning-plans/{plan}', [StudentLearningPlanController::class, 'update'])->whereNumber('plan');
    Route::post('learning-plans/{plan}/recalculate', [StudentLearningPlanController::class, 'recalculate'])->whereNumber('plan');
    Route::patch('learning-plans/{plan}/units/{unit}', [StudentLearningPlanController::class, 'updateUnit'])->whereNumber(['plan', 'unit']);
    // #5269 step 1: 讀書任務. Same campus / teacher rules as the learning plans (checked in the controller).
    Route::get('students/{student}/study-tasks', [StudentStudyTaskController::class, 'index'])->whereNumber('student');
    Route::post('students/{student}/study-tasks', [StudentStudyTaskController::class, 'store'])->whereNumber('student');
    Route::patch('study-tasks/{task}', [StudentStudyTaskController::class, 'update'])->whereNumber('task');
    Route::delete('study-tasks/{task}', [StudentStudyTaskController::class, 'destroy'])->whereNumber('task');
    // #5269 step 3: 複製上週 / 套用到同班其他學生 (same write rule, checked in the controller).
    Route::get('students/{student}/study-classmates', [StudentStudyTaskBulkController::class, 'classmates'])->whereNumber('student');
    Route::post('students/{student}/study-tasks/copy-week', [StudentStudyTaskBulkController::class, 'copyWeek'])->whereNumber('student');
    Route::post('study-tasks/{task}/apply-to-students', [StudentStudyTaskBulkController::class, 'applyToClassmates'])->whereNumber('task');
    // #4970 step 5: 這堂上完的單元. Candidates for the evaluation form; sync runs after the evaluation was saved.
    Route::get('learning-plan-units/candidates', [StudentPlanUnitLessonController::class, 'candidates']);
    Route::put('learning-records/{learningRecord}/plan-units', [StudentPlanUnitLessonController::class, 'sync'])->whereNumber('learningRecord');
});

Route::middleware(['role:director,teacher', 'require_campus', 'require_password_change'])->group(function () {
    Route::post('exam-rounds/{examRound}/scores', [ExamRoundController::class, 'upsertScores'])->whereNumber('examRound');
});

Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::post('exam-rounds', [ExamRoundController::class, 'store']);
    Route::patch('exam-rounds/{examRound}', [ExamRoundController::class, 'update'])->whereNumber('examRound');
    Route::delete('exam-rounds/{examRound}', [ExamRoundController::class, 'destroy'])->whereNumber('examRound');
    Route::post('exam-rounds/{examRound}/restore', [ExamRoundController::class, 'restore'])->whereNumber('examRound');
    Route::get('school-merge/suggestions', [SchoolMergeController::class, 'suggestions']);
    Route::get('school-merge/history', [SchoolMergeController::class, 'history']);
    Route::post('school-merge', [SchoolMergeController::class, 'merge']);
    Route::post('school-merge/{requestId}/undo', [SchoolMergeController::class, 'undo']);
    Route::post('exam-periods', [SchoolExamPeriodController::class, 'store']);
    Route::patch('exam-periods/{period}', [SchoolExamPeriodController::class, 'update'])->whereNumber('period');
    Route::delete('exam-periods/{period}', [SchoolExamPeriodController::class, 'destroy'])->whereNumber('period');
    Route::post('curriculum-templates', [CurriculumTemplateController::class, 'store']);
    Route::post('curriculum-templates/outline', [CurriculumTemplateController::class, 'storeOutline']);
    Route::patch('curriculum-templates/{template}', [CurriculumTemplateController::class, 'update'])->whereNumber('template');
    Route::patch('curriculum-templates/{template}/outline', [CurriculumTemplateController::class, 'updateOutline'])->whereNumber('template');
    Route::put('curriculum-templates/{template}/units', [CurriculumTemplateController::class, 'replaceUnits'])->whereNumber('template');
    Route::post('curriculum-templates/{template}/archive', [CurriculumTemplateController::class, 'archive'])->whereNumber('template');
    Route::post('exam-rounds/{examRound}/publish', [ExamRoundController::class, 'publish'])->whereNumber('examRound');
    Route::post('exam-rounds/{examRound}/close', [ExamRoundController::class, 'close'])->whereNumber('examRound');
    Route::get('exam-rounds/{examRound}/progress', [ExamRoundController::class, 'progress'])->whereNumber('examRound');
});

Route::middleware(['role:director,teacher,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('adoption/task-tracker', [AdoptionInsightsController::class, 'taskTracker']);
    Route::get('adoption/activity-log', [AdoptionInsightsController::class, 'activityLog']);
    Route::get('adoption/weekly-metrics', [AdoptionInsightsController::class, 'weeklyMetrics']);
    Route::post('adoption/events', [AdoptionInsightsController::class, 'recordEvent']);
    Route::get('system/trust-summary', [SystemTrustController::class, 'summary']);
});

Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('director/operations-trust', [DirectorOperationsTrustController::class, 'show']);
    Route::get('director/today-sessions', DirectorTodaySessionsController::class);
    // POP control plane: draft/dry-run/approve only; execution remains Pi-local.
    Route::post('pop/operations/reviewed-paid-invoice-charge-alignment/preview', [PopOperationController::class, 'previewPaidInvoiceAlignment'])->middleware('throttle:20,1');
    Route::post('pop/operations/reviewed-settled-receipt-correction/preview', [PopOperationController::class, 'previewSettledReceiptCorrection'])->middleware('throttle:20,1');
    Route::post('pop/operations/{operationId}/draft', [PopOperationController::class, 'storeDraft'])->where('operationId', '[a-z0-9-]+');
    Route::post('pop/operations/requests/{requestId}/dry-run', [PopOperationController::class, 'dryRun'])->whereUuid('requestId');
    Route::post('pop/operations/requests/{requestId}/approvals', [PopOperationController::class, 'approve'])->whereUuid('requestId');
    Route::get('pop/operations/requests/{requestId}/status', [PopOperationController::class, 'status'])->whereUuid('requestId');
});

Route::middleware(['role:super_admin', 'require_campus', 'require_password_change'])->group(function () {
    Route::get('pop/operations/inapp-decline-reviews/{bugId}', [PopOperationController::class, 'pendingLoggedReview'])->whereNumber('bugId');
    Route::post('pop/operations/inapp-decline-reviews/{bugId}/approvals', [PopOperationController::class, 'approveLoggedReview'])->whereNumber('bugId')->middleware('throttle:20,1');
    Route::get('pop/operations/inapp-logged-reviews/{bugId}', [PopOperationController::class, 'pendingLoggedReview'])->whereNumber('bugId')->name('pop.logged-review');
    Route::post('pop/operations/inapp-logged-reviews/{bugId}/approvals', [PopOperationController::class, 'approveLoggedReview'])->whereNumber('bugId')->middleware('throttle:20,1')->name('pop.logged-approval');
    Route::get('pop/operations/reviewed-settled-package-retirement/preview', [PopOperationController::class, 'previewSettledPackageRetirement'])->middleware('throttle:20,1');
});

// Machine control-plane entrypoints only. A POP machine can submit and
// plan a request within its campus; approvals remain human dual approval.
Route::middleware(['pop_machine:pop:draft', 'role:pop_machine'])->group(function () {
    Route::post('pop/machine/operations/{operationId}/draft', [PopOperationController::class, 'storeMachineDraft'])->where('operationId', '[a-z0-9-]+');
    // A requester takes back its own unapproved proposal; nothing else can change through this route.
    Route::post('pop/machine/operations/requests/{requestId}/withdraw', [PopOperationController::class, 'machineWithdraw'])->whereUuid('requestId');
});
Route::middleware(['pop_machine:pop:dry-run', 'role:pop_machine'])->group(function () {
    Route::post('pop/machine/operations/requests/{requestId}/dry-run', [PopOperationController::class, 'machineDryRun'])->whereUuid('requestId');
});

Route::middleware(['super_admin', 'require_password_change'])->group(function () {
    Route::get('adoption/cross-branch-metrics', [AdoptionInsightsController::class, 'crossBranchMetrics']);
});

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
