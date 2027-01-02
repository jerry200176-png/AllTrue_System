<?php

// Loaded inside Route::prefix('v1') from backend/routes/api.php (#6617 slice 3): exam rounds, school exam periods, school merges, curriculum templates, learning plans, and study tasks.

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CurriculumTemplateController;
use App\Http\Controllers\ExamRoundController;
use App\Http\Controllers\SchoolExamPeriodController;
use App\Http\Controllers\SchoolMergeController;
use App\Http\Controllers\SeasonPlanController;
use App\Http\Controllers\StudentLearningPlanController;
use App\Http\Controllers\StudentPlanUnitLessonController;
use App\Http\Controllers\StudentStudyTaskBulkController;
use App\Http\Controllers\StudentStudyTaskController;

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
    // 寒假加課: suggestions and the director's decisions, off per campus (config/season_plan.php).
    Route::get('season-plan', [SeasonPlanController::class, 'index']);
    Route::get('season-plan/result', [SeasonPlanController::class, 'result']);
    Route::put('season-plan/decision', [SeasonPlanController::class, 'decide']);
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
