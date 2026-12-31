<?php

// Seat-fill engine: names the best student for an open seat in a shared (one-on-two / one-on-three) lesson.
// Read-only proposals for directors. Off until the owner switches it on for named campuses.
return [
    'enabled' => (bool) env('SEAT_FILL_ENABLED', false),
    // Comma-separated campus ids, e.g. SEAT_FILL_CAMPUS_IDS=901,902. Empty = no campus, even when enabled.
    'campus_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('SEAT_FILL_CAMPUS_IDS', ''))))),
    // One director can make about this many calls a day.
    'suggestions_per_campus' => 5,
    // Seats from tomorrow up to this many days ahead.
    'days_ahead' => 14,
    // Stop asking the schedule guard after this many proposals, so one odd campus cannot run all night.
    'max_checks' => 200,
];
