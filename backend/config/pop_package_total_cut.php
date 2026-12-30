<?php

// ABOUTME: Switches for the standing rule that may approve package-total-sessions-adjust without a person (FSD-2026-12-30-PACKAGE-TOTAL-CUT).
// ABOUTME: Off unless POP_PACKAGE_TOTAL_CUT_STANDING_POLICY is true AND operations/policies/package-total-cut.yaml says lifecycle: active.

return [
    // Clause 9: the hard off switch. Off (the default) = every request needs a super admin.
    'standing_policy_enabled' => (bool) env('POP_PACKAGE_TOTAL_CUT_STANDING_POLICY', false),
    // Clause 7: standing approvals per Asia/Taipei day. Lowering is safe; raising needs a change to the clause first.
    'daily_cap_per_campus' => (int) env('POP_PACKAGE_TOTAL_CUT_DAILY_CAP_PER_CAMPUS', 3),
    'daily_cap_company' => (int) env('POP_PACKAGE_TOTAL_CUT_DAILY_CAP_COMPANY', 10),
];
