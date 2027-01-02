<?php

// ABOUTME: Switches for the standing rule that may approve package-total-sessions-adjust without a person (FSD-2026-12-30-PACKAGE-TOTAL-CUT).
// ABOUTME: Off unless POP_PACKAGE_TOTAL_CUT_STANDING_POLICY is true AND operations/policies/package-total-cut.yaml says lifecycle: active.

return [
    // Clause 9: the hard off switch. Off (the default) = every request needs a super admin.
    // Only the env value `true` is on. No (bool) cast: it would read "off", "no" or any other word as on.
    'standing_policy_enabled' => env('POP_PACKAGE_TOTAL_CUT_STANDING_POLICY', false) === true,
    // Clause 7: standing approvals per Asia/Taipei day. These can only lower the caps: PackageTotalCutStandingPolicy
    // never allows more than 3 per campus and 10 for the company, whatever is set here.
    'daily_cap_per_campus' => (int) env('POP_PACKAGE_TOTAL_CUT_DAILY_CAP_PER_CAMPUS', 3),
    'daily_cap_company' => (int) env('POP_PACKAGE_TOTAL_CUT_DAILY_CAP_COMPANY', 10),
];
