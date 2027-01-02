<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 2): director + teacher core teaching, courses, packages, attendance, learning records, TrueFit, sessions, substitutes, schedules, and rooms.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ClassSessionController;
use App\Http\Controllers\ExamRoundController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\LearningRecordController;
use App\Http\Controllers\LearningRecordFeedbackController;
use App\Http\Controllers\LearningRecordTeacherCommentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\ScheduleAuditController;
use App\Http\Controllers\StudentClassController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\SubstituteController;
use App\Http\Controllers\TeacherLeaveController;
use App\Http\Controllers\TeacherTodaySessionsController;
use App\Http\Controllers\TeacherWorkSheetController;
use App\Http\Controllers\TrueFitController;

Route::middleware(['role:director,teacher', 'require_campus', 'require_password_change', 'refuse_terminal'])->group(function () {
    Route::get('global-search', [GlobalSearchController::class, 'index']);
    // #768 教學日誌漏交追蹤（主任看本校各老師、老師看自己）。
    Route::get('teaching-logs/missing', [\App\Http\Controllers\TeachingLogController::class, 'missing']);
    Route::get('students', [StudentController::class, 'index']);
    Route::get('students/{student}', [StudentController::class, 'show']);
    Route::get('students/{student}/active-courses', [StudentController::class, 'activeCourses']);
    Route::get('students/{student}/recent-held-lessons', [StudentController::class, 'recentHeldLessons'])
        ->whereNumber('student')->middleware('role:director,super_admin');
    Route::get('students/{student}/learning-timeline', [\App\Http\Controllers\LearningRecordStudentTimelineController::class, 'show'])->whereNumber('student');
    Route::get('profiles', [ProfileController::class, 'index']);
    // Alias: /api/v1/teachers → profiles filtered to type=T
    Route::get('teachers', function (\Illuminate\Http\Request $req) {
        $req->merge(['role' => 'teacher']);
        return app(\App\Http\Controllers\ProfileController::class)->index($req);
    });

    Route::get('subjects', [SubjectController::class, 'index']);

    Route::get('student-classes/session-dates', [StudentClassController::class, 'sessionDates']);
    // Contract terms and money are the director's (super admin passes every role check). A teacher keeps the reads,
    // 加課 and pause of an own course; the routes marked role:director below refuse a teacher at the door.
    Route::post('student-classes/session-dates', [StudentClassController::class, 'sessionDates']);
    Route::post('student-classes/sync', [StudentClassController::class, 'sync'])->middleware('role:director');
    Route::get('student-classes', [StudentClassController::class, 'index']);
    Route::post('student-classes', [StudentClassController::class, 'store'])->middleware('role:director');
    Route::get('student-classes/{studentClass}/editability', [StudentClassController::class, 'editability']);
    Route::get('student-classes/{studentClass}/package-conversion-preview', [\App\Http\Controllers\CoursePackageController::class, 'conversionPreview']);
    Route::post('student-classes/{studentClass}/convert-to-package', [\App\Http\Controllers\CoursePackageController::class, 'convertToPackage'])->middleware('role:director');
    Route::get('student-classes/{studentClass}', [StudentClassController::class, 'show']);
    Route::put('student-classes/{studentClass}', [StudentClassController::class, 'update'])->middleware('role:director');
    Route::post('student-classes/{studentClass}/confirm-payment', [StudentClassController::class, 'confirmPayment'])->middleware('role:director');
    Route::post('student-classes/{studentClass}/renewal-preview', [StudentClassController::class, 'renewalPreview'])->middleware('role:director');
    Route::post('student-classes/{studentClass}/renewal-confirm', [StudentClassController::class, 'renewalConfirm'])->middleware('role:director');
    Route::post('student-classes/{studentClass}/purchase-batch', [StudentClassController::class, 'purchaseBatch'])->middleware('role:director');
    Route::post('student-classes/{studentClass}/convert-trial', [StudentClassController::class, 'convertTrial'])->middleware('role:director');
    Route::post('student-classes/{studentClass}/renew-monthly', [StudentClassController::class, 'renewMonthly'])->middleware('role:director');
    Route::get('student-classes/{studentClass}/invoices', [StudentClassController::class, 'invoices']);
    Route::post('student-classes/{studentClass}/add-session', [StudentClassController::class, 'addSession']);
    Route::post('student-classes/{studentClass}/add-session/check', [StudentClassController::class, 'checkAddSession']);
    Route::post('student-classes/{studentClass}/pause', [StudentClassController::class, 'togglePause']);
    Route::post('student-classes/{studentClass}/transfer-sessions', [StudentClassController::class, 'transferSessions'])->middleware('role:director');
    Route::delete('student-classes/{studentClass}', [StudentClassController::class, 'destroy'])->middleware('role:director');

    // Course Continuity (#1382) — group link without physical merge
    Route::get('course-contract-groups', [\App\Http\Controllers\CourseContractGroupController::class, 'index']);
    Route::post('course-contract-groups', [\App\Http\Controllers\CourseContractGroupController::class, 'store'])->middleware('role:director');
    Route::post('course-contract-groups/{id}/members', [\App\Http\Controllers\CourseContractGroupController::class, 'addMember'])->whereNumber('id')->middleware('role:director');
    Route::delete('course-contract-groups/{id}/members/{memberId}', [\App\Http\Controllers\CourseContractGroupController::class, 'unlinkMember'])
        ->whereNumber('id')->whereNumber('memberId')->middleware('role:director');

    // Course packages (multi-subject shared session pool)
    Route::get('course-packages', [\App\Http\Controllers\CoursePackageController::class, 'index']);
    Route::post('course-packages/create-multi-subject', [\App\Http\Controllers\CoursePackageController::class, 'createMultiSubject'])->middleware('role:director');
    Route::get('course-packages/{id}', [\App\Http\Controllers\CoursePackageController::class, 'show']);
    Route::put('course-packages/{id}', [\App\Http\Controllers\CoursePackageController::class, 'update'])->middleware('role:director');
    Route::post('course-packages/{id}/close', [\App\Http\Controllers\CoursePackageCloseController::class, 'close'])->whereNumber('id')->middleware('role:director');
    Route::post('course-packages/{id}/close/undo', [\App\Http\Controllers\CoursePackageCloseController::class, 'undo'])->whereNumber('id')->middleware('role:director');
    Route::post('course-packages/{id}/recompute', [\App\Http\Controllers\CoursePackageController::class, 'recompute'])->middleware('role:director');
    Route::post('course-packages/{id}/rebalance', [\App\Http\Controllers\CoursePackageController::class, 'rebalance'])->middleware('role:director');
    Route::post('course-packages/{id}/rebuild-ledger', [\App\Http\Controllers\CoursePackageController::class, 'rebuildLedger'])->middleware('role:director');
    Route::post('course-packages/{id}/month-bill', [\App\Http\Controllers\CoursePackageController::class, 'monthBill'])->middleware('role:director');
    Route::post('course-packages/{id}/bind-courses', [\App\Http\Controllers\CoursePackageController::class, 'bindCourses'])->middleware('role:director');

    Route::get('attendance', [AttendanceController::class, 'index']);
    Route::get('attendance/ended-sessions', [AttendanceController::class, 'endedSessions']);
    Route::post('attendance', [AttendanceController::class, 'store']);
    Route::post('attendance/batch-mark', [AttendanceController::class, 'batchMark']);
    Route::patch('attendance/{id}', [AttendanceController::class, 'update'])->middleware('role:director,super_admin')->whereNumber('id');
    Route::delete('attendance/{id}', [AttendanceController::class, 'destroy'])->middleware('role:teacher,director,super_admin')->whereNumber('id'); // teacher: own mark, within AttendanceController::OWN_UNDO_MINUTES
    Route::post('attendance/{id}/convert-to-attended', [AttendanceController::class, 'convertToAttended'])->middleware('role:director,super_admin')->whereNumber('id');

    // ── Teacher Attendance (teacher-attendance-v1) ────────────────────
    Route::get('teacher-attendance/today', [\App\Http\Controllers\TeacherAttendanceController::class, 'today']);
    Route::post('teacher-attendance/clock', [\App\Http\Controllers\TeacherAttendanceController::class, 'clock'])->middleware(['role:teacher,director', 'throttle:20,1']);
    Route::get('teacher-attendance/unclosed', [\App\Http\Controllers\TeacherAttendanceController::class, 'unclosed'])->middleware('role:director,super_admin');
    Route::get('teacher-attendance/export', [\App\Http\Controllers\TeacherAttendanceController::class, 'export'])->middleware('role:director,super_admin');
    Route::middleware('role:director,super_admin')->group(function () {
        Route::get('teacher-attendance/work-sheets/staff', [TeacherWorkSheetController::class, 'staff']);
        Route::get('teacher-attendance/work-sheets', [TeacherWorkSheetController::class, 'show']);
        Route::post('teacher-attendance/work-sheets', [TeacherWorkSheetController::class, 'store'])->middleware('throttle:30,1');
    });
    Route::get('teacher-attendance/monthly', [\App\Http\Controllers\TeacherAttendanceController::class, 'monthly'])->middleware('role:teacher,director,super_admin');
    Route::get('teacher-attendance/export-monthly', [\App\Http\Controllers\TeacherAttendanceController::class, 'exportMonthly'])->middleware('role:director,super_admin');
    Route::get('teacher-attendance', [\App\Http\Controllers\TeacherAttendanceController::class, 'index'])->middleware('role:director,super_admin');
    Route::post('teacher-attendance/month-close', [\App\Http\Controllers\TeacherAttendanceController::class, 'closeMonth'])->middleware('role:director,super_admin');
    Route::post('teacher-attendance/month-reopen', [\App\Http\Controllers\TeacherAttendanceController::class, 'reopenMonth'])->middleware('role:director,super_admin');
    Route::post('teacher-attendance/{id}/adjust', [\App\Http\Controllers\TeacherAttendanceController::class, 'adjust'])->middleware('role:director,super_admin')->whereNumber('id');
    Route::post('teacher-attendance/{id}/correction-request', [\App\Http\Controllers\TeacherAttendanceController::class, 'requestCorrection'])->middleware(['role:teacher,director', 'throttle:20,1'])->whereNumber('id');
    Route::get('teacher-attendance/correction-requests', [\App\Http\Controllers\TeacherAttendanceController::class, 'correctionRequests'])->middleware('role:director,super_admin');
    Route::post('teacher-attendance/correction-requests/{id}/decide', [\App\Http\Controllers\TeacherAttendanceController::class, 'decideCorrection'])->middleware('role:director,super_admin')->whereNumber('id');
    Route::get('finance/subject-units', [FinanceController::class, 'subjectUnits']);
    Route::get('finance/subject-units/timeline', [FinanceController::class, 'subjectUnitsTimeline']);

    Route::get('learning-records', [LearningRecordController::class, 'index']);
    Route::get('learning-records/latest-approved-summary', [LearningRecordController::class, 'latestApprovedSummary']);
    Route::post('learning-records', [LearningRecordController::class, 'store']);
    Route::post('learning-records/{learningRecord}', [LearningRecordController::class, 'update']);
    Route::put('learning-records/{learningRecord}', [LearningRecordController::class, 'update']);
    Route::delete('learning-records/{learningRecord}', [LearningRecordController::class, 'destroy'])->middleware('role:director');
    Route::put('learning-records/{learningRecord}/teacher-comment', [LearningRecordTeacherCommentController::class, 'upsert'])->middleware('role:director');
    Route::post('learning-record-teacher-comments/{comment}/read', [LearningRecordTeacherCommentController::class, 'markRead']);
    Route::get('me/unread-feedback-count', [LearningRecordFeedbackController::class, 'unreadCount']);
    Route::get('me/awaiting-reply-count', [LearningRecordFeedbackController::class, 'awaitingReplyCount']);
    Route::get('me/today-attendance', TeacherTodaySessionsController::class);
    Route::get('me/week-hours', [FinanceController::class, 'myWeekHours']); // #6460: own taught hours, no pay
    Route::get('me/month-pay', [FinanceController::class, 'myMonthPay'])->middleware('require_pin'); // #6460: part-time teacher's own pay
    Route::get('me/learning-pending-summary', [LearningRecordController::class, 'teacherPendingBadgeSummary']);
    Route::get('me/learning-progress-summary', [LearningRecordController::class, 'teacherLearningProgressSummary']);
    Route::get('me/exam-pending-summary', [ExamRoundController::class, 'pendingSummary']);
    Route::get('learning-record-feedbacks', [LearningRecordFeedbackController::class, 'index']);
    Route::post('learning-record-feedbacks/{feedback}/read', [LearningRecordFeedbackController::class, 'markRead']);
    Route::get('learning-record-feedbacks/analytics', [LearningRecordFeedbackController::class, 'analytics']);
    // 家長回饋雙向回覆（員工端，沿用本群組 role:teacher,director + require_campus）
    Route::get('learning-record-feedbacks/{feedback}/replies', [LearningRecordFeedbackController::class, 'replies']);
    Route::post('learning-record-feedbacks/{feedback}/reply', [LearningRecordFeedbackController::class, 'staffReply']);
    Route::post('learning-record-feedbacks/{feedback}/dismiss-awaiting', [LearningRecordFeedbackController::class, 'dismissAwaiting']);
    Route::get('class-sessions/projection', [ClassSessionController::class, 'projection']);
    Route::get('class-sessions', [ClassSessionController::class, 'index']);
    Route::get('truefit/today-sessions', [TrueFitController::class, 'todaySessions']);
    Route::get('truefit/student-context', [TrueFitController::class, 'studentContext']);
    Route::get('truefit/material-units', [TrueFitController::class, 'materialUnits']);
    Route::get('truefit/lesson-preps', [TrueFitController::class, 'showLessonPrep']);
    Route::post('truefit/lesson-preps/generate', [TrueFitController::class, 'generateLessonPrep']);
    Route::get('truefit/observations', [TrueFitController::class, 'showObservation']);
    Route::post('truefit/observations', [TrueFitController::class, 'upsertObservation']);
    Route::get('truefit/diagnoses', [TrueFitController::class, 'showDiagnosis']);
    Route::post('truefit/diagnoses', [TrueFitController::class, 'upsertDiagnosis']);
    Route::get('truefit/remediations', [TrueFitController::class, 'showRemediation']);
    Route::post('truefit/remediations', [TrueFitController::class, 'upsertRemediation']);
    Route::get('truefit/mastery-evidence', [TrueFitController::class, 'showMasteryEvidence']);
    Route::post('truefit/mastery-evidence', [TrueFitController::class, 'upsertMasteryEvidence']);
    Route::post('class-sessions/batch', [ClassSessionController::class, 'batchStore']);
    // #770 批次排課 CSV 匯入 — 衝突檢查 preview（純讀取）。
    Route::post('schedule-import/preview', [\App\Http\Controllers\ScheduleImportController::class, 'preview']);
    Route::post('class-sessions/ensure-projected', [ClassSessionController::class, 'ensureProjected'])
        ->middleware('role:director,super_admin');
    Route::get('schedule-audit', [ScheduleAuditController::class, 'index']);
    Route::get('class-sessions/{id}/recovery', [ClassSessionController::class, 'recovery'])->whereNumber('id');
    Route::patch('class-sessions/{id}', [ClassSessionController::class, 'update']);
    // Restore re-applies the cancelled lesson's deduction; director + super_admin only, as the calendar offers it.
    Route::post('class-sessions/{id}/restore', [ClassSessionController::class, 'restore'])->whereNumber('id')->middleware('role:director,super_admin');
    // Move a session to another contract of the same student+subject (director + super_admin, campus-scoped).
    Route::get('class-sessions/{id}/reassign-contract-targets', [ClassSessionController::class, 'reassignContractTargets'])->whereNumber('id')->middleware('role:director,super_admin');
    Route::post('class-sessions/{id}/reassign-contract', [ClassSessionController::class, 'reassignContract'])->whereNumber('id')->middleware('role:director,super_admin');
    Route::post('class-sessions/{id}/substitute', [ClassSessionController::class, 'substitute'])->middleware('role:director');
    // PRD 9c058f19 — 代課流程 UX 優化
    Route::post('class-sessions/{id}/substitute/undo', [SubstituteController::class, 'undo'])->middleware('role:director');
    // #5061: one request for many teachers; registered before the per-teacher route.
    Route::get('teachers/availability', [SubstituteController::class, 'availabilityBatch']);
    Route::get('teachers/{id}/availability', [SubstituteController::class, 'availability']);
    Route::post('teacher-leaves/preview', [TeacherLeaveController::class, 'preview'])->middleware('role:director');
    Route::post('teacher-leaves/batch-substitute', [TeacherLeaveController::class, 'batchSubstitute'])->middleware('role:director');
    Route::get('substitutes/recent', [SubstituteController::class, 'recent']);
    // Undo 時間窗設定（Gmail Undo Send 模式：5/10/20/30 秒）
    Route::get('system/settings/substitute-undo', [SubstituteController::class, 'getUndoSetting']);
    Route::put('system/settings/substitute-undo', [SubstituteController::class, 'setUndoSetting']);

    Route::get('schedules', [\App\Http\Controllers\ScheduleController::class, 'index']);
    Route::post('schedules', [\App\Http\Controllers\ScheduleController::class, 'store'])->middleware('role:director');
    Route::post('schedules/{schedule}/cancel-makeup', [\App\Http\Controllers\ScheduleController::class, 'cancelMakeup'])->middleware('role:director');
    Route::post('schedules/{schedule}/undo-leave', [\App\Http\Controllers\ScheduleController::class, 'undoLeave'])->middleware('role:director');
    Route::post('schedules/undo-leave-by-session', [\App\Http\Controllers\ScheduleController::class, 'undoLeaveBySession'])->middleware('role:director');
    Route::post('schedules/retro-leave', [\App\Http\Controllers\ScheduleController::class, 'retroLeave']);
    Route::post('schedules/leave-by-session', [\App\Http\Controllers\ScheduleController::class, 'leaveBySession']);
    Route::post('schedules/leave-cascade-preview', [\App\Http\Controllers\ScheduleController::class, 'leaveCascadePreview'])->middleware('role:director');
    // In-app #410: leave tail that lands in a pre-created renewal → preview, then shift the renewal back.
    Route::post('schedules/leave-successor-shift/preview', [\App\Http\Controllers\ScheduleLeaveSuccessorShiftController::class, 'preview'])->middleware('role:director,super_admin');
    Route::post('schedules/leave-successor-shift/apply', [\App\Http\Controllers\ScheduleLeaveSuccessorShiftController::class, 'apply'])->middleware('role:director,super_admin');
    Route::post('schedules/bulk-leave', [\App\Http\Controllers\ScheduleController::class, 'bulkHolidayLeave'])->middleware('role:director');
    Route::put('schedules/{schedule}', [\App\Http\Controllers\ScheduleController::class, 'update'])->middleware('role:director');
    Route::delete('schedules/{schedule}', [\App\Http\Controllers\ScheduleController::class, 'destroy'])->middleware('role:director');

    // #995: alerts/tuition is intentionally registered ONCE in the director-only
    // group above (least privilege — tuition/financial alerts; only the director
    // dashboard + tuition-collection page call it). The duplicate registration that
    // used to live here (role:director,teacher) silently widened access to teachers
    // and was the last-wins route, so it has been removed. See AlertsTuitionRouteTest.

    // ── Rooms ────────────────────────────────────────────────────
    Route::get('rooms', [RoomController::class, 'index']);
    // Rooms are edited on the director's 設定 → 教室 tab; teachers only read them (scheduling, print).
    Route::post('rooms', [RoomController::class, 'store'])->middleware('role:director');
    Route::put('rooms/{room}', [RoomController::class, 'update'])->middleware('role:director');
    Route::delete('rooms/{room}', [RoomController::class, 'destroy'])->middleware('role:director');
});
