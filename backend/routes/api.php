<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\ApiClientController;
use App\Http\Controllers\CampusController;
use App\Http\Controllers\ParentPortalController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DirectorAccountController;
use App\Http\Controllers\SwipeRfidController;
use App\Http\Controllers\LineWebhookController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\PasswordResetRequestController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\BugReportController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\AdoptionInsightsController;
use App\Http\Controllers\SystemTrustController;
use App\Http\Controllers\DirectorOperationsTrustController;
use App\Http\Controllers\DirectorTodaySessionsController;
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
    // Separate throttle bucket: diagnostics must not use up the reader's swipe quota.
    Route::post('swipe-rfid/heartbeat', [SwipeRfidController::class, 'heartbeat'])
        ->middleware('throttle:60,1,reader-heartbeat');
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

    require __DIR__ . '/api/exams_and_learning.php';

    Route::middleware(['role:director,teacher,super_admin', 'require_campus', 'require_password_change'])->group(function () {
        Route::get('adoption/task-tracker', [AdoptionInsightsController::class, 'taskTracker']);
        Route::get('adoption/activity-log', [AdoptionInsightsController::class, 'activityLog']);
        Route::get('adoption/weekly-metrics', [AdoptionInsightsController::class, 'weeklyMetrics']);
        Route::post('adoption/events', [AdoptionInsightsController::class, 'recordEvent']);
        Route::get('system/trust-summary', [SystemTrustController::class, 'summary']);
    });

    Route::middleware(['role:director,super_admin', 'require_campus', 'require_password_change'])->group(function () {
        Route::get('admin/data-checks', [\App\Http\Controllers\DataChecksController::class, 'index']);
        Route::post('admin/lessons/mark-not-held', [\App\Http\Controllers\ClassSessionController::class, 'markNotHeld']);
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

    require __DIR__ . '/api/parent_and_comms.php';

    require __DIR__ . '/api/triage_and_governance.php';
});
