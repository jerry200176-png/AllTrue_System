<?php

// #6224 v1: teacher stage of the parent leave workflow. Pilot campus 新店 (9) enabled by default; override via LEAVE_TEACHER_STAGE_CAMPUS_IDS.
return [
    // Comma-separated campus ids, e.g. LEAVE_TEACHER_STAGE_CAMPUS_IDS=9 (empty string disables all campuses).
    'campus_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('LEAVE_TEACHER_STAGE_CAMPUS_IDS', '9'))))),
    // Escalate when the lesson starts within this many hours and the teacher has not confirmed.
    'teacher_deadline_hours' => (int) env('LEAVE_TEACHER_DEADLINE_HOURS', 12),
    // Escalate when the parent has not chosen this long after the slots were offered.
    'parent_choose_hours' => 48,
    // Escalate after this many failed (slot taken) picks.
    'max_failed_picks' => 2,
];
