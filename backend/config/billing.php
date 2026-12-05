<?php

return [
    // Local / Draft prep only. Never environment-driven; production activation is a separate Founder gate.
    // Without invoice_corrections extension columns, AgreedFeeCorrection::available() stays false (fail closed).
    'agreed_fee_correction_enabled' => false,
    // Empty by default. A separate protected release must supply only its approved campus/course IDs.
    // These scope values do not activate the API; agreed_fee_correction_enabled remains literal false.
    'agreed_fee_correction_campus_ids' => array_map('intval', array_filter(explode(',', (string) env('AGREED_FEE_CORRECTION_CAMPUS_IDS', '')))),
    'agreed_fee_correction_course_ids' => array_map('intval', array_filter(explode(',', (string) env('AGREED_FEE_CORRECTION_COURSE_IDS', '')))),
    // Step 2 更正帳單 (RFC_MONTHLY_BILL_LIFECYCLE §3.6): campuses where a director may correct a bill. Committed literal, never env-driven;
    // 'all' = every campus, a list = only those, empty = off.
    // Founder 2026-12-05: every campus (a campus outside the 11-18 pilot could not fix a bill that did not follow a fee change, and closed the course instead). Rollback: [15, 9, 16].
    'bill_correction_campus_ids' => 'all',
    // F7 S5: log (never act on) disagreements between the legacy paid predicate and BillingPayableResolver at outbound sites.
    'paid_status_shadow' => (bool) env('BILLING_PAID_STATUS_SHADOW', true),
    // F7 S5: the tuition notification center decides who owes from BillingPayableResolver (shadow-verified). false = legacy predicate + shadow.
    'paid_status_outbound_notifications' => (bool) env('BILLING_PAID_STATUS_OUTBOUND_NOTIFICATIONS', true),
    // Founder 2026-10-14「不要有折扣功能了」: no new transaction discounts. Deliberately not env-driven;
    // stored snapshots of earlier discounted terms are untouched.
    'transaction_discounts_enabled' => false,
    'receipt_correction_reissue_enabled' => false, // Separate protected activation; never environment-driven.
    // #5113 (in-app #522): what a director may move to another bill alone. Env-driven; 0 = off (HQ only).
    // Founder 2026-11-13: about one ordinary monthly bill in amount, about one month in age; numbers live in env, not code.
    'receipt_reassign_director_max_amount' => (int) env('BILLING_RECEIPT_REASSIGN_DIRECTOR_MAX_AMOUNT', 0),
    'receipt_reassign_director_max_age_days' => (int) env('BILLING_RECEIPT_REASSIGN_DIRECTOR_MAX_AGE_DAYS', 0),
];
