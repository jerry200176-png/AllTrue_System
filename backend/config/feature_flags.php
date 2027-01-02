<?php

// Discover names from the standard Laravel environment adapters; read each
// matching value through env() to preserve Laravel precedence/normalization.
// Cache only bool/null values, never raw environment contents.
$names = array_unique(array_merge(array_keys($_SERVER), array_keys($_ENV), array_keys(getenv())));
$values = [];
foreach ($names as $name) {
    if (!is_string($name) || !str_starts_with($name, 'FEATURE_')) {
        continue;
    }
    $value = env($name);
    $values[$name] = $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

// Campuses switched on in the repo. An environment line for the same name still wins, so it can be turned off there.
$values += [
    'FEATURE_PARENT_BINDING_PAIRING_CAMPUS_9' => true, // #1441 / in-app #416: one-time LINE QR for parents, 新店 first
    // #6695, owner 2026-12-26: trial on four campuses. 新店, 大安, 木柵, 興隆.
    'FEATURE_PARENT_BINDING_PAIRING_CAMPUS_15' => true,
    'FEATURE_PARENT_BINDING_PAIRING_CAMPUS_16' => true,
    'FEATURE_PARENT_BINDING_PAIRING_CAMPUS_17' => true,
    // #1442, owner 2026-12-31: a parent sends their own binding request and the campus approves it.
    // 大直, 新店, 大安, 木柵, 興隆.
    'FEATURE_PARENT_BINDING_REQUESTS_CAMPUS_3' => true,
    'FEATURE_PARENT_BINDING_REQUESTS_CAMPUS_9' => true,
    'FEATURE_PARENT_BINDING_REQUESTS_CAMPUS_15' => true,
    'FEATURE_PARENT_BINDING_REQUESTS_CAMPUS_16' => true,
    'FEATURE_PARENT_BINDING_REQUESTS_CAMPUS_17' => true,
    // #6468 phase 1, Founder 2026-12-20: the dialog proposes which other lesson to move. 新店, 大安, 木柵, 興隆.
    'FEATURE_SCHEDULE_CHAIN_CAMPUS_9' => true,
    'FEATURE_SCHEDULE_CHAIN_CAMPUS_15' => true,
    'FEATURE_SCHEDULE_CHAIN_CAMPUS_16' => true,
    'FEATURE_SCHEDULE_CHAIN_CAMPUS_17' => true,
    // #6440 step 6: keep parents' LINE messages and let directors answer them from a draft. 新店, 大安, 木柵, 興隆.
    'FEATURE_LINE_PARENT_MESSAGES_CAMPUS_9' => true,
    'FEATURE_LINE_PARENT_MESSAGES_CAMPUS_15' => true,
    'FEATURE_LINE_PARENT_MESSAGES_CAMPUS_16' => true,
    'FEATURE_LINE_PARENT_MESSAGES_CAMPUS_17' => true,
];

return ['values' => $values];
