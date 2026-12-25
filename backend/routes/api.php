<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LearningRecordController;
use App\Http\Controllers\LearningRecordFeedbackController;
use App\Http\Controllers\LearningRecordTeacherCommentController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\PartTimeRateCardController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\PendingSwipeController;
use App\Http\Controllers\ApiClientController;
use App\Http\Controllers\CampusController;
use App\Http\Controllers\AdminCampusController;
use App\Http\Controllers\BusinessDigestController;
use App\Http\Controllers\AdminRoutingRuleController;
use App\Http\Controllers\ExceptionWorkflowController;
use App\Http\Controllers\BindingController;
use App\Http\Controllers\ParentFeedbackController;
use App\Http\Controllers\ParentPortalController;
use App\Http\Controllers\ParentStudyTaskController;
use App\Http\Controllers\ParentExamResultController;
use App\Http\Controllers\StudentClassController;
use App\Http\Controllers\StudentClassLookupController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentGuardianController;
use App\Http\Controllers\ParentPortalTestFixtureController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TeacherBranchController;
use App\Http\Controllers\DirectorAccountController;
use App\Http\Controllers\SwipeRfidController;
use App\Http\Controllers\TempRfidController;
use App\Http\Controllers\ResetDataController;
use App\Http\Controllers\BackfillController;
use App\Http\Controllers\LineWebhookController;
use App\Http\Controllers\TelegramBindCodeController;
use App\Http\Controllers\TelegramBindingReviewController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ActionInboxController;
use App\Http\Controllers\PasswordResetRequestController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\ClassSessionController;
use App\Http\Controllers\TrueFitController;
use App\Http\Controllers\SubstituteController;
use App\Http\Controllers\TeacherLeaveController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\TriageBillingSnapshotController;
use App\Http\Controllers\TriageBugReportController;
use App\Http\Controllers\TriageContractLinkController;
use App\Http\Controllers\TriageFulltimePayrollController;
use App\Http\Controllers\TriageTokenController;
use App\Http\Controllers\PopInappApiClientController;
use App\Http\Controllers\TeacherDuplicateController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\PaymentReportController;
use App\Http\Controllers\ScheduleAuditController;
use App\Http\Controllers\ScheduleDiscrepancyController;
use App\Http\Controllers\AccountingController;
use App\Http\Controllers\AdoptionInsightsController;
use App\Http\Controllers\SystemTrustController;
use App\Http\Controllers\DirectorOperationsTrustController;
use App\Http\Controllers\DirectorTodaySessionsController;
use App\Http\Controllers\TeacherTodaySessionsController;
use App\Http\Controllers\BranchHealthController;
use App\Http\Controllers\AdminReconcileController;
use App\Http\Controllers\AdminDuplicateSessionController;
use App\Http\Controllers\GitHubIssueController;
use App\Http\Controllers\StudentIdentityController;
use App\Http\Controllers\TeacherEligibilityController;
use App\Http\Controllers\TeacherEligibilityInputController;
use App\Http\Controllers\ExamRoundController;
use App\Http\Controllers\CurriculumTemplateController;
use App\Http\Controllers\StudentLearningPlanController;
use App\Http\Controllers\StudentStudyTaskBulkController;
use App\Http\Controllers\StudentStudyTaskController;
use App\Http\Controllers\StudentPlanUnitLessonController;
use App\Http\Controllers\SchoolExamPeriodController;
use App\Http\Controllers\SchoolMergeController;
use App\Http\Controllers\PopOperationController;
use App\Http\Controllers\ContractAmendmentController;
use App\Http\Controllers\AdmissionInquiryController;
use App\Http\Controllers\TrialHoldController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\SchoolDirectoryController;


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

    // ── Super Admin only: 清空課程／學生／老師（保留 super_admin）────────────────
    Route::post('admin/reset-data', ResetDataController::class)->middleware(['role:director', 'require_password_change']);

    // ── Super Admin: 分校管理 CRUD ───────────────────────────────────────────────
    Route::middleware(['role:super_admin'])->group(function () {
        Route::get('admin/business-digest', [BusinessDigestController::class, 'index']);
        Route::get('accounting/bill-corrections', [\App\Http\Controllers\BillCorrectionLogController::class, 'index']); // 更正帳單 history for HQ
        Route::get('admin/branch-health', [BranchHealthController::class, 'index']);
        Route::get('admin/campuses', [AdminCampusController::class, 'index']);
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

    // Cross-campus student identity bridge: explicit two-campus authorization only.
    Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change', 'refuse_terminal'])->group(function () {
        // Agreed-fee correction (S1): default-off; controller 404 when flag false; service 503 without extension schema.
        Route::post('student-classes/{studentClass}/agreed-fee-correction/preview', [\App\Http\Controllers\AgreedFeeCorrectionController::class, 'preview']);
        Route::post('student-classes/{studentClass}/agreed-fee-correction/apply', [\App\Http\Controllers\AgreedFeeCorrectionController::class, 'apply']);
        // Step 2 更正帳單: off unless the bill's campus is in billing.bill_correction_campus_ids.
        Route::post('invoices/{invoice}/correction/preview', [\App\Http\Controllers\BillCorrectionController::class, 'preview'])->whereNumber('invoice');
        Route::post('invoices/{invoice}/correction/apply', [\App\Http\Controllers\BillCorrectionController::class, 'apply'])->whereNumber('invoice');
        Route::post('student-classes/{studentClass}/billing-correction', [StudentClassController::class, 'billingCorrection']);
        Route::post('student-classes/{studentClass}/payment-review/check', [StudentClassController::class, 'paymentReviewCheck']);
        Route::get('student-classes/{studentClass}/refund/preview', [\App\Http\Controllers\BillingRefundController::class, 'preview']);
        Route::post('student-classes/{studentClass}/refund', [\App\Http\Controllers\BillingRefundController::class, 'refund']);
        Route::post('student-classes/{studentClass}/contract-amendment/preview', [ContractAmendmentController::class, 'preview']);
        Route::post('student-classes/{studentClass}/contract-amendment', [ContractAmendmentController::class, 'execute']);
        Route::post('student-classes/{studentClass}/contract-amendment/revert/preview', [ContractAmendmentController::class, 'revertPreview']);
        Route::post('student-classes/{studentClass}/contract-amendment/revert', [ContractAmendmentController::class, 'revert']);
        Route::post('student-classes/{studentClass}/charge-correction', [StudentClassController::class, 'chargeCorrection']);
        Route::post('student-classes/{studentClass}/split-contract/preview', [StudentClassController::class, 'splitContractPreview']);
        Route::post('student-classes/{studentClass}/monthly-contract-correction/preview', [\App\Http\Controllers\MonthlyContractCorrectionController::class, 'preview']);
        Route::post('student-classes/{studentClass}/monthly-accounting-correction/preview', [\App\Http\Controllers\MonthlyContractCorrectionController::class, 'accountingPreview']);
        Route::post('student-classes/{studentClass}/split-contract', [StudentClassController::class, 'splitContract']);
        Route::post('student-classes/{studentClass}/sibling-transfer', [\App\Http\Controllers\SiblingContractTransferController::class, 'store']);
        Route::get('student-classes/{studentClass}/subject-credit-transfer', [\App\Http\Controllers\SubjectCreditTransferController::class, 'index'])->middleware('throttle:60,1');
        Route::post('student-classes/{studentClass}/subject-credit-transfer/preview', [\App\Http\Controllers\SubjectCreditTransferController::class, 'preview'])->middleware('throttle:20,1');
        Route::post('student-classes/{studentClass}/subject-credit-transfer', [\App\Http\Controllers\SubjectCreditTransferController::class, 'apply'])->middleware('throttle:10,1');
        Route::post('student-classes/{studentClass}/subject-credit-transfer/{transferId}/reverse', [\App\Http\Controllers\SubjectCreditTransferController::class, 'reverse'])->whereNumber('transferId')->middleware('throttle:10,1');
        Route::post('student-classes/{studentClass}/recover-transfer-sessions', [StudentClassController::class, 'recoverAndTransferSessions']);
        Route::get('student-identities', [StudentIdentityController::class, 'index']);
        Route::post('student-identities/link', [StudentIdentityController::class, 'link']);
        Route::delete('student-identities/members/{studentId}', [StudentIdentityController::class, 'unlink']);
        Route::put('student-identities/{groupId}/access', [StudentIdentityController::class, 'access']);
        Route::get('student-identities/{groupId}/audit', [StudentIdentityController::class, 'audit']);
    });

    // Cross-campus LINE binding conflicts (P2-2): directors are campus-scoped.
    Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
        Route::get('bindings/conflicts', [\App\Http\Controllers\BindingConflictController::class, 'index']);
        Route::post('bindings/conflicts/{id}/resolve', [\App\Http\Controllers\BindingConflictController::class, 'resolve'])->whereNumber('id');
    });

    Route::middleware(['role:director,admin,super_admin', 'require_campus', 'require_password_change', 'refuse_terminal'])->group(function () {
        Route::post('student-classes/{studentClass}/continue-tutoring', [StudentClassController::class, 'continueTutoring']);
        Route::post('student-classes/{studentClass}/manual-sessions/check', [StudentClassController::class, 'checkManualSession']);
        Route::post('student-classes/{studentClass}/manual-sessions', [StudentClassController::class, 'createManualSession']);
        Route::post('course-packages/{id}/manual-sessions/batch-check', [\App\Http\Controllers\PackageSessionBatchController::class, 'check'])->whereNumber('id');
        Route::post('course-packages/{id}/manual-sessions/batch', [\App\Http\Controllers\PackageSessionBatchController::class, 'store'])->whereNumber('id');
    });

    Route::middleware(['role:director,teacher', 'require_campus', 'require_password_change', 'refuse_terminal'])->group(function () {
        Route::get('global-search', [GlobalSearchController::class, 'index']);
        // #768 教學日誌漏交追蹤（主任看本校各老師、老師看自己）。
        Route::get('teaching-logs/missing', [\App\Http\Controllers\TeachingLogController::class, 'missing']);
        Route::get('students', [StudentController::class, 'index']);
        Route::get('students/{student}', [StudentController::class, 'show']);
        Route::get('students/{student}/active-courses', [StudentController::class, 'activeCourses']);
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
        // #6627: the rows behind each data check (ids only, read-only), for one campus the caller may see.
        Route::get('admin/data-checks', [\App\Http\Controllers\DataChecksController::class, 'index']);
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
