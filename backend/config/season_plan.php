<?php

// 寒假加課: which students should add which lessons in a school break, on which dates. Read-only suggestions for directors.
// Summer: add a season below and point `current` (SEASON_PLAN_KEY) at it.
return [
    // Campuses that see it: "9,15" = a list, "*" = all, "" = none. Default: the 新店 pilot. 0 never passes. Rollback: empty it.
    'campus_ids' => env('SEASON_PLAN_CAMPUS_IDS', '9'),
    'current' => env('SEASON_PLAN_KEY', 'winter-2027'),
    // Share of students (stable per season) who are never suggested, to measure how many lessons are really extra.
    // Do not change it during a season: students would switch groups.
    'holdout_percent' => (int) env('SEASON_PLAN_HOLDOUT_PERCENT', 20),

    'active_days' => 28,       // a student without a lesson in this many days is dormant and is left out
    'order_days' => 56,        // students with fewer lessons in this many days come first
    'record_days' => 90,       // older stuck points and scores are not used
    'score_drop_points' => 10, // points out of 100 between the last two exams
    'max_slots' => 4,
    'result_weeks' => 8,       // the result also counts this many weeks after the season

    'seasons' => [
        'winter-2027' => [
            'name' => '寒假',
            'starts_on' => '2027-01-21',
            'ends_on' => '2027-02-10',
            'closure' => '過年', // named in the reason and in the message to the parent
            'closed_dates' => ['2027-02-04', '2027-02-05', '2027-02-06', '2027-02-07', '2027-02-08', '2027-02-09', '2027-02-10'],
        ],
    ],

    // Entrance exams by grade (Student.ClassID). An exam after the season is a reason; no lesson is suggested on an exam day.
    // 'unconfirmed' = no official announcement found yet: staff see no date. Confirm the 2027 會考 date, then remove the mark.
    'exams' => [
        ['grade' => 12, 'name' => '學測', 'starts_on' => '2027-01-22', 'ends_on' => '2027-01-24'],
        ['grade' => 9, 'name' => '國中教育會考', 'starts_on' => '2027-05-15', 'ends_on' => '2027-05-16', 'unconfirmed' => true],
        ['grade' => 12, 'name' => '分科測驗', 'starts_on' => '2027-07-10', 'ends_on' => '2027-07-11'],
    ],
];
