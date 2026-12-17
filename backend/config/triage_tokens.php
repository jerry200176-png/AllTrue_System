<?php

// Read-only AI triage tokens (Founder GO 2026-10-13); see docs/sop/BUG_INTAKE_TO_PRODUCTION.md.
return [
    'ability' => 'bug-reports:read',
    // Lifetime from creation, stored on each token when issued (#4021). Shortening applies to existing tokens
    // at once (fail-safe); raising it applies to new tokens only and never extends or revives an issued one.
    'ttl_days' => (int) env('TRIAGE_TOKEN_TTL_DAYS', 90),
    // Recognizable secret prefix (like ghp_ / lin_api_) for logs and secret scanners.
    'secret_prefix' => 'alltrue_triage_',
    // The ONLY routes a triage token may reach; every other API route answers 403.
    // #4100 adds the billing snapshot (IDs + numbers of ONE super-admin-linked contract); removing it here also closes it.
    'allowed_routes' => [
        'triage.bug-reports.index', 'triage.bug-reports.show', 'triage.bug-reports.attachment',
        'triage.student-classes.billing-snapshot',
        'triage.fulltime-payroll.report', 'triage.fulltime-payroll.campus-hours',
        'triage.db.tables', 'triage.db.rows', 'triage.settled-receipt-check',
        'triage.school-names',
    ],
    'list_max_limit' => 100,
    // #4100 kill switch, default OFF (待 Founder 核准): while false the billing snapshot answers 404 even for a live link.
    'billing_snapshot_enabled' => (bool) env('TRIAGE_BILLING_SNAPSHOT_ENABLED', false),
    // 正職薪資要件 report of one campus and month, IDs and numbers only (Founder GO 2026-11-15, so on by default).
    // Switch: with the env set to false the route answers 404. Production caches config, so that takes effect at the
    // next deploy; the immediate stop is revoking the token (個人資料 → 安全性).
    'fulltime_payroll_enabled' => (bool) env('TRIAGE_FULLTIME_PAYROLL_ENABLED', true),
    // Rows of the business tables, numbers / dates / status codes only; names, phones, notes and credentials never leave
    // and sign-in tables are unreachable (Founder GO 2026-11-16, so on by default). Same switch behaviour as above.
    'db_read_enabled' => (bool) env('TRIAGE_DB_READ_ENABLED', true),
    // School names + head counts of one campus and its 段考 periods; no student data, non-school text withheld
    // (Founder GO 2026-11-27, so on by default). Same switch behaviour as above.
    'school_names_enabled' => (bool) env('TRIAGE_SCHOOL_NAMES_ENABLED', true),
];
