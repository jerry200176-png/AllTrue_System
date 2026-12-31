<?php

// Seat-fill engine: names the best student for an open seat in a shared (one-on-two / one-on-three) lesson.
// Read-only proposals for directors. Off until the owner switches it on for named campuses.
return [
    'enabled' => filter_var(env('SEAT_FILL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Comma-separated campus ids, e.g. SEAT_FILL_CAMPUS_IDS=901,902. Empty = no campus, even when enabled.
    'campus_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('SEAT_FILL_CAMPUS_IDS', ''))))),
    // Per campus and lesson day: about as many calls as one director can make in a morning.
    'suggestions_per_day' => 5,
    // How many coming lesson days (days with an open seat) the list covers.
    'lesson_days' => 3,
    // Seats from tomorrow up to this many days ahead.
    'days_ahead' => 14,
    // May a newcomer make a lesson three students when one of them bought one-on-two? The schedule rules allow it; the owner decides.
    'allow_one_on_two_in_three' => filter_var(env('SEAT_FILL_ALLOW_ONE_ON_TWO_IN_THREE', false), FILTER_VALIDATE_BOOLEAN),
    // How far apart classmates may be: 0 = same school stage, 1 = neighbouring stages, 2 = primary may sit beside senior high.
    'max_stage_gap' => 1,
    // Stop asking the schedule guard after this many proposals per campus, so one odd campus cannot run all night.
    'max_checks' => 200,
];
