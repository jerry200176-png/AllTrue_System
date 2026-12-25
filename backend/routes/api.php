<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\LearningRecordFeedbackController;
use App\Http\Controllers\ApiClientController;
use App\Http\Controllers\CampusController;
use App\Http\Controllers\BindingController;
use App\Http\Controllers\ParentFeedbackController;
use App\Http\Controllers\ParentPortalController;
use App\Http\Controllers\ParentStudyTaskController;
use App\Http\Controllers\ParentExamResultController;
use App\Http\Controllers\StudentClassLookupController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TeacherBranchController;
use App\Http\Controllers\DirectorAccountController;
use App\Http\Controllers\SwipeRfidController;
use App\Http\Controllers\LineWebhookController;
use App\Http\Controllers\TelegramBindCodeController;
use App\Http\Controllers\TelegramBindingReviewController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\PasswordResetRequestController;
use App\Http\Controllers\ClassSessionController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\TriageBillingSnapshotController;
use App\Http\Controllers\TriageBugReportController;
use App\Http\Controllers\TriageContractLinkController;
use App\Http\Controllers\TriageFulltimePayrollController;
use App\Http\Controllers\TriageTokenController;
use App\Http\Controllers\PopInappApiClientController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\ScheduleDiscrepancyController;
use App\Http\Controllers\AdoptionInsightsController;
use App\Http\Controllers\SystemTrustController;
use App\Http\Controllers\DirectorOperationsTrustController;
use App\Http\Controllers\DirectorTodaySessionsController;
use App\Http\Controllers\AdminDuplicateSessionController;
use App\Http\Controllers\ExamRoundController;
use App\Http\Controllers\CurriculumTemplateController;
use App\Http\Controllers\StudentLearningPlanController;
use App\Http\Controllers\StudentStudyTaskBulkController;
use App\Http\Controllers\StudentStudyTaskController;
use App\Http\Controllers\StudentPlanUnitLessonController;
use App\Http\Controllers\SchoolExamPeriodController;
use App\Http\Controllers\SchoolMergeController;
use App\Http\Controllers\PopOperationController;
use App\Http\Controllers\AdmissionInquiryController;



if (app()->environment('local')) {
    Route::get('/fix-db', function () {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('schedules')) {
                \Illuminate\Support\Facades\Schema::create('schedules', function (\Illuminate\Database\Schema\Blueprint $table) {
                    $table->id();
                    $table->integer('student_id');
                    $table->integer('teacher_id')->nullable();
                    $table->string('subject')->nullable();
                    $table->integer('day_of_week');
                    $table->string('start_time');
                    $table->string('end_time');
                    $table->decimal('duration_hours', 5, 2)->nullable();
                    $table->string('class_type')->nullable();
                    $table->string('status');
                    $table->string('type');
                    $table->integer('deduction')->default(1);
                    $table->integer('branch_id');
                    $table->date('schedule_date')->nullable();
                    $table->integer('student_course_id')->nullable();
                    $table->integer('original_schedule_id')->nullable();
                    $table->timestamps();
                });
            }

            \Illuminate\Support\Facades\DB::statement("ALTER TABLE User MODIFY PSW VARCHAR(255)");
            $columns = \Illuminate\Support\Facades\DB::select("SHOW COLUMNS FROM User");
            return response()->json([
                'message' => 'DB fixed successfully (PSW updated, schedules table checked/created)',
                'columns' => $columns,
                'schedules_exists' => \Illuminate\Support\Facades\Schema::hasTable('schedules')
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()]);
        }
    });
}

Route::get('/health', fn() => response()->json(['ok' => true, 'message' => 'Laravel routing OK']));

// FR-003: Post-deploy OPcache flush — protected by DEPLOY_SECRET, localhost-only preferred.
// Call: curl -s -X POST http://localhost/api/internal/opcache-reset -H "X-Deploy-Secret: <token>"
Route::post('/internal/opcache-reset', function (\Illuminate\Http\Request $req) {
    $secret = config('app.deploy_secret', '');
    if (empty($secret) || $req->header('X-Deploy-Secret') !== $secret) {
        return response()->json(['error' => 'Forbidden'], 403);
    }

    try {
        // A PHP-FPM worker may have opcache enabled with timestamp checks off.
        // In that case, rebuilding config:cache on the CLI does not guarantee
        // that this request sees the new DB credential. Invalidate and require
        // the compiled cache explicitly before touching PDO.
        $configCache = base_path('bootstrap/cache/config.php');
        if (is_file($configCache)) {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($configCache, true);
            }

            $freshConfig = require $configCache;
            $freshDatabase = is_array($freshConfig) ? ($freshConfig['database'] ?? null) : null;
            if (is_array($freshDatabase)) {
                config([
                    'database.default' => $freshDatabase['default'] ?? config('database.default'),
                    'database.connections' => $freshDatabase['connections'] ?? config('database.connections'),
                ]);
            }
        }

        // opcache_reset() does not close a PDO connection already retained by
        // a long-lived PHP-FPM worker. Purge and probe the default connection
        // in this same web process so the request proves current credentials.
        $connection = config('database.default');
        \Illuminate\Support\Facades\DB::purge($connection);
        \Illuminate\Support\Facades\DB::connection($connection)->select('SELECT 1');
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('[internal/opcache-reset] database connection refresh failed: ' . $e->getMessage());

        return response()->json(['error' => 'Database connection refresh failed'], 503);
    }

    $cleared = false;
    if (function_exists('opcache_reset')) {
        $cleared = opcache_reset();
    }

    return response()->json([
        'ok' => true,
        'opcache_cleared' => $cleared,
        'db_connection_refreshed' => true,
    ]);
});

Route::prefix('v1')->group(function () {
    // ── Auth (public) ───────────────────────────────────────────────
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/login/choose', [AuthController::class, 'chooseAccount']);
    // SEC-003: 5 req/IP/60 min — prevents email bombing & account enumeration.
    Route::post('auth/forgot-password', [PasswordResetRequestController::class, 'store'])
        ->middleware('throttle:5,60');

    // ── LINE Webhook (public, verified by campus channel secret) ──
    // Domain-based URL (no id): match Host to Campus.URL — must be registered before the {campusId} route
    Route::post('line/webhook', [LineWebhookController::class, 'handleDomainBased']);
    Route::post('line/webhook/{campusId}', [LineWebhookController::class, 'handle'])->where('campusId', '[0-9]+');
    Route::post('telegram/webhook/{code}', [TelegramWebhookController::class, 'handle']);

    // ── Parent Portal: LIFF & LINE-based login ─────────────────────────
    Route::get('parent/resolve-liff', [ParentPortalController::class, 'resolveLiff']);
    Route::post('parent/login-line', [ParentPortalController::class, 'loginWithLine'])
        ->middleware('throttle:30,10');

    // ── Public Branch Data (No auth required) ───────────────────────
    Route::get('branches', [CampusController::class, 'listPublic']);
    Route::get('subjects-public', [SubjectController::class, 'indexPublic']);
    Route::post('admission-inquiries', [AdmissionInquiryController::class, 'store'])
        ->middleware('throttle:10,1');

    // ── Health (public, minimal) ─────────────────────────────────────
    // SEC-F3: Only status+timestamp exposed publicly. Operational metrics
    // (perf_flags, log_pipeline, sentry details) are on /health/detailed (auth required).
    // `build` (#4056) is the commit SHA already public in /deployment.json; here it comes from the
    // config the worker loaded, so the post-deploy verifier can tell a stale worker from a new one.
    Route::get('health', fn() => response()->json([
        'status'    => 'ok',
        'timestamp' => now()->toIso8601String(),
        'build'     => config('app.build_sha'),
    ]));

    // ── RFID 刷卡 (public，供讀卡機呼叫) ─────────────────────────────
    // SEC-006: 120 req/IP/1 min. One Pi reader serves a whole class (many swipes at
    // bell time), so 30/min dropped real swipes. Safe to raise: the endpoint needs a
    // valid per-campus Bearer token before any RFID lookup, and 120/min still makes
    // token guessing infeasible.
    Route::post('swipe-rfid', [SwipeRfidController::class, 'swipe'])
        ->middleware('throttle:120,1');
    // 刷卡拍照 → LINE 推家長。同 swipe-rfid 的分校 Bearer Token。
    Route::post('swipe-photo', [SwipeRfidController::class, 'photo'])
        ->middleware('throttle:120,1');
    // 公開但需簽章（給 LINE 伺服器抓圖），7 天過期。
    Route::get('swipe-photo/{campus}/{file}', [SwipeRfidController::class, 'showPhoto'])
        ->whereNumber('campus')
        ->where('file', '[0-9a-f-]{36}\.(jpg|png)')
        ->name('swipe-photo.show');
    // 公開但需相對簽章（30 分鐘過期），供錯誤回報截圖／附件私有讀取（#889）。
    Route::get('bug-reports/{bugReport}/attachments/{attachment}', [BugReportController::class, 'showAttachment'])
        ->whereNumber(['bugReport', 'attachment'])
        ->middleware('throttle:120,1')
        ->name('bug-reports.attachment.show');
    // 公開但需相對簽章（30 分鐘過期），供聊天室附件私有讀取（#889）。
    Route::get('chat/threads/{threadId}/messages/{messageId}/attachment', [ChatController::class, 'showAttachment'])
        ->whereNumber(['threadId', 'messageId'])
        ->middleware('throttle:120,1')
        ->name('chat.attachment.show');
    // SEC-002: 10 req/IP/10 min — prevents bulk account creation.
    Route::post('auth/register', [AuthController::class, 'register'])
        ->middleware('throttle:10,10');

    // ── Director self-registration (public) ───────────────────────────────
    // SEC-002: same throttle as auth/register.
    Route::post('directors/register', [DirectorAccountController::class, 'register'])
        ->middleware('throttle:10,10');

    // ── Current user profile (any authenticated user: director, teacher, super_admin) ──
    Route::get('me', [AuthController::class, 'me']);
    Route::put('me', [AuthController::class, 'updateMe']);
    Route::post('me/avatar', [AuthController::class, 'uploadAvatar']);
    Route::get('me/notification-preferences', [AuthController::class, 'notificationPreferences']);
    Route::put('me/notification-preferences', [AuthController::class, 'updateNotificationPreferences']);
    Route::get('me/security', [AuthController::class, 'security']);
    Route::post('me/security/logout-others', [AuthController::class, 'logoutOtherSessions']);
    Route::delete('me/security/sessions/{id}', [AuthController::class, 'revokeSession'])->whereNumber('id');

    // ── 敏感頁 PIN 二次驗證 (#769) — 任何已登入使用者，controller 自檢 auth_user ──
    // per-account 鎖定在 controller（DB）；per-IP 節流由此處 throttle 提供（OWASP 雙桶）。
    Route::get('me/pin/status', [\App\Http\Controllers\PinVerificationController::class, 'status']);
    Route::post('me/pin/set', [\App\Http\Controllers\PinVerificationController::class, 'set'])->middleware('throttle:10,10');
    Route::post('me/pin/verify', [\App\Http\Controllers\PinVerificationController::class, 'verify'])->middleware('throttle:20,10');
    Route::post('me/pin/reset', [\App\Http\Controllers\PinVerificationController::class, 'reset'])->middleware('throttle:10,10');
    Route::post('me/pin/lock', [\App\Http\Controllers\PinVerificationController::class, 'lock']);

    // #2908: a director who also teaches joins their own teacher account (both passwords), or undoes it.
    Route::middleware(['require_auth', 'role:director', 'require_password_change'])->group(function () {
        Route::get('me/teacher-link', [\App\Http\Controllers\DirectorTeacherLinkController::class, 'show']);
        Route::post('me/teacher-link', [\App\Http\Controllers\DirectorTeacherLinkController::class, 'store'])->middleware('throttle:20,10');
        Route::delete('me/teacher-link', [\App\Http\Controllers\DirectorTeacherLinkController::class, 'destroy']);
    });

    // ── Health Detailed (auth required) ─────────────────────────────
    // SEC-F3: Operational metrics behind auth — not exposed to unauthenticated requests.
    Route::get('health/detailed', function () {
        // Require any authenticated user — AttachAuthUser sets auth_user for valid tokens.
        if (!request()->attributes->has("auth_user") || !request()->attributes->get("auth_user")) {
            return response()->json(["message" => "Unauthenticated"], 401);
        }
        $logDir = storage_path('logs');
        $tmpfsMount = '/var/log/alltrue-tmpfs';
        $tmpfsActive = is_dir($tmpfsMount) && @disk_total_space($tmpfsMount) > 0;
        $logPipeline = [
            'driver'        => config('logging.channels.stack.channels.0', 'daily'),
            'tmpfs_active'  => $tmpfsActive,
            'logs_dir_writable' => is_writable($logDir),
        ];
        if ($tmpfsActive) {
            $total = @disk_total_space($tmpfsMount) ?: 0;
            $free  = @disk_free_space($tmpfsMount) ?: 0;
            $used  = $total - $free;
            $logPipeline['tmpfs_total_mb']  = round($total / 1048576, 1);
            $logPipeline['tmpfs_used_mb']   = round($used / 1048576, 1);
            $logPipeline['tmpfs_usage_pct'] = $total > 0 ? round($used / $total * 100, 1) : 0;
            $logPipeline['tmpfs_healthy']   = $logPipeline['tmpfs_usage_pct'] < 80;
        }
        $sentryDsn = config('sentry.dsn') ?: env('SENTRY_LARAVEL_DSN');
        // #5070 gap 3: aggregate business counts for the daily health workflow. Numbers only.
        // super_admin sees all campuses; a director only their own campuses (auth_campus_ids); others get nothing.
        $business = [];
        $role = request()->attributes->get('auth_role');
        $campusIds = array_map('intval', (array) request()->attributes->get('auth_campus_ids', []));
        if ($role === 'super_admin' || ($role === 'director' && $campusIds !== [])) {
            $start = now('Asia/Taipei')->startOfDay();
            $hasRequestedDate = request()->query->has('business_date');
            $requestedDate = request()->query('business_date');
            if ($hasRequestedDate && $requestedDate !== $start->toDateString()) {
                $start->subDay();
                if ($requestedDate !== $start->toDateString()) {
                    return response()->json(['message' => 'Business date must be today or yesterday in Asia/Taipei.'], 422);
                }
            }
            $end = $start->copy()->addDay();
            $db = \Illuminate\Support\Facades\DB::class;
            $scoped = $role !== 'super_admin';
            // Count filled-in forms last saved on the sampled date. Attendance auto-creates an empty pending form
            // (LearningRecordBackfillService), so created_at alone would hide a broken submission flow. Any written field counts:
            // the save form has no `Content` field, so an attendance-created form keeps it empty after the teacher saves (#5380).
            $records = $db::table('LearningRecord as lr')->where('lr.updated_at', '>=', $start)->where('lr.updated_at', '<', $end)
                ->whereNull('lr.VoidedAt')->where(function ($q) {
                    foreach (\App\Models\LearningRecord::BODY_FIELDS as $field) {
                        $q->orWhereRaw("TRIM(COALESCE(lr.{$field}, '')) <> ''");
                    }
                });
            $bills = $db::table('Invoice as i')->where('i.created_at', '>=', $start)->where('i.created_at', '<', $end);
            $logins = $db::table('user_login_activities as l')->where('l.login_at', '>=', $start)->where('l.login_at', '<', $end)->where('l.success', 1);
            if ($scoped) {
                $records->join('StudentClass as sc', 'sc.ID', '=', 'lr.StudentClassID')->join('Student as st', 'st.id', '=', 'sc.StudentID')->whereIn('st.CampusID', $campusIds);
                $bills->join('Student as st', 'st.id', '=', 'i.StudentID')->whereIn('st.CampusID', $campusIds);
                $logins->whereIn('l.user_id', $db::table('UserCampus')->whereIn('CampusID', $campusIds)->where(fn ($q) => $q->where('Approved', true)->orWhereNull('Approved'))->select('UserID'));
            }
            $lessons = $records->count();
            $invoices = $bills->count();
            $signIns = $logins->count();
            if (!$hasRequestedDate) {
                $business['business_today'] = [
                    'lessons_written_today' => $lessons,
                    'bills_created_today' => $invoices,
                    'sign_ins_today' => $signIns,
                ];
            } else {
                $business['business_day'] = [
                    'date' => $start->toDateString(),
                    'lessons_written' => $lessons,
                    'bills_created' => $invoices,
                    'sign_ins' => $signIns,
                ];
            }
            // #6591: last stored nightly check, system-wide totals only (keys and numbers); read, never recomputed here.
            $business['nightly_checks'] = \App\Support\NightlyBugCounts::latest();
        }
        return response()->json([
            'status'    => 'ok',
            'timestamp' => now()->toIso8601String(),
            'perf_flags' => [
                'throttle_notif_sync'    => config('perfflags.throttle_notification_sync'),
                'lr_default_per_page'    => config('perfflags.learning_records_default_per_page'),
                'lr_max_per_page'        => config('perfflags.learning_records_max_per_page'),
                'lr_default_window_days' => config('perfflags.learning_records_default_window_days'),
            ],
            'log_pipeline' => $logPipeline,
            'sentry' => ['configured' => !empty($sentryDsn), 'sdk_bound' => app()->bound('sentry')],
            'security' => ['debug_mode' => config('app.debug')],
        ] + $business);
    });

    // Calendar teacher colours: everyone on staff reads them; a director or super_admin picks one.
    Route::get('calendar/teacher-colors', [\App\Http\Controllers\TeacherColorController::class, 'index'])->middleware('role:director,teacher,super_admin');
    Route::put('calendar/teacher-colors/{teacherId}', [\App\Http\Controllers\TeacherColorController::class, 'update'])->whereNumber('teacherId')
        ->middleware(['role:director,super_admin', 'require_password_change']);

    Route::post('attendance/swipe', [AttendanceController::class, 'swipe'])
        ->middleware('api_key');


    require __DIR__ . '/api/admin.php';

    require __DIR__ . '/api/director.php';

    // Kept inline so .github/workflows/provision-synthetic-director.yml route grep stays intact.
    Route::middleware(['role:director', 'require_campus', 'require_password_change'])->group(function () {
        Route::get('campuses', [CampusController::class, 'index']);
        Route::get('directors', [DirectorAccountController::class, 'index']);
        Route::get('directors/pending', [DirectorAccountController::class, 'pending']);
        Route::post('directors/{id}/approve', [DirectorAccountController::class, 'approve']);
        Route::post('directors/{id}/reject', [DirectorAccountController::class, 'reject']);
        Route::post('directors/{id}/reset-password', [DirectorAccountController::class, 'resetPassword']);
        Route::put('directors/{id}/campuses', [DirectorAccountController::class, 'updateCampuses'])->whereNumber('id');
        Route::delete('directors/{id}', [DirectorAccountController::class, 'destroy'])->whereNumber('id');
        Route::get('api-clients', [ApiClientController::class, 'index']);
        Route::post('api-clients', [ApiClientController::class, 'store']);
        Route::post('api-clients/{apiClient}/revoke', [ApiClientController::class, 'revoke']);

        Route::post('subjects', [SubjectController::class, 'store']);
        Route::put('subjects/{id}', [SubjectController::class, 'update']);
        Route::delete('subjects/{id}', [SubjectController::class, 'destroy']);
    });

    require __DIR__ . '/api/cross_campus.php';

    require __DIR__ . '/api/teaching.php';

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
    });
});
