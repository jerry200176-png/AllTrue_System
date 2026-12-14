<?php

/*
|--------------------------------------------------------------------------
| Performance Feature Flags
|--------------------------------------------------------------------------
|
| Controls for gradual rollout and instant rollback of perf optimizations.
| Override via .env or directly in this file. All flags default to the
| optimized (new) behavior. Set to false/old value to revert.
|
*/

return [
    // #410 / #4210: a leave whose make-up lesson lands in a pre-created renewal shifts the renewal after a director's
    // preview and confirmation. On by default now that the #4210 pre-enable checklist is done on main.
    // Founder 2026-10-28: 「好」 to 「開放 410/433「請假時續約課自動往後排」給主任用（開之前會先顯示哪些課會移、主任確認後才改）」.
    // Rollback: LEAVE_SUCCESSOR_SHIFT_APPLY_ENABLED=false refuses every apply again (403). Shifts already applied stay,
    // and the undo-leave guard for them does not depend on this flag.
    'leave_successor_shift_apply_enabled' => (bool) env('LEAVE_SUCCESSOR_SHIFT_APPLY_ENABLED', true),
    // Throttle notification sync to once per 5 min per branch.
    // false = always sync on every unread-count request (old behavior)
    'throttle_notification_sync' => (bool) env('PERF_THROTTLE_NOTIF_SYNC', true),

    // Sync cooldown in seconds (only used if throttle_notification_sync = true)
    'notification_sync_cooldown_seconds' => (int) env('PERF_NOTIF_SYNC_COOLDOWN', 300),

    // Learning records default per_page (old: 200, new: 50)
    'learning_records_default_per_page' => (int) env('PERF_LR_DEFAULT_PER_PAGE', 50),

    // Max per_page cap for learning records (safety limit)
    'learning_records_max_per_page' => (int) env('PERF_LR_MAX_PER_PAGE', 200),

    // Default time window (in days) for initial LearningRecords fetch when caller omits start_date.
    // Prevents the page from having to render years of historical records as the cram school ages.
    // 0 = disabled (old behavior: no default window). Recommended: 90 (≈ one typical course cycle).
    'learning_records_default_window_days' => (int) env('PERF_LR_DEFAULT_WINDOW_DAYS', 90),

    // Course packages (multi-subject shared session pool).
    // false = feature hidden, package ledger hooks are no-ops.
    'course_packages_enabled' => (bool) env('PERF_COURSE_PACKAGES', true),

    // Log session-count mismatch diagnostics (course_id, purchased, status breakdown).
    // Only fires when effective != purchased. Default off to avoid Pi I/O noise.
    'log_session_count_mismatch' => (bool) env('PERF_LOG_SESSION_MISMATCH', false),

    // Learning-record feedback/reply push notifications (學習回饋接推播).
    // DARK LAUNCH: default OFF. When false, FeedbackPushNotifier is a complete no-op
    // (no in-app Notification rows, no parent LINE push) — production behaviour unchanged.
    // Flip to true (PERF_FEEDBACK_PUSH=true) only after notification cadence/opt-out copy is confirmed.
    'feedback_push_enabled' => (bool) env('PERF_FEEDBACK_PUSH', false),
    // Per-campus pilot while the global switch above stays off (TD-063, Founder 2026-12-12: 新莊中平 = 13 only,
    // moved from 板橋 = 25; every other campus off). "25,26" lists campuses, "*" = all, "" = none.
    'feedback_push_campus_ids' => env('PERF_FEEDBACK_PUSH_CAMPUS_IDS', '13'),

    // Merge window (seconds): within this window, repeated feedback/reply events on the same
    // thread+direction are merged into a single push (anti-notification-fatigue). Default 600 = 10 min.
    'feedback_push_merge_window_seconds' => (int) env('PERF_FEEDBACK_PUSH_MERGE_WINDOW', 600),

    // Actual-duration billing (RFC_NONSTANDARD_SESSION_DURATION_BILLING).
    // DARK LAUNCH: default OFF. This is the environment-level "does this feature exist
    // here" switch; StudentClass.deduction_basis is the per-course "does this course
    // use it" switch. Both must be true for a session to consume minutes by its actual
    // clock duration.
    //
    // Fail-safe, not fail-open: while this is false, a course already marked
    // actual_duration still behaves exactly like fixed_session, so turning the flag
    // back off is a complete rollback with no data migration.
    'actual_duration_deduction_enabled' => (bool) env('PERF_ACTUAL_DURATION_DEDUCTION', false),

    // Campuses where a course may NEWLY opt in to deduction_basis=actual_duration (#3834). "*" = every campus
    // (Founder 2026-12-10, after the 新莊 11 + 中平 13 pilot from 2026-10-13), "11,13" = a list, "" = none. An unknown
    // campus (0) never passes. Courses that already are actual_duration are not touched by this list, so changing
    // it only changes what can be created or switched and changes no balance.
    'actual_duration_campus_ids' => env('PERF_ACTUAL_DURATION_CAMPUS_IDS', '*'),

    // Campuses whose teachers may clock in/out from the phone (no RFID) — 17 興隆分校: its network is too poor for the
    // reader (Founder 2026-12-10). "*" = every campus, "" = none. Phone punches are stored with Source 'manual'.
    'teacher_web_clock_campus_ids' => env('TEACHER_WEB_CLOCK_CAMPUS_IDS', '17'),

    // Founder 2026-12-02 (#5855): campus pairs that are one place, as "a-b,c-d" ("" = none). "11-13" = 新莊分校 +
    // 新莊中平分校 (same building; teachers teach mixed classes, students attend at both). The schedule guard reads a
    // pair together: teacher clashes, 1-on-3 capacity and the student's own overlap are checked as in one campus, and
    // the pair is never "another campus" to itself. Billing and payroll stay per campus. Emptying it restores the
    // per-campus rule; no data changes. (The name is from the interim step #5854.)
    'clash_exempt_campus_pairs' => env('CLASH_EXEMPT_CAMPUS_PAIRS', '11-13'),

    // Multi-guardian (Student 1:N). Flag gates staff UX + Portal canonical authZ
    // (guardians/student_guardians). Dual-write runs whenever tables exist.
    // Flag off ⇒ Portal/LINE auth falls back to verified SLB + legacy parent_phone.
    // Rollback: PERF_MULTI_GUARDIAN=false (tables retained; login still works).
    'multi_guardian_enabled' => (bool) env('PERF_MULTI_GUARDIAN', false),

    // Admissions funnel V1: public inquiry + director trial handoff.
    // DARK LAUNCH: tables may exist while both public and staff routes stay off.
    'admissions_funnel_v1' => (bool) env('ADMISSIONS_FUNNEL_V1', false),

    // TrueFit V1: teacher learning workspace + structured continuum loop.
    // Pilot (Founder 2026-12-14): 興隆(17), 木柵(16), 新店(9), 大安(15).
    // Instant kill-switch: TRUEFIT_V1=false (404 everywhere) or TRUEFIT_CAMPUS_IDS="" (no campus).
    'truefit_v1' => (bool) env('TRUEFIT_V1', true),
    // Campuses enabled for TrueFit ("*" = all, "" = none; 0 never passes).
    // Pilot default: 9 新店, 15 大安, 16 木柵, 17 興隆.
    'truefit_campus_ids' => env('TRUEFIT_CAMPUS_IDS', '9,15,16,17'),

    // in-app #413: inbox sync re-checks deduction_failed / lr_feedback source rows and
    // auto-resolves handled items. Default ON (Founder 2026-10-29, #4154). Rollback:
    // PERF_NOTIFICATION_SOURCE_RESOLVE=false (or revert the default) stops further auto-resolve/reopen;
    // rows it already resolved stay resolved and carry Payload.source_resolved_at, so they can be found
    // and reopened by a (Founder-approved) data repair if needed.
    'notification_source_resolve_enabled' => (bool) env('PERF_NOTIFICATION_SOURCE_RESOLVE', true),
];
