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
];

return ['values' => $values];
